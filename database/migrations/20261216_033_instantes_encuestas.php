<?php

declare(strict_types=1);

use App\Core\Migrations;

return static function (PDO $db, Migrations $schema): void {
    foreach ([
        'encuestas'=>['zona_vigencia'=>'VARCHAR(64)','inicio_utc'=>'DATETIME','fin_utc'=>'DATETIME',
            'fecha_utc'=>'DATETIME','publicada_utc'=>'DATETIME','archivada_utc'=>'DATETIME'],
        'encuestas_correcciones'=>['fecha_utc'=>'DATETIME'],
    ] as $table=>$columns) {
        foreach ($columns as $column=>$type) {
            if (!$schema->columnExists($table,$column)) $db->exec("ALTER TABLE $table ADD $column $type NULL");
        }
    }
};
