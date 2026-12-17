<?php

declare(strict_types=1);
require dirname(__DIR__).'/vendor/autoload.php';require dirname(__DIR__).'/app/Support/helpers.php';loadEnv(dirname(__DIR__).'/.env');
$db=new PDO('mysql:host='.env('DB_HOST').';port='.env('DB_PORT',3306).';charset=utf8mb4',env('DB_USERNAME'),env('DB_PASSWORD'),[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);$name='sicrat_post7_resume_'.bin2hex(random_bytes(6));$checks=0;
function resumeMigrationCheck(bool $condition,string $message): void {global $checks;if(!$condition)throw new RuntimeException($message);$checks++;}
function resumeMigrationReject(callable $work): void {try{$work();}catch(RuntimeException $error){resumeMigrationCheck(str_contains($error->getMessage(),'incompatible'),'Conflicto reconocido antes del DDL.');return;}throw new RuntimeException('Se aceptó un conflicto.');}
try{
 $db->exec('CREATE DATABASE `'.$name.'` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');$db->exec('USE `'.$name.'`');foreach(explode(';',file_get_contents(dirname(__DIR__).'/database/database.sql')) as $sql)if(trim($sql)!=='')$db->exec($sql);
 require_once __DIR__ . '/account-fixtures.php';
 insertTestAdministrator($db);
 $db->exec('CREATE TABLE esquema_migraciones(nombre VARCHAR(190) PRIMARY KEY,checksum CHAR(64),aplicada_en DATETIME)');$runner=new App\Core\Migrations($db);$file=dirname(__DIR__).'/database/migrations/20261014_010_padron_tipos_casilla.php';
 foreach(glob(dirname(__DIR__).'/database/migrations/*.php') as $old)if($old<$file){(require $old)($db,$runner);$db->prepare('INSERT INTO esquema_migraciones VALUES(?,?,NOW())')->execute([basename($old),hash_file('sha256',$old)]);}
 $db->prepare("INSERT INTO organizaciones(uuid,organizacion,f_registro) VALUES(?,'Histórica',NOW())")->execute([random_bytes(16)]);
 $db->exec("INSERT INTO estados(estado) VALUES('Histórico');INSERT INTO municipios(estado,municipio) VALUES(1,'Histórico');INSERT INTO secciones_electorales(uuid,estado,municipio,seccion,registro,f_registro) VALUES(UNHEX('75cca77a0d5a3a314a6654e00167a5de'),1,1,7500,1,NOW());INSERT INTO casillas(uuid,seccion,casilla,tipo,registro,f_registro) VALUES(UNHEX('2e53ddc4e5a90623f3cb4ea949b4fe5a'),1,'Histórica','TIPO HISTÓRICO',1,NOW())");
 $id='00000000-0000-4000-8000-000000000001';$db->prepare("INSERT INTO personas_importaciones(id,organizacion,usuario,encabezados,estado,total,f_registro,expira_en) VALUES(?,1,1,'[\"name\"]','revision',1,NOW(),DATE_ADD(NOW(),INTERVAL 1 DAY))")->execute([$id]);$db->prepare("INSERT INTO personas_importacion_filas(importacion,fila,datos,estado) VALUES(?,1,'[\"Persona histórica\"]','pendiente')")->execute([$id]);
 $before=[];$columns=[];foreach($db->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN) as $table){$columns[$table]=$db->query('SHOW COLUMNS FROM '.$table)->fetchAll(PDO::FETCH_COLUMN);$before[$table]=$db->query('SELECT * FROM '.$table.' ORDER BY 1')->fetchAll(PDO::FETCH_ASSOC);}
 $db->exec('CREATE TABLE casillas_tipos(codigo INT PRIMARY KEY)');resumeMigrationReject(fn()=>(require $file)($db,$runner));resumeMigrationCheck(!$runner->columnExists('personas_importaciones','modo'),'Conflicto no toca importaciones.');$db->exec('DROP TABLE casillas_tipos');
 resumeMigrationCheck($runner->run('20261014_010_padron_tipos_casilla.php')===[basename($file)],'Desde 009 sólo aplica 010.');
 foreach($before as $table=>$rows){$now=$db->query('SELECT '.implode(',',$columns[$table]).' FROM '.$table.' ORDER BY 1')->fetchAll(PDO::FETCH_ASSOC);if($table==='esquema_migraciones'){foreach($rows as $row)resumeMigrationCheck(in_array($row,$now,true),'Preserva checksum anterior.');}else resumeMigrationCheck($now===$rows,'Preserva todos los datos de '.$table);}
 resumeMigrationCheck($db->query('SELECT modo FROM personas_importaciones')->fetchColumn()==='batches','Importación anterior conserva modo de revisión por lotes.');resumeMigrationCheck($db->query("SELECT codigo FROM casillas_tipos WHERE codigo='TIPO HISTÓRICO'")->fetchColumn()==='TIPO HISTÓRICO','Reutiliza tipo histórico sin renombrar casilla.');
 $db->exec("UPDATE casillas_tipos SET activo=0 WHERE codigo='BASICA'");$snapshot=$db->query('SELECT * FROM casillas_tipos ORDER BY codigo')->fetchAll(PDO::FETCH_ASSOC);resumeMigrationCheck($runner->run('20261014_010_padron_tipos_casilla.php')===[],'Reentrada con checksum.');(require $file)($db,$runner);resumeMigrationCheck($snapshot===$db->query('SELECT * FROM casillas_tipos ORDER BY codigo')->fetchAll(PDO::FETCH_ASSOC),'Reentrada directa no duplica catálogo ni reactiva tipos.');
 $db->exec('ALTER TABLE personas_importaciones MODIFY modo VARCHAR(20) NULL');resumeMigrationReject(fn()=>(require $file)($db,$runner));resumeMigrationCheck($snapshot===$db->query('SELECT * FROM casillas_tipos ORDER BY codigo')->fetchAll(PDO::FETCH_ASSOC),'Columna incompatible no cambia catálogo.');
 echo 'OK: '.$checks." comprobaciones de migración 010, conservación e idempotencia.\n";
}finally{$db->exec('DROP DATABASE IF EXISTS `'.$name.'`');}
