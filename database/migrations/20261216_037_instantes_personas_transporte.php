<?php

declare(strict_types=1);

use App\Core\Migrations;

return static function (PDO $db, Migrations $schema): void {
    foreach ([
        'personas'=>['registro_utc','actualizacion_utc'],
        'personas_procesos'=>['registro_utc','actualizacion_utc'],
        'personas_importaciones'=>['registro_utc','expira_utc'],
        'transporte'=>['fecha_utc','confirmado_utc'],
    ] as $table=>$columns) {
        foreach ($columns as $column) {
            if (!$schema->columnExists($table,$column)) $db->exec("ALTER TABLE $table ADD $column DATETIME NULL");
        }
    }
    if (!$schema->indexExists('personas_importaciones','ix_persona_importacion_expira_utc')) {
        $db->exec('ALTER TABLE personas_importaciones ADD INDEX ix_persona_importacion_expira_utc(expira_utc,expira_en)');
    }
};
