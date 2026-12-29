<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Auth\Authorization;
use App\Core\Auth;
use App\Core\HttpError;
use App\Services\Operations\OperationalTime;
use PDO;

class PersonImportRepository
{
    public const ACTIVE = '(b.expira_utc>? OR (b.expira_utc IS NULL AND b.expira_en>NOW()))';
    public function __construct(private PDO $db) {}
    public function connection(): PDO { return $this->db; }
    public function acquire(string $id): void
    {
        $statement = $this->db->prepare('SELECT GET_LOCK(?,5)');
        $statement->execute(['sicrat-import:' . $id]);
        if (!(int) $statement->fetchColumn()) throw new HttpError('La importación está siendo procesada. Intenta nuevamente.',409);
    }
    public function release(string $id): void
    {
        $statement = $this->db->prepare('SELECT RELEASE_LOCK(?)');
        $statement->execute(['sicrat-import:' . $id]);
    }
    public function firstPending(string $id, bool $forApplication = false): ?int
    {
        $sql = $forApplication ? "SELECT MIN(fila) FROM personas_importacion_filas WHERE importacion=? AND estado IN ('listo','invalido')"
            : "SELECT MIN(fila) FROM personas_importacion_filas WHERE importacion=? AND estado='pendiente'";
        $statement = $this->db->prepare($sql);
        $statement->execute([$id]);
        $value = $statement->fetchColumn();
        return $value === null || $value === false ? null : (int) $value;
    }
    public function organizationUuid(int $id): string
    {
        $statement = $this->db->prepare('SELECT uuid FROM organizaciones WHERE id=?');
        $statement->execute([$id]);
        return $statement->fetchColumn();
    }
    public function create(string $id, int $organization, array $headers, ?int $event = null): void
    {
        $now=OperationalTime::instant();
        $instant=OperationalTime::now($now);
        $expires=OperationalTime::now($now->add(new \DateInterval('PT24H')));
        $statement = $this->db->prepare('INSERT INTO personas_importaciones (id,organizacion,usuario,encabezados,evento,f_registro,expira_en,registro_utc,expira_utc) VALUES (?,?,?,?,?,?,?,?,?)');
        $statement->execute([$id,$organization,Auth::id(),json_encode($headers, JSON_THROW_ON_ERROR),$event,OperationalTime::local($instant),OperationalTime::local($expires),$instant,$expires]);
    }
    public function get(string $id, ?int $event = null): array
    {
        $statement = $this->db->prepare('SELECT b.* FROM personas_importaciones b WHERE b.id=? AND b.usuario=? AND b.evento <=> ? AND '.self::ACTIVE);
        $statement->execute([$id,Auth::id(),$event,OperationalTime::now()]);
        $import = $statement->fetch(PDO::FETCH_ASSOC);
        if (!$import) throw new HttpError('La importación no está disponible o expiró.',404);
        Authorization::assertOrganization((int) $import['organizacion']);
        $effective = (new PermissionRepository($this->db))->require(Auth::id() ?? 0,'personas.importar',Auth::processId());
        if (!$effective['super'] && !in_array('organizacion',$effective['scopes']['personas.importar'],true)) throw new HttpError('La importación requiere alcance de organización para revisar identidades y coincidencias.',403);
        return $import;
    }
    public function rows(string $id, int $after, int $limit = 100): array
    {
        $statement = $this->db->prepare('SELECT * FROM personas_importacion_filas WHERE importacion=? AND fila>? ORDER BY fila LIMIT ' . min(100, max(1,$limit)));
        $statement->execute([$id,$after]);
        return $statement->fetchAll(PDO::FETCH_ASSOC);
    }
    public function reviewRows(string $id,int $after): array
    {
        $statement=$this->db->prepare("SELECT * FROM personas_importacion_filas WHERE importacion=? AND fila>? AND estado IN ('pendiente','listo','decision','invalido','error') ORDER BY fila LIMIT 100");
        $statement->execute([$id,$after]);return $statement->fetchAll(PDO::FETCH_ASSOC);
    }
    public function automaticRows(string $id): array
    {
        $statement=$this->db->prepare("SELECT * FROM personas_importacion_filas WHERE importacion=? AND estado='listo' AND decision IS NULL AND resultado IS NULL ORDER BY fila LIMIT 100");
        $statement->execute([$id]);return $statement->fetchAll(PDO::FETCH_ASSOC);
    }
    public function addRow(string $id, int $number, array $values): void
    {
        $statement = $this->db->prepare('INSERT INTO personas_importacion_filas (importacion,fila,datos) VALUES (?,?,?)');
        $statement->execute([$id,$number,json_encode($values,JSON_THROW_ON_ERROR)]);
    }
    public function updateImport(string $id, array $fields): void
    {
        $sets = array_map(static fn ($column) => "$column=?", array_keys($fields));
        $statement = $this->db->prepare('UPDATE personas_importaciones SET ' . implode(',',$sets) . ' WHERE id=?');
        $statement->execute([...array_values($fields),$id]);
    }
    public function updateRow(string $id, int $number, array $fields): void
    {
        $sets = array_map(static fn ($column) => "$column=?", array_keys($fields));
        $statement = $this->db->prepare('UPDATE personas_importacion_filas SET ' . implode(',',$sets) . ' WHERE importacion=? AND fila=?');
        $statement->execute([...array_values($fields),$id,$number]);
    }
    public function fileMatches(string $id, int $number, array $fields, bool $approximate): array
    {
        $conditions = []; $params = [$id,$number];
        foreach (['curp','clave_elector','telefono','email'] as $column) {
            if (!$approximate && !in_array($column,['curp','clave_elector'],true)) continue;
            if (isset($fields[$column]) && $fields[$column] !== '') { $conditions[] = "$column=?"; $params[] = $fields[$column]; }
        }
        if ($approximate) {
            foreach (['telefono','telefono_alternativo'] as $column) {
                $digits=\App\Services\PersonEvidence::phone($fields[$column] ?? '');
                if ($digits!=='') { $conditions[]='telefono_busqueda=?'; $params[]=$digits; }
            }
        }
        if ($approximate && isset($fields['nombre_completo']) && $fields['nombre_completo'] !== '') { $conditions[]='nombre_busqueda=?'; $params[]=$fields['nombre_completo']; }
        if ($conditions === []) return [];
        $statement = $this->db->prepare('SELECT fila,curp,clave_elector,nombre_completo,telefono,email FROM personas_importacion_filas WHERE importacion=? AND fila<? AND (' . implode(' OR ',$conditions) . ') ORDER BY fila LIMIT 20');
        $statement->execute($params);
        return $statement->fetchAll(PDO::FETCH_ASSOC);
    }
    public function summary(string $id): array
    {
        $statement = $this->db->prepare('SELECT estado,COUNT(*) cantidad FROM personas_importacion_filas WHERE importacion=? GROUP BY estado');
        $statement->execute([$id]);
        $summary = array_fill_keys(['pendiente','listo','decision','invalido','nuevo','vinculado','completado','omitido','rechazado','error'],0);
        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) $summary[$row['estado']] = (int) $row['cantidad'];
        return $summary;
    }
    public function plannedSummary(string $id): array
    {
        $statement = $this->db->prepare("SELECT CASE
            WHEN estado IN ('nuevo','vinculado','completado','omitido','rechazado','error') THEN 'processed'
            WHEN estado='invalido' THEN 'rejected'
            WHEN estado='pendiente' THEN 'pending'
            WHEN estado='decision' THEN 'unresolved'
            ELSE COALESCE(JSON_UNQUOTE(JSON_EXTRACT(decision, '$.action')), 'new')
            END accion, COUNT(*) cantidad
            FROM personas_importacion_filas WHERE importacion=? GROUP BY accion");
        $statement->execute([$id]);
        $summary = array_fill_keys(['new','existing','fill','skip','rejected','pending','unresolved','processed'],0);
        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) $summary[$row['accion']] = (int) $row['cantidad'];
        return $summary;
    }

    public function sourceResult(string $id, int $row): ?array
    {
        $statement = $this->db->prepare('SELECT resultado FROM personas_importacion_filas WHERE importacion=? AND fila=?');
        $statement->execute([$id,$row]);
        $value = $statement->fetchColumn();
        return $value ? json_decode($value,true,512,JSON_THROW_ON_ERROR) : null;
    }
    public function remove(string $id): void
    {
        $statement = $this->db->prepare('DELETE FROM personas_importaciones WHERE id=?');
        $statement->execute([$id]);
    }
    public function purgeExpired(int $limit=1): void
    {
        $statement=$this->db->prepare('DELETE FROM personas_importaciones WHERE expira_utc<=? OR (expira_utc IS NULL AND expira_en<=NOW()) LIMIT '.max(1,$limit));
        $statement->execute([OperationalTime::now()]);
    }
}
