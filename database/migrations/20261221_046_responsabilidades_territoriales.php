<?php

declare(strict_types=1);

use App\Core\Migrations;

return static function (PDO $db, Migrations $migration): void {
    if (!$migration->columnExists('niveles_organizacionales', 'regla_territorial')) {
        $db->exec('ALTER TABLE niveles_organizacionales ADD regla_territorial JSON NULL');
    }
    $db->exec("CREATE TABLE IF NOT EXISTS estructura_zonas (
        id INT AUTO_INCREMENT PRIMARY KEY, proceso INT NOT NULL, clave VARCHAR(20) NOT NULL,
        nombre VARCHAR(160) NOT NULL, geometria JSON NOT NULL,
        UNIQUE KEY uq_zona_clave (proceso,clave), UNIQUE KEY uq_zona_contexto (id,proceso),
        FOREIGN KEY (proceso) REFERENCES procesos_electorales(id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $db->exec("CREATE TABLE IF NOT EXISTS estructura_responsabilidades (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, integrante INT NOT NULL, proceso INT NOT NULL,
        tipo VARCHAR(24) CHARACTER SET ascii NOT NULL, estado SMALLINT, municipio INT, seccion INT,
        area BIGINT UNSIGNED, zona INT,
        referencia BIGINT UNSIGNED GENERATED ALWAYS AS (COALESCE(estado,municipio,seccion,area,zona)) STORED,
        UNIQUE KEY uq_responsabilidad (integrante,proceso,tipo,referencia),
        KEY ix_responsabilidad_territorio (proceso,tipo,referencia,integrante),
        FOREIGN KEY (integrante,proceso) REFERENCES estructura_integrantes_procesos(integrante,proceso),
        FOREIGN KEY (estado) REFERENCES estados(id), FOREIGN KEY (municipio) REFERENCES municipios(id),
        FOREIGN KEY (seccion) REFERENCES secciones_electorales(id), FOREIGN KEY (area) REFERENCES geo_territorial_areas(id),
        FOREIGN KEY (zona,proceso) REFERENCES estructura_zonas(id,proceso),
        CONSTRAINT ck_responsabilidad_referencia CHECK (
            ((estado IS NOT NULL)+(municipio IS NOT NULL)+(seccion IS NOT NULL)+(area IS NOT NULL)+(zona IS NOT NULL))=1
            AND CASE tipo
                WHEN 'estado' THEN estado IS NOT NULL WHEN 'municipio' THEN municipio IS NOT NULL
                WHEN 'seccion' THEN seccion IS NOT NULL WHEN 'zona' THEN zona IS NOT NULL
                WHEN 'distrito_local' THEN area IS NOT NULL WHEN 'distrito_federal' THEN area IS NOT NULL
                ELSE FALSE END
        )
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    if (!$migration->indexExists('estructura_historial', 'ix_historial_territorial')) {
        $db->exec('ALTER TABLE estructura_historial ADD KEY ix_historial_territorial (estructura,proceso,integrante,id)');
    }

    $permission = $db->prepare("INSERT IGNORE INTO permisos (id,permiso,descripcion,ambito,modulo,f_registro)
        VALUES (?,?,?,'electoral','estructura',?)");
    $instant = App\Services\Operations\OperationalTime::now();
    foreach ([
        'estructura.territorio_ver'=>'Consultar responsabilidades territoriales',
        'estructura.territorio_asignar'=>'Asignar responsabilidades territoriales',
        'estructura.territorio_modificar'=>'Modificar responsabilidades territoriales',
        'estructura.territorio_mapa'=>'Consultar el mapa territorial de la estructura',
        'estructura.territorio_historial'=>'Consultar el historial territorial de la estructura',
    ] as $code=>$name) {
        $permission->execute([$code,$name,$name,App\Services\Operations\OperationalTime::local($instant)]);
    }
};
