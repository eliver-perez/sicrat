<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Services\Operations\OperationalTime;

use App\Auth\Authorization;
use App\Core\HttpError;
use PDO;

class PersonIdentityRepository
{
    public function __construct(private PDO $db) {}
    public function connection(): PDO { return $this->db; }

    public function organization(string $uuid): int
    {
        $statement = $this->db->prepare('SELECT id FROM organizaciones WHERE uuid = ?');
        $statement->execute([$uuid]);
        $id = $statement->fetchColumn();
        if ($id === false) throw new HttpError('La organización no está disponible.', 404);
        Authorization::assertOrganization((int) $id);
        return (int) $id;
    }

    public function person(string $uuid, bool $lock = false): array
    {
        $statement = $this->db->prepare('SELECT p.*, o.uuid organizacion_uuid, s.uuid seccion_uuid,s.seccion seccion_numero,(SELECT g.genero FROM generos g WHERE g.id=p.genero) genero_nombre FROM personas p JOIN organizaciones o ON o.id=p.organizacion LEFT JOIN secciones_electorales s ON s.id=p.seccion WHERE p.fusionada_en IS NULL AND p.uuid=?' . ($lock ? ' FOR UPDATE' : ''));
        $statement->execute([$uuid]);
        $person = $statement->fetch(PDO::FETCH_ASSOC);
        if (!$person) throw new HttpError('La persona no está disponible.', 404);
        Authorization::assertOrganization((int) $person['organizacion']);
        return $person;
    }

    public function sectionId(string $value, ?string $state = null): int
    {
        if (ctype_digit($value)) {
            $parameters=[(int)$value];
            $sql='SELECT s.id FROM secciones_electorales s JOIN estados e ON e.id=s.estado WHERE s.seccion=?';
            if ($state!==null && trim($state)!=='') {
                $sql.=ctype_digit($state) ? ' AND e.id=?' : ' AND e.estado=?';
                $parameters[]=trim($state);
            }
            if (\App\Core\Auth::processId()) {
                $sql.=' AND EXISTS (SELECT 1 FROM secciones_procesos sp WHERE sp.seccion=s.id AND sp.proceso=? AND sp.activo=1)';
                $parameters[]=\App\Core\Auth::processId();
            }
            $statement = $this->db->prepare($sql.' LIMIT 2');
            $statement->execute($parameters);
            $ids = $statement->fetchAll(PDO::FETCH_COLUMN);
            if (count($ids) !== 1) throw new \InvalidArgumentException('La sección no existe o corresponde a varios estados. Selecciónala desde la ficha.');
            return (int) $ids[0];
        }
        if (!is_uuid($value)) throw new \InvalidArgumentException('La sección no es válida.');
        $statement = $this->db->prepare('SELECT id FROM secciones_electorales WHERE uuid=?');
        $statement->execute([hex2bin(str_replace('-', '', $value))]);
        $id = $statement->fetchColumn();
        if ($id === false) throw new \InvalidArgumentException('La sección no existe.');
        return (int) $id;
    }

    public function genderExists(string $value): bool
    {
        $statement = $this->db->prepare('SELECT 1 FROM generos WHERE id=?');
        $statement->execute([$value]);
        return (bool) $statement->fetchColumn();
    }

    public function neighborhoodLocality(int $value): ?int
    {
        $statement = $this->db->prepare('SELECT localidad FROM colonias WHERE id=?');
        $statement->execute([$value]);
        $result = $statement->fetchColumn();
        return $result === false ? null : (int) $result;
    }

