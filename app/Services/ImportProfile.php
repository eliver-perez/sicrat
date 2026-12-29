<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Auth;
use App\Repositories\{CommonRepository,PersonIdentityRepository};
use App\Services\Common\Values;

final class ImportProfile
{
    public const LABELS=[
        'name'=>'Nombre(s)','last_name'=>'Apellido paterno','last_name_2'=>'Apellido materno','code'=>'Código de Persona',
        'curp'=>'CURP','elector_key'=>'Clave de elector','birth_date'=>'Fecha de nacimiento','gender'=>'Género',
        'phone'=>'Teléfono 1','alternate_phone'=>'Teléfono 2','email'=>'Correo electrónico','street'=>'Calle',
        'exterior_number'=>'Número exterior','interior_number'=>'Número interior','neighborhood'=>'Colonia',
        'postal_code'=>'Código postal','locality'=>'Localidad','municipality'=>'Municipio','state'=>'Estado',
        'references'=>'Referencias','section'=>'Sección','federal_district'=>'Distrito federal','local_district'=>'Distrito local',
    ];

    public function __construct(private \PDO $db) {}

    public function templates(int $organization): array
    {
        $rows=(new CommonRepository($this->db))->rows('SELECT nombre,columnas FROM personas_plantillas
            WHERE organizacion=? AND usuario=? ORDER BY nombre',[$organization,Auth::id()]);
        $profiles=[];
        foreach ($rows as $row) $profiles[]=['name'=>$row['nombre'],'headers'=>json_decode($row['columnas'],true)];
        return $profiles;
    }

    public function save(array $batch,array $mapping,mixed $name): void
    {
        if ($name===null || $name==='') return;
        $headers=json_decode($batch['encabezados'],true,512,JSON_THROW_ON_ERROR);
        $columns=[];
        foreach ($mapping as $key=>$index) {
            $label=trim($headers[$index]);
            if ($label==='' || mb_strlen($label)>120) throw new \InvalidArgumentException('La plantilla requiere encabezados breves con nombre.');
            $columns[$key]=$label;
        }
        (new CommonRepository($this->db))->execute('INSERT INTO personas_plantillas(organizacion,usuario,nombre,columnas)
            VALUES (?,?,?,?) ON DUPLICATE KEY UPDATE columnas=VALUES(columnas)',
            [$batch['organizacion'],Auth::id(),Values::text($name,90),Values::json($columns)]);
    }

    public static function clean(array $data): array
    {
        foreach (['phone','alternate_phone'] as $key) {
            if (empty($data[$key])) continue;
            $digits=PersonEvidence::phone($data[$key]);
            if (!$digits) throw new \InvalidArgumentException('Teléfono incompleto. Revisa el formato.');
            $data[$key]=$digits;
        }
        foreach (['curp','elector_key'] as $key) {
            if (empty($data[$key])) continue;
            $data[$key]=mb_strtoupper(preg_replace('/[\s-]+/u','',$data[$key]));
            if (!PersonEvidence::valid(PersonIdentityService::FIELDS[$key][0],$data[$key])) {
                throw new \InvalidArgumentException("Formato inválido de $key. Revisa el dato original.");
            }
        }
        if (!empty($data['code'])) $data['code']=mb_strtoupper(trim($data['code']));
        if (isset($data['birth_date']) && preg_match('~^(\d{1,2})[/-](\d{1,2})[/-](\d{4})$~D',$data['birth_date'],$parts)) {
            $data['birth_date']=sprintf('%04d-%02d-%02d',$parts[3],$parts[2],$parts[1]);
        }
        if (!empty($data['gender'])) $data['gender']=match(PersonEvidence::canonical($data['gender'])) {
            'HOMBRE','MASCULINO'=>'H','MUJER','FEMENINO'=>'M',default=>$data['gender'],
        };
        return $data;
    }

    public function resolve(array $data): array
    {
        $catalog=new PersonIdentityRepository($this->db);
        $data=[...$data,...$catalog->importTerritory($data)];
        if (!empty($data['section']) && $data['section']!=='N/A') {
            $repo=new CommonRepository($this->db);
            $section=$repo->one('SELECT s.uuid,s.estado,e.estado entidad,s.distrito_local,s.distrito_federal
                FROM secciones_electorales s JOIN estados e ON e.id=s.estado WHERE s.id=?',[$catalog->sectionId($data['section'],$data['state'] ?? null)]);
            foreach (['local_district'=>'distrito_local','federal_district'=>'distrito_federal'] as $key=>$column) {
                if (!empty($data[$key]) && (!ctype_digit($data[$key]) || !$section[$column] || (int)$data[$key] !== (int)$section[$column])) {
                    throw new \InvalidArgumentException('Distrito incompatible o sin relación oficial con la sección.');
                }
            }
            if (!empty($data['state']) && !in_array(PersonEvidence::canonical($data['state']),[(string)$section['estado'],PersonEvidence::canonical($section['entidad'])],true)) {
                throw new \InvalidArgumentException('El estado y la sección no concuerdan.');
            }
            $data['section']=Values::uuidText($section['uuid']);
        } elseif (!empty($data['local_district']) || !empty($data['federal_district'])) {
            throw new \InvalidArgumentException('Falta la sección para validar el distrito.');
        }
        $data['coordinate_source']='importacion';
        return $data;
    }
}
