<?php

declare(strict_types=1);

use App\Core\Database;
use App\Repositories\CommonRepository;
use App\Services\AdminProvisioningService;
use App\Services\Common\Maintenance;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

function terminalLine($terminal, string $prompt): string
{
    fwrite($terminal, $prompt);
    $line = fgets($terminal);
    if ($line === false) {
        throw new DomainException('Se canceló la operación.');
    }
    return trim($line);
}

function terminalPassword($terminal, string $prompt): string
{
    // El descriptor 3 es la terminal. El texto se devuelve por una tubería anónima.
    $read = <<<'BASH'
mode=$(command -p stty -g <&3) || exit 1
trap 'command -p stty "$mode" <&3' EXIT
trap 'exit 1' HUP INT TERM
command -p stty -echo <&3 || exit 1
printf '%s' "$1" >&3
IFS= read -r -u 3 password || exit 1
printf '%s' "$password"
BASH;
    $process = @proc_open(
        ['/bin/bash', '--noprofile', '--norc', '-c', $read, 'sicrat-password', $prompt],
        [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => $terminal, 3 => $terminal],
        $pipes,
        env_vars: []
    );
    if (!is_resource($process)) {
        throw new DomainException('No se pudo activar la lectura privada de la contraseña.');
    }
    $password = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    $status = proc_close($process);
    fwrite($terminal, PHP_EOL);
    if ($status !== 0 || $password === false) {
        throw new DomainException('Se canceló la lectura de la contraseña.');
    }
    return $password;
}

$command = $argv[1] ?? '--help';
$uuid = ($command === 'rotate' && $argc === 3) ? $argv[2] : null;
if (!($command === 'create' && $argc === 2)
    && !($uuid !== null && preg_match('/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/iD', $uuid))) {
    fwrite(STDERR, "Uso: php bin/provision-admin.php create | rotate UUID\n");
    exit($command === '--help' && $argc <= 2 ? 0 : 2);
}

ini_set('zend.exception_ignore_args', '1');
require dirname(__DIR__) . '/vendor/autoload.php';
require dirname(__DIR__) . '/app/Support/helpers.php';
loadEnv(dirname(__DIR__) . '/.env');

try {
    $terminal = @fopen('/dev/tty', 'r+');
    if ($terminal === false || !stream_isatty($terminal)) {
        throw new DomainException('Ejecuta el comando desde una terminal interactiva.');
    }
    if ($uuid !== null && !Maintenance::active()) {
        throw new DomainException('Activa el mantenimiento de SICRAT antes de rotar la contraseña.');
    }

    $db = (new Database())->getConnection();
    $database = $db->query('SELECT DATABASE()')->fetchColumn();
    if (!is_string($database) || $database === '') {
        throw new DomainException('Configura el nombre de la base de datos de SICRAT.');
    }
    $target = $database . '@' . env('DB_HOST', 'localhost') . ':' . env('DB_PORT', '3306');
    if (terminalLine($terminal, "Confirma el destino escribiendo {$target}: ") !== $target) {
        throw new DomainException('El destino no coincide. Se canceló la operación.');
    }
    if ($command === 'create') {
        $username = terminalLine($terminal, 'Usuario: ');
        $name = terminalLine($terminal, 'Nombre: ');
        $email = terminalLine($terminal, 'Correo electrónico: ');
    } elseif (terminalLine($terminal, "Confirma el UUID de la cuenta escribiendo {$uuid}: ") !== $uuid) {
        throw new DomainException('El UUID no coincide. Se canceló la operación.');
    }

    $password = terminalPassword($terminal, 'Contraseña nueva: ');
    if ($password !== terminalPassword($terminal, 'Repite la contraseña nueva: ')) {
        throw new DomainException('Las contraseñas no coinciden.');
    }
    $provisioning = new AdminProvisioningService(new CommonRepository($db));
    if ($command === 'create') {
        $created = $provisioning->createFirst($username, $name, $email, $password);
        fwrite(STDOUT, "Superadministrador creado. UUID {$created}\n");
    } else {
        if (!Maintenance::active()) {
            throw new DomainException('El mantenimiento dejó de estar activo. Se canceló la operación.');
        }
        $revoked = $provisioning->rotate($uuid, $password);
        fwrite(STDOUT, "Contraseña sustituida. Sesiones revocadas: {$revoked}\n");
    }
} catch (DomainException | InvalidArgumentException $error) {
    fwrite(STDERR, $error->getMessage() . PHP_EOL);
    exit(1);
} catch (Throwable $error) {
    fwrite(STDERR, "No se completó la operación. Verifica la conexión y que estén aplicadas las migraciones.\n");
    exit(1);
}
