<?php

declare(strict_types=1);

use App\Core\Migrations;

return static function (PDO $db, Migrations $schema): void {
    foreach ([
        'notificaciones'=>['fecha_utc','leida_utc'],
        'notificaciones_config'=>['fecha_utc'],
        'notificaciones_envios'=>['fecha_utc','enviado_utc'],
    ] as $table=>$columns) {
        foreach ($columns as $column) {
            if (!$schema->columnExists($table,$column)) $db->exec("ALTER TABLE $table ADD $column DATETIME NULL");
        }
    }
};
