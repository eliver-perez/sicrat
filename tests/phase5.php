<?php

// Sólo se incluye desde integration.php --phase5 sobre su base y servidor desechables.
$phase5Start=$checks;
function phase5Api(string $entity,string $method = 'GET',?array $data = null,string $client = 'admin',int $status = 200): array {
	$response=phase3Api(str_starts_with($entity,'/api/') ? $entity : '/api/operations/'.$entity,$method,$data,$client);
	verify($response['status']===$status || ($status===200 && $response['status']===201),$method.' '.$entity.' esperaba '.$status.': '.$response['body']);
	return $response['json']['data'] ?? [];
}
$phase5Repository=new App\Repositories\CommonRepository($connection);
$phase5Actor=new App\Services\Common\ActorContext($phase5Repository);
$phase5Election=phase5Api('/api/organizations/'.$organizationIds[0].'/electoral-process','POST',['process'=>'Operación Fase 5','type'=>1,'character'=>1]);
$phase5ElectionUuid=$phase5Election['id'];
$phase5Process=(int) $phase5Repository->one('SELECT id FROM procesos_electorales WHERE uuid=?',[App\Services\Common\Values::binary($phase5ElectionUuid)])['id'];
phase5Api('/api/auth/election','POST',['process'=>$phase5ElectionUuid]);
$phase5Modules=['interacciones','encuestas','tareas_metas','eventos','peticiones_incidencias','transporte','mensajeria','estructura'];
foreach ($phase5Modules as $module) phase5Api('/api/organizations/'.$organizationIds[0].'/modules/'.$module,'PUT',['authorized'=>1,'selected'=>1]);
$phase5People=[]; $phase5Accounts=[];
foreach (['Ana','Bruno','Celia','Diego','Elena'] as $index=>$name) {
	$person=phase5Api('/api/persons','POST',['organization'=>$organizationIds[0],'name'=>$name.' Operación']);
	$phase5People[]=$person['id']; phase5Api('/api/persons/'.$person['id'].'/participations','POST',['processes'=>[$phase5ElectionUuid,$processIds[0]]]);
	if ($index<4) {
		$account=phase5Api('/api/users','POST',['organization'=>$organizationIds[0],'username'=>'fase5-'.$index,'password'=>'Fase5 prueba segura','type'=>2,'name'=>$name.' Operación','person'=>$person['id']]);
		$phase5Accounts[]=$account['id']; phase5Api('/api/users/'.$account['id'].'/accesses','POST',['process'=>$phase5ElectionUuid,'type'=>2]);
		$phase3Tokens['phase5-'.$index]=login('phase5-'.$index,'fase5-'.$index,'Fase5 prueba segura');
	}
}
verify(phase5Api('transporte/'.$phase5People[4])['necesidad']==='no_definido','Participación nueva inicia transporte no definido, sin valores nulos.');
$phase5Task=phase5Api('tareas','POST',['title'=>'Seguimiento individual','assignees'=>[$phase5People[0],$phase5People[1],$phase5People[4]],'validation'=>0])['uuid'];
$taskDetail=phase5Api('tareas/'.$phase5Task); verify($taskDetail['progress']['total']===3 && $taskDetail['progress']['completed']===0,'Tres asignaciones conservan estados independientes, incluida persona sin cuenta.');
$phase5TaskItem=$taskDetail['items']['rows'][0]['uuid'];
$interaction=phase5Api('interacciones','POST',['person'=>$phase5People[0],'type'=>'LLAMADA','result'=>'Intento sin contacto','task'=>$phase5Task,'processes'=>[$phase5Process,1]])['uuid'];
verify(phase5Api('tareas/'.$phase5Task)['progress']['completed']===0,'Intento sin contacto no completa tarea automáticamente.');
verify(count(phase5Api('interacciones/'.$interaction)['processes'])===2,'Una interacción se comparte entre dos elecciones.');
phase5Api('interacciones','POST',['person'=>$phase5People[0],'type'=>'VISITA','result'=>'Visita realizada','task'=>$phase5Task,'task_item'=>$phase5TaskItem,'complete_task'=>1]);
verify(phase5Api('tareas/'.$phase5Task)['progress']['completed']===1,'Cierre de asignación expresamente opcional.');
phase5Api('interacciones','POST',['person'=>$phase5People[1],'type'=>'OTRO','result'=>'Registro independiente']);
$collaborative=phase5Api('tareas','POST',['title'=>'Actividad colaborativa','mode'=>'colaborativa','subtasks'=>[['title'=>'Preparar lugar','person'=>$phase5People[0]],['title'=>'Revisar material','person'=>$phase5People[1]]]])['uuid'];
$collaborativeDetail=phase5Api('tareas/'.$collaborative); verify($collaborativeDetail['progress']['total']===2,'Progreso colaborativo se calcula por subtareas.');
$validatedTask=phase5Api('tareas','POST',['title'=>'Tarea para validar','assignees'=>[$phase5People[0]],'validation'=>1])['uuid'];
$validatedItem=phase5Api('tareas/'.$validatedTask)['items']['rows'][0]['uuid'];
$validation=phase5Api('tareas/'.$validatedTask.'/state','POST',['item'=>$validatedItem,'state'=>'completada'],'phase5-0');
verify($validation['state']==='validacion' && phase5Api('tareas/'.$validatedTask)['progress']['completed']===0,'Pendiente de validación no cuenta completada.');
phase5Api('/api/approvals/'.$validation['approval'],'PUT',['approved'=>1,'reason'=>'Evidencia revisada']);
verify(phase5Api('tareas/'.$validatedTask)['progress']['completed']===1,'Aprobación común aplica cierre de la asignación.');
$questions=[['key'=>'texto','title'=>'Detalle operativo','type'=>'TEXTO','required'=>1],['key'=>'opcion','title'=>'Actividad','type'=>'SELECCION_UNICA','required'=>1,'options'=>[['label'=>'Reunión','value'=>'reunion'],['label'=>'Capacitación','value'=>'capacitacion']]],['key'=>'condicional','title'=>'Observación de reunión','type'=>'TEXTO_LARGO','config'=>['when'=>['question'=>'opcion','equals'=>'reunion']]],['key'=>'si','title'=>'Recibió información','type'=>'SI_NO'],['key'=>'numero','title'=>'Cantidad','type'=>'NUMERO','config'=>['min'=>0,'max'=>100]],['key'=>'multiple','title'=>'Materiales','type'=>'SELECCION_MULTIPLE','options'=>['Lista','Guía']],['key'=>'escala','title'=>'Claridad','type'=>'ESCALA','config'=>['min'=>1,'max'=>5]],['key'=>'fecha','title'=>'Día de actividad','type'=>'FECHA']];
$phase5Survey=phase5Api('encuestas','POST',['title'=>'Encuesta operativa','questions'=>$questions])['uuid'];
verify(phase5Api('encuestas/'.$phase5Survey)['estado']==='borrador','Encuesta comienza en borrador.');
phase5Api('encuestas/'.$phase5Survey.'/publish','POST',[]);
$answers=['texto'=>'Datos de coordinación','opcion'=>'reunion','condicional'=>'Preparación','si'=>1,'numero'=>2,'multiple'=>['1','2'],'escala'=>4,'fecha'=>date('Y-m-d')];
$response=phase5Api('encuestas/'.$phase5Survey.'/answer','POST',['person'=>$phase5People[0],'mode'=>'autocaptura','answers'=>$answers],'phase5-0')['uuid'];
phase5Api('encuestas/'.$phase5Survey.'/answer','POST',['person'=>$phase5People[0],'answers'=>$answers],'phase5-1',409);
phase5Api('encuestas/'.$phase5Survey,'PUT',['questions'=>$questions], 'admin',409);
phase5Api('encuestas/'.$phase5Survey.'/responses/'.$response,'PUT',['answers'=>[...$answers,'texto'=>'Dato corregido'],'reason'=>'Corrección justificada']);
verify(phase5Api('encuestas/'.$phase5Survey.'/responses/'.$response)['revision']==2,'Corrección preserva revisión e historial.');
$newVersion=phase5Api('encuestas/'.$phase5Survey.'/version','POST',[])['uuid']; verify(phase5Api('encuestas/'.$newVersion)['numero_version']==2,'Nueva versión conserva la anterior.');
$results=phase5Api('encuestas/'.$phase5Survey.'/results'); verify($results['responses']===0 && !$results['released'],'Una sola respuesta queda reservada en resultados.');
$manualGoal=phase5Api('metas','POST',['title'=>'Meta manual','origin'=>'manual','mode'=>'general','quantity'=>100,'start'=>date('Y-m-d'),'end'=>date('Y-m-d',strtotime('+1 month')),'indicator'=>'Gestiones'])['uuid'];
$childGoal=phase5Api('metas','POST',['title'=>'Distribución Ana','origin'=>'manual','mode'=>'individual','responsible'=>$phase5People[0],'quantity'=>50,'start'=>date('Y-m-d'),'end'=>date('Y-m-d',strtotime('+1 month')),'indicator'=>'Gestiones','parent'=>$manualGoal])['uuid'];
phase5Api('metas/'.$childGoal.'/progress','POST',['progress'=>12,'reason'=>'Conteo manual verificado']);
verify(phase5Api('metas/'.$manualGoal)['progress']===12,'Meta padre suma distribuciones sin añadir otro avance propio.');
phase5Api('metas/'.$manualGoal.'/progress','POST',['progress'=>12,'reason'=>'Duplicado'],'admin',422);
$automaticGoal=phase5Api('metas','POST',['title'=>'Interacciones del periodo','origin'=>'automatica','mode'=>'general','quantity'=>10,'start'=>date('Y-m-d'),'end'=>date('Y-m-d',strtotime('+1 month')),'indicator'=>'interacciones_realizadas'])['uuid'];
verify(phase5Api('metas/'.$automaticGoal)['progress']===3,'Meta automática cuenta interacciones reales una vez.');
verify(array_column(phase5Api('metas?search=Interacciones')['rows'],'progress','uuid')[$automaticGoal]===3,'La lista y el detalle calculan el mismo avance automático.');
phase5Api('metas/'.$automaticGoal.'/progress','POST',['progress'=>9,'reason'=>'No autorizado'],'admin',422);
phase5Api('event-types','POST',['name'=>'Brigada de preparación']);
$eventType=phase5Api('event-types')['rows'][0]['uuid'];
$phase5Event=phase5Api('eventos','POST',['title'=>'Brigada operativa','type'=>$eventType,'start'=>date('Y-m-d').' 12:00:00','attendance'=>'individual','external'=>1,'qr'=>1,'responsibles'=>[$phase5People[0]]])['uuid'];
$participant=phase5Api('eventos/'.$phase5Event.'/attendance','POST',['person'=>$phase5People[0],'state'=>'asistio'])['uuid'];
phase5Api('eventos/'.$phase5Event.'/attendance','POST',['external_name'=>'Invitado operativo','state'=>'confirmado']);
$qr=phase5Api('/api/operations/eventos/'.$phase5Event.'/participants/'.$participant.'/qr'); verify(str_starts_with($qr['image'],'data:image/png;base64,'),'QR opcional real reutiliza biblioteca instalada.');
$aggregateEvent=phase5Api('eventos','POST',['title'=>'Caminata de preparación','type'=>$eventType,'start'=>date('Y-m-d').' 15:00:00','attendance'=>'agregado'])['uuid'];
phase5Api('eventos/'.$aggregateEvent.'/attendance','POST',['count'=>25]);
verify(phase5Api('eventos/'.$aggregateEvent)['cantidad_asistentes']==25,'Evento agregado no exige identidades.');
$noAttendance=phase5Api('eventos','POST',['title'=>'Actividad sin control','type'=>$eventType,'start'=>date('Y-m-d').' 16:00:00','attendance'=>'ninguno'])['uuid'];
phase5Api('eventos/'.$noAttendance.'/attendance','POST',['count'=>1],'admin',422);
$caseCategory=phase5Api('/api/operations/case-categories/peticiones','POST',['name'=>'Gestión'])['uuid'];
$phase5Petition=phase5Api('peticiones','POST',['person'=>$phase5People[0],'description'=>'Solicitud de material administrativo','category_id'=>$caseCategory,'responsible'=>$phase5People[1]])['uuid'];
$externalPetition=phase5Api('peticiones','POST',['external_name'=>'Solicitante externo','external_contact'=>'Contacto administrativo','description'=>'Solicitud externa'])['uuid'];
verify(phase5Api('peticiones/'.$externalPetition)['capturista_nombre']!==phase5Api('peticiones/'.$externalPetition)['solicitante_externo'],'Solicitante y capturista se distinguen.');
phase5Api('peticiones/'.$phase5Petition.'/reassign','POST',['responsible'=>$phase5People[2],'retained'=>['ver'=>1,'comentar'=>1],'reason'=>'Cambio operativo']);
phase5Api('peticiones/'.$phase5Petition.'/close','POST',['resolution'=>'Solicitud atendida']);
$incident=phase5Api('incidencias','POST',['description'=>'Incidencia durante preparación','event'=>$phase5Event,'person'=>$phase5People[0],'responsible'=>$phase5People[1],'validation'=>1],'phase5-0')['uuid'];
$incidentClosure=phase5Api('incidencias/'.$incident.'/close','POST',['resolution'=>'Revisión realizada'],'phase5-0');
phase5Api('/api/approvals/'.$incidentClosure['approval'],'PUT',['approved'=>0,'reason'=>'Completar evidencia']);
verify(phase5Api('incidencias/'.$incident)['estado']==='correccion','Rechazo devuelve incidencia para corrección.');
phase5Api('transporte/'.$phase5People[0],'PUT',['need'=>'requiere','coordinator'=>$phase5People[1],'provider'=>$phase5People[4],'notes'=>'Coordinación voluntaria']);
verify(phase5Api('transporte/'.$phase5People[0])['confirmado_en']===null,'Coordinación no confirma traslado.');
phase5Api('transporte/'.$phase5People[0].'/confirm','POST',['confirmed'=>1,'notes'=>'Confirmación voluntaria']);
$timedTransport=phase5Api('transporte/'.$phase5People[0]);
verify(str_ends_with($timedTransport['fecha_utc'] ?? '','Z') && str_ends_with($timedTransport['confirmado_utc'] ?? '','Z')
	&& $timedTransport['fecha_utc']<=$timedTransport['confirmado_utc'],'Coordinación y confirmación de transporte tienen instantes explícitos.');
