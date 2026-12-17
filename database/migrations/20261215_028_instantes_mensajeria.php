<?php

declare(strict_types=1);

use App\Core\Migrations;

return static function (PDO $db, Migrations $schema): void {
    foreach ([
        'conversaciones' => ['registro_utc'],
        'conversaciones_usuarios' => ['incorporado_utc', 'leido_utc', 'silenciada_hasta_utc'],
        'mensajeria_politicas' => ['fecha_utc'],
        'mensajes' => ['envio_utc', 'moderado_utc'],
        'mensajes_lecturas' => ['leido_utc'],
    ] as $table => $columns) {
        foreach ($columns as $column) {
            if (!$schema->columnExists($table, $column)) {
                $db->exec("ALTER TABLE $table ADD $column DATETIME NULL");
            }
        }
    }
};
