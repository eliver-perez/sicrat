<?php

declare(strict_types=1);

use App\Core\Migrations;

return static function (PDO $db, Migrations $schema): void {
    if (!$schema->columnExists('eventos_tipos', 'descripcion')) {
        $db->exec('ALTER TABLE eventos_tipos ADD descripcion VARCHAR(500) NULL, ADD admite_importacion TINYINT NOT NULL DEFAULT 0');
    }
    if (!$schema->columnExists('eventos_tipos', 'es_brigada')) {
        $db->exec('ALTER TABLE eventos_tipos ADD es_brigada TINYINT NOT NULL DEFAULT 0');
        $db->exec("UPDATE eventos_tipos SET es_brigada=1 WHERE nombre LIKE 'Brigada%'");
    }
    if (!$schema->columnExists('eventos', 'administrativo')) {
        $db->exec('ALTER TABLE eventos ADD administrativo TINYINT NOT NULL DEFAULT 0,
            ADD ubicacion_catalogo INT NULL, ADD origen_ubicacion VARCHAR(20) NULL,
            ADD precision_ubicacion VARCHAR(30) NULL, ADD precision_metros DECIMAL(14,3) NULL,
            ADD verificacion_ubicacion VARCHAR(20) NULL, ADD atribucion_ubicacion JSON NULL,
            ADD CONSTRAINT fk_evento_ubicacion FOREIGN KEY (ubicacion_catalogo) REFERENCES geografia_ubicaciones(id)');
    }
    if (!$schema->columnExists('eventos_participantes', 'persona_directa')) {
        $db->exec('ALTER TABLE eventos_participantes ADD persona_directa INT NULL,
            ADD operacion_externa BINARY(16) NULL,
            ADD UNIQUE KEY uq_evento_persona_directa (evento,persona_directa),
            ADD UNIQUE KEY uq_evento_operacion_externa (evento,operacion_externa),
            ADD CONSTRAINT fk_participante_persona_directa FOREIGN KEY (persona_directa) REFERENCES personas(id),
            ADD CONSTRAINT ck_participante_identidad CHECK (persona_directa IS NULL OR persona_proceso IS NULL)');
    }
    if (!$schema->columnExists('eventos_participantes', 'asistencia_utc')) {
        $db->exec('ALTER TABLE eventos_participantes ADD asistencia_utc DATETIME NULL');
    }
    if (!$schema->columnExists('personas_importaciones', 'evento')) {
        $db->exec("ALTER TABLE personas_importaciones ADD evento INT NULL, ADD configuracion_evento JSON NULL,
            ADD trabajo_evento CHAR(36) NULL, ADD resultado_evento JSON NULL,
            ADD CONSTRAINT fk_importacion_evento FOREIGN KEY (evento) REFERENCES eventos(id)");
    }
    if (!$schema->columnExists('personas_importacion_filas', 'codigo_evento')) {
        $db->exec('ALTER TABLE personas_importacion_filas ADD codigo_evento VARCHAR(32) NULL,
            ADD INDEX ix_importacion_codigo_evento (importacion,codigo_evento,fila)');
    }
    $db->exec("CREATE TABLE IF NOT EXISTS eventos_cobertura (
        evento INT PRIMARY KEY, datos JSON NOT NULL, FOREIGN KEY (evento) REFERENCES eventos(id)
    ) ENGINE=InnoDB");
};
