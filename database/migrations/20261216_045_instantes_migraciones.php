<?php

declare(strict_types=1);

use App\Core\Migrations;

return static function (PDO $db, Migrations $schema): void {
    if (!$schema->columnExists('esquema_migraciones','aplicada_utc')) {
        $db->exec('ALTER TABLE esquema_migraciones ADD aplicada_utc DATETIME NULL');
    }
};
