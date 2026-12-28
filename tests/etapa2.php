<?php

use App\Core\Http\HttpException;
use App\Core\Http\HttpResponse;
use App\Repositories\CommonRepository;
use App\Services\Common\BackupArchive;
use App\Services\Common\PrivateStorage;
use App\Services\Common\QueueService;
use App\Services\Common\Values;
use App\Services\Geocoding\{Address,Batches,Classifier,Geocoder,Geoapify,LocationIQ,Locations,ProviderBudget,ProviderFailure};
use App\Services\Operations\OperationalTime;

$stageStart = $checks;
$repository = new CommonRepository($connection);
$private = new PrivateStorage($temporaryDirectory.'/private');
$_ENV['PRIVATE_STORAGE_PATH'] = $private->root();
$_SESSION = ['SICRAT_ID'=>1,'SICRAT_GLOBAL_TYPE_CODE'=>'superadmin'];
$orgId = $organizationIds[0];
$otherOrgId = $organizationIds[1];

function stageJson(string $path,string $method='GET',?array $data=null,string $client='admin'): array
{
    global $baseUrl,$temporaryDirectory,$adminToken,$phase3Tokens;
    $handle = curl_init($baseUrl.$path);
    curl_setopt_array($handle,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_CUSTOMREQUEST=>$method,CURLOPT_TIMEOUT=>12,
        CURLOPT_COOKIEFILE=>$temporaryDirectory.'/'.$client.'.cookies',CURLOPT_HTTPHEADER=>[
            'Content-Type: application/json','X-CSRF-Token: '.($phase3Tokens[$client] ?? $adminToken)
        ]]);
    if ($data!==null) curl_setopt($handle,CURLOPT_POSTFIELDS,Values::json($data));
    $body = curl_exec($handle);
    return ['status'=>curl_getinfo($handle,CURLINFO_HTTP_CODE),'data'=>json_decode((string) $body,true),'body'=>$body];
}

function stagePhoto(string $path,string $source,array $fields=[],string $client='admin'): array
{
    global $baseUrl,$temporaryDirectory,$adminToken,$phase3Tokens;
    $handle = curl_init($baseUrl.$path);
    curl_setopt_array($handle,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_POST=>true,CURLOPT_TIMEOUT=>15,
        CURLOPT_COOKIEFILE=>$temporaryDirectory.'/'.$client.'.cookies',CURLOPT_HTTPHEADER=>[
            'X-CSRF-Token: '.($phase3Tokens[$client] ?? $adminToken)
        ],CURLOPT_POSTFIELDS=>['photo'=>new CURLFile($source,'application/octet-stream','muestra.jpg'),...$fields]]);
    $body = curl_exec($handle);
    return ['status'=>curl_getinfo($handle,CURLINFO_HTTP_CODE),'data'=>json_decode((string) $body,true),'body'=>$body];
}

$state = $repository->insert("INSERT INTO estados (estado) VALUES ('Tamaulipas prueba Etapa 2')",[]);
$municipality = $repository->insert("INSERT INTO municipios (estado,municipio) VALUES (?,'Miguel Alemán')",[$state]);
$otherMunicipality = $repository->insert("INSERT INTO municipios (estado,municipio) VALUES (?,'Municipio alternativo')",[$state]);
$localities = [];
foreach (['Arcabuz'=>'88340','Guardados de Arriba'=>'88321','Los Guerra'=>'88310','San Antonio de Reyna'=>'88346'] as $name=>$zip) {
    $localities[$name] = $repository->insert('INSERT INTO localidades (municipio,localidad,codigo_postal) VALUES (?,?,?)',[$municipality,$name,$zip]);
}
$otherLocality = $repository->insert("INSERT INTO localidades (municipio,localidad) VALUES (?,'Otra localidad')",[$otherMunicipality]);
$neighborhood = $repository->insert("INSERT INTO colonias (localidad,colonia,codigo_postal) VALUES (?,'Colonia de referencia','88310')",[$localities['Los Guerra']]);

$plain = phase3Ok('/api/persons','POST',['organization'=>$orgId,'name'=>'Domicilio rural etapa dos','locality'=>$localities['Arcabuz'],'postal_code'=>'88340'])['id'];
$plainPath = '/api/persons/'.$plain;
$person = phase3Ok($plainPath);
verify($person['photo']===null && $person['neighborhood']===null && $person['postal_code']==='88340'
    && $person['location']['localidad']==='Arcabuz','Alta rural sin colonia y con CP conserva catálogo.');
verify(count(phase3Ok('/api/municipalities/'.$municipality.'/localities')['localities'])===4
    && phase3Ok('/api/localities/'.$localities['Arcabuz'].'/neighborhoods')['neighborhoods']===[],'Catálogo independiente para las cuatro referencias.');
