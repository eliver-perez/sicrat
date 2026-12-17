<?php
use App\Services\Common\Values;
use App\Services\Common\WorkerService;
use App\Services\Common\FileService;
// Cobertura funcional, privacidad y carreras reales en conexiones separadas. Base desechable del runner.
$coverageStart=$checks;
function phase5Upload(string $entity,string $uuid,string $name,string $source,string $client='admin'): array {
    global $baseUrl,$temporaryDirectory,$adminToken,$phase3Tokens,$phase5Process;
    $curl=curl_init($baseUrl.'/api/files');curl_setopt_array($curl,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_POST=>true,CURLOPT_TIMEOUT=>15,CURLOPT_COOKIEFILE=>$temporaryDirectory.'/'.$client.'.cookies',CURLOPT_HTTPHEADER=>['X-CSRF-Token: '.($phase3Tokens[$client] ?? $adminToken)],CURLOPT_POSTFIELDS=>['entity'=>$entity,'record'=>$uuid,'process'=>$phase5Process,'file'=>new CURLFile($source,'application/octet-stream',$name)]]);
    $body=curl_exec($curl);$status=curl_getinfo($curl,CURLINFO_HTTP_CODE);return ['status'=>$status,'json'=>json_decode($body,true),'body'=>$body];
}
function phase5Race(array $requests): array {
    global $environment,$phase5Process;
    $writers=[];
    foreach ($requests as $input) {
        $writer=proc_open([PHP_BINARY,__DIR__.'/operations-writer.php'],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes,dirname(__DIR__),$environment);
        fwrite($pipes[0],json_encode([...$input,'process'=>$phase5Process]));fclose($pipes[0]);$writers[]=[$writer,$pipes];
    }
    $results=[];foreach ($writers as [$writer,$pipes]) { $out=stream_get_contents($pipes[1]);$err=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);verify(proc_close($writer)===0,'Conexión concurrente sin errores: '.$err);$results[]=json_decode($out,true,512,JSON_THROW_ON_ERROR); }return $results;
}
$accountNumbers=[];foreach ($phase5Accounts as $uuid) $accountNumbers[]=(int) $phase5Repository->one('SELECT id FROM usuarios WHERE uuid=?',[Values::binary($uuid)])['id'];
$personActions='/api/persons/'.$phase5People[0].'/operation-actions';
$availableActions=phase5Api($personActions);
verify($availableActions['actions']===['interacciones','peticiones','incidencias','tareas','metas','encuestas'] && $availableActions['person']['uuid']===$phase5People[0],'Los accesos autorizados identifican a la persona de la elección.');
verify(request('phase5-anonymous','GET',$personActions)['status']===401,'Los accesos rápidos requieren autenticación.');
$inactivePerson=phase5Api('/api/persons','POST',['organization'=>$organizationIds[0],'name'=>'Persona sin participación para acciones'])['id'];
verify(phase5Api('/api/persons/'.$inactivePerson.'/operation-actions')['actions']===[],'Una persona sin participación activa no recibe accesos rápidos.');
// Validación de contratos y aislamiento de cada módulo, incluyendo API manipulada y UUID ajeno.
foreach (['interacciones','encuestas','tareas','metas','eventos','peticiones','incidencias','transporte','conversaciones'] as $entity) {
    $denied=phase3Api('/api/operations/'.$entity.'?process=2','GET',null,'phase5-0');verify(in_array($denied['status'],[403,404],true),'Aislamiento de organización: '.$entity);
    verify(count(phase5Api($entity.'?limit=1')['rows'])<=1,'Listado limitado antes de responder: '.$entity);
}
foreach ($phase5Modules as $module) {
    phase5Api('/api/organizations/'.$organizationIds[0].'/modules/'.$module,'PUT',['authorized'=>1,'selected'=>0]);
    $entity=['interacciones'=>'interacciones','encuestas'=>'encuestas','tareas_metas'=>'tareas','eventos'=>'eventos','peticiones_incidencias'=>'peticiones','transporte'=>'transporte','mensajeria'=>'conversaciones','estructura'=>null][$module];
    if ($entity) { phase5Api($entity,'GET',null,'phase5-0',403);verify(!str_contains(request('phase5-0','GET','/')['body'],'/operations/?module='.$entity),'Módulo apagado no aparece en navegación: '.$entity); }
    $moduleActions=['interacciones'=>['interacciones'],'encuestas'=>['encuestas'],'tareas_metas'=>['tareas','metas'],'peticiones_incidencias'=>['peticiones','incidencias']][$module] ?? [];
    if ($moduleActions) verify(array_intersect($moduleActions,phase5Api($personActions)['actions'])===[],'La ficha oculta accesos del módulo deshabilitado: '.$module);
    phase5Api('/api/organizations/'.$organizationIds[0].'/modules/'.$module,'PUT',['authorized'=>1,'selected'=>1]);
}
phase5Api('interacciones','POST',['person'=>$phase5People[0],'type'=>'VISITA','result'=>'Fecha futura','date'=>date('Y-m-d H:i:s',strtotime('+1 day'))],'admin',422);
phase5Api('interacciones','POST',['person'=>$phase5People[0],'type'=>'VISITA','result'=>'Otra organización','processes'=>[$phase5Process,2]],'admin',403);
foreach (['interacciones.ver','interacciones.crear','tareas.ver','tareas.editar','tareas.completar','transporte.ver','transporte.editar','eventos.ver','eventos.asistencia'] as $permission) phase3Grant($phase5Accounts[3],$permission,$phase5ElectionUuid,'propio');
verify(phase5Api('interacciones','GET',null,'phase5-3')['rows']===[],'Interacciones fuera de alcance propio no aparecen.');
phase5Api('interacciones','POST',['person'=>$phase5People[0],'type'=>'VISITA','result'=>'Fuera de alcance'],'phase5-3',404);
verify(!in_array('interacciones',phase5Api($personActions,'GET',null,'phase5-3')['actions'],true),'El alcance propio oculta registrar para otra persona aunque se pueda consultar su ficha.');
phase3Grant($phase5Accounts[3],'peticiones.crear',$phase5ElectionUuid,'eleccion',0);
verify(!in_array('peticiones',phase5Api($personActions,'GET',null,'phase5-3')['actions'],true),'El acceso desaparece al revocar el permiso de alta.');
phase5Api('peticiones','POST',['person'=>$phase5People[0]],'phase5-3',403);
phase3Grant($phase5Accounts[3],'peticiones.crear',$phase5ElectionUuid,'eleccion',1);
phase5Api('tareas/'.$phase5Task,'GET',null,'phase5-3',404);
phase5Api('transporte/'.$phase5People[0],'GET',null,'phase5-3',404);
$sharedTask=phase5Api('tareas','POST',['title'=>'Edición conjunta','assignees'=>[$phase5People[0],$phase5People[3]]])['uuid'];
phase5Api('tareas/'.$sharedTask,'PUT',['title'=>'No editar a otro asignado'],'phase5-3',404);
$ownItem=array_values(array_filter(phase5Api('tareas/'.$sharedTask.'/items','GET',null,'phase5-3')['rows'],fn($item)=>$item['persona_nombre']==='Diego Operación'))[0]['uuid'];
phase5Api('tareas/'.$sharedTask.'/state','POST',['item'=>$ownItem,'state'=>'completada'],'phase5-3');
verify(phase5Api('tareas/'.$sharedTask)['progress']['completed']===1,'Completar sólo una asignación no finaliza las demás.');
// Encuestas: aprobación, requisitos/condiciones, borradores, autoría y frecuencia entre versiones.
phase3Grant($phase5Accounts[1],'encuestas.publicar',$phase5ElectionUuid,'eleccion',0);
$approvalSurvey=phase5Api('encuestas','POST',['title'=>'Publicación con aprobación','questions'=>[['key'=>'detalle','title'=>'Detalle','type'=>'TEXTO','required'=>1]]],'phase5-1')['uuid'];
$publishRequest=phase5Api('encuestas/'.$approvalSurvey.'/publish','POST',[],'phase5-1');verify($publishRequest['state']==='validacion','Capturista sin publicar solicita aprobación común.');
phase5Api('encuestas/'.$approvalSurvey,'PUT',['title'=>'Cambiar solicitud pendiente'],'phase5-1',409);
phase5Api('/api/approvals/'.$publishRequest['approval'],'PUT',['approved'=>1,'reason'=>'Definición revisada']);
$approvedSurvey = phase5Api('encuestas/'.$approvalSurvey);
$publishedApproval = phase5Api('/api/approvals/'.$publishRequest['approval']);
$publicationHistory = array_column(phase5Api('encuestas/'.$approvalSurvey.'/history')['rows'],'fecha_utc','accion');
verify($approvedSurvey['publicada_utc']!==null && $approvedSurvey['publicada_utc']===$publishedApproval['resuelta_utc']
    && $approvedSurvey['publicada_utc']===$publishedApproval['steps'][0]['fecha_utc']
    && $approvedSurvey['publicada_utc']===$publicationHistory['validacion'],
    'Publicación aprobada, paso y validación de Encuestas comparten el instante UTC.');
