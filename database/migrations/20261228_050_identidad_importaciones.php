<?php

declare(strict_types=1);

use App\Core\Migrations;

return static function (PDO $db, Migrations $schema): void {
    if (!$schema->columnExists('eventos_participantes','fecha_asistencia')) {
        $db->exec("ALTER TABLE eventos_participantes ADD fecha_asistencia DATE NULL, ADD importacion_utc DATETIME NULL");
    }
    if (!$schema->columnExists('personas','fusionada_en')) {
        $db->exec("ALTER TABLE personas ADD fusionada_en INT NULL, ADD FOREIGN KEY (fusionada_en) REFERENCES personas(id)");
    }
    $db->exec("CREATE TABLE IF NOT EXISTS personas_fusiones (
        id INT AUTO_INCREMENT PRIMARY KEY, organizacion INT NOT NULL, proceso INT NULL, principal INT NOT NULL,
        usuario INT NOT NULL, fecha_utc DATETIME NOT NULL, origen VARCHAR(24) NOT NULL, motivo VARCHAR(500) NOT NULL,
        anteriores JSON NOT NULL, resultado JSON NOT NULL, relaciones JSON NOT NULL, diferencias JSON NOT NULL,
        FOREIGN KEY(principal) REFERENCES personas(id), FOREIGN KEY(usuario) REFERENCES usuarios(id),
        INDEX (organizacion,principal,id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $db->exec("CREATE TABLE IF NOT EXISTS personas_descartes (
        primera INT NOT NULL, segunda INT NOT NULL, usuario INT NOT NULL, fecha_utc DATETIME NOT NULL,
        PRIMARY KEY(primera,segunda), FOREIGN KEY(primera) REFERENCES personas(id),
        FOREIGN KEY(segunda) REFERENCES personas(id), FOREIGN KEY(usuario) REFERENCES usuarios(id)
    ) ENGINE=InnoDB");
    $db->exec("CREATE TABLE IF NOT EXISTS personas_plantillas (
        organizacion INT NOT NULL, usuario INT NOT NULL, nombre VARCHAR(90) NOT NULL, columnas JSON NOT NULL,
        PRIMARY KEY (organizacion,usuario,nombre), FOREIGN KEY(organizacion) REFERENCES organizaciones(id),
        FOREIGN KEY(usuario) REFERENCES usuarios(id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $db->exec("INSERT IGNORE INTO permisos(id,permiso,descripcion,ambito,f_registro)
        VALUES ('personas.fusionar','Fusionar personas','Comparar, consolidar identidades y consultar fusiones','ambos',NOW())");

    // Columnas almacenadas para no normalizar la tabla completa en cada búsqueda.
    foreach (['personas','personas_importacion_filas'] as $table) {
        $scope=$table==='personas' ? 'organizacion' : 'importacion';
        $name=$table==='personas' ? "CONCAT_WS(' ',nombre,NULLIF(paterno,''),NULLIF(materno,''))" : 'nombre_completo';
        $keys=['nombre_busqueda'=>"NULLIF(UPPER(TRIM(REPLACE(REPLACE($name,'  ',' '),'  ',' '))),'')"];
        foreach (['telefono','telefono_alternativo'] as $column) {
            if ($table!=='personas' && $column!=='telefono') continue;
            $value=$column;
            foreach ([' ','-','(',')','+','.'] as $symbol) $value="REPLACE($value,'$symbol','')";
            $keys[$column.'_busqueda']="NULLIF(RIGHT($value,10),'')";
        }
        foreach ($keys as $column=>$expression) {
            if (!$schema->columnExists($table,$column)) {
                $db->exec("ALTER TABLE $table ADD $column VARCHAR(245) COLLATE utf8mb4_unicode_ci GENERATED ALWAYS AS ($expression) STORED,
                    ADD INDEX ix_$column ($scope,$column)");
            }
        }
    }
};
