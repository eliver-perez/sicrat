<?php

declare(strict_types=1);

if (PHP_SAPI!=='cli') { http_response_code(404); exit; }
require dirname(__DIR__).'/app/Core/bootstrap.php';

use App\Core\Database;
use App\Repositories\CommonRepository;
use App\Services\Common\Values;
use App\Services\Geocoding\Batches;
use App\Services\Geocoding\Locations;

$command = $argv[1] ?? '';
if (!in_array($command,['admitir','conciliar'],true)) {
    fwrite(STDERR,"Uso: php bin/geocoding.php admitir <organización UUID> <usuario administrador ID> <archivo JSON>\n"
        ."     php bin/geocoding.php conciliar <organización UUID> <usuario administrador ID> <trabajo UUID> <ID remoto comprobado>\n");
    exit(2);
}
$repository = new CommonRepository((new Database())->getConnection());
$organization = (int) ($repository->one('SELECT id FROM organizaciones WHERE uuid=?',[Values::binary($argv[2] ?? '')])['id'] ?? 0);
$actor = Values::integer($argv[3] ?? null);
if ($organization<=0) throw new InvalidArgumentException('La organización no existe.');

if ($command==='conciliar') {
    (new Batches($repository))->control($organization,$argv[4] ?? '','conciliar',$argv[5] ?? null,$actor);
    echo "Sondeo del trabajo remoto programado.\n";
    exit;
}
$path = $argv[4] ?? '';
if (!is_file($path) || filesize($path)>2097152) throw new InvalidArgumentException('Selecciona un archivo JSON local de hasta 2 MiB.');
$records = json_decode(file_get_contents($path),true,512,JSON_THROW_ON_ERROR);
if (!is_array($records) || !array_is_list($records)) throw new InvalidArgumentException('El archivo debe contener una lista de ubicaciones revisadas.');
$locations = new Locations($repository);
$repository->transaction(function () use ($records,$locations,$organization,$actor) {
    foreach ($records as $record) $locations->register($organization,$actor,$record);
});
echo count($records)." ubicaciones admitidas.\n";
