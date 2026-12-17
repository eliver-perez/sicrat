<?php

declare(strict_types=1);

use App\Core\Migrations;

return static function (PDO $db, Migrations $schema): void {
    foreach ([
        'respaldos'=>['fecha_utc'=>'DATETIME(6)','inicio_utc'=>'DATETIME(6)','fin_utc'=>'DATETIME(6)','verificado_utc'=>'DATETIME'],
        'restauraciones'=>['fecha_utc'=>'DATETIME','inicio_utc'=>'DATETIME','fin_utc'=>'DATETIME'],
        'respaldos_politica'=>['fecha_utc'=>'DATETIME'],
    ] as $table=>$columns) {
        foreach ($columns as $column=>$type) {
            if (!$schema->columnExists($table,$column)) $db->exec("ALTER TABLE $table ADD $column $type NULL");
        }
    }
};
