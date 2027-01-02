<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\HttpError;
use App\Repositories\CommonRepository;

/** Destinos operativos de una edición; las relaciones originales siguen siendo evidencia INE. */
final class SectionEquivalences
{
    public function __construct(private CommonRepository $db) {}

    public static function scope(array $item): string
    {
        return 'relacion:'.hash('sha256',serialize(array_map(static fn($relations)=>array_map(
            static fn($r)=>[$r['code'],$r['destination']],$relations),$item['relations'] ?? [])));
    }

    public function apply(array $catalog,int $version): array
    {
        $resolutions=array_column($this->db->rows('SELECT * FROM geo_secciones_resoluciones WHERE version=?',[$version]),null,'alcance');
        $cities=array_column($this->db->rows('SELECT m.id,m.municipio,e.estado FROM municipios m JOIN estados e ON e.id=m.estado'),null,'id');
        foreach ($catalog as &$item) {
            $resolution=$resolutions['seccion:'.$item['id']] ?? (empty($item['override']) ? ($resolutions[self::scope($item)] ?? null) : null);
            if (!$resolution) continue;
            $item['resolution']=$resolution;
            $item['municipality']=$resolution['municipio']===null ? null : (int)$resolution['municipio'];
            $city=$cities[$item['municipality'] ?? 0] ?? [];
            $item['operativeName']=$city['municipio'] ?? null;
            $item['stateName']=$city['estado'] ?? null;
            $item['operativeLocal']=$resolution['distrito_local']===null ? null : (int)$resolution['distrito_local'];
            $item['operativeFederal']=$resolution['distrito_federal']===null ? null : (int)$resolution['distrito_federal'];
        }
        unset($item);
        return $catalog;
    }

    public function options(int $state,int $version): array
    {
        $cities=$this->db->rows('SELECT m.id,m.municipio name,m.clave code,(SELECT COUNT(*) FROM secciones_electorales s WHERE s.municipio=m.id) sections FROM municipios m WHERE m.estado=? ORDER BY m.municipio,m.clave,m.id',[$state]);
        $names=array_count_values(array_column($cities,'name'));$ordinal=[];
        foreach ($cities as &$city) {
            $city['id']=(int)$city['id'];
            $city['label']=$city['name'].($city['code'] ? ' · Clave '.$city['code'] : '');
            if ($names[$city['name']]>1) {
                $ordinal[$city['name']]=($ordinal[$city['name']] ?? 0)+1;
                $city['label'].=' · Registro '.$ordinal[$city['name']].' de '.$names[$city['name']].' · '.$city['sections'].' secciones operativas';
            }
        }
        unset($city);
        // Los distritos operativos son números, no IDs de otra tabla. Se validan en la edición autorizada.
        $options=['municipality'=>$cities,'local'=>[],'federal'=>[]];
        foreach ($this->db->rows("SELECT tipo,clave,nombre FROM geo_territorial_areas WHERE version=? AND tipo IN ('distrito_local','distrito_federal') ORDER BY clave",[$version]) as $row) {
            if (!ctype_digit($row['clave']) || (int)$row['clave']<1 || (int)$row['clave']>32767) continue;
            $key=$row['tipo']==='distrito_local' ? 'local' : 'federal';
            $options[$key][]=['id'=>(int)$row['clave'],'label'=>$row['clave'].' · '.$row['nombre']];
        }
        return $options;
    }

    public static function values(array $input,array $options): array
    {
        $values=[];
        foreach (['municipality','local','federal'] as $key) {
            $value=$input[$key] ?? null;
            if ($value!==null && (!is_int($value) || !in_array($value,array_column($options[$key],'id'),true))) {
                throw new HttpError('Selecciona un municipio y distritos válidos de la entidad y edición autorizadas.',422);
            }
            $values[$key]=$value;
        }
        return $values;
    }

    public static function physicalConflict(?array $old,array $values): bool
    {
        if (!$old) return false;
        foreach (['municipio'=>'municipality','distrito_local'=>'local','distrito_federal'=>'federal'] as $field=>$key) {
            if ($old[$field]!==null && ($values[$key]===null || (int)$old[$field]!==$values[$key])) return true;
        }
        return false;
    }
}
