<?php

declare(strict_types=1);

namespace App\Services\Statistics;

use App\Core\HttpError;
use App\Repositories\{CommonRepository,OperationsRepository,PermissionRepository};
use App\Services\Common\Values;
use App\Services\Operations\{GoalService,OperationalTime,RecordIndicators,RecordQuery};
use App\Services\Resources\Amount;

final class Service
{
    public function __construct(private CommonRepository $repository) {}

    public function metadata(): array
    {
        $access = new Access($this->repository);
        $sections = [];
        foreach ($access->sections() as $id=>$label) {
            $sections[] = ['id'=>$id,'label'=>$label,'sources'=>$access->subsections($id)];
        }
        return ['organization'=>$access->context['organization'],'election'=>$access->context['election'],
            'sections'=>$sections,'can_export'=>$access->broad('exportaciones.generar'),
            'can_publish'=>$access->source('personas') && $access->broad('personas.ver') && $access->broad('estadisticas.publicar')];
    }

    public function publish(): array
    {
        return (new Administrative($this->repository,new Access($this->repository)))->publish();
    }

    public static function filters(array $filters): array
    {
        $keys = ['period','from','to','compare','source','type','mode','state','priority','category','version','release','concept','product','layer','area','report','indicator'];
        $clean = [];
        foreach ($keys as $key) {
            if (($filters[$key] ?? '')==='') continue;
            $clean[$key] = Values::text($filters[$key],match ($key) {'concept'=>180,'indicator'=>3200,default=>80});
        }
        Period::resolve($clean);
        return $clean;
    }

    public function report(string $section,array $filters,bool $geometry=true,?Period $frozen=null,?Period $comparison=null,?string $asOfUtc=null): array
    {
        return PermissionRepository::duringRead(fn()=> $this->build(
            $section,self::filters($filters),$geometry,$frozen,$comparison,$asOfUtc ?? OperationalTime::now()));
    }

    private function build(string $section,array $filters,bool $geometry,?Period $frozen,?Period $comparison,string $asOfUtc): array
    {
        $access = new Access($this->repository);
        if (!isset($access->sections()[$section])) throw new HttpError('Sección estadística no disponible.',403);
        [$period,$previous] = $frozen===null ? Period::resolve($filters) : [$frozen,$comparison];
        $report = new Report();
        $admin = new Administrative($this->repository,$access);
        $operations = new Operational($this->repository,$access,$asOfUtc);
        $sources = $access->subsections($section);
        $source = $filters['source'] ?? array_key_first($sources);
        if ($sources && !isset($sources[$source])) throw new HttpError('Origen estadístico no disponible.',403);
        $report->option('source','Origen de información',$sources);
        switch ($section) {
            case 'overview':
                $this->overview($access,$admin,$operations,$period,$previous,$report);
                break;
            case 'population':
                $admin->population($report);
                break;
            case 'territory':
                (new Territory($this->repository,$access))->read($filters,$report,$geometry);
                break;
            case 'structure':
                $admin->structure($period,$report);
                break;
            case 'operations':
                match ($source) {
                    'eventos'=>$operations->events($period,$previous,$filters,$report),
                    'tareas'=>$operations->tasks($period,$previous,$filters,$report),
                    'metas'=>$operations->goals($period,$filters,$report),
                    'interacciones'=>$operations->records($source,$period,$previous,$filters,$report),
                };
                break;
            case 'care':
                $operations->records($source,$period,$previous,$filters,$report);
                break;
            case 'surveys':
                $operations->surveys($period,$filters,$report);
                break;
            case 'resources':
                $resources = new ResourceReports($this->repository,$access);
                match ($source) {
                    'finanzas'=>$resources->finance($period,$previous,$filters,$report),
                    'inventario'=>$resources->inventory($period,$filters,$report)
                };
                break;
            case 'quality':
                $admin->quality($report);
                break;
        }
        $comparisons = [];
        foreach ($report->metrics as &$metric) {
            $metric['definition'] = Definitions::for($metric['id'],$metric['label'],$metric['unit'],$metric['nature']);
            if ($metric['previous']!==null && $metric['value']!==null) {
                $value=$metric['value'];
                $before=$metric['previous'];
                $difference=$metric['unit']==='MXN'
                    ? Amount::format(Amount::signed((string)$value)-Amount::signed((string)$before)) : round($value-$before,2);
                $variation=$before>0 && $metric['unit']!=='%'
                    ? round($metric['unit']==='MXN' ? 100*Amount::signed($difference)/Amount::signed((string)$before)
                        : 100*$difference/$before,1) : null;
                $metric['difference']=$difference;
                $metric['variation']=$variation;
                $comparisons[] = [$metric['label'],$value,$before,$metric['unit'],$difference,$variation];
            }
        }
        unset($metric);
        if ($comparisons) $report->table('Comparación de periodos',['Indicador',$period->label(),$previous->label(),
            'Unidad','Variación absoluta','Variación relativa (%)'],$comparisons);
        return ['title'=>Access::SECTIONS[$section],'period'=>$period->label(),'previous'=>$previous?->label(),
            'cutoff'=>OperationalTime::iso($asOfUtc),...get_object_vars($report)];
    }

