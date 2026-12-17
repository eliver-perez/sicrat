<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Core\HttpError;
use PDO;

class ModuleRepository
{
    public function __construct(private PDO $db) {}

    public function catalog(int $organization, ?int $process): array
    {
        $key = 'modules:'.spl_object_id($this->db).':'.$organization.':'.($process ?? 'global');
        return PermissionRepository::readOnce($key,fn()=>$this->loadCatalog($organization,$process));
    }

    private function loadCatalog(int $organization, ?int $process): array
    {
        $statement = $this->db->prepare('SELECT m.*,COALESCE(o.autorizado,0) autorizacion_organizacion,COALESCE(o.seleccionado,0) seleccion_organizacion,COALESCE(pe.autorizado,1) autorizacion_eleccion,COALESCE(pe.seleccionado,o.seleccionado,0) seleccion_eleccion,o.fecha_utc organizacion_actualizada_utc,pe.fecha_utc eleccion_actualizada_utc FROM modulos m LEFT JOIN modulos_organizaciones o ON o.modulo=m.codigo AND o.organizacion=? LEFT JOIN modulos_procesos pe ON pe.modulo=m.codigo AND pe.proceso=? ORDER BY m.esencial DESC,m.nombre');
        $statement->execute([$organization,$process]);
        $rows = $statement->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as &$row) $row['habilitado'] = (bool) $row['esencial'] || ((bool) $row['autorizacion_organizacion'] && (bool) $row['autorizacion_eleccion'] && (bool) $row['seleccion_eleccion']);
        return $rows;
    }

    public function enabledCodes(int $organization, ?int $process): array
    {
        return array_column(array_filter($this->catalog($organization, $process),
            static fn(array $module): bool => $module['habilitado'] && (bool)$module['implementado']), 'codigo');
    }

    public function require(string $module, int $process): void
    {
        $organization = $this->processOrganization($process);
        if ($organization !== null) foreach ($this->catalog($organization,$process) as $row) {
            if ($row['codigo'] === $module && $row['habilitado']) return;
        }
        throw new HttpError('El módulo no está habilitado para esta elección.',403);
    }

    public function processOrganization(int $process): ?int
    {
        $key = 'process-owner:'.spl_object_id($this->db).':'.$process;
        return PermissionRepository::readOnce($key,function() use($process) {
            $statement = $this->db->prepare('SELECT organizacion FROM procesos_electorales WHERE id=? AND estatus=1');
            $statement->execute([$process]);
            $organization = $statement->fetchColumn();
            return $organization===false ? null : (int)$organization;
        });
    }
}
