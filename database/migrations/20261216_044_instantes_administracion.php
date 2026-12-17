<?php

declare(strict_types=1);

use App\Core\Migrations;

return static function (PDO $db, Migrations $schema): void {
    foreach ([
        'organizaciones' => ['registro_utc','actualizacion_utc'],
        'procesos_electorales' => ['registro_utc','actualizacion_utc'],
        'organizaciones_mapa' => ['fecha_utc'],
        'permisos_usuarios_tipo' => ['actualizacion_utc'],
        'permisos_usuarios' => ['actualizacion_utc'],
        'usuarios_territorios' => ['fecha_utc'],
        'modulos_organizaciones' => ['fecha_utc'],
        'modulos_procesos' => ['fecha_utc'],
        'casos_categorias' => ['fecha_utc','actualizacion_utc'],
    ] as $table => $columns) {
        foreach ($columns as $column) {
            if (!$schema->columnExists($table,$column)) $db->exec("ALTER TABLE $table ADD $column DATETIME NULL");
        }
    }
};
