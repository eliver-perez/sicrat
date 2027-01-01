<?php

declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';
require dirname(__DIR__) . '/app/Support/helpers.php';
loadEnv(dirname(__DIR__) . '/.env');
date_default_timezone_set(App\Services\Operations\OperationalTime::zone()->getName());
if (in_array('--etapa6b-browser',$argv,true)) $argv[]='--territory-browser';
$territoryOnly = in_array('--territory',$argv,true) || in_array('--territory-browser',$argv,true);
$releaseUpgrade = in_array('--pwa-release-upgrade', $argv, true);
$previousRelease = $releaseUpgrade ? realpath((string) env('SICRAT_PWA_PREVIOUS')) : null;
if ($releaseUpgrade && (!$previousRelease || !is_file($previousRelease.'/public/pwa-assets.js')
    || !is_file($previousRelease.'/vendor/autoload.php') || $previousRelease === dirname(__DIR__))) {
    throw new RuntimeException('Indica una compilación anterior independiente en SICRAT_PWA_PREVIOUS.');
}
if (in_array('--structure-territorial-browser',$argv,true)) $argv[]='--structure-territorial';
if (in_array('--structure-territorial',$argv,true) && !in_array('--phase3',$argv,true)) $argv[]='--phase3';
if (in_array('--etapa6b',$argv,true) && !in_array('--etapa6',$argv,true)) $argv[]='--etapa6';
if (in_array('--etapa7-restore',$argv,true)) {
    foreach (['--phase4','--etapa2','--etapa6','--etapa6b'] as $dependency) {
        if (!in_array($dependency,$argv,true)) $argv[]=$dependency;
    }
}
if ((in_array('--etapa2',$argv,true) || in_array('--etapa3',$argv,true) || in_array('--etapa4',$argv,true) || in_array('--etapa5',$argv,true)) && !in_array('--phase3',$argv,true)) $argv[]='--phase3';
if (in_array('--jornada-media',$argv,true)) {
    if (!in_array('--jornada-rules',$argv,true)) $argv[]='--jornada-rules';
    if (!in_array('--phase3',$argv,true)) $argv[]='--phase3';
}
if(in_array('--messaging',$argv,true) && !in_array('--post7',$argv,true))$argv[]='--post7';
if (in_array('--post7',$argv,true) && !in_array('--phase7',$argv,true)) $argv[]='--phase7';
if (in_array('--phase7',$argv,true) && !in_array('--phase6',$argv,true)) $argv[]='--phase6';
if (in_array('--phase6',$argv,true) && !in_array('--phase5',$argv,true)) $argv[]='--phase5';
if (in_array('--phase5',$argv,true)) {
    if (!in_array('--phase4',$argv,true)) $argv[]='--phase4';
    if (!in_array('--ux',$argv,true)) $argv[]='--ux';
}