phase5Api('encuestas/'.$approvalSurvey.'/answer','POST',['person'=>$phase5People[2],'mode'=>'autocaptura','answers'=>['detalle'=>'Otra persona']],'phase5-1',403);
$draft=phase5Api('encuestas/'.$approvalSurvey.'/answer','POST',['person'=>$phase5People[2],'mode'=>'observacion','draft'=>1,'answers'=>[]],'phase5-1')['uuid'];
verify(phase5Api('encuestas/'.$approvalSurvey.'/results')['responses']===0,'Borradores no se contabilizan como respuestas enviadas.');
phase5Api('encuestas/'.$approvalSurvey.'/answer','POST',['person'=>$phase5People[2],'response'=>$draft,'mode'=>'observacion','answers'=>['detalle'=>'Observación administrativa']],'phase5-1');
verify(phase5Api('encuestas/'.$approvalSurvey.'/applications')['rows'][0]['modalidad']==='observacion','Modalidad del capturista permanece distinguida en la consulta autorizada.');
phase5Api('encuestas/'.$approvalSurvey.'/answer','POST',['person'=>$phase5People[2],'response'=>$draft,'mode'=>'observacion','answers'=>['detalle'=>'Reescribir enviada']],'phase5-1',403);
phase5Api('encuestas/'.$phase5Survey.'/answer','POST',['person'=>$phase5People[2],'answers'=>[...$answers,'opcion'=>'capacitacion']],'admin',422);
phase5Api('encuestas/'.$phase5Survey.'/answer','POST',['person'=>$phase5People[2],'answers'=>[...$answers,'numero'=>200]],'admin',422);
phase5Api('encuestas/'.$phase5Survey.'/answer','POST',['person'=>$phase5People[2],'answers'=>[...$answers,'multiple'=>['no-valido']]],'admin',422);
phase5Api('encuestas/'.$newVersion.'/publish','POST',[]);
phase5Api('encuestas/'.$newVersion.'/answer','POST',['person'=>$phase5People[0],'answers'=>$answers],'admin',409);
$repeat=phase5Api('encuestas','POST',['title'=>'Aplicaciones espaciadas','frequency'=>'multiple','interval'=>1,'unit'=>'horas','questions'=>[['key'=>'detalle','title'=>'Detalle','type'=>'TEXTO','required'=>1]]])['uuid'];phase5Api('encuestas/'.$repeat.'/publish','POST',[]);
$repeatAnswer=phase5Api('encuestas/'.$repeat.'/answer','POST',['person'=>$phase5People[0],'answers'=>['detalle'=>'Primera']])['uuid'];
phase5Api('encuestas/'.$repeat.'/answer','POST',['person'=>$phase5People[0],'answers'=>['detalle'=>'Pronto']],'admin',409);
$phase5Repository->execute('UPDATE encuestas_aplicaciones SET enviada_en=?,envio_utc=? WHERE uuid=?',[
    date('Y-m-d H:i:s',time()-7200),gmdate('Y-m-d H:i:s',time()-7200),Values::binary($repeatAnswer)
]);
phase5Api('encuestas/'.$repeat.'/answer','POST',['person'=>$phase5People[0],'answers'=>['detalle'=>'Luego del intervalo']]);
phase5Api('encuestas/'.$repeat.'/administer','POST',['state'=>'archivada']);phase5Api('encuestas/'.$repeat.'/answer','POST',['person'=>$phase5People[1],'answers'=>['detalle'=>'Archivada']],'admin',409);
$raceSurvey=phase5Api('encuestas','POST',['title'=>'Carrera de capturistas','questions'=>[['key'=>'detalle','title'=>'Detalle','type'=>'TEXTO']]])['uuid'];phase5Api('encuestas/'.$raceSurvey.'/publish','POST',[]);
$race=phase5Race([['actor'=>$accountNumbers[0],'action'=>'answer','uuid'=>$raceSurvey,'data'=>['person'=>$phase5People[2],'answers'=>['detalle'=>'Primero']]],['actor'=>$accountNumbers[1],'action'=>'answer','uuid'=>$raceSurvey,'data'=>['person'=>$phase5People[2],'answers'=>['detalle'=>'Segundo']]]]);$statuses=array_column($race,'status');sort($statuses);verify($statuses===[200,409],'Dos capturistas concurrentes producen una respuesta y un conflicto controlado.');
$race=phase5Race([['actor'=>$accountNumbers[0],'action'=>'answer','uuid'=>$raceSurvey,'data'=>['person'=>$phase5People[0],'answers'=>['detalle'=>'Ana']]],['actor'=>$accountNumbers[1],'action'=>'answer','uuid'=>$raceSurvey,'data'=>['person'=>$phase5People[1],'answers'=>['detalle'=>'Bruno']]]]);verify(array_column($race,'status')===[200,200],'Personas distintas responden simultáneamente sin bloqueo exclusivo de la encuesta.');
// Tareas: rechazo, corrección, cancelación y ocurrencias idempotentes en workers comunes.
$rejectTask=phase5Api('tareas','POST',['title'=>'Corregir evidencia','validation'=>1,'assignees'=>[$phase5People[0]]])['uuid'];$rejectItem=phase5Api('tareas/'.$rejectTask)['items']['rows'][0]['uuid'];
$pending=phase5Api('tareas/'.$rejectTask.'/state','POST',['item'=>$rejectItem,'state'=>'completada'],'phase5-0');phase5Api('/api/approvals/'.$pending['approval'],'PUT',['approved'=>0,'reason'=>'Corregir evidencia']);verify(phase5Api('tareas/'.$rejectTask)['items']['rows'][0]['estado']==='correccion','Rechazo no cuenta como tarea completada.');
$pending=phase5Api('tareas/'.$rejectTask.'/state','POST',['item'=>$rejectItem,'state'=>'completada'],'phase5-0');phase5Api('/api/approvals/'.$pending['approval'],'PUT',['approved'=>1,'reason'=>'Evidencia corregida']);
$recurring=phase5Api('tareas','POST',['title'=>'Recurrencia diaria','start'=>date('Y-m-d H:i:s',strtotime('-2 days')),'assignees'=>[$phase5People[0]],'recurrence'=>['frequency'=>'diario','every'=>1,'until'=>date('Y-m-d')]])['uuid'];$recurringId=(int) $phase5Repository->one('SELECT id FROM tareas WHERE uuid=?',[Values::binary($recurring)])['id'];
$phase5Actor->run(1,$phase5Process,fn()=>(new App\Services\Operations\TaskService($phase5Repository))->schedule(new DateTimeImmutable()));(new WorkerService($phase5Repository))->run(100,30,'tarea_recurrente');
verify((int) $phase5Repository->one('SELECT COUNT(*) n FROM tareas WHERE serie_recurrente=?',[$recurringId])['n']===2,'Scheduler y worker generan dos ocurrencias independientes.');
$race=phase5Race([['actor'=>1,'action'=>'recur','id'=>$recurringId,'day'=>date('Y-m-d')],['actor'=>1,'action'=>'recur','id'=>$recurringId,'day'=>date('Y-m-d')]]);verify(array_column($race,'status')===[200,200] && (int) $phase5Repository->one('SELECT COUNT(*) n FROM tareas WHERE serie_recurrente=?',[$recurringId])['n']===2,'Reintentos concurrentes de ocurrencia no duplican tareas.');
verify(App\Services\Operations\TaskService::occurrence('2026-01-31',1,['frequency'=>'mensual','every'=>1])==='2026-02-28','Recurrencia mensual conserva fin de mes válido.');
foreach (phase5Api('tareas/'.$collaborative.'/items')['rows'] as $item) phase5Api('tareas/'.$collaborative.'/state','POST',['item'=>$item['uuid'],'state'=>'completada']);verify(phase5Api('tareas/'.$collaborative)['estado']==='completada','Todas las subtareas completan la colaborativa.');
// Metas y casos: no doble conteo, distribución acotada, validación invalidada por reasignación.
phase5Api('metas','POST',['title'=>'Excede distribución','origin'=>'manual','mode'=>'individual','responsible'=>$phase5People[1],'quantity'=>60,'start'=>date('Y-m-d'),'end'=>date('Y-m-d',strtotime('+1 month')),'indicator'=>'Gestiones','parent'=>$manualGoal],'admin',422);
verify(count(phase5Api('metas/'.$childGoal.'/history')['rows'])>=2,'Avance manual conserva historial.');
$pendingIncident=phase5Api('incidencias','POST',['description'=>'Validación y reasignación','validation'=>1,'responsible'=>$phase5People[1]],'phase5-0')['uuid'];$pendingClose=phase5Api('incidencias/'.$pendingIncident.'/close','POST',['resolution'=>'Solicitud de cierre'],'phase5-0');
phase5Api('incidencias/'.$pendingIncident.'/reassign','POST',['responsible'=>$phase5People[2],'reason'=>'Cambio de responsable','retained'=>['ver'=>1]],'phase5-0');phase5Api('/api/approvals/'.$pendingClose['approval'],'PUT',['approved'=>1,'reason'=>'Obsoleta'],'admin',409);
phase5Api('incidencias/'.$pendingIncident,'PUT',['description'=>'Permiso no conservado'],'phase5-0',404);phase5Api('incidencias/'.$pendingIncident.'/comment','POST',['note'=>'No conservado'],'phase5-0',404);
$petApproved=phase5Api('peticiones','POST',['external_name'=>'Gestión validada','description'=>'Cierre validado','responsible'=>$phase5People[1],'validation'=>1],'phase5-0')['uuid'];$close=phase5Api('peticiones/'.$petApproved.'/close','POST',['resolution'=>'Atendida'],'phase5-0');phase5Api('/api/approvals/'.$close['approval'],'PUT',['approved'=>1,'reason'=>'Cierre revisado']);verify(phase5Api('peticiones/'.$petApproved)['estado']==='cerrada','Petición utiliza el motor de aprobación para cerrar.');
$folioRace=phase5Race([['actor'=>1,'action'=>'petition','data'=>['external_name'=>'Uno','description'=>'Folio uno']],['actor'=>1,'action'=>'petition','data'=>['external_name'=>'Dos','description'=>'Folio dos']]]);verify($folioRace[0]['data']['folio']!==$folioRace[1]['data']['folio'],'Folios concurrentes son únicos y legibles.');
$racingIncident=phase5Api('incidencias','POST',['description'=>'Resolver o reasignar','validation'=>1,'responsible'=>$phase5People[1]],'phase5-0')['uuid'];$racingClose=phase5Api('incidencias/'.$racingIncident.'/close','POST',['resolution'=>'Cerrar concurrentemente'],'phase5-0');
$race=phase5Race([['actor'=>1,'action'=>'resolve','uuid'=>$racingClose['approval']],['actor'=>1,'action'=>'reassign','uuid'=>$racingIncident,'data'=>['responsible'=>$phase5People[2],'reason'=>'Reasignación concurrente','retained'=>['ver'=>1]]]]);$statuses=array_column($race,'status');sort($statuses);verify($statuses===[200,409],'Resolver y reasignar simultáneamente producen un resultado y un conflicto, sin interbloqueo.');
// Eventos: invitación autoriza sólo la asistencia visible; no revela otros asistentes.
phase5Api('eventos/'.$phase5Event.'/attendance','POST',['person'=>$phase5People[3],'state'=>'invitado']);$scopedEvent=phase5Api('eventos/'.$phase5Event,'GET',null,'phase5-3');verify(array_sum(array_column($scopedEvent['attendance_summary'],'cantidad'))===1,'Resumen de asistencia no revela participantes ajenos.');verify(count(phase5Api('eventos/'.$phase5Event.'/participants','GET',null,'phase5-3')['rows'])===1,'Invitado autorizado consulta su propia participación.');
phase5Api('eventos/'.$phase5Event.'/attendance','POST',['person'=>$phase5People[0],'state'=>'asistio'],'admin',409);
phase5Api('eventos/'.$noAttendance,'PUT',['state'=>'cancelado']);phase5Api('eventos/'.$noAttendance.'/attendance','POST',['count'=>1],'admin',409);
// Medios privados: imágenes en cada propietario; PDF únicamente donde se habilitó y sin videos.
foreach (['tareas'=>$phase5Task,'eventos'=>$phase5Event,'peticiones'=>$externalPetition,'incidencias'=>$incident,'mensajes'=>$message['uuid']] as $entity=>$uuid) {
    $upload=phase5Upload($entity,$uuid,'evidencia.png',$png,$entity==='mensajes' ? 'phase5-0' : 'admin');verify($upload['status']===200,'Evidencia privada real: '.$entity.': '.$upload['body']);$fileUuid=$upload['json']['data']['uuid'];verify(request('admin','GET','/media/'.$fileUuid.'?variant=thumb')['status']===200,'Media autorizada: '.$entity);verify(request('phase5-capture','GET','/media/'.$fileUuid)['status']===403,'Cuenta sin módulo no lee UUID privado: '.$entity);
    verify(phase5Upload($entity,$uuid,'video.mp4',$png,$entity==='mensajes' ? 'phase5-0' : 'admin')['status']===422,'Sin video: '.$entity);
}
$privateMessageFile=$fileUuid;verify(request('phase5-1','GET','/media/'.$privateMessageFile)['status']===200,'Destinatario vigente accede al adjunto del mensaje.');verify(request('phase5-2','GET','/media/'.$privateMessageFile)['status']===404,'Ajeno a conversación no accede al adjunto.');
verify(phase5Upload('eventos',$phase5Event,'documento.pdf',$pdfUpload)['status']===422,'Evento restringe evidencia a imagen.');
// Exportadores registrados: todos CSV, muestras PDF/XLSX, privacidad y filtros actuales.
$operationExports=[];
foreach (App\Services\Operations\Exports::TYPES as $type) {
    $filter=$type==='encuestas_resultados' ? ['survey'=>$phase5Survey] : ($type==='transporte' ? ['state'=>'requiere'] : []);
    $export=phase5Api('/api/exports','POST',['type'=>$type,'format'=>'csv','filters'=>$filter],'admin',202)['uuid'];$exports->generate((int) $phase5Repository->one('SELECT id FROM exportaciones WHERE uuid=?',[Values::binary($export)])['id']);$download=request('admin','GET','/api/exports/'.$export.'/download');verify($download['status']===200,'CSV operativo generado: '.$type);$operationExports[$type]=$export;
    if($type==='encuestas_resultados')verify(!str_contains($download['body'],'Dato corregido'),'Exportación de encuesta incluye agregados, sin texto individual.');
    if($type==='transporte'){ $lines=preg_split('/\r?\n/',trim($download['body']));array_shift($lines);$names=array_map(fn($line)=>str_getcsv($line,',','"','')[1],$lines);verify($names===['Ana Operación'],'Exportación logística filtra personas, conservando nombres de coordinadores.'); }
}
foreach (['pdf','xlsx'] as $format) { $uuid=phase5Api('/api/exports','POST',['type'=>'tareas','format'=>$format],'admin',202)['uuid'];$exports->generate((int) $phase5Repository->one('SELECT id FROM exportaciones WHERE uuid=?',[Values::binary($uuid)])['id']);verify(str_starts_with(request('admin','GET','/api/exports/'.$uuid.'/download')['body'],$format==='pdf' ? '%PDF-' : 'PK'),'Formato común real: '.$format); }
phase5Api('/api/exports','POST',['type'=>'mensajes','format'=>'csv'],'admin',422);
$phase5Actor->run(1,$phase5Process,function() use($phase5Repository) {foreach ((new FileService($phase5Repository))->packageSources(1,App\Core\Auth::processId()) as $source) { $row=$phase5Repository->one('SELECT entidad FROM archivos WHERE uuid=?',[Values::binary($source['uuid'])]);verify($row['entidad']!=='mensajes','ZIP genérico excluye adjuntos de mensajes privados.'); }});
$clientExport=phase5Api('/api/exports','POST',['type'=>'tareas','format'=>'csv'],'phase5-0',202)['uuid'];$exports->generate((int) $phase5Repository->one('SELECT id FROM exportaciones WHERE uuid=?',[Values::binary($clientExport)])['id']);phase3Grant($phase5Accounts[0],'tareas.ver',$phase5ElectionUuid,'eleccion',0);verify(request('phase5-0','GET','/api/exports/'.$clientExport.'/download')['status']===403,'Revocación del permiso de negocio impide descargar exportación operativa anterior.');phase3Grant($phase5Accounts[0],'tareas.ver',$phase5ElectionUuid,'eleccion',1);
// Mensajería: reintentos, búsqueda, notificaciones, mute y grupos automáticos ligados a estructura.
phase5Api('conversaciones/'.$phase5Conversation.'/send','POST',['text'=>'Contenido diferente','idempotency'=>'mensaje-prueba-1'],'phase5-0',409);
verify(count(phase5Api('conversaciones/'.$phase5Conversation.'/messages?search=literal','GET',null,'phase5-1')['rows'])===1,'Búsqueda sólo dentro de conversación autorizada.');
$readAt=$phase5Repository->one('SELECT leido_en FROM mensajes_lecturas WHERE mensaje=(SELECT id FROM mensajes WHERE uuid=?) AND usuario=?',[Values::binary($message['uuid']),$accountNumbers[1]])['leido_en'];phase5Api('conversaciones/'.$phase5Conversation.'/read','POST',['messages'=>[$message['uuid']]],'phase5-1');verify($phase5Repository->one('SELECT leido_en FROM mensajes_lecturas WHERE mensaje=(SELECT id FROM mensajes WHERE uuid=?) AND usuario=?',[Values::binary($message['uuid']),$accountNumbers[1]])['leido_en']===$readAt,'Reapertura no reescribe primera fecha de lectura.');
$race=phase5Race([['actor'=>$accountNumbers[0],'action'=>'send','uuid'=>$phase5Conversation,'data'=>['text'=>'Reintento concurrente','idempotency'=>'concurrente']],['actor'=>$accountNumbers[0],'action'=>'send','uuid'=>$phase5Conversation,'data'=>['text'=>'Reintento concurrente','idempotency'=>'concurrente']]]);verify($race[0]['data']['uuid']===$race[1]['data']['uuid'],'Doble envío concurrente conserva un mensaje.');
(new WorkerService($phase5Repository))->run(100,30,'mensaje_notificar');verify($phase5Repository->one('SELECT usuario FROM mensajes_avisos WHERE mensaje=(SELECT id FROM mensajes WHERE uuid=?) AND usuario=?',[Values::binary($race[0]['data']['uuid']),$accountNumbers[1]])===null,'Mute indefinido suprime avisos sin quitar membresía.');
phase5Api('conversaciones/'.$phase5Conversation.'/mute','POST',['muted'=>0],'phase5-1');$noticeMessage=phase5Api('conversaciones/'.$phase5Conversation.'/send','POST',['text'=>'Aviso sin datos privados'],'phase5-0')['uuid'];(new WorkerService($phase5Repository))->run(100,30,'mensaje_notificar');verify($phase5Repository->one('SELECT usuario FROM mensajes_avisos WHERE mensaje=(SELECT id FROM mensajes WHERE uuid=?) AND usuario=?',[Values::binary($noticeMessage),$accountNumbers[1]])!==null,'Cola genera aviso interno al destinatario vigente.');
$noticeId=(int) $phase5Repository->one('SELECT id FROM mensajes WHERE uuid=?',[Values::binary($noticeMessage)])['id'];$phase5Actor->run($accountNumbers[0],$phase5Process,fn()=>(new App\Services\Operations\MessagingService($phase5Repository))->notify($noticeId));verify((int) $phase5Repository->one('SELECT COUNT(*) n FROM mensajes_avisos WHERE mensaje=? AND usuario=?',[$noticeId,$accountNumbers[1]])['n']===1,'Aviso idempotente.');
$opLevels = [];
foreach ([1 => 'Coordinación operativa', 2 => 'Enlace operativo'] as $order => $name) {
    $opLevels[$order] = phase5Api('/api/structure-levels', 'POST', [
        'election' => $phase5ElectionUuid,
        'name' => $name,
        'order' => $order,
        'can_recruit' => 1,
        'same_level' => 1,
        'associated_role' => 2,
    ])['id'];
}
$opStructure=phase5Api('/api/structures','POST',['name'=>'Equipo automático operacional','elections'=>[$phase5ElectionUuid]])['id'];$opMembers=[];foreach ([0,1,4] as $index)$opMembers[$index]=phase5Api('/api/structures/'.$opStructure.'/members','POST',['person'=>$phase5People[$index],'responsible'=>$index ? $opMembers[0] : null,'levels'=>[$phase5ElectionUuid=>$opLevels[$index ? 2 : 1]],'participations'=>[$phase5ElectionUuid]])['id'];
$automaticGroup=phase5Api('conversaciones','POST',['type'=>'ESTRUCTURA','title'=>'Grupo de estructura','structure'=>$opStructure,'structure_mode'=>'estructura'])['uuid'];verify(count(phase5Api('conversaciones/'.$automaticGroup.'/members')['rows'])===2,'Grupo automático incluye sólo dos cuentas reales, sin persona sin cuenta.');phase5Api('conversaciones/'.$automaticGroup.'/send','POST',['text'=>'Antes de incorporar cuenta'],'phase5-0');
$lateAccount=phase5Api('/api/users','POST',['organization'=>$organizationIds[0],'username'=>'fase5-late','password'=>'Cuenta posterior segura','type'=>2,'name'=>'Elena posterior','person'=>$phase5People[4]])['id'];phase5Api('/api/users/'.$lateAccount.'/accesses','POST',['process'=>$phase5ElectionUuid,'type'=>2]);$phase3Tokens['phase5-late']=login('phase5-late','fase5-late','Cuenta posterior segura');verify(count(phase5Api('conversaciones/'.$automaticGroup.'/messages','GET',null,'phase5-late')['rows'])===0,'Cuenta creada posteriormente entra sin historial antiguo.');phase5Api('conversaciones/'.$automaticGroup.'/send','POST',['text'=>'Después de incorporar cuenta'],'phase5-0');verify(count(phase5Api('conversaciones/'.$automaticGroup.'/messages','GET',null,'phase5-late')['rows'])===1,'Cuenta posterior recibe mensajes nuevos.');
phase3Grant($phase5Accounts[1],'mensajes.ver',$phase5ElectionUuid,'eleccion',0);phase5Api('conversaciones/'.$automaticGroup,'GET',null,'phase5-1',403);verify(count(phase5Api('conversaciones/'.$automaticGroup.'/members')['rows'])===2,'Revocación retira membresía calculada.');phase3Grant($phase5Accounts[1],'mensajes.ver',$phase5ElectionUuid,'eleccion',1);verify(count(phase5Api('conversaciones/'.$automaticGroup.'/messages','GET',null,'phase5-1')['rows'])===0,'Reingreso por permiso no hereda mensajes de la membresía anterior.');
$opMembers[2]=phase5Api('/api/structures/'.$opStructure.'/members','POST',['person'=>$phase5People[2],'levels'=>[$phase5ElectionUuid=>$opLevels[1]],'participations'=>[$phase5ElectionUuid]])['id'];
$teamGroup=phase5Api('conversaciones','POST',['type'=>'ESTRUCTURA','title'=>'Equipo a cargo de Ana','structure'=>$opStructure,'structure_mode'=>'equipo','root'=>$opMembers[0]])['uuid'];phase5Api('conversaciones/'.$teamGroup.'/send','POST',['text'=>'Antes de traslado de equipo'],'phase5-0');
$movement=phase5Api('/api/structures/'.$opStructure.'/members/'.$opMembers[1].'/transfers','POST',['mode'=>'equipo','destination'=>$opMembers[2],'reason'=>'Cambio de responsabilidad']);if ($movement['state']==='pendiente') phase5Api('/api/structures/'.$opStructure.'/transfers/'.$movement['id'],'PUT',['approved'=>1,'reason'=>'Cambio autorizado']);phase5Api('conversaciones/'.$teamGroup,'GET',null,'phase5-1',404);phase5Api('conversaciones/'.$teamGroup.'/send','POST',['text'=>'Durante ausencia del equipo'],'phase5-0');
$movement=phase5Api('/api/structures/'.$opStructure.'/members/'.$opMembers[1].'/transfers','POST',['mode'=>'equipo','destination'=>$opMembers[0],'reason'=>'Restituir coordinación']);if ($movement['state']==='pendiente') phase5Api('/api/structures/'.$opStructure.'/transfers/'.$movement['id'],'PUT',['approved'=>1,'reason'=>'Cambio autorizado']);verify(phase5Api('conversaciones/'.$teamGroup.'/messages','GET',null,'phase5-1')['rows']===[],'Transferencia y regreso actualizan membresía y punto de visibilidad.');
$teamGoal=phase5Api('metas','POST',['title'=>'Interacciones del equipo','origin'=>'automatica','mode'=>'equipo','responsible'=>$phase5People[0],'quantity'=>100,'start'=>date('Y-m-d'),'end'=>date('Y-m-d',strtotime('+1 month')),'indicator'=>'interacciones_realizadas'])['uuid'];verify(phase5Api('metas/'.$teamGoal)['progress']===3,'Meta de equipo calcula registros de sus integrantes sin duplicar interacción multielección.');
phase5Api('message-policy','PUT',['policy'=>'coordinacion']);phase5Api('conversaciones','POST',['type'=>'DIRECTA','recipient'=>$phase5Accounts[2]],'phase5-1',403);phase5Api('message-policy','PUT',['policy'=>'todos']);
phase5Api('outgoing','POST',['person'=>$phase5People[4],'channel'=>'email','content'=>['title'=>'Operativo','summary'=>'Aviso autorizado'],'idempotency'=>'sin-consentimiento'],'admin',422);
phase5Api('/api/users/'.$phase5Accounts[2].'/permissions','PUT',['permission'=>'mensajes.administracion_global','election'=>$phase5ElectionUuid,'scope'=>'propio','value'=>1]);phase5Api('conversaciones/'.$phase5Conversation,'GET',null,'phase5-2',404);
// Respuestas históricas con varias filas por pregunta se conservan también al corregir.
$legacySurvey=phase5Api('encuestas','POST',['title'=>'Opciones históricas','questions'=>[['key'=>'legacy_multi','title'=>'Opciones antiguas','type'=>'SELECCION_MULTIPLE','options'=>['Primera','Segunda']]]])['uuid'];phase5Api('encuestas/'.$legacySurvey.'/publish','POST',[]);
$surveyRow=$phase5Repository->one('SELECT id FROM encuestas WHERE uuid=?',[Values::binary($legacySurvey)]);$questionRow=$phase5Repository->one('SELECT id FROM encuestas_preguntas WHERE encuesta=?',[$surveyRow['id']]);$oldOptions=$phase5Repository->rows('SELECT id FROM encuestas_opciones WHERE pregunta=? ORDER BY id',[$questionRow['id']]);$phase5Repository->execute('UPDATE encuestas_opciones SET valor=NULL WHERE pregunta=?',[$questionRow['id']]);
$personNumber=(int) $phase5Repository->one('SELECT id FROM personas WHERE uuid=?',[Values::binary($phase5People[0])])['id'];$ppNumber=(int) $phase5Repository->one('SELECT id FROM personas_procesos WHERE persona=? AND proceso=?',[$personNumber,$phase5Process])['id'];$legacyResponse=Values::uuid();
$appNumber=$phase5Repository->insert("INSERT INTO encuestas_aplicaciones (uuid,encuesta,persona_proceso,aplicado_por,persona_encuestada,capturado_por,modalidad,estado,f_aplicacion,enviada_en) VALUES (?,?,?,?,?,1,'historica','enviada',NOW(),NOW())",[Values::binary($legacyResponse),$surveyRow['id'],$ppNumber,1,$personNumber]);
foreach ($oldOptions as $option) $phase5Repository->execute('INSERT INTO encuestas_respuestas (aplicacion,pregunta,opcion) VALUES (?,?,?)',[$appNumber,$questionRow['id'],$option['id']]);$oldAnswers=array_map(fn($option)=>(string) $option['id'],$oldOptions);
verify(phase5Api('encuestas/'.$legacySurvey.'/responses/'.$legacyResponse)['answers']['legacy_multi']===$oldAnswers,'Adaptador conserva las dos selecciones históricas originales.');verify(phase5Api('encuestas/'.$legacySurvey.'/results')['periods']===[],'Los agregados reservan las opciones históricas de una sola captura.');
phase5Api('encuestas/'.$legacySurvey.'/responses/'.$legacyResponse,'PUT',['answers'=>['legacy_multi'=>[$oldAnswers[0]]],'reason'=>'Corrección de historia']);$correction=$phase5Repository->one('SELECT antes FROM encuestas_correcciones WHERE aplicacion=?',[$appNumber]);verify(json_decode($correction['antes'],true)['legacy_multi']===$oldAnswers,'Antes de corregir queda la selección histórica completa en el historial privado.');
for ($n=0;$n<26;$n++) phase5Api('interacciones','POST',['person'=>$phase5People[0],'type'=>'VISITA','result'=>'Actividad cronológica '.$n]);$timeline=phase5Api('/api/persons/'.$phase5People[0].'/activity?limit=25');verify(count($timeline['rows'])===25 && $timeline['pagination']['has_more'],'Ficha cronológica aplica límite y sentinel con actividad mayor a una página.');$timelineNext=phase5Api('/api/persons/'.$phase5People[0].'/activity?limit=25&offset=25');verify(!array_intersect(array_column($timeline['rows'],'referencia'),array_column($timelineNext['rows'],'referencia')),'Páginas cronológicas no duplican referencias.');
$legacyAccount=phase5Api('/api/users','POST',['organization'=>$organizationIds[0],'username'=>'fase5-historico','password'=>'Histórico seguro','type'=>2,'name'=>'Asignado sin persona'])['id'];phase5Api('/api/users/'.$legacyAccount.'/accesses','POST',['process'=>$phase5ElectionUuid,'type'=>2]);foreach(['tareas.ver','tareas.completar'] as $permission)phase3Grant($legacyAccount,$permission,$phase5ElectionUuid,'propio');$phase3Tokens['phase5-historico']=login('phase5-historico','fase5-historico','Histórico seguro');
$historicalTask=phase5Api('tareas','POST',['title'=>'Asignación histórica sin persona','assignees'=>[$phase5People[0]]])['uuid'];$historicalTaskId=(int) $phase5Repository->one('SELECT id FROM tareas WHERE uuid=?',[Values::binary($historicalTask)])['id'];$historicalActorId=(int) $phase5Repository->one('SELECT id FROM usuarios WHERE uuid=?',[Values::binary($legacyAccount)])['id'];$phase5Repository->execute('UPDATE tareas_asignaciones SET persona=NULL,usuario_historico=? WHERE tarea=?',[$historicalActorId,$historicalTaskId]);
$historicalItem=phase5Api('tareas/'.$historicalTask.'/items','GET',null,'phase5-historico')['rows'][0]['uuid'];phase5Api('tareas/'.$historicalTask.'/state','POST',['item'=>$historicalItem,'state'=>'completada'],'phase5-historico');verify(phase5Api('tareas/'.$historicalTask)['estado']==='completada','Asignado histórico sin persona conserva acceso propio sin inventar identidad.');
$externalContact=phase5Api('/api/persons','POST',['organization'=>$organizationIds[0],'name'=>'Contacto operativo sin cuenta'])['id'];$contactId=(int) $phase5Repository->one('SELECT id FROM personas WHERE uuid=?',[Values::binary($externalContact)])['id'];$phase5Repository->execute("INSERT INTO canales_contacto (persona,tipo,valor,verificado,permite_contacto,f_consentimiento) SELECT ?,id,'operativo@example.test',1,1,NOW() FROM canales_contacto_tipos WHERE codigo='EMAIL'",[$contactId]);phase5Api('/api/notification-config','PUT',['email'=>1,'whatsapp'=>0]);$conversationsBefore=(int) $phase5Repository->one('SELECT COUNT(*) n FROM conversaciones')['n'];
$queuedContact=phase5Api('outgoing','POST',['person'=>$externalContact,'channel'=>'email','content'=>['title'=>'Coordinación operativa','summary'=>'Aviso autorizado'],'idempotency'=>'contacto-autorizado'],'admin',202)['id'];verify($phase5Repository->one('SELECT estado FROM notificaciones_envios WHERE id=?',[$queuedContact])['estado']==='pendiente','Contacto sin cuenta con consentimiento se encola sin esperar proveedor.');verify((int) $phase5Repository->one('SELECT COUNT(*) n FROM conversaciones')['n']===$conversationsBefore && $phase5Repository->one('SELECT id FROM usuarios WHERE persona=?',[$contactId])===null,'Comunicación externa no crea cuenta ni conversación ficticia.');$phase5Repository->execute('UPDATE canales_contacto SET permite_contacto=0 WHERE persona=?',[$contactId]);phase5Api('outgoing','POST',['person'=>$externalContact,'channel'=>'email','content'=>['title'=>'Operativo','summary'=>'Revocado'],'idempotency'=>'contacto-revocado'],'admin',422);
echo 'Fase 5 ampliada: '.($checks-$coverageStart)." comprobaciones correctas.\n";
