<?php

declare(strict_types=1);

namespace App\Services\Operations;

use App\Repositories\OperationsRepository;

final class RecordIndicators
{
    public function __construct(private OperationsRepository $repository, private string $entity, private ?string $asOfUtc = null)
    {
        Catalog::choice($entity,RecordQuery::ENTITIES);
    }

    public function totals(string $from, array $args, int $process): array
    {
        $interaction = $this->entity === 'interacciones';
        $parameters = [];
        if ($interaction) {
            $query = new RecordQuery($this->repository,$this->entity);
            $people = $query->canSearchPerson($process) ? 'COUNT(DISTINCT r.persona)' : 'NULL';
            $evidence = 'NULL';
            $context = new Context($this->repository);
            if ($context->allowed('archivos.ver',$process)) {
                [$scope,$parameters] = $context->predicate($this->entity,$process,'archivos.ver');
                array_unshift($parameters,$process);
                $evidence = "COALESCE(SUM(EXISTS(SELECT 1 FROM archivos f
                    WHERE f.entidad='interacciones' AND f.entidad_id=r.id AND f.proceso=? AND f.estado='activo' AND ($scope))),0)";
            }
            $extra = "$people people,
                SUM(EXISTS(SELECT 1 FROM operaciones_historial h WHERE h.entidad='interacciones' AND h.registro=r.id AND h.accion='comentar')) followups,
                $evidence evidence";
        } else {
            $extra = "SUM(r.estado='abierta') abierta,SUM(r.estado='en_atencion') en_atencion,
                SUM(r.estado='correccion') correccion,SUM(r.estado='validacion') validacion,
                SUM(r.estado='cerrada') cerrada,SUM(r.estado='cancelada') cancelada,SUM(r.responsable IS NULL) unassigned,
                SUM(pr.codigo IN ('ALTA','URGENTE')) priority_count";
        }
        $totals = $this->repository->one("SELECT COUNT(*) records,COUNT(s.registro) located,
            COALESCE(SUM(s.verificacion_ubicacion='requiere_revision'),0) review,$extra $from",[...$parameters,...$args]);
        $totals = array_map(static fn($value)=>$value === null ? null : (int)$value,$totals);
        foreach ($totals as $key=>&$total) {
            if (!in_array($key,['people','evidence'],true)) $total ??= 0;
        }
        unset($total);
        $totals['missing'] = $totals['records'] - $totals['located'];
        if (!$interaction) {
            $totals['resolved'] = $totals['cerrada'];
            $eligible = $totals['records'] - $totals['cancelada'];
            $totals['resolution_percent'] = $eligible ? round(100*$totals['resolved']/$eligible,1) : null;
        }
        return $totals;
    }

    public function report(array $filters, int $process,bool $extended=false): array
    {
        $cutoff = $this->asOfUtc ?? OperationalTime::now();
        [$from,$args] = (new RecordQuery($this->repository,$this->entity))->criteria($filters,$process);
        $from .= ' AND (r.fecha_utc IS NULL OR r.fecha_utc<=?)';
        $args[] = $cutoff;
        $totals = $this->totals($from,$args,$process);
        $interaction = $this->entity === 'interacciones';
        $catalog = $interaction ? 't.tipo' : "COALESCE(c.nombre,r.categoria,'General')";
        $date = Catalog::entity($this->entity)['date'];
        $series = new ActivitySeries($this->repository);
        $caseSeries = [];
        if (!$interaction && $extended) {
            [$closed,$closedArgs] = (new RecordQuery($this->repository,$this->entity))->criteria(
                array_diff_key($filters,['from'=>true,'to'=>true]),$process);
            $closed .= " AND r.estado='cerrada'";
            $closure = "SELECT r.id,MIN(h.fecha_utc) instant FROM
                (SELECT r.id,r.proceso,r.organizacion,r.fecha_utc $closed) r JOIN operaciones_historial h ON h.registro=r.id AND h.entidad=?
                AND h.proceso=r.proceso AND h.organizacion=r.organizacion
                AND h.estado_resultante='cerrada' AND h.accion IN ('solicitar_cierre','validacion') AND h.fecha_utc<=?
                AND (r.fecha_utc IS NULL OR h.fecha_utc>=r.fecha_utc) GROUP BY r.id";
            $closureArgs = [...$closedArgs,$this->entity,$cutoff];
            $where = '';
            foreach (['from'=>'>=','to'=>'<'] as $key=>$operator) {
                if (empty($filters[$key])) continue;
                $day = OperationalTime::calendarBoundary($filters[$key],$key==='to');
                $where .= " AND q.instant $operator ?";
                $closureArgs[] = OperationalTime::now($day);
            }
            $caseSeries = [
                'priority'=>$this->repository->rows("SELECT COALESCE(pr.prioridad,'Sin prioridad') label,COUNT(*) total
                    $from GROUP BY label ORDER BY total DESC,label",$args),
                'age_groups'=>$this->repository->rows("SELECT CASE
                    WHEN TIMESTAMPDIFF(DAY,r.fecha_utc,?)<7 THEN '0–6 días'
                    WHEN TIMESTAMPDIFF(DAY,r.fecha_utc,?)<30 THEN '7–29 días'
                    WHEN TIMESTAMPDIFF(DAY,r.fecha_utc,?)<90 THEN '30–89 días' ELSE '90 días o más' END label,
                    COUNT(*) total $from AND r.estado IN ('abierta','en_atencion','correccion','validacion')
                    AND r.fecha_utc<=? GROUP BY label ORDER BY label",
                    [$cutoff,$cutoff,$cutoff,...$args,$cutoff]),
                'closed_months'=>self::months($series->monthlyForSource("FROM ($closure) q WHERE 1=1 $where",$closureArgs,null,'q.instant',null,null))
            ];
        }
        $months = array_reverse($series->monthlyForSource($from,$args,"r.$date",'r.fecha_utc',null,null));
        return ['totals'=>$totals,...$caseSeries,
            'groups'=>$this->repository->rows("SELECT $catalog label,COUNT(*) total $from GROUP BY $catalog ORDER BY total DESC,label LIMIT 100",$args),
            'types'=>$this->entity === 'incidencias' ? $this->repository->rows(
                "SELECT t.tipo label,COUNT(*) total $from GROUP BY t.tipo ORDER BY total DESC,label",$args) : [],
            'months'=>self::months(array_slice($months,0,120)),
            'times'=>$interaction ? null : $this->times($from,$args,$cutoff)];
    }

    private static function months(array $rows): array
    {
        return array_map(static fn(array $row): array => ['month'=>$row['label'],'total'=>$row['value']],$rows);
    }

    public function openCases(int $process): array
    {
        Catalog::choice($this->entity,['peticiones','incidencias']);
        [$from,$args] = (new RecordQuery($this->repository,$this->entity))->criteria(['state'=>'open'],$process);
        $totals = $this->totals($from,$args,$process);
        return ['total'=>$totals['records'],'attention'=>$totals['en_atencion'],'priority_count'=>$totals['priority_count']];
    }

    private function times(string $from, array $args,string $cutoff): array
    {
        $durations = "WITH records AS (SELECT r.id,r.organizacion,r.proceso,r.fecha_utc,r.estado $from),
            events AS (SELECT r.id,r.fecha_utc,r.estado,
                MIN(CASE WHEN h.accion='comentar' OR h.estado_resultante='en_atencion' THEN h.fecha_utc END) attention,
                MIN(CASE WHEN h.asignacion=1 THEN h.fecha_utc END) assignment,
                MIN(CASE WHEN h.estado_resultante='cerrada' AND h.accion IN ('solicitar_cierre','validacion') THEN h.fecha_utc END) closed
                FROM records r LEFT JOIN operaciones_historial h FORCE INDEX (ix_historial_instante_registro)
                ON h.entidad=? AND h.registro=r.id
                AND h.organizacion=r.organizacion AND h.proceso=r.proceso
                AND h.fecha_utc BETWEEN r.fecha_utc AND ?
                GROUP BY r.id,r.fecha_utc,r.estado),
            durations AS (SELECT TIMESTAMPDIFF(SECOND,fecha_utc,attention) attention,
                TIMESTAMPDIFF(SECOND,fecha_utc,assignment) assignment,
                CASE WHEN estado='cerrada' THEN TIMESTAMPDIFF(SECOND,fecha_utc,closed) END resolution,
                CASE WHEN estado IN ('abierta','en_atencion','correccion','validacion') AND fecha_utc<=?
                    THEN TIMESTAMPDIFF(SECOND,fecha_utc,?) END age
                FROM events),
            metrics AS (SELECT 'attention' metric UNION ALL SELECT 'assignment' UNION ALL SELECT 'resolution' UNION ALL SELECT 'age'),
            observations AS (
                SELECT metric,CASE metric WHEN 'attention' THEN attention WHEN 'assignment' THEN assignment
                    WHEN 'resolution' THEN resolution ELSE age END duration
                FROM durations CROSS JOIN metrics
            ), ranked AS (SELECT metric,duration,ROW_NUMBER() OVER (PARTITION BY metric ORDER BY duration) position,
                COUNT(*) OVER (PARTITION BY metric) population FROM observations WHERE duration IS NOT NULL)
            SELECT metric,COUNT(*) samples,AVG(duration) average,
                AVG(CASE WHEN position IN (FLOOR((population+1)/2),FLOOR((population+2)/2)) THEN duration END) median
            FROM ranked GROUP BY metric";
        // Una sola agregación de historial alimenta las cuatro métricas.
        $stats = array_column($this->repository->rows($durations,
            [...$args,$this->entity,$cutoff,$cutoff,$cutoff]),null,'metric');
        $result = [];
        foreach (['attention','assignment','resolution','close','age'] as $metric) {
            $samples = $stats[$metric === 'close' ? 'resolution' : $metric] ?? [];
            $result[$metric.'_count'] = $samples['samples'] ?? 0;
            $result[$metric.'_avg'] = $samples['average'] ?? null;
        }
        foreach (['attention','assignment','resolution','age'] as $metric) {
            $result[$metric.'_median'] = $stats[$metric]['median'] ?? null;
        }
        return $result;
    }
}
