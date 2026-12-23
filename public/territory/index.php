<?php

require_once __DIR__.'/../../app/Core/init.php';

try {
    $repository = new \App\Repositories\CommonRepository((new \App\Core\Database())->getConnection());
    $territoryContext = (new \App\Services\Territory\Explorer($repository))->context();
} catch (\App\Core\HttpError) {
    $session->denyAccess();
    return;
}
$view = APP_PATH.'/Views/territory/index.php';
require APP_PATH.'/Views/layout/main.php';