$effectiveTransport = '2024-02-29 23:45:00';
phase5Api('transporte/'.$phase5People[0].'/confirm','POST',['confirmed'=>1,'date'=>$effectiveTransport,'notes'=>'Registro posterior al traslado']);
$transportDetail = phase5Api('transporte/'.$phase5People[0]);
$transportList = array_column(phase5Api('transporte')['rows'],null,'uuid')[$phase5People[0]];
$transportHistory = $phase5Repository->one("SELECT fecha_utc FROM operaciones_historial
	WHERE entidad='transporte' AND registro=? AND accion='confirmar_traslado' ORDER BY id DESC LIMIT 1",[$transportDetail['id']]);
$transportAudit = $phase5Repository->one("SELECT fecha_utc,datos_nuevos FROM auditoria
	WHERE entidad='transporte' AND entidad_id=? AND accion='confirmar_traslado' ORDER BY id DESC LIMIT 1",[$transportDetail['id']]);
verify($transportList['confirmado_utc']===$transportDetail['confirmado_utc']
	&& $transportDetail['confirmado_en']===$effectiveTransport
	&& App\Services\Operations\OperationalTime::iso($transportHistory['fecha_utc'])>$transportDetail['confirmado_utc']
	&& $transportHistory['fecha_utc']===$transportAudit['fecha_utc']
	&& json_decode($transportAudit['datos_nuevos'],true)['confirmado_utc']===$transportDetail['confirmado_utc'],
	'Transporte separa el instante efectivo del alta en listado, detalle, historial y auditoría.');
phase5Api('transporte/'.$phase5People[1],'PUT',['need'=>'propio']);
$transportSummary=phase5Api('transport-summary'); verify(!str_contains(json_encode($transportSummary),'penalizacion'),'Resumen no utiliza ausencia de confirmación como desempeño.');
require __DIR__.'/transport-map.php';
phase5Api('message-policy','PUT',['policy'=>'todos']);
$phase5Conversation=phase5Api('conversaciones','POST',['type'=>'DIRECTA','recipient'=>$phase5Accounts[1]],'phase5-0')['uuid'];
$message=phase5Api('conversaciones/'.$phase5Conversation.'/send','POST',['text'=>'Coordinación <script>literal</script>','idempotency'=>'mensaje-prueba-1'],'phase5-0');
verify(phase5Api('conversaciones/'.$phase5Conversation.'/send','POST',['text'=>'Coordinación <script>literal</script>','idempotency'=>'mensaje-prueba-1'],'phase5-0')['uuid']===$message['uuid'],'Envío idempotente no duplica mensaje.');
phase5Api('conversaciones/'.$phase5Conversation.'/read','POST',['messages'=>[$message['uuid']]],'phase5-1');
verify(phase5Api('/api/operations/conversaciones/'.$phase5Conversation.'/messages/'.$message['uuid'].'/receipts','GET',null,'phase5-0')['rows'][0]['leido_en']!==null,'Lectura por mensaje y destinatario.');
phase5Api('conversaciones/'.$phase5Conversation.'/mute','POST',['muted'=>1],'phase5-1');
$manualGroup=phase5Api('conversaciones','POST',['type'=>'GRUPO','title'=>'Grupo de coordinación','members'=>[$phase5Accounts[1]],'announcements'=>1],'phase5-0')['uuid'];
phase5Api('conversaciones/'.$manualGroup.'/send','POST',['text'=>'No autorizado'],'phase5-1',403);
phase5Api('conversaciones/'.$manualGroup.'/send','POST',['text'=>'Aviso administrativo'],'phase5-0');
phase5Api('conversaciones/'.$manualGroup.'/membership','POST',['members'=>[$phase5Accounts[0],$phase5Accounts[1],$phase5Accounts[2]],'announcements'=>0],'phase5-0');
verify(count(phase5Api('conversaciones/'.$manualGroup.'/messages','GET',null,'phase5-2')['rows'])===0,'Integrante nuevo no recibe historial anterior.');
phase5Api('conversaciones/'.$manualGroup.'/send','POST',['text'=>'Mensaje posterior'],'phase5-0');
verify(count(phase5Api('conversaciones/'.$manualGroup.'/messages','GET',null,'phase5-2')['rows'])===1,'Integrante nuevo recibe mensajes posteriores.');
$activity=phase5Api('/api/persons/'.$phase5People[0].'/activity'); verify(count($activity['rows'])>=5,'Ficha cronológica combina actividad autorizada paginada.');
$phase3Tokens['phase5-capture']=login('phase5-capture','captura-a',' legacy secret ');
phase5Api('tareas','GET',null,'phase5-capture',403);
verify(request('admin','POST','/api/operations/interacciones',['person'=>$phase5People[0],'result'=>'Sin CSRF'])['status']===403,'CSRF protege los módulos nuevos.');
require __DIR__.'/phase5-coverage.php';
file_put_contents($temporaryDirectory.'/phase5-fixtures.json',json_encode(['election'=>$phase5ElectionUuid,'organization'=>$organizationIds[0],'process'=>$phase5Process,'people'=>$phase5People,'accounts'=>$phase5Accounts,'task'=>$phase5Task,'survey'=>$phase5Survey,'event'=>$phase5Event,'petition'=>$phase5Petition,'conversation'=>$phase5Conversation,'transportSection'=>$transportPaddedSection,'structure'=>$opStructure,'rootMember'=>$opMembers[0]],JSON_PRETTY_PRINT));
echo 'Fase 5: '.($checks-$phase5Start)." comprobaciones adicionales correctas.\n";
