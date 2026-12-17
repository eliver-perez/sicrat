<?php

declare(strict_types=1);

namespace App\Services\Geocoding;

final class Coordinates
{
    public function __construct(public readonly float $latitude, public readonly float $longitude)
    {
        if (!is_finite($latitude) || !is_finite($longitude) || abs($latitude)>90 || abs($longitude)>180) {
            throw new \InvalidArgumentException('Las coordenadas están fuera de rango.');
        }
    }

    public static function from(mixed $latitude, mixed $longitude): self
    {
        if (!is_numeric($latitude) || !is_numeric($longitude)) throw new \InvalidArgumentException('Indica ambas coordenadas.');
        return new self((float) $latitude,(float) $longitude);
    }
}
