<?php

use App\Repositories\OperationsRepository;
use App\Services\Common\Values;
use App\Services\Operations\OperationalTime;

$stage5Start = $checks;
$repo5 = new OperationsRepository($connection);
$repo5->execute("UPDATE usuarios SET nombre='Administración QA',paterno='Ficticia' WHERE id=1");
$organization5 = $organizationIds[0];
$election5 = phase3Ok('/api/organizations/'.$organization5.'/electoral-process','POST',[
    'process'=>'Atención administrativa QA1212','type'=>1,'character'=>1,'status'=>1])['id'];
$process5 = (int)$repo5->one('SELECT id FROM procesos_electorales WHERE uuid=?',[Values::binary($election5)])['id'];
phase3Ok('/api/auth/election','POST',['process'=>$election5]);
foreach (['peticiones_incidencias','interacciones'] as $module) {
    phase3Ok('/api/organizations/'.$organization5.'/modules/'.$module,'PUT',['authorized'=>1,'selected'=>1]);
}

$ops5 = '/api/operations';
$categories5 = "$ops5/case-categories";
$tools5 = "$ops5/records";
$people5 = [];
for ($index=1;$index<=12;$index++) {
    $person = phase3Ok('/api/persons','POST',['organization'=>$organization5,'name'=>'Visitante ficticio QA1212 '.sprintf('%02d',$index)]);
    phase3Ok('/api/persons/'.$person['id'].'/participations','POST',['processes'=>[$election5]]);
    $people5[] = $person['id'];
}
$operator5 = phase3Ok('/api/users','POST',['organization'=>$organization5,'username'=>'atencion-etapa5','password'=>'Prueba sintética etapa cinco',
    'type'=>2,'name'=>'Operadora de prueba','person'=>$people5[0]])['id'];
phase3Ok('/api/users/'.$operator5.'/accesses','POST',['process'=>$election5,'type'=>2]);
$phase3Tokens['operadora5'] = login('operadora5','atencion-etapa5','Prueba sintética etapa cinco');
phase3Ok('/api/auth/election','POST',['process'=>$election5],'operadora5');
$cat5=[];
foreach (['Alumbrado público','Mantenimiento','Recolección'] as $name) $cat5[]=phase3Ok("$categories5/peticiones",'POST',['name'=>$name,'description'=>'Servicio municipal de prueba'])['uuid'];
$incidentCategory5=phase3Ok("$categories5/incidencias",'POST',['name'=>'Servicios públicos'])['uuid'];
phase3Status(409,"$categories5/peticiones",'POST',['name'=>'  alumbrado   público ']);

