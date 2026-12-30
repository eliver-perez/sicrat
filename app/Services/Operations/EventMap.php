<?php

declare(strict_types=1);

namespace App\Services\Operations;

use App\Repositories\ScopeRepository;
use App\Services\Common\Values;

final class EventMap extends BaseService
{
    private const THRESHOLD = 10;

    protected function entity(): string { return 'eventos'; }

    public function publish(array $event): void
    {
        if ($this->repository->one('SELECT evento FROM eventos_cobertura WHERE evento=?',[$event['id']])) return;
        // Publicación estable por evento y municipio. Nunca se trasladan puntos de domicilios ni cortes por filtros.
        $groups = $this->repository->rows("SELECT m.municipio,e.estado,COUNT(*) total
            FROM eventos_participantes a JOIN personas_domicilios d ON d.persona=a.persona_directa AND d.principal=1
            LEFT JOIN colonias c ON d.colonia=c.id LEFT JOIN localidades l ON l.id=COALESCE(d.localidad,c.localidad)
            JOIN municipios m ON m.id=COALESCE(l.municipio,c.municipio,d.municipio) JOIN estados e ON e.id=m.estado
            WHERE a.evento=? AND a.estado='asistio' AND NOT EXISTS (
                SELECT 1 FROM personas_domicilios other WHERE other.persona=d.persona AND other.principal=1 AND other.id<>d.id)
            GROUP BY m.id,m.municipio,e.estado HAVING COUNT(*)>=?",[$event['id'],self::THRESHOLD]);
        $missing = $this->repository->one("SELECT COUNT(*) total FROM eventos_participantes a
            WHERE a.evento=? AND a.estado='asistio' AND NOT EXISTS (
                SELECT 1 FROM personas_domicilios d LEFT JOIN colonias c ON c.id=d.colonia
                WHERE d.persona=a.persona_directa AND d.principal=1 AND COALESCE(d.localidad,c.localidad,c.municipio,d.municipio) IS NOT NULL
                AND NOT EXISTS (SELECT 1 FROM personas_domicilios other WHERE other.persona=d.persona AND other.principal=1 AND other.id<>d.id))",[$event['id']]);
        if ((int)$missing['total'] >= self::THRESHOLD) $groups[] = ['municipio'=>'','estado'=>'','total'=>$missing['total']];
        $this->repository->insert('INSERT INTO eventos_cobertura (evento,datos) VALUES (?,?)',[$event['id'],Values::json(array_map(
            static fn(array $group)=>['name'=>$group['municipio'] === '' ? 'Sin territorio disponible' : $group['municipio'].', '.$group['estado'],'band'=>intdiv((int)$group['total'],self::THRESHOLD)*self::THRESHOLD],$groups))]);
    }

    private function selected(array $data): array
    {
        $events = new EventService($this->repository);
        $process = $this->context->process();
        [$scope,$args] = $events->criteria(['process'=>$process]);
        [$selection,$parameters] = Selection::predicate($data,'r.uuid',static fn(array $filters)=>$events->criteria([...$filters,'process'=>$process]));
        return [$process,"($scope) AND ($selection)",[...$args,...$parameters]];
    }

    public function choices(array $data): array
    {
        [, $where,$args] = $this->selected($data);
        $from = " FROM eventos r LEFT JOIN eventos_tipos t ON t.id=r.tipo_operativo WHERE $where";
        $page = $this->repository->page("SELECT r.uuid,r.evento titulo,r.fecha_inicio fecha,".EventService::stateSql()." estado $from ORDER BY r.id DESC",$args,$data);
        foreach ($page['rows'] as &$entry) $entry['uuid'] = Values::uuidText($entry['uuid']);
        return [...$page,'total'=>(int)$this->repository->one("SELECT COUNT(*) total $from",$args)['total']];
    }

    public function map(array $data): array
    {
        [$process,$where,$args] = $this->selected($data);
        $context = $this->context->require('eventos',$process,'eventos.ver');
        $broad = $this->context->broad($context,'eventos.ver');
        $from = " FROM eventos r LEFT JOIN eventos_tipos t ON t.id=r.tipo_operativo WHERE $where";
        $counts = $this->repository->one("SELECT COUNT(*) events,COALESCE(SUM(r.cantidad_asistentes),0) aggregate_count,
            SUM(r.latitud IS NOT NULL AND r.longitud IS NOT NULL) located $from",$args);
        $repository = $this->repository;
        [$visibility,$parameters] = (new ScopeRepository($repository->connection()))->predicate('eventos.ver',$process);
        if ($broad) { $visibility = '1=1'; $parameters = []; }
        else {
            $visibility = "($visibility) OR (p.id IS NULL AND selected.creado_por=?)";
            $parameters[] = $context['actor'];
        }
        $stats = $repository->one('SELECT COUNT(*) participations,COUNT(DISTINCT p.id) unique_people,
            COALESCE(SUM(a.estado=\'asistio\'),0) attended
            FROM '.EventParticipants::JOIN." JOIN (SELECT r.id,r.creado_por $from) selected ON selected.id=a.evento WHERE ($visibility)",
            [...$args,...$parameters]);
        $coverage = $broad ? $this->coverage($from,$args) : [];
        $points = $repository->rows("SELECT r.uuid,r.evento title,r.lugar place,r.latitud latitude,r.longitud longitude,
            r.atribucion_ubicacion attribution $from AND r.latitud IS NOT NULL AND r.longitud IS NOT NULL ORDER BY r.id LIMIT 3000",$args);
        foreach ($points as &$point) {
            $point['uuid'] = Values::uuidText($point['uuid']);
            $point['attribution'] = json_decode($point['attribution'] ?? '[]',true);
        }
        return ['points'=>$points,'coverage'=>$coverage,'threshold'=>self::THRESHOLD,
            'totals'=>array_map('intval',[...$counts,...$stats])];
    }

    public function publishedCoverage(int $process): array
    {
        $context = $this->context->require('eventos',$process,'eventos.ver');
        if (!$this->context->broad($context,'eventos.ver')) return [];
        [$where,$args] = (new EventService($this->repository))->criteria(['process'=>$process]);
        return $this->coverage("FROM eventos r WHERE $where",$args);
    }

    private function coverage(string $from,array $args): array
    {
        $coverage = [];
        foreach ($this->repository->rows("SELECT c.datos FROM eventos_cobertura c
            JOIN (SELECT r.id $from AND r.estado='finalizado') s ON s.id=c.evento",$args) as $row) {
            foreach (json_decode($row['datos'],true,512,JSON_THROW_ON_ERROR) as $group) {
                $name = $group['name'];
                $coverage[$name] ??= ['name'=>$name,'minimum'=>0,'maximum'=>0];
                $coverage[$name]['minimum'] += $group['band'];
                $coverage[$name]['maximum'] += $group['band'] + self::THRESHOLD - 1;
            }
        }
        ksort($coverage,SORT_NATURAL|SORT_FLAG_CASE);
        return array_values($coverage);
    }
}
