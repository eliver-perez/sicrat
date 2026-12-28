<?php
// integration.php --structure-territorial usa exclusivamente una base desechable.
$territorialStart = $checks;
$election = phase3Ok('/api/organizations/'.$organizationIds[0].'/electoral-process','POST',
    ['process'=>'Elección territorial QA','type'=>1,'character'=>1,'status'=>1])['id'];
phase3Ok('/api/auth/election','POST',['process'=>$election]);
phase3Ok('/api/structure-config','PUT',['approval_required'=>0,'auto_promote'=>0]);
$allTypes = array_keys(App\Services\Structure\TerritorialCatalog::TYPES);
$rule = ['enabled'=>1,'multiple'=>1,'shared'=>1,'types'=>$allTypes];
$general = phase3Ok('/api/structure-levels','POST',['name'=>'Enlace configurable','order'=>1,'same_level'=>1,'can_recruit'=>1,'associated_role'=>8,'territorial'=>$rule])['id'];
$single = phase3Ok('/api/structure-levels','POST',['name'=>'Una sección','order'=>2,'same_level'=>1,
    'territorial'=>['enabled'=>1,'required'=>1,'types'=>['seccion']]])['id'];
$disabled = phase3Ok('/api/structure-levels','POST',['name'=>'Sin territorio','order'=>3])['id'];
$structure = phase3Ok('/api/structures','POST',['name'=>'Estructura territorial QA','elections'=>[$election]])['id'];
$base = '/api/structures/'.$structure;
$map = $base.'/territorial/';
$json = static function (string $path,string $method,array $data) use ($adminToken): array {
    $response = request('admin',$method,$path,$data,$adminToken,asJson:true);
    verify(in_array($response['status'],[200,201],true),$method.' '.$path.': '.$response['body']);
    return $response['json']['data'] ?? [];
};
$polygon = ['type'=>'Polygon','coordinates'=>[[[-100,25],[-99,25],[-99,26],[-100,26],[-100,25]]]];
$zone = $json($map.'zones','POST',['code'=>'QA-01','name'=>'Zona de prueba','geometry'=>$polygon]);
$catalog = new App\Repositories\CommonRepository($connection);
$catalog->execute("UPDATE estados SET estado='Aguascalientes' WHERE id=1");
(new App\Services\Territory\Catalog($catalog))->setPolicy(1,null,['01'=>[]]);
$geoId = $catalog->insert("INSERT INTO geo_territorial_versiones
    (fuente,entidad,nombre_entidad,version,atribucion,referencia,huella,manifiesto,bytes,publicado)
    VALUES ('INE','01','Aguascalientes','qa-territorial','Cartografía QA','https://example.test/qa',?,'{}',0,NOW())",[str_repeat('0',64)]);
$catalog->execute("INSERT INTO geo_territorial_activas (fuente,entidad,version) VALUES ('INE','01',?)",[$geoId]);
$section = (int)$connection->query('SELECT id FROM secciones_electorales WHERE estado=1 AND seccion=100')->fetchColumn();
$municipality = (int)$connection->query('SELECT municipio FROM secciones_electorales WHERE id='.$section)->fetchColumn();
$coords = json_encode($polygon,JSON_THROW_ON_ERROR);
$area = $catalog->insert("INSERT INTO geo_territorial_areas(version,tipo,clave,nombre,huella,vista) VALUES
    (?,'distrito_federal','01','Distrito federal 01',?,?)",[$geoId,str_repeat('0',64),$coords]);
$local = $catalog->insert("INSERT INTO geo_territorial_areas(version,tipo,clave,nombre,huella,vista) VALUES
    (?,'distrito_local','02','Distrito local 02',?,?)",[$geoId,str_repeat('0',64),$coords]);
$catalog->execute("INSERT INTO geo_territorial_areas(version,tipo,clave,nombre,huella,vista,seccion) VALUES
    (?,'seccion','0100','Sección 100',?,?,?)",[$geoId,str_repeat('0',64),$coords,$section]);
$ref = static fn(string $type,int|string $id): array => ['type'=>$type,'id'=>(string)$id];
$sectionRef = $ref('seccion',$section);
$stateRef = $ref('estado',1);
$zoneRef = $ref('zona',$zone['id']);
$federalRef = $ref('distrito_federal',$area);
$localRef = $ref('distrito_local',$local);
$municipalRef = $ref('municipio',$municipality);
$save = static fn(string $member,array $items): array => phase3Ok($base.'/members/'.$member.'/territorial','PUT',['items'=>$items]);
$member = static function (string $name, string $level, ?string $parent, array $territories = []) use ($base,$election,$organizationIds): string {
    $person = phase3Ok('/api/persons','POST',['organization'=>$organizationIds[0],'name'=>$name]);
    return phase3Ok($base.'/members','POST',['person'=>$person['id'],'responsible'=>$parent,'levels'=>[$election=>$level],
        'territories'=>[$election=>['items'=>$territories]]])['id'];
};
$parent = $member('Raíz territorial QA',$general,null,[$sectionRef,$stateRef,$municipalRef,$federalRef,$localRef]);
$branch = $member('Rama territorial QA',$general,$parent);
$leaf = $member('Hoja territorial QA',$general,$branch,[$zoneRef,$sectionRef]);
$root2 = $member('Otra raíz territorial QA',$general,null);
$requiredPerson = phase3Ok('/api/persons','POST',['organization'=>$organizationIds[0],'name'=>'Alta territorial QA']);
phase3Status(409,$base.'/members','POST',['person'=>$requiredPerson['id'],'responsible'=>$branch,'levels'=>[$election=>$single]]);
phase3Status(409,$base.'/members','POST',['person'=>$requiredPerson['id'],'responsible'=>$branch,'levels'=>[$election=>$single],
    'territories'=>[$election=>['items'=>[$sectionRef]]]]);
$enableSharing = static function (bool $enabled) use ($general,$rule):void {
    phase3Ok('/api/structure-levels/'.$general,'PUT',['name'=>'Enlace configurable','order'=>1,'same_level'=>1,
        'can_recruit'=>1,'associated_role'=>8,'multiple_parents'=>(int)$enabled,'territorial'=>$rule]);
};
$catalog->execute("INSERT INTO modulos_organizaciones (organizacion,modulo,autorizado,seleccionado,fecha)
    VALUES (1,'territorio',1,1,NOW()) ON DUPLICATE KEY UPDATE seleccionado=1,autorizado=1");
$processId = (int)$catalog->one('SELECT id FROM procesos_electorales WHERE uuid=?',[App\Services\Common\Values::binary($election)])['id'];
$catalog->execute('INSERT INTO secciones_procesos(proceso,seccion,activo,registrado_por,fecha,fecha_utc)
    VALUES(?,?,1,1,NOW(),UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE activo=1',[$processId,$section]);
$sectionPath='/api/territory/layer?state=01&type=seccion&code=0100&mode=members';
$areaTeam=phase3Ok($sectionPath);
verify(count($areaTeam['items'])===3 && count(array_filter($areaTeam['items'],fn($row)=>$row['direct']))===2,
    'El explorador distingue responsables y superiores visibles de la misma sección.');
verify(array_column(phase3Ok($sectionPath.'&branch=roots')['items'],'id')===[$parent]
    && array_column(phase3Ok($sectionPath.'&branch='.$parent)['items'],'id')===[$branch],
    'La consulta jerárquica expande únicamente la rama vinculada al territorio.');
$catalog->execute('UPDATE personas p JOIN estructura e ON e.persona=p.id SET p.seccion=? WHERE e.uuid=?',
    [$section,App\Services\Common\Values::binary($branch)]);
$nominalArea=phase3Ok(str_replace('mode=members','mode=people',$sectionPath));
verify(count($nominalArea['items'])===1 && $nominalArea['items'][0]['section']==='0100',
    'El padrón refleja la sección registrada de la persona y su participación, independientemente del encargo.');
$enableSharing(true);
$sharePath = $base.'/coordination';
$shareData = static fn(string $action,string $boss,array $members): array=>[
    'version'=>phase3Ok($sharePath)['version'],'action'=>$action,'superior'=>$boss,'members'=>$members,
];
phase3Ok($sharePath,'PUT',$shareData('add',$root2,[$branch,$leaf]));
$combined = phase3Ok($map.'reach?member='.$root2);
verify(!empty($combined['items'][0]['via_shared']) && empty($combined['items'][0]['via_primary']),
    'El desglose de alcance muestra el origen por coordinación adicional.');
verify($combined['counts']['seccion']===['direct'=>0,'indirect'=>1,'total'=>1] && $combined['counts']['zona']['total']===1,
    'Las rutas de dos coordinaciones al mismo responsable aportan una sola vez cada territorio.');
phase3Status(409,'/api/structure-levels/'.$general,'PUT',['name'=>'Enlace configurable','order'=>1,'same_level'=>1,
    'can_recruit'=>1,'associated_role'=>8,'multiple_parents'=>0,'territorial'=>$rule]);
phase3Ok($sharePath,'PUT',$shareData('add',$parent,[$leaf]));
$dual=phase3Ok($map.'reach?member='.$parent.'&type=zona');
verify(count($dual['items'])===1 && $dual['items'][0]['via_primary'] && $dual['items'][0]['via_shared'],
    'Una asignación común conserva las dos vías de responsabilidad sin sumar dos veces.');
phase3Ok($sharePath,'PUT',$shareData('remove',$parent,[$leaf]));
phase3Ok($sharePath,'PUT',$shareData('remove',$root2,[$branch,$leaf]));
verify(phase3Ok($map.'reach?member='.$root2)['items']===[],'Retirar la coordinación reconstruye el alcance sin retirar territorios.');
$enableSharing(false);
$direct = phase3Ok($map.'reach?member='.$leaf);
verify($direct['counts']['seccion']===['direct'=>1,'indirect'=>0,'total'=>1],'Alcance directo sin subordinados.');
phase3Status(404,$map.'reach?member='.$parent.'&state=28');
phase3Status(404,$map.'options?type=municipio&state=28');
$total = phase3Ok($map.'reach?member='.$parent.'&state=01');
verify($total['counts']['seccion']===['direct'=>1,'indirect'=>1,'total'=>1],'Deduplicación exacta en todo el cierre transitivo.');
$total = phase3Ok($map.'reach?member='.$parent);
verify(count($total['items'])===6 && $total['counts']['zona']['indirect']===1,'Se contabilizan por separado los seis tipos.');
$sectionReach = array_values(array_filter($total['items'],fn($row)=>$row['type']==='seccion'))[0];
verify($sectionReach['direct'] && $sectionReach['indirect'] && $sectionReach['geometry']===$polygon,'Se conserva doble relación y se recupera la geometría publicada.');
$territory = phase3Ok($map.'territory?type=seccion&ref='.$section);
verify(count($territory['items'])===3 && count(array_filter($territory['items'],fn($row)=>$row['direct']))===2,'La consulta inversa incluye responsables compartidos y superiores.');
verify(phase3Ok($map.'options?type=zona&unassigned=1')['items']===[],'No se marca vacante una zona asignada.');
phase3Status(409,'/api/structure-levels/'.$general,'PUT',['name'=>'Enlace configurable','order'=>1,'same_level'=>1,'can_recruit'=>1,
    'territorial'=>[...$rule,'shared'=>0]]);
phase3Status(409,$base.'/members/'.$leaf.'/level','PUT',['levels'=>[$election=>$disabled]]);
verify(count(phase3Ok($base.'/members/'.$leaf.'/territorial')['items'])===2,'El nivel incompatible conserva íntegramente las asignaciones.');
phase3Ok($base.'/members/'.$leaf.'/transfers','POST',['mode'=>'integrante','destination'=>$root2,'reason'=>'Transferencia individual QA']);
verify(!isset(phase3Ok($map.'reach?member='.$parent)['counts']['zona']),'El movimiento individual actualiza el alcance anterior.');
phase3Ok($base.'/members/'.$leaf.'/transfers','POST',['mode'=>'integrante','destination'=>$branch,'reason'=>'Volver a la rama']);
phase3Ok($base.'/members/'.$branch.'/transfers','POST',['mode'=>'equipo','destination'=>$root2,'reason'=>'Traslado de rama QA']);
verify(phase3Ok($map.'reach?member='.$root2)['counts']['zona']['indirect']===1,'El traslado de una rama completa incluye nietos.');
phase3Ok($base.'/members/'.$leaf.'/state','PUT',['active'=>0]);
verify(count(phase3Ok($map.'options?type=zona&unassigned=1')['items'])===1,'Una responsabilidad suspendida no ocupa la zona.');
verify(count(phase3Ok($base.'/members/'.$leaf.'/territorial')['items'])===2,'La baja conserva las asignaciones directas.');
phase3Ok($base.'/members/'.$leaf.'/state','PUT',['active'=>1,'levels'=>[$election=>$general]]);
verify(phase3Ok($map.'options?type=zona&unassigned=1')['items']===[],'La reactivación restituye el alcance directo.');
phase3Ok($base.'/members/'.$leaf.'/territorial/reassign','POST',['items'=>[$zoneRef],'target'=>$branch,'reason'=>'Reasignación QA']);
$history = phase3Ok($map.'history?limit=100');
verify(count(array_filter($history,fn($row)=>$row['accion']==='territorial_reasignacion'
    && $row['antes']['responsable']['id']===$leaf && $row['despues']['responsable']['id']===$branch
    && $row['motivo']==='Reasignación QA' && $row['usuario'] && $row['fecha_utc']))===2,'La reasignación registra ambos titulares, actor, motivo e instante.');
verify(!array_filter(phase3Ok($base.'/history'),fn($row)=>str_starts_with($row['accion'],'territorial_')),'El historial general conserva el permiso separado.');
$old = phase3Ok($base.'/members/'.$parent.'/territorial');
$save($parent,[$stateRef,$municipalRef,$federalRef,$localRef]);
phase3Status(409,$base.'/members/'.$parent.'/territorial','PUT',['items'=>[$localRef],'revision'=>$old['revision']]);
phase3Ok($base.'/members/'.$leaf.'/level','PUT',['levels'=>[$election=>$single]]);
phase3Status(409,$base.'/members/'.$parent.'/territorial','PUT',['items'=>[$sectionRef]]);
$json($base.'/members/'.$leaf.'/level','PUT',['levels'=>[$election=>$disabled],
    'territories'=>[$election=>['items'=>[],'reason'=>'Resolver incompatibilidad']]]);
verify(phase3Ok($base.'/members/'.$leaf.'/territorial')['items']===[],'El cambio explícito de nivel y la retirada se confirman juntos.');

phase3Ok('/api/users/'.$manager.'/accesses','POST',['process'=>$election,'type'=>2]);
phase3Ok('/api/auth/election','POST',['process'=>$election],'manager');
phase3Status(403,$map.'members','GET',null,'manager');
phase3Status(403,$map.'history','GET',null,'manager');
phase3Grant($manager,'estructura.territorio_ver',$election,'propio');
phase3Grant($manager,'estructura.territorio_mapa',$election,'propio');
phase3Grant($manager,'estructura.territorio_historial',$election,'propio');
phase3Status(404,$map.'reach?member='.$parent,'GET',null,'manager');
phase3Status(403,$map.'options?type=zona&unassigned=1','GET',null,'manager');
verify(phase3Ok($map.'history','GET',null,'manager')===[],'El historial excluye a integrantes fuera del alcance.');
phase3Status(403,$base.'/members/'.$parent.'/territorial','PUT',['items'=>[$zoneRef]],'manager');
phase3Ok('/api/auth/election','POST',['process'=>$processIds[1]]);
phase3Status(404,$map.'options');
phase3Ok('/api/auth/election','POST',['process'=>$election]);
phase3Ok($base.'/elections','POST',['election'=>$processIds[0],'levels'=>array_fill_keys(
    [$parent,$branch,$leaf,$root2],$levels[$processIds[0]][1])]);
phase3Ok('/api/auth/election','POST',['process'=>$processIds[0]]);
verify(phase3Ok($base.'/members/'.$parent.'/territorial')['items']===[] &&
    phase3Ok($map.'history')===[],'Una segunda proyección de la misma estructura mantiene asignaciones e historial separados.');
phase3Status(404,$map.'territory?type=zona&ref='.$zone['id']);
phase3Ok('/api/auth/election','POST',['process'=>$election]);
$vacant = phase3Ok($map.'options?type=seccion&state=01&unassigned=1&search=100');
verify(count($vacant['items'])===1 && $vacant['items'][0]['id']===(string)$section,'La vacancia se limita a entidad y tipo consultados.');

$rootRow = $catalog->one('SELECT id,persona,contenedor FROM estructura WHERE uuid=?',[App\Services\Common\Values::binary($root2)]);
$levelId = (int)$catalog->one('SELECT id FROM niveles_organizacionales WHERE uuid=?',[App\Services\Common\Values::binary($general)])['id'];
$scoped = phase3Ok('/api/users','POST',['organization'=>$organizationIds[0],'username'=>'territorial-alcance-qa',
    'password'=>'Temporal QA territorio 2026','type'=>8,'name'=>'Alcance territorial QA','process'=>$election,
    'person'=>App\Services\Common\Values::uuidText($catalog->one('SELECT uuid FROM personas WHERE id=?',[$rootRow['persona']])['uuid'])])['id'];
foreach (['estructura.ver','estructura.territorio_ver'] as $permission) {
    phase3Grant($scoped,$permission,$election,'directos');
}
$phase3Tokens['territorial-alcance'] = login('territorial-alcance','territorial-alcance-qa','Temporal QA territorio 2026');
phase3Ok('/api/auth/election','POST',['process'=>$election],'territorial-alcance');
$plain = phase3Ok($map.'summary?member='.$branch,'GET',null,'territorial-alcance');
verify(count($plain['items'])===1 && !isset($plain['items'][0]['geometry']),'El permiso de consulta permite el alcance sin cartografía.');
phase3Status(403,$map.'reach?member='.$branch,'GET',null,'territorial-alcance');
phase3Grant($scoped,'estructura.territorio_mapa',$election,'directos');
phase3Grant($scoped,'personas.ver',$election,'directos',0);
$scopedPage = request('territorial-alcance','GET','/structure/');
verify($scopedPage['status']===200 && str_contains($scopedPage['body'],'id="structure-territorial-map"')
    && !str_contains($scopedPage['body'],'id="structure-map-dialog"'),
    'La interfaz de responsabilidades se monta con sus permisos y mantiene separado el mapa nominal.');
$visible = phase3Ok($map.'members?limit=100','GET',null,'territorial-alcance');
verify(array_column($visible['items'],'id')===[$branch],'La búsqueda se limita al equipo directo autorizado.');
phase3Status(404,$map.'reach?member='.$root2,'GET',null,'territorial-alcance');
$zoneDirectory = phase3Ok($map.'territory?type=zona&ref='.$zone['id'],'GET',null,'territorial-alcance');
verify(count($zoneDirectory['items'])===1 && $zoneDirectory['items'][0]['uuid']===$branch
    && $zoneDirectory['unassigned']===null,'La consulta inversa oculta superiores y vacancia fuera del alcance.');
$foreign = phase3Ok('/api/users','POST',['organization'=>$organizationIds[1],'username'=>'territorial-otra-organizacion',
    'password'=>'Temporal QA otro cliente 2026','type'=>8,'name'=>'Cliente territorial QA','process'=>$processIds[1]])['id'];
$phase3Tokens['territorial-otro'] = login('territorial-otro','territorial-otra-organizacion','Temporal QA otro cliente 2026');
phase3Ok('/api/auth/election','POST',['process'=>$processIds[1]],'territorial-otro');
phase3Status(404,$map.'territory?type=zona&ref='.$zone['id'],'GET',null,'territorial-otro');

$repository = new App\Repositories\StructureRepository($connection);
$connection->beginTransaction();
$parentId = (int)$rootRow['id'];
for ($i=1;$i<=1500;$i++) {
    if ($i>30) $parentId = (int)$rootRow['id'];
    $personId = $repository->insert('INSERT INTO personas (uuid,organizacion,codigo_persona,nombre,f_registro,registrado_por)
        SELECT ?,organizacion,?,?,NOW(),1 FROM personas WHERE id=?',[random_bytes(16),'ZQA'.str_pad((string)$i,7,'0',STR_PAD_LEFT),
        'Volumen territorial '.$i,$rootRow['persona']]);
    $memberId = $repository->insert('INSERT INTO estructura (uuid,contenedor,persona,nodo_padre,nivel,activo,f_asignacion)
        VALUES (?,?,?,?,1,1,NOW())',[random_bytes(16),$rootRow['contenedor'],$personId,$parentId]);
    $repository->addClosure($memberId,$parentId);
    $repository->execute('INSERT INTO estructura_integrantes_procesos (integrante,proceso,persona,nivel,activo,fecha)
        VALUES (?,?,?,?,1,NOW())',[$memberId,$processId,$personId,$levelId]);
    $repository->execute("INSERT INTO estructura_responsabilidades(integrante,proceso,tipo,zona) VALUES (?,?,'zona',?)",
        [$memberId,$processId,$zone['id']]);
    $parentId = $memberId;
}
$connection->commit();
$started = hrtime(true);
$volume = phase3Ok($map.'reach?member='.$root2.'&reach=indirect');
$elapsed = (hrtime(true)-$started)/1e6;
verify($volume['counts']['zona']===['direct'=>0,'indirect'=>1,'total'=>1] && count($volume['items'])===1,
    'Una rama de 1.500 integrantes adicionales deduplica el alcance en todos los niveles.');
$startGraph = hrtime(true);
$largePage = phase3Ok($base.'/coordination?member='.$root2.'&limit=12');
verify(count($largePage['nodes'])===12 && $largePage['pagination']['has_more'],
    'El diagrama de 1.500 integrantes abre por ramas y no envía el subárbol completo.');
echo sprintf("Organigrama con 1.500 integrantes adicionales: %.1f ms HTTP.\n",(hrtime(true)-$startGraph)/1e6);
$directory = phase3Ok($map.'territory?type=zona&ref='.$zone['id'].'&limit=25');
verify(count($directory['items'])===25 && $directory['has_more'],'Los responsables numerosos se paginan.');
echo sprintf("Alcance territorial con 1.500 integrantes adicionales: %.1f ms HTTP.\n",$elapsed);

$save($parent,[$sectionRef,$stateRef,$municipalRef,$federalRef,$localRef]);
if (in_array('--structure-territorial-browser',$argv,true)) {
    // Ejemplo de coordinación adicional para el recorrido visual al final de las pruebas.
    $catalog->execute('UPDATE niveles_organizacionales SET varios_superiores=1,permite_mismo_nivel=1
        WHERE uuid IN (?,?)',[App\Services\Common\Values::binary($general),
            App\Services\Common\Values::binary($levels[$processIds[0]][1])]);
    phase3Ok($sharePath,'PUT',$shareData('add',$parent,[$branch]));
}
file_put_contents($temporaryDirectory.'/structure-territorial.json',json_encode([
    'election'=>$election,'structure'=>$structure,'parent'=>$parent,'branch'=>$branch,
],JSON_THROW_ON_ERROR));
echo 'Responsabilidades territoriales: '.($checks-$territorialStart)." comprobaciones adicionales.\n";
