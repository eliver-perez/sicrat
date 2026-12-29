<?php

declare(strict_types=1);

namespace App\Services\Statistics;

use App\Repositories\{CommonRepository,OperationsRepository,ScopeRepository};
use App\Services\Common\Values;
use App\Services\Operations\{ActivitySeries,Catalog,Context,EventParticipants,EventService,GoalService,RecordIndicators,RecordQuery,SurveyResults,TaskService};

final class Operational
{
    private OperationsRepository $operations;
    private Context $context;
    private ActivitySeries $activity;

    public function __construct(private CommonRepository $repository,private Access $access,private string $asOfUtc)
    {
        $this->operations = new OperationsRepository($repository->connection());
        $this->context = new Context($this->operations);
        $this->activity = new ActivitySeries($this->operations);
    }

    public function activity(string $entity,Period $period,?Period $previous,Report $report,array $filters=[]): void
    {
        $label = ActivitySeries::LABELS[$entity];
        $rows = $this->activity->monthly($entity,$this->access->process,$period->from,$period->to,$filters);
        $prior = $previous ? array_sum(array_column(
            $this->activity->monthly($entity,$this->access->process,$previous->from,$previous->to,$filters),'value')) : null;
        $report->metric($entity.'_activity',$label,array_sum(array_column($rows,'value')),'registros','periodo',$prior);
        $report->chart($label.' por mes',$rows,'line');
    }

