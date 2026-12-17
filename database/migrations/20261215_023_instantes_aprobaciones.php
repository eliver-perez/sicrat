<?php

declare(strict_types=1);

use App\Core\Migrations;

return static function (PDO $db, Migrations $schema): void {
    foreach ([
        'aprobaciones' => ['fecha_utc', 'vence_utc', 'resuelta_utc'],
        'aprobaciones_pasos' => ['fecha_utc'],
    ] as $table => $columns) {
        foreach ($columns as $column) {
            if (!$schema->columnExists($table, $column)) {
                $db->exec("ALTER TABLE $table ADD $column DATETIME NULL");
            }
        }
    }
    if (!$schema->indexExists('aprobaciones', 'ix_aprobacion_vencimiento')) {
        $db->exec('ALTER TABLE aprobaciones ADD INDEX ix_aprobacion_vencimiento (estado, vence_utc, vence_en, id)');
    }
};
