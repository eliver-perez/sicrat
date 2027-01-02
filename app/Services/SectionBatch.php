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
        $action=$input['action'] ?? '';
        $write=!in_array($action,['context','options','preview','review'],true);
        Authorization::requireOperation($write ? 'sections.create' : 'sections.batch.read');
        $this->geography->authorize('secciones',$write);
        $process=$this->geography->process();
        if ($action==='headers') return (new SectionFile())->read($file ?? [],$input);
        $rows=null;
        if (in_array($action,['preview','confirm','review','resolve','resolution-preview','decision'],true) && ($input['method'] ?? '')==='file') {
            $rows=(new SectionFile())->read($file ?? [],$input);
        }
        return $this->db->transaction(function () use ($action,$process,$input,$rows,$write) {
            if (in_array($action,['confirm','resolve','decision'],true)) $this->geography->lockContext();
            $this->geography->authorize('secciones',$write);
            $context=$this->db->one('SELECT p.organizacion,p.proceso,p.f_eleccion,o.organizacion nombre
                FROM procesos_electorales p JOIN organizaciones o ON o.id=p.organizacion WHERE p.id=? AND p.estatus=1 AND o.activo=1',[$process]);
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
                return ['states'=>$states,'election'=>$context['proceso'],'organization'=>$context['nombre'],'context_key'=>$organization.':'.$process,'can_create'=>Auth::isSuperAdmin() || Authorization::canAny(['secciones.administrar'])];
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
            if ($action==='options') {
                $options=[];
                foreach ($this->db->rows("SELECT tipo,clave,nombre FROM geo_territorial_areas
                    WHERE version=? AND tipo IN ('municipio_electoral','distrito_local','distrito_federal') ORDER BY clave",[$version]) as $row) {
                    $options[array_search($row['tipo'],self::TYPES,true)][]=['code'=>$row['clave'],'name'=>$row['nombre']];
                }
                return ['version'=>$release['version'],'period'=>$release['proceso'] ?: Catalog::historicalPeriod($release),'cutoff'=>$release['corte'],'options'=>$options,'release'=>$version];
            }
            if (!in_array($action,['preview','confirm','review','resolve','resolution-preview','decision'],true) || !in_array($input['method'] ?? '',['file','catalog'],true)) {
                throw new InvalidArgumentException('Selecciona un método de alta.');
            }
            if ($version!==($input['release'] ?? null)) throw new HttpError('El catálogo cambió. Vuelve a seleccionar el estado.',409);
            if (in_array($action,['confirm','resolve','decision'],true)) $this->db->one('SELECT id FROM geo_territorial_versiones WHERE id=? FOR UPDATE',[$version]);
            $sections=(new SectionEquivalences($this->db))->apply($this->catalogRows($version),$version);
            $plan=$this->resolve($sections,$rows,$input,$code);
            $available=$plan['valid'];
            $records=$plan['records'];
            $unsafe=[];
            foreach ($records as $record) if (array_intersect($record['causes'],['file_mismatch','ambiguous'])) $unsafe[$record['section'] ?? 0]=$record['causes'];
            foreach ($unsafe as $number=>$causes) unset($available[$number]);
            foreach ($records as &$record) if ($record['status']==='new' && isset($unsafe[$record['section']])) {
                $record['status']='review';$record['causes']=$unsafe[$record['section']];$record['message']=SectionBatchReview::message($record['causes']);
            }
            unset($record);
            unset($plan['valid'],$plan['records']);
            $state=$this->db->one('SELECT MIN(id) id FROM estados WHERE estado=? HAVING COUNT(*)=1',[Catalog::STATES[$code]]);
            if (!$state) throw new HttpError('Falta la equivalencia de la entidad con el catálogo operativo.',422);
            $state=(int)$state['id'];
            $existing=$this->db->rows('SELECT s.id,s.seccion,s.municipio,s.distrito_local,s.distrito_federal,sp.activo,sp.provisional
                FROM secciones_electorales s LEFT JOIN secciones_procesos sp ON sp.seccion=s.id AND sp.proceso=?
                WHERE s.estado=? ORDER BY s.seccion'.(in_array($action,['confirm','resolve','decision'],true) ? ' FOR UPDATE' : ''),[$process,$state]);
            $existing=array_column($existing,null,'seccion');
            $new=[];
            $registered=[];
            $physicalConflicts=[];
            foreach ($available as $number=>$row) {
                $old=$existing[$number] ?? null;
                if ($old && ((int)$old['municipio']!==$row['municipality']
                    || ($old['distrito_local']!==null && (int)$old['distrito_local']!==$row['local_district'])
                    || ($old['distrito_federal']!==null && (int)$old['distrito_federal']!==$row['federal_district']))) {
                    $plan['issues'][]=$row['code'].' · El registro físico tiene datos territoriales distintos.';
                    $physicalConflicts[$number]=true;
                } elseif (!empty($old['activo'])) {
                    $registered[]=$row['code'];
                } else {
                    $new[$number]=$row;
                }
            }
            $registeredNumbers=array_fill_keys(array_map('intval',$registered),true);
            foreach ($records as &$record) {
                if ($record['status']!=='new') continue;
                if (isset($physicalConflicts[$record['section']])) {
                    $record['status']='review';
                    $record['causes']=['physical_conflict'];
                    $record['message']='El registro físico tiene municipio o distritos distintos. Se conserva sin cambios.';
                } elseif (isset($registeredNumbers[$record['section']])) $record['status']='registered';
            }
            unset($record);
            $decisions=new SectionBatchDecisions($this->db,$input,$rows,$process,$version);
            $choices=$decisions->listing();$provisional=[];$discarded=[];
            foreach ($records as &$record) {
                $number=$record['section'];$item=$sections[$number ?? 0] ?? null;
                if (!$item || $record['status']==='duplicate') continue;
                if (isset($unsafe[$number]) && $record['status']!=='discarded') { $record['causes']=array_values(array_unique([...$record['causes'],...$unsafe[$number]])); }
                $old=$existing[$number] ?? null;
                if (!empty($old['activo']) && (!$record['causes'] || (!empty($old['provisional']) && !array_intersect($record['causes'],['file_mismatch','ambiguous'])))) {
                    unset($new[$number]);
                    $record['status']=!empty($old['provisional']) ? 'provisional' : 'registered';
                    $record['saved']=true;
                    continue;
                }
                $choice=$choices[$item['id']]['decision'] ?? null;
                if ($choice==='discard') {
                    $record['status']='discarded';$discarded[$number]=true;unset($new[$number]);
                } elseif ($choice==='provisional' && $record['status']==='review' &&
                    !array_intersect($record['causes'],['file_mismatch','municipality_state','ambiguous']) &&
                    ($values=SectionBatchDecisions::provisionalValues($item,$old))!==null) {
                    $record['status']='provisional';
                    $provisional[$number]=['code'=>$item['code'],'section'=>$number,'municipality'=>$values['municipality'],
                        'local_district'=>$values['local'],'federal_district'=>$values['federal'],'area'=>$item['id']];
                }
            }
            unset($record);
            if (in_array($action,['review','resolve','resolution-preview'],true)) {
                return (new SectionBatchReview($this->db))->run($action,$input,$sections,$records,$existing,
                    $release,$state,$organization,$process);
            }
            // El estado de alta puede cambiar al reintentar, pero nunca se incorpora un conflicto recién resuelto sin revisarlo.
            $signature=hash('sha256',serialize([$process,$organization,$code,$version,$input['method'],$available,$plan,$choices]));
            if ($action==='decision') {
                $number=$input['section'] ?? null;
                $record=null;
                foreach ($records as $row) if ($row['section']===$number && $row['status']!=='duplicate') {$record=$row;break;}
                if (!$record || !isset($sections[$number])) throw new HttpError('Sección fuera de esta selección.',422);
                return $decisions->save($input,$sections[$number],$record,$existing[$number] ?? null,$organization,$signature);
            }
            $pending=[];$savedProvisional=[];
            foreach ($records as $record) {
                if ($record['status']==='review') $pending[$record['section'] ?? $record['code']]=true;
                if ($record['status']==='provisional' && !empty($record['saved'])) $savedProvisional[$record['section']]=true;
            }
            $summary=['found'=>count($new)+count($registered)+count($provisional),'new'=>count($new),'registered'=>count($registered),
                'duplicates'=>count($plan['duplicates']),'conflicts'=>count($pending),'provisional'=>count($provisional),
                'pending_completion'=>count($savedProvisional),'discarded'=>count($discarded),'catalog'=>count($sections)];
            $result=$plan+['summary'=>$summary,'numbers'=>array_column($new,'code'),'registered'=>$registered,'preview'=>$signature];
            $result+=(new SectionBatchTable())->page($records,$input);
            // La interfaz paginada recibe sólo su página; se conserva el contrato anterior para integraciones existentes.
            if (!empty($input['table'])) unset($result['issues'],$result['duplicates'],$result['numbers'],$result['registered']);
            if ($action==='preview') return $result;
            if (($input['preview'] ?? null)!==$signature) throw new HttpError('Cambió el contexto o la selección. Revisa la vista previa.',409);
            $instant=OperationalTime::now();
            $repository=new SectionsRepository($this->db->connection());
            foreach ($new+$provisional as $number=>$row) {
                $id=$existing[$number]['id'] ?? $repository->insertSection($row+[
                    'uuid'=>Values::binary(Values::uuid()),'state'=>$state,'uid'=>Auth::id()
                ],$instant);
                $this->geography->attachSection((int)$id,$process,$instant);
                $this->db->execute('UPDATE secciones_procesos SET provisional=?,origen_area=?,origen_version=? WHERE proceso=? AND seccion=?',
                    [isset($provisional[$number]) ? 1 : 0,$sections[$number]['id'],$version,$process,$id]);
                if (isset($provisional[$number])) (new AuditService($this->db))->record($organization,$process,'alta_provisional','secciones_procesos',(int)$id,
                    after:$row,information:['version'=>$release['version'],'official_section'=>$sections[$number]['code'],
                        'justification'=>$choices[$sections[$number]['id']]['justificacion'] ?? ''],instant:$instant);
            }
            (new AuditService($this->db))->record($organization,$process,'alta_masiva','secciones_procesos',$process,
                after:$summary,information:['method'=>$input['method'],'state'=>$code,'version'=>$release['version'],
                    'sections'=>array_column($new,'code')],instant:$instant);
            $result['outcome']=['added'=>count($new),'existing'=>count($registered)+count($savedProvisional),
                'omitted'=>count($plan['duplicates'])+count($pending)+count($discarded),'review'=>count($pending),
                'provisional'=>count($provisional),'discarded'=>count($discarded),'pending_completion'=>count($savedProvisional)+count($provisional)];
            return $result;
        });
    }

    private function catalogRows(int $version): array
    {
        // Una relación sólo es utilizable si su destino pertenece a la misma edición.
        $rows=$this->db->rows("SELECT a.id,a.clave,r.tipo_destino,r.clave_destino,r.evidencia,d.id destination_id,
            d.clave destino,d.nombre,COALESCE(a.municipio,d.municipio) municipio,a.municipio section_municipality,
            m.municipio operative_name,m.estado,e.estado nombre_estado
            FROM geo_territorial_areas a
            LEFT JOIN geo_territorial_relaciones r ON r.origen=a.id AND r.version=a.version AND r.tipo='pertenece'
                AND r.tipo_destino IN ('municipio_electoral','distrito_local','distrito_federal')
            LEFT JOIN geo_territorial_areas d ON d.id=r.destino AND d.version=a.version AND d.tipo=r.tipo_destino AND d.clave=r.clave_destino
            LEFT JOIN municipios m ON m.id=COALESCE(a.municipio,d.municipio) LEFT JOIN estados e ON e.id=m.estado
            WHERE a.tipo='seccion' AND a.version=? ORDER BY a.clave,r.tipo_destino",[$version]);
        $catalog=[];
        foreach ($rows as $row) {
            $number=self::number($row['clave']);
            $key=$number ?: 'invalid-'.$row['id'];
            $catalog[$key] ??= ['code'=>$row['clave'],'id'=>$row['id'],'section'=>$number];
            $item=&$catalog[$key];
            $type=array_search($row['tipo_destino'],self::TYPES,true);
            if ($type) $item['relations'][$type][]=['code'=>$row['clave_destino'],'destination'=>$row['destination_id'],
                'evidence'=>$row['evidencia']];
            if ($type && count($item['relations'][$type])>1) $item['ambiguous']=true;
            if ($item['id']!=$row['id'] || !$number || ($type && isset($item[$type]))) $item['ambiguous']=true;
            if ($type && $row['destino']!==null) {
                $item[$type]=$row['destino'];
                if ($type==='city') {
                    $item['municipality']=$row['municipio']===null ? null : (int)$row['municipio'];
                    $item['cityName']=$row['nombre'];
                    $item['stateName']=$row['nombre_estado'];
                    $item['cityArea']=(int)$row['destination_id'];
                    $item['operativeName']=$row['operative_name'];
                    $item['override']=$row['section_municipality'];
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
        $issues=$duplicates=$valid=$records=[];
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
                    for ($i=1;$i<$hits;$i++) {
                        $duplicates[]=$item['code'];
                        $records[]=SectionBatchTable::record($item,'duplicate','Coincidencia repetida entre criterios; se registra una sola vez.');
                    }
                }
            }
            foreach ($wanted as $filter=>$matched) {
                if ($matched) continue;
                [$kind,$value]=explode(':',$filter,2);
                $label=Catalog::LABELS[self::TYPES[$kind]];
                $issues[]="$label $value · Sin secciones con relación oficial confirmada.";
                $records[]=SectionBatchTable::record(['code'=>"$label $value"],'review',end($issues),['criterion_missing']);
            }
        }
        foreach ($rows as $line=>$row) {
            $number=self::number($row['section']);
            $item=$catalog[$number ?? 0] ?? null;
            $reference=($input['method']==='file' ? "Fila $line · " : '').($row['section']!=='' ? $row['section'] : 'Sin número');
            if (!$item) {
                $issues[]=$reference.' · Sección no identificada en la entidad y versión elegidas.';
                $records[]=SectionBatchTable::record(['code'=>$row['section']],'review',end($issues),['section_missing']);
                continue;
            }
            $local=self::number($item['local'] ?? '');
            $federal=self::number($item['federal'] ?? '');
            $causes=SectionBatchReview::causes($item,$state);
            if (!$this->matches($row,$item,$state)) $causes[]='file_mismatch';
            if ($causes) {
                $message=SectionBatchReview::message($causes);
                $issues[]=$reference.' · '.$message;
                $records[]=SectionBatchTable::record($item,'review',$message,$causes);
                continue;
            }
            if (isset($valid[$number])) {
                $duplicates[]=$reference;
                $records[]=SectionBatchTable::record($item,'duplicate','Fila repetida del archivo; se registra una sola vez.');
                continue;
            }
            $valid[$number]=['code'=>str_pad($item['code'],4,'0',STR_PAD_LEFT),'section'=>$number,
                'municipality'=>$item['municipality'],'local_district'=>$item['operativeLocal'] ?? $local,'federal_district'=>$item['operativeFederal'] ?? $federal];
            $records[]=SectionBatchTable::record($item,'new');
        }
        ksort($valid);
        return compact('valid','issues','duplicates','records');
    }

    private function matches(array $row,array $item,string $state): bool
    {
        $same=static fn(string $value,string $code,string $name)=>$value==='' || (ctype_digit($value)
            ? (int)$value===(int)$code : PostalCatalog::key($value)===PostalCatalog::key($name));
        if (!$same($row['state'] ?? '',$state,Catalog::STATES[$state])
            || !$same($row['city'] ?? '',$item['city'] ?? '',$item['cityName'] ?? '')) return false;
        foreach (['local','federal'] as $key) {
            if (($row[$key] ?? '')!=='' && self::number($row[$key])!==self::number($item[$key] ?? '')) return false;
        }
        $type=PostalCatalog::key($row['type'] ?? '');
        $district=$row['district'] ?? '';
        if ($type==='' && $district==='') return true;
        $key=match ($type) {
            'LOCAL','DL','DISTRITO LOCAL'=>'local',
            'FEDERAL','DF','DISTRITO FEDERAL'=>'federal',
            default=>null
        };
        return $key && self::number($district)===self::number($item[$key] ?? '');
    }
}
