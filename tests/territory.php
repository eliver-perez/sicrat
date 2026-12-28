<?php

declare(strict_types=1);

use App\Repositories\CommonRepository;
use App\Services\Territory\{Catalog,Package};

$db = new CommonRepository($connection);
$catalog = new Catalog($db);
$api = '/api/territory';
$adminPath = $api.'/administration';
$version = 'mg-eic-2025-edicion-2026';
$historical = 'ieepcnl-pe-2023-2024';
$stats = [];
$packages = env('SICRAT_TERRITORY_TEST_PACKAGES',dirname(__DIR__).'/storage/private/cartografia');

verify(array_keys($catalog->effectivePolicy(1,1))===[28],'La configuración heredada de una elección no amplía la organización.');
verify($catalog->effectivePolicy(2,2)===[],'Una organización sin configuración queda sin estados.');
verify(request('guest','GET',$api)['status']===401,'La API exige sesión.');
$db->execute("UPDATE usuarios SET nombre='Lucía de Prueba',paterno=NULL WHERE usuario='captura-a'");
$adminToken = login('admin','administrador',$password);
$token = login('capture','captura-a',$password);
verify(request('capture','GET',$adminPath)['status']===403,'Las cuentas ordinarias no acceden a la administración técnica.');
verify(request('capture','GET',$api)['status']===403,'Territorio exige habilitación y permiso.');
$db->execute("INSERT INTO modulos_organizaciones (organizacion,modulo,autorizado,seleccionado,fecha) VALUES
    (1,'territorio',1,1,NOW()),(2,'territorio',1,1,NOW())");
$db->execute("INSERT INTO permisos_usuarios_tipo (uuid,permiso,tipo,contexto,valor,alcance,f_actualizacion)
    VALUES (?,'territorio.ver',8,'electoral',1,'eleccion',NOW())",[random_bytes(16)]);
verify(request('capture','GET',$api)['status']===200,'El permiso por tipo habilita la consulta del módulo.');
verify(request('capture','GET','/territory/')['status']===200 && str_contains(request('capture','GET','/territory/')['body'],'data-territory-explorer'),
    'La entrada del módulo funciona y muestra el explorador.');
$configure = static function (array $scope,?array $selection,int $status=200) use ($adminPath,$adminToken): array {
    $reply = request('admin','PUT',$adminPath.'?'.http_build_query($scope),['selection'=>$selection],$adminToken,asJson:true);
    verify($reply['status']===$status,'Configuración administrativa: '.$reply['body']);
    return $reply['json']['data'] ?? [];
};
$states = static function (array $expect) use ($api): array {
    $reply=request('capture','GET',$api);
    $rows=$reply['json']['data']['states'] ?? [];
    verify($reply['status']===200 && array_column($rows,'code')===$expect,'Estados efectivos: '.$reply['body']);
    return array_column($rows,null,'code');
};
$get = static function (array $params,int $status=200,array $headers=[]) use ($api): array {
    $reply=request('capture','GET',$api.'/layer?'.http_build_query($params),null,null,$headers);
    verify($reply['status']===$status,'Consulta territorial: '.substr($reply['body'],0,280));
    return $reply;
};

$states(['28']);
$get(['state'=>'19','type'=>'estado'],404);
$draft=$configure(['organization'=>1],['28'=>[],'32'=>[]]);
verify(isset($draft['selection'][32]),'Se autoriza Zacatecas aunque no tenga polígonos.');
$configure(['organization'=>1,'process'=>1],null);
verify($states(['28','32'])[32]['divisions']===[],'La autorización distingue un estado sin cartografía.');
$get(['state'=>'32','type'=>'estado'],404);
$configure(['organization'=>1,'process'=>1],['19'=>[]],422);
$configure(['organization'=>1,'user'=>2],['19'],422);
$configure(['organization'=>2,'user'=>2],['28'],404);
$configure(['organization'=>1,'user'=>2],[]);
$states([]);
$configure(['organization'=>1,'user'=>2],null);
$states(['28','32']);

$db->execute("INSERT INTO estados (estado) VALUES ('Nuevo León')");
$nl=(int)$connection->lastInsertId();
$db->execute("INSERT INTO municipios (estado,clave,municipio) VALUES (?,'019','San Pedro Garza García')",[$nl]);
foreach (['package-19'=>'INEGI','package-19-ine'=>'INE'] as $folder=>$source) {
    $name=$source==='INE' ? $historical : $version;
    (new Package($packages.'/'.$folder))->validate($db,true);
    $catalog->activate('19',$source,$name,$source==='INE');
}
$configure(['organization'=>1],['19'=>[]]);
verify(!isset($states(['19'])[19]['divisions']['seccion']),'La publicación histórica requiere una selección autorizada.');
$get(['state'=>'19','type'=>'seccion','version'=>$historical,'source'=>'INE'],404);
$configure(['organization'=>1],['19'=>['INE'=>$historical],'28'=>[]]);
$effective=$states(['19','28']);
verify($effective[19]['divisions']['seccion']['historical']==='Proceso Electoral 2023-2024'
    && !isset($effective[28]['divisions']['seccion']),'Nuevo León se identifica como histórico y Tamaulipas conserva el estado de disponibilidad electoral.');
$configure(['organization'=>1,'process'=>1],['19'=>[]]);
$states(['19']);
$configure(['organization'=>1,'user'=>2],['28']);
$states([]);
$configure(['organization'=>1,'user'=>2],null);
$states(['19']);
$db->execute("INSERT INTO modulos_procesos (proceso,modulo,autorizado,seleccionado,fecha) VALUES (1,'territorio',1,0,NOW())");
verify(request('capture','GET',$api)['status']===403,'La elección puede deshabilitar Territorio.');
$db->execute("DELETE FROM modulos_procesos WHERE proceso=1 AND modulo='territorio'");
$db->execute("UPDATE modulos_organizaciones SET autorizado=0 WHERE organizacion=1 AND modulo='territorio'");
verify(request('capture','GET',$api)['status']===403,'La organización puede deshabilitar Territorio.');
$db->execute("UPDATE modulos_organizaciones SET autorizado=1 WHERE organizacion=1 AND modulo='territorio'");
$db->execute("INSERT INTO permisos_usuarios (uuid,permiso,usuario,organizacion,proceso,valor,alcance,f_actualizacion)
    VALUES (?,'territorio.ver',2,1,1,0,'eleccion',NOW())",[random_bytes(16)]);
verify(request('capture','GET',$api)['status']===403,'La denegación individual prevalece sobre el tipo.');
$db->execute("DELETE FROM permisos_usuarios WHERE usuario=2 AND permiso='territorio.ver'");

$db->execute("UPDATE usuarios_procesos SET tipo_usuario=2 WHERE usuario=2 AND proceso=1");
verify(request('capture','GET',$api)['status']===200,'El administrador dispone de Territorio por plantilla.');
$db->execute("INSERT INTO permisos_usuarios_tipo (uuid,permiso,tipo,contexto,proceso,valor,alcance,f_actualizacion)
    VALUES (?,'territorio.ver',2,'electoral',1,0,'eleccion',NOW())",[random_bytes(16)]);
verify(request('capture','GET',$api)['status']===403,'Una revocación electoral prevalece sobre la plantilla.');
$db->execute("DELETE FROM permisos_usuarios_tipo WHERE permiso='territorio.ver' AND tipo=2 AND proceso=1");
$db->execute("INSERT INTO modulos_organizaciones (organizacion,modulo,autorizado,seleccionado,fecha) VALUES (1,'estructura',1,1,NOW())
    ON DUPLICATE KEY UPDATE seleccionado=1,autorizado=1");
$db->execute("INSERT INTO modulos_procesos (proceso,modulo,autorizado,seleccionado,fecha) VALUES (1,'estructura',1,1,NOW())
    ON DUPLICATE KEY UPDATE seleccionado=1,autorizado=1");
foreach (['estructura.ver','estructura.territorio_ver','personas.ver'] as $right) {
    $db->execute("INSERT INTO permisos_usuarios (uuid,permiso,usuario,organizacion,proceso,valor,alcance,f_actualizacion)
        VALUES (?,?,2,1,1,1,'eleccion',NOW())",[random_bytes(16),$right]);
}
$areaQuery = ['state'=>'19','type'=>'distrito_federal','code'=>'01'];
foreach (['people','members'] as $mode) {
    $nominal=request('capture','GET',$api.'/layer?'.http_build_query($areaQuery+['mode'=>$mode]));
    verify($nominal['status']===200,'Consulta visible de '.$mode);
    verify(isset($nominal['json']['data']['items']),'Consulta nominal paginada de '.$mode);
}
// La zona INE se enlaza al catálogo electoral por estado y número, no por cercanía.
$qaTown = (int)$db->one('SELECT id FROM municipios WHERE estado=? AND clave=?',[$nl,'019'])['id'];
$qaSection = $db->insert('INSERT INTO secciones_electorales (uuid,estado,municipio,seccion,registro,f_registro)
    VALUES (?,?,?,356,1,NOW())',[random_bytes(16),$nl,$qaTown]);
$db->execute("UPDATE geo_territorial_areas a JOIN geo_territorial_versiones v ON v.id=a.version
    SET a.seccion=? WHERE v.entidad='19' AND a.tipo='seccion' AND a.clave='0356'",[$qaSection]);
$db->execute('INSERT INTO secciones_procesos(proceso,seccion,activo,registrado_por,fecha,fecha_utc)
    VALUES(1,?,1,1,NOW(),UTC_TIMESTAMP())',[$qaSection]);
$qaPerson=(int)$db->one('SELECT id FROM personas WHERE organizacion=1 ORDER BY id LIMIT 1')['id'];
$db->execute("UPDATE personas SET seccion=?,nombre='Integrante cartográfico',paterno='QA' WHERE id=?",[$qaSection,$qaPerson]);
$db->execute('INSERT INTO personas_procesos (persona,proceso,activo,f_registro,registro_utc)
    VALUES (?,1,1,NOW(),UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE activo=1',[$qaPerson]);
$searchResult=$get($areaQuery+['mode'=>'people','search'=>'Integrante cartográfico'])['json']['data'];
verify(array_column($searchResult['items'],'section')===['0356'],'El filtro territorial usa la sección del catálogo en la elección activa.');
$get($areaQuery+['mode'=>'members','branch'=>'roots']);
$get($areaQuery+['mode'=>'members','branch'=>App\Services\Common\Values::uuid()]);
$db->execute("UPDATE permisos_usuarios SET valor=0 WHERE usuario=2 AND permiso='personas.ver' AND proceso=1");
$get($areaQuery+['mode'=>'people'],403);
$db->execute("DELETE FROM permisos_usuarios WHERE usuario=2 AND permiso IN ('personas.ver','estructura.ver','estructura.territorio_ver') AND proceso=1");
$db->execute("UPDATE usuarios_procesos SET tipo_usuario=8 WHERE usuario=2 AND proceso=1");

foreach (['distrito_federal'=>'01','distrito_local'=>'18','municipio'=>'19019'] as $type=>$code) {
    $parent=['state'=>'19','type'=>$type];
    $start=hrtime(true);
    $layer=$get($parent);
    $stats[$type]=['ms'=>round((hrtime(true)-$start)/1e6,1),'bytes'=>strlen($layer['body']),
        'gzip_bytes'=>strlen(gzencode($layer['body'])),'features'=>count($layer['json']['data']['features'])];
    verify(in_array($layer['json']['data']['features'][0]['geometry']['type'],['Polygon','MultiPolygon'],true),
        'La capa de '.$type.' entrega polígonos oficiales.');
    $data=$get($parent+['mode'=>'info','code'=>$code])['json']['data'];
    verify($data['sections']>0 && $data['state']==='Nuevo León','La ficha del territorio devuelve su número de secciones vinculadas.');
    $children=['state'=>'19','type'=>'seccion','parent_type'=>$type,'parent_code'=>$code];
    $page=$get($children+['mode'=>'list','limit'=>1])['json']['data'];
    verify(count($page['areas'])===1 && $page['pagination']['has_more'],'La lista oficial de secciones se pagina en el servidor.');
    $selected=$get($children+['mode'=>'list','search'=>'0356'])['json']['data']['areas'];
    verify(array_column($selected,'code')===['0356'],'La relación oficial permite buscar la sección 0356.');
    $section=$get($children+['mode'=>'info','code'=>'0356'])['json']['data'];
    verify(array_column($section['relations'],'code','type')===['distrito_federal'=>'01','distrito_local'=>'18','municipio_electoral'=>'019']
        && !isset($section['personsSection'],$section['metadata']),'La ficha conserva relaciones oficiales y omite vínculos nominales.');
    $negative=$type==='municipio' ? '19039' : ($code==='01' ? '02' : '01');
    $get(array_replace($children,['parent_code'=>$negative])+['mode'=>'info','code'=>'0356'],404);
    $start=hrtime(true);
    $view=$get($children);
    $stats[$type.'_secciones']=['ms'=>round((hrtime(true)-$start)/1e6,1),'bytes'=>strlen($view['body']),
        'gzip_bytes'=>strlen(gzencode($view['body'])),'features'=>count($view['json']['data']['features'])];
    verify(count($view['json']['data']['features'])===$data['sections'],'La consulta descarga únicamente las secciones relacionadas.');
    $get($children,304,['If-None-Match: '.$view['headers']['etag']]);
    $compressed=$get($children,200,['Accept-Encoding: gzip']);
    verify(($compressed['headers']['content-encoding'] ?? null)==='gzip' && strlen($compressed['body'])<strlen($view['body']),
        'La capa conserva compresión HTTP.');
}
$get(['state'=>'19','type'=>'localidad'],422);
$get(['state'=>'19','type'=>'seccion'],422);
$configure(['organization'=>1,'process'=>1],null);
$states(['19','28']);
$configure(['organization'=>1,'user'=>2],['19']);
$states(['19']);
verify(request('admin','POST','/api/auth/election',['process'=>$processIds[0]],$adminToken)['status']===200,
    'El Super Administrador selecciona la elección ficticia.');
foreach (['eventos','peticiones_incidencias','interacciones','encuestas','tareas_metas','estadisticas','jornada_electoral'] as $module) {
    $db->execute('INSERT INTO modulos_organizaciones (organizacion,modulo,autorizado,seleccionado,fecha) VALUES (1,?,1,1,NOW())',[$module]);
}
$db->execute("UPDATE modulos_organizaciones SET autorizado=0 WHERE organizacion=1 AND modulo='territorio'");
foreach ([
    '/persons/'=>'persons-overview-map',
    '/operations/?module=eventos'=>'events-map-all',
    '/operations/?module=peticiones'=>'records-map',
    '/operations/?module=incidencias'=>'records-map',
    '/operations/?module=interacciones'=>'records-map',
    '/operations/?module=encuestas'=>'work-map-all',
    '/operations/?module=tareas'=>'work-map-all',
    '/operations/?module=metas'=>'work-map-all',
    '/polling-booth/'=>'assets/js/polling-booth/index.js',
    '/jornada/'=>'assets/js/jornada/index.js',
    '/statistics/'=>'assets/js/statistics/index.js',
] as $path=>$marker) {
    $page=request('admin','GET',$path);
    verify($page['status']===200 && str_contains($page['body'],$marker) && !str_contains($page['body'],'data-territory-panel'),
        'El mapa operativo conserva su entrada con Territorio deshabilitado en '.$path);
}
$db->execute("UPDATE modulos_organizaciones SET autorizado=1 WHERE organizacion=1 AND modulo='territorio'");
$db->execute("INSERT INTO permisos_usuarios (uuid,permiso,usuario,organizacion,proceso,valor,alcance,f_actualizacion)
    VALUES (?,'personas.ver',2,1,1,1,'eleccion',NOW())",[random_bytes(16)]);
file_put_contents($temporaryDirectory.'/territory-performance.json',json_encode($stats,JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
file_put_contents($temporaryDirectory.'/territory-fixtures.json',json_encode(['process'=>$processIds[0],'otherProcess'=>$processIds[1],'password'=>$password]));
echo json_encode($stats,JSON_UNESCAPED_UNICODE)."\nEvidencias: $temporaryDirectory\n";
