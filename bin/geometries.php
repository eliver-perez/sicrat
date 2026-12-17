<?php

declare(strict_types=1);

use App\Core\Database;
use App\Repositories\CommonRepository;
use App\Services\Statistics\Geometries;
use App\Services\Territory\{Catalog,Package};

require __DIR__.'/../vendor/autoload.php';
require __DIR__.'/../app/Support/helpers.php';
loadEnv(__DIR__.'/../.env');

try {
    $action = $argv[1] ?? '';
    if ($argc===3 && $action==='validate') {
        $result = (new Package($argv[2]))->validate();
    } else {
        $legacy = $argc===2 && is_dir($action) && is_file($action.'/catalogo.json.gz');
        if (!$legacy && !($argc===3 && in_array($action,['dry-run','import'],true)) && !($argc===5 && in_array($action,['activate','publish-history'],true))) {
            throw new InvalidArgumentException("Uso: php bin/geometries.php validate|dry-run|import directorio-del-paquete\n"
                ."     php bin/geometries.php activate|publish-history entidad fuente versión\n"
                .'     php bin/geometries.php directorio-del-paquete-heredado');
        }
        if (!in_array(env('DB_HOST'),['127.0.0.1','localhost','::1'],true)) {
            throw new InvalidArgumentException('La incorporación territorial requiere una base local.');
        }
        $connection = (new Database())->getConnection();
        $db = new CommonRepository($connection);
        if ($legacy) {
            Geometries::install($connection,$action);
            $result = ['legacy'=>'Paquete geográfico verificado e incorporado.'];
        } elseif (in_array($action,['activate','publish-history'],true)) {
            (new Catalog($db))->activate($argv[2],$argv[3],$argv[4],$action==='publish-history');
            $result = ['action'=>$action,'version'=>$argv[4],'entity'=>$argv[2],'source'=>$argv[3]];
        } else {
            $result = (new Package($argv[2]))->validate($db,$action==='import');
        }
    }
    echo json_encode($result,JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR).PHP_EOL;
} catch (Throwable $error) {
    fwrite(STDERR,$error->getMessage().PHP_EOL);
    exit(1);
}
