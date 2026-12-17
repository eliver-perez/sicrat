<?php

declare(strict_types=1);

namespace App\Services\Common;

use App\Core\HttpError;
use App\Services\Operations\OperationalTime;

final class ApprovalState
{
	// Los vencimientos anteriores eran valores de entrada validados por PHP en Ciudad de México.
	// Las marcas históricas de creación y resolución se conservan sin inferir su origen.
	public static function legacyClock(string $utc): string
	{
		return OperationalTime::legacyLocal($utc);
	}

	public static function expired(array $approval, string $utc): bool
	{
		if ($approval['vence_utc'] !== null) return $approval['vence_utc'] <= $utc;
		return $approval['vence_en'] !== null && $approval['vence_en'] <= self::legacyClock($utc);
	}

	public static function pending(string $state): void { if ($state!=='pendiente') throw new HttpError('La solicitud ya fue resuelta.',409); }
	public static function resolver(int $assigned,int $actor,bool $super): void { if ($assigned!==$actor && !$super) throw new HttpError('Esta solicitud corresponde a otro aprobador.',403); }
	public static function decision(bool $approved): string { return $approved ? 'aprobada' : 'rechazada'; }
}
