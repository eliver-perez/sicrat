<?php

declare(strict_types=1);

use App\Repositories\CommonRepository;
use App\Services\Common\QueueService;
use App\Services\Common\ServiceFailure;
use App\Services\Operations\OperationalTime;

$leaseWriter = new PDO('mysql:host='.env('DB_HOST').';port='.env('DB_PORT').';dbname='.$databaseName.';charset=utf8mb4',
    env('DB_USERNAME'),env('DB_PASSWORD'),[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$leaseReader = new PDO('mysql:host='.env('DB_HOST').';port='.env('DB_PORT').';dbname='.$databaseName.';charset=utf8mb4',
    env('DB_USERNAME'),env('DB_PASSWORD'),[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$leaseWriter->exec("SET time_zone='+09:00'");
$leaseReader->exec("SET time_zone='-08:00'");
$writer = new CommonRepository($leaseWriter);
$reader = new CommonRepository($leaseReader);
$now = OperationalTime::fromUtc('2028-02-29 23:59:59');
$clock = static function () use (&$now): DateTimeImmutable { return $now; };
$queueA = new QueueService($writer,$clock);
$queueB = new QueueService($reader,$clock);
$job = $queueA->enqueue('prueba_etapa7b',[],idempotency:'instante-fijo',available:$now->modify('+1 second'));
verify($queueA->enqueue('prueba_etapa7b',[],idempotency:'instante-fijo')===$job,'Encolar conserva idempotencia.');
verify($queueB->claim('lector','prueba_etapa7b')===null,'Trabajo aún no disponible aunque SQL tenga otra zona.');
$now = $now->modify('+1 second');
$claimed = $queueB->claim('lector','prueba_etapa7b',30);
verify($claimed && $claimed['id']===$job,'El trabajo se adquiere en el segundo exacto al cambiar de mes bisiesto.');
$queueB->heartbeat($claimed,30);
verify($reader->one('SELECT inicio_utc,bloqueo_utc FROM trabajos WHERE id=?',[$job]) === [
    'inicio_utc'=>'2028-03-01 00:00:00','bloqueo_utc'=>'2028-03-01 00:00:30',
],'Worker y heartbeat usan el mismo punto de partida UTC.');
$now = $now->modify('+31 seconds');
verify($queueA->recover()===0,'El lock de conexión conserva el trabajo vivo aun al vencer el lease UTC.');
$queueB->finish($claimed,new ServiceFailure('Fallo ficticio transitorio.'));
verify($queueA->claim('escritor','prueba_etapa7b')===null,'El backoff impide adelantar el reintento.');
$now = $now->modify('+30 seconds');
$claimed = $queueA->claim('escritor','prueba_etapa7b',30);
verify($claimed && $claimed['intentos']===2,'El reintento se adquiere con la conexión de otra zona.');
$queueA->finish($claimed);
verify($reader->one('SELECT fecha_utc,inicio_utc,fin_utc,bloqueo_utc FROM trabajos WHERE id=?',[$job]) === [
    'fecha_utc'=>'2028-02-29 23:59:59','inicio_utc'=>'2028-03-01 00:00:00','fin_utc'=>'2028-03-01 00:01:01','bloqueo_utc'=>null,
],'Fin UTC libera el bloqueo y preserva el primer inicio.');
$legacyId = '561ef3f5-10eb-4fa3-8f2b-649b8e586dc6';
$reader->execute("INSERT INTO trabajos (id,tipo,payload,disponible_en,fecha) VALUES (?,'prueba_etapa7b','{}','2022-01-01 18:00:00','2022-01-01 17:00:00')",[$legacyId]);
$legacy = $queueB->claim('lector','prueba_etapa7b');
verify($legacy && $legacy['id']===$legacyId && $legacy['fecha_utc']===null,'La cola anterior sigue procesándose con la comparación histórica.');
$queueB->finish($legacy);
verify($reader->one('SELECT fecha,fecha_utc FROM trabajos WHERE id=?',[$legacyId]) === [
    'fecha'=>'2022-01-01 17:00:00','fecha_utc'=>null,
],'Procesar el trabajo no convierte la marca original.');
echo "Etapa 7B: 10 comprobaciones de cola con reloj fijo y dos zonas SQL.\n";
