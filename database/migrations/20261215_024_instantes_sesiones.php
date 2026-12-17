<?php

declare(strict_types=1);

use App\Core\Migrations;

return static function (PDO $db, Migrations $schema): void {
    foreach (['registro_utc','actividad_utc','expira_utc','destruida_utc'] as $column) {
        if (!$schema->columnExists('usuarios_sesiones',$column)) {
            $db->exec("ALTER TABLE usuarios_sesiones ADD $column DATETIME NULL");
        }
    }
    if (!$schema->columnExists('usuarios','ultima_conexion_utc')) {
        $db->exec('ALTER TABLE usuarios ADD ultima_conexion_utc DATETIME NULL');
    }
};
