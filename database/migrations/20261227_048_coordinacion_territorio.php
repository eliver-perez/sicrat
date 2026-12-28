<?php

declare(strict_types=1);

use App\Core\Migrations;

return static function (PDO $db, Migrations $schema): void {
    // El rol base se comparte entre organizaciones. Las excepciones conservan su contexto.
    $grant = $db->prepare("INSERT INTO permisos_usuarios_tipo (uuid,permiso,tipo,contexto,valor,alcance,f_actualizacion)
        SELECT ?,'territorio.ver',t.id,?,1,?,NOW() FROM usuarios_tipos t
        WHERE t.codigo='administrador' AND t.organizacion IS NULL AND NOT EXISTS (
            SELECT 1 FROM permisos_usuarios_tipo p WHERE p.tipo=t.id AND p.permiso='territorio.ver'
            AND p.proceso IS NULL AND (p.contexto='global')=?)");
    foreach (['global'=>'organizacion','plantilla'=>'eleccion'] as $context=>$scope) {
        $grant->execute([random_bytes(16),$context,$scope,(int)($context==='global')]);
    }
    if (!$schema->columnExists('niveles_organizacionales','varios_superiores')) {
        $db->exec('ALTER TABLE niveles_organizacionales ADD varios_superiores TINYINT NOT NULL DEFAULT 0');
    }
    $db->exec("CREATE TABLE IF NOT EXISTS estructura_coordinadores (
        superior INT NOT NULL, integrante INT NOT NULL,
        PRIMARY KEY (superior,integrante), KEY (integrante,superior),
        FOREIGN KEY (superior) REFERENCES estructura(id), FOREIGN KEY (integrante) REFERENCES estructura(id),
        CHECK (superior<>integrante)
    ) ENGINE=InnoDB");
    $db->exec("CREATE TABLE IF NOT EXISTS estructura_alcance_compartido (
        contenedor INT NOT NULL, ancestro INT NOT NULL, descendiente INT NOT NULL, profundidad INT NOT NULL,
        PRIMARY KEY (ancestro,descendiente), KEY (descendiente,profundidad,ancestro), KEY (contenedor),
        FOREIGN KEY (contenedor) REFERENCES estructuras_organizacionales(id),
        FOREIGN KEY (ancestro) REFERENCES estructura(id), FOREIGN KEY (descendiente) REFERENCES estructura(id)
    ) ENGINE=InnoDB");
};
