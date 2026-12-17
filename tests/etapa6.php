<?php

use App\Services\Common\Values;
use App\Services\Statistics\Period;

$stage6Start = $checks;
$connection->exec("UPDATE usuarios SET nombre='Administración ficticia',paterno='SICRAT',materno=NULL WHERE id=1");
$reference = new DateTimeImmutable('today');
[$custom,$comparison]=Period::resolve(['period'=>'custom','from'=>'2026-05-10','to'=>'2026-05-16','compare'=>'1']);
verify($custom->label()==='2026-05-10 a 2026-05-16' && $comparison->label()==='2026-05-03 a 2026-05-09','Etapa 6: periodos de igual duración.');
dashboardApi('/api/statistics',client:'a',status:403);
foreach (['estadisticas','finanzas','inventario'] as $module) {
    dashboardApi('/api/organizations/'.$organizationIds[0].'/modules/'.$module,'PUT',['authorized'=>1,'selected'=>1]);
}
$grants = $connection->prepare("UPDATE permisos_usuarios SET valor=1,alcance='eleccion' WHERE usuario=? AND proceso=? AND permiso=?");
foreach (['estadisticas.ver','personas.ver','exportaciones.generar','exportaciones.descargar'] as $permission) {
    $grants->execute([$dashboardIds['a'],$dashboardProcess,$permission]);
}
$adminStats = dashboardApi('/api/statistics');
verify(count($adminStats['sections'])===9 && $adminStats['can_export'],'Etapa 6: nueve secciones con fuentes habilitadas.');
$restricted = dashboardApi('/api/statistics',client:'a');
verify(!in_array('resources',array_column($restricted['sections'],'id'),true),'Etapa 6: Estadísticas no habilita Finanzas ni Inventario.');
dashboardApi('/api/statistics/resources',client:'a',status:403);
dashboardApi('/api/statistics/overview?process=2&organization=2',client:'b',status:403);
$overview = dashboardApi('/api/statistics/overview?period=all',client:'a');
$stats = array_column($overview['metrics'],'value','id');
verify($stats['people']===3 && $stats['tareas_activity']===1 && $stats['eventos_activity']===1,
    'Etapa 6: inventario actual y series operativas de referencia '.json_encode($stats));
