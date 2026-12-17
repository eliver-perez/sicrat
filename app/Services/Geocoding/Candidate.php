<?php

declare(strict_types=1);

namespace App\Services\Geocoding;

final class Candidate
{
    public function __construct(
        public readonly Coordinates $coordinates,
        public readonly array $components,
        public readonly string $formatted,
        public readonly string $type,
        public readonly string $geometry,
        public readonly bool $buildingEvidence,
        public readonly bool $interpolated,
        public readonly array $confidence,
        public readonly array $attribution,
    ) {}
}