    public function territory(?int $locality, ?int $neighborhood): ?array
    {
        $statement = $this->db->prepare('SELECT c.colonia neighborhood,l.id locality,l.localidad,m.id municipality,
            m.municipio,e.id state,e.estado FROM localidades l
            JOIN municipios m ON m.id=l.municipio JOIN estados e ON e.id=m.estado
            LEFT JOIN colonias c ON c.id=? AND c.localidad=l.id WHERE l.id=?');
        $statement->execute([$neighborhood, $locality]);
        return $statement->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    public function importTerritory(array $data): array
    {
        $locality = trim((string) ($data['locality'] ?? ''));
        $neighborhood = trim((string) ($data['neighborhood'] ?? ''));
        $state = trim((string) ($data['state'] ?? ''));
        $municipality = trim((string) ($data['municipality'] ?? ''));
        if (!empty($data['section']) && $data['section']!=='N/A') {
            $statement=$this->db->prepare('SELECT estado FROM secciones_electorales WHERE id=?');
            $statement->execute([$this->sectionId($data['section'],$state)]);
            $state=(string)$statement->fetchColumn();
        }
        if ($locality==='' && $neighborhood==='') return [];
        $select = 'SELECT l.id locality, c.id neighborhood FROM localidades l
            JOIN municipios m ON m.id=l.municipio JOIN estados e ON e.id=m.estado ';
        $select .= $neighborhood==='' ? 'LEFT JOIN colonias c ON 1=0' : 'JOIN colonias c ON c.localidad=l.id';
        $criteria = [];
        $parameters = [];
        foreach ([[$locality,'l.id','l.localidad'],[$neighborhood,'c.id','c.colonia'],[$municipality,'m.id','m.municipio'],[$state,'e.id','e.estado']] as [$value,$id,$name]) {
            if ($value==='') continue;
            $criteria[] = (ctype_digit($value) ? $id : $name).'=?';
            $parameters[] = $value;
        }
        $query = $select.' WHERE '.implode(' AND ',$criteria);
        $statement = $this->db->prepare($query.' LIMIT 2');
        $statement->execute($parameters);
        $rows = $statement->fetchAll(PDO::FETCH_ASSOC);
        $postal = trim((string) ($data['postal_code'] ?? ''));
        if (count($rows)>1 && $postal!=='') {
            $statement = $this->db->prepare($query.' AND (l.codigo_postal=? OR c.codigo_postal=?
                OR EXISTS (SELECT 1 FROM codigos_postales cp WHERE cp.localidad=l.id AND cp.codigo_postal=?
                    AND (cp.colonia IS NULL OR cp.colonia=c.id))) LIMIT 2');
            $statement->execute([...$parameters,$postal,$postal,$postal]);
            $rows = $statement->fetchAll(PDO::FETCH_ASSOC);
        }
        if (count($rows)!==1) {
            throw new \InvalidArgumentException('La localidad o colonia no se identifica de forma única. Revisa el nombre, municipio y estado.');
        }
        return $rows[0];
    }

    public function policy(int $organization, bool $lock = false): array
    {
        Authorization::assertOrganization($organization);
        $statement = $this->db->prepare('SELECT curp_unica, clave_elector_unica FROM organizaciones WHERE id=?' . ($lock ? ' FOR UPDATE' : ''));
        $statement->execute([$organization]);
        return $statement->fetch(PDO::FETCH_ASSOC);
    }

    public function setPolicy(int $organization, int $curp, int $key): void
    {
        $statement = $this->db->prepare('UPDATE organizaciones SET curp_unica=?, clave_elector_unica=?, f_actualizacion=?,actualizacion_utc=? WHERE id=?');
        $before = $this->policy($organization);
        $instant = OperationalTime::now();
        $statement->execute([$curp,$key,OperationalTime::local($instant),$instant,$organization]);
        $this->audit($organization,null,'configurar','identidad_politica',$organization,$before,['curp_unica'=>$curp,'clave_elector_unica'=>$key],$instant);
    }

    public function mapSettings(int $organization): array
    {
        $statement=$this->db->prepare('SELECT latitud latitude,longitud longitude,zoom,fecha_utc FROM organizaciones_mapa WHERE organizacion=?');
        $statement->execute([$organization]);
        $row=$statement->fetch(PDO::FETCH_ASSOC);
        return $row ? ['latitude'=>(float)$row['latitude'],'longitude'=>(float)$row['longitude'],'zoom'=>(int)$row['zoom'],'updated_at_utc'=>OperationalTime::iso($row['fecha_utc'])] : ['latitude'=>23.6345,'longitude'=>-102.5528,'zoom'=>5,'updated_at_utc'=>null];
    }

    public function setMapSettings(int $organization, array $settings): void
    {
        $before=$this->mapSettings($organization);
        $instant = OperationalTime::now();
        $statement=$this->db->prepare('INSERT INTO organizaciones_mapa (organizacion,latitud,longitud,zoom,editado_por,fecha,fecha_utc) VALUES (?,?,?,?,?,?,?) ON DUPLICATE KEY UPDATE latitud=VALUES(latitud),longitud=VALUES(longitud),zoom=VALUES(zoom),editado_por=VALUES(editado_por),fecha=VALUES(fecha),fecha_utc=VALUES(fecha_utc)');
        $statement->execute([$organization,$settings['latitude'],$settings['longitude'],$settings['zoom'],\App\Core\Auth::id(),OperationalTime::local($instant),$instant]);
        $this->audit($organization,null,'configurar','organizaciones_mapa',$organization,$before,$settings,$instant);
    }

    public function matches(int $organization, array $fields, bool $approximate, ?int $exclude = null): array
    {
        $lookups = array_intersect_key($fields,array_flip(['curp','clave_elector','codigo_persona']));
        if ($approximate) {
            $lookups['email']=$fields['email'] ?? null;
            $lookups['nombre_busqueda']=\App\Services\PersonEvidence::canonical(implode(' ',array_filter([
                $fields['nombre'] ?? '',$fields['paterno'] ?? '',$fields['materno'] ?? '',
            ])));
        }
        $queries=$params=[];
        $lookup=static function (string $column,string $value) use (&$queries,&$params,$organization): void {
            $queries[]="SELECT id FROM personas WHERE organizacion=? AND $column=? AND fusionada_en IS NULL";
            array_push($params,$organization,$value);
        };
        foreach ($lookups as $column=>$value) {
            if ($value!==null && $value!=='') $lookup($column,$value);
        }
        if ($approximate) {
            foreach (['telefono','telefono_alternativo'] as $phone) {
                $digits=\App\Services\PersonEvidence::phone($fields[$phone] ?? '');
                if ($digits==='') continue;
                $lookup('telefono_busqueda',$digits);
                $lookup('telefono_alternativo_busqueda',$digits);
            }
        }
        if (!$queries) return [];
        // Consultas separadas permiten usar cada índice aun con nombres y teléfonos compartidos.
        $candidates=implode(' UNION ',$queries);
        $sql="SELECT p.id,p.uuid,p.codigo_persona,p.nombre,p.paterno,p.materno,p.curp,p.clave_elector,
            p.telefono,p.telefono_alternativo,p.f_nacimiento,p.seccion,p.email,d.calle,d.numero_exterior,d.colonia,d.codigo_postal
            FROM ($candidates) hits JOIN personas p ON p.id=hits.id
            LEFT JOIN personas_domicilios d ON d.id=(SELECT a.id FROM personas_domicilios a WHERE a.persona=p.id
                ORDER BY a.principal DESC,a.id LIMIT 1) WHERE p.organizacion=?";
        $params[]=$organization;
        if ($exclude!==null) {
            $sql.=' AND p.id<>?';
            $params[]=$exclude;
        }
        [$scope,$scopeParams]=(new ScopeRepository($this->db))->predicate('personas.ver',\App\Core\Auth::processId());
        $sql.=" AND ($scope)";
        array_push($params,...$scopeParams);
        $priority=[];
        foreach (['codigo_persona','curp','clave_elector'] as $key) {
            if (!empty($fields[$key])) {
                $priority[]="p.$key=?";
                $params[]=$fields[$key];
            }
        }
        $order=$priority ? 'CASE WHEN '.implode(' OR ',$priority).' THEN 0 ELSE 1 END, p.id' : 'p.id';
        $statement=$this->db->prepare($sql.' ORDER BY '.$order.' LIMIT 21');
        $statement->execute($params);
        return $statement->fetchAll(PDO::FETCH_ASSOC);
    }

    public function identifierExists(int $organization, string $column, string $value, ?int $exclude): bool
    {
        if (!in_array($column, ['curp', 'clave_elector'], true)) throw new \InvalidArgumentException('Campo inválido.');
        $statement = $this->db->prepare("SELECT 1 FROM personas WHERE organizacion=? AND fusionada_en IS NULL AND $column=? AND id<>? LIMIT 1 FOR UPDATE");
        $statement->execute([$organization, $value, $exclude ?? 0]);
        return (bool) $statement->fetchColumn();
    }

    public function insert(array $fields,?string $instant=null): int
    {
        $instant ??= OperationalTime::now();
        $fields += ['f_registro'=>OperationalTime::local($instant),'registro_utc'=>$instant];
        $columns = array_keys($fields);
        $statement = $this->db->prepare('INSERT INTO personas (' . implode(',', $columns) . ') VALUES (' . implode(',', array_fill(0, count($columns), '?')) . ')');
        $statement->execute(array_values($fields));
        $id = (int) $this->db->lastInsertId();
        $this->audit((int) $fields['organizacion'], null, 'alta', 'personas', $id, null, $fields,$instant);
        return $id;
    }

    public function update(int $id, array $fields,?string $instant=null): void
    {
        if ($fields === []) return;
        $beforeStatement = $this->db->prepare('SELECT * FROM personas WHERE id=?'); $beforeStatement->execute([$id]); $before = $beforeStatement->fetch(PDO::FETCH_ASSOC);
        $instant ??= OperationalTime::now();
        $sets = array_map(static fn (string $column): string => $column . '=?', array_keys($fields));
        $statement = $this->db->prepare('UPDATE personas SET ' . implode(',', $sets) . ', f_actualizacion=?,actualizacion_utc=? WHERE id=?');
        $statement->execute([...array_values($fields),OperationalTime::local($instant),$instant,$id]);
        $this->audit((int) $before['organizacion'], null, 'editar', 'personas', $id, array_intersect_key($before,$fields), $fields,$instant);
    }

    public function address(int $person, bool $lock = false): ?array
    {
        $statement = $this->db->prepare('SELECT * FROM personas_domicilios WHERE persona=? ORDER BY principal DESC,id LIMIT 1' . ($lock ? ' FOR UPDATE' : ''));
        $statement->execute([$person]);
        return $statement->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    public function saveAddress(int $person, array $fields, ?array $previous,?string $instant=null): void
    {
        $instant ??= OperationalTime::now();
        $fields['actualizacion_utc']=$instant;
        $columns = array_keys($fields);
        if ($previous) {
            $statement = $this->db->prepare('UPDATE personas_domicilios SET ' . implode(',', array_map(static fn ($column) => "$column=?", $columns)) . ' WHERE id=?');
            $statement->execute([...array_values($fields), $previous['id']]);
        } else {
            $statement = $this->db->prepare('INSERT INTO personas_domicilios (persona,' . implode(',', $columns) . ') VALUES (?,' . implode(',', array_fill(0, count($columns), '?')) . ')');
            $statement->execute([$person, ...array_values($fields)]);
        }
        $organizationStatement = $this->db->prepare('SELECT organizacion FROM personas WHERE id=?'); $organizationStatement->execute([$person]);
        $this->audit((int) $organizationStatement->fetchColumn(),null,'domicilio','personas',$person,$previous,$fields,$instant);
    }

    public function participations(int $person): array
    {
        $sql = 'SELECT pp.activo,pp.f_registro,pp.registro_utc,pp.f_actualizacion,pp.actualizacion_utc,pe.id,pe.uuid,pe.proceso,pe.estatus FROM personas_procesos pp JOIN procesos_electorales pe ON pe.id=pp.proceso WHERE pp.persona=?';
        $params = [$person];
        if (!\App\Core\Auth::isSuperAdmin()) {
            $sql .= ' AND EXISTS (SELECT 1 FROM usuarios_procesos up JOIN usuarios u ON u.id=up.usuario WHERE up.proceso=pe.id AND up.usuario=? AND up.activo=1 AND up.f_baja IS NULL AND u.organizacion=pe.organizacion)';
            $params[] = \App\Core\Auth::id();
        }
        $statement = $this->db->prepare($sql . ' ORDER BY pe.proceso, pe.id');
        $statement->execute($params);
        return $statement->fetchAll(PDO::FETCH_ASSOC);
    }

    public function participate(int $person, int $process, int $active,?string $instant=null): void
    {
        $repository = new CommonRepository($this->db);
        $repository->transaction(function () use ($person,$process,$active,$repository,$instant) {
            $before = $repository->one('SELECT activo FROM personas_procesos WHERE persona=? AND proceso=?',[$person,$process]);
            $organization = (int) $repository->one('SELECT organizacion FROM personas WHERE id=?',[$person])['organizacion'];
            $instant ??= OperationalTime::now();
            $statement = $this->db->prepare('INSERT INTO personas_procesos (persona,proceso,activo,f_registro,registro_utc) VALUES (?,?,?,?,?) ON DUPLICATE KEY UPDATE activo=VALUES(activo),f_actualizacion=VALUES(f_registro),actualizacion_utc=VALUES(registro_utc)');
            $statement->execute([$person,$process,$active,OperationalTime::local($instant),$instant]);
            $this->audit($organization,$process,'participacion','personas',$person,$before,['activo'=>$active],$instant);
        });
    }

    private function audit(int $organization, ?int $process, string $action, string $entity, int $record, mixed $before, mixed $after,?string $instant=null): void
    {
        (new \App\Services\Common\AuditService(new CommonRepository($this->db)))->record($organization,$process,$action,$entity,$record,$before,$after,instant:$instant);
    }
}
