<?php

declare(strict_types=1);

use App\Core\Migrations;

return static function (PDO $db, Migrations $schema): void {
    if (!$schema->columnExists('personas_domicilios', 'localidad')) {
        $db->exec('ALTER TABLE personas_domicilios ADD localidad INT NULL,
            ADD CONSTRAINT fk_personasdomicilios_localidad FOREIGN KEY (localidad) REFERENCES localidades(id)');
    }
    // La localidad histórica se lee mediante la colonia existente. No se infiere a partir del CP.
    foreach ([
        'origen_coordenadas' => "VARCHAR(16) NULL",
        'coordenadas_obtenidas_en' => "DATETIME NULL",
        'coordenadas_revision' => "TINYINT NOT NULL DEFAULT 0",
    ] as $column => $definition) {
        if (!$schema->columnExists('personas_domicilios', $column)) {
            $db->exec("ALTER TABLE personas_domicilios ADD $column $definition");
        }
    }
    if (!$schema->columnExists('personas', 'fotografia')) {
        $db->exec('ALTER TABLE personas ADD fotografia INT NULL,
            ADD CONSTRAINT fk_personas_fotografia FOREIGN KEY (fotografia) REFERENCES archivos(id)');
    }
};
