<?php

declare(strict_types=1);

use App\Core\Migrations;

return static function (PDO $db, Migrations $schema): void {
    foreach ([
        'geo_territorial_versiones'=>['importado_utc','publicado_utc'],
        'geo_territorial_activas'=>['activado_utc'],
    ] as $table=>$columns) {
        foreach ($columns as $column) {
            if (!$schema->columnExists($table,$column)) $db->exec("ALTER TABLE $table ADD $column DATETIME NULL");
        }
    }
};
