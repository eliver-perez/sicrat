<?php

declare(strict_types=1);

use App\Core\Migrations;

require dirname(__DIR__).'/vendor/autoload.php';
require dirname(__DIR__).'/app/Support/helpers.php';
loadEnv(dirname(__DIR__).'/.env');

if (!in_array(env('DB_HOST'),['127.0.0.1','localhost','::1'],true)) {
    throw new RuntimeException('La prueba de migraciones requiere una instancia local desechable.');
}
$directory = dirname(__DIR__).'/database';
$db = new PDO('mysql:host='.env('DB_HOST').';port='.env('DB_PORT',3306).';charset=utf8mb4',
    env('DB_USERNAME'),env('DB_PASSWORD'),[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$files = glob($directory.'/migrations/*.php');
sort($files);
$count = 0;
$verify = static function (bool $condition,string $label) use (&$count): void {
    if (!$condition) throw new RuntimeException($label);
    $count++;
};
$financialSnapshot = static function (PDO $db): array {
    return [
        'caja'=>$db->query('SELECT fecha,SUM(monto*signo) neto FROM finanzas_caja WHERE organizacion=9100 GROUP BY fecha ORDER BY fecha')->fetchAll(PDO::FETCH_ASSOC),
        'inventario'=>$db->query("SELECT almacen,SUM(cantidad) existencia,SUM(valor) valor FROM inventario_movimientos
            WHERE organizacion=9100 AND estado='aplicado' GROUP BY almacen ORDER BY almacen")->fetchAll(PDO::FETCH_ASSOC),
        'movimientos'=>$db->query('SELECT fecha_operacion,tipo,cantidad,valor FROM inventario_movimientos WHERE organizacion=9100 ORDER BY id')->fetchAll(PDO::FETCH_ASSOC),
    ];
};

foreach ([null,22,26] as $from) {
    $name = 'sicrat_phase1_test_'.bin2hex(random_bytes(6));
    $db->exec("CREATE DATABASE `$name` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    try {
        $db->exec("USE `$name`");
        $db->exec(file_get_contents($directory.'/database.sql'));
        if ($from !== null) {
            require_once __DIR__ . '/account-fixtures.php';
            insertTestAdministrator($db);
        }
        $runner = new Migrations($db);
        if ($from === 22) {
            $db->exec('CREATE TABLE esquema_migraciones (nombre VARCHAR(190) PRIMARY KEY, checksum CHAR(64) NOT NULL, aplicada_en DATETIME NOT NULL) ENGINE=InnoDB');
            $register = $db->prepare('INSERT INTO esquema_migraciones VALUES (?,?,UTC_TIMESTAMP())');
            foreach ($files as $file) {
                if (preg_match('/_02[34]_/',basename($file))) break;
                $runner->applyFile($file);
                $register->execute([basename($file),hash_file('sha256',$file)]);
            }
            $db->exec("INSERT INTO organizaciones(uuid,organizacion,contacto,registro,f_registro) VALUES (UNHEX(MD5('ascenso-7')),'Organización ficticia','Contacto',1,'2024-06-10 10:30:00')");
            $org = (int)$db->lastInsertId();
            $db->exec("INSERT INTO procesos_electorales(uuid,organizacion,proceso,tipo,caracter,registro,f_registro)
                VALUES (UNHEX(MD5('proceso-7')),$org,'Elección ficticia',1,1,1,'2024-06-10 10:30:00')");
            $election = (int)$db->lastInsertId();
            $db->exec("INSERT INTO aprobaciones(uuid,organizacion,proceso,entidad,entidad_id,solicitante,regla,fecha,vence_en)
                VALUES (UNHEX(MD5('vencimiento-7')),$org,$election,'personas',1,1,'{}','2024-06-10 11:30:00','2027-06-10 11:30:00')");
            $db->exec("INSERT INTO usuarios_sesiones(id,usuario,token_hash,f_registro,ultima_actividad,expira_en) VALUES
                (UNHEX(MD5('sesion-7')),1,UNHEX(SHA2('dato ficticio de prueba',256)),'2024-06-10 11:30:00','2024-06-10 11:35:00','2024-06-10 19:30:00')");
        }
        if ($from === 26) $runner->run('20261215_026_instantes_estructura.php');
        if ($from !== null) {
            $prior = $db->query('SELECT nombre,checksum,aplicada_en,NULL aplicada_utc FROM esquema_migraciones ORDER BY nombre')->fetchAll(PDO::FETCH_ASSOC);
            $db->exec("INSERT INTO trabajos (id,tipo,payload,disponible_en,fecha)
                VALUES ('c6c4a682-3a4a-4ff6-9a18-60d453260fdb','ficticio','{}','2024-11-03 01:30:00','2024-11-01 13:00:00')");
            $db->exec("INSERT INTO respaldos (id,tipo,usuario,fecha,fin)
                VALUES ('e5646a62-52fb-4695-964a-98500d37aef3','bd',1,'2024-11-03 01:30:00.123456','2024-11-03 01:31:00.234567')");
            $db->exec("INSERT IGNORE INTO organizaciones (id,uuid,organizacion,contacto,registro,f_registro)
                VALUES (9100,UNHEX(MD5('organizacion-7b-archivo')),'Organización histórica 7B','Ficticio',1,'2024-11-03 01:30:00')");
            $db->exec("INSERT INTO estructuras_organizacionales (uuid,organizacion,nombre,fecha)
                VALUES (UNHEX(MD5('estructura-7b-archivo')),9100,'Estructura histórica 7B','2024-11-03 01:30:00')");
            $db->exec("INSERT INTO finanzas_cuentas (id,uuid,organizacion,creado_por,fecha,nombre)
                VALUES (9100,UNHEX(MD5('cuenta-7b-archivo')),9100,1,'2024-11-03 01:30:00','Caja ficticia')");
            $db->exec("INSERT INTO finanzas_caja (organizacion,cuenta,tipo,registro,signo,monto,fecha,usuario) VALUES
                (9100,9100,'ingreso',1,1,75.10,'2024-02-29',1),(9100,9100,'pago',1,-1,22.15,'2024-03-01',1)");
            $db->exec("INSERT INTO inventario_categorias (id,uuid,organizacion,creado_por,fecha,nombre)
                VALUES (9100,UNHEX(MD5('categoria-7b-archivo')),9100,1,'2024-02-29 23:59:00','Categoría ficticia')");
            $db->exec("INSERT INTO inventario_articulos (id,uuid,organizacion,creado_por,fecha,nombre,codigo,categoria,unidad)
                VALUES (9100,UNHEX(MD5('articulo-7b-archivo')),9100,1,'2024-02-29 23:59:00','Artículo ficticio','FICTICIO',9100,'Unidad')");
            $db->exec("INSERT INTO inventario_almacenes (id,uuid,organizacion,creado_por,fecha,nombre)
                VALUES (9100,UNHEX(MD5('almacen-7b-archivo')),9100,1,'2024-02-29 23:59:00','Almacén ficticio')");
            $db->exec("INSERT INTO inventario_movimientos (uuid,organizacion,creado_por,fecha,folio,estado,articulo,almacen,tipo,cantidad,valor,operacion,idempotencia,motivo,fecha_operacion) VALUES
                (UNHEX(MD5('entrada-7b')),9100,1,'2024-03-01 00:01:00','7B-E','aplicado',9100,9100,'entrada',3.200,12.40,UNHEX(MD5('mov-7b-e')),'ficticio-e','Fixture','2024-02-29'),
                (UNHEX(MD5('salida-7b')),9100,1,'2024-03-01 00:02:00','7B-S','aplicado',9100,9100,'salida',-0.350,-1.30,UNHEX(MD5('mov-7b-s')),'ficticio-s','Fixture','2024-03-01')");
            $financialBefore=$financialSnapshot($db);
        }
        $applied = $runner->run();
        $all = $db->query('SELECT * FROM esquema_migraciones ORDER BY nombre')->fetchAll(PDO::FETCH_ASSOC);
        $verify(count($applied)===count($files)-($from ?? 0) && count($all)===count($files),'Migraciones aplicadas hasta el esquema actual.');
        $verify(count(array_filter($all,static fn(array $row): bool => $row['aplicada_utc']!==null))===count($applied),
            'El libro registra en UTC exclusivamente las migraciones observadas durante la ejecución actual.');
        $verify($runner->run()===[],'Reejecución idempotente y huellas verificadas.');
        $expectedAdministrators = $from === null ? 0 : 1;
        $verify((int)$db->query('SELECT COUNT(*) FROM usuarios WHERE tipo_usuario=1')->fetchColumn() === $expectedAdministrators,
            'La instalación limpia inicia sin cuentas y la actualización conserva la cuenta histórica.');
        if ($from !== null) {
            $verify(array_slice($all,0,count($prior))===$prior,'Integridad de las huellas de migraciones previas.');
            $queue = $db->query('SELECT fecha,disponible_en,fecha_utc,disponible_utc FROM trabajos')->fetch(PDO::FETCH_ASSOC);
            $verify($queue===['fecha'=>'2024-11-01 13:00:00','disponible_en'=>'2024-11-03 01:30:00','fecha_utc'=>null,'disponible_utc'=>null],
                'Un trabajo histórico conserva su horario y la ausencia de instante verificable.');
            $copy = $db->query("SELECT fecha,fin,fecha_utc,fin_utc FROM respaldos WHERE id='e5646a62-52fb-4695-964a-98500d37aef3'")->fetch(PDO::FETCH_ASSOC);
            $verify($copy===['fecha'=>'2024-11-03 01:30:00.123456','fin'=>'2024-11-03 01:31:00.234567','fecha_utc'=>null,'fin_utc'=>null],
                'La copia histórica conserva hora, precisión y origen de sus marcas.');
            $structure = $db->query("SELECT fecha,fecha_utc FROM estructuras_organizacionales WHERE uuid=UNHEX(MD5('estructura-7b-archivo'))")->fetch(PDO::FETCH_ASSOC);
            $verify($structure===['fecha'=>'2024-11-03 01:30:00','fecha_utc'=>null],
                'La estructura histórica conserva la marca que pudo caer en una hora repetida.');
            $organization = $db->query('SELECT f_registro,registro_utc,actualizacion_utc FROM organizaciones WHERE id=9100')->fetch(PDO::FETCH_ASSOC);
            $verify($organization===['f_registro'=>'2024-11-03 01:30:00','registro_utc'=>null,'actualizacion_utc'=>null],
                'Administración conserva el registro original que pudo caer en una hora repetida.');
            $financialAfter=$financialSnapshot($db);
            $verify($financialBefore===$financialAfter,'La migración conserva fechas efectivas, caja, existencias y valoración en el lote histórico.');
            echo 'Comparación contable desde '.sprintf('%03d',$from).' '.json_encode($financialAfter,JSON_THROW_ON_ERROR)."\n";
        }
        if ($from === 22) {
            $approval = $db->query('SELECT fecha,vence_en,fecha_utc,vence_utc FROM aprobaciones')->fetch(PDO::FETCH_ASSOC);
            $verify($approval===['fecha'=>'2024-06-10 11:30:00','vence_en'=>'2027-06-10 11:30:00','fecha_utc'=>null,'vence_utc'=>null],
                'La migración conserva fechas de origen histórico.');
            $session = $db->query('SELECT expira_en,expira_utc FROM usuarios_sesiones')->fetch(PDO::FETCH_ASSOC);
            $verify($session===['expira_en'=>'2024-06-10 19:30:00','expira_utc'=>null],'La migración conserva la sesión histórica.');
        }
        $verify($runner->indexExists('trabajos','ix_trabajo_disponible_utc') && $runner->indexExists('trabajos','ix_trabajo_bloqueo_utc')
            && $runner->indexExists('trabajos','ix_trabajo_claim_mixto'),'Índices temporales creados.');
        $verify($runner->indexExists('aprobaciones','ix_aprobacion_lectura'),'Índice que cubre el selector de vencimientos de aprobaciones.');
        $verify((int)$db->query("SELECT COUNT(*) FROM information_schema.referential_constraints WHERE constraint_schema=DATABASE() AND table_name='trabajos'")->fetchColumn() === 3,
            'Se preservan las relaciones de trabajos.');
        echo ($from === null ? 'Instalación limpia' : sprintf('Actualización desde %03d',$from)).': '.count($all)." migraciones registradas.\n";
    } finally {
        $db->exec("DROP DATABASE `$name`");
    }
}
echo "$count comprobaciones de migraciones en ".$db->query('SELECT VERSION()')->fetchColumn().".\n";