$site5 = Values::uuid();
$sitePrivate5 = Values::uuid();
foreach ([$site5=>'instalacion_publica',$sitePrivate5=>'domicilio_administrativo'] as $id=>$purpose) {
    $repo5->execute("INSERT INTO geografia_ubicaciones
        (uuid,organizacion,clave,nombre,proposito,fuente,domicilio,latitud,longitud,precision_ubicacion,obtenida_en,verificacion,atribucion)
        VALUES (?,1,?,'Plaza de la Constitución',?,'Catálogo QA',?,19.432608,-99.133209,'punto',UTC_TIMESTAMP(),'verificada',?)",
        [$id,$id,$purpose,Values::json(['municipality'=>'Cuauhtémoc','state'=>'Ciudad de México']),
            Values::json([['label'=>'Fuente pública de prueba','url'=>'https://www.openstreetmap.org/copyright']])]);
}
$cases5=$incidents5=$interactions5=[];
$public5=['location'=>['source'=>'catalogo','site'=>$site5]];
$manual5=['place'=>'Alameda Central','public_site'=>1,'location'=>['source'=>'manual','latitude'=>19.435,'longitude'=>-99.144]];
$gps5=['place'=>'Biblioteca Vasconcelos','public_site'=>1,'location'=>['source'=>'gps','latitude'=>19.4471,'longitude'=>-99.1511,'accuracy'=>23]];
for ($index=0;$index<21;$index++) {
    $cases5[]=phase3Ok("$ops5/peticiones",'POST',[
        'title'=>$index===0 ? 'Iluminación en la plaza' : 'Solicitud municipal QA1212 '.($index+1),
        'description'=>str_repeat('Detalle de solicitud municipal ficticia. ', $index===0 ? 40 : 1),
        'category_id'=>$cat5[$index%3],'priority'=>['NORMAL','ALTA','BAJA'][$index%3],
        ...($index%2 ? ['person'=>$people5[$index%12]] : ['external_name'=>'Solicitante ficticio QA1212','external_contact'=>'Teléfono ficticio reservado']),
        ...($index<12 ? [...$public5,'origin_municipality'=>1] : ($index===12 ? $manual5 : ($index===13 ? $gps5 : []))),
    ]);
}
for ($index=0;$index<16;$index++) {
    $incidents5[]=phase3Ok("$ops5/incidencias",'POST',['title'=>'Reporte público QA1212 '.($index+1),'description'=>'Revisión de un espacio público.',
        'category_id'=>$incidentCategory5,'type'=>['TECNICA','OTRA','MATERIAL'][$index%3],
        ...($index===0 ? ['validation'=>1] : $manual5)],$index===0 ? 'operadora5' : 'admin')['uuid'];
}
for ($index=0;$index<51;$index++) {
    $interactions5[]=phase3Ok("$ops5/interacciones",'POST',['person'=>$people5[$index%12],
        'type'=>['VISITA','LLAMADA','BRIGADA'][$index%3],'date'=>'2026-12-12T09:41:58',
        'result'=>'Atención bibliotecaria QA1212 '.($index+1),'notes'=>'Nota administrativa reservada',
        ...($index<12 ? $public5 : [])])['uuid'];
}
$case5=$cases5[0]['uuid'];
$other5=$cases5[1]['uuid'];
$cancel5=$cases5[14]['uuid'];
$manualCase5=$cases5[12]['uuid'];
$initial5=phase3Ok("$ops5/peticiones/$case5");
$created5=phase3Ok("$ops5/peticiones/$case5/history")['rows'][0];
verify($initial5['fecha']===$created5['fecha'] && $initial5['fecha_utc']===$created5['fecha_utc'],'Alta, detalle e historial comparten el mismo instante.');
$audit5=$repo5->one("SELECT fecha_utc,f_registro FROM auditoria WHERE entidad='peticiones' AND entidad_id=? AND accion='crear'",[$initial5['id']]);
verify(OperationalTime::iso($audit5['fecha_utc'])===$initial5['fecha_utc'] && $audit5['f_registro']===$initial5['fecha'],'Auditoría conserva el mismo instante canónico.');
$listed5=phase3Ok("$ops5/peticiones?search=".$cases5[0]['folio'])['rows'][0];
verify($listed5['fecha']===$created5['fecha'] && $listed5['titulo']===$initial5['titulo'] && strlen($initial5['descripcion'])>1000,'Lista y detalle conservan segundos y descripción íntegra.');
$connection->exec("SET SESSION time_zone='+00:00'");
$connection->exec('SET timestamp=1797176518');
$reproduction5=$repo5->one('SELECT NOW() historial,UTC_TIMESTAMP() utc');
$connection->exec('SET timestamp=0');
verify($reproduction5['historial']==='2026-12-13 15:41:58' &&
    (new DateTimeImmutable($reproduction5['utc'],new DateTimeZone('UTC')))->setTimezone(new DateTimeZone('America/Mexico_City'))->format('H:i:s')==='09:41:58',
    'Se reproduce QA1212 con los dos relojes y el mismo instante.');
