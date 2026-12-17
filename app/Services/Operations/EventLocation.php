<?php

declare(strict_types=1);

namespace App\Services\Operations;

use App\Core\HttpError;
use App\Repositories\OperationsRepository;
use App\Services\Common\Values;
use App\Services\Geocoding\Coordinates;
use App\Services\Geocoding\Locations;

final class EventLocation
{
    private const PUBLIC_PURPOSES = ['instalacion_publica','sede_publica','referencia_publica'];

    public function __construct(private OperationsRepository $repository) {}

    public function changes(int $organization, mixed $location): array
    {
        $fields = array_fill_keys(['latitud','longitud','ubicacion_catalogo','origen_ubicacion','precision_ubicacion',
            'precision_metros','verificacion_ubicacion','atribucion_ubicacion'], null);
        if ($location === null) return $fields;
        if (!is_array($location)) throw new \InvalidArgumentException('Indica una ubicación válida.');
        $source = Catalog::choice($location['source'] ?? null, ['manual','gps','catalogo']);
        if ($source === 'catalogo') {
            $site = (new Locations($this->repository))->get($organization, Values::text($location['site'] ?? null,36));
            if (!in_array($site['proposito'], self::PUBLIC_PURPOSES, true) || $site['verificacion'] !== 'verificada' || $site['latitud'] === null || $site['longitud'] === null) {
                throw new HttpError('Selecciona una sede pública verificada.',422);
            }
            return [...$fields,'latitud'=>$site['latitud'],'longitud'=>$site['longitud'],'ubicacion_catalogo'=>$site['id'],
                'origen_ubicacion'=>$source,'precision_ubicacion'=>$site['precision_ubicacion'],
                'verificacion_ubicacion'=>$site['verificacion'],'atribucion_ubicacion'=>$site['atribucion']];
        }
        $point = Coordinates::from($location['latitude'] ?? null,$location['longitude'] ?? null);
        $accuracy = $location['accuracy'] ?? null;
        if ($source !== 'gps' || !is_numeric($accuracy) || !is_finite((float)$accuracy) || $accuracy < 0 || $accuracy > 40000000) $accuracy = null;
        return [...$fields,'latitud'=>$point->latitude,'longitud'=>$point->longitude,'origen_ubicacion'=>$source,
            'precision_ubicacion'=>'punto','precision_metros'=>$accuracy,'verificacion_ubicacion'=>'pendiente'];
    }

    public function sites(int $organization, array $filters): array
    {
        return $this->repository->page("SELECT uuid,nombre FROM geografia_ubicaciones WHERE organizacion=?
            AND proposito IN (?,?,?) AND verificacion='verificada' AND latitud IS NOT NULL AND longitud IS NOT NULL
            AND nombre LIKE ? ORDER BY nombre,id",[$organization,...self::PUBLIC_PURPOSES,'%'.Values::text($filters['search'] ?? '',100,true).'%'],$filters);
    }
}
