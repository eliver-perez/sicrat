<?php

declare(strict_types=1);

use App\Core\Migrations;

return static function (PDO $db, Migrations $schema): void {
    if (!$schema->indexExists('operaciones_historial','ix_historial_instante_registro')) {
        $db->exec('ALTER TABLE operaciones_historial ADD INDEX ix_historial_instante_registro
            (entidad,registro,organizacion,proceso,fecha_utc)');
    }
};
