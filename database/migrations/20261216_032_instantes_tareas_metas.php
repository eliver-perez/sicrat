<?php

declare(strict_types=1);

use App\Core\Migrations;

return static function (PDO $db, Migrations $schema): void {
    foreach ([
        'tareas' => ['zona_programacion'=>'VARCHAR(64)', 'inicio_programado_utc'=>'DATETIME', 'limite_utc'=>'DATETIME',
            'registro_utc'=>'DATETIME', 'actualizacion_utc'=>'DATETIME', 'finalizacion_utc'=>'DATETIME'],
        'tareas_asignaciones' => ['registro_utc'=>'DATETIME', 'completada_utc'=>'DATETIME'],
        'tareas_subtareas' => ['registro_utc'=>'DATETIME', 'completada_utc'=>'DATETIME'],
        'metas' => ['fecha_utc'=>'DATETIME'],
    ] as $table=>$columns) {
        foreach ($columns as $column=>$type) {
            if (!$schema->columnExists($table,$column)) $db->exec("ALTER TABLE $table ADD $column $type NULL");
        }
    }
};
