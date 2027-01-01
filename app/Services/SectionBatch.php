<?php

declare(strict_types=1);

namespace App\Services;

use App\Auth\Authorization;
use App\Core\{Auth,HttpError};
use App\Repositories\{CommonRepository,SectionsRepository};
use App\Services\Common\{AuditService,Values};
use App\Services\Operations\OperationalTime;
use App\Services\Territory\Catalog;
use InvalidArgumentException;

final class SectionBatch
{
    private GeographyService $geography;
    private const TYPES=['city'=>'municipio_electoral','local'=>'distrito_local','federal'=>'distrito_federal'];

    public function __construct(private CommonRepository $db)
    {
        $this->geography=new GeographyService($db);
    }

    public function run(array $input,?array $file): array
    {
        Authorization::requireOperation('sections.create');
        $this->geography->authorize('secciones',true);
        $process=$this->geography->process();
        $action=$input['action'] ?? '';
        if ($action==='headers') return (new SectionFile())->read($file ?? [],$input);
        $rows=null;
        if (in_array($action,['preview','confirm'],true) && ($input['method'] ?? '')==='file') {
            $rows=(new SectionFile())->read($file ?? [],$input);
        }
        return $this->db->transaction(function () use ($action,$process,$input,$rows) {
            if ($action==='confirm') $this->geography->lockContext();
            $this->geography->authorize('secciones',true);
            $context=$this->db->one('SELECT p.organizacion,p.proceso,p.f_eleccion,o.organizacion nombre
                FROM procesos_electorales p JOIN organizaciones o ON o.id=p.organizacion WHERE p.id=?',[$process]);
            if (!$context || (!Auth::isSuperAdmin() && (int)$context['organizacion']!==Auth::organizationId())) {
                throw new HttpError('Elección fuera de la organización.',403);
            }
            $organization=(int)$context['organizacion'];
            $catalog=new Catalog($this->db);
            $policy=$catalog->effectivePolicy($organization,$process,Auth::id());
            $states=[];
            foreach (array_keys($policy) as $code) {
                $code=(string)$code;
                $states[]=['code'=>$code,'name'=>Catalog::STATES[$code]];
            }
            if ($action==='context') {
                return ['states'=>$states,'election'=>$context['proceso'],'organization'=>$context['nombre']];
            }
            $code=$input['state'] ?? '';
            if (!Catalog::validState($code) || !isset($policy[$code])) throw new HttpError('Estado fuera del contexto territorial.',403);
            $layers=$catalog->selectedLayers([$code=>$policy[$code]]);
            $release=$layers[$code]['INE']['seccion'] ?? null;
            if (!$release) throw new HttpError('Falta un catálogo INE de secciones publicado y autorizado para este estado y elección.',422);
            $date=$context['f_eleccion'] ?: OperationalTime::today();
            if (($release['vigencia_desde'] && $date<$release['vigencia_desde']) ||
                ($release['vigencia_hasta'] && $date>$release['vigencia_hasta'])) {
                throw new HttpError("La versión INE seleccionada está fuera de vigencia para $date.",422);
            }
            $version=(int)$release['id'];
            if (!$release['activa'] && empty($context['f_eleccion'])) {
                throw new HttpError('Esta edición histórica requiere una fecha de elección para validar su vigencia.',422);
            }
            if ($action==='options') {
                $options=[];
                foreach ($this->db->rows("SELECT tipo,clave,nombre FROM geo_territorial_areas
                    WHERE version=? AND tipo IN ('municipio_electoral','distrito_local','distrito_federal') ORDER BY clave",[$version]) as $row) {
                    $options[array_search($row['tipo'],self::TYPES,true)][]=['code'=>$row['clave'],'name'=>$row['nombre']];
                }
                return ['version'=>$release['version'],'period'=>$release['proceso'],'options'=>$options,'release'=>$version];
            }
            if (!in_array($action,['preview','confirm'],true) || !in_array($input['method'] ?? '',['file','catalog'],true)) {
                throw new InvalidArgumentException('Selecciona un método de alta.');
            }
            if ($version!==($input['release'] ?? null)) throw new HttpError('El catálogo cambió. Vuelve a seleccionar el estado.',409);
            $sections=$this->catalogRows($version);
            $plan=$this->resolve($sections,$rows,$input,$code);
            $available=$plan['valid'];
            unset($plan['valid']);
            $state=$this->db->one('SELECT MIN(id) id FROM estados WHERE estado=? HAVING COUNT(*)=1',[Catalog::STATES[$code]]);
            if (!$state) throw new HttpError('Falta la equivalencia de la entidad con el catálogo operativo.',422);
            $state=(int)$state['id'];
            $existing=$this->db->rows('SELECT s.id,s.seccion,s.municipio,s.distrito_local,s.distrito_federal,sp.activo
                FROM secciones_electorales s LEFT JOIN secciones_procesos sp ON sp.seccion=s.id AND sp.proceso=?
                WHERE s.estado=? ORDER BY s.seccion'.($action==='confirm' ? ' FOR UPDATE' : ''),[$process,$state]);
            $existing=array_column($existing,null,'seccion');
            $new=[];
            $registered=[];
            foreach ($available as $number=>$row) {
                $old=$existing[$number] ?? null;
                if ($old && ((int)$old['municipio']!==$row['municipality']
                    || ($old['distrito_local']!==null && (int)$old['distrito_local']!==$row['local_district'])
                    || ($old['distrito_federal']!==null && (int)$old['distrito_federal']!==$row['federal_district']))) {
                    $plan['issues'][]=$row['code'].' · El registro físico tiene datos territoriales distintos.';
                } elseif (!empty($old['activo'])) {
                    $registered[]=$row['code'];
                } else {
                    $new[$number]=$row;
                }
            }
            // El estado de alta puede cambiar al reintentar, pero nunca se incorpora un conflicto recién resuelto sin revisarlo.
            $signature=hash('sha256',serialize([$process,$organization,$code,$version,$input['method'],$available,$plan]));
            $summary=['found'=>count($new)+count($registered),'new'=>count($new),'registered'=>count($registered),
                'duplicates'=>count($plan['duplicates']),'conflicts'=>count($plan['issues'])];
            $result=$plan+['summary'=>$summary,'numbers'=>array_column($new,'code'),'registered'=>$registered,'preview'=>$signature];
            if ($action==='preview') return $result;
            if (($input['preview'] ?? null)!==$signature) throw new HttpError('Cambió el contexto o la selección. Revisa la vista previa.',409);
            $instant=OperationalTime::now();
            $repository=new SectionsRepository($this->db->connection());
            foreach ($new as $number=>$row) {
                $id=$existing[$number]['id'] ?? $repository->insertSection($row+[
                    'uuid'=>Values::binary(Values::uuid()),'state'=>$state,'uid'=>Auth::id()
                ],$instant);
                $this->geography->attachSection((int)$id,$process,$instant);
            }
            (new AuditService($this->db))->record($organization,$process,'alta_masiva','secciones_procesos',$process,
                after:$summary,information:['method'=>$input['method'],'state'=>$code,'version'=>$release['version'],
                    'sections'=>array_column($new,'code')],instant:$instant);
            return $result;
        });
    }

    private function catalogRows(int $version): array
    {
        // Una relación sólo es utilizable si su destino pertenece a la misma edición.
        $rows=$this->db->rows("SELECT a.id,a.clave,r.tipo_destino,d.clave destino,d.nombre,d.municipio,m.estado,e.estado nombre_estado
            FROM geo_territorial_areas a
            LEFT JOIN geo_territorial_relaciones r ON r.origen=a.id AND r.version=a.version AND r.tipo='pertenece'
                AND r.tipo_destino IN ('municipio_electoral','distrito_local','distrito_federal')
            LEFT JOIN geo_territorial_areas d ON d.id=r.destino AND d.version=a.version AND d.tipo=r.tipo_destino AND d.clave=r.clave_destino
            LEFT JOIN municipios m ON m.id=d.municipio LEFT JOIN estados e ON e.id=m.estado
            WHERE a.tipo='seccion' AND a.version=? ORDER BY a.clave,r.tipo_destino",[$version]);
        $catalog=[];
        foreach ($rows as $row) {
            $number=self::number($row['clave']);
            $key=$number ?: 'invalid-'.$row['id'];
            $catalog[$key] ??= ['code'=>$row['clave'],'id'=>$row['id'],'section'=>$number];
            $item=&$catalog[$key];
            $type=array_search($row['tipo_destino'],self::TYPES,true);
            if ($item['id']!=$row['id'] || !$number || ($type && isset($item[$type]))) $item['ambiguous']=true;
            if ($type && $row['destino']!==null) {
                $item[$type]=$row['destino'];
                if ($type==='city') {
                    $item['municipality']=(int)$row['municipio'];
                    $item['cityName']=$row['nombre'];
                    $item['stateName']=$row['nombre_estado'];
                }
            }
            unset($item);
        }
        return $catalog;
    }

    private static function number(string $text): ?int
    {
        return preg_match('/^[0-9]{1,10}$/D',$text) && (int)$text>0 && (int)$text<=2147483647 ? (int)$text : null;
    }

    private function resolve(array $catalog,?array $rows,array $input,string $state): array
    {
        $issues=$duplicates=$valid=[];
        if ($rows===null) {
            $criteria=$input['criteria'] ?? [];
            if (!is_array($criteria)) throw new InvalidArgumentException('Criterios inválidos.');
            $wanted=[];
            foreach (self::TYPES as $key=>$type) {
                $codes=$criteria[$key] ?? [];
                if (!is_array($codes)) throw new InvalidArgumentException('Selección inválida.');
                foreach ($codes as $code) $wanted[$key.':'.Values::text($code,20)]=false;
            }
            $all=($input['all'] ?? false)===true;
            if (!$wanted && !$all) throw new InvalidArgumentException('Selecciona un municipio, distrito o todo el estado.');
            $rows=[];
            foreach ($catalog as $item) {
                $hits=(int)$all;
                foreach (self::TYPES as $key=>$type) {
                    $filter=$key.':'.($item[$key] ?? '');
                    if (isset($wanted[$filter])) {
                        $wanted[$filter]=true;
                        $hits++;
                    }
                }
                if ($hits) {
                    $rows[]=['section'=>$item['code']];
                    for ($i=1;$i<$hits;$i++) $duplicates[]=$item['code'];
                }
            }
            foreach ($wanted as $filter=>$matched) {
                if ($matched) continue;
                [$kind,$value]=explode(':',$filter,2);
                $label=Catalog::LABELS[self::TYPES[$kind]];
                $issues[]="$label $value · Sin secciones con relación oficial confirmada.";
            }
        }
        foreach ($rows as $line=>$row) {
            $number=self::number($row['section']);
            $item=$catalog[$number ?? 0] ?? null;
            $reference=($input['method']==='file' ? "Fila $line · " : '').($row['section']!=='' ? $row['section'] : 'Sin número');
            if (!$item) {
                $issues[]=$reference.' · Sección no identificada en la entidad y versión elegidas.';
                continue;
            }
            $local=self::number($item['local'] ?? '');
            $federal=self::number($item['federal'] ?? '');
            if (isset($item['ambiguous']) || empty($item['municipality']) || !$local || !$federal ||
                $local>32767 || $federal>32767 || PostalCatalog::key($item['stateName'])!==PostalCatalog::key(Catalog::STATES[$state])) {
                $issues[]=$reference.' · Relaciones oficiales ambiguas o sin equivalencia municipal o distrital.';
                continue;
            }
            if (!$this->matches($row,$item,$state)) {
                $issues[]=$reference.' · Estado, municipio o distrito incompatible o ambiguo.';
                continue;
            }
            if (isset($valid[$number])) {
                $duplicates[]=$reference;
                continue;
            }
            $valid[$number]=['code'=>str_pad($item['code'],4,'0',STR_PAD_LEFT),'section'=>$number,
                'municipality'=>$item['municipality'],'local_district'=>$local,'federal_district'=>$federal];
        }
        ksort($valid);
        return compact('valid','issues','duplicates');
    }

    private function matches(array $row,array $item,string $state): bool
    {
        $same=static fn(string $value,string $code,string $name)=>$value==='' || (ctype_digit($value)
            ? (int)$value===(int)$code : PostalCatalog::key($value)===PostalCatalog::key($name));
        if (!$same($row['state'] ?? '',$state,Catalog::STATES[$state])
            || !$same($row['city'] ?? '',$item['city'],$item['cityName'])) return false;
        foreach (['local','federal'] as $key) {
            if (($row[$key] ?? '')!=='' && self::number($row[$key])!==self::number($item[$key])) return false;
        }
        $type=PostalCatalog::key($row['type'] ?? '');
        $district=$row['district'] ?? '';
        if ($type==='' && $district==='') return true;
        $key=match ($type) {
            'LOCAL','DL','DISTRITO LOCAL'=>'local',
            'FEDERAL','DF','DISTRITO FEDERAL'=>'federal',
            default=>null
        };
        return $key && self::number($district)===self::number($item[$key]);
    }
}
