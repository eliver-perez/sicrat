<?php
// Catálogo oficial intacto y equivalencia operativa El Carmen; esquema local desechable.
$reviewBinary=random_bytes(16);
$reviewProcess=$db->insert("INSERT INTO procesos_electorales(uuid,organizacion,proceso,tipo,caracter,registro,f_registro)
    VALUES(?,1,'QA revisión 3156',1,1,1,NOW())",[$reviewBinary]);
$reviewProcessUuid=App\Services\Common\Values::uuidText($reviewBinary);
$originalPhysical=$alignedPhysical=[];
foreach ($db->rows('SELECT id,municipio,distrito_local,distrito_federal,seccion FROM secciones_electorales WHERE estado=1') as $physical) {
    $official=$db->one("SELECT m.municipio,CAST(l.clave_destino AS UNSIGNED) local_id,CAST(f.clave_destino AS UNSIGNED) federal_id
        FROM geo_territorial_areas s JOIN geo_territorial_relaciones r ON r.origen=s.id AND r.tipo_destino='municipio_electoral'
        JOIN geo_territorial_areas m ON m.id=r.destino
        JOIN geo_territorial_relaciones l ON l.origen=s.id AND l.tipo_destino='distrito_local'
        JOIN geo_territorial_relaciones f ON f.origen=s.id AND f.tipo_destino='distrito_federal'
        WHERE s.version=? AND s.tipo='seccion' AND CAST(s.clave AS UNSIGNED)=?",[$versionRow['id'],$physical['seccion']]);
    if (!$official || !$official['municipio']) continue;
    $originalPhysical[$physical['id']]=[$physical['municipio'],$physical['distrito_local'],$physical['distrito_federal']];
    $alignedPhysical[$physical['id']]=[$official['municipio'],$official['local_id'],$official['federal_id']];
    $db->execute('UPDATE secciones_electorales SET municipio=?,distrito_local=?,distrito_federal=? WHERE id=?',[...$alignedPhysical[$physical['id']],$physical['id']]);
}
verify(request('admin','POST','/api/auth/election',['process'=>$reviewProcessUuid],$adminToken)['status']===200,'Elección vacía para revisar 3156.');
$table=$baseOfficial+['all'=>true,'table'=>true];
$plan=$call($table);
verify($plan['summary']['catalog']===3156 && $plan['summary']['new']===3132 && $plan['summary']['conflicts']===24,'Escenario real: 3156 oficiales, 3132 nuevas y 24 en revisión.');
verify(count($plan['rows'])===10 && !isset($plan['numbers'],$plan['issues']),'Sólo se transmite la página actual, sin listados masivos.');
$page=$call($table+['limit'=>25,'offset'=>25,'status'=>'new']);
verify(count($page['rows'])===25 && $page['summary']===$plan['summary'] && $page['preview']===$plan['preview'],'Paginación conserva resumen y firma.');
$search=$call($table+['search'=>'3061']);
verify(count($search['rows'])===1 && $search['rows'][0]['code']==='3061','Búsqueda por sección.');
verify($call($table+['search'=>'Carmen'])['pagination']['total']===24,'Búsqueda municipal.');
verify($call($table+['search'=>'13','status'=>'review'])['pagination']['total']===24,'Búsqueda por distrito con categoría.');
$call($table+['limit'=>1000],422);
$carmen=$db->one("SELECT id FROM municipios WHERE estado=1 AND municipio='El Carmen'");
$officialRelations=$db->rows('SELECT * FROM geo_territorial_relaciones WHERE version=? ORDER BY origen,tipo,tipo_destino,clave_destino',[$versionRow['id']]);
$diagnosis=[];
foreach ([219,2437,...range(3061,3082)] as $number) {
    $review=$call(array_replace($table,['action'=>'review','section'=>$number]));
    verify($review['official']['municipality_code']==='010' && $review['official']['municipality_name']==='CARMEN' &&
        $review['official']['local']==='04' && $review['official']['federal']==='13' &&
        $review['section']['causes']===['municipality_missing'] && count($review['candidates'])===1 &&
        $review['candidates'][0]['id']===(int)$carmen['id'],'Diagnóstico individual verificable '.str_pad((string)$number,4,'0',STR_PAD_LEFT));
    $diagnosis[]=$review;
}
file_put_contents($temporaryDirectory.'/diagnostico-24.json',json_encode($diagnosis,JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE));
$confirmed=$call(array_replace($table,['action'=>'confirm','preview'=>$plan['preview']]));
verify($confirmed['outcome']===['added'=>3132,'existing'=>0,'omitted'=>24,'review'=>24,'provisional'=>0,'discarded'=>0,'pending_completion'=>0] && $count($reviewProcess)===3132,'Confirmación excluye las 24 pendientes.');
verify($call(array_replace($table,['action'=>'confirm','preview'=>$plan['preview']]))['outcome']['added']===0,'Confirmación repetida no duplica.');
$resolve=static fn($review,$group=false)=>array_replace($table,['action'=>'resolve','section'=>$review['section']['section'],
    'review_token'=>$review['token'],'candidate'=>$review['candidates'][0]['id'],'justification'=>'Catálogo municipal verificado: Carmen / El Carmen en Nuevo León.',
    'group'=>$group,'acknowledged'=>true,'expected_count'=>$group ? $review['candidates'][0]['group_count'] : 1]);
$individual=$call(array_replace($table,['action'=>'review','section'=>219]));
$call(array_replace($resolve($individual),['acknowledged'=>false]),422);
$call(array_replace($resolve($individual),['candidate'=>999999]),422);
$call(array_replace($resolve($individual),['municipality'=>$cityA,'local'=>4,'federal'=>13]),422);
$call(array_replace($resolve($individual),['municipality'=>(int)$carmen['id'],'local'=>5,'federal'=>13]),422);
$call(array_replace($resolve($individual),['municipality'=>0,'local'=>4,'federal'=>13]),422);
$call(array_replace($resolve($individual),['justification'=>'sin prueba']),422);
verify($call($resolve($individual))['resolved']===1,'Equivalencia individual controlada.');
$call($resolve($individual),409);
$after=$call($table+['status'=>'review','offset'=>20]);
verify($after['summary']['new']===1 && $after['summary']['conflicts']===23 && $after['pagination']['offset']===20,'Recalcula categorías y conserva página.');
$conflictId=$db->insert('INSERT INTO secciones_electorales(uuid,estado,municipio,seccion,distrito_local,distrito_federal,registro,f_registro) VALUES(?,1,1,3062,4,13,1,NOW())',[random_bytes(16)]);
$group=$call(array_replace($table,['action'=>'review','section'=>2437]));
verify($group['candidates'][0]['group_count']===22,'Agrupación excluye la sección con conflicto físico adicional.');
$reviewCsv=$temporaryDirectory.'/revision-conflictos.csv';
file_put_contents($reviewCsv,"section,local\n2437,04\n3061,04\n3061,05\n");
$reviewFile=$call(array_replace($table,['action'=>'review','section'=>2437,'method'=>'file','mapping'=>['section'=>0,'local'=>1]]),200,$reviewCsv);
verify($reviewFile['candidates'][0]['group_count']===1,'El grupo también excluye conflictos adicionales en otra fila del mismo archivo.');
$call(array_replace($resolve($group,true),['expected_count'=>23]),409);
// Dos filas nominales exigen selección explícita, nunca MIN(id).
$duplicateCity=$db->insert("INSERT INTO municipios(estado,municipio) VALUES(1,'Carmen')",[]);
$ambiguous=$call(array_replace($table,['action'=>'review','section'=>2437]));
verify(count($ambiguous['candidates'])===2,'Múltiples candidatos se muestran para selección explícita.');
$call(array_replace($resolve($ambiguous,true),['candidate'=>null]),422);
$call($resolve($group,true),409);
$db->execute('DELETE FROM municipios WHERE id=?',[$duplicateCity]);
$group=$call(array_replace($table,['action'=>'review','section'=>2437]));
verify($call($resolve($group,true))['resolved']===22,'Resolución grupal sólo de la misma edición, relación y causa.');
verify($call($table)['summary']['conflicts']===1,'El conflicto adicional permanece en revisión.');
$db->execute('DELETE FROM secciones_electorales WHERE id=?',[$conflictId]);
verify($call($table)['summary']['conflicts']===0,'Al retirar el conflicto físico, la equivalencia compartida se hereda sin escribir otras 24 filas.');
$ready=$call($table);
verify($ready['summary']['new']===24 && $ready['summary']['conflicts']===0,'Las 24 equivalencias quedan listas sin alterar el INE.');
$confirmation=array_replace($table,['action'=>'confirm','preview'=>$ready['preview']]);
verify($call($confirmation)['outcome']['added']===24 && $call($confirmation)['outcome']['added']===0 && $count($reviewProcess)===3156,'Alta final e idempotencia después de resolver.');
verify($db->rows('SELECT * FROM geo_territorial_relaciones WHERE version=? ORDER BY origen,tipo,tipo_destino,clave_destino',[$versionRow['id']])===$officialRelations,'Relaciones oficiales intactas.');
$audit=$db->rows("SELECT usuario,fecha_utc,datos_anteriores,datos_nuevos,informacion FROM auditoria WHERE accion='equivalencia_secciones' AND proceso=? AND organizacion=1",[$reviewProcess]);
verify(count($audit)===2 && $audit[0]['usuario'] && $audit[0]['fecha_utc'] && str_contains($audit[0]['informacion'],'justification') && array_key_exists('datos_anteriores',$audit[0]) && $audit[0]['datos_nuevos'],'Auditoría con actor, fecha, antes, después y evidencia.');
verify((int)$db->one('SELECT COUNT(*) n FROM geo_secciones_resoluciones WHERE version=?',[$versionRow['id']])['n']===2,'Una resolución individual y una compartida, sin 24 actualizaciones redundantes.');
// Ensayo exacto de 24 y rollback completo si falla la auditoría.
$exactBinary=random_bytes(16);
$exactProcess=$db->insert("INSERT INTO procesos_electorales(uuid,organizacion,proceso,tipo,caracter,registro,f_registro) VALUES(?,1,'QA grupo exacto 24',1,1,1,NOW())",[$exactBinary]);
$exactUuid=App\Services\Common\Values::uuidText($exactBinary);
$db->execute('DELETE FROM geo_secciones_resoluciones WHERE version=?',[$versionRow['id']]);
verify(request('admin','POST','/api/auth/election',['process'=>$exactUuid],$adminToken)['status']===200,'Elección para grupo exacto de 24.');
$exact=$call(array_replace($table,['action'=>'review','section'=>219]));
verify($exact['candidates'][0]['group_count']===24,'Vista previa identifica exactamente las 24 relaciones compatibles de El Carmen.');
$exactPayload=$resolve($exact,true);
$proposal=$call(array_replace($exactPayload,['action'=>'resolution-preview']));
verify($proposal['count']===24 && count($proposal['sections'])===24,'Vista previa servidor enumera las 24 afectadas antes del guardado.');
$db->execute("CREATE TRIGGER qa_reject_equivalence BEFORE INSERT ON auditoria FOR EACH ROW BEGIN IF NEW.accion='equivalencia_secciones' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='QA rollback'; END IF; END");
$call($exactPayload,500);
verify((int)$db->one('SELECT COUNT(*) n FROM geo_secciones_resoluciones WHERE version=?',[$versionRow['id']])['n']===0,'Un fallo al auditar revierte toda la resolución grupal.');
$db->execute('DROP TRIGGER qa_reject_equivalence');
verify($call($exactPayload)['resolved']===24,'Resolución real del grupo completo de 24 en una transacción.');
verify((int)$db->one('SELECT COUNT(*) n FROM geo_secciones_resoluciones WHERE version=?',[$versionRow['id']])['n']===1 &&
    $call($table)['summary']['conflicts']===0,'Las 24 salen de revisión con una sola equivalencia persistente.');
file_put_contents($temporaryDirectory.'/evidencia-resolucion.json',json_encode([
    'edition'=>$officialVersion,'before'=>$plan['summary'],'after'=>$call($table)['summary'],
    'shared_resolution'=>$db->one('SELECT version,alcance,municipio,distrito_local,distrito_federal,usuario,fecha_utc,justificacion FROM geo_secciones_resoluciones WHERE version=?',[$versionRow['id']]),
    'enabled_in_confirmed_election'=>$count($reviewProcess),'official_relations_unchanged'=>$db->rows('SELECT * FROM geo_territorial_relaciones WHERE version=? ORDER BY origen,tipo,tipo_destino,clave_destino',[$versionRow['id']])===$officialRelations,
    'audit'=>$db->rows("SELECT usuario,fecha_utc,datos_anteriores,datos_nuevos,informacion FROM auditoria WHERE proceso=? AND accion='equivalencia_secciones'",[$exactProcess])
],JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR));
foreach ($originalPhysical as $id=>$data) $db->execute('UPDATE secciones_electorales SET municipio=?,distrito_local=?,distrito_federal=? WHERE id=?',[...$data,$id]);
verify(request('admin','POST','/api/auth/election',['process'=>$processIds[0]],$adminToken)['status']===200,'Restaurar elección A.');
