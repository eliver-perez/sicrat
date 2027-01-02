<?php
declare(strict_types=1);

use App\Core\Migrations;

return static function (PDO $db, Migrations $schema): void {
    // NULL expresa una relación desconocida; nunca se crean municipios ficticios.
    $db->exec('ALTER TABLE secciones_electorales MODIFY municipio INT NULL');
    if (!$schema->columnExists('secciones_procesos','provisional')) {
        $db->exec('ALTER TABLE secciones_procesos ADD provisional TINYINT NOT NULL DEFAULT 0,
            ADD origen_area BIGINT UNSIGNED NULL, ADD origen_version INT NULL,
            ADD INDEX ix_secciones_pendientes(proceso,provisional),
            ADD FOREIGN KEY(origen_area) REFERENCES geo_territorial_areas(id),
            ADD FOREIGN KEY(origen_version) REFERENCES geo_territorial_versiones(id)');
    }
    // Equivalencias operativas separadas del catálogo INE. Un grupo guarda una sola fila.
    $db->exec("CREATE TABLE IF NOT EXISTS geo_secciones_resoluciones (
        version INT NOT NULL, alcance VARCHAR(100) CHARACTER SET ascii NOT NULL,
        municipio INT NULL, distrito_local SMALLINT NULL, distrito_federal SMALLINT NULL,
        justificacion VARCHAR(1000) NOT NULL, usuario INT NOT NULL, fecha_utc DATETIME NOT NULL,
        PRIMARY KEY(version,alcance), FOREIGN KEY(version) REFERENCES geo_territorial_versiones(id), FOREIGN KEY(municipio) REFERENCES municipios(id),
        FOREIGN KEY(usuario) REFERENCES usuarios(id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    // Decisiones privadas de una operación, selección, usuario y elección; no son exclusiones globales.
    $db->exec("CREATE TABLE IF NOT EXISTS secciones_altas_decisiones (
        operacion CHAR(36) CHARACTER SET ascii NOT NULL, contexto CHAR(64) CHARACTER SET ascii NOT NULL,
        proceso INT NOT NULL, usuario INT NOT NULL, version INT NOT NULL, area BIGINT UNSIGNED NOT NULL,
        decision VARCHAR(16) NOT NULL, justificacion VARCHAR(1000) NOT NULL, fecha_utc DATETIME NOT NULL,
        PRIMARY KEY(operacion,contexto,proceso,usuario,version,area),
        FOREIGN KEY(version) REFERENCES geo_territorial_versiones(id), FOREIGN KEY(area) REFERENCES geo_territorial_areas(id),
        FOREIGN KEY(proceso) REFERENCES procesos_electorales(id), FOREIGN KEY(usuario) REFERENCES usuarios(id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
};
