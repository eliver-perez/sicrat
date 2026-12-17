<?php

declare(strict_types=1);

return static function(PDO $db): void {
    $db->exec("INSERT IGNORE INTO modulos VALUES ('estadisticas','Estadísticas e indicadores',0,1)");
    $db->exec("INSERT IGNORE INTO permisos (id,permiso,descripcion,ambito,modulo,f_registro) VALUES
        ('estadisticas.ver','Consultar estadísticas','Consultar estadísticas administrativas de la elección','electoral','estadisticas',NOW()),
        ('estadisticas.publicar','Publicar composición administrativa','Publicar composición administrativa agregada','electoral','estadisticas',NOW())");
    $db->exec("CREATE TABLE IF NOT EXISTS estadisticas_publicaciones (
        proceso INT PRIMARY KEY, organizacion INT NOT NULL, autor INT NOT NULL, corte DATE NOT NULL,
        fecha DATETIME NOT NULL, datos JSON NOT NULL,
        FOREIGN KEY (proceso) REFERENCES procesos_electorales(id), FOREIGN KEY (organizacion) REFERENCES organizaciones(id),
        FOREIGN KEY (autor) REFERENCES usuarios(id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $db->exec("CREATE TABLE IF NOT EXISTS geo_versiones (
        id INT AUTO_INCREMENT PRIMARY KEY, version VARCHAR(64) NOT NULL UNIQUE, fecha DATE NOT NULL,
        fuente VARCHAR(255) NOT NULL, atribucion VARCHAR(255) NOT NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $db->exec("CREATE TABLE IF NOT EXISTS geo_areas (
        version INT NOT NULL, clave CHAR(5) CHARACTER SET ascii NOT NULL, nombre VARCHAR(160) NOT NULL,
        entidad CHAR(2) CHARACTER SET ascii NOT NULL, geometria MEDIUMTEXT NOT NULL,
        huella CHAR(64) CHARACTER SET ascii NOT NULL, original VARCHAR(255) NOT NULL, datos_publicos JSON NULL,
        PRIMARY KEY (version,clave), INDEX (version,entidad),
        FOREIGN KEY (version) REFERENCES geo_versiones(id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $db->exec("CREATE TABLE IF NOT EXISTS geo_municipios_vinculos (
        version INT NOT NULL, clave CHAR(5) CHARACTER SET ascii NOT NULL, municipio INT NOT NULL,
        evidencia VARCHAR(255) NOT NULL, PRIMARY KEY (version,clave), UNIQUE (version,municipio),
        FOREIGN KEY (version,clave) REFERENCES geo_areas(version,clave),
        FOREIGN KEY (municipio) REFERENCES municipios(id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    \App\Services\Statistics\Geometries::install($db,dirname(__DIR__).'/geometries/tamaulipas');
};
