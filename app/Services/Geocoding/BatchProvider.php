<?php

declare(strict_types=1);

namespace App\Services\Geocoding;

interface BatchProvider extends Provider
{
    /** @param list<Address> $addresses */
    public function submit(array $addresses): string;
    /** @return array<string,list<Candidate>>|null Candidatos indexados por texto canónico. */
    public function poll(string $remoteId): ?array;
    public function batchUnits(int $size): float;
}
