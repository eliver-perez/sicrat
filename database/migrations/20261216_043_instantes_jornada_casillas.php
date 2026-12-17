<?php

declare(strict_types=1);

use App\Core\Migrations;

return static function (PDO $db, Migrations $schema): void {
    foreach ([
        'casillas'=>['registro_utc','actualizacion_utc'],
        'secciones_electorales'=>['registro_utc','actualizacion_utc'],
        'secciones_procesos'=>['fecha_utc'],
        'casillas_procesos'=>['fecha_utc'],
        'jornada_casillas'=>['registro_utc'],
        'jornada_avisos'=>['actualizacion_utc'],
        'jornada_envios'=>['generado_utc'],
    ] as $table=>$columns) {
        foreach ($columns as $column) {
            if (!$schema->columnExists($table,$column)) $db->exec("ALTER TABLE $table ADD $column DATETIME NULL");
        }
    }
};
