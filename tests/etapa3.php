<?php

use App\Repositories\CommonRepository;
use App\Services\Common\{Values, WorkerService};
use App\Services\Geocoding\Locations;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer;

$stage3Checks = $checks;
$eventsPath = '/api/operations/eventos';
$typesPath = '/api/operations/event-types';
$repo3 = new CommonRepository($connection);
$event3Metrics = [];
phase3Ok('/api/auth/election','POST',['process'=>$processIds[0]]);
phase3Ok('/api/organizations/'.$organizationIds[0].'/modules/eventos','PUT',['authorized'=>1,'selected'=>1]);

function etapa3Json(string $path, string $method, array $data, int $status=200): array
{
    global $baseUrl,$temporaryDirectory,$adminToken;
    $curl = curl_init($baseUrl.$path);
    curl_setopt_array($curl,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_CUSTOMREQUEST=>$method,CURLOPT_TIMEOUT=>30,
        CURLOPT_COOKIEFILE=>$temporaryDirectory.'/admin.cookies',
        CURLOPT_HTTPHEADER=>['X-CSRF-Token: '.$adminToken,'Content-Type: application/json'],
        CURLOPT_POSTFIELDS=>Values::json($data)]);
    $body = curl_exec($curl);
    verify(curl_getinfo($curl,CURLINFO_HTTP_CODE)===$status,$method.' '.$path.' '.$body);
    return json_decode($body,true)['data'] ?? [];
}

function etapa3File(string $path, string $file, array $data=[], int $status=200): array
{
    global $baseUrl,$temporaryDirectory,$adminToken;
    $curl = curl_init($baseUrl.$path);
    curl_setopt_array($curl,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_POST=>true,CURLOPT_TIMEOUT=>30,
        CURLOPT_COOKIEFILE=>$temporaryDirectory.'/admin.cookies',CURLOPT_HTTPHEADER=>['X-CSRF-Token: '.$adminToken],
        CURLOPT_POSTFIELDS=>['file'=>new CURLFile($file,'application/octet-stream',basename($file)),...$data]]);
    $body = curl_exec($curl);
    verify(curl_getinfo($curl,CURLINFO_HTTP_CODE)===$status,'Archivo '.$path.' '.$body);
    return json_decode($body,true)['data'] ?? [];
}

$typeRows = phase3Ok($typesPath,'POST',['name'=>'Brigada QA1212','description'=>'Jornada vecinal ficticia','allow_import'=>1])['rows'];
$type = array_column($typeRows,'uuid','nombre')['Brigada QA1212'];
$ordinary = array_column(phase3Ok($typesPath,'POST',['name'=>'Reunión QA1212'])['rows'],'uuid','nombre')['Reunión QA1212'];
phase3Status(409,$typesPath,'POST',['name'=>'brigada qa1212']);
phase3Ok($typesPath.'/'.$type,'PUT',['name'=>'Brigada comunitaria QA1212']);
$recordType = array_column(phase3Ok($typesPath)['rows'],null,'uuid')[$type];
verify((int)$recordType['es_brigada']===1 && $recordType['descripcion']==='Jornada vecinal ficticia','La edición conserva el subtipo Brigada.');

$build = static function (string $title, string $type, array $extra=[]) use ($eventsPath): string {
    return etapa3Json($eventsPath,'POST',['title'=>$title,'type'=>$type,'start'=>'2020-12-12 10:15:00','end'=>'2020-12-12 12:15:00',
        'place'=>'Sede pública ficticia','external'=>1,...$extra],201)['uuid'];
};
for ($fixtureIndex=1;$fixtureIndex<=27;$fixtureIndex++) {
    $build('QA1212 · Paginación '.$fixtureIndex,$ordinary);
}
$firstPage = phase3Ok($eventsPath.'?search=Paginaci%C3%B3n&limit=5');
$secondPage = phase3Ok($eventsPath.'?search=Paginaci%C3%B3n&limit=5&offset=5');
verify($firstPage['pagination']['has_more'] && count($secondPage['rows'])===5 &&
    !array_intersect(array_column($firstPage['rows'],'uuid'),array_column($secondPage['rows'],'uuid')),
    'El listado maestro pagina sin repetir eventos de la búsqueda.');
$one = $build('QA1212 · Brigada en plaza', $type,['administrative'=>1,
    'location'=>['source'=>'manual','latitude'=>25.66935,'longitude'=>-100.30941]]);
