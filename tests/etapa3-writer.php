<?php

declare(strict_types=1);

require dirname(__DIR__).'/vendor/autoload.php';
require dirname(__DIR__).'/app/Support/helpers.php';

use App\Core\Database;
use App\Repositories\CommonRepository;
use App\Services\Common\ActorContext;
use App\Services\Operations\EventParticipants;

if (!preg_match('/^sicrat_phase1_test_[a-f0-9]{12}$/',env('DB_DATABASE',''))) {
    throw new RuntimeException('La prueba requiere una base desechable.');
}
$repository = new CommonRepository((new Database())->getConnection());
[$event,$person,$ready] = array_slice($argv,1);
$result = (new ActorContext($repository))->run(1,1,static function () use ($repository,$event,$person,$ready): array {
    file_put_contents($ready,'ready');
    return (new EventParticipants($repository))->select($event,['ids'=>[$person],'state'=>'invitado','expected'=>1],true);
});
echo $result['updated'];
