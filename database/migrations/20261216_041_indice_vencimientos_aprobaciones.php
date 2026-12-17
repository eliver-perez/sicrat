<?php

declare(strict_types=1);

use App\Core\Migrations;

return static function (PDO $db, Migrations $schema): void {
    if (!$schema->indexExists('aprobaciones','ix_aprobacion_lectura')) {
        $db->exec('ALTER TABLE aprobaciones ADD INDEX ix_aprobacion_lectura (estado,id,vence_utc,vence_en,uuid)');
    }
};
