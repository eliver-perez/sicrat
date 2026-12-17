<?php

declare(strict_types=1);

use App\Core\Migrations;

return static function (PDO $db, Migrations $schema): void {
    foreach (['coordenadas_obtenidas_utc','actualizacion_utc'] as $column) {
        if (!$schema->columnExists('personas_domicilios',$column)) {
            $db->exec("ALTER TABLE personas_domicilios ADD $column DATETIME NULL");
        }
    }
};
