<?php

declare(strict_types=1);

use App\Core\Migrations;
use App\Repositories\StructureRepository;

require dirname(__DIR__).'/vendor/autoload.php';
require dirname(__DIR__).'/app/Support/helpers.php';
require __DIR__.'/account-fixtures.php';

$socket = $argv[1] ?? '';
if (!str_starts_with($socket,'/') || @filetype($socket) !== 'socket') {
    throw new RuntimeException('Indica el socket de una instancia local MySQL 8 de pruebas.');
}
$db = new PDO('mysql:unix_socket='.$socket.';charset=utf8mb4',
    getenv('SICRAT_TEST_MYSQL_USER') ?: 'root',getenv('SICRAT_TEST_MYSQL_PASSWORD') ?: '',
    [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$version = $db->query('SELECT VERSION()')->fetchColumn();
if (!preg_match('/^8\.[0-9]+\.[0-9]+/',$version)) throw new RuntimeException('Esta prueba exige MySQL 8.');
$schema = 'sicrat_test_046_'.bin2hex(random_bytes(6));
$root = dirname(__DIR__);
$beforeMigration = '20261216_045_instantes_migraciones.php';
$migration = '20261221_046_responsabilidades_territoriales.php';
$checks = 0;
$verify = static function (bool $pass,string $message) use (&$checks): void {
    if (!$pass) throw new RuntimeException($message);
    $checks++;
};
$db->exec("CREATE DATABASE `$schema` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
try {
    $db->exec("USE `$schema`");
    $db->exec(file_get_contents($root.'/database/database.sql'));
    insertTestAdministrator($db);
    $runner = new Migrations($db);
    $applied = $runner->run($beforeMigration);
    $verify(count($applied)===45 && end($applied)===$beforeMigration,'El punto de partida tiene exactamente las migraciones 001–045.');
    $verify(!$runner->columnExists('niveles_organizacionales','regla_territorial'),'El esquema inicial carece de las reglas de 046.');

    $db->exec("INSERT INTO organizaciones (id,uuid,organizacion,contacto,registro,f_registro)
        VALUES (1,UUID_TO_BIN(UUID()),'Organización de prueba','Contacto de prueba',1,NOW())");
    $db->exec("INSERT INTO procesos_electorales (id,uuid,organizacion,proceso,tipo,caracter,registro,f_registro) VALUES
        (1,UUID_TO_BIN(UUID()),1,'Elección de prueba A',1,1,1,NOW()),(2,UUID_TO_BIN(UUID()),1,'Elección de prueba B',1,1,1,NOW())");
    $db->exec("INSERT INTO estados (id,estado) VALUES (1,'Estado de prueba')");
    $db->exec("INSERT INTO municipios (id,estado,municipio) VALUES (1,1,'Municipio de prueba')");
    $db->exec("INSERT INTO estructuras_organizacionales (id,uuid,organizacion,nombre,version,creado_por,fecha,fecha_utc)
        VALUES (1,UUID_TO_BIN(UUID()),1,'Estructura preexistente',12,1,'2026-10-25 10:00:00','2026-10-25 16:00:00')");
    $db->exec("INSERT INTO estructuras_procesos (estructura,proceso,fecha,fecha_utc)
        VALUES (1,1,'2026-10-25 10:00:00','2026-10-25 16:00:00'),(1,2,'2026-10-25 10:00:00','2026-10-25 16:00:00')");
    $db->exec("INSERT INTO procesos_estructura_config (proceso,promocion_primera_incorporacion,requiere_aprobacion,aprobador,editado_por,fecha)
        VALUES (1,1,1,1,1,'2026-10-25 10:00:00')");
    $db->exec("INSERT INTO niveles_organizacionales (id,uuid,proceso,nombre,orden,puede_reclutar,permite_mismo_nivel,rol_asociado,fecha) VALUES
        (1,UUID_TO_BIN(UUID()),1,'Nivel A',1,1,1,3,NOW()),(2,UUID_TO_BIN(UUID()),2,'Nivel B',1,1,1,8,NOW())");

    $repository = new StructureRepository($db);
    foreach ([1=>null,2=>1,3=>2,4=>2] as $id=>$parent) {
        $active = $id < 4 ? 1 : 0;
        $removed = $active ? null : '2026-10-26 18:00:00';
        $repository->execute('INSERT INTO personas (id,uuid,organizacion,codigo_persona,nombre,f_registro,registrado_por)
            VALUES (?,UUID_TO_BIN(UUID()),1,?,?,NOW(),1)',[$id,'TEST04600'.$id,'Persona de prueba '.$id]);
        $repository->execute('INSERT INTO estructura (id,uuid,contenedor,persona,nodo_padre,nivel,nombre_nodo,activo,f_asignacion,f_baja)
            VALUES (?,UUID_TO_BIN(UUID()),1,?,?,1,?,?,?,?)',[$id,$id,$parent,'Nodo '.$id,$active,'2026-10-25 10:00:00',$removed]);
        $repository->addClosure($id,$parent);
        foreach ([1,2] as $process) {
            $repository->execute('INSERT INTO estructura_integrantes_procesos (persona,proceso,integrante,nivel,activo,fecha,fecha_baja)
                VALUES (?,?,?,?,?,?,?)',[$id,$process,$id,$process,$active,'2026-10-25 10:00:00',$removed]);
        }
    }
    $db->exec("INSERT INTO estructura_historial (estructura,integrante,proceso,accion,usuario,despues,motivo,fecha,fecha_utc)
        VALUES (1,3,1,'alta',1,'{\"responsible\":2}','Fixture','2026-10-25 10:00:00','2026-10-25 16:00:00')");
    $db->exec("INSERT INTO estructura_transferencias (uuid,estructura,integrante,origen,destino,modalidad,version,solicitante,aprobador,motivo,fecha)
        VALUES (UUID_TO_BIN(UUID()),1,3,2,1,'equipo',12,1,1,'Solicitud preexistente',NOW())");

    $tables = [
        'estructuras_organizacionales','estructuras_procesos','niveles_organizacionales','procesos_estructura_config',
        'estructura','estructura_relaciones','estructura_integrantes_procesos','estructura_historial','estructura_transferencias',
        'personas','permisos_usuarios','permisos_usuarios_tipo','permisos','esquema_migraciones',
    ];
    $columns = $before = [];
    $rows = static function (string $table) use ($db,&$columns): array {
        $list = implode(',',array_map(static fn(string $column): string=>"`$column`",$columns[$table]));
        $filter = match ($table) {
            'esquema_migraciones'=>" WHERE nombre<>'20261221_046_responsabilidades_territoriales.php'",
            'permisos'=>" WHERE LEFT(id,21)<>'estructura.territorio'",
            default=>'',
        };
        $data = $db->query("SELECT $list FROM `$table`$filter")->fetchAll(PDO::FETCH_NUM);
        usort($data,static fn(array $a,array $b): int=>strcmp(serialize($a),serialize($b)));
        return $data;
    };
    foreach ($tables as $table) {
        $columns[$table] = $db->query("SHOW COLUMNS FROM `$table`")->fetchAll(PDO::FETCH_COLUMN);
        $before[$table] = $rows($table);
    }
    $verify(count($before['estructura'])===4 && count($before['estructura_relaciones'])===9 &&
        count($before['estructura_integrantes_procesos'])===8,'Los datos de referencia incluyen profundidad, bajas y dos elecciones.');

    $verify($runner->run($migration)===[$migration],'El actualizador aplica únicamente 046.');
    foreach ($before as $table=>$snapshot) {
        $verify($rows($table)===$snapshot,'Se preservaron todos los valores anteriores en '.$table.'.');
    }
    $verify((int)$db->query('SELECT COUNT(*) FROM niveles_organizacionales WHERE regla_territorial IS NULL')->fetchColumn()===2,
        'Los niveles existentes quedan con la política territorial deshabilitada.');
    $verify((int)$db->query("SELECT COUNT(*) FROM permisos WHERE LEFT(id,21)='estructura.territorio'
        AND ambito='electoral' AND modulo='estructura'")->fetchColumn()===5,'La migración registra los cinco nuevos permisos.');
    $verify((int)$db->query('SELECT COUNT(*) FROM estructura_responsabilidades')->fetchColumn()===0 &&
        (int)$db->query('SELECT COUNT(*) FROM estructura_zonas')->fetchColumn()===0,'Las tablas nuevas comienzan vacías.');

    $db->exec("INSERT INTO estructura_zonas (id,proceso,clave,nombre,geometria) VALUES
        (1,1,'QA','Zona ficticia','{\"type\":\"Polygon\",\"coordinates\":[[[0,0],[1,0],[0,1],[0,0]]]}')");
    $db->exec("INSERT INTO estructura_responsabilidades (integrante,proceso,tipo,zona) VALUES (3,1,'zona',1)");
    $verify((int)$db->query('SELECT referencia FROM estructura_responsabilidades')->fetchColumn()===1,
        'La referencia generada resuelve el identificador de una asignación válida.');
    foreach ([
        ["(integrante,proceso,tipo,zona) VALUES (3,1,'zona',1)",1062,'duplicada'],
        ["(integrante,proceso,tipo,zona) VALUES (3,2,'zona',1)",1452,'zona de otra elección'],
        ["(integrante,proceso,tipo,municipio) VALUES (3,1,'estado',1)",3819,'tipo incompatible'],
        ["(integrante,proceso,tipo,estado,municipio) VALUES (3,1,'estado',1,1)",3819,'referencia ambigua'],
    ] as [$sql,$errorCode,$label]) {
        $actual = null;
        try { $db->exec('INSERT INTO estructura_responsabilidades '.$sql); }
        catch (PDOException $error) { $actual = $error->errorInfo[1]; }
        $verify($actual===$errorCode,'MySQL rechaza la asignación '.$label.' con la restricción esperada.');
    }
    $verify($runner->run($migration)===[],'El ejecutor detecta la migración registrada al volver a ejecutarlo.');
    $runner->applyFile($root.'/database/migrations/'.$migration);
    $verify((int)$db->query('SELECT COUNT(*) FROM estructura_responsabilidades')->fetchColumn()===1 && $rows('estructura_relaciones')===$before['estructura_relaciones'],
        'La reanudación del DDL conserva las asignaciones nuevas y el cierre transitivo existente.');
    echo "MySQL $version · Migración 046: $checks comprobaciones correctas.\n";
} finally {
    $db->exec("DROP DATABASE `$schema`");
}
