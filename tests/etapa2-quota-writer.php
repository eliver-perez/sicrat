<?php

declare(strict_types=1);

require dirname(__DIR__).'/app/Core/bootstrap.php';

use App\Core\Database;
use App\Repositories\CommonRepository;
use App\Services\Geocoding\{Geoapify,ProviderBudget,ProviderFailure};

if (!preg_match('/^sicrat_phase1_test_[a-f0-9]{12}$/D',(string) env('DB_DATABASE',''))) exit(2);
$gate = $argv[1] ?? '';
if (!is_dir(dirname($gate))) exit(2);
for ($i=0; !is_file($gate) && $i<200; $i++) usleep(10000);
if (!is_file($gate)) exit(2);
$repository = new CommonRepository((new Database())->getConnection());
try {
    (new ProviderBudget($repository))->call(new Geoapify('mock'),'consulta',1,null,fn () => usleep(250000));
    echo "admitida\n";
} catch (ProviderFailure $error) {
    echo $error->reason.PHP_EOL;
}
