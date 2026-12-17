<?php

declare(strict_types=1);

namespace App\Services\Operations;

use DateTimeImmutable;
use DateTimeZone;

final class OperationalTime
{
    public const DEFAULT_ZONE = 'America/Mexico_City';
    public const SQL = 'Y-m-d H:i:s';
    public const SQL_MICROSECOND = 'Y-m-d H:i:s.u';

    public static function zone(): DateTimeZone
    {
        static $zones = [];
        $name = (string) \env('APP_TIMEZONE', self::DEFAULT_ZONE);
        if (isset($zones[$name])) return $zones[$name];
        if (!in_array($name, DateTimeZone::listIdentifiers(DateTimeZone::ALL_WITH_BC), true)) {
            throw new \InvalidArgumentException('APP_TIMEZONE debe ser un identificador IANA válido.');
        }
        return $zones[$name] = new DateTimeZone($name);
    }

    public static function instant(?\DateTimeInterface $reference = null): DateTimeImmutable
    {
        $utc = new DateTimeZone('UTC');
        return $reference === null ? new DateTimeImmutable('now', $utc)
            : DateTimeImmutable::createFromInterface($reference)->setTimezone($utc);
    }

    public static function now(?\DateTimeInterface $reference = null): string
    {
        return self::instant($reference)->format(self::SQL);
    }

    public static function today(?\DateTimeInterface $reference = null): string
    {
        return self::instant($reference)->setTimezone(self::zone())->format('Y-m-d');
    }

    public static function fromUtc(string $value): DateTimeImmutable
    {
        $format = str_contains($value,'.') ? self::SQL_MICROSECOND : self::SQL;
        $instant = DateTimeImmutable::createFromFormat('!'.$format, $value, new DateTimeZone('UTC'));
        if ($instant === false || $instant->format($format) !== $value) {
            throw new \InvalidArgumentException('Instante UTC inválido.');
        }
        return $instant;
    }

    public static function local(?string $utc, ?string $legacy = null, ?string $format = null): ?string
    {
        return $utc === null ? $legacy : self::localIn($utc,self::zone(),$format);
    }

    public static function localIn(string $utc, DateTimeZone $zone, ?string $format = null): string
    {
        return self::fromUtc($utc)->setTimezone($zone)->format($format ?? (str_contains($utc,'.') ? self::SQL_MICROSECOND : self::SQL));
    }

    public static function legacyLocal(string $utc): string
    {
        return self::localIn($utc,new DateTimeZone(self::DEFAULT_ZONE));
    }

    public static function utc(string $local, ?DateTimeZone $zone = null): string
    {
        return self::now(self::programmed($local,$zone ?? self::zone()));
    }

    public static function programmed(string $local, DateTimeZone $zone, bool $repeat = false): DateTimeImmutable
    {
        // Validar primero los componentes civiles. PHP ajusta una hora inexistente a la hora siguiente válida.
        self::fromUtc($local);
        $date = DateTimeImmutable::createFromFormat('!'.self::SQL, $local, $zone);
        if ($date === false || (!$repeat && $date->format(self::SQL) !== $local)) {
            throw new \InvalidArgumentException('La fecha y hora no existen en la zona configurada.');
        }
        $instant = $date->getTimestamp();
        $wall = $instant + $date->getOffset();
        $first = $instant;
        foreach ($zone->getTransitions($instant - 86400, $instant + 86400) ?: [] as $transition) {
            $candidate = $wall - $transition['offset'];
            if ($candidate !== $instant && $zone->getOffset(new DateTimeImmutable('@'.$candidate)) === $transition['offset']) {
                if (!$repeat) throw new \InvalidArgumentException('La hora se repite por el cambio de horario. Selecciona otra hora.');
                $first = min($first,$candidate);
            }
        }
        return $date->setTimestamp($first);
    }

    public static function iso(?string $utc): ?string
    {
        return $utc === null ? null : self::fromUtc($utc)->format(str_contains($utc,'.') ? 'Y-m-d\TH:i:s.u\Z' : 'Y-m-d\TH:i:s\Z');
    }

    public static function present(array $row, array $columns): array
    {
        foreach ($columns as $display => $utc) {
            $row[$display] = self::local($row[$utc], $row[$display]);
            $row[$utc] = self::iso($row[$utc]);
        }
        return $row;
    }

    public static function calendarBoundary(string $day, bool $nextDay = false): DateTimeImmutable
    {
        $boundary = DateTimeImmutable::createFromFormat('!Y-m-d', $day, self::zone());
        if ($boundary === false || $boundary->format('Y-m-d') !== $day) {
            throw new \InvalidArgumentException('Fecha de calendario inválida.');
        }
        return $nextDay ? $boundary->modify('tomorrow') : $boundary;
    }
}
