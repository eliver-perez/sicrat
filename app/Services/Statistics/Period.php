<?php

declare(strict_types=1);

namespace App\Services\Statistics;

use App\Services\Common\Values;
use App\Services\Operations\OperationalTime;
use DateTimeImmutable;

final class Period
{
    public function __construct(public readonly ?string $from, public readonly ?string $to) {}

    public static function resolve(array $filters): array
    {
        $today = new DateTimeImmutable('today', OperationalTime::zone());
        $preset = $filters['period'] ?? 'month';
        $month = (int)$today->format('n');
        $year = (int)$today->format('Y');
        $start = match ($preset) {
            'month' => $today->modify('first day of this month'),
            'quarter' => $today->setDate($year,1 + 3 * intdiv($month - 1,3),1),
            'year' => $today->setDate($year,1,1),
            'all', 'custom' => null,
            default => throw new \InvalidArgumentException('Periodo inválido.')
        };
        $end = $preset === 'all' ? null : $today;
        if ($preset === 'custom') {
            $start = new DateTimeImmutable(Values::date($filters['from'] ?? null),OperationalTime::zone());
            $end = new DateTimeImmutable(Values::date($filters['to'] ?? null),OperationalTime::zone());
            if ($start > $end) throw new \InvalidArgumentException('La fecha final debe ser igual o posterior a la inicial.');
        }
        $previous = null;
        if ($start !== null && ($filters['compare'] ?? '') === '1') {
            $days = (int)$start->diff($end)->days + 1;
            $previousStart = $start->modify(match ($preset) {
                'month'=>'-1 month', 'quarter'=>'-3 months', 'year'=>'-1 year', default=>"-$days days"
            });
            $previousEnd = min($start->modify('-1 day'),$previousStart->modify('+'.($days-1).' days'));
            $previous = new self($previousStart->format('Y-m-d'),$previousEnd->format('Y-m-d'));
        }
        return [new self($start?->format('Y-m-d'),$end?->format('Y-m-d')),$previous];
    }

    public function filters(): array
    {
        return array_filter(['from'=>$this->from,'to'=>$this->to],static fn($value)=>$value!==null);
    }

    public function sql(string $column,array &$args): string
    {
        if ($this->from === null) return '';
        array_push($args,$this->from,(new DateTimeImmutable($this->to))->modify('+1 day')->format('Y-m-d'));
        return " AND $column>=? AND $column<?";
    }

    public function label(): string
    {
        return $this->from === null ? 'Todo el periodo' : $this->from.' a '.$this->to;
    }
}
