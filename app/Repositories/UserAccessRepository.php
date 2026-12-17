<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Auth\Authorization;
use App\Core\HttpError;
use App\Services\Operations\OperationalTime;
use PDO;

class UserAccessRepository
{
    public function __construct(private PDO $db) {}
    public function connection(): PDO { return $this->db; }
    public function user(string $uuid): array
    {
        $statement = $this->db->prepare('SELECT u.id, u.organizacion, u.tipo_usuario, u.activo, ut.codigo tipo_codigo, u.persona, p.uuid persona_uuid, p.codigo_persona, CONCAT_WS(\' \',p.nombre,p.paterno,p.materno) persona_nombre FROM usuarios u JOIN usuarios_tipos ut ON ut.id=u.tipo_usuario LEFT JOIN personas p ON p.id=u.persona WHERE u.uuid=?');
        $statement->execute([$uuid]);
        $user = $statement->fetch(PDO::FETCH_ASSOC);
        if (!$user) throw new HttpError('La cuenta no está disponible.', 404);
        if ($user['organizacion'] === null && !\App\Core\Auth::isSuperAdmin()) throw new HttpError('La cuenta no está disponible.', 404);
        if ($user['organizacion'] !== null) Authorization::assertOrganization((int) $user['organizacion']);
        (new AccountScopeRepository($this->db))->assertUser((int) $user['id'],'usuarios.administrar',\App\Core\Auth::processId());
        return $user;
    }
    public function accesses(int $user): array
    {
        $statement = $this->db->prepare('SELECT pe.uuid,pe.proceso,up.tipo_usuario,ut.tipo,up.activo,up.registro_utc,up.actualizacion_utc,up.baja_utc FROM usuarios_procesos up JOIN procesos_electorales pe ON pe.id=up.proceso JOIN usuarios_tipos ut ON ut.id=up.tipo_usuario WHERE up.usuario=? ORDER BY pe.proceso,pe.id');
        $statement->execute([$user]);
        return $statement->fetchAll(PDO::FETCH_ASSOC);
    }
    public function typeCode(int $type): ?string
    {
        $statement = $this->db->prepare('SELECT codigo FROM usuarios_tipos WHERE id=?');
        $statement->execute([$type]);
        $code = $statement->fetchColumn();
        return $code === false ? null : (string) $code;
    }
    public function assign(int $user, int $process, int $type, int $active,string $instant): void
    {
        $local=OperationalTime::local($instant);
        $statement = $this->db->prepare('INSERT INTO usuarios_procesos (usuario,proceso,tipo_usuario,activo,f_registro,registro_utc,f_baja,baja_utc)
            VALUES (?,?,?,?,?,?,?,?) ON DUPLICATE KEY UPDATE tipo_usuario=VALUES(tipo_usuario),activo=VALUES(activo),
            actualizacion_utc=VALUES(registro_utc),f_baja=VALUES(f_baja),baja_utc=VALUES(baja_utc)');
        $statement->execute([$user,$process,$type,$active,$local,$instant,$active===1 ? null : $local,$active===1 ? null : $instant]);
        $this->synchronizeMessaging($user);
    }
    public function link(int $user, ?int $person,string $instant): void
    {
        $statement = $this->db->prepare('UPDATE usuarios SET persona=?,f_actualizacion=?,actualizacion_utc=? WHERE id=?');
        $statement->execute([$person,OperationalTime::local($instant),$instant,$user]);
        $this->synchronizeMessaging($user);
    }
    private function synchronizeMessaging(int $user): void
    {
        $statement=$this->db->prepare('SELECT organizacion FROM usuarios WHERE id=?'); $statement->execute([$user]); $organization=$statement->fetchColumn();
        if ($organization) (new \App\Services\Operations\MessagingService(new CommonRepository($this->db)))->synchronizeOrganization((int) $organization);
    }
}
