<?php

require_once __DIR__.'/../../app/Core/init.php';

try {
    new \App\Services\Statistics\Access(new \App\Repositories\CommonRepository((new \App\Core\Database())->getConnection()));
} catch (\App\Core\HttpError) {
    $session->denyAccess();
    exit;
}
$view=APP_PATH.'/Views/statistics/index.php';
require APP_PATH.'/Views/layout/main.php';
