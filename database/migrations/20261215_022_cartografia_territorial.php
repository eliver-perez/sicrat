<?php

declare(strict_types=1);

return static function (PDO $db): void {
    $options = 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
    $db->exec("CREATE TABLE IF NOT EXISTS geo_territorial_versiones (
        id INT AUTO_INCREMENT PRIMARY KEY, fuente VARCHAR(12) CHARACTER SET ascii NOT NULL,
        entidad CHAR(2) CHARACTER SET ascii NOT NULL, nombre_entidad VARCHAR(160) NOT NULL,
        version VARCHAR(64) CHARACTER SET ascii NOT NULL, corte DATE, extraccion DATE,
        vigencia_desde DATE, vigencia_hasta DATE, proceso VARCHAR(100), evidencia_proceso VARCHAR(512),
        atribucion VARCHAR(255) NOT NULL, referencia VARCHAR(512) NOT NULL, huella CHAR(64) CHARACTER SET ascii NOT NULL,
        manifiesto JSON NOT NULL, bytes BIGINT UNSIGNED NOT NULL, importado DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        publicado DATETIME, version_heredada INT UNIQUE,
        UNIQUE (fuente, entidad, version), UNIQUE (id, fuente, entidad),
        FOREIGN KEY (version_heredada) REFERENCES geo_versiones(id)
    ) $options");
    $db->exec("CREATE TABLE IF NOT EXISTS geo_territorial_activas (
        fuente VARCHAR(12) CHARACTER SET ascii NOT NULL, entidad CHAR(2) CHARACTER SET ascii NOT NULL,
        version INT NOT NULL, PRIMARY KEY (fuente, entidad),
        FOREIGN KEY (version, fuente, entidad) REFERENCES geo_territorial_versiones(id, fuente, entidad)
    ) $options");
    $db->exec("CREATE TABLE IF NOT EXISTS geo_territorial_areas (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, version INT NOT NULL,
        tipo VARCHAR(24) CHARACTER SET ascii NOT NULL, clave VARCHAR(20) CHARACTER SET ascii NOT NULL,
        nombre VARCHAR(160) NOT NULL, oeste DOUBLE, sur DOUBLE, este DOUBLE, norte DOUBLE,
        vista MEDIUMTEXT, detalle MEDIUMBLOB, huella CHAR(64) CHARACTER SET ascii NOT NULL,
        original VARCHAR(160), municipio INT, seccion INT,
        UNIQUE (version, tipo, clave), INDEX (version, tipo, oeste, este, sur, norte),
        FOREIGN KEY (version) REFERENCES geo_territorial_versiones(id),
        FOREIGN KEY (municipio) REFERENCES municipios(id) ON DELETE SET NULL,
        FOREIGN KEY (seccion) REFERENCES secciones_electorales(id) ON DELETE SET NULL
    ) $options");
    $db->exec("CREATE TABLE IF NOT EXISTS geo_territorial_relaciones (
        version INT NOT NULL, origen BIGINT UNSIGNED NOT NULL, destino BIGINT UNSIGNED,
        tipo VARCHAR(24) CHARACTER SET ascii NOT NULL, tipo_destino VARCHAR(24) CHARACTER SET ascii NOT NULL,
        clave_destino VARCHAR(20) CHARACTER SET ascii NOT NULL, evidencia VARCHAR(512) NOT NULL,
        UNIQUE (version, origen, tipo, tipo_destino, clave_destino), INDEX (destino, tipo),
        FOREIGN KEY (version) REFERENCES geo_territorial_versiones(id),
        FOREIGN KEY (origen) REFERENCES geo_territorial_areas(id),
        FOREIGN KEY (destino) REFERENCES geo_territorial_areas(id)
    ) $options");
    $db->exec("CREATE TABLE IF NOT EXISTS geo_territorial_equivalencias (
        origen BIGINT UNSIGNED NOT NULL, version_destino INT NOT NULL, destino BIGINT UNSIGNED,
        tipo_destino VARCHAR(24) CHARACTER SET ascii NOT NULL, clave_destino VARCHAR(20) CHARACTER SET ascii NOT NULL,
        evidencia VARCHAR(512) NOT NULL, huella CHAR(64) CHARACTER SET ascii NOT NULL,
        PRIMARY KEY (origen,version_destino,tipo_destino,clave_destino),
        FOREIGN KEY (origen) REFERENCES geo_territorial_areas(id),
        FOREIGN KEY (destino) REFERENCES geo_territorial_areas(id),
        FOREIGN KEY (version_destino) REFERENCES geo_territorial_versiones(id)
    ) $options");
    foreach (['organizacion'=>'organizaciones','eleccion'=>'procesos_electorales'] as $scope=>$table) {
        $db->exec("CREATE TABLE IF NOT EXISTS geo_territorial_$scope (
            contexto INT PRIMARY KEY, seleccion JSON NOT NULL, FOREIGN KEY (contexto) REFERENCES $table(id) ON DELETE CASCADE
        ) $options");
    }
    // Proyecta la etapa anterior hacia el catálogo común. La API sigue leyendo sus polígonos originales en geo_areas.
    $db->exec("INSERT IGNORE INTO geo_territorial_versiones
        (fuente,entidad,nombre_entidad,version,corte,extraccion,atribucion,referencia,huella,manifiesto,bytes,publicado,version_heredada)
        SELECT 'INEGI',a.clave,a.nombre,v.version,NULL,v.fecha,v.atribucion,v.fuente,a.huella,
        JSON_OBJECT('validation',JSON_OBJECT('status','legacy'),'layers',JSON_OBJECT()),
        (SELECT SUM(OCTET_LENGTH(g.geometria)) FROM geo_areas g WHERE g.version=v.id AND g.entidad=a.entidad), NOW(),v.id
        FROM geo_versiones v JOIN geo_areas a ON a.version=v.id AND a.clave=a.entidad");
    $db->exec("INSERT IGNORE INTO geo_territorial_areas (version,tipo,clave,nombre,huella,municipio)
        SELECT v.id,IF(a.clave=a.entidad,'estado','municipio'),a.clave,a.nombre,a.huella,m.municipio
        FROM geo_territorial_versiones v JOIN geo_areas a ON a.version=v.version_heredada AND a.entidad=v.entidad
        LEFT JOIN geo_municipios_vinculos m ON m.version=a.version AND m.clave=a.clave");
    $db->exec("INSERT IGNORE INTO geo_territorial_relaciones (version,origen,destino,tipo,tipo_destino,clave_destino,evidencia)
        SELECT v.id,m.id,e.id,'pertenece','estado',e.clave,v.referencia FROM geo_territorial_versiones v
        JOIN geo_territorial_areas e ON e.version=v.id AND e.tipo='estado'
        JOIN geo_territorial_areas m ON m.version=v.id AND m.tipo='municipio' WHERE v.version_heredada IS NOT NULL");
    $db->exec("INSERT IGNORE INTO geo_territorial_activas (fuente,entidad,version)
        SELECT fuente,entidad,MAX(id) FROM geo_territorial_versiones WHERE version_heredada IS NOT NULL GROUP BY fuente,entidad");
};