$middle = $build('QA1212 · Reunión sin sede', $ordinary);
$aggregate3 = $build('QA1212 · Feria con conteo', $ordinary,['attendance'=>'agregado','location'=>['source'=>'gps','latitude'=>25.685,'longitude'=>-100.316,'accuracy'=>12]]);
$future3 = $build('QA1212 · Feria futura', $type,['administrative'=>1,'start'=>'2099-01-01 08:00','end'=>'2099-01-01 09:00']);
$cancel3 = $build('QA1212 · Brigada cancelada', $type,['administrative'=>1]);
$future = phase3Ok($eventsPath.'/'.$future3);
verify(!$future['can_finalize_import'] && $future['can_import'],'El evento futuro admite importar, sin sugerencia de cierre.');
phase3Ok($eventsPath.'/'.$aggregate3.'/attendance','POST',['count'=>341]);
phase3Ok($eventsPath.'/'.$cancel3,'PUT',['state'=>'cancelado']);
phase3Status(409,$eventsPath.'/'.$cancel3.'/attendance','POST',['state'=>'asistio','external_name'=>'Asistencia ficticia']);
phase3Status(422,$eventsPath,'POST',['title'=>'Propósito sin autorizar','type'=>$ordinary,'start'=>'2020-12-12 10:00','administrative'=>1]);
verify(count(phase3Ok($eventsPath.'?type='.$type.'&state=pendiente_cierre&from=2020-12-12&to=2020-12-12')['rows'])===1,'Filtros de tipo, periodo y estado se combinan.');
phase3Ok($typesPath.'/'.$ordinary,'PUT',['active'=>0]);
verify(!isset(array_column(phase3Ok($typesPath.'?active=1')['rows'],null,'uuid')[$ordinary])
    && phase3Ok($eventsPath.'/'.$middle)['type_name']==='Reunión QA1212','La desactivación preserva el nombre histórico.');
phase3Status(422,$eventsPath,'POST',['title'=>'Tipo inactivo','type'=>$ordinary,'start'=>'2020-12-12 10:00']);
phase3Ok($typesPath.'/'.$ordinary,'PUT',['active'=>1]);

$names = [];
$connection->beginTransaction();
$batchPerson = $connection->prepare('INSERT INTO personas (uuid,organizacion,nombre,paterno,codigo_persona,registrado_por,f_registro) VALUES (?,1,?,?,?,1,NOW())');
for ($i=1;$i<=3000;$i++) {
    $uuid = Values::uuid();
    $code = 'QA3'.str_pad((string)$i,7,'0',STR_PAD_LEFT);
    $batchPerson->execute([Values::binary($uuid),'Prueba volumen','Ejemplar '.$i,$code]);
    if ($i<=3) $names[$i] = ['uuid'=>$uuid,'code'=>$code,'id'=>(int)$connection->lastInsertId()];
}
$connection->commit();

$peoplePath = $eventsPath.'/'.$one;
$candidates = phase3Ok($peoplePath.'/candidates?search=Prueba+volumen&limit=25');
verify($candidates['total']===3000 && count($candidates['rows'])===25 && $candidates['pagination']['has_more'],'Padrón paginado, total en SQL.');
$chosen = etapa3Json($peoplePath.'/selection','POST',['queries'=>[['search'=>'Prueba volumen Ejemplar 1']],'ids'=>[$names[2]['uuid']],'except'=>[$names[1]['uuid']]]);
verify($chosen['total']>100 && count($chosen['rows'])===25,'La selección cruza filtros y mantiene exclusiones sin descargar el padrón.');
$add = etapa3Json($peoplePath.'/invite','POST',['ids'=>[$names[1]['uuid'],$names[2]['uuid'],$names[1]['uuid']],'state'=>'invitado','expected'=>2]);
verify($add['updated']===2,'La invitación múltiple deduplica selecciones repetidas.');
$again = etapa3Json($peoplePath.'/invite','POST',['ids'=>[$names[1]['uuid'],$names[2]['uuid']],'state'=>'invitado','expected'=>2]);
verify($again['updated']===0 && $again['skipped']===2,'Reintento idempotente de invitaciones.');
$key = Values::uuid();
$external = phase3Ok($peoplePath.'/attendance','POST',['external_name'=>'Invitado de muestra','external_contact'=>'Contacto sintético','idempotency'=>$key]);
verify(phase3Ok($peoplePath.'/attendance','POST',['external_name'=>'Invitado de muestra','idempotency'=>$key])['uuid']===$external['uuid'],'Reintento de invitado externo con clave de operación.');
$participants = phase3Ok($peoplePath.'/participants');
verify($participants['summary']['total']===3 && $participants['summary']['asistio']===0 && $participants['summary']['externos']===1,'Invitaciones y externos por separado de las asistencias.');
$list = phase3Ok($peoplePath.'/participants?kind=internal&search=Ejemplar&limit=1');
verify(count($list['rows'])===1 && $list['pagination']['has_more'],'Búsqueda y paginación independiente.');
$first = $list['rows'][0]['uuid'];
phase3Ok($peoplePath.'/attendance','POST',['participant'=>$first,'state'=>'asistio','expected_state'=>'invitado']);
$before = phase3Ok($peoplePath.'/participants?state=asistio')['rows'][0];
verify(str_ends_with($before['asistencia_utc'] ?? '','Z')
    && abs(time()-(new DateTimeImmutable($before['asistencia_utc']))->getTimestamp())<30,'La API identifica el instante UTC de asistencia.');
