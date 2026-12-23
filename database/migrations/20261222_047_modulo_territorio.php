<?php

declare(strict_types=1);

return static function (PDO $db): void {
    $db->exec("INSERT IGNORE INTO modulos (codigo,nombre,esencial,implementado) VALUES ('territorio','Territorio',0,1)");
    $db->exec("INSERT IGNORE INTO permisos (id,permiso,descripcion,ambito,modulo,f_registro) VALUES
        ('territorio.ver','Consultar Territorio','Consultar divisiones geográficas y electorales autorizadas','ambos','territorio',NOW())");
    $db->exec("CREATE TABLE IF NOT EXISTS geo_territorial_usuario (
        organizacion INT NOT NULL, usuario INT NOT NULL, seleccion JSON NOT NULL,
        PRIMARY KEY (organizacion,usuario),
        FOREIGN KEY (organizacion) REFERENCES organizaciones(id) ON DELETE CASCADE,
        FOREIGN KEY (usuario) REFERENCES usuarios(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
};
