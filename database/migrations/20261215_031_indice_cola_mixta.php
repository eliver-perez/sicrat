<?php

declare(strict_types=1);

use App\Core\Migrations;

return static function (PDO $db, Migrations $schema): void {
    if (!$schema->indexExists('trabajos','ix_trabajo_claim_mixto')) {
        $db->exec('ALTER TABLE trabajos ADD INDEX ix_trabajo_claim_mixto
            (estado,disponible_utc,disponible_en,prioridad,id)');
    }
};