$originalZone5=$_ENV['APP_TIMEZONE'] ?? null;
$_ENV['APP_TIMEZONE']='America/Tijuana';
verify(OperationalTime::local('2026-07-12 06:41:58')==='2026-07-11 23:41:58' &&
    OperationalTime::local('2026-12-12 06:41:58')==='2026-12-11 22:41:58','Tijuana cambia día y desfase según la estación.');
verify(OperationalTime::utc('2026-12-11 22:41:58')==='2026-12-12 06:41:58','Conversión inversa de hora civil a UTC.');
try {OperationalTime::utc('2026-03-08 02:30:00');verify(false,'Hora inexistente.');}
catch (InvalidArgumentException) {verify(true,'Se rechaza la hora inexistente del salto estacional.');}
if ($originalZone5===null) unset($_ENV['APP_TIMEZONE']); else $_ENV['APP_TIMEZONE']=$originalZone5;

phase3Ok("$ops5/peticiones/$case5/reassign",'POST',['responsible'=>$people5[0],'reason'=>'Asignación inicial','version'=>$initial5['version']]);
$assigned5=phase3Ok("$ops5/peticiones/$case5");
phase3Ok("$ops5/peticiones/$case5/reassign",'POST',['responsible'=>$people5[1],'reason'=>'Cambio de turno','version'=>$assigned5['version']]);
phase3Status(409,"$ops5/peticiones/$case5/reassign",'POST',['responsible'=>$people5[2],'reason'=>'Versión anterior','version'=>$assigned5['version']]);
phase3Ok("$ops5/peticiones/$case5/comment",'POST',['note'=>'Se inspeccionó la luminaria.']);
$edited5=phase3Ok("$ops5/peticiones/$case5");
phase3Ok("$ops5/peticiones/$case5",'PUT',['priority'=>'URGENTE','state'=>'correccion','reason'=>'Se requiere confirmar la referencia','version'=>$edited5['version']]);
verify(phase3Ok("$ops5/peticiones/$case5")['priority']['codigo']==='URGENTE','La edición cambia la prioridad y conserva la descripción.');
phase3Ok("$ops5/peticiones/$case5",'PUT',['state'=>'en_atencion','reason'=>'Referencia confirmada']);
phase3Ok("$ops5/peticiones/$case5/close",'POST',['resolution'=>'Servicio restablecido']);
phase3Status(409,"$ops5/peticiones/$case5",'PUT',['state'=>'abierta']);
phase3Status(409,"$ops5/peticiones/$case5/close",'POST',['resolution'=>'Reenvío']);
phase3Ok("$ops5/peticiones/$cancel5/cancel",'POST',['reason'=>'Reporte duplicado comprobado']);
$raceCase5 = $cases5[20]['uuid'];
$raceVersion5 = phase3Ok("$ops5/peticiones/$raceCase5")['version'];
$writers5 = [];
for ($attempt=0;$attempt<2;$attempt++) {
    $writer=proc_open([PHP_BINARY,__DIR__.'/operations-writer.php'],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],
        $pipes,dirname(__DIR__),$environment);
    fwrite($pipes[0],Values::json(['actor'=>1,'process'=>$process5,'action'=>'case_close','uuid'=>$raceCase5,
        'data'=>['resolution'=>'Cierre concurrente','version'=>$raceVersion5]]));
    fclose($pipes[0]);$writers5[]=[$writer,$pipes];
}
$raceResults5=[];
foreach ($writers5 as [$writer,$pipes]) {
    $result=stream_get_contents($pipes[1]);$error=stream_get_contents($pipes[2]);
    fclose($pipes[1]);fclose($pipes[2]);
    verify(proc_close($writer)===0,$error);
    $raceResults5[]=json_decode($result,true,512,JSON_THROW_ON_ERROR)['status'];
}
sort($raceResults5);
verify($raceResults5===[200,409] && count(array_filter(phase3Ok("$ops5/peticiones/$raceCase5/history")['rows'],
    static fn($entry)=>$entry['accion']==='solicitar_cierre'))===1,'Dos conexiones concurrentes sólo formalizan un cierre.');
