<?php

declare(strict_types=1);

use App\Core\Migrations;

return static function (PDO $db, Migrations $schema): void {
    foreach ([
        'usuarios'=>['registro_utc','actualizacion_utc'],
        'usuarios_procesos'=>['registro_utc','actualizacion_utc','baja_utc'],
    ] as $table=>$columns) {
        foreach ($columns as $column) {
            if (!$schema->columnExists($table,$column)) $db->exec("ALTER TABLE $table ADD $column DATETIME NULL");
        }
    }
};
