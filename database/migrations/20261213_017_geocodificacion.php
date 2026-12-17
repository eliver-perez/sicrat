<?php

declare(strict_types=1);

use App\Core\Migrations;

return static function (PDO $db, Migrations $schema): void {
    $db->exec("CREATE TABLE IF NOT EXISTS geocodificacion_proveedores (
        proveedor VARCHAR(24) PRIMARY KEY,
        habilitado TINYINT NOT NULL DEFAULT 1,
        tope_diario INT NOT NULL,
        por_segundo SMALLINT NOT NULL,
        por_minuto SMALLINT NOT NULL DEFAULT 0,
        margen SMALLINT NOT NULL DEFAULT 10,
        ultima_consulta DATETIME NULL,
        ultima_comprobacion DATETIME NULL,
        ultimo_error VARCHAR(32) NULL,
        disponibilidad VARCHAR(24) NULL,
        bloqueado_hasta DATETIME NULL
    ) ENGINE=InnoDB");
    $db->exec("INSERT IGNORE INTO geocodificacion_proveedores (proveedor,tope_diario,por_segundo,por_minuto)
        VALUES ('geoapify',3000,5,0),('locationiq',5000,2,60)");
    $db->exec("CREATE TABLE IF NOT EXISTS geocodificacion_config (
        id TINYINT PRIMARY KEY, modalidad VARCHAR(24) NOT NULL, principal VARCHAR(24) NOT NULL
    ) ENGINE=InnoDB");
    $db->exec("INSERT IGNORE INTO geocodificacion_config VALUES (1,'automatica','geoapify')");
    $db->exec("CREATE TABLE IF NOT EXISTS geocodificacion_consumo (
        id BIGINT AUTO_INCREMENT PRIMARY KEY,
        proveedor VARCHAR(24) NOT NULL,
        operacion VARCHAR(24) NOT NULL,
        lote CHAR(36) NULL,
        unidades DECIMAL(10,1) NOT NULL,
        estado VARCHAR(16) NOT NULL,
        fecha DATETIME(6) NOT NULL,
        INDEX ix_geocodificacion_frecuencia (proveedor,fecha),
        INDEX ix_geocodificacion_gasto_lote (lote)
    ) ENGINE=InnoDB");
    $db->exec("CREATE TABLE IF NOT EXISTS geografia_ubicaciones (
        id INT AUTO_INCREMENT PRIMARY KEY,
        uuid CHAR(36) NOT NULL UNIQUE,
        organizacion INT NOT NULL,
        clave VARCHAR(80) NOT NULL,
        nombre VARCHAR(160) NOT NULL,
        proposito VARCHAR(32) NOT NULL,
        fuente VARCHAR(255) NOT NULL,
        domicilio JSON NOT NULL,
        version INT NOT NULL DEFAULT 1,
        revision_coordenadas INT NOT NULL DEFAULT 1,
        latitud DECIMAL(10,7) NULL,
        longitud DECIMAL(10,7) NULL,
        origen VARCHAR(16) NULL,
        precision_ubicacion VARCHAR(24) NULL,
        proveedor VARCHAR(24) NULL,
        obtenida_en DATETIME NULL,
        verificacion VARCHAR(16) NULL,
        verificada_en DATETIME NULL,
        verificada_por INT NULL,
        evidencia JSON NULL,
        atribucion JSON NULL,
        UNIQUE KEY uq_geografia_origen (organizacion,clave),
        FOREIGN KEY (organizacion) REFERENCES organizaciones(id)
    ) ENGINE=InnoDB");
    $db->exec("CREATE TABLE IF NOT EXISTS geocodificacion_lotes (
        id CHAR(36) PRIMARY KEY,
        organizacion INT NOT NULL,
        usuario INT NOT NULL,
        modo VARCHAR(24) NOT NULL,
        estado VARCHAR(24) NOT NULL,
        seleccionados INT NOT NULL,
        generacion INT NOT NULL DEFAULT 1,
        paso INT NOT NULL DEFAULT 1,
        remoto VARCHAR(128) NULL,
        remoto_proveedor VARCHAR(24) NULL,
        remotos_items JSON NULL,
        sondeos SMALLINT NOT NULL DEFAULT 0,
        creado_en DATETIME NOT NULL,
        actualizado_en DATETIME NOT NULL,
        INDEX ix_geocodificacion_lotes_org (organizacion,creado_en),
        FOREIGN KEY (organizacion) REFERENCES organizaciones(id)
    ) ENGINE=InnoDB");
    $db->exec("CREATE TABLE IF NOT EXISTS geocodificacion_items (
        id BIGINT AUTO_INCREMENT PRIMARY KEY,
        lote CHAR(36) NOT NULL,
        huella CHAR(64) NOT NULL,
        domicilio JSON NOT NULL,
        estado VARCHAR(24) NOT NULL,
        intentos JSON NOT NULL,
        reutilizada TINYINT NOT NULL DEFAULT 0,
        proveedor VARCHAR(24) NULL,
        sugerencia JSON NULL,
        expira_en DATETIME NULL,
        UNIQUE KEY uq_geocodificacion_consulta (lote,huella),
        FOREIGN KEY (lote) REFERENCES geocodificacion_lotes(id) ON DELETE CASCADE
    ) ENGINE=InnoDB");
    $db->exec("CREATE TABLE IF NOT EXISTS geocodificacion_destinos (
        lote CHAR(36) NOT NULL,
        ubicacion INT NOT NULL,
        version INT NOT NULL,
        item BIGINT NOT NULL,
        revision VARCHAR(16) NULL,
        PRIMARY KEY (lote,ubicacion),
        FOREIGN KEY (lote) REFERENCES geocodificacion_lotes(id) ON DELETE CASCADE,
        FOREIGN KEY (ubicacion) REFERENCES geografia_ubicaciones(id),
        FOREIGN KEY (item) REFERENCES geocodificacion_items(id) ON DELETE CASCADE
    ) ENGINE=InnoDB");
    $db->exec("CREATE TABLE IF NOT EXISTS geocodificacion_cache (
        organizacion INT NOT NULL,
        proveedor VARCHAR(24) NOT NULL,
        huella CHAR(64) NOT NULL,
        resultado JSON NOT NULL,
        expira_en DATETIME NOT NULL,
        PRIMARY KEY (organizacion,proveedor,huella),
        INDEX ix_geocodificacion_caducidad (expira_en)
    ) ENGINE=InnoDB");
};
