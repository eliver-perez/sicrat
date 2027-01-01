<?php
// Catálogos nacionales y domicilios de personas ficticias en el esquema efímero de integración.
$context51=phase3Ok('/api/geography?action=context');
verify(isset($context51['defaults']),'Contexto de la elección.');
$repo51=new App\Repositories\CommonRepository($connection);
$adminId51=$repo51->one('SELECT id FROM usuarios WHERE uuid=?',[App\Services\Common\Values::binary($manager)])['id'];
$election51=$repo51->one('SELECT id FROM procesos_electorales WHERE uuid=?',[App\Services\Common\Values::binary($elections[0])])['id'];
$permissions51=new App\Repositories\PermissionRepository($connection);
$rights51=$permissions51->effective($adminId51,$election51);
verify(!$rights51['super'] && $rights51['scopes']['personas.fusionar']===['organizacion']
    && $rights51['scopes']['personas.ver']===['eleccion'],'Administrador electoral hereda fusión y conserva el alcance de lectura individual.');
verify(!array_intersect(['superadmin','mensajes.administracion_global','estadisticas.publicar'],$rights51['rights']),'Privilegios especiales separados.');
$regularGeography=request('manager','GET','/administration/?tab=geography');
verify($regularGeography['status']===200 && str_contains($regularGeography['body'],'id="geo-kind"')
    && !str_contains($regularGeography['body'],'value="review"'),'El administrador puede consultar geografía y la revisión postal queda reservada.');
