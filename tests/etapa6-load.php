<?php

declare(strict_types=1);

require dirname(__DIR__).'/vendor/autoload.php';
require dirname(__DIR__).'/app/Support/helpers.php';
loadEnv(dirname(__DIR__).'/.env');
if (!preg_match('/^sicrat_phase1_test_[a-f0-9]{12}$/D',(string)env('DB_DATABASE'))
    || !in_array(env('DB_HOST'),['127.0.0.1','localhost','::1'],true)) exit(2);
$_SESSION=['SICRAT_ID'=>1,'SICRAT_ORGANIZATION_PROCESS_ID'=>(int)$argv[1]];
$repository=new App\Repositories\CommonRepository((new App\Core\Database())->getConnection());
$start=hrtime(true);
$report=(new App\Services\Statistics\Service($repository))->report('care',['period'=>'all'],false);
echo json_encode(['ms'=>round((hrtime(true)-$start)/1e6,3),'bytes'=>strlen(json_encode($report))],JSON_THROW_ON_ERROR);