// Solo crea y elimina una base desechable con nombre generado. Nunca escribe en DB_DATABASE.
if (!in_array(env('DB_HOST'),['127.0.0.1','localhost','::1'],true)) {
    throw new RuntimeException('integration.php requiere un servidor de base de datos en loopback.');
}
$databaseName = 'sicrat_phase1_test_' . bin2hex(random_bytes(6));
$connection = new PDO('mysql:host=' . env('DB_HOST') . ';port=' . env('DB_PORT', 3306) . ';charset=utf8mb4', env('DB_USERNAME'), env('DB_PASSWORD'), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$checks = 0;
$process = null;
$nginxProcesses = [];
$temporaryDirectory = sys_get_temp_dir() . '/' . $databaseName;
mkdir($temporaryDirectory, 0700);
$baseUrl = '';

function verify(bool $condition, string $description): void {
    global $checks;
    if (!$condition) throw new RuntimeException($description);
    $checks++;
}

function request(string $client, string $method, string $path, ?array $data = null, ?string $csrf = null, array $extraHeaders = [], bool $asJson = false): array {
    global $baseUrl, $temporaryDirectory;
    $headers=[];
    $curl = curl_init($baseUrl . $path);
    $options = [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_COOKIEFILE => $temporaryDirectory . '/' . $client . '.cookies',
        CURLOPT_COOKIEJAR => $temporaryDirectory . '/' . $client . '.cookies',
        CURLOPT_TIMEOUT => 10,
        CURLOPT_HEADERFUNCTION => static function ($handle,$line) use (&$headers) { if (str_contains($line,':')) { [$key,$value]=explode(':',$line,2); $headers[strtolower(trim($key))]=trim($value); } return strlen($line); },
    ];
    if ($data !== null) {
        $options[CURLOPT_POSTFIELDS] = $asJson ? json_encode($data,JSON_THROW_ON_ERROR) : http_build_query($data);
        $options[CURLOPT_HTTPHEADER] = [$asJson ? 'Content-Type: application/json' : 'Content-Type: application/x-www-form-urlencoded'];
    }
    if ($csrf !== null) $options[CURLOPT_HTTPHEADER][] = 'X-CSRF-Token: ' . $csrf;
    if ($extraHeaders) $options[CURLOPT_HTTPHEADER] = [...($options[CURLOPT_HTTPHEADER] ?? []),...$extraHeaders];
    curl_setopt_array($curl, $options);
    $body = curl_exec($curl);
    if ($body === false) throw new RuntimeException('No respondió el servidor de pruebas.');
    return ['status' => curl_getinfo($curl, CURLINFO_HTTP_CODE), 'body' => $body, 'json' => json_decode($body, true), 'headers'=>$headers];
}

function login(string $client, string $username, string $password): string {
    $page = request($client, 'GET', '/autenticacion/');
    preg_match('/name="csrf-token" content="([a-f0-9]+)"/', $page['body'], $matches);
    verify(isset($matches[1]), 'La pantalla de login entrega CSRF.');
    $response = request($client, 'POST', '/api/auth/login', ['username' => $username, 'password' => $password], $matches[1]);
    verify($response['status'] === 200, 'Login válido de ' . $username . ': ' . $response['body']);
    $me = request($client, 'GET', '/api/auth/me');
    verify($me['status'] === 200, 'La sesión nueva es válida.');
    return $me['json']['data']['csrf_token'];
}

try {
    $connection->exec('CREATE DATABASE `' . $databaseName . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
    $connection->exec('USE `' . $databaseName . '`');
    foreach (explode(';', file_get_contents(dirname(__DIR__) . '/database/database.sql')) as $statement) {
        if (trim($statement) !== '') $connection->exec($statement);
    }
    $password = ' legacy secret ';
    $legacyHash = password_hash(trim($password), PASSWORD_BCRYPT, ['cost' => 4]);
    require_once __DIR__ . '/account-fixtures.php';
    insertTestAdministrator($connection, $legacyHash);
    $uuidService = new App\Services\AuthService();
    $organizationIds = [];
    foreach (['Cliente A', 'Cliente B'] as $name) {
        $binary = random_bytes(16);
        $statement = $connection->prepare('INSERT INTO organizaciones (uuid,organizacion,contacto,registro,f_registro) VALUES (?,?,?,1,NOW())');
        $statement->execute([$binary, $name, 'Contacto']);
        $organizationIds[] = $uuidService->uuidBinaryToString($binary);
    }
    $processIds = [];
    foreach ([1, 2] as $organization) {
        $binary = random_bytes(16);
        $statement = $connection->prepare('INSERT INTO procesos_electorales (uuid,organizacion,proceso,tipo,caracter,registro,f_registro) VALUES (?,?,?,1,1,1,NOW())');
        $statement->execute([$binary, $organization, 'Proceso ' . $organization]);
        $processIds[] = $uuidService->uuidBinaryToString($binary);
    }
    foreach (['captura-a', 'captura-b'] as $index => $username) {
        $organization = $index + 1;
        $statement = $connection->prepare('INSERT INTO usuarios (uuid,organizacion,usuario,nombre,paterno,password_hash,tipo_usuario,registro,f_registro) VALUES (?,?,?, ?,?, ?,8,1,NOW())');
        $statement->execute([random_bytes(16), $organization, $username, '<img src=x onerror=alert(1)>', 'Prueba', $legacyHash]);
        $statement = $connection->prepare('INSERT INTO usuarios_procesos (proceso,usuario,tipo_usuario,f_registro) VALUES (?,?,8,NOW())');
        $statement->execute([$organization, $organization + 1]);
    }
    $connection->exec("INSERT INTO estados (estado) VALUES ('Estado de prueba')");
    $connection->exec("INSERT INTO municipios (estado,municipio) VALUES (1,'Municipio de prueba')");
    $connection->exec("INSERT INTO localidades (municipio,localidad,codigo_postal) VALUES (1,'Localidad de prueba','12345')");
    $connection->exec("INSERT INTO colonias (localidad,colonia,codigo_postal) VALUES (1,'Colonia de prueba','12345')");
    $sectionUuid = random_bytes(16);
    $statement = $connection->prepare('INSERT INTO secciones_electorales (uuid,estado,municipio,seccion,registro,f_registro) VALUES (?,1,1,100,1,NOW())');
    $statement->execute([$sectionUuid]);
    foreach ([1, 2] as $organization) {
        for ($index = 0; $index < 4; $index++) {
            $statement = $connection->prepare('INSERT INTO personas (uuid,organizacion,seccion,nombre,paterno,genero,registrado_por,f_registro) VALUES (?,?,1,?,?,\'H\',1,NOW())');
            $statement->execute([random_bytes(16), $organization, 'Persona cliente ' . $organization, 'Prueba ' . $index]);
        }
    }

    $existingPersons = $connection->query('SELECT id,uuid,nombre,paterno,organizacion,seccion FROM personas ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
    $existingUsers = $connection->query('SELECT id,uuid,password_hash FROM usuarios ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
    $migrations = new App\Core\Migrations($connection);
    $through = null;
    if ($releaseUpgrade) {
        $previousMigrations = glob($previousRelease.'/database/migrations/*.php');
        sort($previousMigrations);
        foreach ($previousMigrations as $file) {
            verify(hash_file('sha256',$file) === hash_file('sha256',dirname(__DIR__).'/database/migrations/'.basename($file)),
                'Las dos compilaciones comparten la huella de '.basename($file));
        }
        $through = basename(end($previousMigrations));
    }
    if ($territoryOnly) {
        $previous = '20261221_046_responsabilidades_territoriales.php';
        $migration = '20261222_047_modulo_territorio.php';
        verify(count($migrations->run($previous))===46,'El esquema desechable parte de 046.');
        $connection->exec("INSERT INTO geo_territorial_organizacion (contexto,seleccion) VALUES (1,'{\"28\":{}}')");
        // Una elección heredada solicitaba un estado fuera de la lista de su organización.
        $connection->exec("INSERT INTO geo_territorial_eleccion (contexto,seleccion) VALUES (1,'{\"19\":{},\"28\":{}}')");
        $before = [];
        foreach (['organizaciones','procesos_electorales','usuarios','permisos_usuarios','geo_territorial_organizacion',
            'geo_territorial_eleccion','estructura_responsabilidades'] as $table) {
            $before[$table] = $connection->query("SELECT * FROM $table")->fetchAll(PDO::FETCH_ASSOC);
        }
        verify($migrations->run($migration)===[$migration],'Se aplica únicamente la migración 047.');
        foreach ($before as $table=>$rows) verify($connection->query("SELECT * FROM $table")->fetchAll(PDO::FETCH_ASSOC)===$rows,
            'La migración conserva '.$table.'.');
        verify($connection->query("SELECT COUNT(*) FROM modulos_organizaciones WHERE modulo='territorio'")->fetchColumn()==0,
            'La migración no habilita el módulo automáticamente.');
    }
    $migrations->run($through);
    verify($migrations->run($through)===[],'La reejecución conserva las huellas de las migraciones.');
    verify($connection->query('SELECT id,uuid,nombre,paterno,organizacion,seccion FROM personas ORDER BY id')->fetchAll(PDO::FETCH_ASSOC) === $existingPersons, 'Migraciones preservan las personas existentes.');
    verify($connection->query('SELECT id,uuid,password_hash FROM usuarios ORDER BY id')->fetchAll(PDO::FETCH_ASSOC) === $existingUsers, 'Migraciones preservan cuentas y contraseñas.');
    if (in_array('--etapa7b-queue',$argv,true)) require __DIR__.'/etapa7b-queue.php';

    $socket = stream_socket_server('tcp://127.0.0.1:0', $errorCode, $errorMessage);
    $address = stream_socket_get_name($socket, false);
    fclose($socket);
    $baseUrl = 'http://' . $address;
    $environment = getenv();
    foreach ($_ENV as $key => $value) $environment[$key] = (string) $value;
    $environment['DB_DATABASE'] = $databaseName;
    $environment['APP_URL'] = $baseUrl;
    $environment['APP_DEBUG'] = 'true';
    $environment['PRIVATE_STORAGE_PATH'] = $temporaryDirectory . '/private';
    $environment['BACKUP_STORAGE_PATH'] = $temporaryDirectory . '/backups';
    $environment['SICRAT_MAINTENANCE_FILE'] = $temporaryDirectory . '/maintenance.flag';
    $environment['SMTP_HOST'] = '';
    $environment['WHATSAPP_TOKEN'] = '';
    if (in_array('--etapa2',$argv,true)) {
        $environment['PERSON_PHOTO_MAX_BYTES']='1048576';
        $environment['GEOCODING_SYNTHETIC_ENABLED']='0';
    }
    if (in_array('--pwa', $argv, true)) $environment['PWA_TEST_DIRECTORY'] = $temporaryDirectory;
    if ($releaseUpgrade) {
        $environment['PWA_RELEASE_PREVIOUS'] = $previousRelease;
        $environment['PWA_RELEASE_SWITCH'] = $temporaryDirectory.'/pwa-release-ready';
    }
    if(in_array('--messaging-nginx',$argv,true)){require __DIR__.'/nginx-local.php';$nginxProcesses=startMessagingNginx($temporaryDirectory,$address,$environment);}
    else $process = proc_open([PHP_BINARY, '-d', 'session.save_path=' . $temporaryDirectory, '-S', $address, '-t', dirname(__DIR__) . '/public', __DIR__ . '/router.php'], [0 => ['pipe', 'r'], 1 => ['file', $temporaryDirectory . '/server.log', 'a'], 2 => ['file', $temporaryDirectory . '/server.log', 'a']], $pipes, dirname(__DIR__), $environment);
    for ($attempt = 0; $attempt < 50; $attempt++) {
        $socket = @stream_socket_client('tcp://' . $address, $errorCode, $errorMessage, 0.1);
        if ($socket) { fclose($socket); break; }
        usleep(100000);
    }
    if ($territoryOnly) {
        require __DIR__.'/territory.php';
        if (in_array('--territory-browser',$argv,true)) {
            $browser = proc_open(['node',__DIR__.'/phase3-browser.js',$baseUrl,$temporaryDirectory,'--only-territory'],
                [0=>['pipe','r'],1=>STDOUT,2=>STDERR],$browserPipes,dirname(__DIR__),$environment);
            fclose($browserPipes[0]);
            verify(proc_close($browser)===0,'Territorio y configuración en Chrome.');
        }
        echo "Territorio: $checks comprobaciones HTTP/BD (".$connection->query('SELECT VERSION()')->fetchColumn().").\n";
        return;
    }
    if ($releaseUpgrade) {
        $adminToken = login('admin', 'administrador', $password);
        require __DIR__.'/pwa.php';
        $upgradeBrowser = proc_open(['node',__DIR__.'/pwa-persistence-browser.js',$baseUrl,$temporaryDirectory,
            '--release-upgrade',PHP_BINARY], [0=>['pipe','r'],1=>STDOUT,2=>STDERR], $upgradePipes,dirname(__DIR__),$environment);
        fclose($upgradePipes[0]);
        verify(proc_close($upgradeBrowser) === 0, 'Actualización Chrome entre dos compilaciones completas.');
        verify($migrations->run() === [], 'La actualización aplicó todas las migraciones conservando las huellas.');
        echo "OK: {$checks} comprobaciones HTTP/BD (" . $connection->query('SELECT VERSION()')->fetchColumn() . ").\n";
        return;
    }
    verify(request('guest', 'GET', '/api/persons')['status'] === 401, 'Se exige sesión para consultas.');
    verify(request('guest', 'POST', '/api/auth/login', ['username' => 'administrador', 'password' => $password])['status'] === 403, 'Login sin CSRF se rechaza.');
    $adminToken = login('admin', 'administrador', $password);
    $captureToken = login('capture', 'captura-a', $password);
    if (in_array('--section-batch',$argv,true)) {
        require __DIR__.'/section-batch.php';
        echo "OK: {$checks} comprobaciones HTTP/BD (".$connection->query('SELECT VERSION()')->fetchColumn().").\n";
        return;
    }
    verify(request('capture', 'GET', '/api/users')['status'] === 403, 'Capturador no lista usuarios.');
    verify(request('capture', 'POST', '/api/users', ['type' => 1], $captureToken)['status'] === 403, 'No se puede elevar el tipo por API.');
    $organizations = request('capture', 'GET', '/api/organizations');
    verify(count($organizations['json']['data']['organizations']) === 1, 'Solo se presenta la organización propia.');
    verify(request('capture', 'GET', '/api/organizations/' . $organizationIds[1])['status'] === 404, 'El detalle de otro cliente se oculta.');
    verify(request('capture', 'GET', '/api/organizations/' . $organizationIds[1] . '/electoral-process')['status'] === 404, 'Los procesos de otro cliente se ocultan.');
    $persons = request('capture', 'GET', '/api/persons?limit=2&offset=0');
    verify($persons['status'] === 200 && count($persons['json']['data']['persons']) === 2, 'Sección omitida y offset cero funcionan.');
    verify($persons['json']['pagination']['has_more'], 'La primera página indica continuidad.');
    $second = request('capture', 'GET', '/api/persons?limit=2&offset=2');
    verify(!$second['json']['pagination']['has_more'], 'La última página termina.');
    verify($persons['json']['data']['persons'][0]['id'] !== $second['json']['data']['persons'][0]['id'], 'Las páginas no repiten filas.');
    verify(count(request('capture', 'GET', '/api/persons?search=cliente%202')['json']['data']['persons']) === 0, 'La búsqueda respeta el aislamiento.');
    verify(request('admin', 'GET', '/api/users?search=__sin_coincidencias__')['json']['data']['users'] === [], 'Búsqueda de usuarios sin coincidencias.');
    $users = request('admin', 'GET', '/api/users?limit=1&offset=0');
    verify(count($users['json']['data']['users']) === 1 && $users['json']['pagination']['has_more'], 'Paginación de usuarios aplicada en SQL.');
    verify(request('admin', 'GET', '/api/users?limit=5000000')['json']['pagination']['limit'] === 100, 'Se acota un límite excesivo.');
    verify(request('capture', 'GET', '/api/states/1/municipalities')['status'] === 200, 'Ruta de municipios.');
    verify(request('capture', 'GET', '/api/municipalities/1/localities')['json']['data']['localities'][0]['codigo_postal'] === '12345', 'Ruta y columna de localidades.');
    verify(request('capture', 'GET', '/api/localities/1/neighborhoods')['json']['data']['neighborhoods'][0]['colonia'] === 'Colonia de prueba', 'Parámetro de colonias.');
    verify(request('capture', 'GET', '/api/municipalities/invalid/localities')['status'] === 422, 'Identificador de ruta inválido se rechaza.');
    foreach (['electoral-process', 'sections', 'persons'] as $resource) {
        verify(request('admin', 'GET', '/api/' . $resource . '/no-detail')['status'] === ($resource==='sections' ? 422 : 404), $resource==='sections' ? 'Detalle de sección rechaza un UUID inválido.' : 'Ruta de detalle incompleta retirada: ' . $resource);
    }
    verify(count(request('capture', 'GET', '/api/electoral-process')['json']['data']['processes']) === 1, 'Los procesos se restringen al cliente propio.');
    verify(request('admin', 'GET', '/api/organizations/' . $organizationIds[0])['json']['data']['processes_pagination']['limit'] === 25, 'El detalle limita los procesos relacionados.');
    verify(request('admin', 'GET', '/api/organizations/' . $organizationIds[0] . '/electoral-process?limit=1')['json']['pagination']['limit'] === 1, 'El selector electoral dispone de paginación.');
    $organization = ['organization' => 'Cliente inactivo', 'contact' => 'Contacto', 'active' => 0];
    $organizationResponse = request('admin', 'POST', '/api/organizations', $organization, $adminToken);
    verify($organizationResponse['status'] === 201, 'Alta de organización inactiva.');
    verify((int) $connection->query("SELECT activo FROM organizaciones WHERE organizacion='Cliente inactivo'")->fetchColumn() === 0, 'Se conserva el cero en organización.');
    $organizationTime = $connection->query("SELECT o.registro_utc,a.fecha_utc FROM organizaciones o JOIN auditoria a
        ON a.entidad='organizaciones' AND a.entidad_id=o.id AND a.accion='alta' WHERE o.organizacion='Cliente inactivo'")->fetch(PDO::FETCH_ASSOC);
    $organizationDetail = request('admin','GET','/api/organizations/'.$organizationResponse['json']['data']['id'])['json']['data'];
    verify($organizationTime['registro_utc']!==null && $organizationTime['registro_utc']===$organizationTime['fecha_utc']
        && $organizationDetail['registered_at_utc']===App\Services\Operations\OperationalTime::iso($organizationTime['registro_utc']),
        'Organización, auditoría y consulta comparten el instante de alta en UTC.');
    $processData = ['process' => 'Proceso inactivo', 'type' => 1, 'character' => 1, 'status' => 0];
    verify(request('admin', 'POST', '/api/organizations/' . $organizationIds[0] . '/electoral-process', $processData, $adminToken)['status'] === 201, 'Alta de proceso inactivo.');
    verify((int) $connection->query("SELECT estatus FROM procesos_electorales WHERE proceso='Proceso inactivo'")->fetchColumn() === 0, 'Se conserva el cero en proceso.');
    $processTimes = $connection->query("SELECT p.registro_utc,a.fecha_utc,c.fecha_utc categoria_utc,p.f_eleccion FROM procesos_electorales p
        JOIN auditoria a ON a.entidad='procesos_electorales' AND a.entidad_id=p.id AND a.accion='alta'
        JOIN casos_categorias c ON c.proceso=p.id WHERE p.proceso='Proceso inactivo'")->fetchAll(PDO::FETCH_ASSOC);
    verify(count($processTimes)===2 && array_reduce($processTimes,static fn(bool $valid,array $row): bool => $valid
        && $row['registro_utc']!==null && $row['registro_utc']===$row['fecha_utc'] && $row['registro_utc']===$row['categoria_utc'] && $row['f_eleccion']===null,true),
        'Proceso, dos categorías iniciales y auditoría comparten UTC y conservan la fecha civil.');
    verify(count(request('capture', 'GET', '/api/electoral-process')['json']['data']['processes']) === 1, 'No se presentan procesos no asignados del mismo cliente.');
    verify(request('capture', 'POST', '/api/states', ['nombre' => 'Otro'], $captureToken)['status'] === 403, 'Los catálogos también exigen autorización.');
    verify(request('admin', 'POST', '/api/states', ['nombre' => 'Otro'], $adminToken)['status'] === 201, 'El alta de estado reutiliza el esquema existente.');
    verify(request('admin', 'POST', '/api/states/1/municipalities', ['nombre' => 'Otro municipio', 'state_id' => 2], $adminToken)['status'] === 201, 'El alta de municipio respeta el parámetro de ruta.');
    verify((int) $connection->query("SELECT estado FROM municipios WHERE municipio='Otro municipio'")->fetchColumn() === 1, 'El cuerpo no sustituye al padre de la ruta.');
    verify(request('admin', 'POST', '/api/municipalities/1/localities', ['nombre' => 'Otra localidad', 'codigo_postal' => '00001'], $adminToken)['status'] === 201, 'El alta de localidad funciona.');
    verify(request('admin', 'POST', '/api/sections', ['section' => 101, 'state' => 2, 'municipality' => 1], $adminToken)['status'] === 422, 'La sección no cruza estado y municipio.');
    verify(request('admin', 'POST', '/api/sections', ['section' => 101, 'state' => 1, 'municipality' => 1], $adminToken)['status'] === 201, 'Alta de sección válida.');
    $person = ['organization' => $organizationIds[0], 'section' => $uuidService->uuidBinaryToString($sectionUuid), 'gender' => 'H', 'name' => '<img src=x onerror=alert(1)>', 'last_name' => 'Regresión'];
    verify(request('capture', 'POST', '/api/persons', $person, 'invalid')['status'] === 403, 'CSRF inválido bloquea el alta.');
    verify(request('capture', 'POST', '/api/persons', $person, $captureToken)['status'] === 201, 'CSRF válido permite el alta propia.');
    $person['organization'] = $organizationIds[1];
    verify(request('capture', 'POST', '/api/persons', $person, $captureToken)['status'] === 404, 'Se bloquea alta en otro cliente.');
    $newUser = ['username' => 'nuevo', 'password' => ' nueva contraseña ', 'type' => 8, 'organization' => $organizationIds[0], 'process' => $processIds[1], 'status' => 0, 'name' => 'Nombre', 'last_name' => 'Apellido'];
    verify(request('admin', 'POST', '/api/users', $newUser, $adminToken)['status'] === 422, 'Proceso de otra organización se rechaza.');
    $newUser['process'] = $processIds[0];
    verify(request('admin', 'POST', '/api/users', $newUser, $adminToken)['status'] === 201, 'Alta existente de usuario funciona.');
    verify((int) $connection->query("SELECT activo FROM usuarios WHERE usuario='nuevo'")->fetchColumn() === 0, 'El alta conserva el estado solicitado.');
    $userTimes=$connection->query("SELECT u.registro_utc,up.registro_utc acceso_utc,a.fecha_utc
        FROM usuarios u JOIN usuarios_procesos up ON up.usuario=u.id
        JOIN auditoria a ON a.entidad='usuarios' AND a.entidad_id=u.id AND a.accion='alta' WHERE u.usuario='nuevo'")->fetch(PDO::FETCH_ASSOC);
    verify($userTimes && $userTimes['registro_utc']!==null && $userTimes['registro_utc']===$userTimes['acceso_utc']
        && $userTimes['registro_utc']===$userTimes['fecha_utc'],'Alta de cuenta, acceso inicial y auditoría comparten UTC.');
    if (in_array('--etapa7b-auditoria',$argv,true)) {
        $time = App\Services\Operations\OperationalTime::class;
        $utc = $time::utc('2024-02-29 23:50:00');
        $accounts = $connection->query("SELECT id,f_registro,registro_utc,f_ultima_conexion,ultima_conexion_utc
            FROM usuarios WHERE usuario IN ('nuevo','captura-b')
            ORDER BY usuario='nuevo' DESC")->fetchAll(PDO::FETCH_ASSOC);
        $setAccountTimes = $connection->prepare('UPDATE usuarios SET f_registro=?,registro_utc=?,f_ultima_conexion=?,ultima_conexion_utc=? WHERE id=?');
        $writeAudit = $connection->prepare("INSERT INTO auditoria (organizacion,proceso,usuario,entidad,entidad_id,accion,f_registro,fecha_utc)
            VALUES (1,1,1,'usuarios',?,'cotejo_temporal_7b',?,?)");
        try {
            $setAccountTimes->execute(['2024-03-01 10:00:00',$utc,'2024-03-01 10:00:00',$utc,$accounts[0]['id']]);
            $setAccountTimes->execute(['2024-02-29 08:00:00',null,'2024-02-29 08:00:00',null,$accounts[1]['id']]);
            foreach ([['nuevo','29/02/2024 11:50:00 PM',$time::iso($utc)],['captura-b','29/02/2024 08:00:00 AM',null]] as [$username,$wall,$iso]) {
                $response = request('admin','GET','/api/users?search='.$username);
                $account = $response['json']['data']['users'][0] ?? [];
                verify($response['status']===200 && $account['registered_date']===$wall && $account['registered_at_utc']===$iso
                    && $account['last_active_date']===$wall && $account['last_active_at_utc']===$iso,
                    'La consulta de cuentas presenta alta y última conexión canónicas o conserva sus horas civiles históricas.');
            }
            $writeAudit->execute([$accounts[0]['id'],'2024-03-01 10:00:00',$utc]);
            $writeAudit->execute([$accounts[1]['id'],'2024-02-29 08:00:00',null]);
            $writeAudit->execute([$accounts[0]['id'],'2024-02-29 23:59:59',$time::now($time::calendarBoundary('2024-02-29',true))]);
            $response = request('admin','GET','/api/audit?entity=usuarios&action=cotejo_temporal_7b&process=all&from=2024-02-29&to=2024-02-29');
            $auditRows = $response['json']['data']['rows'] ?? [];
            verify($response['status']===200 && array_column($auditRows,'entidad_id')===[$accounts[1]['id'],$accounts[0]['id']]
                && array_column($auditRows,'f_registro')===['2024-02-29 08:00:00','2024-02-29 23:50:00']
                && array_column($auditRows,'fecha_utc')===[null,$time::iso($utc)],
                'El filtro civil de auditoría separa las referencias y mantiene el orden de registro.');
        } finally {
            foreach ($accounts as $account) {
                $setAccountTimes->execute([$account['f_registro'],$account['registro_utc'],
                    $account['f_ultima_conexion'],$account['ultima_conexion_utc'],$account['id']]);
            }
            $connection->exec("DELETE FROM auditoria WHERE accion='cotejo_temporal_7b'");
        }
        verify(request('admin','POST','/api/auth/election',['process'=>$processIds[0]],$adminToken)['status']===200,
            'Administración consulta el contexto electoral de la prueba.');
        $permissionUser = $uuidService->uuidBinaryToString($connection->query("SELECT uuid FROM usuarios WHERE usuario='nuevo'")->fetchColumn());
        $permissionPath = '/api/users/'.$permissionUser.'/permissions';
        $permission = ['election'=>$processIds[0],'scope'=>'eleccion','value'=>1];
        foreach (['personas.ver','personas.editar'] as $key) {
            verify(request('admin','PUT',$permissionPath,[...$permission,'permission'=>$key],$adminToken)['status']===200,
                'Se configura un permiso ficticio para cotejar su proyección.');
        }
        $writePermission = $connection->prepare('UPDATE permisos_usuarios SET f_actualizacion=?,actualizacion_utc=?
            WHERE usuario=? AND proceso=1 AND permiso=?');
        $writePermission->execute(['2024-03-01 10:00:00',$utc,$accounts[0]['id'],'personas.ver']);
        $writePermission->execute(['2024-02-29 08:00:00',null,$accounts[0]['id'],'personas.editar']);
        $permissionRows = array_column(request('admin','GET',$permissionPath)['json']['data'],'actualizacion_utc','permission');
        $permissionWall = array_column(request('admin','GET',$permissionPath)['json']['data'],'f_actualizacion','permission');
        verify($permissionRows['personas.ver']===$time::iso($utc)
            && $permissionWall['personas.ver']==='2024-02-29 23:50:00'
            && array_key_exists('personas.editar',$permissionRows) && $permissionRows['personas.editar']===null
            && $permissionWall['personas.editar']==='2024-02-29 08:00:00',
            'Administración presenta los permisos canónicos y conserva la marca ambigua.');
        $auditFixture = new App\Repositories\CommonRepository($connection);
        $auditFixture->execute("INSERT INTO auditoria (organizacion,proceso,usuario,entidad,entidad_id,accion,f_registro,datos_anteriores,datos_nuevos)
            VALUES (1,1,1,'tareas',?,'cotejo_temporal_7b',?,?,?)",[$accounts[0]['id'],'2024-02-29 23:59:59',
                '{"fecha_limite":"2024-02-29 23:59:00"}','{"fecha_limite":"2024-03-01 00:00:00","limite_utc":null}']);
        $snapshot = request('admin','GET','/api/audit?entity=tareas&action=cotejo_temporal_7b')['json']['data']['rows'][0];
        ksort($snapshot['datos_nuevos']);
        verify($snapshot['fecha_utc']===null && $snapshot['f_registro']==='2024-02-29 23:59:59'
            && $snapshot['datos_anteriores']===['fecha_limite'=>'2024-02-29 23:59:00']
            && $snapshot['datos_nuevos']===['fecha_limite'=>'2024-03-01 00:00:00','limite_utc'=>null],
            'La API de Auditoría conserva las propiedades de horario en una instantánea histórica.');
        $connection->exec("DELETE FROM auditoria WHERE accion='cotejo_temporal_7b'");
    }
    verify(request('admin', 'POST', '/api/users', $newUser, $adminToken)['status'] === 422, 'Se valida el nombre de usuario duplicado.');
    $adminUuid = $uuidService->uuidBinaryToString($connection->query('SELECT uuid FROM usuarios WHERE id=1')->fetchColumn());
    $changePath = '/api/profiles/' . $adminUuid . '/change-password';
    verify(request('admin', 'PUT', $changePath, ['old_password' => 'incorrecta', 'new_password' => ' nueva contraseña '], $adminToken)['status'] === 422, 'Contraseña actual incorrecta no anuncia éxito.');
    verify(request('admin', 'PUT', $changePath, ['old_password' => $password, 'new_password' => ' nueva contraseña '], $adminToken)['json']['data']['changed'], 'Cambio de contraseña correcto.');
    verify(password_verify(' nueva contraseña ', $connection->query('SELECT password_hash FROM usuarios WHERE id=1')->fetchColumn()), 'La contraseña nueva conserva espacios.');
    $passwordChange=$connection->query("SELECT u.actualizacion_utc,a.fecha_utc,a.datos_anteriores,a.datos_nuevos
        FROM usuarios u JOIN auditoria a ON a.entidad_id=u.id AND a.entidad='usuarios' AND a.accion='cambiar_contrasena' WHERE u.id=1")->fetch(PDO::FETCH_ASSOC);
    verify($passwordChange && $passwordChange['actualizacion_utc']!==null && $passwordChange['actualizacion_utc']===$passwordChange['fecha_utc']
        && $passwordChange['datos_anteriores']===null && $passwordChange['datos_nuevos']===null,'La auditoría de contraseña registra el instante y excluye credenciales.');
    $reachability = request('probe-after-rotation','GET','/api/pwa/ping',null,null,['Cookie: SICRATSESSID=fixture-sesion-anterior']);
    verify($reachability['status']===200 && ($reachability['json']['data']['sicrat_pwa'] ?? null)===1
        && !isset($reachability['headers']['set-cookie']),'El sondeo público PWA conserva accesibilidad y no reemplaza la cookie durante un login.');
    $page = request('capture', 'GET', '/?callBack=' . rawurlencode('</script><script>alert(1)</script>'));
    verify($page['status'] === 200 && !str_contains($page['body'], '<script>alert(1)</script>'), 'El GET no introduce un script.');
    verify(!str_contains($page['body'], '<img src=x onerror=alert(1)>'), 'El nombre en header está escapado.');
    login('second-capture', 'captura-a', $password);
    verify(request('capture', 'GET', '/api/auth/me')['status'] === 401, 'Un login nuevo conserva la política de revocar sesiones anteriores.');
    $captureToken = login('capture', 'captura-a', $password);
    $captureUuid = $uuidService->uuidBinaryToString($connection->query('SELECT uuid FROM usuarios WHERE id=2')->fetchColumn());
    verify(request('capture', 'GET', '/api/profiles/' . $captureUuid)['status'] === 200, 'El perfil propio sigue disponible.');
    verify(request('capture', 'GET', '/api/profiles/' . $adminUuid)['status'] === 403, 'El perfil ajeno se deniega.');
    $connection->exec('UPDATE usuarios SET activo=0 WHERE id=2');
    verify(request('capture', 'GET', '/api/auth/me')['status'] === 401, 'Una cuenta desactivada no conserva acceso.');
    $connection->exec('UPDATE usuarios SET activo=1 WHERE id=2');
    $captureToken = login('capture', 'captura-a', $password);
    $connection->exec("UPDATE usuarios_sesiones SET expira_utc='2000-01-01 00:00:00' WHERE usuario=2");
    verify(request('capture', 'GET', '/persons/')['status'] === 302, 'La página también rechaza una sesión expirada.');
    verify(request('capture', 'GET', '/api/auth/me')['status'] === 401, 'Sesión expirada se rechaza.');
    $captureToken = login('capture', 'captura-a', $password);
    $connection->exec('UPDATE usuarios_sesiones SET destruida_en=NOW() WHERE usuario=2');
    verify(request('capture', 'GET', '/api/persons')['status'] === 401, 'Sesión revocada se rechaza.');
    $captureToken = login('capture', 'captura-a', $password);
    $statement = $connection->prepare("INSERT INTO permisos_usuarios (uuid,permiso,usuario,organizacion,valor,f_actualizacion) VALUES (?,'captura-personas',2,1,0,NOW())");
    $statement->execute([random_bytes(16)]);
    verify(request('capture', 'GET', '/api/persons')['status'] === 403, 'Revocación individual vence al rol en una petición real.');
    $connection->exec('DELETE FROM permisos_usuarios WHERE usuario=2');
    $statement = $connection->prepare("INSERT INTO permisos_usuarios (uuid,permiso,usuario,organizacion,valor,f_actualizacion) VALUES (?,'captura-personas',2,2,0,NOW())");
    $statement->execute([random_bytes(16)]);
    verify(request('capture', 'GET', '/api/persons')['status'] === 200, 'Permiso de otra organización no altera el contexto propio.');
    verify(request('capture', 'POST', '/api/auth/logout', [], $captureToken)['status'] === 200, 'Logout funciona.');
    verify(request('capture', 'GET', '/api/auth/me')['status'] === 401, 'Logout invalida la sesión.');
    $broken = request('admin', 'POST', '/api/persons', ['organization' => 'not-a-uuid'], $adminToken);
    verify(!str_contains($broken['body'], 'SQLSTATE') && !str_contains($broken['body'], '/opt/') && !isset($broken['json']['file']), 'Error de validación sin información interna.');
    // El fallo técnico se provoca únicamente dentro de la base desechable.
    $connection->exec('RENAME TABLE generos TO generos_test_error');
    $error = request('admin', 'GET', '/api/genders');
    verify($error['status'] === 500 && !str_contains($error['body'], 'SQLSTATE') && !str_contains($error['body'], 'generos') && !str_contains($error['body'], '/opt/'), 'El error interno se oculta incluso con APP_DEBUG activo.');
    $connection->exec('RENAME TABLE generos_test_error TO generos');
    if (in_array('--phase2', $argv, true) || (in_array('--phase3', $argv, true) || in_array('--phase4', $argv, true))) require __DIR__ . '/phase2.php';
    if ((in_array('--phase3', $argv, true) || in_array('--phase4', $argv, true))) require __DIR__ . '/phase3.php';
    if (in_array('--structure-territorial',$argv,true)) require __DIR__.'/structure-territorial.php';
    if (in_array('--phase4', $argv, true)) require __DIR__ . '/phase4.php';
    if (in_array('--ux', $argv, true)) {
        if (!in_array('--phase4',$argv,true)) throw new RuntimeException('--ux requiere --phase4.');
        require __DIR__ . '/ux.php';
    }
    if (in_array('--phase5',$argv,true)) require __DIR__.'/phase5.php';
    if (in_array('--phase6',$argv,true)) require __DIR__.'/phase6.php';
    if (in_array('--phase7',$argv,true)) require __DIR__.'/phase7.php';
    if(in_array('--post7',$argv,true))require __DIR__.'/post7.php';
    if(in_array('--messaging',$argv,true))require __DIR__.'/messaging.php';
    if (in_array('--geography-chrome',$argv,true)) file_put_contents($temporaryDirectory.'/etapa3.json',json_encode(['process'=>$processIds[0]]));
    if (in_array('--geography',$argv,true)) require __DIR__.'/geography.php';
    if (in_array('--etapa2',$argv,true)) require __DIR__.'/etapa2.php';
    if (in_array('--etapa3',$argv,true)) require __DIR__.'/etapa3.php';
    if (in_array('--etapa4',$argv,true)) require __DIR__.'/etapa4.php';
    if (in_array('--etapa5',$argv,true)) require __DIR__.'/etapa5.php';
    if (in_array('--persons-structure',$argv,true)) require __DIR__.'/persons-structure.php';
    if (in_array('--level-role',$argv,true)) require __DIR__.'/level-role.php';
    if (in_array('--jornada-rules', $argv, true)) {
        require __DIR__ . '/jornada-rules.php';
        if (in_array('--jornada-media',$argv,true)) require __DIR__ . '/jornada-media.php';
    }
    if (in_array('--jornada-assignments', $argv, true)) {
        require __DIR__ . '/jornada-assignments.php';
    }
    if (in_array('--etapa6', $argv, true)) {
        require __DIR__.'/dashboard.php';
        require __DIR__.'/etapa6.php';
        if (in_array('--etapa6-volumen',$argv,true)) require __DIR__.'/etapa6-volume.php';
    }
    if (in_array('--etapa6b', $argv, true)) require __DIR__.'/etapa6b.php';
    if (in_array('--etapa7-restore', $argv, true)) require __DIR__.'/etapa7-restore.php';
    if (in_array('--etapa7b-formatos', $argv, true)) require __DIR__.'/etapa7b-formatos.php';
    // Los navegadores pueden reemplazar la única sesión activa de las cuentas ficticias.
    // Completar primero las comprobaciones HTTP que comparten esas cuentas.
    if (in_array('--structure-territorial-browser',$argv,true)) {
        $browser = proc_open(['node',__DIR__.'/phase3-browser.js',$baseUrl,$temporaryDirectory,'--only-structure-territorial'],
            [0=>['pipe','r'],1=>STDOUT,2=>STDERR],$browserPipes,dirname(__DIR__),$environment);
        fclose($browserPipes[0]);
        verify(proc_close($browser)===0,'Cartografía de responsabilidades de Estructura en Chrome.');
    }
    if (in_array('--etapa6-browser',$argv,true)) {
            $browser=proc_open(['node',__DIR__.'/phase3-browser.js',$baseUrl,$temporaryDirectory,'--only-etapa6'],
                [0=>['pipe','r'],1=>STDOUT,2=>STDERR],$browserPipes,dirname(__DIR__),$environment);
            fclose($browserPipes[0]);
            verify(proc_close($browser)===0,'Etapa 6: Dashboard y Estadísticas en Chrome local.');
    }
    if (in_array('--dashboard', $argv, true) && !in_array('--etapa6', $argv, true)) {
        require __DIR__.'/dashboard.php';
        if (in_array('--uiux',$argv,true)) require __DIR__.'/uiux.php';
        $dashboardBrowser=proc_open(['node',__DIR__.'/phase3-browser.js',$baseUrl,$temporaryDirectory,'--only-dashboard',...(in_array('--uiux',$argv,true) ? ['--uiux'] : [])],[0=>['pipe','r'],1=>STDOUT,2=>STDERR],$dashboardPipes,dirname(__DIR__),$environment);
        fclose($dashboardPipes[0]);
        verify(proc_close($dashboardBrowser)===0,'Dashboard: Chrome y PWA.');
    }
    if (in_array('--pwa', $argv, true)) {
        require __DIR__ . '/pwa.php';
        $persistenceBrowser = proc_open(['node', __DIR__ . '/pwa-persistence-browser.js', $baseUrl, $temporaryDirectory], [0 => ['pipe', 'r'], 1 => STDOUT, 2 => STDERR], $persistencePipes, dirname(__DIR__), $environment);
        fclose($persistencePipes[0]);
        verify(proc_close($persistenceBrowser) === 0, 'PWA: recuperación persistente tras cerrar completamente Chrome.');
        $pwaBrowser = proc_open(['node', __DIR__ . '/phase3-browser.js', $baseUrl, $temporaryDirectory, '--only-pwa'], [0 => ['pipe', 'r'], 1 => STDOUT, 2 => STDERR], $pwaPipes, dirname(__DIR__), $environment);
        fclose($pwaPipes[0]);
        verify(proc_close($pwaBrowser) === 0, 'PWA: navegador real, cifrado y aislamiento.');
    }
    if (in_array('--browser', $argv, true)) {
        if (!(in_array('--phase3',$argv,true) || in_array('--phase4',$argv,true))) throw new RuntimeException('--browser requiere --phase3.');
        $browserProcess=proc_open(['node',__DIR__ . '/phase3-browser.js',$baseUrl,$temporaryDirectory,...(in_array('--etapa5',$argv,true) ? ['--only-etapa5'] : []),...(in_array('--etapa4',$argv,true) ? ['--only-etapa4'] : []),...(in_array('--geography-chrome',$argv,true) ? ['--only-geography'] : []),...(in_array('--etapa3',$argv,true) ? ['--only-etapa3'] : []),...(in_array('--etapa2',$argv,true) ? ['--only-etapa2'] : []),...(in_array('--jornada-rules',$argv,true) ? ['--only-jornada-rules'] : []),...(in_array('--level-role',$argv,true) ? ['--level-role'] : []),...(in_array('--persons-structure',$argv,true) ? ['--only-persons-structure'] : []),...(in_array('--phase4',$argv,true) ? ['--phase4'] : []),...(in_array('--ux',$argv,true) ? ['--ux'] : []),...(in_array('--phase5',$argv,true) ? ['--phase5'] : []),...(in_array('--phase5-browser-only',$argv,true) ? ['--only-phase5'] : []),...(in_array('--phase6',$argv,true) ? ['--phase6'] : []),...(in_array('--phase6-browser-only',$argv,true) ? ['--only-phase6'] : []),...(in_array('--phase7',$argv,true) ? ['--phase7'] : []),...(in_array('--phase7-browser-only',$argv,true) ? ['--only-phase7'] : []),...(in_array('--post7',$argv,true) ? ['--post7'] : []),...(in_array('--post7-browser-only',$argv,true) ? ['--only-post7'] : []),...(in_array('--messaging',$argv,true) ? ['--messaging'] : []),...(in_array('--messaging-browser-only',$argv,true) ? ['--only-messaging'] : [])],[0=>['pipe','r'],1=>STDOUT,2=>STDERR],$browserPipes,dirname(__DIR__));
        fclose($browserPipes[0]); verify(proc_close($browserProcess)===0,'Validación de las pantallas en navegador real.');
    }
    echo "OK: {$checks} comprobaciones HTTP/BD (" . $connection->query('SELECT VERSION()')->fetchColumn() . ").\n";
} finally {
    foreach(array_reverse($nginxProcesses) as $nginxProcess)if(is_resource($nginxProcess)){proc_terminate($nginxProcess);proc_close($nginxProcess);}
    if (is_resource($process)) { proc_terminate($process); proc_close($process); }
    if (preg_match('/^sicrat_phase1_test_[a-f0-9]{12}$/', $databaseName)) {
        $connection->exec('DROP DATABASE IF EXISTS `' . $databaseName . '`');
    }
    // Los logs y cookies de pruebas quedan en el directorio temporal para diagnóstico.
    echo 'Artefactos temporales: ' . $temporaryDirectory . "\n";
}
