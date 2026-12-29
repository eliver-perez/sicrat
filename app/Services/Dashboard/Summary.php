<?php

declare(strict_types=1);

namespace App\Services\Dashboard;

use App\Core\{Auth,HttpError};
use App\Repositories\{CommonRepository,ModuleRepository,OperationsRepository,PermissionRepository,ScopeRepository};
use App\Services\Operations\{ActivitySeries,Catalog,Context,EventService,GoalService,MessagingService,OperationalTime,RecordIndicators,SurveyService,TaskService};
use App\Services\Common\{ResourceRegistry,Values};

/** Aggregates only. Source modules retain ownership of permission and row-scope rules. */
final class Summary
{
    private array $effective;
    private array $modules=[];
    private array $kpis=[];
    private array $charts=[];
    private array $pending=[];
    private ?array $upcoming=null;
    private array $sources=[];
    private bool $pendingAvailable=false;
    private int $actor;
    private int $organization;
    private ?int $process;
    private string $since;
    private string $until;
    private string $asOfUtc;
    private Context $operations;
    public function __construct(private CommonRepository $repository)
    {
        $this->actor=Auth::id() ?? throw new HttpError('No autenticado.',401);
        $this->process=Auth::processId();
        $this->operations=new Context(new OperationsRepository($repository->connection()));
    }
    private function allowed(string $permission): bool { return $this->effective['super'] || in_array($permission,$this->effective['rights'],true); }
    private function enabled(string $module): bool { return $this->modules[$module] ?? false; }
    private function scope(string $permission): array { return (new ScopeRepository($this->repository->connection()))->predicate($permission,$this->process); }
    private function kpi(string $key,string $label,int $value,string $detail,string $icon,?string $url=null): void
    {
        $this->kpis[]=compact('key','label','value','detail','icon','url');
    }
    private function chart(string $key,string $title,array $rows,string $type='bar'): void
    {
        if (array_sum(array_column($rows,'value'))>0) $this->charts[]=compact('key','title','rows','type');
    }
    private function series(array $rows,int $days): array
    {
        $values=array_column($rows,'value','label'); $result=[];
        $start=new \DateTimeImmutable($this->since,OperationalTime::zone());
        for($i=0;$i<$days;$i++) { $date=$start->modify("+$i days")->format('Y-m-d'); $result[]=['label'=>$date,'value'=>(int)($values[$date] ?? 0)]; }
        return $result;
    }
    private function personElection(): string
    {
        return '(EXISTS(SELECT 1 FROM personas_procesos pp WHERE pp.persona=p.id AND pp.proceso='.$this->process.' AND pp.activo=1) OR EXISTS(SELECT 1 FROM estructura_integrantes_procesos ep WHERE ep.persona=p.id AND ep.proceso='.$this->process.' AND ep.activo=1))';
    }
    public function get(int $days=7): array
    {
        return PermissionRepository::duringRead(fn()=>$this->calculate($days));
    }
    private function calculate(int $days): array
    {
        $this->effective=(new PermissionRepository($this->repository->connection()))->effective($this->actor,$this->process);
        $this->kpis=$this->charts=$this->pending=$this->sources=[];
        $this->modules=[];
        $this->upcoming=null;
        $this->pendingAvailable=false;
        if(!in_array($days,[7,15,30],true)) throw new \InvalidArgumentException('Periodo inválido.');
        $now = OperationalTime::instant();
        $this->asOfUtc = OperationalTime::now($now);
        $today=$now->setTimezone(OperationalTime::zone())->setTime(0,0);
        $start=$today->modify('-'.($days-1).' days');
        $this->since=$start->format('Y-m-d H:i:s');
        $this->until=$today->modify('+1 day')->format('Y-m-d H:i:s');
        $election=null; $message='';
        $organizationName=null;
        if($this->process===null) {
            $message='No tienes una elección de trabajo disponible. Tus notas personales siguen disponibles.';
            if($this->effective['super']) {
                $message='Vista administrativa global. Selecciona una elección para ver su operación.';
                $totals=$this->repository->one('SELECT (SELECT COUNT(*) FROM organizaciones) organizaciones,(SELECT COUNT(*) FROM procesos_electorales WHERE estatus=1) elecciones,(SELECT COUNT(*) FROM usuarios WHERE activo=1) usuarios');
                foreach(['organizaciones'=>['Organizaciones','layers','organizations/'],'elecciones'=>['Elecciones activas','vote','electoral-process/'],'usuarios'=>['Cuentas activas','users','users/']] as $key=>[$label,$icon,$url]) {
                    $this->kpi($key,$label,(int)$totals[$key],'Ámbito global',$icon,$url);
                }
            } else {
                $organizationName=$this->repository->one('SELECT organizacion FROM organizaciones WHERE id=?',[$this->effective['user']['organizacion']])['organizacion'] ?? null;
            }
        } else {
            $election=$this->repository->one('SELECT pe.organizacion,pe.proceso,o.organizacion organization_name
                FROM procesos_electorales pe JOIN organizaciones o ON o.id=pe.organizacion
                WHERE pe.id=? AND pe.estatus=1',[$this->process]) ?? throw new HttpError('Elección no disponible.',404);
            $this->organization=(int)$election['organizacion'];
            if(!$this->effective['super'] && $this->organization!==(int)$this->effective['user']['organizacion']) throw new HttpError('Elección no disponible.',404);
            $organizationName=$election['organization_name'];
            foreach((new ModuleRepository($this->repository->connection()))->catalog($this->organization,$this->process) as $module) $this->modules[$module['codigo']]=$module['habilitado'] && (bool)$module['implementado'];
            $this->people(); $this->structure($days); $this->events();
            foreach(['tareas','incidencias','peticiones','interacciones'] as $entity) $this->operational($entity,$days);
            $this->goals(); $this->surveys(); $this->messages();
            $this->jornada(); $this->approvals(); $this->generalActivity($start,$days);
        }
        $activity=$this->process===null ? [] : $this->activity();
        // Relevance order, independent of role names. Show at most three charts.
        $priority=['actividad'=>0,'jornada'=>1,'estructura'=>2,'visitas'=>3];
        usort($this->charts,fn($a,$b)=>($priority[$a['key']] ?? 9)<=>($priority[$b['key']] ?? 9));
        usort($this->pending,static fn($a,$b)=>[$a['rank'],$a['deadline'] ?? '9999',$a['title']]<=>[$b['rank'],$b['deadline'] ?? '9999',$b['title']]);
        foreach($this->pending as &$item) unset($item['rank']); unset($item);
        $order=array_flip(['personas','estructura','eventos','tareas','metas','peticiones','incidencias','encuestas','jornada']);
        usort($this->kpis,fn($a,$b)=>($order[$a['key']] ?? 9)<=>($order[$b['key']] ?? 9));
        $firstName=preg_split('/\s+/u',trim((string)$this->effective['user']['nombre']),2)[0] ?? '';
        return [
            'first_name'=>$firstName,'organization'=>$organizationName,'election'=>$election['proceso'] ?? null,
            'message'=>$message,'days'=>$days,'from'=>$start->format('Y-m-d'),'to'=>$today->format('Y-m-d'),
            'kpis'=>array_slice($this->kpis,0,8),'charts'=>array_slice($this->charts,0,3),'upcoming'=>$this->upcoming,
            'activity_available'=>(bool)$this->sources,'pending_available'=>$this->pendingAvailable,
            'activity'=>$activity,'pending'=>array_slice($this->pending,0,12),
            'quick_actions'=>$this->process===null ? [] : $this->quickActions()
        ];
    }
    private function quickActions(): array
    {
        $actions=[];
        if ($this->enabled('personas') && $this->allowed('personas.ver') && $this->allowed('personas.crear')) {
            $actions[]=['label'=>'Nueva persona','icon'=>'user-round','url'=>'persons/?new=1&return=dashboard'];
        }
        $options=[
            'eventos'=>['Nuevo evento','clock'],'peticiones'=>['Nueva petición','inbox'],
            'incidencias'=>['Nueva incidencia','circle-alert'],'interacciones'=>['Nueva interacción','messages-square'],
            'tareas'=>['Nueva tarea','list'],'metas'=>['Nueva meta','activity'],'encuestas'=>['Nueva encuesta','clipboard-list'],
        ];
        foreach ($options as $entity=>[$label,$icon]) {
            $definition=Catalog::entity($entity);
            if (!$this->enabled($definition['module']) || !$this->allowed($entity.'.crear')) continue;
            if ($entity!=='encuestas' && !$this->allowed($entity.'.ver')) continue;
            $actions[]=['label'=>$label,'icon'=>$icon,'url'=>"operations/?module=$entity&new=1&return=dashboard"];
        }
        return $actions;
    }
    private function people(): void
    {
        if(!$this->allowed('personas.ver') || !$this->enabled('personas')) return;
        [$where,$params]=$this->scope('personas.ver');
        $where.=' AND p.organizacion=? AND '.$this->personElection(); $params[]=$this->organization;
        $value=$this->repository->one("SELECT COUNT(*) total,SUM(p.f_registro>=? AND p.f_registro<?) recent
            FROM personas p WHERE $where",[$this->since,$this->until,...$params]);
        $this->kpi('personas','Personas registradas',(int)$value['total'],'Nuevos registros · '.(int)$value['recent'],'users','persons/');
        $this->sources[]=["a.entidad='personas' AND EXISTS(SELECT 1 FROM personas p WHERE p.id=a.entidad_id AND ($where))",$params];
    }
    private function structure(int $days): void
    {
        if(!$this->allowed('estructura.ver') || !$this->enabled('estructura')) return;
        [$scope,$params]=$this->scope('estructura.ver');
        $from='FROM estructura_integrantes_procesos ep JOIN personas p ON p.id=ep.persona JOIN estructura e ON e.id=ep.integrante JOIN estructuras_organizacionales c ON c.id=e.contenedor JOIN estructuras_procesos cp ON cp.estructura=c.id AND cp.proceso=ep.proceso';
        $where="ep.proceso=? AND ep.activo=1 AND e.activo=1 AND c.activo=1 AND cp.activo=1 AND c.organizacion=? AND ($scope)"; $params=[$this->process,$this->organization,...$params];
        $row=$this->repository->one("SELECT COUNT(*) total,COUNT(DISTINCT ep.nivel) levels $from WHERE $where",$params);
        $this->kpi('estructura','Integrantes de estructura',(int)$row['total'],'Niveles utilizados · '.(int)$row['levels'],'network','structure/');
        $start=new \DateTimeImmutable($this->since,OperationalTime::zone());
        $rows=(new ActivitySeries($this->operations->repository))->dailyForSource(
            "$from WHERE $where",$params,'ep.fecha','ep.fecha_utc',$start,$days);
        $this->chart('estructura','Incorporaciones a mi estructura',$rows,'area');
        // Only election-specific member events; container events cannot safely identify an authorized person.
        $this->sources[]=["a.entidad='estructura' AND EXISTS(SELECT 1 $from WHERE ep.integrante=a.entidad_id AND ($where))",$params];
    }
    private function operational(string $entity,int $days): void
    {
        $definition=Catalog::entity($entity);
        if(!$this->allowed($entity.'.ver') || !$this->enabled($definition['module'])) return;
        [$where,$params]=$this->operations->predicate($entity,$this->process,$entity.'.ver');
        $this->sources[]=["a.entidad='$entity' AND EXISTS(SELECT 1 FROM $entity r WHERE r.id=a.entidad_id AND ($where))",$params];
        if($entity==='interacciones') {
            $from="FROM interacciones r JOIN tipos_interaccion ti ON ti.id=r.tipo WHERE ($where) AND ti.codigo='VISITA'";
            $start = new \DateTimeImmutable($this->since,OperationalTime::zone());
            $rows = (new ActivitySeries($this->operations->repository))->dailyForSource($from,$params,'r.f_interaccion','r.fecha_utc',$start,$days);
            $this->chart('visitas','Visitas realizadas',$rows,'area'); return;
        }
        $totals=$entity==='tareas' ? (new TaskService($this->repository))->pendingTotals($this->process,instant:$this->asOfUtc)
            : (new RecordIndicators($this->operations->repository,$entity))->openCases($this->process);
        [$label,$detail,$icon]=match($entity) {
            'tareas'=>['Tareas pendientes','Vencidas · '.$totals['overdue'],'list'],
            'incidencias'=>['Incidencias abiertas','Prioridad alta o urgente · '.$totals['priority_count'],'circle-alert'],
            'peticiones'=>['Peticiones abiertas','En atención · '.$totals['attention'],'inbox']
        };
        $this->kpi($entity,$label,(int)$totals['total'],$detail,$icon,"operations/?module=$entity&state=open");
        $permission=$entity=== 'tareas' ? 'tareas.completar' : $entity.'.editar';
        if(!$this->allowed($permission)) return;
        $this->pendingAvailable=true;
        [$action,$actionParams]=$this->operations->predicate($entity,$this->process,$permission);
        $person=(int)($this->effective['user']['persona'] ?? 0);
        $bounds = [];
        $overdue = '0';
        $deadlineUtc = 'NULL';
        if($entity==='tareas') {
            [$itemScope,$itemParams]=$this->scope('tareas.completar');
            $mine="(EXISTS(SELECT 1 FROM tareas_asignaciones mine WHERE mine.tarea=r.id AND (mine.persona=? OR mine.usuario_historico=?) AND (mine.persona IS NULL OR EXISTS(SELECT 1 FROM personas p WHERE p.id=mine.persona AND ($itemScope))) AND mine.estado IN ('pendiente','en_proceso','correccion')) OR EXISTS(SELECT 1 FROM tareas_subtareas mine WHERE mine.tarea=r.id AND mine.persona=? AND EXISTS(SELECT 1 FROM personas p WHERE p.id=mine.persona AND ($itemScope)) AND mine.estado IN ('pendiente','en_proceso','correccion')))";
            $mineParams=[$person,$this->actor,...$itemParams,$person,...$itemParams]; $deadline='r.fecha_limite'; $title='r.titulo';
            $deadlineUtc = 'r.limite_utc';
            $overdue = TaskService::overdue('r',$bounds,$this->asOfUtc);
        } else { $mine=$entity==='incidencias' ? '(r.responsable=? OR (r.responsable IS NULL AND r.asignado_a=?))' : 'r.responsable=?'; $mineParams=$entity==='incidencias' ? [$person,$this->actor] : [$person]; $deadline='NULL'; $title='r.descripcion'; }
        $inactive=$entity==='tareas' ? "('completada','cancelada')" : "('cerrada','cancelada','validacion')";
        $rows=$this->repository->rows("SELECT r.uuid,$title title,$deadline deadline,$deadlineUtc deadline_utc,pr.codigo priority FROM $entity r LEFT JOIN tareas_prioridades pr ON pr.id=r.prioridad WHERE ($where) AND ($action) AND ($mine) AND r.estado NOT IN $inactive ORDER BY (COALESCE(pr.codigo='URGENTE',0) OR COALESCE($overdue,0)) DESC,($deadline IS NULL),($deadlineUtc IS NULL),$deadlineUtc,$deadline,r.id LIMIT 12",[...$params,...$actionParams,...$mineParams,...$bounds]);
        foreach($rows as $row) $this->addPending($definition['title'],$row['title'],'operations/?module='.$entity.'&record='.Values::uuidText($row['uuid']),$row['deadline'],$row['priority']==='URGENTE',deadlineUtc:$row['deadline_utc']);
    }
    private function events(): void
    {
        if (!$this->canRead('eventos')) return;
        $this->upcoming=(new EventService($this->repository))->upcoming();
        [$where,$args]=$this->operations->predicate('eventos',$this->process,'eventos.ver');
        $pending=$this->repository->one("SELECT COUNT(*) total FROM eventos r WHERE ($where) AND (".EventService::stateSql().")='pendiente_cierre'",$args);
        if ($pending['total']) $this->kpi('eventos','Pendientes de cierre',(int)$pending['total'],'Con fecha prevista vencida','clock','operations/?module=eventos&state=pendiente_cierre');
        $this->sources[]=["a.entidad='eventos' AND EXISTS(SELECT 1 FROM eventos r WHERE r.id=a.entidad_id AND ($where))",$args];
        $this->kpi('eventos','Eventos próximos',$this->upcoming['total'],'En los próximos siete días','clock',
            'operations/?module=eventos&state=upcoming');
    }
    private function goals(): void
    {
        if (!$this->canRead('metas')) return;
        $person=$this->effective['user']['persona'];
        $summary=(new GoalService($this->repository))->activeSummary($this->process,$person===null ? null : (int)$person);
        [$where,$args]=$this->operations->predicate('metas',$this->process,'metas.ver');
        $this->sources[]=["a.entidad='metas' AND EXISTS(SELECT 1 FROM metas r WHERE r.id=a.entidad_id AND ($where))",$args];
        $detail='Objetivo alcanzado · '.$summary['reached'];
        if ($summary['unknown']) $detail.=' · '.$summary['unknown'].' sin avance consultable';
        $this->kpi('metas','Metas activas',$summary['total'],$detail,'activity','operations/?module=metas&state=activa');
        foreach ($summary['pending'] as $row) {
            $this->pendingAvailable=true;
            $this->addPending('Metas',$row['title'],'operations/?module=metas&record='.$row['uuid'],status:'Lista para cerrar');
        }
    }
    private function surveys(): void
    {
        if (!$this->canRead('encuestas')) return;
        $count=(new SurveyService($this->repository))->activeCount();
        $this->kpi('encuestas','Encuestas activas',$count,'Publicadas dentro de su vigencia','clipboard-list',
            'operations/?module=encuestas&state=active');
    }
    private function messages(): void
    {
        if (!$this->enabled('mensajeria') || !$this->allowed('mensajes.ver')) return;
        $this->pendingAvailable=true;
        $unread=(new MessagingService($this->repository))->unread($this->process);
        if ($unread) $this->addPending('Mensajería',$unread===1 ? '1 mensaje sin leer' : "$unread mensajes sin leer",'operations/?module=conversaciones');
    }
    private function canRead(string $entity): bool
    {
        return $this->enabled(Catalog::entity($entity)['module']) && $this->allowed($entity.'.ver');
    }
    private function generalActivity(\DateTimeImmutable $start,int $days): void
    {
        $activity=new ActivitySeries($this->operations->repository);
        $series=[];
        foreach (ActivitySeries::LABELS as $key=>$label) {
            if (!$this->canRead($key)) continue;
            $rows=$activity->daily($key,$this->process,$start,$days);
            $series[]=['label'=>$label,'rows'=>$rows,'total'=>array_sum(array_column($rows,'value'))];
        }
        usort($series,static fn($a,$b)=>$b['total']<=>$a['total']);
        if (!($series[0]['total'] ?? 0)) return;
        $this->charts[]=['key'=>'actividad','title'=>'Actividad general','type'=>'line','rows'=>$series[0]['rows'],'series'=>$series];
    }
    private function addPending(string $module,string $title,string $url,?string $deadline=null,bool $urgent=false,?string $status=null,?string $deadlineUtc=null): void
    {
        $expired = $deadlineUtc === null ? ($deadline !== null && $deadline < OperationalTime::local($this->asOfUtc)) : $deadlineUtc < $this->asOfUtc;
        $this->pending[]=['module'=>$module,'title'=>mb_substr($title,0,180),'url'=>$url,
            'deadline'=>OperationalTime::iso($deadlineUtc) ?? $deadline,'deadline_local'=>$deadline,
            'urgent'=>$urgent || $expired,'status'=>$expired ? 'Vencida' : ($urgent ? 'Prioritario' : $status),'rank'=>$expired ? 0 : ($urgent ? 1 : ($deadline ? 2 : 3))];
    }
    private function jornada(): void
    {
        if(!$this->enabled('jornada_electoral')) return;
        $queries=new \App\Services\Jornada\Queries($this->repository);
        try { $permission=$queries->permission(); } catch(HttpError) { return; }
        [$where,$params]=$queries->context->predicate($permission);
        $this->sources[]=["a.entidad='jornada_versiones' AND EXISTS(SELECT 1 FROM jornada_versiones v JOIN jornada_resultados jr ON jr.id=v.resultado JOIN jornada_casillas jc ON jc.id=jr.casilla WHERE v.id=a.entidad_id AND ($where))",$params];
        $row=$this->repository->one("SELECT COUNT(*) total,SUM(COALESCE(r.consecutivo,0)=0) pendientes,SUM(COALESCE(r.consecutivo,0)>0) capturadas,SUM(current_v.estado='validada') validadas ".$queries->joins()." WHERE ($where) AND jc.activo=1",$params);
        $this->kpi('jornada','Casillas capturadas',(int)$row['capturadas'],'De '.(int)$row['total'].' casillas en tu ámbito','vote','jornada/');
        $this->chart('jornada','Avance de Jornada',[
            ['label'=>'Sin captura','value'=>(int)$row['pendientes']],
            ['label'=>'Capturadas por validar','value'=>(int)$row['capturadas']-(int)$row['validadas']],
            ['label'=>'Validadas','value'=>(int)$row['validadas']]
        ]);
        if($this->allowed('resultados.capturar')) {
            $this->pendingAvailable=true;
            [$action,$actionParams]=$queries->context->predicate('resultados.capturar');
            $config=$this->repository->one("SELECT proceso FROM jornada_config WHERE proceso=? AND estado='abierta' AND captura_desde<=?",[$this->process,$this->asOfUtc]);
            if($config) {
                $count=$this->repository->one('SELECT COUNT(*) total '.$queries->joins()." WHERE ($where) AND ($action) AND jc.activo=1 AND COALESCE(r.consecutivo,0)=0 AND EXISTS(SELECT 1 FROM jornada_capturistas mine WHERE mine.casilla=jc.id AND mine.usuario=? AND mine.activo=1)",[...$params,...$actionParams,$this->actor]);
                if($count['total']) $this->addPending('Jornada',(int)$count['total'].' casillas asignadas sin captura','jornada/?mis=1');
            }
        }
    }
    private function approvals(): void
    {
        if(!$this->allowed('aprobaciones.ver') || !$this->allowed('aprobaciones.resolver')) return;
        $this->pendingAvailable=true;
        // Only source modules available here. Registry filters intersect read and resolve scopes.
        $entities=$this->allowed('personas.ver') ? ['personas'] : [];
        foreach(['interacciones','encuestas','tareas','metas','eventos','peticiones','incidencias'] as $entity) {
            $definition=Catalog::entity($entity);
            $validate=$entity==='encuestas' ? 'encuestas.aprobar' : $entity.'.validar';
            if($this->enabled($definition['module']) && $this->allowed($entity.'.ver') && $this->allowed($validate)) {
                $entities[]=$entity;
                if($entity==='tareas') $entities=[...$entities,'tareas_asignaciones','tareas_subtareas'];
            }
        }
        if(!$entities) return;
        $registry=new ResourceRegistry($this->repository);
        [$where,$params]=$registry->listingPredicate($this->process,$this->actor,'aprobaciones.resolver',$entities);
        [$read,$readParams]=$registry->listingPredicate($this->process,$this->actor,'aprobaciones.ver',$entities);
        $where="($where) AND ($read)"; $params=[...$params,...$readParams];
        if(in_array('tareas_asignaciones',$entities,true)) {
            // The task item is separately authorized by TaskService::authorizeItem.
            [$task,$taskParams]=$this->operations->predicate('tareas',$this->process,'tareas.validar');
            $itemFilters=[]; $allItemParams=[];
            foreach(['tareas_asignaciones','tareas_subtareas'] as $table) {
                $itemScopes=[]; $itemParams=[];
                foreach(['tareas.ver','tareas.validar','aprobaciones.ver','aprobaciones.resolver'] as $permission) {
                    [$personScope,$personParams]=$this->scope($permission);
                    $broad=$this->effective['super'] || array_intersect(['eleccion','organizacion'],$this->effective['scopes'][$permission] ?? []);
                    $historical=$table==='tareas_asignaciones' ? 'item.usuario_historico='.$this->actor : '0=1';
                    $nullScope=$broad ? '1=1' : 'r.creado_por='.$this->actor.' OR '.$historical;
                    $itemScopes[]="((item.persona IS NULL AND ($nullScope)) OR EXISTS(SELECT 1 FROM personas p WHERE p.id=item.persona AND ($personScope)))";
                    $itemParams=[...$itemParams,...$personParams];
                }
                $itemFilters[]="(a.entidad='$table' AND EXISTS(SELECT 1 FROM $table item JOIN tareas r ON r.id=item.tarea WHERE item.id=a.entidad_id AND ($task) AND ".implode(' AND ',$itemScopes).'))';
                $allItemParams=[...$allItemParams,...$taskParams,...$itemParams];
            }
            $where.=" AND (a.entidad NOT IN ('tareas_asignaciones','tareas_subtareas') OR ".implode(' OR ',$itemFilters).')';
            $params=[...$params,...$allItemParams];
        }
        $now = OperationalTime::now();
        $legacyNow = \App\Services\Common\ApprovalState::legacyClock($now);
        $rows=$this->repository->rows("SELECT a.uuid,a.vence_en,a.vence_utc FROM aprobaciones a WHERE a.organizacion=? AND a.proceso=? AND a.estado='pendiente' AND (a.vence_utc>? OR (a.vence_utc IS NULL AND (a.vence_en IS NULL OR a.vence_en>?))) AND EXISTS(SELECT 1 FROM aprobaciones_pasos step WHERE step.aprobacion=a.id AND step.aprobador=? AND step.estado='pendiente' AND NOT EXISTS(SELECT 1 FROM aprobaciones_pasos prev WHERE prev.aprobacion=a.id AND prev.orden<step.orden AND prev.estado='pendiente')) AND ($where) ORDER BY COALESCE(a.vence_utc,a.vence_en) IS NULL,TIMESTAMPDIFF(SECOND,IF(a.vence_utc IS NULL,?,?),COALESCE(a.vence_utc,a.vence_en)),a.id LIMIT 12",[$this->organization,$this->process,$now,$legacyNow,$this->actor,...$params,$legacyNow,$now]);
        foreach($rows as $row) $this->addPending('Validaciones','Solicitud pendiente de tu aprobación','services/?tab=approvals',OperationalTime::local($row['vence_utc'],$row['vence_en']),deadlineUtc:$row['vence_utc']);
    }
    private function activity(): array
    {
        if ($this->allowed('exportaciones.generar') && $this->allowed('exportaciones.descargar')) {
            $this->sources[]=["a.entidad='exportaciones' AND a.accion='completar' AND EXISTS(
                SELECT 1 FROM exportaciones e WHERE e.id=a.entidad_id AND e.solicitante=? AND e.organizacion=a.organizacion
                AND e.proceso=a.proceso AND e.estado='completada' AND ".\App\Services\Common\ExportService::NOT_EXPIRED.")",[$this->actor,OperationalTime::now()]];
        }
        if(!$this->sources) return [];
        $parts=[]; $params=[];
        foreach($this->sources as [$sql,$values]) { $parts[]='('.$sql.')'; $params=[...$params,...$values]; }
        $actor='a.usuario=?'; $actorParams=[$this->actor];
        if($this->enabled('estructura') && $this->allowed('estructura.ver')) {
            [$scope,$values]=$this->scope('estructura.ver');
            $actor.=" OR EXISTS(SELECT 1 FROM usuarios team JOIN personas p ON p.id=team.persona JOIN estructura_integrantes_procesos ep ON ep.persona=p.id AND ep.proceso=? AND ep.activo=1 WHERE team.id=a.usuario AND team.organizacion=? AND ($scope))";
            $actorParams=[...$actorParams,$this->process,$this->organization,...$values];
        }
        $where="a.organizacion=? AND (a.proceso=? OR (a.proceso IS NULL AND a.entidad='estructura' AND a.accion IN ('alta','baja','reactivacion','cambio_responsable','transferencia_equipo','transferencia_individual','aprobacion_transferencia','rechazo_transferencia','clonacion_integrante') AND JSON_CONTAINS(a.informacion,?, '$.elecciones'))) AND (".implode(' OR ',$parts).') AND ('.$actor.')';
        $params=[$this->organization,$this->process,(string)$this->process,...$params,...$actorParams];
        // Subjects come from the already authorized source, never from unrestricted audit JSON.
        $subject="CASE a.entidad
            WHEN 'personas' THEN (SELECT p.codigo_persona FROM personas p WHERE p.id=a.entidad_id)
            WHEN 'tareas' THEN (SELECT titulo FROM tareas WHERE id=a.entidad_id)
            WHEN 'incidencias' THEN (SELECT folio FROM incidencias WHERE id=a.entidad_id)
            WHEN 'peticiones' THEN (SELECT folio FROM peticiones WHERE id=a.entidad_id)
            WHEN 'eventos' THEN (SELECT evento FROM eventos WHERE id=a.entidad_id)
            WHEN 'metas' THEN (SELECT titulo FROM metas WHERE id=a.entidad_id)
            WHEN 'interacciones' THEN (SELECT ti.tipo FROM interacciones r JOIN tipos_interaccion ti ON ti.id=r.tipo WHERE r.id=a.entidad_id)
            WHEN 'jornada_versiones' THEN (SELECT CONCAT('Captura ',numero) FROM jornada_versiones WHERE id=a.entidad_id) END";
        $reference="CASE a.entidad WHEN 'tareas' THEN (SELECT uuid FROM tareas WHERE id=a.entidad_id) WHEN 'incidencias' THEN (SELECT uuid FROM incidencias WHERE id=a.entidad_id) WHEN 'peticiones' THEN (SELECT uuid FROM peticiones WHERE id=a.entidad_id) WHEN 'interacciones' THEN (SELECT uuid FROM interacciones WHERE id=a.entidad_id)
            WHEN 'eventos' THEN (SELECT uuid FROM eventos WHERE id=a.entidad_id) WHEN 'metas' THEN (SELECT uuid FROM metas WHERE id=a.entidad_id) END";
        $rows=$this->repository->rows("SELECT a.usuario,a.accion,a.entidad,a.f_registro,a.fecha_utc,u.nombre,LEFT(($subject),120) subject,($reference) reference,JSON_UNQUOTE(JSON_EXTRACT(a.datos_nuevos,'$.estado')) event_state FROM auditoria a JOIN usuarios u ON u.id=a.usuario WHERE $where ORDER BY a.id DESC LIMIT 12",$params);
        $modules=['personas'=>'Personas','estructura'=>'Estructura','tareas'=>'Tareas','incidencias'=>'Incidencias','peticiones'=>'Peticiones','interacciones'=>'Interacciones','jornada_versiones'=>'Jornada','eventos'=>'Eventos','metas'=>'Metas','exportaciones'=>'Exportaciones'];
        $actions=['capturar'=>'Registró una captura','corregir'=>'Propuso una corrección','validar'=>'Validó una captura','rechazar'=>'Rechazó una captura','participacion'=>'Actualizó una participación','crear'=>'Registró información','creacion'=>'Registró información','alta'=>'Registró información','editar'=>'Actualizó información','actualizar'=>'Actualizó información','actualizar_estado'=>'Actualizó el estado','cerrar'=>'Cerró un registro','solicitar_cierre'=>'Solicitó un cierre','reasignar'=>'Reasignó un registro','cancelar'=>'Canceló un registro','registrar'=>'Registró información'];
        return array_map(function($row) use($actions,$modules) {
            $action=match ($row['accion']) {
                'completar'=>'Exportación disponible',
                'finalizar'=>'Finalizó un evento',
                'finalizar_meta'=>'Finalizó una meta',
                'importacion_terminada'=>'Finalizó una importación de participantes',
                default=>$actions[$row['accion']] ?? 'Registró un movimiento'
            };
            $states=['pendiente'=>'pendiente','en_proceso'=>'en proceso','validacion'=>'en validación','completada'=>'completada','cerrada'=>'cerrada','cancelada'=>'cancelada','correccion'=>'en corrección','abierta'=>'abierta','validada'=>'validada'];
            if($row['accion']==='actualizar_estado' && isset($states[$row['event_state']]))$action='Cambió el estado a '.$states[$row['event_state']];
            if((int)$row['usuario']===$this->actor)$action=strtr($action,['Registró'=>'Registraste','Actualizó'=>'Actualizaste','Cerró'=>'Cerraste','Solicitó'=>'Solicitaste','Reasignó'=>'Reasignaste','Canceló'=>'Cancelaste','Propuso'=>'Propusiste','Validó'=>'Validaste','Rechazó'=>'Rechazaste','Cambió'=>'Cambiaste']);
            $url=$row['entidad']==='exportaciones' ? 'services/?tab=exports' :
                ($row['reference']===null ? null : 'operations/?module='.$row['entidad'].'&record='.Values::uuidText($row['reference']));
            return ['actor'=>(int)$row['usuario']===$this->actor ? 'Tú' : $row['nombre'],'action'=>$action,'subject'=>$row['subject'],'module'=>$modules[$row['entidad']],
                'date'=>OperationalTime::local($row['fecha_utc'],$row['f_registro']),'date_utc'=>OperationalTime::iso($row['fecha_utc']),'url'=>$url];
        },$rows);
    }
}
