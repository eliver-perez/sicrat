<?php

declare(strict_types=1);

use App\Core\Migrations;

return static function (PDO $db, Migrations $schema): void {
    $add = static function (string $table, array $columns) use ($db, $schema): void {
        foreach ($columns as $name => $definition) {
            if (!$schema->columnExists($table, $name)) $db->exec("ALTER TABLE $table ADD $name $definition");
        }
    };
    foreach (['peticiones','incidencias'] as $entity) {
        $add($entity, ['titulo'=>'VARCHAR(180) NULL','lugar'=>'VARCHAR(200) NULL','fecha_utc'=>'DATETIME NULL','municipio_procedencia'=>'INT NULL']);
        $foreign = $db->prepare('SELECT COUNT(*) FROM information_schema.table_constraints
            WHERE constraint_schema=DATABASE() AND table_name=? AND constraint_name=?');
        $foreign->execute([$entity,'fk_'.$entity.'_procedencia']);
        if (!(int)$foreign->fetchColumn()) {
            $db->exec("ALTER TABLE $entity ADD CONSTRAINT fk_{$entity}_procedencia FOREIGN KEY (municipio_procedencia) REFERENCES municipios(id)");
        }
        if (!$schema->indexExists($entity,'ix_atencion_contexto_fecha')) {
            $date = $entity === 'peticiones' ? 'fecha' : 'f_reporte';
            $db->exec("ALTER TABLE $entity ADD INDEX ix_atencion_contexto_fecha (organizacion,proceso,$date,id)");
        }
    }
    $add('casos_categorias', ['descripcion'=>'VARCHAR(500) NULL']);
    $add('interacciones', ['lugar'=>'VARCHAR(200) NULL','fecha_utc'=>'DATETIME NULL','registro_utc'=>'DATETIME NULL']);
    $add('operaciones_sedes', ['obtenida_utc'=>'DATETIME NULL','municipio_publico'=>'VARCHAR(190) NULL']);
    $add('operaciones_historial', ['fecha_utc'=>'DATETIME NULL','estado_resultante'=>'VARCHAR(24) NULL','asignacion'=>'TINYINT NOT NULL DEFAULT 0']);
    $add('auditoria', ['fecha_utc'=>'DATETIME NULL']);
};