$attendanceHistory = phase3Ok($peoplePath.'/history?limit=1')['rows'][0];
$attendanceAudit = $repo3->one("SELECT a.fecha_utc FROM auditoria a JOIN eventos e ON e.id=a.entidad_id
    WHERE a.entidad='eventos' AND a.accion='corregir_asistencia' AND e.uuid=? ORDER BY a.id DESC LIMIT 1",[Values::binary($one)]);
verify($before['asistencia_utc']===$attendanceHistory['fecha_utc']
    && $before['asistencia_utc']===\App\Services\Operations\OperationalTime::iso($attendanceAudit['fecha_utc']),
    'La asistencia, su historial y la auditoría comparten un instante bajo cualquier zona SQL.');
phase3Ok($peoplePath.'/attendance','POST',['participant'=>$first,'state'=>'asistio','expected_state'=>'invitado']);
verify(phase3Ok($peoplePath.'/participants?state=asistio')['rows'][0]['asistencia_en']===$before['asistencia_en'],'La confirmación repetida conserva fecha de registro.');
$block = etapa3Json($peoplePath.'/confirm-attendance','POST',['participants'=>[$first,$external['uuid'],Values::uuid()]]);
verify($block['updated']===1 && $block['skipped']===1 && $block['rejected']===1 && count($block['issues'])===1,'Bloque informa actualización, omisión y rechazo individual.');
phase3Ok($peoplePath.'/attendance','POST',['participant'=>$first,'state'=>'no_asistio','expected_state'=>'asistio']);
phase3Status(409,$peoplePath.'/attendance','POST',['participant'=>$first,'state'=>'confirmado','expected_state'=>'asistio']);
verify(phase3Ok($peoplePath.'/participants?state=no_asistio')['summary']['no_asistio']===1,'La corrección actualiza los indicadores.');
verify((int)$connection->query("SELECT COUNT(*) FROM auditoria WHERE entidad='eventos' AND accion='corregir_asistencia'")->fetchColumn()>=2,'Trazabilidad de la corrección en auditoría.');
verify(count(phase3Ok($peoplePath.'/candidates?search='.$names[1]['code'])['rows'])===0,'La persona registrada se excluye de las opciones.');

$site = new Locations($repo3);
$_SESSION = ['SICRAT_ID'=>1,'SICRAT_GLOBAL_TYPE_CODE'=>'superadmin','SICRAT_ORGANIZATION_PROCESS_ID'=>1];
$site->register(1,1,['key'=>'etapa3-sede-publica','name'=>'Biblioteca pública QA1212','purpose'=>'sede_publica','source'=>'https://example.org/publica',
    'address'=>['municipality'=>'Monterrey','state'=>'Nuevo León'],'latitude'=>25.67,'longitude'=>-100.31]);
$siteId = $repo3->one("SELECT uuid,version,revision_coordenadas FROM geografia_ubicaciones WHERE clave='etapa3-sede-publica'");
$site->verify(1,$siteId['uuid'],['version'=>$siteId['version'],'coordinate_revision'=>$siteId['revision_coordenadas'],'evidence'=>'Sede pública de prueba revisada']);
verify(count(phase3Ok('/api/operations/event-sites?search=QA1212')['rows'])===1,'El catálogo ofrece una sede pública verificada.');
etapa3Json($eventsPath.'/'.$future3,'PUT',['location'=>['source'=>'catalogo','site'=>$siteId['uuid']]]);
$geocodeBefore = (int)$connection->query('SELECT COUNT(*) FROM geocodificacion_items')->fetchColumn();
$mapping = etapa3Json('/api/operations/event-map','POST',['ids'=>[$one,$aggregate3,$future3]]);
verify($mapping['totals']['events']===3 && count($mapping['points'])===3 && $mapping['totals']['aggregate_count']===341
    && $mapping['totals']['participations']===3 && $mapping['totals']['unique_people']===2,'Mapa de eventos no consecutivos con indicadores separados.');
$emptyMap = etapa3Json('/api/operations/event-map','POST',['ids'=>[$middle]]);
verify($emptyMap['points']===[] && $emptyMap['totals']['events']===1,'Mapa sin coordenadas conserva el contexto.');
verify((int)$connection->query('SELECT COUNT(*) FROM geocodificacion_items')->fetchColumn()===$geocodeBefore,'Visualizar coordenadas guardadas evita geocodificar.');

$phase3Tokens['event-foreign'] = login('event-foreign','captura-b',$password);
phase3Ok('/api/auth/election','POST',['process'=>$processIds[1]],'event-foreign');
phase3Status(404,$peoplePath,'GET',null,'event-foreign');
phase3Status(404,$peoplePath.'/participants','GET',null,'event-foreign');
phase3Status(404,$peoplePath.'/attendance','POST',['external_name'=>'Intento de otro ámbito'],'event-foreign');
$export = phase3Api('/api/exports','POST',['process'=>1,'type'=>'asistencias','format'=>'csv','filters'=>[
    'event'=>$one,'participant_kind'=>'external','participant_search'=>'Invitado de muestra']]);
verify($export['status']===202 && !empty($export['json']['data']['uuid']),'Exportación autorizada con filtros de un solo evento.');
$exportFilters = json_decode($repo3->one("SELECT filtros FROM exportaciones WHERE tipo='asistencias' ORDER BY id DESC LIMIT 1")['filtros'],true);
verify($exportFilters['event']===$one && $exportFilters['participant_kind']==='external','La exportación conserva el evento y sus filtros.');
$csv = $temporaryDirectory.'/asistencia-qa1212.csv';
$code = $names[1]['code'];
file_put_contents($csv,"Persona,Apellidos,Referencia,Correo\nPrueba volumen,Ejemplar 1,$code,\nPrueba volumen,Ejemplar 1,$code,\nAna,Ficticia,,\nPrueba volumen,Ejemplar 2,,\nSin apellido,,,\nError,Simulado,,correo-invalido\n");
$xlsx = $temporaryDirectory.'/asistencia-qa1212.xlsx';
$writer = new Writer();
$writer->openToFile($xlsx);
$writer->getCurrentSheet()->setName('Portada');
$writer->addRow(Row::fromValues(['Portada sintética']));
$writer->addNewSheetAndMakeItCurrent()->setName('Asistencia');
$writer->addRow(Row::fromValues(['Notas previas']));
$writer->addRow(Row::fromValues(['Referencia']));
$writer->addRow(Row::fromValues([$names[1]['code']]));
$writer->close();
etapa3File($peoplePath.'/imports/upload',$temporaryDirectory.'/formula.xlsx',[],422);
etapa3File($peoplePath.'/imports/upload',$temporaryDirectory.'/macro.xlsx',[],422);
verify(etapa3File($peoplePath.'/imports/sheets',$xlsx)['sheets']===['Portada','Asistencia'],'El lector compartido enumera hojas.');
$batchXlsx = etapa3File($eventsPath.'/'.$future3.'/imports/upload',$xlsx,['sheet'=>1,'header'=>2])['id'];
$xlsxPath = $eventsPath.'/'.$future3.'/imports/'.$batchXlsx;
etapa3Json($xlsxPath.'/configure','POST',['mapping'=>['code'=>0]]);
verify(etapa3Json($xlsxPath.'/review','POST',[])['rows'][0]['review']['kind']==='existente','Selección de hoja, encabezado y código inequívoco.');
etapa3Json($xlsxPath.'/confirm','POST',['state'=>'asistio','finalize'=>1],422);
etapa3Json($xlsxPath.'/confirm','POST',['state'=>'invitado']);
etapa3File($eventsPath.'/'.$middle.'/imports/upload',$csv,[],403);
etapa3File($eventsPath.'/'.$cancel3.'/imports/upload',$csv,[],409);

$batch3 = etapa3File($peoplePath.'/imports/upload',$csv)['id'];
$importPath = $peoplePath.'/imports/'.$batch3;
phase3Status(404,'/api/person-imports/'.$batch3);
etapa3Json($importPath.'/configure','POST',['mapping'=>['name'=>0,'last_name'=>1,'code'=>2,'email'=>3]]);
$rows3 = etapa3Json($importPath.'/review','POST',[])['rows'];
verify(array_column(array_column($rows3,'review'),'kind')===['vinculada','duplicada','nueva','ambigua','insuficiente','invalida'],
    'CSV clasifica ya vinculados, duplicados, nuevas, homónimos e inválidos.');
etapa3Json($importPath.'/decide','POST',['rows'=>[['row'=>3,'action'=>'new']]]);
$confirmed = etapa3Json($importPath.'/confirm','POST',['state'=>'asistio','finalize'=>1]);
$confirmedAgain = etapa3Json($importPath.'/confirm','POST',['state'=>'invitado']);
verify($confirmedAgain['job_id']===$confirmed['job_id'] && $confirmedAgain['expires_at_utc']===$confirmed['expires_at_utc'],
    'Confirmación duplicada reutiliza el trabajo y conserva el vencimiento original.');
$importTimes = $repo3->one("SELECT b.registro_utc,b.expira_utc,j.fecha_utc trabajo_utc,h.fecha_utc historial_utc,a.fecha_utc auditoria_utc
    FROM personas_importaciones b JOIN trabajos j ON j.id=b.trabajo_evento
    JOIN operaciones_historial h ON h.entidad='eventos' AND h.registro=b.evento AND h.accion='importacion_encolada'
    JOIN auditoria a ON a.entidad='eventos' AND a.entidad_id=b.evento AND a.accion='importacion_encolada' WHERE b.id=?",[$batch3]);
$clockImport = App\Services\Operations\OperationalTime::class;
verify($importTimes['trabajo_utc']===$importTimes['historial_utc'] && $importTimes['trabajo_utc']===$importTimes['auditoria_utc']
    && $clockImport::fromUtc($importTimes['expira_utc'])->getTimestamp()-$clockImport::fromUtc($importTimes['trabajo_utc'])->getTimestamp()===604800
    && $confirmed['expires_at_utc']===$clockImport::iso($importTimes['expira_utc']),
    'Confirmación, cola, historial y auditoría comparten reloj y conservan siete días de duración absoluta.');
$repo3->execute("UPDATE personas_importaciones SET expira_en='2001-01-01 00:00:00' WHERE id=?",[$batch3]);
$importList = phase3Ok($peoplePath.'/imports');
$listedBatch = array_values(array_filter($importList['rows'],static fn(array $row): bool => $row['id']===$batch3))[0] ?? null;
verify($listedBatch && $listedBatch['registro_utc']===$clockImport::iso($importTimes['registro_utc']),
    'La consulta conserva un lote cuyo vencimiento UTC aún está vigente y devuelve registro ISO.');
(new App\Repositories\PersonImportRepository($connection))->purgeExpired(100);
verify(phase3Ok($importPath.'/status')['expires_at_utc']===$confirmed['expires_at_utc'],'La purga respeta la vigencia UTC de un lote confirmado.');
$worker = new WorkerService($repo3);
$started = hrtime(true);
verify($worker->run(10,30,'eventos_importacion')===2,'La cola procesa los dos lotes en segundo plano.');
$event3Metrics['Importación CSV y XLSX, 7 filas'] = round((hrtime(true)-$started)/1e6,2);
$out = phase3Ok($importPath.'/results');
verify($out['summary']['created']===1 && $out['summary']['duplicates']===1 && $out['summary']['unresolved']===1
    && $out['summary']['rejected']===3 && $out['outcome']['closure']==='requiere_revision','Errores y revisiones impiden finalizar y aparecen en el resultado.');
phase3Status(422,$eventsPath.'/'.$middle,'PUT',['designate_admin'=>1]);
phase3Ok($eventsPath.'/'.$middle,'PUT',['type'=>$type,'designate_admin'=>1]);
verify(phase3Ok($eventsPath.'/'.$middle)['can_import'],'Un evento existente se puede autorizar explícitamente para importación administrativa.');
$report3 = phase3Api($importPath.'/report');
verify($report3['status']===200 && str_starts_with($report3['headers']['content-type'],'text/csv') &&
    str_contains($report3['body'],'Falta una decisión explícita.') && !str_contains($report3['body'],'Ana'),
    'Informe de incidencias protegido, transmitido como CSV sin nombres. Estado '.$report3['status'].' y cuerpo '.$report3['body']);
verify(phase3Ok($eventsPath.'/'.$future3)['estado']==='programado','Importar invitados no finaliza el evento.');
$new3 = $repo3->one("SELECT id,telefono,email FROM personas WHERE nombre='Ana' AND paterno='Ficticia'");
verify($new3 && !$repo3->one('SELECT id FROM personas_procesos WHERE persona=?',[$new3['id']]) && $new3['telefono']===null && $new3['email']===null,
    'Alta con contacto y vínculo directo y sin inscripción electoral.');
verify((int)$repo3->one('SELECT COUNT(*) total FROM personas_importacion_filas WHERE importacion=? AND normalizados IS NOT NULL',[$batch3])['total']===0,'Al terminar se purgan datos de revisión.');

$coverageEvent = $build('QA1212 · Cobertura territorial', $type,['administrative'=>1,
    'location'=>['source'=>'manual','latitude'=>25.665,'longitude'=>-100.309]]);
$territoryPath = $eventsPath.'/'.$coverageEvent;
$territoryFile = $temporaryDirectory.'/cobertura-qa1212.csv';
$syntheticCodes = $repo3->rows("SELECT id,codigo_persona FROM personas WHERE nombre='Prueba volumen' ORDER BY id LIMIT 130",[]);
foreach (array_slice($syntheticCodes,0,12) as $person) $repo3->insert('INSERT INTO personas_domicilios (persona,localidad,calle,latitud,longitud) VALUES (?,1,?,11,22)',[$person['id'],'Dirección ficticia reservada']);
$smaller = $repo3->insert("INSERT INTO municipios (estado,municipio) VALUES (1,'Municipio pequeño sintético')",[]);
$smallerLocality = $repo3->insert("INSERT INTO localidades (municipio,localidad) VALUES (?,'Sector sintético')",[$smaller]);
foreach (array_slice($syntheticCodes,12,3) as $person) $repo3->insert('INSERT INTO personas_domicilios (persona,localidad,calle) VALUES (?,?,?)',[$person['id'],$smallerLocality,'Dirección ficticia reservada']);
file_put_contents($territoryFile,"Código
".implode("
",array_column($syntheticCodes,'codigo_persona'))."
");
$territoryBatch = etapa3File($territoryPath.'/imports/upload',$territoryFile)['id'];
$territoryImport = $territoryPath.'/imports/'.$territoryBatch;
etapa3Json($territoryImport.'/configure','POST',['mapping'=>['code'=>0]]);
etapa3Json($territoryImport.'/review','POST',[]);
etapa3Json($territoryImport.'/review','POST',['after'=>100]);
etapa3Json($territoryImport.'/confirm','POST',['state'=>'asistio','finalize'=>1]);
$startTerritory = hrtime(true);
verify($worker->run(1,30,'eventos_importacion')===1,'La primera entrega procesa un tramo y deja una continuación.');
$status3 = phase3Ok($territoryImport.'/status');
verify($status3['summary']['vinculado']===100 && $status3['summary']['listo']===30,'Progreso en SQL entre entregas.');
$repo3->execute("UPDATE trabajos SET estado='fallido' WHERE tipo='eventos_importacion' AND estado='pendiente'");
etapa3Json($territoryImport.'/resume','POST',[]);
etapa3Json($territoryImport.'/resume','POST',[]);
verify($worker->run(10,30,'eventos_importacion')===1,'Reanudación idempotente desde la fila siguiente.');
$event3Metrics['Importación y recuperación, 130 filas'] = round((hrtime(true)-$startTerritory)/1e6,2);
$territoryResult = phase3Ok($territoryImport.'/results');
verify($territoryResult['summary']['linked']===130 && $territoryResult['outcome']['closure']==='finalizado','Lote completo de asistencias pasadas finaliza el evento.');
$territoryMap = etapa3Json('/api/operations/event-map','POST',['ids'=>[$coverageEvent]]);
$territoryCombined = etapa3Json('/api/operations/event-map','POST',['ids'=>[$coverageEvent,$one]]);
verify($territoryMap['coverage']===$territoryCombined['coverage'] && $territoryCombined['totals']['unique_people']===$territoryMap['totals']['unique_people']+1,
    'El mapa combinado suma publicaciones fijas y deduplica personas en SQL.');
$published = Values::json($territoryMap['coverage']);
verify(str_contains($published,'Municipio de prueba') && str_contains($published,'Sin territorio disponible') &&
    !str_contains($published,'Municipio pequeño') && !str_contains($published,'Dirección ficticia'),'La publicación omite grupos pequeños y domicilios.');
verify($territoryMap['coverage'][0]['minimum']===10 && $territoryMap['coverage'][0]['maximum']===19,'Los conteos territoriales se expresan por intervalos.');
$territoryParticipant = phase3Ok($territoryPath.'/participants?limit=1')['rows'][0];
phase3Ok($territoryPath.'/attendance','POST',['participant'=>$territoryParticipant['uuid'],'state'=>'no_asistio']);
verify(etapa3Json('/api/operations/event-map','POST',['ids'=>[$coverageEvent]])['coverage']===$territoryMap['coverage'],'Las correcciones no revelan el aporte territorial individual por diferencias.');

$rollback3 = $build('QA1212 · Alta transaccional',$type,['administrative'=>1]);
$rollbackPath = $eventsPath.'/'.$rollback3;
$badFile = $temporaryDirectory.'/transaccion-qa1212.csv';
file_put_contents($badFile,"Nombre,Apellido
Nombre transaccional,Sintético
");
$rollbackBatch = etapa3File($rollbackPath.'/imports/upload',$badFile)['id'];
$rollbackImport = $rollbackPath.'/imports/'.$rollbackBatch;
etapa3Json($rollbackImport.'/configure','POST',['mapping'=>['name'=>0,'last_name'=>1]]);
etapa3Json($rollbackImport.'/review','POST',[]);
etapa3Json($rollbackImport.'/decide','POST',['rows'=>[['row'=>1,'action'=>'new']]]);
etapa3Json($rollbackImport.'/confirm','POST',['state'=>'invitado']);
$rollbackId = (int)$repo3->one('SELECT id FROM eventos WHERE uuid=?',[Values::binary($rollback3)])['id'];
$connection->exec("CREATE TRIGGER etapa3_link_failure BEFORE INSERT ON eventos_participantes FOR EACH ROW
    BEGIN IF NEW.evento=$rollbackId THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Prueba transaccional sintética'; END IF; END");
verify($worker->run(1,30,'eventos_importacion')===1 && !$repo3->one("SELECT id FROM personas WHERE nombre='Nombre transaccional'"),
    'Un fallo al vincular revierte el alta de Persona de esa misma fila.');
$connection->exec('DROP TRIGGER etapa3_link_failure');
$repo3->execute("UPDATE trabajos SET disponible_utc=UTC_TIMESTAMP() WHERE tipo='eventos_importacion' AND estado='reintento'");
verify($worker->run(1,30,'eventos_importacion')===1 && phase3Ok($rollbackImport.'/results')['summary']['created']===1,
    'El reintento posterior completa el alta y la vinculación una sola vez.');

$concurrent = $build('QA1212 · Alta concurrente',$type,['administrative'=>1]);
$connection->beginTransaction();
$repo3->one('SELECT id FROM eventos WHERE uuid=? FOR UPDATE',[Values::binary($concurrent)]);
$writers = [];
for ($index=1;$index<=2;$index++) {
    $ready = $temporaryDirectory.'/etapa3-writer-ready-'.$index;
    $output = $temporaryDirectory.'/etapa3-writer-output-'.$index;
    $processWriter = proc_open([PHP_BINARY,__DIR__.'/etapa3-writer.php',$concurrent,$names[3]['uuid'],$ready],
        [0=>['pipe','r'],1=>['file',$output,'w'],2=>STDERR],$writerPipes,dirname(__DIR__),$environment);
    fclose($writerPipes[0]);
    $writers[] = [$processWriter,$output,$ready];
}
for ($wait=0;$wait<100 && (!is_file($writers[0][2]) || !is_file($writers[1][2]));$wait++) usleep(10000);
$ready = is_file($writers[0][2]) && is_file($writers[1][2]);
$connection->commit();
$outcomes = [];
foreach ($writers as [$writerProcess,$output]) {
    verify(proc_close($writerProcess)===0,'Escritor concurrente termina correctamente.');
    $outcomes[] = trim(file_get_contents($output));
}
sort($outcomes);
verify($ready && $outcomes===['0','1'] && phase3Ok($eventsPath.'/'.$concurrent.'/participants')['summary']['total']===1,
    'Dos conexiones concurrentes dejan una sola participación.');

foreach ([10,100,500,1000,3000] as $size) {
    $id = $build('QA1212 · Volumen '.$size,$type,['administrative'=>1]);
    $range = $repo3->rows("SELECT uuid FROM personas WHERE nombre='Prueba volumen' ORDER BY id LIMIT ".$size);
    $started = hrtime(true);
    foreach (array_chunk(array_column($range,'uuid'),500) as $page) {
        etapa3Json($eventsPath.'/'.$id.'/invite','POST',['ids'=>array_map(Values::uuidText(...),$page),'state'=>'invitado']);
    }
    $write = round((hrtime(true)-$started)/1e6,2);
    $started = hrtime(true);
    $page = phase3Ok($eventsPath.'/'.$id.'/participants?limit=25&offset='.(intdiv($size-1,25)*25));
    $read = round((hrtime(true)-$started)/1e6,2);
    verify($page['summary']['total']===$size && count($page['rows'])<=25,'Volumen '.$size.' conserva totales y páginas acotadas.');
    $event3Metrics['Volumen '.$size] = ['invite_ms'=>$write,'read_ms'=>$read];
}
if (in_array('--etapa3-volumen',$argv,true)) {
    $allCodes = $repo3->rows("SELECT codigo_persona FROM personas WHERE nombre='Prueba volumen' ORDER BY id",[]);
    $largeFile = $temporaryDirectory.'/volumen-3000.csv';
    file_put_contents($largeFile,"Código\n".implode("\n",array_column($allCodes,'codigo_persona'))."\n");
    $largeEvent = $build('QA1212 · Importación de 3000',$type,['administrative'=>1]);
    $largePath = $eventsPath.'/'.$largeEvent;
    $started = hrtime(true);
    $largeBatch = etapa3File($largePath.'/imports/upload',$largeFile)['id'];
    $largeImport = $largePath.'/imports/'.$largeBatch;
    etapa3Json($largeImport.'/configure','POST',['mapping'=>['code'=>0]]);
    for ($offset=0;$offset<3000;$offset+=100) etapa3Json($largeImport.'/review','POST',['after'=>$offset]);
    $reviewMs = round((hrtime(true)-$started)/1e6,2);
    etapa3Json($largeImport.'/confirm','POST',['state'=>'invitado']);
    $started = hrtime(true);
    verify($worker->run(35,60,'eventos_importacion')===31 && phase3Ok($largeImport.'/results')['summary']['linked']===3000,
        'Importación de 3 000 filas conserva tramos acotados y vincula todas las personas.');
    $event3Metrics['Importación 3000'] = ['upload_and_review_ms'=>$reviewMs,'worker_ms'=>round((hrtime(true)-$started)/1e6,2)];
}
if (in_array('--geography-volume',$argv,true) || in_array('--geography-people',$argv,true)) require __DIR__.'/geography-volume.php';
if (in_array('--rc2',$argv,true)) require __DIR__.'/rc2.php';

file_put_contents($temporaryDirectory.'/etapa3.json',json_encode(['single'=>$one,'map'=>$aggregate3,'none'=>$middle,'event'=>$future3,
    'process'=>$processIds[0],'fixture'=>$csv,'coverage'=>$coverageEvent,'metrics'=>$event3Metrics,'memory_php'=>memory_get_peak_usage(true)],JSON_PRETTY_PRINT));
echo 'Etapa 3: '.($checks-$stage3Checks)." comprobaciones HTTP y de base de datos.\n";
