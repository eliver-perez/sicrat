<?php

declare(strict_types=1);

use App\Core\Migrations;

return static function (PDO $db, Migrations $schema): void {
    if (!$schema->columnExists('encuestas', 'privacidad')) {
        $db->exec("ALTER TABLE encuestas ADD privacidad VARCHAR(16) NOT NULL DEFAULT 'historica', ADD objetivo INT NULL");
    }
    if (!$schema->columnExists('encuestas_aplicaciones', 'captura_utc')) {
        $db->exec("ALTER TABLE encuestas_aplicaciones ADD captura_utc DATETIME NULL, ADD envio_utc DATETIME NULL,
            ADD INDEX ix_encuesta_fecha (encuesta,estado,f_aplicacion,id)");
    }
    if (!$schema->columnExists('metas', 'descripcion')) {
        $db->exec('ALTER TABLE metas ADD descripcion VARCHAR(500) NULL');
    }
    $db->exec("CREATE TABLE IF NOT EXISTS encuestas_envios_anonimos (
        encuesta INT NOT NULL, comprobante BINARY(16) NOT NULL, mes DATE NOT NULL, respuestas JSON NOT NULL,
        PRIMARY KEY (encuesta,comprobante), FOREIGN KEY (encuesta) REFERENCES encuestas(id)
    ) ENGINE=InnoDB");
    $db->exec("CREATE TABLE IF NOT EXISTS operaciones_publicaciones (
        entidad VARCHAR(24) NOT NULL, registro INT NOT NULL, clase VARCHAR(16) NOT NULL, datos JSON NOT NULL,
        PRIMARY KEY (entidad,registro,clase)
    ) ENGINE=InnoDB");
    $db->exec("CREATE TABLE IF NOT EXISTS operaciones_sedes (
        entidad VARCHAR(24) NOT NULL, registro INT NOT NULL, lugar VARCHAR(200) NOT NULL,
        latitud DECIMAL(10,7) NOT NULL, longitud DECIMAL(10,7) NOT NULL,
        ubicacion_catalogo INT NULL, origen_ubicacion VARCHAR(20) NOT NULL, precision_ubicacion VARCHAR(30) NOT NULL,
        precision_metros DECIMAL(14,3) NULL, verificacion_ubicacion VARCHAR(20) NOT NULL, atribucion_ubicacion JSON NULL,
        PRIMARY KEY (entidad,registro), FOREIGN KEY (ubicacion_catalogo) REFERENCES geografia_ubicaciones(id)
    ) ENGINE=InnoDB");
};
