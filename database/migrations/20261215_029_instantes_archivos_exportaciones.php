<?php

declare(strict_types=1);

use App\Core\Migrations;

return static function (PDO $db, Migrations $schema): void {
    foreach ([
        'archivos' => ['registro_utc', 'retiro_utc'],
        'exportaciones' => ['fecha_utc', 'expira_utc', 'generada_utc'],
    ] as $table => $columns) {
        foreach ($columns as $column) {
            if (!$schema->columnExists($table, $column)) {
                $db->exec("ALTER TABLE $table ADD $column DATETIME NULL");
            }
        }
    }
};
