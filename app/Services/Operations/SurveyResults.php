<?php

declare(strict_types=1);

namespace App\Services\Operations;

use App\Core\HttpError;
use App\Services\Common\Values;

final class SurveyResults extends BaseService
{
    public const MINIMUM = 10;
    protected function entity(): string { return 'encuestas'; }

    private function broad(array $row,string $permission): bool
    {
        $context = $this->context->require('encuestas',(int) $row['proceso'],$permission);
        return $this->context->broad($context,$permission);
    }

    public function read(string $uuid,array $filters,?string $exportPermission): array
    {
        $row = $this->context->record('encuestas',$uuid,'encuestas.ver_resultados');
        if ($exportPermission !== null) $this->context->record('encuestas',$uuid,$exportPermission);
        $from = empty($filters['from']) ? null : Values::date($filters['from']);
        $to = empty($filters['to']) ? null : Values::date($filters['to']);
        if ($from && $to && $from > $to) throw new \InvalidArgumentException('Periodo inválido.');
        $allowed = $this->broad($row,'encuestas.ver_resultados')
            && ($exportPermission === null || $this->broad($row,$exportPermission));
        if (!$allowed && $exportPermission !== null) throw new HttpError('La exportación de resultados requiere alcance de elección.',403);
        $release = $allowed ? $this->repository->one("SELECT datos FROM operaciones_publicaciones
            WHERE entidad='encuestas' AND registro=? AND clase='resultados'",[$row['id']]) : null;
        $periods = $release ? json_decode($release['datos'],true,512,JSON_THROW_ON_ERROR) : [];
        $periods = array_values(array_filter($periods,static fn($month)=>($from === null || $month['from'] >= $from)
            && ($to === null || $month['to'] <= $to)));
        $publication = $release ? $this->repository->one("SELECT fecha,fecha_utc FROM operaciones_historial
            WHERE entidad='encuestas' AND registro=? AND accion='publicar_resultados' ORDER BY id LIMIT 1",[$row['id']]) : null;
        $publishedAt = $publication['fecha_utc'] ?? null;
        return ['survey'=>$row['encuesta'],'version'=>(int) $row['numero_version'],'released'=>$release !== null,
            'published_at'=>OperationalTime::local($publishedAt,$publication['fecha'] ?? null),
            'published_at_utc'=>OperationalTime::iso($publishedAt),
            'threshold'=>self::MINIMUM,'responses'=>array_sum(array_column($periods,'responses')),
            'periods'=>$periods,'signature'=>hash('sha256',Values::json([$uuid,$allowed,$release !== null,$periods]))];
    }

    public function publish(array $row): bool
    {
        if (!$this->broad($row,'encuestas.ver_resultados') || !$this->broad($row,'encuestas.administrar')) {
            throw new HttpError('Publicar resultados requiere alcance de elección.',403);
        }
        if ($this->repository->one("SELECT registro FROM operaciones_publicaciones
            WHERE entidad='encuestas' AND registro=? AND clase='resultados'",[$row['id']])) return false;
        $questions = array_column((new SurveyService($this->repository))->definition($row),null,'id');
        $periods = [];
        foreach ($this->captures($row,$questions) as [$period,$person,$answers]) {
            $month = &$periods[$period];
            $month['count'] = ($month['count'] ?? 0) + 1;
            self::remember($month['subjects'],$person);
            foreach ($questions as $questionId => $question) {
                $stats = &$month['questions'][$questionId];
                $labels = $this->labels($question,$answers[$questionId] ?? []);
                if (!$labels) {
                    self::remember($stats['missing'],$person);
                    unset($stats);
                    continue;
                }
                $stats['count'] = ($stats['count'] ?? 0) + 1;
                self::remember($stats['subjects'],$person);
                foreach ($labels as $label) {
                    $cell = &$stats['values'][$label];
                    $cell['count'] = ($cell['count'] ?? 0) + 1;
                    self::remember($cell['subjects'],$person);
                    unset($cell);
                }
                unset($stats);
            }
            unset($month);
        }

        $published = [];
        ksort($periods);
        foreach ($periods as $key => $month) {
            if (count($month['subjects']) < self::MINIMUM) continue;
            $start = new \DateTimeImmutable($key.'-01');
            $release = ['from'=>$start->format('Y-m-d'),'to'=>$start->modify('last day of this month')->format('Y-m-d'),
                'responses'=>$month['count'],'questions'=>[]];
            foreach ($questions as $id => $question) {
                $stats = $month['questions'][$id] ?? [];
                $valid = $stats['count'] ?? 0;
                $missing = $month['count'] - $valid;
                $safeCounts = ($valid === 0 || count($stats['subjects']) >= self::MINIMUM)
                    && ($missing === 0 || count($stats['missing'] ?? []) >= self::MINIMUM);
                // Ocultar la distribución completa si tiene una celda pequeña también protege el complemento.
                $cells = $stats['values'] ?? [];
                $safeValues = $safeCounts && !array_filter($cells,static fn($cell)=>count($cell['subjects']) < self::MINIMUM);
                $values = [];
                if ($safeValues) {
                    ksort($cells,SORT_NATURAL);
                    foreach ($cells as $label => $cell) {
                        if ($label === '') continue; // Texto libre: contar valores válidos sin publicar su contenido.
                        $values[] = ['label'=>(string) $label,'count'=>$cell['count'],'percent'=>round(100*$cell['count']/$valid,2)];
                    }
                }
                $modal = [];
                if ($question['type'] === 'NUMERO' && $values) {
                    $frequency = max(array_column($values,'count'));
                    $modal = array_column(array_filter($values,static fn($cell)=>$cell['count'] === $frequency),'label');
                }
                $release['questions'][] = ['title'=>$question['title'],'type'=>$question['type'],
                    'answered'=>$safeCounts ? $valid : null,'omitted'=>$safeCounts ? $missing : null,
                    'values'=>$values,'reserved'=>!$safeValues,'modal_intervals'=>$modal];
            }
            $published[] = $release;
        }
        if (!$published) throw new HttpError('Se requieren al menos diez capturas de personas distintas o diez envíos anónimos en un mismo mes.',422);
        $this->repository->insert("INSERT INTO operaciones_publicaciones (entidad,registro,clase,datos)
            VALUES ('encuestas',?,'resultados',?)",[$row['id'],Values::json($published)]);
        return true;
    }

    private function captures(array $row,array $questions): iterable
    {
        if ($row['privacidad'] === 'anonima') {
            $keys = array_column($questions,'id','key');
            $after = '';
            do {
                $page = $this->repository->rows('SELECT HEX(comprobante) comprobante,mes,respuestas FROM encuestas_envios_anonimos
                    WHERE encuesta=? AND comprobante>UNHEX(?) ORDER BY comprobante LIMIT 250',[$row['id'],$after]);
                foreach ($page as $capture) {
                    $after = $capture['comprobante'];
                    $answers = [];
                    foreach (json_decode($capture['respuestas'],true,512,JSON_THROW_ON_ERROR) as $key=>$value) {
                        if (isset($keys[$key])) $answers[$keys[$key]] = [$value];
                    }
                    yield [substr($capture['mes'],0,7),$after,$answers];
                }
            } while (count($page) === 250);
            return;
        }
        $zone = isset($row['zona_vigencia']) ? new \DateTimeZone($row['zona_vigencia']) : null;
        $last = 0;
        do {
            // El límite se aplica a capturas. El lote de respuestas y opciones se lee en una consulta.
            $applications = $this->repository->rows("SELECT a.id,p.id persona,a.envio_utc,
                COALESCE(a.enviada_en,a.f_aplicacion) fecha_envio
                FROM encuestas_aplicaciones a JOIN personas_procesos pp ON pp.id=a.persona_proceso AND pp.proceso=?
                JOIN personas p ON p.id=COALESCE(a.persona_encuestada,pp.persona) AND p.organizacion=?
                WHERE a.encuesta=? AND a.estado='enviada' AND a.id>? ORDER BY a.id LIMIT 250",
                [$row['proceso'],$row['organizacion'],$row['id'],$last]);
            if (!$applications) break;
            $last = (int) $applications[array_key_last($applications)]['id'];
            $ids = array_column($applications,'id');
            $parameters = implode(',',array_fill(0,count($ids),'?'));
            $answers = [];
            foreach ($this->repository->rows("SELECT a.aplicacion,a.pregunta,a.respuesta,
                COALESCE(o.valor,CAST(o.id AS CHAR)) opcion FROM encuestas_respuestas a
                LEFT JOIN encuestas_opciones o ON o.id=a.opcion AND o.pregunta=a.pregunta
                WHERE a.aplicacion IN ($parameters) ORDER BY a.aplicacion,a.id",$ids) as $answer) {
                if (!isset($questions[$answer['pregunta']])) continue;
                $raw = $answer['respuesta'];
                $answers[$answer['aplicacion']][$answer['pregunta']][] = $answer['opcion']
                    ?? ($raw !== null && json_validate($raw) ? json_decode($raw,true) : $raw);
            }
            foreach ($applications as $application) {
                $month = $zone !== null && $application['envio_utc'] !== null
                    ? OperationalTime::localIn($application['envio_utc'],$zone,'Y-m')
                    : substr($application['fecha_envio'],0,7);
                yield [$month,$application['persona'],$answers[$application['id']] ?? []];
            }
        } while (count($applications) === 250);
    }

    private static function remember(?array &$subjects,int|string $person): void
    {
        $subjects ??= [];
        if (count($subjects) < self::MINIMUM) $subjects[$person] = true;
    }

    private function labels(array $question,array $values): array
    {
        if (!$values) return [];
        $labels = [];
        $options = array_column($question['options'],'label','value');
        $multiple = $question['type'] === 'SELECCION_MULTIPLE';
        foreach ($multiple ? $values : [end($values)] as $answer) {
            foreach ($multiple && is_array($answer) ? $answer : [$answer] as $value) {
                if (!is_scalar($value) || $value === '') continue;
                $label = match ($question['type']) {
                    'TEXTO','TEXTO_LARGO' => is_string($value) && trim($value) !== '' ? '' : null,
                    'SI_NO' => match (strtolower(is_bool($value) ? (string) (int) $value : (string) $value)) {
                        '1','sí','si','true' => 'Sí', '0','no','false' => 'No', default => null,
                    },
                    'SELECCION_UNICA','SELECCION_MULTIPLE' => $options[(string) $value] ?? null,
                    'FECHA' => is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}$/D',$value)
                        && checkdate((int) substr($value,5,2),(int) substr($value,8,2),(int) substr($value,0,4)) ? substr($value,0,7) : null,
                    'ESCALA','NUMERO' => $this->numericLabel($question,$value),
                    default => null,
                };
                if ($label !== null) $labels[] = $label;
            }
        }
        return array_values(array_unique($labels));
    }

    private function numericLabel(array $question,mixed $value): ?string
    {
        if (is_bool($value) || !is_numeric($value) || !is_finite((float) $value)) return null;
        $minimum = $question['config']['min'] ?? ($question['type'] === 'ESCALA' ? 1 : -1000000000);
        $maximum = $question['config']['max'] ?? ($question['type'] === 'ESCALA' ? 5 : 1000000000);
        $value = (float) $value;
        if ($value < $minimum || $value > $maximum) return null;
        if ($question['type'] === 'ESCALA') return floor($value) === $value ? (string) (int) $value : null;
        if ($value == 0) return '0';
        $lower = abs($value) < .001 ? 0 : 10 ** floor(log10(abs($value)));
        $upper = $lower === 0 ? .001 : $lower*10;
        return $value < 0 ? "Más de -$upper a -$lower" : "$lower a menos de $upper";
    }
}
