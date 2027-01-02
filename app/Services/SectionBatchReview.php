<?php

declare(strict_types=1);

namespace App\Services;

use App\Auth\Authorization;
use App\Core\{Auth,HttpError};
use App\Repositories\CommonRepository;
use App\Services\Common\{AuditService,Values};
use App\Services\Territory\Catalog;

/** Equivalencia operativa por sección, usando areas.municipio y la auditoría existentes. */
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
            if (!ctype_digit($value) || (int)$value<1 || (int)$value>32767) $causes[]=$type.'_missing';
        }
        return $causes;
    }

    public static function message(array $causes): string
    {
        $messages=['ambiguous'=>'Hay más de una sección o relación oficial para la misma clave.',
            'city_missing'=>'Falta una relación oficial municipal con destino válido en esta edición.',
            'municipality_missing'=>'El municipio oficial no tiene equivalencia con el catálogo operativo de SICRAT.',
            'municipality_state'=>'La equivalencia municipal operativa pertenece a otra entidad.',
            'local_missing'=>'Falta una relación oficial válida con el distrito local.',
            'federal_missing'=>'Falta una relación oficial válida con el distrito federal.',
            'file_mismatch'=>'El estado, municipio o distrito del archivo difiere del dato oficial.'];
        return implode(' ',array_map(static fn($cause)=>$messages[$cause],$causes));
    }

    private static function name(string $name): string
    {
        $key=trim(strtr(' '.PostalCatalog::key($name).' ',[' DR '=>' DOCTOR ',' GRAL '=>' GENERAL ']));
        // El artículo se presenta como evidencia; nunca se usa la clave INE como clave INEGI.
        return preg_replace('/^(EL|LA|LOS|LAS) /','',$key);
    }

    public function run(string $action,array $input,array $catalog,array $records,array $existing,
        array $release,int $state,int $organization,int $process): array
    {
        $number=$input['section'] ?? null;
        $item=is_int($number) ? ($catalog[$number] ?? null) : null;
        $pending=array_values(array_filter($records,static fn($row)=>$row['section']===$number && $row['status']==='review'));
        if (!$item || !$pending) throw new HttpError('La sección no está pendiente en esta selección. Actualiza la vista previa.',409);
        $candidates=[];
        foreach ($this->db->rows('SELECT id,municipio,clave FROM municipios WHERE estado=? ORDER BY municipio,id',[$state]) as $city) {
            if (self::name($city['municipio'])===self::name($item['cityName'] ?? '') && self::name($city['municipio'])!=='') {
                $candidates[]=['id'=>(int)$city['id'],'name'=>$city['municipio'],'code'=>$city['clave'],
                    'evidence'=>'Misma entidad y nombre normalizado (acentos, artículo inicial y abreviaturas Doctor/General).'];
            }
        }
        $causes=array_values(array_unique(array_merge(...array_column($pending,'causes'))));
        $unsafe=[];
        foreach ($records as $row) if ($row['status']==='review' && $row['causes']!==['municipality_missing']) $unsafe[$row['section'] ?? 0]=true;
        $groups=[];
        foreach ($candidates as $candidate) {
            $eligible=[];
            foreach ($records as $row) {
                $other=$catalog[$row['section'] ?? 0] ?? null;
                if (!$other || isset($unsafe[$row['section']]) || $row['status']!=='review' || $row['causes']!==['municipality_missing'] ||
                    ($other['cityArea'] ?? null)!==($item['cityArea'] ?? null) ||
                    ($other['local'] ?? null)!==($item['local'] ?? null) || ($other['federal'] ?? null)!==($item['federal'] ?? null)) continue;
                $old=$existing[$row['section']] ?? null;
                if ($old && ((int)$old['municipio']!==$candidate['id'] ||
                    ($old['distrito_local']!==null && (int)$old['distrito_local']!==(int)$other['local']) ||
                    ($old['distrito_federal']!==null && (int)$old['distrito_federal']!==(int)$other['federal']))) continue;
                $eligible[$row['section']]=['id'=>(int)$other['id'],'before'=>$other['override'] ?? null,'code'=>$other['code']];
            }
            ksort($eligible);
            $groups[$candidate['id']]=$eligible;
        }
        $compatible=false;
        foreach ($groups as $eligible) if (isset($eligible[$number])) $compatible=true;
        $canResolve=$causes===['municipality_missing'] && $compatible && Auth::isSuperAdmin();
        $criterion='Edición '.$release['version'].'; municipio INE '.($item['city'] ?? '—').' '.($item['cityName'] ?? '').
            '; distrito local '.($item['local'] ?? '—').'; federal '.($item['federal'] ?? '—').'; única causa: falta de equivalencia municipal.';
        $token=hash('sha256',serialize([$organization,$process,$release['id'],$release['huella'] ?? '',$item,$causes,$candidates,$groups,$existing]));
        $data=['section'=>SectionBatchTable::record($item,'review',implode(' ',array_unique(array_column($pending,'message'))),$causes),
            'edition'=>['version'=>$release['version'],'cutoff'=>$release['corte'],'source'=>'INE'],
            'official'=>['municipality_code'=>$item['city'] ?? null,'municipality_name'=>$item['cityName'] ?? null,
                'local'=>$item['local'] ?? null,'federal'=>$item['federal'] ?? null,'relations'=>$item['relations'] ?? []],
            'operative'=>['municipality'=>$item['municipality'] ?? null,'name'=>$item['operativeName'] ?? null,
                'section_override'=>$item['override'] ?? null,'physical'=>$existing[$number] ?? null],
            'candidates'=>array_map(static fn($candidate)=>$candidate+['group_count'=>count($groups[$candidate['id']]),
                'individual'=>isset($groups[$candidate['id']][$number])],$candidates),
            'can_resolve'=>$canResolve,'criterion'=>$criterion,'token'=>$token,
            'scope'=>'La equivalencia operativa de esta edición es compartida entre organizaciones. El alta sólo afecta a la elección seleccionada.',
            'explanation'=>$canResolve ? (count($candidates)===1 ? 'Hay una coincidencia nominal única verificable. Confirma el destino y la justificación.' :
                'Hay varios municipios operativos con el mismo nombre. Selecciona explícitamente el ID correcto con respaldo documental.') :
                (!Auth::isSuperAdmin() ? 'La modificación del catálogo compartido requiere Superadministrador (permiso existente de catálogos).' :
                    ($candidates && !$compatible ? 'Los candidatos tienen conflictos adicionales con el archivo o el registro físico; quedan excluidos de la resolución.' :
                    'No hay evidencia suficiente para una equivalencia municipal controlada. Las relaciones oficiales o los datos físicos requieren revisión documental; no se modifican desde esta acción.'))];
        if ($action==='review') return $data;
        Authorization::requireOperation('catalogs.create');
        if (!$canResolve) throw new HttpError('Esta inconsistencia no admite una equivalencia controlada con la evidencia disponible.',422);
        if (($input['review_token'] ?? '')!==$token) throw new HttpError('Cambió la revisión o el contexto. Abre Revisar de nuevo.',409);
        $candidate=$input['candidate'] ?? null;
        if (!is_int($candidate) || !isset($groups[$candidate][$number])) throw new HttpError('Selecciona una equivalencia documentada sin conflictos físicos.',422);
        $reason=Values::text($input['justification'] ?? '',1000,true);
        if (mb_strlen($reason)<15) throw new HttpError('Escribe una justificación de al menos 15 caracteres.',422);
        if (($input['acknowledged'] ?? false)!==true) throw new HttpError('Confirma el número de secciones y el criterio antes de aplicar.',422);
        $selected=($input['group'] ?? false)===true ? $groups[$candidate] : [$number=>$groups[$candidate][$number]];
        if (($input['expected_count'] ?? null)!==count($selected)) throw new HttpError('Cambió el número de afectadas. Revisa la propuesta.',409);
        foreach ($selected as $row) {
            $current=$this->db->one('SELECT municipio FROM geo_territorial_areas WHERE id=? AND version=? FOR UPDATE',[$row['id'],$release['id']]);
            if (!$current || $current['municipio']!==$row['before']) throw new HttpError('Otra operación modificó la equivalencia. Revisa de nuevo.',409);
        }
        foreach ($selected as $row) $this->db->execute('UPDATE geo_territorial_areas SET municipio=? WHERE id=? AND version=?',[$candidate,$row['id'],$release['id']]);
        (new AuditService($this->db))->record($organization,$process,'equivalencia_secciones','geo_territorial_areas',(int)$item['id'],
            before:array_values($selected),after:['municipality'=>$candidate,'sections'=>array_column($selected,'code')],
            information:['justification'=>$reason,'criterion'=>$criterion,'official'=>$data['official'],
                'evidence'=>$data['candidates'],'edition'=>$release['version'],'group'=>($input['group'] ?? false)===true]);
        return ['resolved'=>count($selected),'message'=>'Equivalencia registrada y auditada. Recalcula la vista previa.'];
    }
}
