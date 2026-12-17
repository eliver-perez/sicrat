<?php

declare(strict_types=1);

namespace App\Services\Operations;

use App\Repositories\OperationsRepository;
use App\Services\Common\Values;

final class RecordMap
{
    private const MAX_POINTS = 600;
    private Context $context;

    public function __construct(private OperationsRepository $repository, private string $entity)
    {
        Catalog::choice($entity,RecordQuery::ENTITIES);
        $this->context = new Context($repository);
    }

    public function map(array $filters): array
    {
        $process = $this->context->process();
        $query = new RecordQuery($this->repository,$this->entity);
        [$from,$args] = $query->criteria($filters,$process);
        $totals = (new RecordIndicators($this->repository,$this->entity))->totals($from,$args,$process);
        $from .= " AND s.verificacion_ubicacion<>'requiere_revision'";
        if (empty($filters['include_cancelled']) && ($filters['state'] ?? '') !== 'cancelada') {
            $from .= " AND r.estado<>'cancelada'";
        }
        if (isset($filters['south'],$filters['west'],$filters['north'],$filters['east'])) {
            $bounds = [];
            foreach (['south'=>90,'north'=>90,'west'=>180,'east'=>180] as $key=>$limit) {
                $value = $filters[$key];
                if (!is_numeric($value) || !is_finite((float)$value) || abs((float)$value) > $limit) {
                    throw new \InvalidArgumentException('Área visible inválida.');
                }
                $bounds[$key] = (float)$value;
            }
            if ($bounds['south'] > $bounds['north']) throw new \InvalidArgumentException('Área visible inválida.');
            $longitude = $bounds['west'] <= $bounds['east'] ? 's.longitud BETWEEN ? AND ?' : '(s.longitud>=? OR s.longitud<=?)';
            $from .= " AND s.latitud BETWEEN ? AND ? AND $longitude";
            array_push($args,...array_values($bounds));
        }
        $interaction = $this->entity === 'interacciones';
        $public = $interaction ? 'NULL folio,t.tipo category,NULL priority' : 'r.folio,COALESCE(c.nombre,r.categoria) category,pr.prioridad priority';
        $date = Catalog::entity($this->entity)['date'];
        $points = $this->repository->rows("SELECT r.uuid,$public,r.estado,r.$date fecha,r.fecha_utc,
            s.latitud latitude,s.longitud longitude,s.precision_ubicacion precision_label,s.precision_metros accuracy,
            s.verificacion_ubicacion verification,s.atribucion_ubicacion attribution $from ORDER BY r.id DESC LIMIT ".(self::MAX_POINTS+1),$args);
        $limited = count($points) > self::MAX_POINTS;
        if ($limited) array_pop($points);
        foreach ($points as &$point) {
            $point['uuid'] = Values::uuidText($point['uuid']);
            $point['fecha'] = OperationalTime::local($point['fecha_utc'],$point['fecha']);
            $point['fecha_utc'] = OperationalTime::iso($point['fecha_utc']);
            $point['attribution'] = json_decode($point['attribution'] ?? '[]',true);
        }
        return ['points'=>$points,'limited'=>$limited,'totals'=>$totals,
            'coverage'=>empty($filters['coverage']) ? [] : $this->coverage($process),
            'provenance'=>empty($filters['coverage']) || $interaction ? [] : $this->coverage($process,true),
            'threshold'=>SurveyResults::MINIMUM];
    }

    public function coverage(int $process, bool $provenance = false): array
    {
        $entity = $this->entity;
        $permission = $entity.'.ver';
        $context = $this->context->require($entity,$process,$permission);
        if (!$this->context->broad($context,$permission)) return [];
        // Cobertura de sedes públicas de la elección completa. El filtro de personas no modifica esta cohorte.
        [$from,$args] = (new RecordQuery($this->repository,$entity))->criteria([],$process);
        $population = $entity === 'interacciones' ? 'COUNT(DISTINCT r.persona)' : 'COUNT(*)';
        if ($provenance && $entity === 'interacciones') return [];
        $area = 's.municipio_publico';
        $valid = "s.verificacion_ubicacion='verificada' AND s.municipio_publico IS NOT NULL";
        if ($provenance) {
            $area = "(SELECT CONCAT_WS(', ',m.municipio,e.estado) FROM municipios m
                JOIN estados e ON e.id=m.estado WHERE m.id=r.municipio_procedencia)";
            $valid = 'r.municipio_procedencia IS NOT NULL';
        }
        $groups = $this->repository->rows("SELECT $area name,COUNT(*) total $from AND $valid AND r.estado<>'cancelada'
            GROUP BY name HAVING $population>=? ORDER BY name LIMIT 200",[...$args,SurveyResults::MINIMUM]);
        return array_map(static function(array $group): array {
            $min = intdiv((int)$group['total'],SurveyResults::MINIMUM)*SurveyResults::MINIMUM;
            return ['name'=>$group['name'],'minimum'=>$min,'maximum'=>$min+SurveyResults::MINIMUM-1];
        },$groups);
    }
}
