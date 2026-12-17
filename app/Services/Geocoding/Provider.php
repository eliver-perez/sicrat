<?php

declare(strict_types=1);

namespace App\Services\Geocoding;

interface Provider
{
    public function id(): string;
    public function label(): string;
    public function configured(): bool;
    /** @return list<Candidate> */
    public function search(Address $address): array;
}
