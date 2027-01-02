<?php
// Todos los datos y decisiones viven exclusivamente en la base generada por integration.php.
$decisionBinary=random_bytes(16);
$decisionProcess=$db->insert("INSERT INTO procesos_electorales(uuid,organizacion,proceso,tipo,caracter,registro,f_registro)
    VALUES(?,1,'QA provisional y descarte',1,1,1,NOW())",[$decisionBinary]);
$decisionUuid=App\Services\Common\Values::uuidText($decisionBinary);
$missingCity=$area('municipio_electoral','099','CARMEN');
$operation=App\Services\Common\Values::uuid();
foreach ([9106,9107] as $number) {
    $source=$area('seccion',str_pad((string)$number,4,'0',STR_PAD_LEFT),'Sección '.$number);
    foreach (['municipio_electoral'=>$missingCity,'distrito_local'=>$links['distrito_local']['01'],'distrito_federal'=>$links['distrito_federal']['03']] as $type=>$destination) {
        $target=$db->one('SELECT clave FROM geo_territorial_areas WHERE id=?',[$destination]);
        $db->execute("INSERT INTO geo_territorial_relaciones(version,origen,destino,tipo,tipo_destino,clave_destino,evidencia) VALUES(?,?,?,'pertenece',?,?,?)",
            [$version,$source,$destination,$type,$target['clave'],'https://example.test/official']);
    }
}
verify(request('admin','POST','/api/auth/election',['process'=>$decisionUuid],$adminToken)['status']===200,'Contexto nuevo para decisiones.');
$choiceBase=$base+['criteria'=>['city'=>['099']],'operation'=>$operation,'table'=>true];
$choose=static function($number,$decision,$extra=[]) use($call,$choiceBase) {
    $current=$call($choiceBase);
    return $call(array_replace($choiceBase,['action'=>'decision','section'=>$number,'decision'=>$decision,'acknowledged'=>true,
        'justification'=>'Revisión documentada de la operación de alta.','preview'=>$current['preview']],$extra));
};
$initial=$call($choiceBase);
verify(request('admin','POST','/api/sections/batch',$choiceBase)['status']===403,'Las decisiones y el alta conservan protección CSRF.');
verify($initial['summary']['conflicts']===2,'Dos secciones sin equivalencia municipal real.');
$call(array_replace($choiceBase,['action'=>'decision','section'=>9106,'decision'=>'discard','preview'=>$initial['preview']]),422);
$choose(9106,'discard');
$discarded=$call($choiceBase);
verify($discarded['summary']['discarded']===1 && $discarded['summary']['conflicts']===1,'Descarte persistente recalcula conteos.');
verify($call(array_replace($choiceBase,['operation'=>App\Services\Common\Values::uuid()]))['summary']['discarded']===0,'Descarte aislado de otra operación.');
verify($call(array_replace($choiceBase,['criteria'=>['local'=>['01']]]))['summary']['discarded']===0,'Descarte aislado de otra selección.');
$choose(9106,'revert');verify($call($choiceBase)['summary']['discarded']===0,'Reversión persistente.');
$choose(9106,'discard');$choose(9107,'provisional');
$staged=$call($choiceBase);
verify($staged['summary']['provisional']===1 && $staged['summary']['discarded']===1 && $staged['summary']['conflicts']===0,'Provisional y descartada son categorías diferentes.');
$confirmation=array_replace($choiceBase,['action'=>'confirm','preview'=>$staged['preview']]);
$outcome=$call($confirmation)['outcome'];
verify($outcome['provisional']===1 && $outcome['added']===0 && $outcome['discarded']===1,'Confirmación da de alta únicamente el provisional autorizado.');
verify($call($confirmation)['outcome']['provisional']===0,'Confirmación provisional idempotente.');
$physical=$db->one('SELECT * FROM secciones_electorales WHERE estado=1 AND seccion=9107');
verify($physical['municipio']===null && (int)$physical['distrito_local']===1 && (int)$physical['distrito_federal']===3,'Provisional sin municipio ficticio; conserva distritos oficiales verificables.');
$enrollment=$db->one('SELECT * FROM secciones_procesos WHERE proceso=? AND seccion=?',[$decisionProcess,$physical['id']]);
verify((int)$enrollment['provisional']===1 && (int)$enrollment['origen_version']===$version && $enrollment['origen_area'],'Persiste la edición y sección oficial de origen por elección.');
verify(!$db->one('SELECT id FROM secciones_electorales WHERE estado=1 AND seccion=9106'),'Descartada no crea sección física.');
$physicalUuid=App\Services\Common\Values::uuidText($physical['uuid']);
$detail=request('admin','GET','/api/sections/'.$physicalUuid);
verify($detail['status']===200 && $detail['json']['data']['completion']['edition']==='qa-masiva','Administración permite consultar y completar el provisional después de recargar.');
$completion=$detail['json']['data']['completion'];
$carmenId=$db->insert("INSERT INTO municipios(estado,municipio) VALUES(1,'El Carmen')",[]);
$completion=request('admin','GET','/api/sections/'.$physicalUuid)['json']['data']['completion'];
$save=['state'=>1,'section'=>9107,'municipality'=>$carmenId,'local_district'=>1,'federal_district'=>3,
    'justification'=>'Catálogo operativo municipal cotejado y confirmado.','completion_token'=>$completion['token']];
verify(request('admin','PUT','/api/sections/'.$physicalUuid,array_replace($save,['municipality'=>$cityA]),$adminToken)['status']===422,'Rechaza municipio de otra entidad al completar.');
verify(request('admin','PUT','/api/sections/'.$physicalUuid,array_replace($save,['local_district'=>2]),$adminToken)['status']===422,'Rechaza distrito incompatible al completar.');
verify(request('admin','PUT','/api/sections/'.$physicalUuid,array_replace($save,['completion_token'=>'obsolete']),$adminToken)['status']===409,'Completar exige revisión vigente.');
$completed=request('admin','PUT','/api/sections/'.$physicalUuid,$save,$adminToken);
verify($completed['status']===200 && !$completed['json']['data']['provisional'],'Formulario de administración guarda campos reales y completa el provisional.');
verify((int)$db->one('SELECT municipio FROM secciones_electorales WHERE id=?',[$physical['id']])['municipio']===$carmenId,'La corrección del municipio persiste en BD.');
verify(request('admin','PUT','/api/sections/'.$physicalUuid,['section'=>9108],$adminToken)['status']===422,'La identidad oficial se conserva incluso después de completar el provisional.');
verify((int)$db->one("SELECT COUNT(*) n FROM auditoria WHERE proceso=? AND accion IN ('decision_alta_seccion','alta_provisional','completar_provisional')",[$decisionProcess])["n"]===6,'Decisiones, alta provisional y corrección quedan auditadas.');

// Distrito ausente: conservar NULL también en el registro físico, sin fabricar equivalencias.
$missingFile=$temporaryDirectory.'/provisional-distrito.csv';file_put_contents($missingFile,"section\n0105\n");
$missingBase=array_replace($base,['method'=>'file','mapping'=>['section'=>0],'operation'=>App\Services\Common\Values::uuid()]);
$missingPlan=$call($missingBase,200,$missingFile);
$call(array_replace($missingBase,['action'=>'decision','section'=>105,'decision'=>'provisional','preview'=>$missingPlan['preview'],'acknowledged'=>true]),200,$missingFile);
$missingPlan=$call($missingBase,200,$missingFile);
$call(array_replace($missingBase,['action'=>'confirm','preview'=>$missingPlan['preview']]),200,$missingFile);
$missingPhysical=$db->one('SELECT * FROM secciones_electorales WHERE estado=1 AND seccion=105');
verify($missingPhysical['distrito_federal']===null && (int)$missingPhysical['municipio']===$cityB,'Distrito desconocido persiste como NULL y municipio conocido conserva su catálogo real.');
$db->execute('DELETE FROM secciones_procesos WHERE seccion=?',[$missingPhysical['id']]);
$db->execute('DELETE FROM secciones_electorales WHERE id=?',[$missingPhysical['id']]);

// Una sección oficial sin relaciones completas conserva toda su identificación y usa NULL en los tres campos.
$orphanArea=$area('seccion','9108','Sección 9108');
$orphanFile=$temporaryDirectory.'/provisional-sin-relaciones.csv';file_put_contents($orphanFile,"section\n9108\n");
$orphanBase=array_replace($missingBase,['operation'=>App\Services\Common\Values::uuid()]);
$orphanPlan=$call($orphanBase,200,$orphanFile);
$orphanReview=$call(array_replace($orphanBase,['action'=>'review','section'=>9108]),200,$orphanFile);
verify($orphanReview['official']['municipality_code']===null && $orphanReview['can_provisional'],'Diagnóstico sin relación municipal ni distritos permite provisional seguro.');
$call(array_replace($orphanBase,['action'=>'decision','section'=>9108,'decision'=>'provisional','preview'=>$orphanPlan['preview'],'acknowledged'=>true]),200,$orphanFile);
$orphanPlan=$call($orphanBase,200,$orphanFile);
$call(array_replace($orphanBase,['action'=>'confirm','preview'=>$orphanPlan['preview']]),200,$orphanFile);
$orphan=$db->one('SELECT * FROM secciones_electorales WHERE estado=1 AND seccion=9108');
verify($orphan['municipio']===null && $orphan['distrito_local']===null && $orphan['distrito_federal']===null,'Los tres campos operativos desconocidos se guardan como NULL.');
$orphanUuid=App\Services\Common\Values::uuidText($orphan['uuid']);
$orphanDetail=request('admin','GET','/api/sections/'.$orphanUuid)['json']['data'];
$orphanSaved=request('admin','PUT','/api/sections/'.$orphanUuid,['municipality'=>$carmenId,'local_district'=>1,'federal_district'=>3,
    'completion_token'=>$orphanDetail['completion']['token'],'justification'=>'Avance operativo documentado, aún faltan relaciones oficiales.'],$adminToken);
verify($orphanSaved['status']===200 && $orphanSaved['json']['data']['provisional'],'Completar datos operativos no verifica territorialmente una sección con relaciones oficiales ausentes.');
$db->execute('DELETE FROM secciones_procesos WHERE seccion=?',[$orphan['id']]);
$db->execute('DELETE FROM secciones_electorales WHERE id=?',[$orphan['id']]);

file_put_contents($temporaryDirectory.'/evidencia-provisional.json',json_encode([
    'before'=>['municipality'=>$physical['municipio'],'local'=>$physical['distrito_local'],'federal'=>$physical['distrito_federal']],
    'after'=>$db->one('SELECT s.seccion,s.municipio,s.distrito_local,s.distrito_federal,sp.provisional,sp.origen_area,sp.origen_version FROM secciones_electorales s JOIN secciones_procesos sp ON sp.seccion=s.id WHERE s.id=? AND sp.proceso=?',[$physical['id'],$decisionProcess]),
    'unknown_district'=>['federal'=>$missingPhysical['distrito_federal']],
    'audit'=>$db->rows("SELECT usuario,fecha_utc,accion,datos_anteriores,datos_nuevos,informacion FROM auditoria WHERE proceso=? AND accion IN ('decision_alta_seccion','alta_provisional','completar_provisional') ORDER BY id",[$decisionProcess])
],JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR));

// El diagnóstico también está disponible con permiso de consulta, sin permiso de alta.
$db->execute("INSERT INTO permisos_usuarios(uuid,permiso,usuario,organizacion,valor,alcance,proceso,f_actualizacion) VALUES(?,'secciones.ver',2,1,1,'eleccion',1,NOW())",[random_bytes(16)]);
verify(request('capture','POST','/api/auth/election',['process'=>$processIds[0]],$captureToken)['status']===200,'Consulta en elección autorizada.');
$readContext=request('capture','POST','/api/sections/batch',['action'=>'context'],$captureToken,asJson:true);
verify($readContext['status']===200 && !$readContext['json']['data']['can_create'],'Permiso de consulta permite abrir alta en modo de diagnóstico.');
$readReview=request('capture','POST','/api/sections/batch',array_replace($choiceBase,['action'=>'review','section'=>9106]),$captureToken,asJson:true);
verify($readReview['status']===200 && !$readReview['json']['data']['can_resolve'] && !$readReview['json']['data']['can_provisional'],'Consulta sin acciones de escritura.');
$readPlan=request('capture','POST','/api/sections/batch',$choiceBase,$captureToken,asJson:true);
verify($readPlan['status']===200,'Consulta permite filtrar y paginar la vista previa.');
foreach (['decision','confirm','resolve'] as $forbidden) verify(request('capture','POST','/api/sections/batch',array_replace($choiceBase,['action'=>$forbidden]),$captureToken,asJson:true)['status']===403,'Sólo consulta rechaza '.$forbidden.'.');
$db->execute("DELETE FROM permisos_usuarios WHERE usuario=2 AND permiso='secciones.ver' AND proceso=1");

// Un operador con permiso de alta puede decidir sin recibir acceso a las equivalencias compartidas.
$db->execute("INSERT INTO permisos_usuarios(uuid,permiso,usuario,organizacion,valor,alcance,proceso,f_actualizacion) VALUES(?,'secciones.administrar',2,1,1,'eleccion',1,NOW())",[random_bytes(16)]);
verify(request('capture','POST','/api/auth/election',['process'=>$processIds[0]],$captureToken)['status']===200,'Operador en elección autorizada.');
$operator=static function($payload,$expected=200) use($captureToken) {
    $response=request('capture','POST','/api/sections/batch',$payload,$captureToken,asJson:true);
    verify($response['status']===$expected,'Permisos operador: '.($payload['action'] ?? '').' '.substr($response['body'],0,180));
    return $response['json']['data'] ?? [];
};
$operatorBase=array_replace($choiceBase,['operation'=>App\Services\Common\Values::uuid()]);
$operatorReview=$operator(array_replace($operatorBase,['action'=>'review','section'=>9106]));
verify(!$operatorReview['can_resolve'] && $operatorReview['can_provisional'],'Operador ve diagnóstico y provisional, sin modificar equivalencias.');
$operator(array_replace($operatorBase,['action'=>'resolve','section'=>9106,'review_token'=>$operatorReview['token'],'municipality'=>$carmenId,'local'=>1,'federal'=>3]),403);
$operatorPlan=$operator($operatorBase);
$operator(array_replace($operatorBase,['action'=>'decision','section'=>9106,'decision'=>'provisional','preview'=>$operatorPlan['preview'],'acknowledged'=>true]));
$operatorPlan=$operator($operatorBase);
verify($operatorPlan['summary']['provisional']===1,'Operador prepara provisional sin permiso de catálogo compartido.');
$operator(array_replace($operatorBase,['action'=>'confirm','preview'=>$operatorPlan['preview']]));
$pendingSection=$db->one('SELECT * FROM secciones_electorales WHERE seccion=9106 AND estado=1');
$pendingUuid=App\Services\Common\Values::uuidText($pendingSection['uuid']);
$accountUuid=App\Services\Common\Values::uuidText($db->one('SELECT uuid FROM usuarios WHERE id=2')['uuid']);
verify(request('admin','POST','/api/auth/election',['process'=>$processIds[0]],$adminToken)['status']===200,'Volver al contexto para validar responsabilidades.');
$territory=request('admin','PUT','/api/users/'.$accountUuid.'/territories',['sections'=>[$pendingUuid],'election'=>$processIds[0]],$adminToken);
verify($territory['status']===422,'Un provisional no admite responsabilidad territorial, tampoco mediante una solicitud directa.');
$beforeOperator=$operator($operatorBase);
verify($beforeOperator['summary']['pending_completion']===1,'Provisional persiste al consultar nuevamente.');
verify(request('admin','POST','/api/auth/election',['process'=>$processIds[1]],$adminToken)['status']===200,'Consultar aislamiento en organización B.');
$catalog->setPolicy(2,null,['19'=>['INE'=>'qa-masiva']]);
$isolated=$call($operatorBase);
verify($isolated['summary']['pending_completion']===0 && $isolated['summary']['provisional']===0 && $isolated['summary']['discarded']===0,'Provisionales y decisiones no habilitan otra organización/elección.');
$catalog->setPolicy(2,null,[]);
$db->execute("DELETE FROM permisos_usuarios WHERE usuario=2 AND permiso='secciones.administrar' AND proceso=1");
verify(request('admin','POST','/api/auth/election',['process'=>$processIds[1]],$adminToken)['status']===200,'Restaurar contexto de pruebas.');

// Retirar sólo los fixtures físicos adicionales para conservar los ensayos oficiales preexistentes.
foreach ([$physical['id'],$pendingSection['id']] as $id) {
    $db->execute('DELETE FROM secciones_procesos WHERE seccion=?',[$id]);
    $db->execute('DELETE FROM secciones_electorales WHERE id=?',[$id]);
}
