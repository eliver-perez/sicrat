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
        $operation = $data['action'] ?? ($file===null ? 'delete' : 'replace');
        $target = $data['target'] ?? null;
        if (!in_array($operation,['add','replace','delete','profile','crop'],true)
            || in_array($operation,['profile','crop'],true) && !$target
            || $operation==='add' && $target!==null
            || ($file!==null)!==in_array($operation,['add','replace'],true)) {
            throw new \InvalidArgumentException('Operación de galería inválida.');
        }
        $result = (new FileService($this->repository))->personPhoto($file, $this->crop($data), function () use ($uuid) {
            $person = $this->repository->one('SELECT id,organizacion FROM personas WHERE uuid=?', [Values::binary($uuid)])
                ?? throw new HttpError('La persona no está disponible.',404);
            (new PermissionRepository($this->repository->connection()))->require(Auth::id() ?? 0,'personas.editar',Auth::processId());
            (new ScopeRepository($this->repository->connection()))->assertPerson((int) $person['id'],'personas.editar',Auth::processId());
            return ['record'=>(int) $person['id'], 'organization'=>(int) $person['organizacion']];
        },$operation,$target);
        return $result['photo'] ?? null;
    }

    public function gallery(string $uuid): array
    {
        $person = $this->repository->one('SELECT id,organizacion FROM personas WHERE uuid=?',[Values::binary($uuid)])
            ?? throw new HttpError('La persona no está disponible.',404);
        (new ScopeRepository($this->repository->connection()))->assertPerson((int)$person['id'],'personas.ver',Auth::processId());
        $rows = $this->repository->rows("SELECT a.uuid,a.registro_utc,a.f_registro,u.nombre uploader,a.id=p.fotografia profile,
                a.ancho,a.alto,v.sha256 revision
            FROM personas p JOIN archivos a ON a.entidad_id=p.id AND a.organizacion=p.organizacion
            JOIN archivos_variantes v ON v.archivo=a.id AND v.variante='thumb'
            LEFT JOIN usuarios u ON u.id=a.subido_por WHERE p.id=? AND a.estado='activo' AND a.entidad='personas_fotografias'
            ORDER BY profile DESC,a.id DESC",[$person['id']]);
        return ['limits'=>(new PhotoSettings($this->repository))->read(),'items'=>array_map(static fn($row)=>[
            'id'=>Values::uuidText($row['uuid']),'profile'=>(bool)$row['profile'],'by'=>$row['uploader'] ?? 'Cuenta anterior',
            'date'=>\App\Services\Operations\OperationalTime::local($row['registro_utc'],$row['f_registro']),
            'width'=>$row['ancho'],'height'=>$row['alto'],'revision'=>substr($row['revision'],0,12),
        ],$rows)];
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
