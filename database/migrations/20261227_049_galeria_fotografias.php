<?php

declare(strict_types=1);

use App\Core\Migrations;

return static function (PDO $db, Migrations $schema): void {
    $db->exec("CREATE TABLE IF NOT EXISTS ajustes_globales (
        clave VARCHAR(80) PRIMARY KEY, valor VARCHAR(128) NOT NULL, tipo VARCHAR(16) NOT NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $db->exec("INSERT IGNORE INTO ajustes_globales (clave,valor,tipo) VALUES
        ('photo.count','10','int'),('photo.megabytes','25','int'),('photo.edge','1920','int'),
        ('photo.quality','90','int'),('photo.thumbnail','85','int')");
    // El archivo privado ya registra persona, organización, autor y fecha. Mantener la referencia de perfil.
    if (!$schema->indexExists('archivos','ix_galeria_persona')) {
        $db->exec('ALTER TABLE archivos ADD KEY ix_galeria_persona (entidad,entidad_id,organizacion,estado,id)');
    }
};
