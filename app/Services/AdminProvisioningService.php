<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Security\PasswordPolicy;
use App\Core\Service;
use App\Repositories\CommonRepository;
use App\Repositories\UsersRepository;
use App\Services\Common\AuditService;
use App\Services\Common\Values;
use App\Services\Operations\OperationalTime;
use DomainException;
use InvalidArgumentException;

final class AdminProvisioningService extends Service
{
    private UsersRepository $users;
    private AuditService $audit;

    public function __construct(private CommonRepository $repository)
    {
        $this->users = new UsersRepository($repository->connection());
        $this->audit = new AuditService($repository);
    }

    public function createFirst(string $username, string $name, string $email, #[\SensitiveParameter] string $password): string
    {
        $username = Values::text($username, 60);
        $name = Values::text($name, 40);
        $email = Values::text($email, 150);
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new InvalidArgumentException('El correo electrónico no es válido.');
        }
        $hash = $this->encrypt_hash($this->validatePassword($password));

        return $this->repository->transaction(function () use ($username, $name, $email, $hash): string {
            // La fila del rol existe aun con usuarios vacío y serializa dos altas simultáneas.
            $role = $this->repository->one("SELECT id FROM usuarios_tipos WHERE codigo = 'superadmin' FOR UPDATE");
            if ($role === null) {
                throw new DomainException('El catálogo carece del rol superadmin. Verifica la instalación.');
            }
            if ($this->repository->one('SELECT id FROM usuarios ORDER BY id LIMIT 1 FOR UPDATE') !== null) {
                throw new DomainException('El aprovisionamiento inicial requiere una instalación sin cuentas.');
            }

            $uuid = $this->generateUuidBinary();
            $instant = OperationalTime::now();
            $userId = $this->users->insertUser([
                'uuid' => $uuid,
                'organization' => null,
                'username' => $username,
                'email' => $email,
                'name' => $name,
                'last_name' => null,
                'second_last_name' => null,
                'password' => $hash,
                'user_type' => (int) $role['id'],
                'uid' => null,
                'status' => 1,
            ], $instant);
            $this->audit->record(null, null, 'aprovisionar_superadministrador', 'usuarios', $userId,
                information: ['origen' => 'cli'], instant: $instant);

            return $this->uuidBinaryToString($uuid);
        });
    }

    public function rotate(string $uuid, #[\SensitiveParameter] string $password): int
    {
        $binaryUuid = $this->uuidStringToBinary($uuid);
        $password = $this->validatePassword($password);
        $hash = $this->encrypt_hash($password);

        return $this->repository->transaction(function () use ($binaryUuid, $password, $hash): int {
            $user = $this->repository->one(
                "SELECT u.id, u.organizacion, u.password_hash FROM usuarios u
                 INNER JOIN usuarios_tipos t ON t.id = u.tipo_usuario
                 WHERE u.uuid = ? AND t.codigo = 'superadmin' FOR UPDATE",
                [$binaryUuid]
            );
            if ($user === null) {
                throw new DomainException('El UUID no corresponde a una cuenta de tipo superadmin.');
            }
            if (PasswordPolicy::verify($password, $user['password_hash'])) {
                throw new InvalidArgumentException('La contraseña nueva debe ser distinta de la actual.');
            }

            $instant = OperationalTime::now();
            $userId = (int) $user['id'];
            $this->users->updatePassword(['uuid' => $binaryUuid, 'password' => $hash], $instant);
            $revoked = $this->repository->execute(
                'UPDATE usuarios_sesiones
                 SET destruida_en = ?, destruida_utc = ?, motivo_cierre = ?
                 WHERE usuario = ? AND destruida_en IS NULL',
                [OperationalTime::local($instant), $instant, 'rotacion_cli', $userId]
            );
            $organization = $user['organizacion'] === null ? null : (int) $user['organizacion'];
            $this->audit->record($organization, null, 'rotar_contrasena_superadministrador', 'usuarios', $userId,
                information: ['origen' => 'cli', 'sesiones_revocadas' => $revoked], instant: $instant);

            return $revoked;
        });
    }

    private function validatePassword(#[\SensitiveParameter] string $password): string
    {
        $password = PasswordPolicy::newPassword($password);
        if (strlen(trim($password)) < 16) {
            throw new InvalidArgumentException('La contraseña debe ocupar al menos 16 bytes sin contar los espacios de los extremos.');
        }
        return $password;
    }
}
