<?php

declare(strict_types=1);

namespace App\Services\Geocoding;

final class ProviderFailure extends \RuntimeException
{
    public function __construct(public readonly string $reason, public readonly int $retryAfter = 0)
    {
        parent::__construct($reason);
    }
}