phase3Status(403,'/api/geography?action=review','GET',null,'manager');
phase3Status(403,'/api/geography/save','POST',[],'manager');
phase3Status(403,'/api/geography/merge','POST',[],'manager');
$connection->beginTransaction();
try {
    $connection->exec("UPDATE usuarios SET tipo_usuario=2 WHERE id=".(int)$adminId51);
    verify($permissions51->effective($adminId51,null)['scopes']['personas.fusionar']===['organizacion'],'Administrador de organización con plantilla global.');
    $repo51->execute("UPDATE permisos_usuarios_tipo SET valor=0 WHERE permiso='personas.fusionar' AND tipo=2 AND contexto='plantilla'",[]);
    $permissions51->seedOrganizationAdministrator();
    verify(!in_array('personas.fusionar',$permissions51->effective($adminId51,$election51)['rights'],true),'Denegación electoral prevalece aunque exista acceso global.');
} finally { $connection->rollBack(); }
$repo51->execute("INSERT INTO geografia_postal(entidad,clave,asentamiento,nombre,municipio_fuente,cp,tipo,revision,edicion,archivo)
    VALUES ('20','208','0001','Ejemplo postal','Municipio homónimo','01010','Ejido','Verificar municipio','2026-12-29',?)",[str_repeat('a',64)]);
$differences51=phase3Ok('/api/geography?action=review&search=20208');
verify(count($differences51)===1 && !$differences51[0]['colonia'],'La fuente pendiente se consulta por clave sin inventar asociación.');
phase3Ok('/api/geography/annotate','POST',['reference'=>'202080001','note'=>'Falta corroborar la clave municipal de prueba.']);
verify(phase3Ok('/api/geography?action=review&search=01010')[0]['nota']!==null,'La revisión queda identificada y conserva la fuente.');
$city51=$repo51->insert("INSERT INTO municipios(estado,municipio) VALUES(1,'Municipio Postal QA')",[]);
$base51=['municipality'=>$city51,'kind'=>'colonia','name'=>'San Bernabé'];
$save51=fn($input)=>phase3Ok('/api/geography/capture','POST',$input);
$first51=$save51($base51+['cp'=>'01012']);
$other51=$save51($base51+['cp'=>'01013']);
$none51=$save51($base51+['cp'=>'00000']);
verify($none51['cp']===null && $first51['id']!=$other51['id'],'Homónimos por CP, vacío como NULL.');
verify($save51($base51+['cp'=>'01012'])['id']===$first51['id'],'Alta idempotente.');
$local51=$save51(['kind'=>'localidad','municipality'=>$city51,'name'=>'Ejido sintético']);
$search51='/api/geography?kind=colonia&municipality='.$city51.'&search=';
verify(count(phase3Ok($search51.'01012'))===1 && count(phase3Ok($search51.'SN%20BERNABE'))===3,'Búsqueda normalizada y por CP.');
$person51=phase3Ok('/api/persons','POST',['organization'=>$organizationIds[0],'name'=>'Demostración Nuevo León',
    'neighborhood'=>$first51['id'],'postal_code'=>'01888','municipality'=>$city51,'state'=>1]);
$personPath51='/api/persons/'.$person51['id'];
$detail51=phase3Ok($personPath51);
verify(!$detail51['locality'] && $detail51['location']['neighborhood']==='San Bernabé' && $detail51['postal_code']==='01888','Colonia sin localidad y CP distinto.');
phase3Ok($personPath51,'PUT',['postal_code'=>'02000']);
verify(phase3Ok($personPath51)['location']['cp']==='01012','El CP particular es independiente.');
phase3Ok('/api/geography/save','POST',$base51+['id'=>$first51['id'],'cp'=>'01011','aliases'=>[['name'=>'Barrio QA','cp'=>'01011']]]);
verify(phase3Ok($personPath51)['postal_code']==='02000','Editar el catálogo conserva el CP personal.');
$merge51=['kind'=>'colonia','ids'=>[$first51['id'],$other51['id'],$none51['id']],'target'=>$other51['id']];
$preview51=phase3Ok('/api/geography/merge','POST',$merge51);
verify($preview51['references']['domicilios']==1 && $preview51['different'],'Impacto de la fusión.');
phase3Status(422,'/api/geography/merge','POST',$merge51+['confirm'=>true,'token'=>$preview51['token']]);
phase3Ok('/api/geography/merge','POST',$merge51+['confirm'=>true,'token'=>$preview51['token'],'reason'=>'Duplicación comprobada en prueba.']);
$detail51=phase3Ok($personPath51);
verify($detail51['neighborhood']==$other51['id'] && $detail51['postal_code']==='02000','Se conservan las relaciones y el CP particular.');
$combined51=phase3Ok($search51.'01013')[0];
verify(!$combined51['cp'] && str_contains($combined51['codes'],'01013') && str_contains($combined51['codes'],'01011'),
    'Varios CP después de fusionar requieren selección expresa.');
$profile51=new App\Services\ImportProfile($connection);
$alias51=$profile51->resolve(['municipality'=>(string)$city51,'neighborhood'=>'Barrio QA','postal_code'=>'01011']);
verify($alias51['neighborhood']==$other51['id'],'Equivalencia confirmada con contexto.');
$plain51=phase3Ok('/api/persons','POST',['organization'=>$organizationIds[0],'name'=>'Persona sólo postal','postal_code'=>'01100']);
verify(phase3Ok('/api/persons/'.$plain51['id'])['postal_code']==='01100','CP independiente.');
$second51=$save51(['kind'=>'localidad','municipality'=>$city51,'name'=>'Ejido de control']);
$linked51=$save51(['kind'=>'colonia','municipality'=>$city51,'name'=>'Sector de ejemplo','locality'=>$second51['id']]);
$move51=['kind'=>'localidad','ids'=>[$local51['id'],$second51['id']],'target'=>$local51['id']];
$impact51=phase3Ok('/api/geography/merge','POST',$move51);
phase3Ok('/api/geography/merge','POST',$move51+['confirm'=>true,'token'=>$impact51['token']]);
verify($repo51->one('SELECT localidad FROM colonias WHERE id=?',[$linked51['id']])['localidad']==$local51['id'],'Reasignación de colonias al fusionar localidades.');
$fuzzy51=(new App\Services\ImportGeography($repo51,['create'=>true]))->resolve([
    'municipality'=>(string)$city51,'neighborhood'=>'San Bernabéz','postal_code'=>'01013']);
verify(!empty($fuzzy51['_geo']['pending']) && empty($fuzzy51['neighborhood']) && empty($fuzzy51['_geo']['create']),'Un error ortográfico se revisa sin crear ni vincular por parecido.');
$alternate51=(new App\Services\ImportGeography($repo51,['defaults'=>true,'state'=>1,'municipality'=>$city51]))
    ->resolve(['municipality'=>'Municipio Postal QA','neighborhood'=>'SN BERNABE','postal_code'=>'01013']);
verify(($alternate51['neighborhood'] ?? null)==$other51['id'],'Coincidencia exacta por municipio, nombre normalizado y CP.');
$importFile51=$temporaryDirectory.'/geography.csv';
file_put_contents($importFile51,"Nombre,Colonia,CP\nPersona postal A,Barrio desconocido,00123\nPersona postal B,Barrio desconocido,00123\nPersona postal C,Alta por lote,\nPersona postal D,Alta por lote,\n");
$upload51=apiData(uploadImport('capture',$captureToken,$importFile51,$organizationIds[0]));
$imp51='/api/person-imports/'.$upload51['id'];
apiData(request('capture','PUT',$imp51.'/mapping',['mapping'=>['name'=>0,'neighborhood'=>1,'postal_code'=>2],
    'geography'=>['defaults'=>true,'municipality'=>$city51,'create'=>false]],$captureToken));
$review51=apiData(request('capture','POST',$imp51.'/preview',[],$captureToken));
$groups51=apiData(request('capture','POST',$imp51.'/geography',[],$captureToken));
verify(count($groups51)===2 && $groups51[0]['total']==2 && $groups51[1]['total']==2,'Agrupa incidencias por contexto.');
foreach ($groups51 as $group51) if (str_contains($group51['original'],'Alta por lote')) {
    apiData(request('capture','POST',$imp51.'/geography',['key'=>$group51['clave'],'municipality'=>$city51,'action'=>'create','name'=>'Barrio nuevo QA'],$captureToken));
}
$rest51=apiData(request('capture','POST',$imp51.'/geography',[],$captureToken));
verify(count($rest51)===1,'Una decisión geográfica se comparte por todas las filas de la misma referencia.');
verify(in_array(phase3Api('/api/person-imports/'.$upload51['id'].'/geography','POST',[],'manager')['status'],[403,404],true),'Un tercero no puede leer las decisiones de otro importador.');
finishImport($upload51['id'],$captureToken);
$addresses51=$repo51->rows("SELECT d.* FROM personas_domicilios d JOIN personas p ON p.id=d.persona WHERE p.nombre LIKE 'Persona postal %' ORDER BY p.nombre");
verify(count($addresses51)===4 && $addresses51[0]['geografia_pendiente'] && $addresses51[0]['codigo_postal']==='00123'
    && $addresses51[3]['colonia'] && $addresses51[2]['colonia']==$addresses51[3]['colonia'],'Se preservan originales, altas e identidad.');
file_put_contents($temporaryDirectory.'/geography.json',json_encode(['city'=>$city51,'person'=>$person51['id']]));
echo "Geografía 051 comprobada.\n";