    private function overview(Access $access,Administrative $admin,Operational $operations,Period $period,?Period $previous,Report $report): void
    {
        if ($access->source('personas')) $admin->people($period,$previous,$report);
        if ($access->source('estructura')) {
            $structure = new Report();
            $admin->structure(new Period(null,null),$structure,false);
            if ($structure->metrics) $report->metrics[] = $structure->metrics[0];
        }
        $counts = [];
        foreach (['eventos','interacciones','tareas','peticiones','incidencias'] as $entity) {
            if (!$access->source($entity)) continue;
            $operations->activity($entity,$period,$previous,$report);
            $metric = end($report->metrics);
            $counts[] = ['label'=>$metric['label'],'value'=>$metric['value']];
        }
        if ($access->source('tareas')) {
            $scoped = (new \App\Services\Operations\Context(new OperationsRepository($this->repository->connection())))
                ->predicate('tareas',$access->process,'tareas.ver');
            $tasks = $this->repository->one("SELECT SUM(r.estado='completada') done,SUM(r.estado<>'cancelada') total
                FROM tareas r WHERE ".$scoped[0],$scoped[1]);
            $report->metric('task_fulfilment','Cumplimiento de tareas',(int)$tasks['total'] ? round(100*(int)$tasks['done']/(int)$tasks['total'],1) : null,'%','actual');
        }
        if ($access->source('metas')) {
            $metrics = (new GoalService($this->repository))->activeSummary($access->process,null);
            $report->metric('goals_reached','Metas activas que alcanzaron su objetivo',$metrics['reached'],'metas','actual');
            [$where,$args] = (new \App\Services\Operations\Context(new OperationsRepository($this->repository->connection())))
                ->predicate('metas',$access->process,'metas.ver');
            $total = $this->repository->one("SELECT COUNT(*) total FROM metas r WHERE ($where) AND r.estado='finalizada'",$args);
            $report->metric('goals_finished','Metas formalmente finalizadas',(int)$total['total'],'metas','actual');
        }
        if ($access->source('peticiones')) {
            $op = new OperationsRepository($this->repository->connection());
            [$from,$args] = (new RecordQuery($op,'peticiones'))->criteria($period->filters(),$access->process);
            $total = (new RecordIndicators($op,'peticiones'))->totals($from,$args,$access->process);
            $report->metric('peticiones_resolution','Resolución de peticiones',$total['resolution_percent'],'%','cohorte');
        }
        if ($access->source('encuestas','encuestas.ver_resultados') && $access->broad('encuestas.ver_resultados')) {
            $rows = $this->repository->rows("SELECT p.datos FROM operaciones_publicaciones p
                JOIN encuestas r ON r.id=p.registro WHERE p.entidad='encuestas' AND p.clase='resultados'
                AND r.organizacion=? AND r.proceso=?",[$access->organization,$access->process]);
            $responses = 0;
            $available = false;
            foreach ($rows as $row) {
                foreach (json_decode($row['datos'],true,512,JSON_THROW_ON_ERROR) as $monthly) {
                    if ($period->from===null || ($monthly['from'] >= $period->from && $monthly['to'] <= $period->to)) {
                        $responses += (int)$monthly['responses'];
                        $available = true;
                    }
                }
            }
            $report->metric('published_captures','Capturas completadas publicadas',$available ? $responses : null,'capturas','publicacion');
            $report->notes[] = 'Capturas de encuestas incluye únicamente meses de publicación completos dentro del periodo.';
        }
        $report->chart('Distribución de actividad por módulo',$counts,'horizontal');
    }
}
