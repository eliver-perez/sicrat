<?php
declare(strict_types=1);

namespace App\Services;

use App\Repositories\CommonRepository;
use App\Services\Common\{Values,AuditService};
use App\Core\HttpError;
use InvalidArgumentException;

final class PostalMerge
{
    public function __construct(private CommonRepository $db) {}

    public function run(array $input): array
    {
        $kind=$input['kind'] ?? '';
        [$table,$column]=PostalCatalog::table($kind);
        $ids=array_unique(array_map(fn($id)=>Values::integer($id),$input['ids'] ?? []));
        sort($ids);
        $target=Values::integer($input['target'] ?? 0);
        if (count($ids)<2 || count($ids)>50 || !in_array($target,$ids,true)) throw new InvalidArgumentException('Elige de 2 a 50 registros y un principal.');
        return $this->db->transaction(function () use ($input,$kind,$table,$column,$ids,$target) {
            $marks=implode(',',$ids);
            $rows=$this->db->rows("SELECT * FROM $table WHERE id IN ($marks) AND activo=1 ORDER BY id FOR UPDATE");
            $cities=array_unique(array_column($rows,'municipio'));
            if (count($rows)!==count($ids) || count($cities)!==1 || !$cities[0]) throw new InvalidArgumentException('Elige registros activos del mismo municipio.');
            $byId=array_column($rows,null,'id');
            $keep=$byId[$target];
            $sources=implode(',',array_diff($ids,[$target]));
            $result=$keep;
            foreach ([$column,'codigo_postal',...($kind==='colonia' ? ['localidad'] : [])] as $field) {
                $choice=$input['keep'][$field] ?? $target;
                if (!isset($byId[$choice])) throw new InvalidArgumentException('Selecciona el origen de cada campo.');
                $result[$field]=$byId[$choice][$field];
            }
            $result['normalizado']=PostalCatalog::key($result[$column]);
            $different=count(array_unique(array_column($rows,'codigo_postal'),SORT_STRING))>1;
            $refs=$this->db->one("SELECT COUNT(*) domicilios FROM personas_domicilios WHERE $column IN ($sources)");
            $refs+=$this->db->one("SELECT COUNT(*) codigos FROM codigos_postales WHERE $column IN ($sources)");
            if ($kind==='localidad') {
                $refs+=$this->db->one("SELECT COUNT(*) colonias FROM colonias WHERE localidad IN ($sources)");
                $refs['collisions']=$this->db->rows("SELECT GROUP_CONCAT(id ORDER BY id) ids,colonia,codigo_postal
                    FROM colonias WHERE localidad IN ($marks) GROUP BY colonia,codigo_postal HAVING COUNT(DISTINCT localidad)>1");
            } else {
                $refs+=$this->db->one("SELECT COUNT(*) postales FROM geografia_postal WHERE colonia IN ($sources)");
                if ($result['localidad'] && $this->db->one("SELECT id FROM personas_domicilios WHERE colonia IN ($marks) AND localidad IS NOT NULL AND localidad<>? LIMIT 1",[$result['localidad']])) {
                    throw new InvalidArgumentException('Conserva la localidad vacía o concilia primero las localidades vinculadas.');
                }
            }
            $token=hash('sha256',Values::json([$rows,$result,$refs]));
            $preview=['references'=>$refs,'result'=>$result,'different'=>$different,'token'=>$token];
            if (empty($input['confirm'])) return $preview;
            if (!hash_equals($token,(string)($input['token'] ?? ''))) throw new HttpError('Cambió la comparación. Vuelve a revisar.',409);
            $reason=Values::text($input['reason'] ?? '',500,!$different);
            if (!empty($refs['collisions'])) throw new InvalidArgumentException('Fusiona primero las colonias coincidentes que aparecen en la vista previa.');
            $this->db->execute("UPDATE personas_domicilios SET $column=? WHERE $column IN ($sources)",[$target]);
            $this->db->execute("UPDATE codigos_postales SET $column=? WHERE $column IN ($sources)",[$target]);
            if ($kind==='localidad') {
                $this->db->execute("UPDATE colonias SET localidad=? WHERE localidad IN ($sources)",[$target]);
            } else {
                $this->db->execute("UPDATE geografia_postal SET colonia=?,revision='Fusión administrativa' WHERE colonia IN ($sources)",[$target]);
                $this->db->execute('UPDATE codigos_postales SET localidad=?,municipio=? WHERE colonia=?',[$result['localidad'],$cities[0],$target]);
            }
            $this->db->execute("UPDATE geografia_alias SET destino=? WHERE tipo=? AND destino IN ($sources)",[$target,$kind]);
            // Reutiliza el archivo 011. Libera la identidad de los secundarios antes de cambiar el principal.
            foreach ($rows as $row) {
                if ($row['id']==$target) continue;
                $this->db->execute('INSERT INTO geografia_fusiones(tabla,origen,destino,datos_originales,fecha) VALUES(?,?,?,?,NOW())',
                    [$table,$row['id'],$target,Values::json($row)]);
                $this->db->execute("UPDATE $table SET activo=0,$column=? WHERE id=?",['Fusionado #'.$row['id'],$row['id']]);
            }
            $this->db->execute("UPDATE $table SET $column=?,codigo_postal=?,normalizado=?".($kind==='colonia' ? ',localidad=?' : '').' WHERE id=?',
                [$result[$column],$result['codigo_postal'],$result['normalizado'],...($kind==='colonia' ? [$result['localidad']] : []),$target]);
            if ($kind==='colonia') {
                $this->db->execute("UPDATE geografia_postal SET revision='Diferencia tras fusión' WHERE colonia=? AND (nombre<>? OR cp<>?)",
                    [$target,$result['colonia'],$result['codigo_postal'] ?? '']);
            }
            (new AuditService($this->db))->record(null,null,'fusionar',$table,$target,$rows,$result,['motivo'=>$reason,'referencias'=>$refs]);
            return $preview+['merged'=>true];
        });
    }
}
