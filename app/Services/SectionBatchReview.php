<?php

declare(strict_types=1);

namespace App\Services;

use App\Auth\Authorization;
use App\Core\{Auth,HttpError};
use App\Repositories\CommonRepository;
use App\Services\Common\{AuditService,Values};
use App\Services\Operations\OperationalTime;
use App\Services\Territory\Catalog;

final class SectionBatchReview
{
    public function __construct(private CommonRepository $db) {}

    public static function causes(array $item,string $state): array
    {
        $causes=[];
        if (!empty($item['ambiguous'])) $causes[]='ambiguous';
        if (empty($item['city'])) $causes[]='city_missing';
        elseif (empty($item['municipality'])) $causes[]='municipality_missing';
        elseif (PostalCatalog::key($item['stateName'] ?? '')!==PostalCatalog::key(Catalog::STATES[$state])) $causes[]='municipality_state';
        foreach (['local','federal'] as $type) {
            $value=$item[$type] ?? '';
            if (!ctype_digit($value) || (int)$value<1 || (int)$value>32767 ||
                (isset($item['resolution']) && $item['operative'.ucfirst($type)]===null)) $causes[]=$type.'_missing';
        }
        return $causes;
    }

    public static function message(array $causes): string
    {
        $messages=['ambiguous'=>'Hay más de una sección o relación oficial para la misma clave.',
            'city_missing'=>'Falta una relación oficial municipal con destino válido en esta edición.',
            'municipality_missing'=>'El municipio oficial no tiene equivalencia con el catálogo operativo de SICRAT.',
            'municipality_state'=>'La equivalencia municipal operativa pertenece a otra entidad.',
            'local_missing'=>'Falta una relación oficial u operativa válida con el distrito local.',
            'federal_missing'=>'Falta una relación oficial u operativa válida con el distrito federal.',
            'physical_conflict'=>'El registro físico tiene datos territoriales distintos; se conserva sin cambios.',
            'file_mismatch'=>'El estado, municipio o distrito del archivo difiere del dato oficial.'];
        return implode(' ',array_map(static fn($cause)=>$messages[$cause],$causes));
    }

    private static function name(string $name): string
    {
        $key=trim(strtr(' '.PostalCatalog::key($name).' ',[' DR '=>' DOCTOR ',' GRAL '=>' GENERAL ']));
        return preg_replace('/^(EL|LA|LOS|LAS) /','',$key);
    }