    public function events(Period $period,?Period $previous,array $filters,Report $report): void
    {
        $process = $this->access->process;
        $type = empty($filters['type']) ? [] : ['type'=>$filters['type']];
        $service = new EventService($this->repository);
        $types = $this->repository->rows('SELECT uuid,nombre FROM eventos_tipos WHERE organizacion=? AND proceso=? ORDER BY nombre',
            [$this->access->organization,$process]);
        $report->option('type','Tipo de evento',array_column(array_map(static fn($row)=>[
            'id'=>Values::uuidText($row['uuid']),'name'=>$row['nombre']],$types),'name','id'));
        [$where,$args] = $service->criteria($type);
        $from = "FROM eventos r LEFT JOIN eventos_tipos t ON t.id=r.tipo_operativo WHERE $where";
        $state = EventService::stateSql();
        $totals = $this->repository->one("SELECT COALESCE(SUM(($state)='pendiente_cierre'),0) pending,
            COALESCE(SUM(($state)='programado'),0) scheduled,
            COALESCE(SUM(r.estado='cancelado'),0) cancelled $from",$args);
        $report->metric('events_pending','Eventos pendientes de cierre',(int)$totals['pending'],'eventos','actual');
        $report->metric('events_scheduled','Eventos programados',(int)$totals['scheduled'],'eventos','actual');
        $report->metric('events_cancelled','Eventos cancelados',(int)$totals['cancelled'],'eventos','actual');
        $report->chart('Distribución actual por tipo',$this->repository->rows("SELECT COALESCE(t.nombre,'Histórico') label,
            COUNT(*) value $from GROUP BY label ORDER BY value DESC,label",$args),'horizontal','eventos');
        $this->activity('eventos',$period,$previous,$report,$type);

        $created = [...$args,$process];
        $source = "FROM (SELECT r.id $from) selected JOIN operaciones_historial h ON h.id=(
                SELECT MIN(first_entry.id) FROM operaciones_historial first_entry
                WHERE first_entry.entidad='eventos' AND first_entry.registro=selected.id AND first_entry.accion='crear'
            ) WHERE h.proceso=?";
        $rows = $this->activity->monthlyForSource($source,$created,'h.fecha','h.fecha_utc',$period->from,$period->to);
        $report->metric('events_created','Eventos creados con historial verificable',array_sum(array_column($rows,'value')),'eventos');
        $report->chart('Eventos creados por mes',$rows,'line','eventos');

        [$where,$args] = $service->criteria([...$type,...$period->filters()]);
        $eventRows = "FROM eventos r LEFT JOIN eventos_tipos t ON t.id=r.tipo_operativo WHERE $where
            AND r.estado='finalizado'";
        [$visible,$visArgs] = (new ScopeRepository($this->repository->connection()))->predicate('eventos.ver',$process);
        if ($this->access->broad('eventos.ver')) {
            $visible = '1=1';
            $visArgs = [];
        } else {
            $visible = "($visible) OR (p.id IS NULL AND selected.creado_por=?)";
            $visArgs[] = $this->access->actor;
        }
        $participants = $this->repository->one("SELECT COUNT(*) participations,COALESCE(SUM(a.estado='asistio'),0) attended,
            COUNT(DISTINCT CASE WHEN a.estado='asistio' THEN p.id END) unique_people FROM ".EventParticipants::JOIN."
            JOIN (SELECT r.id,r.creado_por $eventRows AND r.control_participantes='individual') selected ON selected.id=a.evento
            WHERE a.estado<>'cancelo' AND ($visible)",[...$args,...$visArgs]);
        $aggregated = $this->repository->one("SELECT SUM(r.cantidad_asistentes) total $eventRows AND r.control_participantes='agregado'",$args)['total'];
        $report->metric('eligible_attendance','Participaciones individuales válidas',(int)$participants['participations'],'participaciones');
        $report->metric('attended','Asistencias individuales',(int)$participants['attended'],'asistencias');
        $report->metric('unique_attendance','Personas internas distintas con asistencia',$this->access->broad('eventos.ver') ? (int)$participants['unique_people'] : null,'personas');
        $report->metric('attendance_rate','Tasa de asistencia',self::ratio($participants['attended'],$participants['participations']),'%');
        $report->metric('aggregate_attendance','Conteo agregado informado',$aggregated===null ? null : (int)$aggregated,'asistencias');
        $report->notes[] = 'La participación corresponde a eventos finalizados programados dentro del periodo. Excluye las participaciones canceladas. El conteo agregado se presenta por separado.';
    }

    public function tasks(Period $period,?Period $previous,array $filters,Report $report): void
    {
        $state = $filters['state'] ?? '';
        $mode = $filters['mode'] ?? '';
        $labels = ['pendiente'=>'Pendientes','en_proceso'=>'En proceso','correccion'=>'En corrección',
            'validacion'=>'Pendientes de validación','completada'=>'Completadas','cancelada'=>'Canceladas'];
        $report->option('state','Estado actual',$labels);
        $report->option('mode','Modalidad',['individual'=>'Individual','colaborativa'=>'Colaborativa']);
        [$where,$args] = $this->context->predicate('tareas',$this->access->process,'tareas.ver');
        if ($mode!=='') {
            $where .= ' AND r.modalidad=?';
            $args[] = Catalog::choice($mode,['individual','colaborativa']);
        }
        if ($state!=='') {
            $where .= ' AND r.estado=?';
            $args[] = Catalog::choice($state,array_keys($labels));
        }
        $from = "FROM tareas r WHERE $where";
        $states = array_column($this->repository->rows("SELECT r.estado,COUNT(*) total $from GROUP BY r.estado",$args),'total','estado');
        $counts=[];
        foreach ($labels as $key=>$label) {
            $count = (int)($states[$key] ?? 0);
            $report->metric('task_'.$key,'Tareas '.$label,$count,'tareas','actual');
            $counts[]=['label'=>$label,'value'=>$count];
        }
        $report->chart('Distribución por estado actual',$counts,'horizontal','tareas');
        $report->chart('Distribución por modalidad',$this->repository->rows("SELECT
            CASE r.modalidad WHEN 'colaborativa' THEN 'Colaborativa' ELSE 'Individual' END label,
            COUNT(*) value $from GROUP BY label ORDER BY label",$args),'donut','tareas');
        $pending = (new TaskService($this->repository))->pendingTotals($this->access->process,$mode ?: null,$state ?: null,$this->asOfUtc);
        $report->metric('tasks_overdue','Tareas vencidas',(int)$pending['overdue'],'tareas','actual');
        $report->metric('task_fulfilment','Cumplimiento de tareas',self::ratio($states['completada'] ?? 0,array_sum($states)-($states['cancelada'] ?? 0)),'%','actual');
        if ($state==='') $this->activity('tareas',$period,$previous,$report,$mode==='' ? [] : ['mode'=>$mode]);
        $created = $this->activity->monthlyForSource($from,$args,'r.f_registro','r.registro_utc',$period->from,$period->to);
        $report->metric('tasks_created','Tareas creadas',array_sum(array_column($created,'value')),'tareas');
        $report->chart('Tareas creadas por mes',$created,'line','tareas');
        $report->notes[] = 'Cumplimiento corresponde a completadas entre tareas vigentes, con las canceladas excluidas. Vencimiento es una condición independiente.';
    }

    public function goals(Period $period,array $filters,Report $report): void
    {
        $mode = empty($filters['mode']) ? null : $filters['mode'];
        $modes = ['individual'=>'Individual','equipo'=>'Equipo','general'=>'General'];
        $report->option('mode','Modalidad',$modes);
        $service = new GoalService($this->repository);
        $metrics = $service->activeSummary($this->access->process,null,$mode);
        foreach (['total'=>'Metas activas','reached'=>'Metas activas que alcanzaron su objetivo','exceeded'=>'Metas activas que superaron su objetivo','unknown'=>'Metas activas sin fuente consultable'] as $key=>$name) {
            $report->metric('goals_'.$key,$name,$metrics[$key],'metas','actual');
        }
        $report->metric('goals_average','Cumplimiento promedio de metas activas',$metrics['percent_count']
            ? round($metrics['percent_total']/$metrics['percent_count'],1) : null,'%','actual');
        [$where,$args] = $this->context->predicate('metas',$this->access->process,'metas.ver');
        if ($mode !== null) {
            $where .= ' AND r.modalidad=?';
            $args[] = Catalog::choice($mode,array_keys($modes));
        }
        $totals = $this->repository->one("SELECT COALESCE(SUM(r.estado='finalizada'),0) finished,
            COALESCE(SUM(r.estado='cancelada'),0) cancelled FROM metas r WHERE $where",$args);
        $report->metric('goals_finished','Metas formalmente finalizadas',(int)$totals['finished'],'metas','actual');
        $report->metric('goals_cancelled','Metas canceladas',(int)$totals['cancelled'],'metas','actual');
        $rows = $this->repository->rows("SELECT r.modalidad label,COUNT(*) value FROM metas r WHERE $where GROUP BY label ORDER BY label",$args);
        foreach ($rows as &$row) $row['label'] = $modes[$row['label']] ?? $row['label'];
        unset($row);
        $report->chart('Distribución por modalidad',$rows,'donut','metas');
        $source = "FROM metas r JOIN operaciones_historial h ON h.id=(SELECT MIN(transition.id) FROM operaciones_historial transition
                WHERE transition.entidad='metas' AND transition.registro=r.id AND transition.accion='finalizar_meta')
            WHERE $where";
        $report->chart('Cierres formales registrados',$this->activity->monthlyForSource(
            $source,$args,'h.fecha','h.fecha_utc',$period->from,$period->to),'line','metas');
        $report->notes[] = 'El promedio simple utiliza porcentajes de metas activas con avance consultable y objetivo positivo. No suma unidades. El cierre requiere una transición formal. No hay serie histórica del avance calculado.';
    }

    public function records(string $entity,Period $period,?Period $previous,array $filters,Report $report): void
    {
        $process = $this->access->process;
        $interaction = $entity==='interacciones';
        $indicators = new RecordIndicators($this->operations,$entity,$this->asOfUtc);
        $allowed = $interaction ? [] : array_intersect_key($filters,array_flip(['category','priority']));
        $set = $indicators->report([...$allowed,...$period->filters()],$process,true);
        $numbers = $set['totals'];
        $prior = null;
        if ($previous) {
            [$from,$args] = (new RecordQuery($this->operations,$entity))->criteria([...$allowed,...$previous->filters()],$process);
            $prior = $indicators->totals($from,$args,$process)['records'];
        }
        $report->metric($entity.'_records',$interaction ? 'Interacciones realizadas' : ActivitySeries::LABELS[$entity],
            $numbers['records'],'registros','periodo',$prior);
        $report->chart($interaction ? 'Distribución por tipo' : 'Distribución por categoría',self::points($set['groups']),'horizontal');
        $report->chart($interaction ? 'Interacciones por fecha de actividad' : 'Altas por mes',self::points($set['months'],'month'),'line');
        if ($interaction) {
            $report->metric('interaction_location','Con ubicación guardada',$numbers['located']);
            $report->metric('interaction_evidence','Con evidencias autorizadas',$numbers['evidence']);
            $report->notes[] = 'La serie de esta sección utiliza la fecha de actividad. Panorama general usa la fecha de captura.';
            return;
        }
        $query = new RecordQuery($this->operations,$entity);
        $choices = $query->choices($process,'ver');
        $report->option('priority','Prioridad',array_column($choices['priorities'],'nombre','id'));
        $categories = $this->repository->rows("SELECT uuid,nombre FROM casos_categorias WHERE tipo=? AND organizacion=?
            AND (proceso IS NULL OR proceso=?) ORDER BY nombre",[$entity,$this->access->organization,$process]);
        $report->option('category','Categoría',array_column(array_map(static fn($row)=>[
            'id'=>Values::uuidText($row['uuid']),'name'=>$row['nombre']],$categories),'name','id'));
        $states=[];
        foreach (RecordQuery::LABELS as $state=>$label) {
            if (!isset($numbers[$state])) continue;
            $report->metric($entity.'_'.$state,$label,$numbers[$state],'casos','cohorte');
            $states[]=['label'=>$label,'value'=>$numbers[$state]];
        }
        $report->metric($entity.'_open','Casos abiertos',array_sum(array_intersect_key($numbers,array_flip(RecordQuery::OPEN))),'casos','cohorte');
        $report->metric($entity.'_unassigned','Sin responsable',$numbers['unassigned'],'casos','cohorte');
        $report->metric($entity.'_resolution','Tasa de resolución',$numbers['resolution_percent'],'%','cohorte');
        $report->chart('Estado actual de los casos del periodo',$states,'horizontal','casos');
        $report->chart('Distribución por prioridad',self::points($set['priority']),'horizontal','casos');
        $report->chart('Distribución por tipo',self::points($set['types']),'horizontal','casos');
        $report->chart('Cierres con fecha canónica',self::points($set['closed_months'],'month'),'line','casos');
        $report->chart('Antigüedad de casos abiertos',self::points($set['age_groups']),'horizontal','casos');
        $received = array_column($set['months'],'total','month');
        $closed = array_column($set['closed_months'],'total','month');
        $months = array_unique([...array_keys($received),...array_keys($closed)]);
        sort($months);
        $report->table('Recibidos y cerrados por mes',['Mes','Recibidos','Cerrados con fecha canónica'],
            array_map(static fn($month)=>[$month,(int)($received[$month] ?? 0),(int)($closed[$month] ?? 0)],$months));
        $times = $set['times'];
        $rows = [];
        foreach (['attention'=>'Primera atención','assignment'=>'Primera asignación','resolution'=>'Resolución y cierre','age'=>'Antigüedad de los abiertos'] as $key=>$label) {
            $population = match ($key) {
                'resolution'=>$numbers['cerrada'],
                'age'=>array_sum(array_intersect_key($numbers,array_flip(RecordQuery::OPEN))),
                default=>$numbers['records']
            };
            $valid = (int)$times[$key.'_count'];
            $rows[] = [$label,self::minutes($times[$key.'_avg']),self::minutes($times[$key.'_median']),$valid,$population-$valid];
        }
        $report->table('Tiempos de atención',['Métrica','Promedio (min)','Mediana (min)','Válidos','Sin dato válido'],$rows);
        $report->notes[] = 'Resolución y cierre comparten la misma transición. Las duraciones excluyen fechas históricas sin instante UTC verificable.';
    }

    private static function minutes(mixed $seconds): ?float
    {
        return $seconds===null ? null : round((float)$seconds/60,2);
    }

    public function surveys(Period $period,array $filters,Report $report): void
    {
        $process = $this->access->process;
        if ($this->access->source('encuestas')) {
            [$where,$args] = $this->context->predicate('encuestas',$process,'encuestas.ver');
            $scope = $args;
            $date = Catalog::instantPeriod($args,$period->filters(),'r.fecha_utc','r.fecha');
            $totals = $this->repository->one("SELECT COUNT(*) total FROM encuestas r WHERE ($where) AND r.id=r.serie $date",$args);
            $report->metric('surveys_created','Encuestas creadas en el periodo',(int)$totals['total'],'encuestas');
            $states = $this->repository->one("SELECT COUNT(*) versions,COUNT(DISTINCT CASE WHEN r.estado='publicada' THEN r.serie END) published,
                COUNT(DISTINCT CASE WHEN r.estado='archivada' THEN r.serie END) archived FROM encuestas r WHERE $where",$scope);
            foreach (['versions'=>'Versiones disponibles','published'=>'Encuestas publicadas','archived'=>'Encuestas archivadas'] as $key=>$label) {
                $report->metric('surveys_'.$key,$label,(int)$states[$key],'registros','actual');
            }
        }
        if ($this->access->source('encuestas','encuestas.aplicar')) {
            [$where,$args] = $this->context->predicate('encuestas',$process,'encuestas.aplicar');
            $drafts = $this->repository->one("SELECT COUNT(*) total FROM encuestas r JOIN encuestas_aplicaciones a ON a.encuesta=r.id
                WHERE ($where) AND r.privacidad='identificada' AND a.estado='borrador' AND a.capturado_por=?",
                [...$args,$this->access->actor]);
            $report->metric('survey_own_drafts','Mis borradores autorizados',(int)$drafts['total'],'borradores','actual');
        }
        if (!$this->access->source('encuestas','encuestas.ver_resultados') || !$this->access->broad('encuestas.ver_resultados')) {
            $report->notes[] = 'Las capturas y los resultados requieren una publicación y alcance de elección sobre resultados.';
            return;
        }
        [$where,$args] = $this->context->predicate('encuestas',$process,'encuestas.ver_resultados');
        $available = $this->repository->rows("SELECT r.uuid,r.encuesta,r.numero_version,r.objetivo FROM encuestas r
            JOIN operaciones_publicaciones pub ON pub.entidad='encuestas' AND pub.registro=r.id AND pub.clase='resultados'
            WHERE $where ORDER BY r.encuesta,r.numero_version",$args);
        $versions = [];
        foreach ($available as $row) $versions[Values::uuidText($row['uuid'])] = $row['encuesta'].' · Versión '.$row['numero_version'];
        $report->option('version','Encuesta y versión publicada',$versions);
        $version = $filters['version'] ?? array_key_first($versions);
        if ($version===null) {
            $report->notes[] = 'No existen versiones con resultados publicados en tu ámbito.';
            return;
        }
        if (!isset($versions[$version])) throw new \App\Core\HttpError('Publicación no disponible.',404);
        $source = new SurveyResults($this->repository);
        $publication = $source->read($version,[],null);
        $surveys = $publication['periods'];
        $periods = array_column(array_map(static fn($row)=>['key'=>$row['from'],'label'=>$row['from'].' a '.$row['to']],$surveys),'label','key');
        $report->option('release','Periodo de publicación',$periods);
        $selected = $filters['release'] ?? '';
        if ($selected!=='' && !isset($periods[$selected])) throw new \InvalidArgumentException('Periodo de publicación inválido.');
        if ($selected!=='') $surveys = array_values(array_filter($surveys,static fn($row)=>$row['from']===$selected));
        $report->metric('published_captures','Capturas completadas publicadas',array_sum(array_column($surveys,'responses')),'capturas','publicacion');
        foreach ($available as $row) {
            if (Values::uuidText($row['uuid'])!==$version || !$row['objetivo']) continue;
            $report->metric('survey_published_goal','Avance publicado respecto al objetivo',
                self::ratio($publication['responses'],$row['objetivo']),'%','publicacion');
        }
        $report->chart('Capturas de periodos publicados',self::points($surveys,'from','responses'),'line','capturas');
        foreach ($surveys as $month) {
            $report->table($publication['survey'].' · Versión '.$publication['version'],['Inicio','Corte','Publicación registrada','Capturas'],
                [[$month['from'],$month['to'],$publication['published_at_utc'] ?? $publication['published_at'],$month['responses']]]);
            foreach ($month['questions'] as $question) {
                $label = $question['title'].' · '.$month['from'];
                $report->chart($label,self::points($question['values'],'label','count'),
                    in_array($question['type'],['SI_NO','SELECCION_UNICA'],true) && count($question['values'])<=5 ? 'donut' : 'horizontal','respuestas');
                $report->table($label,['Estado','Válidas','Omitidas'],[[$question['reserved'] ? 'Reservado' : 'Publicado',$question['answered'],$question['omitted']]]);
            }
        }
        $report->notes[] = 'Resultados congelados de una sola versión. El periodo de publicación es independiente del filtro general. El conteo personal de borradores pertenece a la operación actual.';
    }

    private static function ratio(int|string $numerator,int|string $denominator): ?float
    {
        return (int)$denominator===0 ? null : round(100*(int)$numerator/(int)$denominator,1);
    }

    public static function points(array $rows,string $label='label',string $value='total'): array
    {
        $points = array_map(static fn($row)=>['label'=>(string)($row[$label] ?? 'Sin dato'),'value'=>(int)$row[$value]],$rows);
        if ($label==='month') usort($points,static fn($a,$b)=>$a['label']<=>$b['label']);
        return $points;
    }
}
