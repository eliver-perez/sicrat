<?php

declare(strict_types=1);

$territoryDb = new App\Repositories\CommonRepository($connection);
$territory = new App\Services\Territory\Catalog($territoryDb);
$stateId = $territoryDb->one("SELECT id FROM estados WHERE estado='Tamaulipas' LIMIT 1")['id'];
foreach ($territoryDb->rows("SELECT clave,nombre FROM geo_areas WHERE entidad='28' AND CHAR_LENGTH(clave)=5") as $municipality) {
    if (!$territoryDb->one('SELECT id FROM municipios WHERE estado=? AND (clave=? OR clave=?)',
        [$stateId,$municipality['clave'],substr($municipality['clave'],2)])) {
        $territoryDb->execute('INSERT INTO municipios (estado,clave,municipio) VALUES (?,?,?)',
            [$stateId,$municipality['clave'],$municipality['nombre']]);
    }
}
App\Services\Statistics\Geometries::install($connection,dirname(__DIR__).'/database/geometries/tamaulipas');
$before = $territoryDb->rows('SELECT * FROM geo_municipios_vinculos ORDER BY version,clave');
verify(count($before)===43,'Etapa 6B: verifica los 43 vínculos del catálogo en la base de ensayo.');
$version = 'mg-eic-2025-edicion-2026';
$public = '/api/territory';
$geometry = new App\Services\Territory\Geometry();
$withHole = ['type'=>'MultiPolygon','coordinates'=>[
    [[[0,0],[2,0],[2,2],[0,2],[0,0]],[[.5,.5],[1.5,.5],[1.5,1.5],[.5,1.5],[.5,.5]]],
    [[[4,4],[5,4],[5,5],[4,5],[4,4]]],
]];
foreach ([[.2,.2,1,'interior'],[1.,1.,1,'exterior'],[2.,1.,0,'limite'],[1.500001,1.,1,'limite'],[4.5,4.5,1,'interior'],[3.,3.,1,'exterior']] as [$x,$y,$accuracy,$status]) {
    verify($geometry::position($withHole,$x,$y,$accuracy)===$status,'Etapa 6B: clasificación espacial con límites, anillos y multipolígonos.');
}
verify(request('guest','GET',$public)['status']===401,'Etapa 6B: la API requiere sesión.');
verify(request('a','GET',$public.'/administration')['status']===403,'Etapa 6B: el inventario administrativo requiere Super Administrador.');
$original = $territoryDb->one("SELECT COUNT(*) n FROM geo_areas WHERE entidad='28'");
verify((int)$original['n']===44,'Etapa 6B: preserva 44 geometrías de la versión anterior.');
$measurement = [];
$downloads = env('SICRAT_TERRITORY_TEST_PACKAGES',dirname(__DIR__).'/storage/private/cartografia');
foreach (['19','28','01'] as $state) {
    $path = $downloads.'/package-'.$state;
    if ($state==='01' && !is_dir($path)) continue;
    $package = new App\Services\Territory\Package($path);
    $summary = $package->validate($territoryDb);
    verify($territoryDb->one('SELECT id FROM geo_territorial_versiones WHERE entidad=? AND version=?',[$state,$version])===null,
        'Etapa 6B: simulación sin escrituras.');
    $started = hrtime(true);
    $package->validate($territoryDb,true);
    $measurement[$state]['import_ms'] = (hrtime(true)-$started)/1e6;
    verify($package->summary($territoryDb)['existing'],'Etapa 6B: el paquete existente se detecta.');
    $package->validate($territoryDb,true);
    $beforeActivation = request('admin','GET',$public)['json']['data']['states'];
    verify(!array_filter($beforeActivation,fn ($item)=>$item['code']===$state && in_array($version,array_column($item['versions'],'version'),true)),
        'Etapa 6B: la importación requiere activación explícita.');
    $territory->activate($state,'INEGI',$version);
    $territorialRelease = $territory->release($state,'INEGI',$version);
    $activation=$territoryDb->one('SELECT activado_utc FROM geo_territorial_activas WHERE fuente=? AND entidad=?',['INEGI',$state]);
    verify($territorialRelease['importado_utc']!==null && $territorialRelease['publicado_utc']>=$territorialRelease['importado_utc']
        && $activation['activado_utc']===$territorialRelease['publicado_utc'],'La primera publicación y activación comparten UTC y conservan el registro de importación.');
    $territory->activate($state,'INEGI',$version);
    verify($territory->release($state,'INEGI',$version)===$territorialRelease
        && $territoryDb->one('SELECT activado_utc FROM geo_territorial_activas WHERE fuente=? AND entidad=?',['INEGI',$state])===$activation,
        'La reactivación de la misma versión conserva su procedencia y las fechas del manifiesto.');
    foreach ($summary['layers'] as $layer=>$totals) {
        $started = hrtime(true);
        $path = $public.'/layer?'.http_build_query(['state'=>$state,'source'=>'INEGI','version'=>$version,'type'=>$layer,'mode'=>'list']);
        $response = request('admin','GET',$path);
        $measurement[$state][$layer]['list_ms'] = (hrtime(true)-$started)/1e6;
        verify($response['status']===200 && count($response['json']['data']['areas'])===$totals['expected'],
            'Etapa 6B: claves importadas coinciden con el catálogo, '.$state.'/'.$layer.': '.substr($response['body'],0,300));
        $viewPath = str_replace('&mode=list','',$path);
        $bbox = '';
        if ($layer==='localidad') {
            verify(request('admin','GET',$viewPath)['status']===422,'Etapa 6B: capa densa exige área visible.');
            $first = $response['json']['data']['areas'][0];
            $bbox = '&bbox='.implode(',',[$first['west']-.03,$first['south']-.03,$first['east']+.03,$first['north']+.03]);
        }
        $started = hrtime(true);
        $view = request('admin','GET',$viewPath.$bbox);
        $measurement[$state][$layer] += ['view_ms'=>(hrtime(true)-$started)/1e6,'features'=>count($view['json']['data']['features'] ?? []),
            'json_bytes'=>strlen($view['body']),'gzip_bytes'=>strlen(gzencode($view['body']))];
        verify($view['status']===200 && $view['json']['data']['features'] && isset($view['headers']['etag']),
            'Etapa 6B: GeoJSON y ETag por versión, '.$state.'/'.$layer.': '.substr($view['body'],0,300));
    }
    if ($state==='19') {
        $inside = $territory->locatePublic($territorialRelease,'municipio',-100.31,25.67,5);
        verify($inside['status']==='interior' && $inside['matches'][0]['code']==='19039','Etapa 6B: centro de Monterrey coincide con el catálogo INEGI.');
        verify($territory->locatePublic($territorialRelease,'municipio',-100.31,25.67,null)['status']==='precision_insuficiente',
            'Etapa 6B: la falta de precisión impide una asignación.');
    }
}
$electoralPath = $downloads.'/package-19-ine';
if (is_dir($electoralPath)) {
    $territoryDb->execute("INSERT INTO estados(estado) VALUES ('Nuevo León')");
    $nl = (int)$connection->lastInsertId();
    $territoryDb->execute("INSERT INTO municipios(estado,clave,municipio) VALUES (?,'019','San Pedro Garza García')",[$nl]);
    $municipality = (int)$connection->lastInsertId();
    $historicalSectionUuid = App\Services\Common\Values::uuid();
    $territoryDb->execute('INSERT INTO secciones_electorales(uuid,estado,municipio,seccion,distrito_local,distrito_federal,registro,f_registro)
        VALUES (?,?,?,356,18,1,1,NOW())',[App\Services\Common\Values::binary($historicalSectionUuid),$nl,$municipality]);
    $sectionId = (int)$connection->lastInsertId();
    $historical = new App\Services\Territory\Package($electoralPath);
    $summary = $historical->validate($territoryDb,true);
    $historicalName = 'ieepcnl-pe-2023-2024';
    try {
        $territory->activate('19','INE',$historicalName);
        throw new RuntimeException('El paquete histórico no se debe activar como vigente.');
    } catch (InvalidArgumentException) {
        verify(true,'Etapa 6B: los paquetes históricos tienen publicación explícita sin activación.');
    }
    $territory->activate('19','INE',$historicalName,true);
    $release = $territory->release('19','INE',$historicalName);
    $nlCatalog = array_column(request('admin','GET',$public)['json']['data']['states'],null,'code')['19'];
    $electoralRelease = array_column($nlCatalog['versions'],null,'version')[$historicalName];
    verify($electoralRelease['status']==='histórica' && $electoralRelease['layers']['seccion']['count']===2912,
        'Etapa 6B: la edición histórica publicada anuncia sus 2,912 secciones.');
    foreach ($summary['layers'] as $type=>$totals) {
        verify(count($territory->areas($release,$type))===$totals['expected'],'Etapa 6B: valida catálogo electoral histórico '.$type);
        $bbox = $type==='seccion' ? '&bbox=-100.4,25.6,-100.2,25.8' : '';
        $url = $public.'/layer?state=19&source=INE&version='.$historicalName.'&type='.$type.$bbox;
        $start = hrtime(true);
        $view = request('admin','GET',$url);
        verify($view['status']===200 && $view['json']['data']['features'],'Etapa 6B: geometrías históricas disponibles a la escala solicitada.');
        $measurement['19-INE'][$type] = ['view_ms'=>(hrtime(true)-$start)/1e6,'features'=>count($view['json']['data']['features']),
            'json_bytes'=>strlen($view['body']),'gzip_bytes'=>strlen(gzencode($view['body']))];
    }
    $selectedSection = $territory->item($release,'seccion','0356');
    $relationships = array_column($selectedSection['relations'],'code','type');
    verify($relationships['distrito_federal']==='01' && $relationships['distrito_local']==='18' && $relationships['municipio_electoral']==='019',
        'Etapa 6B: sección 0356 conserva los vínculos oficiales de su corte.');
    $infoUrl = $public.'/layer?state=19&source=INE&version='.$historicalName.'&type=seccion&mode=info&code=0356';
    $sectionFilter = '/api/persons?territory=1&section='.$historicalSectionUuid;
    verify(!isset(request('admin','GET',$infoUrl)['json']['data']['personsSection']),
        'Etapa 6B: una sección fuera de la elección no ofrece la consulta.');
    $territoryDb->execute('INSERT INTO secciones_procesos(proceso,seccion,activo,registrado_por,fecha) VALUES (?,?,1,1,NOW())',[$dashboardProcess,$sectionId]);
    $territoryDb->execute('UPDATE personas SET seccion=? WHERE id IN (?,?,?)',[$sectionId,$personA,$personC,1]);
    $territoryDb->execute('UPDATE personas SET seccion=? WHERE organizacion=2',[$sectionId]);
    verify(request('admin','GET',$infoUrl)['json']['data']['personsSection']===$historicalSectionUuid,
        'Etapa 6B: la ficha entrega el UUID verificado de la sección de la elección.');
    $listed = request('admin','GET',$sectionFilter)['json']['data']['persons'];
    verify(count($listed)===2 && array_diff(array_column($listed,'id'),[$dashboardPeople['a'],$dashboardPeople['c']])===[],
        'Etapa 6B: el listado territorial filtra por sección, organización y participación activa.');
    verify(!isset(request('c','GET',$infoUrl)['json']['data']['personsSection']) && request('c','GET',$sectionFilter)['status']===403,
        'Etapa 6B: el usuario sin permiso conserva la ficha territorial y no puede consultar Personas.');
    $setRead = "UPDATE permisos_usuarios SET valor=? WHERE usuario=? AND proceso=? AND permiso='personas.ver'";
    $territoryDb->execute($setRead,[1,$dashboardIds['c'],$dashboardProcess]);
    try {
        $scoped = request('c','GET',$sectionFilter);
        verify($scoped['status']===200 && array_column($scoped['json']['data']['persons'],'id')===[$dashboardPeople['c']],
            'Etapa 6B: el listado territorial conserva el alcance propio.');
    } finally {
        $territoryDb->execute($setRead,[0,$dashboardIds['c'],$dashboardProcess]);
    }
}
verify($before===$territoryDb->rows('SELECT * FROM geo_municipios_vinculos ORDER BY version,clave'),
    'Etapa 6B: activación e importación conservan todos los vínculos heredados.');
$inventory = request('admin','GET',$public.'/administration?organization=1');
verify($inventory['status']===200 && count($inventory['json']['data']['releases'])>=3,'Etapa 6B: inventario histórico y actual.');
$inventoryByOrigin = [];
foreach ($inventory['json']['data']['releases'] as $item) {
    $inventoryByOrigin[$item['state']][$item['source']][$item['version']] = $item;
}
$activeRelease = $territoryDb->one("SELECT v.*,a.activado_utc FROM geo_territorial_versiones v
    JOIN geo_territorial_activas a ON a.version=v.id WHERE v.entidad='19' AND v.fuente='INEGI' AND v.version=?",[$version]);
$activeInventory = $inventoryByOrigin['19']['INEGI'][$version];
$timeClass = App\Services\Operations\OperationalTime::class;
verify($activeInventory['cutoff']===$activeRelease['corte'] && $activeInventory['downloaded']===$activeRelease['extraccion']
    && $activeInventory['imported']===$timeClass::local($activeRelease['importado_utc'],$activeRelease['importado'])
    && $activeInventory['importado_utc']===$timeClass::iso($activeRelease['importado_utc'])
    && $activeInventory['publicado_utc']===$timeClass::iso($activeRelease['publicado_utc'])
    && $activeInventory['activado_utc']===$timeClass::iso($activeRelease['activado_utc']),
    'El inventario administrativo presenta tres instantes distintos de los días civiles del original.');
$publicDetail = request('admin','GET',$public.'/layer?state=19&source=INEGI&version='.$version.'&type=municipio&mode=info&code=19039');
verify($publicDetail['status']===200 && $publicDetail['json']['data']['metadata']['cutoff']===$activeInventory['cutoff']
    && $publicDetail['json']['data']['metadata']['downloaded']===$activeInventory['downloaded'],
    'La ficha del mapa y el inventario administrativo presentan los mismos días documentales.');
if (is_dir($electoralPath)) {
    $territoryDb->execute("UPDATE geo_territorial_versiones SET importado=?,importado_utc=NULL WHERE id=?",
        ['2024-02-29 23:59:00',$release['id']]);
    try {
        $mixedInventory = request('admin','GET',$public.'/administration?organization=1')['json']['data']['releases'];
        $historicInventory = array_column(array_filter($mixedInventory,static fn ($row)=>$row['source']==='INE'),null,'version')[$historicalName];
        verify($historicInventory['imported']==='2024-02-29 23:59:00' && $historicInventory['importado_utc']===null
            && $historicInventory['cutoff']===$release['corte'],
            'El inventario mixto conserva la marca histórica literal y su corte independiente.');
    } finally {
        $territoryDb->execute('UPDATE geo_territorial_versiones SET importado=?,importado_utc=? WHERE id=?',
            [$release['importado'],$release['importado_utc'],$release['id']]);
    }
}
$cacheUrl = $public.'/layer?state=19&source=INEGI&version='.$version.'&type=municipio';
$uncompressed = request('admin','GET',$cacheUrl);
$tag = ['If-None-Match: '.$uncompressed['headers']['etag']];
verify(request('admin','GET',$cacheUrl,null,null,$tag)['status']===304,'Etapa 6B: la revalidación condicional reutiliza la geometría.');
$compressed = request('admin','GET',$cacheUrl,null,null,['Accept-Encoding: gzip']);
verify(($compressed['headers']['content-encoding'] ?? '')==='gzip' && gzdecode($compressed['body'])===$uncompressed['body'],
    'Etapa 6B: gzip de la respuesta HTTP conserva el GeoJSON.');
$measurement['19']['municipio']['http_gzip_bytes'] = strlen($compressed['body']);
$csrfTerritory = request('admin','GET','/api/auth/me')['json']['data']['csrf_token'];
verify(request('admin','PUT',$public.'/administration?organization=1',['selection'=>['28'=>['INEGI'=>$version]]],$csrfTerritory)['status']===200,
    'Etapa 6B: guarda la configuración con CSRF.');
verify(count($territory->index($territory->policy(1,1))['states'])===1,'Etapa 6B: el contexto electoral hereda su organización.');
verify(request('admin','GET',$cacheUrl,null,null,$tag)['status']===404,'Etapa 6B: verifica el contexto antes de responder 304.');
verify($territory->index($territory->policy(2,2))['states'][0]['code']!==null,'Etapa 6B: el contexto de otra organización no cambia.');
$territory->setPolicy(1,1,[]);
verify($territory->index($territory->policy(1,1))['states']===[],'Etapa 6B: lista explícitamente vacía.');
$territory->setPolicy(1,1,null);
$territory->setPolicy(1,null,null);
file_put_contents($temporaryDirectory.'/etapa6b-api.json',json_encode($measurement,JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
