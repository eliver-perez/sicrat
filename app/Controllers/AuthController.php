<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Service;
use App\Core\Controller;

use App\Core\Request;
use App\Core\Response;
use App\Auth\Session;
use App\Core\Database;
use App\Core\Security\PasswordPolicy;
use App\Core\Security\Csrf;

use App\Services\AuthService;
use App\Services\Operations\OperationalTime;

use PDO;
use DateTimeImmutable;
use Throwable;

use function App\Helpers\getDeviceType;

class AuthController extends Controller
{

    private function getService(): AuthService
    {
        return new AuthService();
    }

    public function login(Request $request, Response $response)
    {
        $service = $this->getService();

        $salt = env('HMAC_SALT');

        if(!$salt) {
            throw new \RuntimeException('HMAC_SALT no está configurado.');
        }

        Session::start();

        $database = new Database();
        $conn = $database->getConnection();

        try {
            $username = $request->input('username', '');
            $password = $request->input('password', '');
            if (!is_string($username) || !is_string($password)) {
                return $response->error('Usuario y contraseña deben ser texto.', 422);
            }
            $username = trim($username);
            $keep = (int)$request->input('keep_me_logged_in', 0) === 1;

            if ($username === '' || $password === '') {
                return $response->json([
                    'status' => 'VALIDATION_ERROR',
                    'message' => 'Usuario y contraseña son obligatorios.'
                ], 422);
            }

            $stmt = $conn->prepare("
                SELECT u.id,
                       u.uuid,
                       u.organizacion cuenta_organizacion,
                       o.id organizacion_id,
                       o.uuid organizacion_uuid,
                       o.organizacion,
                       pe.id proceso_id,
                       pe.uuid proceso_uuid,
                       pe.proceso,
                        TRIM(
                            CONCAT(
                                u.nombre, ' ',
                                COALESCE(u.paterno, ''), ' ',
                                COALESCE(u.materno, '')
                            )
                        ) nombre,
                       u.usuario,
                       u.email,
                       u.password_hash,
                       u.activo,
                       ut.id tipo_usuario_id,
                       ut.codigo tipo_usuario_codigo,
                       ut.tipo tipo_usuario
                FROM usuarios u
                    INNER JOIN usuarios_tipos ut
                        ON u.tipo_usuario = ut.id
                    LEFT JOIN usuarios_procesos up
                        ON up.usuario = u.id
                            AND up.activo = 1
                            AND up.f_baja IS NULL
                    LEFT JOIN procesos_electorales pe
                        ON up.proceso = pe.id
                    LEFT JOIN organizaciones o
                        ON u.organizacion = o.id
                WHERE u.usuario = :usuario
                LIMIT 1
            ");
            $stmt->bindValue(':usuario', $username, PDO::PARAM_STR);
            $stmt->execute();

            $user = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$user) {
                return $response->json(['status' => 'ERROR_AUTENTICACION'], 401);
            }

            if (!PasswordPolicy::verify(PasswordPolicy::read($password), $user['password_hash'])) {
                return $response->json(['status' => 'ERROR_AUTENTICACION'], 401);
            }

            if ((int)$user['activo'] !== 1) {
                return $response->json(['status' => 'FAIL_NOT_ACTIVE'], 403);
            }

            $organization_id = $user['cuenta_organizacion'];
            $organization_uuid = $user['organizacion_uuid'];
            $organization = $user['organizacion'];
            $process_id = $user['proceso_id'];
            $process_uuid = $user['proceso_uuid'];
            $process = $user['proceso'];
            $user_role = null;
            $user_type_id = $user['tipo_usuario_id'];
            $user_type_code = $user['tipo_usuario_codigo'];
            $user_type = $user['tipo_usuario'];

            $stmt = $conn->prepare("
                SELECT
                up.id,
                pe.id proceso_id,
                pe.uuid proceso_uuid,
                pe.proceso,
                ut.id tipo_usuario_id,
                ut.codigo tipo_usuario_codigo,
                ut.tipo tipo_usuario
                FROM usuarios u
                    LEFT JOIN usuarios_procesos up
                        ON u.id = up.usuario
                    LEFT JOIN procesos_electorales pe
                        ON up.proceso = pe.id
                    INNER JOIN usuarios_tipos ut
                        ON up.tipo_usuario = ut.id
                WHERE up.usuario = :usuario
                    AND up.f_baja IS NULL
                    AND up.activo = 1
                    AND pe.estatus = 1
                    AND pe.organizacion = u.organizacion
            ");

            $stmt->bindParam(':usuario', $user['id']);
            $stmt->execute();
            $data = $stmt->fetchAll();
            $tipos_usuario = array();
            foreach($data as $tu) {
                array_push($tipos_usuario, array('id'                   => $tu['id'],
                                                'proceso_id'            => $tu['proceso_id'],
                                                'proceso_uuid'          => $tu['proceso_uuid'],
                                                'proceso'               => $tu['proceso'],
                                                'tipo_usuario_id'       => $tu['tipo_usuario_id'],
                                                'tipo_usuario_codigo'   => $tu['tipo_usuario_codigo'],
                                                'tipo_usuario'          => $tu['tipo_usuario']));
            }

            $conn->beginTransaction();

            session_regenerate_id(true);
            $_SESSION = [];
            $_SESSION['SICRAT_CSRF_TOKEN'] = bin2hex(random_bytes(32));

            $tokenBin = random_bytes(32);
            $token = bin2hex($tokenBin);
            $tokenHash = hash_hmac('sha256', $tokenBin, $salt, true);

            $ip = $_SERVER['REMOTE_ADDR'] ?? null;
            $userAgent = $_SERVER['HTTP_USER_AGENT'] ?? null;
            if ($userAgent !== null) {
                $userAgent = mb_substr($userAgent, 0, 255);
            }

            $dispositivo = getDeviceType($userAgent);
            if ($dispositivo !== null) {
                $dispositivo = mb_substr($dispositivo, 0, 255);
            }

            $ahora = new DateTimeImmutable('now',new \DateTimeZone('UTC'));
            $now = $ahora->format(OperationalTime::SQL);
            $local = OperationalTime::local($now);
            $_SESSION['SICRAT_AUTH_TIME'] = $local;
            $expiraEn = $keep ? $ahora->modify('+30 days') : $ahora->modify('+8 hours');
            $expires = $expiraEn->format(OperationalTime::SQL);
            $_SESSION['SICRAT_AUTH_EXPIRES'] = OperationalTime::local($expires);

            $session_id = random_bytes(16);
            $_SESSION['SICRAT_LAST_ACTIVITY'] = time();
            $_SESSION['SICRAT_AUTH_TOKEN'] = $token;
            $_SESSION['SICRAT_ID'] = (int)$user['id'];
            $_SESSION['SICRAT_GLOBAL_TYPE_CODE'] = $user_type_code;
            $_SESSION['SICRAT_UUID'] = $service->uuidBinaryToString($user['uuid']);
            $_SESSION['SICRAT_USERNAME'] = $user['usuario'];
            $_SESSION['SICRAT_EMAIL'] = $user['email'];
            $_SESSION['SICRAT_NAME'] = $user['nombre'];
            $_SESSION['SICRAT_ORGANIZATION_ID'] = $organization_id;
            $_SESSION['SICRAT_ORGANIZATION_UUID'] = $organization_uuid != null ? $service->uuidBinarytoString($organization_uuid) : '';
            $_SESSION['SICRAT_ORGANIZATION'] = $organization;
            $_SESSION['SICRAT_ORGANIZATION_PROCESS_ID'] = null;
            $_SESSION['SICRAT_ORGANIZATION_PROCESS'] = null;
            $_SESSION['SICRAT_USER_ROLE'] = null;
            $_SESSION['SICRAT_USER_TYPE_CODE'] = $user_type_code;
            $_SESSION['SICRAT_USER_TYPE'] = $user_type;

            $_SESSION['SICRAT_AVAILABLE_ROLES'] = count($tipos_usuario) > 1 ? $tipos_usuario : null;

            $stmt = $conn->prepare("
                UPDATE usuarios_sesiones
                SET destruida_en = :local, destruida_utc = :utc
                WHERE usuario = :uid
                    AND destruida_en IS NULL
            ");
            $stmt->bindValue(':uid', (int)$user['id'], PDO::PARAM_INT);
            $stmt->bindValue(':local', $local);
            $stmt->bindValue(':utc', $now);
            $stmt->execute();

            $stmt = $conn->prepare("
                INSERT INTO usuarios_sesiones
                (
                    id,
                    usuario,
                    token_hash,
                    f_registro,
                    ultima_actividad,
                    expira_en,
                    registro_utc,
                    actividad_utc,
                    expira_utc,
                    ip,
                    user_agent,
                    dispositivo
                )
                VALUES
                (
                    :id,
                    :usuario,
                    :token_hash,
                    :registro_local,
                    :actividad_local,
                    :expira_en,
                    :registro_utc,
                    :actividad_utc,
                    :expira_utc,
                    :ip,
                    :user_agent,
                    :dispositivo
                )
            ");
            $stmt->bindValue(':id', $session_id, PDO::PARAM_LOB);
            $stmt->bindValue(':usuario', (int)$user['id'], PDO::PARAM_INT);
            // $stmt->bindValue(':token_aux', $token, PDO::PARAM_STR);
            $stmt->bindValue(':token_hash', $tokenHash, PDO::PARAM_LOB);
            $stmt->bindValue(':registro_local', $local);
            $stmt->bindValue(':actividad_local', $local);
            $stmt->bindValue(':expira_en', $_SESSION['SICRAT_AUTH_EXPIRES']);
            $stmt->bindValue(':registro_utc', $now);
            $stmt->bindValue(':actividad_utc', $now);
            $stmt->bindValue(':expira_utc', $expires);
            $stmt->bindValue(':ip', $ip);
            $stmt->bindValue(':user_agent', $userAgent);
            $stmt->bindValue(':dispositivo', $dispositivo);
            $stmt->execute();

            $stmt = $conn->prepare("
                UPDATE usuarios
                SET f_ultima_conexion = :local, ultima_conexion_utc = :utc
                WHERE id = :uid
            ");
            $stmt->bindValue(':uid', (int)$user['id'], PDO::PARAM_INT);
            $stmt->bindValue(':local', $local);
            $stmt->bindValue(':utc', $now);
            $stmt->execute();

            if (!(new \App\Auth\SessionValidator($conn))->validate()) {
                throw new \App\Core\HttpError('No autenticado.', 401);
            }
            (new \App\Services\ElectoralContextService($conn))->initialize();

            $conn->commit();

            return $response->json([
                'status' => 'OK',
                'data' => [
                    'id' => (int)$user['id'],
                    'usuario' => $user['usuario'],
                    'nombre' => $user['nombre'],
                    'email' => $user['email']
                ]
            ]);
        } catch (Throwable $e) {
            if ($conn->inTransaction()) {
                $conn->rollBack();
            }

            Session::clear();

            error_log((string) $e);
            return $response->json([
                'status' => 'ERROR_SQL',
                'message' => 'No fue posible iniciar sesión.'
            ], 500);
        }
    }

    public function logout(Request $request, Response $response) {
        $conn = (new Database())->getConnection();
        try {
            $token = $_SESSION['SICRAT_AUTH_TOKEN'];
            $statement = $conn->prepare('UPDATE usuarios_sesiones SET destruida_en = :local, destruida_utc = :utc, motivo_cierre = :motivo WHERE usuario = :usuario AND token_hash = :token AND destruida_en IS NULL');
            $now = OperationalTime::now();
            $statement->bindValue(':local', OperationalTime::local($now));
            $statement->bindValue(':utc', $now);
            $statement->bindValue(':motivo', 'logout');
            $statement->bindValue(':usuario', (int) $_SESSION['SICRAT_ID'], PDO::PARAM_INT);
            $statement->bindValue(':token', hash_hmac('sha256', hex2bin($token), env('HMAC_SALT'), true), PDO::PARAM_LOB);
            $statement->execute();
            Session::clear();
            return $response->json(['status' => 'OK']);
        } catch (Throwable $exception) {
            Session::clear();
            return $response->exception($exception);
        }
    }

    public function me(Request $request, Response $response)
    {
        Session::start();

        if (empty($_SESSION['SICRAT_ID'])) {
            return $response->json([
                'status' => 'UNAUTHORIZED'
            ], 401);
        }

        return $response->json([
            'status' => 'OK',
            'data' => [
                'id' => $_SESSION['SICRAT_ID'],
                'email' => $_SESSION['SICRAT_EMAIL'] ?? null,
                'nombre' => $_SESSION['SICRAT_NAME'] ?? null,
                'auth_time' => $_SESSION['SICRAT_AUTH_TIME'] ?? null,
                'csrf_token' => Csrf::token(),
                'process_id' => \App\Core\Auth::processId(),
                'type_code' => $_SESSION['SICRAT_USER_TYPE_CODE'] ?? null,
                'is_superadmin' => \App\Core\Auth::isSuperAdmin(),
                'rights' => $_SESSION['SICRAT_RIGHTS'] ?? [],
                'scopes' => $_SESSION['SICRAT_PERMISSION_SCOPES'] ?? [],
            ]
        ]);
    }
}
