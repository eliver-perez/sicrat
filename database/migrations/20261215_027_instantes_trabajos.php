<?php

declare(strict_types=1);

use App\Core\Migrations;

return static function (PDO $db, Migrations $schema): void {
    foreach (['fecha', 'disponible', 'bloqueo', 'inicio', 'fin'] as $stamp) {
        $column = $stamp . '_utc';
        if (!$schema->columnExists('trabajos', $column)) {
            $db->exec("ALTER TABLE trabajos ADD $column DATETIME NULL");
        }
    }
    foreach ([
        'ix_trabajo_disponible_utc' => 'estado,disponible_utc,prioridad,id',
        'ix_trabajo_bloqueo_utc' => 'estado,bloqueo_utc,id',
    ] as $index => $columns) {
        if (!$schema->indexExists('trabajos', $index)) {
            $db->exec("ALTER TABLE trabajos ADD INDEX $index ($columns)");
        }
    }
};
