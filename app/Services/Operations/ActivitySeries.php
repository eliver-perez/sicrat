<?php

declare(strict_types=1);

namespace App\Services\Operations;

use App\Repositories\OperationsRepository;
use DateTimeImmutable;

final class ActivitySeries
{
    public const LABELS = [
        'interacciones'=>'Interacciones registradas',
        'peticiones'=>'Peticiones recibidas',
        'incidencias'=>'Incidencias registradas',
        'tareas'=>'Tareas completadas',
        'eventos'=>'Eventos realizados',
    ];

    public function __construct(private OperationsRepository $repository) {}

    private function source(string $entity,int $process,array $filters): array
    {
        Catalog::choice($entity,array_keys(self::LABELS));
        if (RecordQuery::supports($entity)) {
            [$from,$args] = (new RecordQuery($this->repository,$entity))->criteria($filters,$process);
            $local = 'r.'.($entity === 'interacciones' ? 'f_registro' : Catalog::entity($entity)['date']);
            $utc = $entity === 'interacciones' ? 'r.registro_utc' : 'r.fecha_utc';
        } else {
            $context = new Context($this->repository);
            [$where,$args] = $entity === 'eventos'
                ? (new EventService($this->repository))->criteria(['process'=>$process,...$filters])
                : $context->predicate($entity,$process,$entity.'.ver');
            $from = "FROM $entity r WHERE ($where)";
            if ($entity === 'tareas') {
                $from .= " AND r.estado='completada'";
                if (!empty($filters['mode'])) {
                    $from .= ' AND r.modalidad=?';
                    $args[] = Catalog::choice($filters['mode'],['individual','colaborativa']);
                }
                $local = 'r.f_finalizacion';
                $utc = 'r.finalizacion_utc';
            } else {
                // La transición de cierre conserva su instante aunque después se edite el evento.
                $from = "FROM eventos r LEFT JOIN eventos_tipos t ON t.id=r.tipo_operativo JOIN operaciones_historial h ON h.id=(
                    SELECT MIN(event.id) FROM operaciones_historial event WHERE event.entidad='eventos'
                    AND event.registro=r.id AND event.proceso=r.proceso AND event.organizacion=r.organizacion
                    AND event.accion='finalizar') WHERE ($where)";
                $local = 'h.fecha';
                $utc = 'h.fecha_utc';
            }
        }
        return [$from,$args,$local,$utc];
    }

    public function monthly(string $entity,int $process,?string $first,?string $last,array $filters=[]): array
    {
        [$from,$args,$local,$utc] = $this->source($entity,$process,$filters);
        return $this->monthlyForSource($from,$args,$local,$utc,$first,$last);
    }

    public function monthlyForSource(string $from,array $args,?string $local,?string $utc,?string $first,?string $last): array
    {
        if ($utc !== null) {
            if ($first === null || $last === null) {
                $legacy = $local === null ? 'NULL' : "CASE WHEN $utc IS NULL AND $local >= '1000-01-01' AND MONTH($local)>0 THEN $local END";
                $ends = $this->repository->one("SELECT MIN($legacy) first_local,
                    MAX($legacy) last_local,MIN($utc) first_utc,MAX($utc) last_utc $from",$args);
                $firstCandidates = array_filter([$ends['first_local'],OperationalTime::local($ends['first_utc'])]);
                $lastCandidates = array_filter([$ends['last_local'],OperationalTime::local($ends['last_utc'])]);
                if (!$firstCandidates || !$lastCandidates) return [];
                $first ??= substr(min($firstCandidates),0,7).'-01';
                $lastMonth = OperationalTime::calendarBoundary(substr(max($lastCandidates),0,7).'-01');
                $last ??= $lastMonth->modify('last day of this month')->format('Y-m-d');
            }
            $boundary = OperationalTime::calendarBoundary($first);
            $end = OperationalTime::calendarBoundary($last,true);
            $result = $periods = [];
            while ($boundary < $end) {
                $next = min($end,$boundary->modify('first day of next month')->setTime(0,0));
                $periods[] = [$boundary->format('Y-m'),$boundary,$next];
                $boundary = $next;
                if (count($periods) === 120 || $boundary >= $end) {
                    array_push($result,...$this->monthlyCounts($from,$args,$local,$utc,$periods));
                    $periods = [];
                }
            }
            return $result;
        }
        if ($first!==null && $last!==null) {
            $start = OperationalTime::calendarBoundary($first);
            $end = OperationalTime::calendarBoundary($last,true);
            [$range,$bounds] = $this->interval($start,$end,$local,null);
            $from .= " AND ($range)";
            array_push($args,...$bounds);
        }
        return $this->repository->rows("SELECT DATE_FORMAT($local,'%Y-%m') label,COUNT(*) value
            $from AND $local IS NOT NULL GROUP BY label ORDER BY label",$args);
    }

    public function daily(string $entity,int $process,DateTimeImmutable $start,int $days): array
    {
        [$from,$args,$local,$utc] = $this->source($entity,$process,[]);
        return $this->dailyForSource($from,$args,$local,$utc,$start,$days);
    }

    public function dailyForSource(string $from,array $args,string $local,?string $utc,DateTimeImmutable $start,int $days): array
    {
        $boundary = $start;
        $periods = [];
        for ($index=0;$index<$days;$index++) {
            $next = $boundary->modify('+1 day');
            $periods[] = [$boundary->format('Y-m-d'),$boundary,$next];
            $boundary = $next;
        }
        return $this->counts($from,$args,$local,$utc,$periods);
    }

    private function monthlyCounts(string $from,array $args,?string $local,string $utc,array $periods): array
    {
        $cases = $parameters = [];
        $last = array_key_last($periods);
        foreach ($periods as $index=>[$label,,$next]) {
            if ($index === $last) break;
            $cases[] = "WHEN $utc < ? THEN ?";
            array_push($parameters,OperationalTime::now($next),$label);
        }
        $utcMonth = $cases ? 'CASE '.implode(' ',$cases).' ELSE ? END' : '?';
        $parameters[] = $periods[$last][0];
        $month = $local === null ? $utcMonth : "CASE WHEN $utc IS NULL THEN DATE_FORMAT($local,'%Y-%m') ELSE $utcMonth END";
        [$range,$bounds] = $this->interval($periods[0][1],$periods[$last][2],$local,$utc);
        $rows = $this->repository->rows("SELECT $month label,COUNT(*) value $from AND ($range) GROUP BY label ORDER BY label",
            [...$parameters,...$args,...$bounds]);
        return array_map(static fn(array $row): array => ['label'=>$row['label'],'value'=>(int)$row['value']],$rows);
    }

    private function counts(string $from,array $args,?string $local,?string $utc,array $periods): array
    {
        $columns = $parameters = $labels = [];
        foreach ($periods as $index=>[$label,$boundary,$next]) {
            [$predicate,$bounds] = $this->interval($boundary,$next,$local,$utc);
            $columns[] = "COUNT(CASE WHEN $predicate THEN 1 END) d$index";
            $labels[] = $label;
            array_push($parameters,...$bounds);
        }
        [$range,$bounds] = $this->interval($periods[0][1],$periods[array_key_last($periods)][2],$local,$utc);
        $totals = $this->repository->one('SELECT '.implode(',',$columns)." $from AND ($range)",
            [...$parameters,...$args,...$bounds]);
        return array_map(static fn($label,$value)=>['label'=>$label,'value'=>(int)$value],$labels,array_values($totals));
    }

    private function interval(DateTimeImmutable $start,DateTimeImmutable $end,?string $local,?string $utc): array
    {
        $parts = $args = [];
        if ($local !== null) {
            $parts[] = '('.($utc === null ? '' : "$utc IS NULL AND ")."$local>=? AND $local<?)";
            $args = [$start->format('Y-m-d H:i:s'),$end->format('Y-m-d H:i:s')];
        }
        if ($utc !== null) {
            $parts[] = "($utc>=? AND $utc<?)";
            array_push($args,OperationalTime::now($start),OperationalTime::now($end));
        }
        return [implode(' OR ',$parts),$args];
    }
}
