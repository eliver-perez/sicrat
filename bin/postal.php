<?php
declare(strict_types=1);

use App\Services\PostalCatalog;
use App\Services\Territory\Catalog;

if (PHP_SAPI!=='cli') exit(1);
require dirname(__DIR__).'/vendor/autoload.php';
require dirname(__DIR__).'/app/Support/helpers.php';
loadEnv(dirname(__DIR__).'/.env');

if ($argc<4 || !in_array($argv[1],['check','load'],true)) {
    exit("php bin/postal.php check|load /ruta/CPdescarga.zip AAAA-MM-DD [19]\n");
}
$date=App\Services\Common\Values::date($argv[3]);
$state=$argv[4] ?? null;
if ($state!==null && !isset(Catalog::STATES[$state])) throw new RuntimeException('Clave de entidad inválida.');
$zip=new ZipArchive();
if ($zip->open($argv[2])!==true || ($zip->statName('CPdescarga.txt')['size'] ?? PHP_INT_MAX)>40000000) throw new RuntimeException('Se requiere el ZIP TXT de Correos de México.');
$fp=$zip->getStream('CPdescarga.txt');
if (!str_contains(fgets($fp),'Correos de M')) throw new RuntimeException('Fuente postal desconocida.');
// El TXT estatal coloca c_CP al final. Usar nombres en ambos formatos.
$head=array_flip(explode('|',trim(fgets($fp))));
$required=['d_codigo','d_asenta','d_tipo_asenta','D_mnpio','c_estado','c_mnpio','id_asenta_cpcons'];
if (array_diff($required,array_keys($head))) throw new RuntimeException('Cabecera SEPOMEX desconocida.');
$indexes=array_map(fn($name)=>$head[$name],$required);
$hash=hash_file('sha256',$argv[2]);
$manifest=null;
if (is_file($argv[2].'.json')) {
    $manifest=json_decode(file_get_contents($argv[2].'.json'),true,512,JSON_THROW_ON_ERROR);
    if (($manifest['sha256'] ?? '')!==$hash || ($manifest['date'] ?? '')!==$date) throw new RuntimeException('La edición o huella difiere del manifiesto.');
}
$db=(new App\Core\Database())->getConnection();
$repo=new App\Repositories\CommonRepository($db);
$states=[];
foreach ($repo->rows('SELECT id,estado FROM estados') as $row) {
    $states[PostalCatalog::key($row['estado'])]=$row['id'];
}
$aliases=['05'=>'Coahuila','15'=>'Estado de México','16'=>'Michoacán','30'=>'Veracruz'];
$keys=[];
foreach (Catalog::STATES as $key=>$label) {
    $keys[$key]=$states[PostalCatalog::key($label)] ?? $states[PostalCatalog::key($aliases[$key] ?? '')] ?? null;
}
if (!$db->query("SELECT GET_LOCK(CONCAT(DATABASE(),':sepomex'),5)")->fetchColumn()) throw new RuntimeException('Otra carga está en curso.');
$stats=['sha256'=>$hash,'edicion'=>$date,'filas'=>0,'municipios_nuevos'=>0,'nuevas'=>0,'revision'=>0];
$db->beginTransaction();
try {
    // Correspondencias revisadas. Nunca usar el número interno como clave INEGI.
    $legacy=[
        '07017'=>'Cintalapa','08056'=>'Rosario','11032'=>'San José Iturbide','12006'=>'Apaxtla',
        '14098'=>'Tlaquepaque','15001'=>'Acambay','17013'=>'Jonacatepec','20034'=>'Guadalupe Ramírez',
        '20038'=>'Villa Hidalgo','20043'=>'Juchitán de Zaragoza','20045'=>'Magdalena Apasco',
        '20059'=>'Miahuatlán de Porfirio Díaz','20067'=>'Heroica Ciudad de Oaxaca de Juárez',
        '20124'=>'San Blas Atempa','20238'=>'San Martín de los Cansecos','20549'=>'Tezoatlán de Segura y Luna',
        '23008'=>'Solidaridad','24001'=>'Ahualulco','29031'=>'Santiago Tetla','30105'=>'Medellín','31095'=>'Tixpehual',
    ];
    $official=[];
    $cities=[];
    foreach ($keys as $code=>$id) {
        if ($state && $code!=$state) continue;
        if (!$id) throw new RuntimeException("Falta identificar la entidad $code.");
        $path=dirname($argv[2])."/sicrat-inegi-$code.json";
        if ($manifest && ($manifest['inegi'][basename($path)] ?? '')!==hash_file('sha256',$path)) throw new RuntimeException("Revisa el archivo municipal de $code.");
        $info=json_decode(file_get_contents($path),true,512,JSON_THROW_ON_ERROR);
        if (empty($info['datos'])) throw new RuntimeException("Faltan municipios de INEGI para $code.");
        $local=[];
        foreach ($repo->rows('SELECT * FROM municipios WHERE estado=? ORDER BY id FOR UPDATE',[$id]) as $row) {
            $local[PostalCatalog::key($row['municipio'])][]=$row;
        }
        $missing=[];
        $homonyms=array_count_values(array_map(PostalCatalog::key(...),array_column($info['datos'],'nomgeo')));
        foreach ($info['datos'] as $item) {
            $key=$item['cvegeo'];
            $name=$item['nomgeo'];
            if (!preg_match('/^\d{5}$/D',$key) || substr($key,0,2)!=$code || isset($official[$key])) throw new RuntimeException("Clave INEGI incompatible $key.");
            $official[$key]=$name;
            $lookup=PostalCatalog::key($name);
            if (!isset($local[$lookup]) && isset($legacy[$key])) $lookup=PostalCatalog::key($legacy[$key]);
            if ($homonyms[PostalCatalog::key($name)]>1) {
                $name.=" [$key]";
                $lookup=PostalCatalog::key($name);
            }
            $match=$local[$lookup] ?? [];
            if (count($match)===1 && in_array($match[0]['clave'],[null,'',$key,substr($key,2)],true)) {
                $cities[$key]=$match[0]['id'];
                unset($local[$lookup]);
            } else $missing[$key]=$name;
        }
        // No insertar municipios dudosos donde aún hay nombres sin reconciliar.
        $unmatched=array_diff(array_keys($local),['ZAPOTLAN DE MORELOS','NUEVO PROGRESO','SAN MIGUEL XOXTLA','SANTIAGO TETLA',
            'SAN JUAN MIXTEPEC','SAN PEDRO MIXTEPEC']);
        foreach ($missing as $key=>$name) {
            if ($unmatched || isset($local[PostalCatalog::key(preg_replace('/ \[\d{5}\]$/','',$name))])) continue;
            $cities[$key]=$repo->insert('INSERT INTO municipios(estado,municipio,clave) VALUES(?,?,?)',[$id,$name,$key]);
            $stats['municipios_nuevos']++;
        }
    }
    $collation=$db->query("SELECT COLLATION_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='colonias' AND COLUMN_NAME='colonia'")->fetchColumn();
    if (!preg_match('/^utf8mb4_[a-z0-9_]+$/D',$collation)) throw new RuntimeException('Usa un catálogo utf8mb4.');
    $db->exec("CREATE TEMPORARY TABLE carga_cp (
        entidad CHAR(2),clave CHAR(3),asentamiento CHAR(4),nombre VARCHAR(150),municipio_fuente VARCHAR(150),
        cp CHAR(5),tipo VARCHAR(80),municipio INT,normalizado VARCHAR(180),colonia INT,revision VARCHAR(120),
        PRIMARY KEY(entidad,clave,asentamiento),KEY(municipio,normalizado,cp),KEY(colonia)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=$collation");
    $buffer=[];
    $flush=static function () use (&$buffer,$repo) {
        if (!$buffer) return;
        $repo->execute('INSERT INTO carga_cp VALUES '.implode(',',array_fill(0,count($buffer),'(?,?,?,?,?,?,?,?,?,NULL,?)')),array_merge(...$buffer));
        $buffer=[];
    };
    while (($line=fgets($fp))!==false) {
        if (trim($line)==='') continue;
        $parts=explode('|',mb_convert_encoding(rtrim($line,"\r\n"),'UTF-8','Windows-1252'));
        if (count($parts)!==count($head)) throw new RuntimeException('Fila postal incompleta.');
        [$cp,$name,$type,$city,$entity,$municipality,$place]=array_map(fn($index)=>$parts[$index],$indexes);
        if ($state && $entity!==$state) continue;
        $key=$entity.$municipality;
        if (!preg_match('/^\d{9}$/D',$key.$place) || !PostalCatalog::postal($cp) || trim($name)==='') throw new RuntimeException('Identificador o CP inválido.');
        $reason=empty($cities[$key]) ? 'Municipio sin vínculo verificado' : null;
        $buffer[]=[$entity,$municipality,$place,trim($name),$city,$cp,$type,$cities[$key] ?? null,PostalCatalog::key($name),$reason];
        $stats['filas']++;
        if (count($buffer)===500) $flush();
    }
    $flush();
    if (!$stats['filas']) throw new RuntimeException('Sin registros para el filtro.');
    $db->exec("UPDATE carga_cp s JOIN geografia_postal p ON p.entidad COLLATE $collation=s.entidad AND p.clave COLLATE $collation=s.clave AND p.asentamiento COLLATE $collation=s.asentamiento
        LEFT JOIN colonias c ON c.id=p.colonia SET s.colonia=p.colonia,
        s.revision=CASE WHEN p.colonia IS NULL THEN s.revision WHEN c.activo=0 OR s.municipio IS NULL OR c.municipio<>s.municipio
            OR c.colonia<>s.nombre OR NOT(c.codigo_postal<=>s.cp) THEN 'Diferencia con el catálogo vinculado' ELSE NULL END");
    $db->exec("CREATE TEMPORARY TABLE cruces_cp AS SELECT s.entidad,s.clave,s.asentamiento,
        COUNT(c.id) n,MIN(c.id) destino,MAX(c.activo) activo,MIN(c.colonia=s.nombre) exacta
        FROM carga_cp s JOIN colonias c ON c.municipio=s.municipio AND c.normalizado=s.normalizado AND c.codigo_postal=s.cp
        WHERE s.colonia IS NULL GROUP BY s.entidad,s.clave,s.asentamiento");
    $db->exec("UPDATE carga_cp s JOIN cruces_cp x USING(entidad,clave,asentamiento)
        SET s.colonia=IF(x.n=1 AND x.activo AND x.exacta,x.destino,NULL),
        s.revision=IF(x.n=1 AND x.activo AND x.exacta,NULL,'Coincidencia local para revisar')");
    $db->exec("UPDATE carga_cp s JOIN colonias c ON c.municipio=s.municipio AND c.normalizado=s.normalizado AND c.codigo_postal IS NULL
        SET s.revision='Registro local sin CP' WHERE s.colonia IS NULL");
    $stats['nuevas']=$db->exec("INSERT INTO colonias(municipio,colonia,codigo_postal,normalizado,origen)
        SELECT municipio,MIN(nombre),cp,MIN(normalizado),'sepomex' FROM carga_cp WHERE revision IS NULL AND colonia IS NULL
        GROUP BY municipio,nombre,cp");
    $db->exec("UPDATE carga_cp s JOIN colonias c ON c.municipio=s.municipio AND c.colonia=s.nombre AND c.codigo_postal=s.cp AND c.localidad IS NULL
        SET s.colonia=c.id WHERE s.colonia IS NULL AND s.revision IS NULL");
    $db->exec("INSERT INTO codigos_postales(codigo_postal,colonia,localidad,municipio)
        SELECT DISTINCT s.cp,s.colonia,c.localidad,s.municipio FROM carga_cp s JOIN colonias c ON c.id=s.colonia
        LEFT JOIN codigos_postales p ON p.colonia=s.colonia AND p.codigo_postal=s.cp
        WHERE s.revision IS NULL AND p.id IS NULL");
    $repo->execute("INSERT INTO geografia_postal(entidad,clave,asentamiento,nombre,municipio_fuente,cp,tipo,colonia,revision,edicion,archivo)
        SELECT entidad,clave,asentamiento,nombre,municipio_fuente,cp,tipo,colonia,revision,?,? FROM carga_cp WHERE 1=1
        ON DUPLICATE KEY UPDATE nota=IF(archivo=VALUES(archivo),nota,NULL),revisor=IF(archivo=VALUES(archivo),revisor,NULL),
        nombre=VALUES(nombre),municipio_fuente=VALUES(municipio_fuente),cp=VALUES(cp),tipo=VALUES(tipo),
        colonia=VALUES(colonia),revision=VALUES(revision),edicion=VALUES(edicion),archivo=VALUES(archivo)",[$date,$hash]);
    $stats+=$repo->one('SELECT COUNT(DISTINCT municipio) municipios,COUNT(DISTINCT colonia) colonias,COUNT(DISTINCT cp) cp FROM carga_cp');
    $stats['referencias_vinculadas']=(int)$db->query('SELECT COUNT(*) FROM carga_cp WHERE colonia IS NOT NULL AND revision IS NULL')->fetchColumn();
    $stats['revision']=(int)$db->query('SELECT COUNT(*) FROM carga_cp WHERE revision IS NOT NULL')->fetchColumn();
    $stats['reutilizadas']=$stats['colonias']-$stats['nuevas'];
    $stats['cp_vinculados']=(int)$db->query('SELECT COUNT(DISTINCT cp) FROM carga_cp WHERE revision IS NULL')->fetchColumn();
    if ($argv[1]==='load') $db->commit();
    else $db->rollBack();
    echo json_encode($stats,JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE),PHP_EOL;
} finally {
    if ($db->inTransaction()) $db->rollBack();
    $db->query("SELECT RELEASE_LOCK(CONCAT(DATABASE(),':sepomex'))");
}
