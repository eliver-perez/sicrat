<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Auth;
use App\Core\HttpError;
use App\Repositories\CommonRepository;
use App\Repositories\PermissionRepository;
use App\Repositories\ScopeRepository;
use App\Services\Common\FileService;
use App\Services\Common\Values;

final class PersonPhotoService
{
    public function __construct(private CommonRepository $repository) {}

    public function create(array $file, array $data, PersonIdentityService $identity): array
    {
        return (new FileService($this->repository))->personPhoto($file, $this->crop($data), fn () => $identity->create($data));
    }

    public function change(string $uuid, ?array $file, array $data): ?string
    {
        $result = (new FileService($this->repository))->personPhoto($file, $this->crop($data), function () use ($uuid) {
            $person = $this->repository->one('SELECT id,organizacion FROM personas WHERE uuid=?', [Values::binary($uuid)])
                ?? throw new HttpError('La persona no está disponible.',404);
            (new PermissionRepository($this->repository->connection()))->require(Auth::id() ?? 0,'personas.editar',Auth::processId());
            (new ScopeRepository($this->repository->connection()))->assertPerson((int) $person['id'],'personas.editar',Auth::processId());
            return ['record'=>(int) $person['id'], 'organization'=>(int) $person['organizacion']];
        });
        return $result['photo'] ?? null;
    }

    public function reference(int $record): ?string
    {
        $file = $this->repository->one("SELECT a.uuid FROM personas p JOIN archivos a ON a.id=p.fotografia
            AND a.organizacion=p.organizacion AND a.entidad_id=p.id AND a.entidad='personas_fotografias'
            AND a.estado='activo' WHERE p.id=?", [$record]);
        return $file ? Values::uuidText($file['uuid']) : null;
    }

    private function crop(array $data): array
    {
        $crop = [];
        foreach (['x'=>[0,1,0.5],'y'=>[0,1,0.5],'zoom'=>[1,3,1]] as $key=>[$min,$max,$default]) {
            $value = $data['crop_'.$key] ?? $default;
            if (!is_numeric($value) || !is_finite((float) $value) || $value < $min || $value > $max) {
                throw new \InvalidArgumentException('El recorte de la fotografía no es válido.');
            }
            $crop[$key] = (float) $value;
        }
        return $crop;
    }
}
