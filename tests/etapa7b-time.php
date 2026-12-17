<?php

declare(strict_types=1);

use App\Services\Operations\EventService;
use App\Services\Operations\OperationalTime;

require dirname(__DIR__).'/vendor/autoload.php';
require dirname(__DIR__).'/app/Support/helpers.php';

$checks = 0;
$verify = static function (bool $condition,string $label) use (&$checks): void {
    if (!$condition) throw new RuntimeException($label);
    $checks++;
};
foreach ([
    'America/Mexico_City'=>[24,24],
    'America/Monterrey'=>[24,24],
    'America/Matamoros'=>[23,25],
    'America/Tijuana'=>[23,25],
    'UTC'=>[24,24],
] as $zone=>[$springHours,$autumnHours]) {
    $_ENV['APP_TIMEZONE'] = $zone;
    $accountingDay = OperationalTime::today(OperationalTime::fromUtc('2028-03-01 02:59:59'));
    $verify($accountingDay===($zone==='UTC' ? '2028-03-01' : '2028-02-29'),
        'El día efectivo por omisión se conserva en el límite de mes de '.$zone);
    foreach (['2027-03-14'=>$springHours,'2027-11-07'=>$autumnHours,'2027-12-31'=>24,'2028-02-29'=>24] as $day=>$hours) {
        $start = OperationalTime::calendarBoundary($day);
        $end = OperationalTime::calendarBoundary($day,true);
        $verify($start->format('Y-m-d')===$day && $end->getTimestamp()-$start->getTimestamp()===$hours*3600,
            'Intervalo del día de calendario en '.$zone.' '.$day);
    }
    $originalZone = new DateTimeZone('America/Matamoros');
    $verify(OperationalTime::utc('2027-07-04 12:00:00',$originalZone)==='2027-07-04 17:00:00',
        'Una zona operativa distinta conserva el horario programado.');
    $event = ['estado'=>'programado','fecha_inicio'=>'2027-07-04 12:00:00','fecha_fin'=>null,'inicio_programado_utc'=>'2027-07-04 17:00:00'];
    $verify(!EventService::canFinalizeImport($event,OperationalTime::fromUtc('2027-07-04 16:59:59')),
        'El evento no se cierra antes de la programación original.');
    $verify(EventService::canFinalizeImport($event,OperationalTime::fromUtc('2027-07-04 17:00:00'))
        && EventService::canFinalizeImport($event,OperationalTime::fromUtc('2027-07-04 17:00:01')),
        'El cierre es elegible en el límite y después.');
}
$historic = ['fecha'=>'1999-10-31 01:30:00','fecha_utc'=>null];
$verify(OperationalTime::present($historic,['fecha'=>'fecha_utc'])===$historic,'Hora ambigua conservada como valor original.');
echo "Etapa 7B: $checks comprobaciones con referencias deterministas en cinco zonas.\n";