phase3Status(422,$plainPath,'PUT',['locality'=>$localities['Arcabuz'],'neighborhood'=>$neighborhood]);
phase3Ok($plainPath,'PUT',['locality'=>$localities['Los Guerra'],'neighborhood'=>$neighborhood,'latitude'=>26,'longitude'=>-99,'coordinate_source'=>'gps']);
$gpsPerson = phase3Ok($plainPath);
$capturedAddress = $repository->one("SELECT d.coordenadas_obtenidas_utc,d.actualizacion_utc,a.fecha_utc
    FROM personas_domicilios d JOIN personas p ON p.id=d.persona
    JOIN auditoria a ON a.entidad_id=p.id AND a.entidad='personas' AND a.accion='domicilio'
    WHERE p.uuid=? ORDER BY a.id DESC LIMIT 1",[Values::binary($plain)]);
verify($capturedAddress && $capturedAddress['coordenadas_obtenidas_utc']!==null
    && $capturedAddress['coordenadas_obtenidas_utc']===$capturedAddress['actualizacion_utc']
    && $capturedAddress['actualizacion_utc']===$capturedAddress['fecha_utc']
    && $gpsPerson['coordinates_obtained_at_utc']===OperationalTime::iso($capturedAddress['fecha_utc']),
    'La coordenada manual, el domicilio, su detalle y auditoría comparten el instante.');
phase3Ok($plainPath,'PUT',['locality'=>$otherLocality,'neighborhood'=>'']);
$person = phase3Ok($plainPath);
verify($person['location']['municipio']==='Municipio alternativo' && $person['postal_code']==='88340'
    && $person['coordinates_origin']==='gps' && $person['coordinates_need_review'] && (float) $person['latitude']===26.0
    && $person['coordinates_obtained_at_utc']===$gpsPerson['coordinates_obtained_at_utc'],
    'Cambiar de municipio mantiene el CP y las coordenadas, y marca revisión.');
$legacy = phase3Ok('/api/persons','POST',['organization'=>$orgId,'name'=>'Histórica etapa dos'])['id'];
$legacyInternal = $repository->one('SELECT id FROM personas WHERE uuid=?',[Values::binary($legacy)])['id'];
$repository->execute('INSERT INTO personas_domicilios (persona,colonia,codigo_postal,latitud,longitud) VALUES (?,?,?,?,?)',
    [$legacyInternal,$neighborhood,'DATO VIEJO',26,-99]);
phase3Ok('/api/persons/'.$legacy,'PUT',['phone'=>'5551234567']);
$history = phase3Ok('/api/persons/'.$legacy);
verify($history['location']['localidad']==='Los Guerra' && $history['postal_code']==='DATO VIEJO'
    && $history['coordinates_origin']==='historica' && $history['coordinates_obtained_at_utc']===null,
    'Ficha histórica conserva CP y resuelve la localidad desde la relación conocida.');
$settingsPath = '/api/organizations/'.$orgId.'/person-map';
$initialMap = phase3Ok('/api/persons/map?view=initial');
verify($initialMap===phase3Ok($settingsPath) && $initialMap['updated_at_utc']===null,
    'La configuración inicial sin referencia canónica conserva UTC nulo en el mapa y Administración.');
$updatedMap = phase3Ok($settingsPath,'PUT',['latitude'=>26,'longitude'=>-99,'zoom'=>9]);
$mapEdit = $repository->one("SELECT m.fecha_utc,a.fecha_utc audit_utc,a.datos_anteriores
    FROM organizaciones_mapa m JOIN auditoria a ON a.entidad_id=m.organizacion
    WHERE m.organizacion=1 AND a.entidad='organizaciones_mapa' AND a.accion='configurar' ORDER BY a.id DESC LIMIT 1");
verify($updatedMap===phase3Ok('/api/persons/map?view=initial') && $updatedMap===phase3Ok($settingsPath)
    && $updatedMap['updated_at_utc']===OperationalTime::iso($mapEdit['fecha_utc'])
    && $mapEdit['fecha_utc']===$mapEdit['audit_utc']
    && json_decode($mapEdit['datos_anteriores'],true)['updated_at_utc']===null,
    'El mapa inicial, Administración, BD y Auditoría concuerdan después de editar centro y zoom.');
$importPath = $temporaryDirectory.'/etapa2-import.csv';
file_put_contents($importPath,"Nombre,Localidad,Código postal,Municipio,Estado\nRural importada etapa dos,San Antonio de Reyna,88346,Miguel Alemán,Tamaulipas prueba Etapa 2\n");
$import = apiData(uploadImport('capture',$captureToken,$importPath,$orgId));
$rows = prepareImport($import['id'],['name'=>0,'locality'=>1,'postal_code'=>2,'municipality'=>3,'state'=>4],1,$captureToken);
verify(count($rows)===1 && $rows[0]['state']!=='invalido','Importación revisa localidad y CP sin colonia.');
finishImport($import['id'],$captureToken);
$imported = $repository->one("SELECT d.localidad,d.codigo_postal,d.colonia FROM personas p JOIN personas_domicilios d ON d.persona=p.id
    WHERE p.nombre='Rural importada etapa dos'");
verify($imported && (int) $imported['localidad']===$localities['San Antonio de Reyna'] && $imported['codigo_postal']==='88346'
    && $imported['colonia']===null,'La aplicación de importación guarda el domicilio rural.');

$jpeg = $temporaryDirectory.'/etapa2-photo.jpg';
$image = imagecreatetruecolor(800,600);
imagefilledrectangle($image,0,0,399,599,imagecolorallocate($image,220,30,20));
imagefilledrectangle($image,400,0,799,599,imagecolorallocate($image,15,30,230));
imagejpeg($image,$jpeg);
$tiff = "II\x2A\x00\x08\x00\x00\x00\x01\x00\x12\x01\x03\x00\x01\x00\x00\x00\x06\x00\x00\x00\x00\x00\x00\x00";
$exif = "Exif\0\0".$tiff;
$original = file_get_contents($jpeg);
file_put_contents($jpeg,substr($original,0,2)."\xFF\xE1".pack('n',strlen($exif)+2).$exif.substr($original,2));
$invalid = $temporaryDirectory.'/etapa2-invalid.svg';
file_put_contents($invalid,'<svg xmlns="http://www.w3.org/2000/svg"></svg>');
$wide = $temporaryDirectory.'/etapa2-wide.png';
imagepng(imagecreatetruecolor(12001,1),$wide);
$big = $temporaryDirectory.'/etapa2-large.jpg';
file_put_contents($big,$original.str_repeat('x',1048576));
$invalidCreation = stagePhoto('/api/persons',$invalid,['name'=>'Creación inválida con foto','organization'=>$orgId]);
verify($invalidCreation['status']===422 && !$repository->one("SELECT id FROM personas WHERE nombre='Creación inválida con foto'"),
    'Una fotografía inválida no crea una persona parcial.');
verify(stagePhoto($plainPath.'/photo',$big)['status']===422,'Carga superior al máximo configurado se rechaza.');
verify(stagePhoto($plainPath.'/photo',$wide)['status']===422,'Dimensión de entrada superior al máximo se rechaza.');
$created = stagePhoto('/api/persons',$jpeg,['name'=>'Fotografía Etapa Dos','organization'=>$orgId,'locality'=>$localities['Guardados de Arriba']]);
verify($created['status']===201,'Alta multipart con fotografía: '.$created['body']);
$photoPerson = $created['data']['data']['id'];
$photoPath = '/api/persons/'.$photoPerson;
$photo = phase3Ok($photoPath)['photo'];
$full = request('admin','GET','/media/'.$photo);
$thumb = request('admin','GET','/media/'.$photo.'?size=thumb');
verify($full['status']===200 && str_contains($full['headers']['cache-control'],'no-store')
    && getimagesizefromstring($full['body'])[0]===600 && getimagesizefromstring($full['body'])[1]===800
    && getimagesizefromstring($thumb['body'])[0]===240 && getimagesizefromstring($thumb['body'])[1]===320,'Fotografía completa y miniatura vertical protegidas.');
$decoded = imagecreatefromstring($full['body']);
$top = imagecolorsforindex($decoded,imagecolorat($decoded,256,5));
$bottom = imagecolorsforindex($decoded,imagecolorat($decoded,300,794));
verify($top['red']>$top['blue'] && $bottom['blue']>$bottom['red'] && !str_contains($full['body'],'EXIF'),
    'Orientación JPEG verificada por píxeles y salida WebP sin metadatos.');
verify(request('guest','GET','/media/'.$photo)['status']===401,'La fotografía requiere sesión.');
$other = phase3Ok('/api/persons','POST',['organization'=>$otherOrgId,'name'=>'Aislamiento para fotografía'])['id'];
$external = stagePhoto('/api/persons/'.$other.'/photo',$jpeg);
verify($external['status']===200 && in_array(request('capture','GET','/media/'.$external['data']['data']['photo'])['status'],[403,404],true),
    'El acceso a la foto de otra organización se rechaza.');
$late = stagePhoto($plainPath.'/photo',$jpeg);
verify($late['status']===200 && phase3Ok($plainPath)['photo']===$late['data']['data']['photo'],'Carga posterior disponible en la ficha.');
$album = phase3Ok($photoPath.'/photos');
verify($album['items'][0]['id']===$photo && $album['items'][0]['profile'] && $album['items'][0]['by']!=='' && $album['items'][0]['date'],
    'La primera fotografía es el perfil y registra quién la cargó y cuándo.');
$secondUpload = stagePhoto($photoPath.'/photo',$jpeg,['action'=>'add']);
$pair = phase3Ok($photoPath.'/photos')['items'];
verify($secondUpload['status']===200 && count($pair)===2 && $pair[0]['id']===$photo,'Agregar otra foto conserva la primera referencia.');
$alternate = $pair[1]['id'];
phase3Ok($photoPath.'/photo','POST',['action'=>'profile','target'=>$alternate]);
verify(phase3Ok($photoPath)['photo']===$alternate && request('admin','GET','/media/'.$photo)['status']===200,'Seleccionar el perfil conserva ambas normales.');
phase3Ok($photoPath.'/photo','POST',['action'=>'crop','target'=>$alternate,'crop_zoom'=>2,'crop_x'=>1]);
verify(request('admin','GET','/media/'.$alternate)['body']===$full['body'] && request('admin','GET','/media/'.$alternate.'?size=thumb')['body']!==$thumb['body'],
    'El encuadre regenera sólo la miniatura.');
phase3Ok($photoPath.'/photo','DELETE',['target'=>$alternate]);
verify(phase3Ok($photoPath)['photo']===$photo && request('admin','GET','/media/'.$alternate)['status']===404,
    'Retirar el perfil selecciona la otra fotografía privada.');
$limits=phase3Ok('/api/photo-settings');
phase3Status(403,'/api/photo-settings','PUT',$limits,'manager');
phase3Status(422,'/api/photo-settings','PUT',['quality'=>101]+$limits);
verify(phase3Ok('/api/photo-settings')['quality']===$limits['quality'],'Una configuración inválida no cambia la calidad activa.');
phase3Ok('/api/photo-settings','PUT',['quality'=>75,'thumbnail'=>72]+$limits);
verify(phase3Ok('/api/photo-settings')['thumbnail']===72,'La configuración global admite calidades independientes.');
phase3Ok('/api/photo-settings','PUT',['count'=>1]+$limits);
verify(stagePhoto($photoPath.'/photo',$jpeg,['action'=>'add'])['status']===409,'Límite configurable de galería en servidor.');
phase3Ok('/api/photo-settings','PUT',$limits);
$oldRow = $repository->one('SELECT ruta FROM archivos WHERE uuid=?',[Values::binary($photo)]);
$replacement = stagePhoto($photoPath.'/photo',$jpeg,['crop_x'=>'1','crop_y'=>'0','crop_zoom'=>'2']);
verify($replacement['status']===200 && phase3Ok($photoPath)['photo']!==$photo && !is_file($private->path($oldRow['ruta']))
    && request('admin','GET','/media/'.$photo)['status']===404,'Sustitución elimina la versión física anterior y protege su URL.');
$newPhoto = $replacement['data']['data']['photo'];
$newRow = $repository->one('SELECT ruta FROM archivos WHERE uuid=?',[Values::binary($newPhoto)]);
$storageDirectory = $private->path('archivos/fotografias');
rename($storageDirectory,$storageDirectory.'-test');
file_put_contents($storageDirectory,'bloqueo de prueba');
try {
    verify(stagePhoto($photoPath.'/photo',$jpeg)['status']>=400 && phase3Ok($photoPath)['photo']===$newPhoto,
        'Fallo de almacenamiento conserva la referencia vigente.');
} finally {
    unlink($storageDirectory);
    rename($storageDirectory.'-test',$storageDirectory);
}
$backupExtra = stagePhoto($photoPath.'/photo',$jpeg,['action'=>'add']);
$extraId = phase3Ok($photoPath.'/photos')['items'][1]['id'];
phase3Ok($photoPath.'/photo','POST',['action'=>'crop','target'=>$extraId,'crop_x'=>0,'crop_zoom'=>2]);
$galleryPaths = array_column($repository->rows("SELECT v.ruta FROM archivos_variantes v JOIN archivos a ON a.id=v.archivo WHERE a.uuid=?",[Values::binary($extraId)]),'ruta');
$archive = new BackupArchive($private);
$snapshot = $archive->snapshot();
$manifest = ['files'=>$snapshot,'changed'=>array_keys($snapshot),'deleted'=>[]];
$zip = $temporaryDirectory.'/stage-archive.zip';
$restore = new PrivateStorage($temporaryDirectory.'/stage-restore');
$archive->create($zip,$manifest);
$archive->extract($zip,$manifest,$restore);
verify(hash_file('sha256',$restore->path($newRow['ruta']))===hash_file('sha256',$private->path($newRow['ruta']))
    && is_file($restore->path(dirname($newRow['ruta']).'/thumb.webp')), 'Respaldo y restauración verifican ambos archivos.');
verify($backupExtra['status']===200 && count($galleryPaths)===2 && array_reduce($galleryPaths,
    fn($ok,$path)=>$ok && hash_file('sha256',$restore->path($path))===hash_file('sha256',$private->path($path)),true),
    'El respaldo conserva también la fotografía secundaria y su encuadre independiente.');
if (in_array('--phase4',$argv,true)) {
    $photoRestoreDb = 'sicrat_phase1_test_'.bin2hex(random_bytes(6));
    $connection->exec('CREATE DATABASE `'.$photoRestoreDb.'` CHARACTER SET utf8mb4');
    try {
        $restoreFiles = $temporaryDirectory.'/restored-person-photos';
        $_ENV['RESTORE_FILES_PATH'] = $restoreFiles;
        $_ENV['RESTORE_DATABASE'] = $photoRestoreDb;
        foreach ($scheduled ?? [] as $scheduledBackup) $backups->perform($scheduledBackup);
        $backupId = $backups->request('completo');
        $backups->perform($backupId);
        $backups->verify($backupId);
        $preview = $restores->preview($backupId);
        $restoreId = $restores->request($backupId,$preview['confirmation'],$preview['review']);
        $restores->perform($restoreId);
        $restoredGallery = $repository->rows('SELECT v.ruta FROM `'.$photoRestoreDb.'`.archivos_variantes v
            JOIN `'.$photoRestoreDb.'`.archivos a ON a.id=v.archivo WHERE a.uuid=?',[Values::binary($extraId)]);
        verify(count($restoredGallery)===2 && array_reduce($restoredGallery,
            fn($ok,$entry)=>$ok && is_file($restoreFiles.'/'.$entry['ruta'])
                && hash_file('sha256',$restoreFiles.'/'.$entry['ruta'])===hash_file('sha256',$private->path($entry['ruta'])),true),
            'La restauración completa conserva las dos variantes de la foto secundaria y su encuadre.');
        $restored = $repository->one('SELECT a.ruta FROM `'.$photoRestoreDb.'`.personas p
            JOIN `'.$photoRestoreDb.'`.archivos a ON a.id=p.fotografia WHERE p.uuid=?',[Values::binary($photoPerson)]);
        verify($restored && $restored['ruta']===$newRow['ruta']
            && hash_file('sha256',$restoreFiles.'/'.$restored['ruta'])===hash_file('sha256',$private->path($newRow['ruta']))
            && is_file($restoreFiles.'/'.dirname($restored['ruta']).'/thumb.webp'),
            'Restauración completa reconstruye la referencia de persona y ambas variantes.');
    } finally {
        $connection->exec('DROP DATABASE `'.$photoRestoreDb.'`');
    }
}
phase3Ok($plainPath.'/photo','DELETE');
verify(phase3Ok($plainPath)['photo']===null && request('admin','GET','/media/'.$late['data']['data']['photo'])['status']===404,
    'Retiro elimina acceso y deja la ficha sin fotografía.');

$address = new Address(['street'=>'  Av. México  ','exterior_number'=>'12','locality'=>'Arcabuz','municipality'=>'Miguel Alemán',
    'state'=>'Tamaulipas','interior_number'=>'76','phone'=>'555999999','name'=>'DATO PRIVADO']);
verify($address->text()==='avenida mexico 12, arcabuz, miguel aleman, tamaulipas, México'
    && $address->fingerprint()===(new Address([...$address->original,'interior_number'=>'99']))->fingerprint(),'Normalización estable y exclusión de datos ajenos.');
$result = ['lat'=>26.3,'lon'=>-99.3,'formatted'=>'Avenida México 12','street'=>'Avenida México','housenumber'=>'12',
    'city'=>'Arcabuz','county'=>'Miguel Alemán','state'=>'Tamaulipas','country_code'=>'mx','result_type'=>'building',
    'rank'=>['confidence_building_level'=>0.98,'match_type'=>'full_match']];
$liRow = ['lat'=>'26.3','lon'=>'-99.3','display_name'=>'Arcabuz','address'=>['village'=>'Arcabuz','county'=>'Miguel Alemán',
    'state'=>'Tamaulipas','country_code'=>'mx'],'matchquality'=>['matchlevel'=>'locality','matchtype'=>'centroid','matchcode'=>'approximate']];
$calls = [];
$li = new LocationIQ('LI-mock',function ($method,$url,$options) use (&$calls,$liRow) {
    $calls[]='locationiq';
    verify(!str_contains($url,'555999999') && !str_contains($url,'PRIVADO'),'No se envían datos personales.');
    return new HttpResponse(200,Values::json([$liRow]));
});
$geo = new Geoapify('GEO-mock',function ($method,$url,$options) use (&$calls,$result) {
    $calls[] = match (true) {
        $method==='POST'=>'submit',
        str_contains($url,'batch/geocode')=>'poll',
        default=>'geoapify',
    };
    if ($method==='POST') {
        $GLOBALS['stage_remote_addresses'] = $options['json'];
        return new HttpResponse(202,'{"id":"remoto_simulado"}');
    }
    if (str_contains($url,'batch/geocode')) {
        $rows = array_map(fn ($text)=>[...$result,'city'=>str_contains($text,'guardados') ? 'Guardados de Arriba' : 'Arcabuz',
            'query'=>['text'=>$text]],$GLOBALS['stage_remote_addresses']);
        return new HttpResponse(200,Values::json($rows));
    }
    return new HttpResponse(200,Values::json(['results'=>[$result]]));
});
$classifier = new Classifier();
verify($classifier->evaluate($address,$geo->search($address))['classification']==='inmueble','Geoapify identifica evidencia de inmueble.');
verify($classifier->evaluate($address,$li->search($address))['classification']==='localidad','LocationIQ conserva la granularidad de área.');
$mockCandidates = fn (array $rows)=>(new Geoapify('mock',fn()=>new HttpResponse(200,Values::json(['results'=>$rows]))))->search($address);
verify($classifier->evaluate($address,$mockCandidates([[...$result,'country_code'=>'us'],$result]))['classification']==='inmueble',
    'Descarta el primer candidato si contradice al país.');
verify($classifier->evaluate($address,$mockCandidates([$result,[...$result,'lat'=>26.4]]))['classification']==='ambigua','Candidatos iguales con puntos distintos requieren revisión.');
verify($classifier->evaluate($address,$mockCandidates([[...$result,'rank'=>[]]]))['classification']==='calle','Número coincidente sin evidencia se clasifica como calle.');
verify($classifier->evaluate($address,$mockCandidates([[...$result,'state'=>'Sonora']]))['classification']==='incorrecta','Estado contradictorio impide coincidencia útil.');
verify($classifier->evaluate($address,[])['classification']==='sin_resultado','Sin candidatos conserva estado específico.');
foreach ([429=>'frecuencia',500=>'proveedor',401=>'credenciales'] as $status=>$reason) {
    $mock = new Geoapify('mock',fn()=>new HttpResponse($status,'{}',['Retry-After'=>'90']));
    try { $mock->search($address); throw new RuntimeException('Se esperaba error normalizado.'); }
    catch (ProviderFailure $error) { verify($error->reason===$reason && ($status!==429 || $error->retryAfter===90),'Error HTTP normalizado '.$status); }
}
try { (new Geoapify('mock',fn()=>throw new HttpException('timeout secreto',28)))->search($address); throw new RuntimeException('Falta timeout.'); }
catch (ProviderFailure $error) { verify($error->reason==='timeout' && !str_contains($error->getMessage(),'secreto'),'Timeout saneado.'); }

$locations = new Locations($repository);
foreach ([
    ['uno','Escuela pública de Arcabuz',$address->original],
    ['otro','Escuela duplicada de Arcabuz',$address->original],
    ['dos','Escuela de Guardados de Arriba',[...$address->original,'locality'=>'Guardados de Arriba']],
] as [$key,$name,$components]) {
    $locations->register(1,1,['key'=>$key,'name'=>$name,'purpose'=>'instalacion_publica','source'=>'https://www.inegi.org.mx/','address'=>$components]);
}
$ids = [];
foreach ($repository->rows('SELECT uuid,clave FROM geografia_ubicaciones WHERE organizacion=1') as $row) $ids[$row['clave']] = $row['uuid'];
$geoBase = '/api/organizations/'.$orgId.'/geocoding';
verify(stageJson('/api/geocoding/configuration','GET',null,'capture')['status']===403,'Configuración exclusiva del administrador.');
verify(stageJson($geoBase.'/batches','POST',['locations'=>[$photoPerson]])['status']===404
    && stageJson($geoBase.'/batches','POST',['locations'=>[$ids['uno']],'address'=>['street'=>'valor arbitrario']])['status']===422,
    'No admite una persona ni direcciones arbitrarias por API.');
$foreign = '/api/organizations/'.$otherOrgId.'/geocoding/batches';
verify(stageJson($foreign,'POST',['locations'=>[$ids['uno']]])['status']===404,'Catálogo geográfico aislado por organización.');
try {
    $locations->register(1,1,['key'=>'sintetica','name'=>'No admitida','purpose'=>'sintetica','source'=>'prueba','address'=>$address->original]);
    throw new RuntimeException('Se admitió uso sintético fuera de pruebas.');
} catch (App\Core\HttpError $error) { verify($error->statusCode===403,'Uso sintético deshabilitado por defecto.'); }
$config = stageJson('/api/geocoding/configuration','PUT',['provider'=>'geoapify','daily'=>3001]);
verify($config['status']===422,'No aumenta el riesgo de cargos sobre el máximo de servidor.');
$batches = new Batches($repository,new Geocoder($repository,['geoapify'=>$geo,'locationiq'=>$li]));
$start = stageJson($geoBase.'/batches','POST',['locations'=>array_values($ids)]);
verify($start['status']===202 && $start['data']['data']['unique']===2,'Trabajo persistente deduplica por dirección.');
$lot = $start['data']['data']['id'];
$batchTime=$repository->one('SELECT creado_en,actualizado_en,generacion,paso FROM geocodificacion_lotes WHERE id=?',[$lot]);
$batchAudit=$repository->one("SELECT fecha_utc FROM auditoria WHERE referencia=? AND accion='solicitar' AND entidad='geocodificacion'",[$lot]);
$batchJob=$repository->one("SELECT fecha_utc FROM trabajos WHERE tipo='geocodificacion' AND idempotencia=?",
    [hash('sha256',$lot.':'.$batchTime['generacion'].':'.$batchTime['paso'])]);
verify($batchTime['creado_en']===$batchTime['actualizado_en'] && $batchTime['creado_en']===($batchAudit['fecha_utc'] ?? null)
    && $batchTime['creado_en']===($batchJob['fecha_utc'] ?? null),'La solicitud del lote y la cola comparten el instante UTC con la auditoría.');
$queue = new QueueService($repository);
$run = function () use ($queue,$repository,$batches) {
    $repository->execute("UPDATE trabajos SET disponible_utc=UTC_TIMESTAMP() WHERE tipo='geocodificacion' AND estado IN ('pendiente','reintento')");
    $job = $queue->claim('etapa2','geocodificacion',30);
    if (!$job) return false;
    try {
        $payload = $job['payload'];
        $batches->tick($payload['lote'],(int) $job['organizacion'],$payload['generacion'],$payload['paso']);
    } finally { $queue->finish($job); }
    return true;
};
$calls = [];
$run();
verify($calls===['submit'] && $repository->one('SELECT remoto FROM geocodificacion_lotes WHERE id=?',[$lot])['remoto']==='remoto_simulado',
    'Alta remota única y persistida antes del sondeo.');
verify($batches->detail(1,$lot)['usage'][0]['reserved']===1.0,
    'El trabajo remoto conserva una reserva persistente para el primer sondeo.');
$batches->control(1,$lot,'pausar');
$run();
verify($calls===['submit'],'Pausa invalida el paso previamente programado.');
$batches->control(1,$lot,'reanudar');
while ($run()) {}
$done = stageJson($geoBase.'/batches/'.$lot)['data']['data'];
verify($done['state']==='completado' && $done['processed']===2 && $done['avoided']===1 && $calls===['submit','poll'],
    'Reanuda con un solo sondeo, deduplica y registra progreso: '.Values::json([$done,$calls]));
$confirmed = stageJson($geoBase.'/batches/'.$lot.'/locations/'.$ids['uno'],'PUT',['action'=>'confirmar']);
verify($confirmed['status']===200 && $confirmed['data']['data']['origin']==='geocodificacion'
    && $confirmed['data']['data']['verification']==='verificada','Confirma sólo una sugerencia de inmueble explícitamente.');
$reviewTime=$repository->one("SELECT u.obtenida_en,u.verificada_en,a.fecha_utc FROM geografia_ubicaciones u JOIN auditoria a
    ON a.entidad_id=u.id AND a.accion='confirmar' AND a.entidad='geografia_ubicaciones' WHERE u.uuid=?",[$ids['uno']]);
verify($reviewTime && $reviewTime['obtenida_en']===$reviewTime['verificada_en'] && $reviewTime['obtenida_en']===$reviewTime['fecha_utc']
    && $confirmed['data']['data']['verified_at_utc']===OperationalTime::iso($reviewTime['obtenida_en']),
    'Obtención, verificación, auditoría y API conservan el mismo instante de revisión.');
$manual = stageJson($geoBase.'/locations/'.$ids['otro'].'/point','PUT',
    ['latitude'=>26.4,'longitude'=>-99.2,'origin'=>'gps','version'=>1,'coordinate_revision'=>1]);
verify($manual['status']===200 && $manual['data']['data']['origin']==='gps'
    && stageJson($geoBase.'/batches/'.$lot.'/locations/'.$ids['otro'],'PUT',['action'=>'confirmar'])['status']===409,
    'El candidato nunca sobrescribe GPS.');
verify(stageJson($geoBase.'/locations/'.$ids['otro'].'/point','PUT',
    ['latitude'=>26.3,'longitude'=>-99.3,'version'=>1,'coordinate_revision'=>1,'replace'=>true])['status']===409,
    'La versión de coordenadas evita carreras al reemplazar un punto.');
$newLot = $batches->start(1,[$ids['uno']],'geoapify')['id'];
$run();
verify($batches->detail(1,$newLot)['avoided']===1 && $calls===['submit','poll'],'Reutiliza resultado vigente sin llamadas.');
$cacheTime=$repository->one('SELECT i.id,i.expira_en,c.expira_en cache_utc FROM geocodificacion_items i
    JOIN geocodificacion_cache c ON c.organizacion=1 AND i.proveedor=c.proveedor AND i.huella=c.huella
    WHERE i.lote=?',[$newLot]);
verify($cacheTime && $cacheTime['expira_en']===$cacheTime['cache_utc'],'Reutilizar una sugerencia conserva el corte absoluto de la caché.');
$cancelled = $batches->start(1,[$ids['dos']],'locationiq')['id'];
$batches->control(1,$cancelled,'cancelar');
$run();
verify($batches->detail(1,$cancelled)['state']==='cancelado' && $calls===['submit','poll'],'Cancelar impide la consulta nueva.');
$budget = new ProviderBudget($repository);
$repository->execute("UPDATE geocodificacion_proveedores SET tope_diario=1,margen=0 WHERE proveedor='geoapify'");
try {
    $budget->call($geo,'consulta',1,null,fn()=>throw new RuntimeException('No debe enviarse.'));
    throw new RuntimeException('No se aplicó la cuota.');
} catch (ProviderFailure $error) { verify($error->reason==='espera' && $error->retryAfter>0,'La cuota compartida impide consumos adicionales y programa espera.'); }
$quotaClock = OperationalTime::fromUtc('2032-03-01 00:00:05');
$sqlZone = $connection->query('SELECT @@session.time_zone')->fetchColumn();
$quotaSample = $repository->insert("INSERT INTO geocodificacion_consumo (proveedor,operacion,unidades,estado,fecha)
    VALUES ('geoapify','consulta',1,'estimado','2032-02-29 23:59:55')",[]);
try {
    $connection->exec('SET timestamp='.$quotaClock->getTimestamp());
    foreach (['+09:00','-08:00'] as $offset) {
        $connection->exec('SET time_zone='.$connection->quote($offset));
        try {
            $budget->call($geo,'consulta',1,null,fn()=>throw new RuntimeException('No debe enviarse.'));
            throw new RuntimeException('No se aplicó la cuota.');
        } catch (ProviderFailure $error) {
            verify($error->reason==='espera' && $error->retryAfter===86391,
                'La cuota de 24 horas y el reintento son absolutos con una sesión SQL '.$offset.'.');
        }
    }
} finally {
    $connection->exec('SET timestamp=0');
    $connection->exec('SET time_zone='.$connection->quote($sqlZone));
    $repository->execute('DELETE FROM geocodificacion_consumo WHERE id=?',[$quotaSample]);
}
$repository->execute("UPDATE geocodificacion_proveedores SET tope_diario=3000,margen=10 WHERE proveedor='geoapify'");
$connection->exec("DELETE FROM geocodificacion_consumo WHERE lote IS NULL");
$connection->exec("UPDATE geocodificacion_proveedores SET tope_diario=100,por_segundo=1,margen=0 WHERE proveedor='geoapify'");
$connection->exec("UPDATE geocodificacion_consumo SET fecha=UTC_TIMESTAMP()-INTERVAL 2 MINUTE");
$gate = $temporaryDirectory.'/quota-go';
$writers = [];
for ($worker=0; $worker<2; $worker++) {
    $name = $temporaryDirectory.'/quota-'.$worker.'.out';
    $writers[] = [proc_open([PHP_BINARY,__DIR__.'/etapa2-quota-writer.php',$gate],
        [0=>['file','/dev/null','r'],1=>['file',$name,'w'],2=>['file',$name.'.err','w']],$writerPipes,dirname(__DIR__),$environment),$name];
}
touch($gate);
$admissions = [];
foreach ($writers as [$writer,$output]) {
    verify(is_resource($writer) && proc_close($writer)===0,'Proceso concurrente de cuota finaliza.');
    $admissions[] = trim(file_get_contents($output));
}
sort($admissions);
verify($admissions===['admitida','espera'],'Dos conexiones simultáneas comparten la frecuencia del proveedor.');

$locations->register(1,1,['key'=>'cuatro','name'=>'Otra referencia pública','purpose'=>'referencia_publica',
    'source'=>'https://www.inegi.org.mx/','address'=>[...$address->original,'street'=>'Avenida alterna']]);
$fourth = $repository->one("SELECT uuid FROM geografia_ubicaciones WHERE clave='cuatro'")['uuid'];
$rejectGeo = new Geoapify('mock',fn()=>new HttpResponse(429,'{"error":"Daily limit"}'));
$failover = new Batches($repository,new Geocoder($repository,['geoapify'=>$rejectGeo,'locationiq'=>$li]));
$alternate = $failover->start(1,[$fourth],'automatica')['id'];
$repository->execute("UPDATE geocodificacion_consumo SET fecha=UTC_TIMESTAMP()-INTERVAL 2 MINUTE");
$lotRow = $repository->one('SELECT * FROM geocodificacion_lotes WHERE id=?',[$alternate]);
$failover->tick($alternate,1,(int) $lotRow['generacion'],(int) $lotRow['paso']);
$detail = $failover->detail(1,$alternate);
verify($detail['state']==='completado' && $detail['locations'][0]['provider']==='LocationIQ',
    'El 429 diario de Geoapify permite una sola alternancia a LocationIQ.');

$pending = $failover->start(1,[$fourth],'geoapify')['id'];
$lotRow = $repository->one('SELECT * FROM geocodificacion_lotes WHERE id=?',[$pending]);
$failover->tick($pending,1,(int) $lotRow['generacion'],(int) $lotRow['paso']);
verify($failover->detail(1,$pending)['pending']===1,'La operación autorizada espera cuando su único proveedor agota la cuota.');
$batches->control(1,$pending,'cancelar');
$repository->execute("UPDATE geocodificacion_proveedores SET bloqueado_hasta=NULL,por_segundo=5,tope_diario=3000,margen=10 WHERE proveedor='geoapify'");
$sourceCsv = getenv('SICRAT_STAGE1_CSV');
if (is_string($sourceCsv) && is_file($sourceCsv)) {
    $handle = fopen($sourceCsv,'rb');
    $headers = fgetcsv($handle,0,',','"','');
    $headers[0] = preg_replace('/^\xEF\xBB\xBF/','',$headers[0]);
    $prepared = [];
    $_ENV['GEOCODING_SYNTHETIC_ENABLED'] = 'true';
    while (($line = fgetcsv($handle,0,',','"',''))!==false && count($prepared)<200) {
        $row = array_combine($headers,$line);
        if ($row['fase']!=='D' || $row['tipo_caso']!=='sintetico' || !in_array($row['estrato'],['Completo','Parcial'],true)) continue;
        $key = 'sintetico-'.count($prepared);
        $postal = trim($row['codigo_postal_entrada']);
        $locations->register(1,1,['key'=>$key,'name'=>'Prueba sintética '.count($prepared),'purpose'=>'sintetica',
            'source'=>'Etapa 1, lote sintético D','address'=>['street'=>$row['calle_entrada'],'exterior_number'=>$row['numero_entrada'],
                'neighborhood'=>$row['colonia_entrada'],'locality'=>$row['localidad_entrada'],
                'postal_code'=>preg_match('/^\d{5}$/D',$postal) ? $postal : '',
                'municipality'=>'Miguel Alemán','state'=>'Tamaulipas']]);
        $prepared[] = $repository->one('SELECT uuid FROM geografia_ubicaciones WHERE organizacion=1 AND clave=?',[$key])['uuid'];
    }
    fclose($handle);
    verify(count($prepared)===200,'Muestra sintética de Etapa 1 preparada para una simulación masiva.');
    $mass = $batches->start(1,$prepared,'geoapify');
    $connection->exec("UPDATE geocodificacion_consumo SET fecha=UTC_TIMESTAMP()-INTERVAL 2 MINUTE");
    for ($steps=0;$steps<12 && $batches->detail(1,$mass['id'])['state']==='pendiente';$steps++) $run();
    $massResult = $batches->detail(1,$mass['id']);
    verify($massResult['state']==='completado' && $massResult['processed']===$massResult['unique'] && $massResult['selected']===200,
        'Procesamiento masivo simulado cubre todas las consultas únicas.');
    echo 'Lote sintético simulado: '.$massResult['selected'].' entradas, '.$massResult['unique']." consultas únicas.\n";
    unset($_ENV['GEOCODING_SYNTHETIC_ENABLED']);
}
$expiry=OperationalTime::fromUtc($cacheTime['expira_en']);
// Aislar el adelanto del reloj para que Chrome reciba el lote vigente al finalizar.
$connection->beginTransaction();
try {
    $batches->prune($expiry->modify('-1 second'));
    verify($repository->one('SELECT sugerencia FROM geocodificacion_items WHERE id=?',[$cacheTime['id']])['sugerencia']!==null,
        'La sugerencia se conserva un segundo antes de expirar.');
    $batches->prune($expiry);
    verify($repository->one('SELECT sugerencia FROM geocodificacion_items WHERE id=?',[$cacheTime['id']])['sugerencia']===null,
        'La sugerencia caduca al alcanzar el corte UTC.');
} finally {
    $connection->rollBack();
}
verify((new App\Core\Migrations($connection))->run()===[],'Migraciones de Etapa 2 reejecutables.');
file_put_contents($temporaryDirectory.'/etapa2.json',Values::json(['person'=>$photoPerson,'organization'=>$orgId,'lot'=>$lot,'photo'=>$jpeg]));
echo 'Etapa 2: '.($checks-$stageStart)." comprobaciones HTTP/BD.\n";