    public function run(string $action,array $input,array $catalog,array $records,array $existing,
        array $release,int $state,int $organization,int $process): array
    {
        $number=$input['section'] ?? null;
        $item=is_int($number) ? ($catalog[$number] ?? null) : null;
        $selected=array_values(array_filter($records,static fn($row)=>$row['section']===$number && $row['status']!=='duplicate'));
        if (!$item || !$selected || $selected[0]['status']==='registered') throw new HttpError('La sección ya no está disponible en esta selección. Actualiza la vista previa.',409);
        $options=(new SectionEquivalences($this->db))->options($state,(int)$release['id']);
        $causes=array_values(array_unique(array_merge(...array_column($selected,'causes'))));
        $officialComplete=static fn($row)=>!empty($row['cityArea']) && !empty($row['local']) && !empty($row['federal']) && empty($row['ambiguous']);
        $safe=static fn($row)=>!array_intersect($row['causes'],['ambiguous','city_missing','file_mismatch','physical_conflict','section_missing']);
        $eligible=[];
        foreach ($records as $row) {
            $other=$catalog[$row['section'] ?? 0] ?? null;
            if (!$other || !$safe($row) || !$officialComplete($other) ||
                $row['status']!=='review' || $row['causes']!==$causes || SectionEquivalences::scope($other)!==SectionEquivalences::scope($item)) continue;
            $eligible[$row['section']]=$other;
        }
        // Una segunda fila contradictoria del archivo excluye toda la sección del grupo.
        foreach ($records as $row) if (!$safe($row)) unset($eligible[$row['section'] ?? 0]);
        ksort($eligible);
        $defaults=['municipality'=>$item['municipality'] ?? null,
            'local'=>array_key_exists('operativeLocal',$item) ? $item['operativeLocal'] : (isset($item['local']) ? (int)$item['local'] : null),
            'federal'=>array_key_exists('operativeFederal',$item) ? $item['operativeFederal'] : (isset($item['federal']) ? (int)$item['federal'] : null)];
        $candidates=[];
        foreach ($options['municipality'] as $city) {
            if (self::name($city['name'])!==self::name($item['cityName'] ?? '') || self::name($city['name'])==='') continue;
            $compatible=array_filter($eligible,static fn($other)=>!SectionEquivalences::physicalConflict($existing[$other['section']] ?? null,
                ['municipality'=>$city['id'],'local'=>(int)$other['local'],'federal'=>(int)$other['federal']]));
            $candidates[]=$city+['evidence'=>'Misma entidad y nombre normalizado; requiere confirmación del operador.',
                'group_count'=>count($compatible),'individual'=>isset($compatible[$number])];
        }
        $canResolve=Auth::isSuperAdmin() && $officialComplete($item) && isset($eligible[$number]);
        $criterion='Edición '.$release['version'].'; municipio INE '.($item['city'] ?? '—').' '.($item['cityName'] ?? '').
            '; distrito local '.($item['local'] ?? '—').'; federal '.($item['federal'] ?? '—').'.';
        $token=hash('sha256',serialize([$organization,$process,$release['id'],$release['huella'] ?? '',$item,$records,$options,$existing]));
        $data=['section'=>$selected[0],'state'=>Catalog::STATES[$release['entidad']],
            'edition'=>['version'=>$release['version'],'cutoff'=>$release['corte'],'source'=>'INE'],
            'official'=>['municipality_code'=>$item['city'] ?? null,'municipality_name'=>$item['cityName'] ?? null,
                'local'=>$item['local'] ?? null,'federal'=>$item['federal'] ?? null,'relations'=>$item['relations'] ?? []],
            'operative'=>$defaults+['name'=>$item['operativeName'] ?? null,'physical'=>$existing[$number] ?? null],
            'options'=>$options,'candidates'=>$candidates,'can_resolve'=>$canResolve,'criterion'=>$criterion,'token'=>$token,
            'can_provisional'=>Authorization::canAny(['secciones.administrar']) && SectionBatchDecisions::provisionalValues($item,$existing[$number] ?? null)!==null && $selected[0]['status']==='review' && !array_intersect($causes,['file_mismatch','municipality_state','ambiguous']),
            'scope'=>'La equivalencia de la edición es compartida y requiere Superadministrador. El alta y sus decisiones sólo afectan a esta elección y operación.',
            'explanation'=>$canResolve ? 'Selecciona los destinos operativos y documenta la equivalencia. Las sugerencias no se guardan automáticamente.' :
                (!Auth::isSuperAdmin() ? 'Sólo Superadministrador puede modificar equivalencias compartidas. Puedes descartar o preparar un alta provisional autorizada.' :
                'Falta evidencia oficial o hay conflictos adicionales. Puedes descartar o preparar un alta provisional si es seguro.')];
        if ($action==='review') return $data;
        Authorization::requireOperation('catalogs.create');
        if (!Auth::isSuperAdmin()) throw new HttpError('La equivalencia compartida requiere Superadministrador.',403);
        if (($input['review_token'] ?? '')!==$token) throw new HttpError('Cambió la revisión o el contexto. Abre Revisar de nuevo.',409);
        if (!$canResolve) throw new HttpError('Esta sección no admite una equivalencia verificable; utiliza el alta provisional o el descarte.',422);
        // Compatibilidad con clientes anteriores; nunca se aceptan IDs de otra entidad.
        if (array_key_exists('candidate',$input) && !is_int($input['candidate'])) throw new HttpError('Selecciona un destino operativo explícito.',422);
        if (array_key_exists('candidate',$input) && !array_key_exists('municipality',$input)) $input+=['municipality'=>$input['candidate'],'local'=>$defaults['local'],'federal'=>$defaults['federal']];
        $values=SectionEquivalences::values($input,$options);
        foreach (['local','federal'] as $key) {
            if ($values[$key]!==null && $values[$key] !== (int)$item[$key]) throw new HttpError('El distrito operativo debe corresponder con el distrito oficial autorizado.',422);
        }
        $affected=array_filter($eligible,static fn($other)=>!SectionEquivalences::physicalConflict($existing[$other['section']] ?? null,$values));
        if (!isset($affected[$number])) throw new HttpError('La propuesta contradice los datos físicos existentes.',422);
        if (($input['group'] ?? false)!==true) $affected=[$number=>$affected[$number]];
        $proposal=['count'=>count($affected),'sections'=>array_column($affected,'code'),'values'=>$values,'criterion'=>$criterion];
        if ($action==='resolution-preview') return $proposal;
        $reason=Values::text($input['justification'] ?? '',1000,true);
        if (mb_strlen($reason)<15) throw new HttpError('Escribe una justificación de al menos 15 caracteres.',422);
        if (($input['acknowledged'] ?? false)!==true) throw new HttpError('Confirma la vista previa antes de aplicar.',422);
        if (($input['expected_count'] ?? null)!==count($affected)) throw new HttpError('Cambió el número de afectadas. Revisa la propuesta.',409);
        // Un bloqueo de edición serializa también resoluciones de distintas organizaciones.
        $this->db->one('SELECT id FROM geo_territorial_versiones WHERE id=? FOR UPDATE',[$release['id']]);
        $scope=($input['group'] ?? false)===true ? SectionEquivalences::scope($item) : 'seccion:'.$item['id'];
        $before=$this->db->one('SELECT * FROM geo_secciones_resoluciones WHERE version=? AND alcance=? FOR UPDATE',[$release['id'],$scope]);
        $instant=OperationalTime::now();
        $this->db->execute('INSERT INTO geo_secciones_resoluciones(version,alcance,municipio,distrito_local,distrito_federal,justificacion,usuario,fecha_utc)
            VALUES(?,?,?,?,?,?,?,?) ON DUPLICATE KEY UPDATE municipio=VALUES(municipio),distrito_local=VALUES(distrito_local),
            distrito_federal=VALUES(distrito_federal),justificacion=VALUES(justificacion),usuario=VALUES(usuario),fecha_utc=VALUES(fecha_utc)',
            [$release['id'],$scope,...array_values($values),$reason,Auth::id(),$instant]);
        (new AuditService($this->db))->record($organization,$process,'equivalencia_secciones','geo_secciones_resoluciones',(int)$item['id'],
            before:['resolution'=>$before,'sections'=>array_map(static fn($other)=>['section'=>$other['code'],'municipality'=>$other['municipality'] ?? null,
                'local'=>$other['operativeLocal'] ?? (int)$other['local'],'federal'=>$other['operativeFederal'] ?? (int)$other['federal']],array_values($affected))],after:$proposal,information:['justification'=>$reason,'edition'=>$release['version'],'scope'=>$scope,'official'=>$data['official']],instant:$instant);
        return ['resolved'=>count($affected),'message'=>'Equivalencia guardada y auditada.'];
    }
}
