<?php
declare(strict_types=1);

use App\Core\Migrations;

return static function (PDO $db, Migrations $schema): void {
    // El asentamiento postal pertenece al municipio. SEPOMEX no identifica la localidad INEGI.
    if (!$schema->columnExists('colonias','municipio')) {
        $db->exec("ALTER TABLE colonias MODIFY localidad INT NULL, ADD municipio INT NULL,
            ADD FOREIGN KEY (municipio) REFERENCES municipios(id),
            ADD INDEX ix_nombre_postal(colonia), ADD INDEX ix_cp_municipio(codigo_postal,municipio),
            ADD INDEX ix_municipio_colonia(municipio,colonia)");
    }
    $db->exec("UPDATE colonias c JOIN localidades l ON l.id=c.localidad SET c.municipio=l.municipio WHERE c.municipio IS NULL");
    if (!$schema->columnExists('colonias','sin_localidad')) {
        $db->exec("ALTER TABLE colonias ADD sin_localidad INT GENERATED ALWAYS AS (IF(localidad IS NULL,municipio,NULL)) STORED,
            ADD UNIQUE KEY uq_asentamiento_postal(sin_localidad,colonia,cp_unicidad)");
    }
    foreach (['colonias','localidades'] as $table) {
        if (!$schema->columnExists($table,'origen')) {
            $db->exec("ALTER TABLE $table ADD origen VARCHAR(20) NOT NULL DEFAULT 'anterior',
                ADD activo TINYINT NOT NULL DEFAULT 1, ADD normalizado VARCHAR(180) NULL,
                ADD INDEX ix_busqueda (municipio,normalizado,activo)");
        }
        $stmt=$db->prepare("UPDATE $table SET normalizado=? WHERE id=?");
        $name=$table==='colonias' ? 'colonia' : 'localidad';
        foreach ($db->query("SELECT id,$name FROM $table WHERE normalizado IS NULL")->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $stmt->execute([\App\Services\PostalCatalog::key($row[$name]),$row['id']]);
        }
    }
    if (!$schema->columnExists('codigos_postales','municipio')) {
        $db->exec("ALTER TABLE codigos_postales MODIFY localidad INT NULL, ADD municipio INT NULL,
            ADD FOREIGN KEY (municipio) REFERENCES municipios(id), ADD INDEX ix_asociacion (colonia,codigo_postal)");
    }
    if (!$schema->columnExists('personas_domicilios','municipio')) {
        $db->exec("ALTER TABLE personas_domicilios ADD municipio INT NULL, ADD estado SMALLINT NULL,
            ADD FOREIGN KEY (municipio) REFERENCES municipios(id), ADD FOREIGN KEY (estado) REFERENCES estados(id),
            ADD geografia_original TEXT NULL, ADD geografia_pendiente TINYINT NOT NULL DEFAULT 0");
    }
    foreach (['personas_plantillas','personas_importaciones'] as $table) {
        if (!$schema->columnExists($table,'geografia')) $db->exec("ALTER TABLE $table ADD geografia JSON NULL");
    }
    $db->exec("CREATE TABLE IF NOT EXISTS geografia_alias (
        tipo VARCHAR(12) NOT NULL, municipio INT NOT NULL, alias VARCHAR(180) NOT NULL,
        cp VARCHAR(5) NOT NULL DEFAULT '', destino INT NOT NULL, usuario INT NOT NULL,
        PRIMARY KEY(tipo,municipio,alias,cp), INDEX(tipo,destino), FOREIGN KEY(municipio) REFERENCES municipios(id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $db->exec("CREATE TABLE IF NOT EXISTS geografia_postal (
        entidad CHAR(2) NOT NULL, clave CHAR(3) NOT NULL, asentamiento CHAR(4) NOT NULL,
        nombre VARCHAR(150) NOT NULL, municipio_fuente VARCHAR(150) NOT NULL, cp CHAR(5) NOT NULL,
        tipo VARCHAR(80) NOT NULL, colonia INT NULL, revision VARCHAR(120) NULL, nota VARCHAR(500) NULL, revisor INT NULL,
        edicion DATE NOT NULL, archivo CHAR(64) NOT NULL, PRIMARY KEY(entidad,clave,asentamiento),
        FOREIGN KEY(colonia) REFERENCES colonias(id), INDEX(revision), INDEX(colonia)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $db->exec("CREATE TABLE IF NOT EXISTS geografia_referencias (
        lote CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL, clave CHAR(64) CHARACTER SET ascii NOT NULL,
        original JSON NOT NULL, propuesta JSON NOT NULL, decision JSON NULL, total INT NOT NULL DEFAULT 1,
        PRIMARY KEY(lote,clave), FOREIGN KEY(lote) REFERENCES personas_importaciones(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    (new \App\Repositories\PermissionRepository($db))->seedOrganizationAdministrator();
};