$registration = $connection->prepare('SELECT p.id,p.f_registro,p.registro_utc FROM personas p
    JOIN personas_procesos pp ON pp.persona=p.id WHERE pp.proceso=? AND p.organizacion=1 AND pp.activo=1 ORDER BY p.id LIMIT 1');
$registration->execute([$dashboardProcess]);
$registrationBefore = $registration->fetch(PDO::FETCH_ASSOC);
$stamp = $connection->prepare('UPDATE personas SET f_registro=?,registro_utc=? WHERE id=?');
try {
    $stamp->execute(['2024-03-01 01:00:00','2024-03-01 02:00:00',$registrationBefore['id']]);
    $leapDay = dashboardApi('/api/statistics/overview?period=custom&from=2024-02-29&to=2024-02-29',client:'a');
    $marchDay = dashboardApi('/api/statistics/overview?period=custom&from=2024-03-01&to=2024-03-01',client:'a');
    verify(array_column($leapDay['metrics'],'value','id')['people_created']===1
        && array_column($marchDay['metrics'],'value','id')['people_created']===0,
        'Estadísticas usa el día civil derivado del alta UTC aunque su copia histórica aparezca en el mes siguiente.');
} finally {
    $stamp->execute([$registrationBefore['f_registro'],$registrationBefore['registro_utc'],$registrationBefore['id']]);
}
foreach ($adminStats['sections'] as $tab) {
    foreach (array_keys($tab['sources'] ?: [''=>'']) as $source) {
        $data = dashboardApi('/api/statistics/'.$tab['id'].'?period=all'.($source ? '&source='.$source : ''));
        verify($data['title']===$tab['label'],'Etapa 6: respuesta autorizada de '.$tab['id'].' '.$source);
    }
}
$map = dashboardApi('/api/territorial-geometries?area=28');
verify(count($map['features'])===44 && str_contains($map['metadata']['version'],'INEGI'),
    'Etapa 6: INEGI Tamaulipas, área estatal y 43 municipales.');
verify($map['features'][0]['properties']['code']==='28' && in_array($map['features'][0]['geometry']['type'],['Polygon','MultiPolygon'],true),
    'Etapa 6: el área estatal conserva su clave y geometría poligonal.');
$territory = dashboardApi('/api/statistics/territory?area=28&layer=eventos');
verify(count($territory['map']['collection']['features'])===44,'Etapa 6: coropleta con geometrías bajo demanda.');
$connection->exec("INSERT INTO estados(estado) VALUES ('Tamaulipas')");
$tam = (int)$connection->lastInsertId();
$connection->prepare("INSERT INTO municipios(estado,clave,municipio) VALUES (?,'032','Reynosa')")->execute([$tam]);
App\Services\Statistics\Geometries::install($connection,dirname(__DIR__).'/database/geometries/tamaulipas');
$case = $connection->prepare("INSERT INTO peticiones(uuid,organizacion,proceso,capturado_por,categoria,descripcion,prioridad,estado,fecha,folio)
    VALUES (?,1,?,1,'Sedes ficticias','Reporte administrativo sintético',2,'abierta',NOW(),?)");
$site = $connection->prepare("INSERT INTO operaciones_sedes
    (entidad,registro,lugar,latitud,longitud,origen_ubicacion,precision_ubicacion,verificacion_ubicacion,municipio_publico)
    VALUES ('peticiones',?,'Sede ficticia',26.08,-98.27,'catalogo','punto','verificada','Reynosa, Tamaulipas')");
for ($index=1;$index<=15;$index++) {
    $case->execute([random_bytes(16),$dashboardProcess,'QA6-SEDE-'.$index]);
    $site->execute([(int)$connection->lastInsertId()]);
}
$bands=dashboardApi('/api/statistics/territory?area=28&layer=peticiones');
$mapped=array_column(array_column($bands['map']['collection']['features'],'properties'),null,'code')['28032'];
verify($mapped['minimum']===10 && $mapped['maximum']===19 && !isset($mapped['total']),
    'Etapa 6: vínculo oficial y coropleta conservan la banda 10–19.');
$mapRepo=new App\Services\Statistics\Geometries(new App\Repositories\CommonRepository($connection));
verify($mapRepo->verifyPoint(['state'=>'Tamaulipas','municipality'=>'Reynosa'],-98.27,26.08)['inside']
    && !$mapRepo->verifyPoint(['state'=>'Tamaulipas','municipality'=>'Reynosa'],-110,25)['inside'],
    'Contraste municipal válido para una sede pública.');
dashboardApi('/api/statistics/population?process=2',client:'b',status:403);
dashboardApi('/api/statistics/publications','POST',[],client:'a',status:403);
echo 'Etapa 6: '.($checks-$stage6Start)." comprobaciones de Estadísticas.\n";

// Finanzas e Inventario con flujos reales por sus interfaces normales.
$incomeCategory=dashboardApi('/api/resources/categorias','POST',['nombre'=>'Ingresos QA','tipo'=>'ingreso'])['uuid'];
$expenseCategory=dashboardApi('/api/resources/categorias','POST',['nombre'=>'Egresos QA','tipo'=>'gasto'])['uuid'];
$bank=dashboardApi('/api/resources/cuentas','POST',['nombre'=>'Caja de pruebas'])['uuid'];
$method=dashboardApi('/api/resources/metodos','POST',['nombre'=>'Transferencia de pruebas','tipo'=>'transferencia'])['uuid'];
dashboardApi('/api/resources/ingresos','POST',['categoria'=>$incomeCategory,'concepto'=>'Ingreso sintético',
    'fuente'=>'Aportación de prueba','monto'=>'1234.56','estado'=>'recibido','cuenta'=>$bank,'metodo'=>$method]);
$expense=dashboardApi('/api/resources/gastos','POST',['categoria'=>$expenseCategory,'beneficiario'=>$dashboardPeople['a'],
    'concepto'=>'Material de laboratorio','monto'=>'200.15','autorizar'=>1])['uuid'];
dashboardApi('/api/resources/gastos/'.$expense.'/pay','POST',['monto'=>'200.15','cuenta'=>$bank,'metodo'=>$method,'idempotencia'=>'etapa6-egreso']);
$finances=dashboardApi('/api/statistics/resources?source=finanzas&period=all');
$money=array_column($finances['metrics'],'value','id');
verify($money['finance_flow']==='1034.41' && $money['finance_income']==='1234.56' && $money['finance_expense']==='200.15',
    'Flujo de caja exacto con centavos.');
$stockCategory=dashboardApi('/api/resources/categorias_inventario','POST',['nombre'=>'Material sintético'])['uuid'];
$stockProduct=dashboardApi('/api/resources/articulos','POST',['nombre'=>'Carpeta de archivo','codigo'=>'QA6-CAR',
    'categoria'=>$stockCategory,'unidad'=>'Pieza','minimo'=>'12.000'])['uuid'];
$warehouse=dashboardApi('/api/resources/almacenes','POST',['nombre'=>'Archivo de pruebas'])['uuid'];
dashboardApi('/api/resources/movimientos','POST',['tipo'=>'entrada','articulo'=>$stockProduct,'almacen'=>$warehouse,'cantidad'=>'10.000',
    'costo_unitario'=>'3.75','motivo'=>'Entrada ficticia','idempotencia'=>'etapa6-stock']);
$inventory=dashboardApi('/api/statistics/resources?source=inventario&period=all&product='.$stockProduct);
$stock=array_column($inventory['tables'],'rows','label');
verify($stock['Existencias al corte operativo'][0][3]==='10.000'
    && $stock['Existencias bajo mínimo'][0][0]==='Carpeta de archivo','Existencias y mínimo por producto.');

$connection->prepare("UPDATE personas p JOIN personas_procesos pp ON pp.persona=p.id
    SET p.genero='M',p.f_nacimiento='1988-06-06' WHERE pp.proceso=?")->execute([$dashboardProcess]);
$register = $connection->prepare("INSERT INTO personas (uuid,codigo_persona,organizacion,seccion,nombre,f_nacimiento,genero,registrado_por,f_registro)
    VALUES (?, ?,1,1,?,?,?,1,NOW())");
$associate = $connection->prepare("INSERT INTO personas_procesos (persona,proceso,activo,f_registro) VALUES (?,?,1,NOW())");
$subjects=[];
for ($index=1; $index<=30; $index++) {
    $binary = random_bytes(16);
    $register->execute([$binary,sprintf('S6%08d',$index),'Persona ficticia de estadística '.$index,
        $index<=15 ? '2014-01-01' : '1988-02-10',$index<=15 ? 'H' : 'M']);
    $associate->execute([(int)$connection->lastInsertId(),$dashboardProcess]);
    $subjects[]=Values::uuidText($binary);
}
$publication = dashboardApi('/api/statistics/publications','POST',[]);
$population=dashboardApi('/api/statistics/population?period=all');
$fixed=dashboardApi('/api/statistics/population?period=custom&from=2020-01-01&to=2020-01-02');
$storedPublication = (new \App\Repositories\CommonRepository($connection))->one(
    'SELECT corte,fecha FROM estadisticas_publicaciones WHERE proceso=?',[$dashboardProcess]);
$publicationTable = array_column($fixed['tables'],null,'label')['Publicación administrativa'];
verify(array_slice($publicationTable['rows'][0],0,2)===[$publication['cutoff'],\App\Services\Operations\OperationalTime::iso($storedPublication['fecha'])]
    && $publication['cutoff']===$storedPublication['corte'],'El informe conserva el día de referencia y la publicación UTC congelados.');
verify($population['metrics']===$fixed['metrics'] && $population['charts']===$fixed['charts'] &&
    !str_contains(json_encode($fixed),'Persona ficticia'), 'La publicación de composición es estable y no contiene registros individuales.');
dashboardApi('/api/statistics/publications','POST',[],status:409);
$released = dashboardApi('/api/operations/encuestas','POST',['title'=>'Servicios del archivo',
    'questions'=>[['key'=>'acceso','title'=>'¿Encontró el material?','type'=>'SI_NO']]])['uuid'];
dashboardApi('/api/operations/encuestas/'.$released.'/publish','POST',[]);
foreach (array_slice($subjects,0,20) as $index=>$subject) {
    dashboardApi('/api/operations/encuestas/'.$released.'/answer','POST',['person'=>$subject,'answers'=>['acceso'=>$index<10 ? 1 : 0]]);
}
dashboardApi('/api/operations/encuestas/'.$released.'/release','POST',[]);
$published = dashboardApi('/api/statistics/surveys?version='.$released.'&period=all');
verify(array_column($published['metrics'],'value','id')['published_captures']===20 && count($published['charts'])>=2,
    'Los resultados de una versión se reutilizan sin consultar respuestas individuales.');
$releasedSurvey = dashboardApi('/api/operations/encuestas/'.$released.'/results');
$releaseTable = array_column($published['tables'],null,'label')['Servicios del archivo · Versión 1'];
verify(str_ends_with($releaseTable['rows'][0][2],'Z') && $releaseTable['rows'][0][2]===$releasedSurvey['published_at_utc'],
    'Estadísticas y la API de Encuestas presentan el mismo instante de publicación.');

$examples=[];
dashboardApi('/api/exports','POST',['type'=>'estadisticas','format'=>'csv','filters'=>['report'=>'resources']],
    client:'a',status:403);
foreach (['pdf','xlsx','csv'] as $format) {
    $examples[$format]=dashboardApi('/api/exports','POST',['type'=>'estadisticas','format'=>$format,
        'filters'=>['report'=>'all','period'=>'all']],status:202)['uuid'];
}
$limited=dashboardApi('/api/exports','POST',['type'=>'estadisticas','format'=>'csv','filters'=>['report'=>'all','period'=>'all']],
    client:'a',status:202)['uuid'];
$exportStarted=hrtime(true);
$worker=proc_open([PHP_BINARY,dirname(__DIR__).'/bin/worker.php','--type=exportacion','--max=12','--seconds=180'],
    [0=>['pipe','r'],1=>STDOUT,2=>STDERR],$workerPipes,dirname(__DIR__),$environment);
fclose($workerPipes[0]);
verify(proc_close($worker)===0,'El worker ejecutó las exportaciones del módulo.');
$exportProfile=['batch_ms'=>round((hrtime(true)-$exportStarted)/1e6,1),'jobs'=>4,'bytes'=>[]];
$exportDates = $connection->prepare('SELECT filtros,fecha_utc,generada_utc,expira_utc FROM exportaciones WHERE uuid=?');
$time = \App\Services\Operations\OperationalTime::class;
foreach ($examples as $format=>$uuid) {
    $download=request('admin','GET','/api/exports/'.$uuid.'/download');
    verify($download['status']===200 && strlen($download['body'])>200,
        'Estadísticas exporta '.$format.' mediante Servicios. HTTP '.$download['status'].($download['status']===200 ? '' : ' '.$download['body']));
    file_put_contents($temporaryDirectory.'/estadisticas-sinteticas.'.$format,$download['body']);
    $exportProfile['bytes'][$format]=strlen($download['body']);
    $exportDates->execute([Values::binary($uuid)]);
    $dateRow = $exportDates->fetch(PDO::FETCH_ASSOC);
    $filters = json_decode($dateRow['filtros'],true,512,JSON_THROW_ON_ERROR);
    verify($time::fromUtc($dateRow['expira_utc'])->getTimestamp()-$time::fromUtc($dateRow['fecha_utc'])->getTimestamp()===604800,
        'La vigencia de exportación es de siete días absolutos.');
    $exportProfile['temporal'][$format] = ['cutoff'=>$time::iso($filters['_export_cutoff']),'requested'=>$time::iso($dateRow['fecha_utc']),
        'generated'=>$time::iso($dateRow['generada_utc']),'expires'=>$time::iso($dateRow['expira_utc'])];
}
$exportProfile['publication'] = ['cutoff'=>$storedPublication['corte'],'published'=>$time::iso($storedPublication['fecha'])];
file_put_contents($temporaryDirectory.'/etapa6-exportaciones.json',json_encode($exportProfile,JSON_THROW_ON_ERROR));
$csv=file_get_contents($temporaryDirectory.'/estadisticas-sinteticas.csv');
verify(str_contains($csv,'1034.41') && str_contains($csv,'Capturas completadas publicadas')
    && str_contains($csv,$exportProfile['temporal']['csv']['cutoff']) && str_contains($csv,$exportProfile['temporal']['csv']['generated']) &&
    !str_contains($csv,'Persona ficticia de estadística'),'CSV respeta precisión e información agregada.');
$limitedFile=request('a','GET','/api/exports/'.$limited.'/download');
verify($limitedFile['status']===200 && !str_contains($limitedFile['body'],'1034.41') && !str_contains($limitedFile['body'],'Finanzas'),
    'La exportación general de alcance restringido omite orígenes no autorizados.');
$connection->prepare("UPDATE permisos_usuarios SET valor=0 WHERE usuario=? AND proceso=? AND permiso='estadisticas.ver'")
    ->execute([$dashboardIds['a'],$dashboardProcess]);
dashboardApi('/api/statistics',client:'a',status:403);
dashboardApi('/api/exports/'.$limited.'/download',client:'a',status:403);
verify(!in_array($limited,array_column(dashboardApi('/api/exports',client:'a')['rows'],'uuid'),true),
    'La revocación también oculta la exportación de la lista.');
$grants->execute([$dashboardIds['a'],$dashboardProcess,'estadisticas.ver']);
$grants->execute([$dashboardIds['a'],$dashboardProcess,'eventos.crear']);
$grants->execute([$dashboardIds['a'],$dashboardProcess,'personas.crear']);
$summary=dashboardApi('/api/dashboard',client:'a');
verify(in_array('Nuevo evento',array_column($summary['quick_actions'],'label'),true)
    && !in_array('Nueva encuesta',array_column($summary['quick_actions'],'label'),true),'Acciones rápidas limitadas a permisos de alta.');
file_put_contents($temporaryDirectory.'/etapa6.json',json_encode(['election'=>$dashboardElection,'database'=>$databaseName]));
echo 'Etapa 6 ampliada: '.($checks-$stage6Start)." comprobaciones HTTP y BD.\n";
