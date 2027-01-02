<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Services\Operations\OperationalTime;

use PDO;

class SectionsRepository
{
    public function __construct(private PDO $db) {
    }

    public function getConnection() : PDO {
        return $this->db;
    }

    public function getAll(array $data): array {
        $sql = "
            SELECT
                se.id,
                se.uuid,
                se.seccion,
                e.estado,
                m.municipio,
                se.distrito_local,
                se.distrito_federal,
                (SELECT sp.provisional FROM secciones_procesos sp WHERE sp.seccion=se.id AND sp.proceso=:pending_process) provisional,
                COALESCE(r.nombre, 'N/D') registro,
                COALESCE(DATE_FORMAT(se.f_registro, '%d/%m/%Y %r'), '') f_registro
            FROM secciones_electorales se
                INNER JOIN estados e
                    ON e.id = se.estado
                LEFT JOIN municipios m
                    ON m.id = se.municipio
                LEFT JOIN usuarios r
                    ON se.registro = r.id
            WHERE 1=1
        ";

        $fields = ['se.seccion', 'se.distrito_local', 'se.distrito_federal', 'e.estado', 'm.municipio'];

        $conditions = [];
        $params = ['pending_process'=>\App\Core\Auth::processId() ?? 0];

        foreach ($fields as $i => $field) {
            $param = "search_$i";
            $conditions[] = "$field LIKE :$param";
            $params[$param] = '%' . $data['search'] . '%';
        }

        $sql .= " AND (" . implode(' OR ', $conditions) . ")";

        [$scope,$scopeParameters]=(new \App\Services\GeographyService(new CommonRepository($this->db)))->sectionsScope();
        $sql.=' AND ('.str_replace('?',':scope_process',$scope).')';
        if($scopeParameters)$params['scope_process']=$scopeParameters[0];

        $sql .= "
            ORDER BY se.seccion, se.id ASC
            LIMIT :limit OFFSET :offset
        ";

        $stmt = $this->db->prepare($sql);

        foreach ($params as $key => $value) {
            $stmt->bindValue(':' . $key, $value, PDO::PARAM_STR);
        }

        $stmt->bindValue(':limit', $data['limit'], PDO::PARAM_INT);
        $stmt->bindValue(':offset', $data['offset'], PDO::PARAM_INT);

        $stmt->execute();

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function getSectionId($data): ?int {
        $stmt = $this->db->prepare("
            SELECT id
            FROM secciones_electorales
            WHERE uuid = :uuid
            LIMIT 1");
        $stmt->bindValue(':uuid', $data['uuid'], PDO::PARAM_LOB);
        $stmt->execute();
        $id = $stmt->fetchColumn();

        return $id !== false ? (int) $id : null;
    }

    public function sectionExists(array $data): bool {
        $stmt = $this->db->prepare("
            SELECT 1
            FROM secciones_electorales
            WHERE seccion = :section
                AND estado = :state
            LIMIT 1
        ");
        $stmt->bindParam(':section', $data['section']);
        $stmt->bindParam(':state', $data['state']);
        $stmt->execute();

        return (bool) $stmt->fetchColumn();
    }

    public function insertSection(array $data,string $instant): int {
        $stmt = $this->db->prepare("
            INSERT INTO secciones_electorales (
                uuid,
                estado,
                municipio,
                seccion,
                distrito_local,
                distrito_federal,
                registro,
                f_registro,
                registro_utc
            ) VALUES (
                :uuid,
                :estado,
                :municipio,
                :seccion,
                :distrito_local,
                :distrito_federal,
                :registro,
                :local,
                :utc
            )
        ");

        $stmt->bindValue(':uuid', $data['uuid'], PDO::PARAM_LOB);
        $stmt->bindValue(':estado', $data['state'], PDO::PARAM_INT);
        $stmt->bindValue(':municipio', $data['municipality'], $data['municipality']===null ? PDO::PARAM_NULL : PDO::PARAM_INT);
        $stmt->bindValue(':seccion', $data['section'], PDO::PARAM_INT);
        $stmt->bindValue(':distrito_local', $data['local_district'], $data['local_district']===null ? PDO::PARAM_NULL : PDO::PARAM_INT);
        $stmt->bindValue(':distrito_federal', $data['federal_district'], $data['federal_district']===null ? PDO::PARAM_NULL : PDO::PARAM_INT);
        $stmt->bindValue(':registro', $data['uid'], PDO::PARAM_INT);
        $stmt->bindValue(':local',OperationalTime::local($instant));
        $stmt->bindValue(':utc',$instant);
        $stmt->execute();

        return (int) $this->db->lastInsertId();
    }
    public function municipalityBelongsToState(int $municipalityId, int $stateId): bool {
        $stmt = $this->db->prepare('SELECT 1 FROM municipios WHERE id = :municipio AND estado = :estado');
        $stmt->execute(['municipio' => $municipalityId, 'estado' => $stateId]);
        return (bool) $stmt->fetchColumn();
    }
}