$close5=phase3Ok("$ops5/incidencias/{$incidents5[0]}/close",'POST',['resolution'=>'Inspección concluida'],'operadora5');
verify($close5['state']==='validacion','El cierre pendiente conserva su flujo de aprobación.');
verify(phase3Ok("$ops5/incidencias/{$incidents5[0]}")['resolucion_utc']===null,'Solicitar validación no registra el instante de cierre.');
phase3Ok('/api/approvals/'.$close5['approval'],'PUT',['approved'=>0,'reason'=>'Completar inspección']);
verify(phase3Ok("$ops5/incidencias/{$incidents5[0]}")['estado']==='correccion','La devolución permite continuar la atención.');
$close5=phase3Ok("$ops5/incidencias/{$incidents5[0]}/close",'POST',['resolution'=>'Inspección completa'],'operadora5');
phase3Ok('/api/approvals/'.$close5['approval'],'PUT',['approved'=>1,'reason'=>'Resolución autorizada']);
phase3Ok("$ops5/incidencias/{$incidents5[15]}/close",'POST',['resolution'=>'Cierre directo del reporte']);
foreach ([0=>'validacion',15=>'solicitar_cierre'] as $index=>$transition) {
    $path = "$ops5/incidencias/{$incidents5[$index]}";
    $resolved = phase3Ok($path);
    $event = phase3Ok($path.'/history')['rows'][0];
    $audit = $repo5->one("SELECT fecha_utc FROM auditoria WHERE entidad='incidencias' AND entidad_id=? AND accion=? ORDER BY id DESC LIMIT 1",
        [$resolved['id'],$transition==='validacion' ? 'validar' : $transition]);
    verify($resolved['estado']==='cerrada' && $event['accion']===$transition && $resolved['resolucion_utc']===$event['fecha_utc']
        && $resolved['resolucion_utc']===OperationalTime::iso($audit['fecha_utc']) && $resolved['f_resolucion']===$event['fecha'],
        'La resolución de Incidencia comparte el instante de su transición y auditoría en detalle e historial.');
}
$cutSample = $repo5->one('SELECT id,f_reporte,fecha_utc FROM incidencias WHERE uuid=?',[Values::binary($incidents5[15])]);
$cutHistory = $repo5->one("SELECT id,fecha_utc FROM operaciones_historial
    WHERE entidad='incidencias' AND registro=? AND accion='solicitar_cierre'",[$cutSample['id']]);
try {
    $repo5->execute("UPDATE incidencias SET f_reporte='2026-12-16 09:41:58',fecha_utc='2026-12-16 15:41:58' WHERE id=?",[$cutSample['id']]);
    $repo5->execute("UPDATE operaciones_historial SET fecha_utc='2026-12-16 16:41:58' WHERE id=?",[$cutHistory['id']]);
    (new App\Services\Common\ActorContext($repo5))->run(1,$process5,function () use ($repo5,$process5) {
        foreach (['2026-12-16 15:41:57'=>[0,0],'2026-12-16 16:41:57'=>[1,0],'2026-12-16 16:41:58'=>[1,1]] as $cut=>[$received,$closed]) {
            $report = (new App\Services\Operations\RecordIndicators($repo5,'incidencias',$cut))->report(
                ['search'=>'Reporte público QA1212 16'],$process5,true);
            verify($report['totals']['records']===$received && array_sum(array_column($report['closed_months'],'total'))===$closed
                && (int)$report['times']['resolution_count']===$closed,'El corte original de Atención limita altas, cierres y duraciones.');
        }
    });
} finally {
    $repo5->execute('UPDATE operaciones_historial SET fecha_utc=? WHERE id=?',[$cutHistory['fecha_utc'],$cutHistory['id']]);
    $repo5->execute('UPDATE incidencias SET f_reporte=?,fecha_utc=? WHERE id=?',[$cutSample['f_reporte'],$cutSample['fecha_utc'],$cutSample['id']]);
}

phase3Status(409,"$ops5/peticiones/$other5",'PUT',$manual5);
phase3Status(422,"$ops5/peticiones/$manualCase5",'PUT',['location'=>['source'=>'catalogo','site'=>$sitePrivate5]]);
phase3Ok("$ops5/peticiones/$other5",'PUT',['place'=>'Referencia textual revisada']);
verify(phase3Ok("$ops5/peticiones/$other5")['site']['verificacion_ubicacion']==='requiere_revision','Cambiar texto conserva el punto y marca revisión.');
phase3Status(409,"$ops5/peticiones/$other5",'PUT',$manual5);
phase3Ok("$ops5/peticiones/$other5",'PUT',[...$public5,'replace_verified'=>1]);
$map5=phase3Ok("$tools5/peticiones/map?coverage=1");
verify(count($map5['points'])===14 && $map5['totals']['records']===21 && $map5['totals']['missing']===7,'Puntos coincidentes conservan folios y el mapa distingue totales.');
verify(count(array_unique(array_column($map5['points'],'folio')))===14 && !str_contains(Values::json($map5),'Solicitante ficticio'),'Puntos sin identidades ni fusión de folios.');
verify($map5['coverage'][0]['minimum']===10 && $map5['provenance'][0]['minimum']===10
    && $map5['coverage'][0]['name']!==$map5['provenance'][0]['name'],'La cobertura física y la procedencia declarada usan fuentes independientes.');
$filteredMap5=phase3Ok("$tools5/peticiones/map?".http_build_query(['category'=>[$cat5[0],$cat5[1]],'priority'=>'ALTA','south'=>19.43,'north'=>19.44,'west'=>-99.15,'east'=>-99.13]));
verify($filteredMap5['totals']['records']===7 && count($filteredMap5['points'])===4,'Categorías, prioridad y área visible se combinan.');
verify(phase3Ok("$tools5/peticiones/map?south=1&north=2&west=1&east=2")['points']===[],'El área visible limita los registros representados.');
verify(count(phase3Ok("$ops5/peticiones?without_location=1")['rows'])===7,'La vista de registros sin ubicación es paginada.');
$petTotals5=phase3Ok("$tools5/peticiones/indicators");
verify($petTotals5['totals']['cerrada']===2 && $petTotals5['totals']['cancelada']===1 &&
    $petTotals5['totals']['resolved']===2 && (float)$petTotals5['totals']['resolution_percent']===10.0,
    'La resolución excluye cancelaciones del denominador.');
verify((int)$petTotals5['times']['resolution_count']===2 && (float)$petTotals5['times']['resolution_median']>=0 &&
    (int)$petTotals5['times']['assignment_count']===1,'Tiempos calculados con eventos de atención, asignación y cierre.');
$monthBoundary5=Values::binary($cases5[20]['uuid']);
$monthBefore5=$repo5->one('SELECT fecha,fecha_utc FROM peticiones WHERE uuid=?',[$monthBoundary5]);
try {
    $repo5->execute("UPDATE peticiones SET fecha='2024-03-01 01:00:00',fecha_utc='2024-03-01 02:00:00' WHERE uuid=?",[$monthBoundary5]);
    $february5=phase3Ok("$tools5/peticiones/indicators?from=2024-02-29&to=2024-02-29");
    verify($february5['totals']['records']===1 && $february5['months']===[['month'=>'2024-02','total'=>1]],
        'El filtro civil del 29 de febrero y la serie mensual agrupan el mismo instante canónico aunque la marca heredada esté en marzo.');
    $repo5->execute('UPDATE peticiones SET fecha_utc=NULL WHERE uuid=?',[$monthBoundary5]);
    $march5=phase3Ok("$tools5/peticiones/indicators?from=2024-03-01&to=2024-03-01");
    verify($march5['months']===[['month'=>'2024-03','total'=>1]] && (int)$march5['times']['age_count']===0,
        'La marca histórica conserva su propio mes civil y queda fuera de las duraciones exactas.');
} finally {
    $repo5->execute('UPDATE peticiones SET fecha=?,fecha_utc=? WHERE uuid=?',[$monthBefore5['fecha'],$monthBefore5['fecha_utc'],$monthBoundary5]);
}
verify(count(phase3Ok("$ops5/peticiones?requester=Solicitante+ficticio&limit=1")['rows'])===1,'Búsqueda administrativa de solicitantes aplicada antes de paginar.');
verify(count(phase3Ok("$ops5/interacciones?limit=25&offset=50")['rows'])===1,'Interacciones paginadas en servidor.');
$interaction5=$interactions5[0];
$interactionRow5=phase3Ok("$ops5/interacciones/$interaction5");
verify($interactionRow5['f_interaccion']==='2026-12-12 09:41:58' && $interactionRow5['fecha_utc']==='2026-12-12T15:41:58Z'
    && $interactionRow5['person_card']===$people5[0],'Interacción conserva instante de actividad y acceso autorizado a Personas.');
phase3Status(405,"$ops5/interacciones/$interaction5",'PUT',['notes'=>'Corrección directa']);
verify(count(phase3Ok("$ops5/interacciones/$interaction5/history")['rows'])===1,'Registro cronológico con huella de alta.');
$report5=phase3Ok("$tools5/interacciones/indicators");
verify($report5['totals']['records']===51 && $report5['totals']['people']===12 && count($report5['groups'])===3,'Conteo distingue interacciones y personas únicas.');
$beforeZone5 = $_ENV['APP_TIMEZONE'] ?? null;
$connection->beginTransaction();
try {
    $_ENV['APP_TIMEZONE'] = 'America/Matamoros';
    $actor5 = new App\Services\Common\ActorContext($repo5);
    $service5 = new App\Services\Operations\InteractionService($repo5);
    $folds5 = [];
    foreach (['2026-11-01T06:30:00Z','2026-11-01T07:30:00Z'] as $time5) {
        $fold5 = $actor5->run(1,$process5,fn()=>$service5->create(['person'=>$people5[0],'result'=>'Hora repetida de prueba'],new DateTimeImmutable($time5)));
        $folds5[] = $repo5->one("SELECT i.f_interaccion,i.fecha_utc,i.registro_utc,a.fecha_utc auditoria_utc FROM interacciones i
            JOIN auditoria a ON a.entidad='interacciones' AND a.entidad_id=i.id WHERE i.uuid=?",[Values::binary($fold5['uuid'])]);
    }
    verify(count($folds5)===2 && $folds5[0]['f_interaccion']==='2026-11-01 01:30:00' && $folds5[0]['f_interaccion']===$folds5[1]['f_interaccion']
        && $folds5[0]['fecha_utc']==='2026-11-01 06:30:00' && $folds5[1]['fecha_utc']==='2026-11-01 07:30:00'
        && array_reduce($folds5,static fn(bool $valid,array $row): bool => $valid && $row['fecha_utc']===$row['registro_utc'] && $row['registro_utc']===$row['auditoria_utc'],true),
        'Una interacción inmediata conserva ambos instantes de la hora repetida sin reinterpretarlos al escribir el historial.');
} finally {
    $connection->rollBack();
    if ($beforeZone5===null) unset($_ENV['APP_TIMEZONE']);
    else $_ENV['APP_TIMEZONE']=$beforeZone5;
}
verify(count(phase3Ok("$tools5/interacciones/map?".http_build_query(['type'=>['LLAMADA','BRIGADA']]))['points'])===8,'Selección de tipos combina ubicaciones físicas autorizadas.');
$recordAccount5=$repo5->one('SELECT uuid FROM usuarios WHERE id=1');
verify(count(phase3Ok("$ops5/interacciones?recorder=".Values::uuidText($recordAccount5['uuid']))['rows'])===25,'Filtro por la cuenta que registró.');

$sample5=$temporaryDirectory.'/etapa5-evidencia.png';
$image5=imagecreatetruecolor(48,48);
imagefilledrectangle($image5,0,0,48,48,imagecolorallocate($image5,33,100,139));
imagepng($image5,$sample5);
foreach (['peticiones'=>$case5,'interacciones'=>$interaction5] as $entity=>$uuid) {
    $upload=curl_init($baseUrl.'/api/files');
    curl_setopt_array($upload,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_POST=>true,CURLOPT_TIMEOUT=>10,
        CURLOPT_COOKIEFILE=>$temporaryDirectory.'/admin.cookies',CURLOPT_HTTPHEADER=>['X-CSRF-Token: '.$adminToken],
        CURLOPT_POSTFIELDS=>['entity'=>$entity,'record'=>$uuid,'process'=>$process5,'file'=>new CURLFile($sample5,'image/png','muestra-publica.png')]]);
    $uploaded=json_decode(curl_exec($upload),true);
    verify(curl_getinfo($upload,CURLINFO_HTTP_CODE)===200,'Evidencia de '.$entity.' adjunta por el servicio común: '.Values::json($uploaded));
    $file=phase3Ok("$ops5/$entity/$uuid/files")['rows'][0]['uuid'];
    verify(request('admin','GET','/media/'.$file)['status']===200 && request('capture','GET','/media/'.$file)['status']!==200,
        'Evidencia descargable exclusivamente dentro del alcance.');
}
verify(phase3Ok("$tools5/interacciones/indicators")['totals']['evidence']===1,'El indicador cuenta registros con archivos activos.');

phase3Ok("$categories5/peticiones/{$cat5[0]}",'PUT',['name'=>'Alumbrado municipal','active'=>0,'description'=>'Categoría histórica']);
$categoryDetail5=phase3Ok("$ops5/peticiones/$case5");
verify($categoryDetail5['categoria_uuid']===$cat5[0] && $categoryDetail5['categoria_nombre']==='Alumbrado municipal','El catálogo conserva la identidad histórica.');
verify((int)array_column(phase3Ok("$categories5/peticiones")['rows'],'asociados','uuid')[$cat5[0]]===7,'Administración muestra registros asociados.');
phase3Status(422,"$ops5/peticiones",'POST',['description'=>'Categoría retirada','person'=>$people5[0],'category_id'=>$cat5[0]]);
phase3Ok("$categories5/peticiones/{$cat5[0]}",'PUT',['name'=>'Alumbrado municipal','active'=>1]);

phase3Ok('/api/organizations/'.$organizationIds[1].'/modules/peticiones_incidencias','PUT',['authorized'=>1,'selected'=>1]);
phase3Ok('/api/auth/election','POST',['process'=>$processIds[1]]);
$foreign5=phase3Ok("$ops5/incidencias",'POST',['title'=>'Solicitud de otra organización','description'=>'Datos aislados.'])['uuid'];
phase3Ok('/api/auth/election','POST',['process'=>$election5]);
phase3Status(404,"$ops5/incidencias/$foreign5");
phase3Status(404,"$ops5/incidencias/$foreign5",'PUT',['title'=>'Fuera de alcance']);
phase3Status(403,"$tools5/peticiones/map",'GET',null,'capture');
phase3Status(403,"$tools5/interacciones/indicators",'GET',null,'capture');

function runStage5Cli(string $script,array $args=[],array $override=[]): string
{
    global $environment;
    $process=proc_open([PHP_BINARY,dirname(__DIR__).'/bin/'.$script,...$args],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],
        $pipes,dirname(__DIR__),[...$environment,...$override]);
    fclose($pipes[0]);$out=stream_get_contents($pipes[1]).stream_get_contents($pipes[2]);
    fclose($pipes[1]);fclose($pipes[2]);verify(proc_close($process)===0,$out);
    return $out;
}
$exports5=[];
foreach (['peticiones'=>['category'=>[$cat5[0]],'state'=>'cerrada'],'incidencias'=>['type'=>['TECNICA'],'state'=>'cerrada'],
    'interacciones'=>['type'=>['LLAMADA'],'from'=>'2026-12-12','to'=>'2026-12-12']] as $entity=>$filters) {
    $export=phase3Api('/api/exports','POST',['type'=>$entity,'format'=>'csv','filters'=>$filters]);
    verify($export['status']===202,'Exportación encolada para '.$entity.': '.$export['body']);
    $exports5[$entity]=$export['json']['data']['uuid'];
}
$formats5=[];
foreach (['xlsx'=>'incidencias','pdf'=>'interacciones'] as $format=>$entity) {
    $export=phase3Api('/api/exports','POST',['type'=>$entity,'format'=>$format,'filters'=>['type'=>[$format==='xlsx' ? 'TECNICA' : 'VISITA']]]);
    verify($export['status']===202,'El servicio acepta exportaciones filtradas en '.$format.'.');
    $formats5[$format]=$export['json']['data']['uuid'];
}
runStage5Cli('scheduler.php');
runStage5Cli('worker.php',['--type=exportacion','--max=10']);
foreach ($exports5 as $entity=>$uuid) {
    $csv=request('admin','GET',"/api/exports/$uuid/download");
    verify($csv['status']===200 && !str_contains($csv['body'],'reservad') && !str_contains($csv['body'],'Alameda'),
        'CSV evita notas privadas y coordenadas.');
    if ($entity==='peticiones') verify(str_contains($csv['body'],$cases5[0]['folio']) && !str_contains($csv['body'],$cases5[1]['folio']),'CSV conserva filtros de estado y categoría.');
    if ($entity==='interacciones') verify(str_contains($csv['body'],'2026-12-12 09:41:58') && !str_contains($csv['body'],'Visita'),'CSV conserva fecha local y tipo.');
}
foreach ($formats5 as $format=>$uuid) {
    $download=request('admin','GET',"/api/exports/$uuid/download");
    verify($download['status']===200 && str_starts_with($download['body'],$format==='xlsx' ? 'PK' : '%PDF-'),
        'Descarga generada con el formato '.$format.'.');
}
$sampleRequest5=phase3Api('/api/exports','POST',['type'=>'peticiones','format'=>'csv','filters'=>['state'=>'cerrada']]);
$replay5=$sampleRequest5['json']['data']['uuid'];
$exportId5=$repo5->one('SELECT id FROM exportaciones WHERE uuid=?',[Values::binary($replay5)])['id'];
$job5=$repo5->one("SELECT id FROM trabajos WHERE tipo='exportacion' AND idempotencia=?",[hash('sha256','exportacion:'.$exportId5)])['id'];
runStage5Cli('worker.php',['--type=exportacion','--once'],['PRIVATE_STORAGE_PATH'=>$sample5]);
phase3Ok("/api/jobs/$job5/retry",'POST',[]);
runStage5Cli('worker.php',['--type=exportacion','--once']);
verify(request('admin','GET',"/api/exports/$replay5/download")['status']===200,'El worker reintenta una exportación fallida.');

file_put_contents($temporaryDirectory.'/etapa5.json',Values::json(['election'=>$election5,'case'=>$case5,'other'=>$other5,'open'=>$cases5[15]['uuid'],
    'incident'=>$incidents5[1],'interaction'=>$interaction5,'person'=>$people5[0],'site'=>$site5]));
if (in_array('--etapa5-volumen',$argv,true)) require __DIR__.'/etapa5-volume.php';
echo 'Etapa 5: '.($checks-$stage5Start)." comprobaciones HTTP y BD.\n";
