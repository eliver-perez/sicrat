<?php

declare(strict_types=1);

namespace App\Services\Operations;

use App\Core\HttpError;
use App\Repositories\OperationsRepository;
use App\Services\Common\Values;

final class RecordLocation
{
    public function __construct(private OperationsRepository $repository, private string $entity)
    {
        Catalog::choice($entity,RecordQuery::ENTITIES);
    }

    public function place(array $data, ?string $current = null): ?string
    {
        return array_key_exists('place',$data) ? (Values::text($data['place'] ?? '',200,true) ?: null) : $current;
    }

    public function read(int $record): ?array
    {
        $site = $this->repository->one('SELECT lugar,latitud,longitud,origen_ubicacion,precision_ubicacion,precision_metros,
            verificacion_ubicacion,atribucion_ubicacion,obtenida_utc FROM operaciones_sedes WHERE entidad=? AND registro=?',
            [$this->entity,$record]);
        if ($site !== null) {
            $site['attribution'] = json_decode($site['atribucion_ubicacion'] ?? '[]',true);
            $site['obtenida_utc'] = OperationalTime::iso($site['obtenida_utc']);
            unset($site['atribucion_ubicacion']);
        }
        return $site;
    }

    public function save(array $row, array $data, ?string $place, string $instant): void
    {
        $id = (int)$row['id'];
        if (!array_key_exists('location',$data)) {
            if ($place !== ($row['lugar'] ?? null)) {
                $this->repository->execute("UPDATE operaciones_sedes SET verificacion_ubicacion='requiere_revision'
                    WHERE entidad=? AND registro=?",[$this->entity,$id]);
            }
            return;
        }
        $current = $this->read($id);
        if ($current && ($current['verificacion_ubicacion'] === 'verificada' || $current['origen_ubicacion'] === 'catalogo')
            && Values::integer($data['replace_verified'] ?? 0,0,1) !== 1) {
            throw new HttpError('Confirma el reemplazo o retiro de la ubicación verificada.',409);
        }
        $location = $data['location'];
        $fields = (new EventLocation($this->repository))->changes((int)$row['organizacion'],$location);
        if ($location !== null && $fields['origen_ubicacion'] !== 'catalogo'
            && Values::integer($data['public_site'] ?? 0,0,1) !== 1) {
            throw new \InvalidArgumentException('Confirma que el punto corresponde a un lugar público de la actividad o del reporte.');
        }
        $this->repository->execute('DELETE FROM operaciones_sedes WHERE entidad=? AND registro=?',[$this->entity,$id]);
        if ($location === null) return;

        $municipality = null;
        if ($fields['ubicacion_catalogo'] !== null) {
            $catalog = $this->repository->one('SELECT nombre,domicilio,obtenida_en FROM geografia_ubicaciones WHERE id=?',
                [$fields['ubicacion_catalogo']]);
            $place = $catalog['nombre'];
            $instant = $catalog['obtenida_en'] ?? $instant;
            $address = json_decode($catalog['domicilio'],true,512,JSON_THROW_ON_ERROR);
            if (!empty($address['municipality']) && !empty($address['state'])) {
                $municipality = mb_substr($address['municipality'].', '.$address['state'],0,190);
            }
        } else {
            $place = Values::text($place,200);
            if (Values::integer($location['approximate'] ?? 0,0,1) === 1) $fields['precision_ubicacion'] = 'aproximada';
        }
        $this->repository->execute('INSERT INTO operaciones_sedes
            (entidad,registro,lugar,latitud,longitud,ubicacion_catalogo,origen_ubicacion,precision_ubicacion,precision_metros,
                verificacion_ubicacion,atribucion_ubicacion,obtenida_utc,municipio_publico)
            VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)',[$this->entity,$id,$place,...array_values($fields),$instant,$municipality]);
    }
}
