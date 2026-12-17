<?php

declare(strict_types=1);

use App\Services\Common\ApprovalState;
use App\Services\Operations\OperationalTime;

require dirname(__DIR__).'/vendor/autoload.php';
require dirname(__DIR__).'/app/Support/helpers.php';

$checks = 0;
$verify = static function (bool $condition,string $message) use (&$checks): void {
    if (!$condition) throw new RuntimeException($message);
    $checks++;
};
$deadline = ['vence_utc'=>'2027-01-15 18:00:00','vence_en'=>'2027-01-15 12:00:00'];
foreach ([
    'America/Mexico_City'=>'12:00:00',
    'America/Monterrey'=>'12:00:00',
    'America/Matamoros'=>'12:00:00',
    'America/Tijuana'=>'10:00:00',
    'UTC'=>'18:00:00',
] as $name=>$wall) {
    $_ENV['APP_TIMEZONE'] = $name;
    $verify(OperationalTime::local($deadline['vence_utc']) === "2027-01-15 $wall",'Presentación en '.$name);
    $verify(OperationalTime::utc("2027-01-15 $wall") === $deadline['vence_utc'],'Conversión civil en '.$name);
    $verify(!ApprovalState::expired($deadline,'2027-01-15 17:59:59'),'Antes en '.$name);
    $verify(ApprovalState::expired($deadline,'2027-01-15 18:00:00'),'Límite en '.$name);
    $verify(ApprovalState::expired($deadline,'2027-01-15 18:00:01'),'Después en '.$name);
}
foreach (['America/Matamoros'=>'17:00:00','America/Tijuana'=>'19:00:00'] as $name=>$utc) {
    $_ENV['APP_TIMEZONE'] = $name;
    $verify(OperationalTime::utc('2027-07-15 12:00:00') === '2027-07-15 '.$utc,'Hora de verano en '.$name);
    foreach (['2027-03-14 02:30:00','2027-11-07 01:30:00','2027-02-30 12:00:00'] as $invalid) {
        try {
            OperationalTime::utc($invalid);
            $verify(false,'Se aceptó la hora civil '.$invalid.' en '.$name);
        } catch (InvalidArgumentException) { $checks++; }
    }
}
$verify(OperationalTime::local(null,'1999-01-01 13:00:00')==='1999-01-01 13:00:00','Fecha histórica preservada.');
$verify(OperationalTime::iso($deadline['vence_utc'])==='2027-01-15T18:00:00Z','Serialización inequívoca.');
$_ENV['APP_TIMEZONE'] = '+02:00';
try {
    OperationalTime::zone();
    $verify(false,'Se aceptó un desplazamiento en vez de un identificador.');
} catch (InvalidArgumentException) { $checks++; }
echo "Etapa 7: $checks comprobaciones temporales.\n";
