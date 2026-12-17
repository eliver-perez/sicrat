<?php

declare(strict_types=1);

use App\Core\Migrations;

return static function (PDO $db, Migrations $schema): void {
    foreach (['fecha_utc', 'baja_utc'] as $column) {
        if (!$schema->columnExists('estructura_integrantes_procesos', $column)) {
            $db->exec("ALTER TABLE estructura_integrantes_procesos ADD $column DATETIME NULL");
        }
    }
};
