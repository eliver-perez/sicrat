<?php

declare(strict_types=1);

use App\Core\Migrations;

return static function (PDO $db, Migrations $schema): void {
    foreach ([
        'eventos' => ['zona_programacion'=>'VARCHAR(64)', 'inicio_programado_utc'=>'DATETIME',
            'fin_programado_utc'=>'DATETIME', 'registro_utc'=>'DATETIME'],
        'eventos_participantes' => ['registro_utc'=>'DATETIME'],
    ] as $table => $columns) {
        foreach ($columns as $column => $type) {
            if (!$schema->columnExists($table, $column)) {
                $db->exec("ALTER TABLE $table ADD $column $type NULL");
            }
        }
    }
    if (!$schema->indexExists('eventos','ix_eventos_proximo_utc')) {
        $db->exec('ALTER TABLE eventos ADD INDEX ix_eventos_proximo_utc (proceso,inicio_programado_utc,id)');
    }
};
