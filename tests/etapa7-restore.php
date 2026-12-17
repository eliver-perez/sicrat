<?php

declare(strict_types=1);

use App\Services\Common\{ActorContext,BackupService,DatabaseDump,FilesystemBackupDestination,PrivateStorage,RestoreService};
use App\Repositories\CommonRepository;
use App\Services\Common\Values;

$origin = new CommonRepository($connection);
$privateFiles = new PrivateStorage($environment['PRIVATE_STORAGE_PATH']);
$backupsPath = new FilesystemBackupDestination($environment['BACKUP_STORAGE_PATH']);
$dumpConfig = (new DatabaseDump())->configuration();
$dumpConfig['database'] = $databaseName;
$dump = new DatabaseDump($dumpConfig);
$service = new BackupService($origin,$backupsPath,$privateFiles,$dump);
$restoreName = 'sicrat_phase1_test_'.bin2hex(random_bytes(6));
$restoredServer = null;
$sourceUrl = $baseUrl;
$connection->exec("CREATE DATABASE `$restoreName` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
try {
    $_ENV['RESTORE_DATABASE'] = $restoreName;
    $_ENV['RESTORE_FILES_PATH'] = $temporaryDirectory.'/etapa7-restored-files';
    $evidence = (new ActorContext($origin))->run(1,null,function () use (
        $origin,$service,$dump,$privateFiles,$connection,$restoreName,$temporaryDirectory
    ): array {
        $copy = $service->request('completo');
        $service->perform($copy);
        $service->verify($copy);
        $backupRecord = $origin->one('SELECT manifiesto,sha256,fecha_utc,inicio_utc,fin_utc,verificado_utc FROM respaldos WHERE id=?',[$copy]);
        $manifest = json_decode($backupRecord['manifiesto'],true,512,JSON_THROW_ON_ERROR);
        verify(count($manifest['cartography'])>=3 && count($manifest['files'])>=2,'El respaldo cita las versiones y contiene archivos protegidos.');
        $restorer = new RestoreService($origin,$service,$privateFiles,$dump);
        $review = $restorer->preview($copy);
        $restoration = $restorer->request($copy,$review['confirmation'],$review['review']);
        $restorer->perform($restoration);
        $restored=$origin->one('SELECT estado,fecha_utc,inicio_utc,fin_utc FROM restauraciones WHERE id=?',[$restoration]);
        verify($restored['estado']==='completada','Restauración integral de Etapa 7 completada.');
        verify($backupRecord['fecha_utc']!==null && $backupRecord['inicio_utc']<=$backupRecord['fin_utc']
            && $backupRecord['verificado_utc']!==null && $restored['fecha_utc']<=$restored['inicio_utc']
            && $restored['inicio_utc']<=$restored['fin_utc'],'La copia y la restauración dejan transiciones coherentes en UTC.');
        $archivedBackup=$origin->one("SELECT fecha_utc,inicio_utc FROM `$restoreName`.respaldos WHERE id=?",[$copy]);
        verify($archivedBackup['fecha_utc']===$backupRecord['fecha_utc'] && $archivedBackup['inicio_utc']===$backupRecord['inicio_utc'],
            'El volcado restaura las marcas UTC guardadas antes de producirse.');
        $checksums = [];
        $source = $dump->database();
        foreach (['organizaciones','procesos_electorales','usuarios','permisos_usuarios','personas','archivos','archivos_variantes',
            'eventos','eventos_participantes','operaciones_historial','exportaciones','personas_procesos',
            'personas_domicilios','geografia_ubicaciones','geocodificacion_lotes','casos_categorias','casillas_procesos','modulos_organizaciones',
            'finanzas_caja','inventario_movimientos','estadisticas_publicaciones','geo_territorial_versiones',
            'geo_territorial_activas','geo_territorial_areas','geo_territorial_relaciones','esquema_migraciones'] as $table) {
            $hashes = $connection->query("CHECKSUM TABLE `$source`.`$table`,`$restoreName`.`$table`")->fetchAll(PDO::FETCH_COLUMN,1);
            verify($hashes[0]!==null && $hashes[0]===$hashes[1],'La restauración conserva '.$table.'.');
            $checksums[$table] = $hashes[1];
        }
        foreach ($manifest['files'] as $relative=>$metadata) {
            $restoredPath = $temporaryDirectory.'/etapa7-restored-files/'.$relative;
            verify(is_file($restoredPath) && hash_equals($metadata['hash'],hash_file('sha256',$restoredPath)),'Coincide la huella del archivo restaurado.');
        }
        return ['engine'=>$connection->query('SELECT VERSION()')->fetchColumn(),'backup_sha256'=>$backupRecord['sha256'],
            'files_verified'=>count($manifest['files']),'territory'=>$manifest['cartography'],'table_checksums'=>$checksums,
            'temporal_utc'=>['backup'=>array_intersect_key($backupRecord,array_flip(['fecha_utc','inicio_utc','fin_utc','verificado_utc'])),'restore'=>$restored]];
    });

    $listener = stream_socket_server('tcp://127.0.0.1:0');
    if ($listener===false) throw new RuntimeException('No se consiguió un puerto para la aplicación restaurada.');
    $endpoint = stream_socket_get_name($listener,false);
    fclose($listener);
    $baseUrl = 'http://'.$endpoint;
    $restoredSessions = $temporaryDirectory.'/restored-sessions';
    mkdir($restoredSessions,0700);
    $restoredEnvironment = array_replace($environment,[
        'DB_DATABASE'=>$restoreName,
        'APP_URL'=>$baseUrl,
        'PRIVATE_STORAGE_PATH'=>$_ENV['RESTORE_FILES_PATH'],
    ]);
    $restoredServer = proc_open([PHP_BINARY,'-d','session.save_path='.$restoredSessions,'-S',$endpoint,
        '-t',dirname(__DIR__).'/public',__DIR__.'/router.php'],[
        0=>['pipe','r'],1=>['file',$temporaryDirectory.'/restoration-server.log','a'],
        2=>['file',$temporaryDirectory.'/restoration-server.log','a'],
    ],$restoredPipes,dirname(__DIR__),$restoredEnvironment);
    if (!is_resource($restoredServer)) throw new RuntimeException('No se pudo iniciar la aplicación restaurada.');
    fclose($restoredPipes[0]);
    for ($attempt=0;$attempt<50;$attempt++) {
        $probe=@stream_socket_client('tcp://'.$endpoint,$code,$error,0.1);
        if ($probe!==false) { fclose($probe); break; }
        usleep(100000);
    }
    $restoredToken=login('restored-admin','administrador',' nueva contraseña ');
    verify(request('restored-admin','POST','/api/auth/election',['process'=>$dashboardElection],$restoredToken)['status']===200,
        'La cuenta restaurada puede seleccionar la elección conservada.');
    login('restored-restricted','dashboard-a','Dashboard segura 2026');
    verify(request('restored-restricted','GET','/api/territory/administration')['status']===403,
        'El usuario restaurado conserva la restricción administrativa.');
    $restoredPhoto=$origin->one("SELECT a.uuid,v.sha256 FROM `$restoreName`.personas p
        JOIN `$restoreName`.archivos a ON a.id=p.fotografia
        JOIN `$restoreName`.archivos_variantes v ON v.archivo=a.id AND v.variante='thumb'
        WHERE p.organizacion=1 AND a.estado='activo' ORDER BY p.id LIMIT 1");
    verify($restoredPhoto!==null,'El catálogo conservó una referencia activa de fotografía y miniatura.');
    $media='/media/'.Values::uuidText($restoredPhoto['uuid']).'?size=thumb';
    verify(request('restored-guest','GET',$media)['status']===401,'Los archivos restaurados conservan la protección de sesión.');
    $servedPhoto=request('restored-admin','GET',$media);
    verify($servedPhoto['status']===200 && hash_equals($restoredPhoto['sha256'],hash('sha256',$servedPhoto['body'])),
        'La aplicación restaurada entrega la miniatura autorizada con la misma huella.');
    $territoryResponse=request('restored-admin','GET','/api/territory/layer?state=28&source=INEGI&version=mg-eic-2025-edicion-2026&type=municipio');
    verify($territoryResponse['status']===200 && isset($territoryResponse['headers']['etag']),
        'La aplicación restaurada entrega la geometría autorizada con su validador.');
    $evidence['http_verified']=['login','election','restricted_administration','protected_thumbnail','municipal_geometry'];
    file_put_contents($temporaryDirectory.'/etapa7-restauracion.json',json_encode($evidence,JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR));
    echo "Etapa 7: restauración con fotografías, evidencias y versiones territoriales comprobada.\n";
} finally {
    if (is_resource($restoredServer)) { proc_terminate($restoredServer); proc_close($restoredServer); }
    $baseUrl = $sourceUrl;
    unset($_ENV['RESTORE_DATABASE'],$_ENV['RESTORE_FILES_PATH']);
    $connection->exec("DROP DATABASE `$restoreName`");
}
