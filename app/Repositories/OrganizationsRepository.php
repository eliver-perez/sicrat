<?php

declare(strict_types=1);

namespace App\Repositories;

use PDO;
use App\Auth\Authorization;
use App\Services\Operations\OperationalTime;

class OrganizationsRepository
{
    public function __construct(private PDO $db) {
    }

    public function getConnection() : PDO {
        return $this->db;
    }

    public function getAll(array $data): array {
        $sql = "
            SELECT
                o.id,
                o.uuid,
                o.organizacion,
                o.contacto,
                o.telefono,
                o.email,
                o.activo,
                COALESCE(r.nombre, 'N/D') registro,
                COALESCE(DATE_FORMAT(o.f_registro, '%d/%m/%Y %r'), '') f_registro,
                o.registro_utc,
                o.actualizacion_utc
            FROM organizaciones o
                LEFT JOIN usuarios r
                    ON o.registro = r.id
            WHERE 1 = 1
        ";

        $params = [];

        $organization = Authorization::scopeOrganizationId();
        if ($organization !== null) {
            $sql .= ' AND o.id = :organizacion';
        }

        $fields = ['o.organizacion', 'o.contacto', 'o.telefono', 'o.email', 'r.nombre'];

        $conditions = [];
        $params = [];

        foreach ($fields as $i => $field) {
            $param = "search_$i";
            $conditions[] = "$field LIKE :$param";
            $params[$param] = '%' . $data['search'] . '%';
        }

        $sql .= " AND (" . implode(' OR ', $conditions) . ")";

        $sql .= "
            ORDER BY o.organizacion, o.id ASC
            LIMIT :limit OFFSET :offset
        ";

        $stmt = $this->db->prepare($sql);
        if ($organization !== null) {
            $stmt->bindValue(':organizacion', $organization, PDO::PARAM_INT);
        }

        foreach ($params as $key => $value) {
            $stmt->bindValue(':' . $key, $value, PDO::PARAM_STR);
        }

        $stmt->bindValue(':limit', $data['limit'], PDO::PARAM_INT);
        $stmt->bindValue(':offset', $data['offset'], PDO::PARAM_INT);

        $stmt->execute();

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function getOrganizationId($data): ?int {
        $stmt = $this->db->prepare("
            SELECT id
            FROM organizaciones
            WHERE uuid = :uuid
            LIMIT 1");
        $stmt->bindValue(':uuid', $data['uuid'], PDO::PARAM_LOB);
        $stmt->execute();
        $id = $stmt->fetchColumn();

        if ($id !== false) {
            Authorization::assertOrganization((int) $id);
        }
        return $id !== false ? (int) $id : null;
    }

    public function insertOrganization(array $data, string $instant): int {
        $stmt = $this->db->prepare("
            INSERT INTO organizaciones (
                uuid,
                organizacion,
                contacto,
                telefono,
                email,
                activo,
                registro,
                f_registro,
                registro_utc
            ) VALUES (
                :uuid,
                :organizacion,
                :contacto,
                :telefono,
                :email,
                :activo,
                :registro,
                :fecha_local,
                :fecha_utc
            )
        ");

        $stmt->bindValue(':uuid', $data['uuid'], PDO::PARAM_LOB);
        $stmt->bindValue(':organizacion', $data['organization'], PDO::PARAM_STR);
        $stmt->bindValue(':contacto', $data['contact'], PDO::PARAM_STR);
        $stmt->bindValue(':telefono', $data['phone'], PDO::PARAM_STR);
        $stmt->bindValue(':email', $data['email'], PDO::PARAM_STR);
        $stmt->bindValue(':activo', $data['active'], PDO::PARAM_INT);
        $stmt->bindValue(':registro', $data['uid'], PDO::PARAM_INT);
        $stmt->bindValue(':fecha_local', OperationalTime::local($instant), PDO::PARAM_STR);
        $stmt->bindValue(':fecha_utc', $instant, PDO::PARAM_STR);
        $stmt->execute();

        return (int) $this->db->lastInsertId();
    }

    public function getOrganizationData(array $data): ?array {
        $this->getOrganizationId($data);
        $sql = "
            SELECT
                o.id,
                o.uuid,
                o.organizacion,
                o.contacto,
                o.telefono,
                o.email,
                o.activo,
                COALESCE(r.nombre, 'N/D') registro,
                COALESCE(DATE_FORMAT(o.f_registro, '%d/%m/%Y %r'), '') f_registro,
                o.registro_utc,
                o.actualizacion_utc
            FROM organizaciones o
                LEFT JOIN usuarios r
                    ON o.registro = r.id
            WHERE o.uuid = :uuid
        ";

        $stmt = $this->db->prepare($sql);
        $stmt->bindParam(':uuid', $data['uuid'], PDO::PARAM_LOB);
        $stmt->execute();

        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }
    
    public function getOrganizationProcesses(array $data) {
        $this->getOrganizationId($data);
        $sql = "
            SELECT
                pe.id,
                pe.uuid,
                o.organizacion,
                pe.proceso,
                te.tipo,
                ce.caracter,
                COALESCE(DATE_FORMAT(pe.f_eleccion, '%d/%m/%Y %r'), '') f_eleccion,
                COALESCE(DATE_FORMAT(pe.f_inicio, '%d/%m/%Y %r'), '') f_inicio,
                COALESCE(DATE_FORMAT(pe.f_fin, '%d/%m/%Y %r'), '') f_fin,
                pe.estatus,
                COALESCE(r.nombre, 'N/D') registro,
                COALESCE(DATE_FORMAT(pe.f_registro, '%d/%m/%Y %r'), '') f_registro,
                pe.registro_utc,
                pe.actualizacion_utc
            FROM procesos_electorales pe
                INNER JOIN organizaciones o
                    ON pe.organizacion = o.id
                INNER JOIN tipos_eleccion te
                    ON pe.tipo = te.id
                INNER JOIN caracter_eleccion ce
                    ON pe.caracter = ce.id
                LEFT JOIN usuarios r
                    ON pe.registro = r.id
            WHERE o.uuid = :uuid
        ";

        $process = Authorization::scopeProcessId();
        if ($process !== null) {
            $sql .= ' AND pe.id = :proceso';
        }
        $sql .= ' ORDER BY pe.proceso, pe.id LIMIT :limit OFFSET :offset';
        $stmt = $this->db->prepare($sql);
        if ($process !== null) {
            $stmt->bindValue(':proceso', $process, PDO::PARAM_INT);
        }
        $stmt->bindParam(':uuid', $data['uuid'], PDO::PARAM_LOB);
        $stmt->bindValue(':limit', min(101, max(1, (int) ($data['limit'] ?? 26))), PDO::PARAM_INT);
        $stmt->bindValue(':offset', max(0, (int) ($data['offset'] ?? 0)), PDO::PARAM_INT);
        $stmt->execute();

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
}