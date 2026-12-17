<?php

declare(strict_types=1);

use App\Core\Migrations;

return static function (PDO $db, Migrations $schema): void {
    foreach ([
        'estructuras_organizacionales'=>['fecha_utc'],
        'estructuras_procesos'=>['fecha_utc','baja_utc'],
        'estructura'=>['asignacion_utc','baja_utc'],
        'estructura_historial'=>['fecha_utc'],
        'estructura_transferencias'=>['fecha_utc','resolucion_utc'],
        'niveles_organizacionales'=>['fecha_utc'],
        'procesos_estructura_config'=>['fecha_utc'],
    ] as $table=>$columns) {
        foreach ($columns as $column) {
            if (!$schema->columnExists($table,$column)) $db->exec("ALTER TABLE $table ADD $column DATETIME NULL");
        }
    }
};
