<?php

declare(strict_types=1);

namespace App\Services\Operations;

use App\Core\HttpError;
use App\Repositories\ScopeRepository;
use App\Services\Common\ActorContext;
use App\Services\Common\ApprovalService;
use App\Services\Common\NotificationService;
use App\Services\Common\QueueService;
use App\Services\Common\Values;

class TaskService extends BaseService
{
    public const OPEN = "r.estado IN ('pendiente','en_proceso','correccion','validacion')";

    public static function overdue(string $alias,array &$bounds,?string $instant = null): string
    {
        $instant ??= OperationalTime::now();
        array_push($bounds,$instant,OperationalTime::local($instant));
        return "($alias.limite_utc<? OR ($alias.limite_utc IS NULL AND $alias.fecha_limite<?))";
    }

    public function pendingTotals(int $process,?string $mode=null,?string $state=null,?string $instant=null): array
    {
        [$where,$args] = $this->context->predicate('tareas',$process,'tareas.ver');
        if ($mode!==null) {
            $where .= ' AND r.modalidad=?';
            $args[] = Catalog::choice($mode,['individual','colaborativa']);
        }
        if ($state!==null) {
            $where .= ' AND r.estado=?';
            $args[] = Catalog::choice($state,['pendiente','en_proceso','correccion','validacion','completada','cancelada']);
        }
        $actionable = [];
        $parameters = [];
        $overdue = self::overdue('r',$parameters,$instant);
        foreach (['individual'=>'tareas_asignaciones','colaborativa'=>'tareas_subtareas'] as $mode=>$table) {
            [$scope,$scopeArgs] = $this->itemScope($process,$table,'r.creado_por');
            $actionable[] = "(r.modalidad='$mode' AND EXISTS (
                SELECT 1 FROM $table item WHERE item.tarea=r.id AND item.estado IN ('pendiente','en_proceso','correccion') AND ($scope)
            ))";
            array_push($parameters,...$scopeArgs);
        }
        $waiting = implode(' OR ',$actionable);
        return $this->repository->one("SELECT COUNT(*) total,
            COALESCE(SUM($overdue AND (r.estado<>'validacion' OR $waiting)),0) overdue
            FROM tareas r WHERE ($where) AND ".self::OPEN,[...$parameters,...$args]);
    }

	protected function entity(): string { return 'tareas'; }
	public function create(array $data): array
	{
		return $this->createScheduled($data,OperationalTime::zone());
	}

	private function createScheduled(array $data,\DateTimeZone $zone,?string $occurrence = null): array
	{
		$process=$this->context->process($data['process'] ?? null); $context=$this->context->require('tareas',$process,'tareas.crear');
		$mode=Catalog::choice($data['mode'] ?? 'individual',['individual','colaborativa']);
		$reference = OperationalTime::instant();
		$instant = OperationalTime::now($reference);
		$neutral = new \DateTimeZone('UTC');
		$start = isset($data['start']) ? Catalog::dateTime($data['start'],false,$neutral) : null;
		$deadline = Catalog::dateTime($data['deadline'] ?? null,true,$neutral);
		$startDate = $start === null ? OperationalTime::fromUtc($instant)->setTimezone($zone) : OperationalTime::programmed($start,$zone,$occurrence !== null);
		if ($occurrence !== null && $deadline !== null && $startDate->format(OperationalTime::SQL) !== $start) {
			$shift = OperationalTime::fromUtc($startDate->format(OperationalTime::SQL))->getTimestamp()
				- OperationalTime::fromUtc($start)->getTimestamp();
			$deadline = OperationalTime::fromUtc($deadline)->modify("+$shift seconds")->format(OperationalTime::SQL);
		}
		$endDate = $deadline === null ? null : OperationalTime::programmed($deadline,$zone,$occurrence !== null);
		if ($endDate !== null && $endDate < $startDate) throw new \InvalidArgumentException('La fecha límite debe ser posterior al inicio.');
		$start = $startDate->format(OperationalTime::SQL);
		$schedule = [
			'zona_programacion'=>$zone->getName(),'fecha_inicio'=>$start,'inicio_programado_utc'=>OperationalTime::now($startDate),
			'fecha_limite'=>$endDate?->format(OperationalTime::SQL),'limite_utc'=>$endDate === null ? null : OperationalTime::now($endDate),
			'ocurrencia'=>$occurrence ?? substr($start,0,10),
		];
		$assignments=Catalog::list($data['assignees'] ?? []); $subtasks=Catalog::list($data['subtasks'] ?? []);
		if (($mode==='individual' && (!$assignments || $subtasks)) || ($mode==='colaborativa' && (!$subtasks || $assignments))) throw new \InvalidArgumentException('Selecciona asignados para la tarea individual o subtareas para la colaborativa.');
		$priority=$this->repository->one('SELECT id FROM tareas_prioridades WHERE codigo=? AND activo=1',[$data['priority'] ?? 'NORMAL'])['id'] ?? throw new \InvalidArgumentException('Prioridad inválida.');
		$recurrence=$data['recurrence'] ?? null;
		if ($recurrence!==null) {
			if (!is_array($recurrence)) throw new \InvalidArgumentException('Recurrencia inválida.');
			$recurrence=['frequency'=>Catalog::choice($recurrence['frequency'] ?? null,['diario','semanal','mensual']),'every'=>Values::integer($recurrence['every'] ?? 1,1,31),'until'=>Values::date($recurrence['until'] ?? null)];
			if ($recurrence['until']<substr($start,0,10)) throw new \InvalidArgumentException('La recurrencia termina antes del inicio.');
		}
		return $this->repository->transaction(function() use($data,$context,$process,$mode,$schedule,$instant,$assignments,$subtasks,$priority,$recurrence) {
			$person=$this->personReference($data['person'] ?? null,'tareas.crear',$process);
			$link=$this->linkedEntity($data['related_entity'] ?? null,$data['related_record'] ?? null,$process,'tareas.crear');
			$row=$this->newRow('tareas',['organizacion'=>$context['organization'],'proceso'=>$process,'persona'=>$person['id'] ?? ($link && $link['entity']==='personas' ? $link['record'] : null),'persona_proceso'=>$person['participation'] ?? null,'asignado_a'=>null,'creado_por'=>$context['actor'],'titulo'=>Values::text($data['title'] ?? null,200),'descripcion'=>Values::text($data['description'] ?? '',10000,true),'prioridad'=>$priority,'estatus'=>1,'estado'=>'pendiente','modalidad'=>$mode,...$schedule,'f_registro'=>OperationalTime::local($instant),'registro_utc'=>$instant,'requiere_validacion'=>Values::integer($data['validation'] ?? 0,0,1),'recurrencia'=>$recurrence===null ? null : Values::json($recurrence),'relacion_entidad'=>$link['entity'] ?? null,'relacion_id'=>$link['record'] ?? null,'permite_pdf'=>Values::integer($data['allow_pdf'] ?? 0,0,1)],instant:$instant);
			if (($data['approver'] ?? '')!=='') {
				$approver=$this->context->approver('tareas',$row,'tareas.validar',$data['approver']);
				$this->repository->execute('UPDATE tareas SET aprobador=? WHERE id=?',[$approver,$row['id']]);
			}
			$seen=[];
			foreach ($assignments as $reference) {
				$assigned=$this->context->person($reference,'tareas.crear',$process);
				if (isset($seen[$assigned['id']])) throw new \InvalidArgumentException('Hay una persona asignada más de una vez.'); $seen[$assigned['id']]=true;
				$this->repository->execute('INSERT INTO tareas_asignaciones (uuid,tarea,persona,registro_utc) VALUES (?,?,?,?)',[Values::binary(Values::uuid()),$row['id'],$assigned['id'],$instant]);
				$this->notify($assigned,$row);
			}
			foreach ($subtasks as $subtask) {
				if (!is_array($subtask)) throw new \InvalidArgumentException('Subtarea inválida.');
				$assigned=$this->personReference($subtask['person'] ?? null,'tareas.crear',$process);
				$this->repository->execute('INSERT INTO tareas_subtareas (uuid,tarea,titulo,persona,registro_utc) VALUES (?,?,?,?,?)',[Values::binary(Values::uuid()),$row['id'],Values::text($subtask['title'] ?? null,200),$assigned['id'] ?? null,$instant]);
				if ($assigned) $this->notify($assigned,$row);
			}
			return ['uuid'=>$row['uuid']];
		});
	}
	private function notify(array $person,array $task): void
	{
		$user=$this->repository->one('SELECT id FROM usuarios WHERE persona=? AND activo=1',[$person['id']]);
		if ($user && $this->context->allowed('tareas.ver',(int) $task['proceso'],(int) $user['id'])) (new NotificationService($this->repository))->internal((int) $user['id'],(int) $task['organizacion'],(int) $task['proceso'],'tarea_asignada','Nueva tarea asignada','Revisa tus tareas en la elección correspondiente.','tareas',$task['uuid'],'/operations/?module=tareas');
	}
	public function detail(string $uuid): array
	{
		$row=parent::detail($uuid); $row['recurrencia']=$row['recurrencia']===null ? null : json_decode($row['recurrencia'],true);
		$row['progress'] = $this->visibleProgress($row);
        $row['items'] = $this->items($uuid,[]);
        $row['actions'] = $this->actions($uuid,['editar','crear','completar']);
        $row['site'] = (new WorkMap($this->repository,'tareas'))->site($row);
        $row = OperationalTime::present($row,['f_registro'=>'registro_utc','f_actualizacion'=>'actualizacion_utc','f_finalizacion'=>'finalizacion_utc']);
        $row['inicio_programado_utc'] = OperationalTime::iso($row['inicio_programado_utc']);
        $row['limite_utc'] = OperationalTime::iso($row['limite_utc']);
		return $row;
	}
	private function itemTable(array $row): string { return $row['modalidad']==='individual' ? 'tareas_asignaciones' : 'tareas_subtareas'; }
	public function progress(array $row): array
	{
		$table=$this->itemTable($row);
		$result=$this->repository->one("SELECT COUNT(*) total,COALESCE(SUM(estado='completada'),0) completed,COALESCE(SUM(estado='validacion'),0) validation FROM $table WHERE tarea=?",[$row['id']]);
		return array_map('intval',$result);
	}
    private function itemScope(int $process,string $table,string $creator): array
    {
        $context = $this->context->require('tareas',$process,'tareas.ver');
        if ($this->context->broad($context,'tareas.ver')) return ['1=1',[]];
        [$scope,$parameters] = (new ScopeRepository($this->repository->connection()))->predicate('tareas.ver',$process);
        $sql = "EXISTS (SELECT 1 FROM personas p WHERE p.id=item.persona AND ($scope))
            OR ($creator=? AND item.persona IS NULL)";
        $parameters[] = $context['actor'];
        if ($table === 'tareas_asignaciones' && in_array('propio',$context['effective']['scopes']['tareas.ver'] ?? [],true)) {
            $sql .= ' OR item.usuario_historico=?';
            $parameters[] = $context['actor'];
        }
        return [$sql,$parameters];
    }

    private function progressColumns(array &$bounds): string
    {
        $overdue = self::overdue('t',$bounds);
        return "COUNT(*) total,COALESCE(SUM(item.estado='completada'),0) completed,
            COALESCE(SUM(item.estado='validacion'),0) validation,COALESCE(SUM(item.estado='pendiente'),0) pending,
            COALESCE(SUM(item.estado IN ('en_proceso','correccion')),0) working,
            COALESCE(SUM(item.estado NOT IN ('completada','validacion') AND t.estado<>'cancelada' AND $overdue),0) overdue";
    }

    private function visibleProgress(array $row): array
    {
        $table = $this->itemTable($row);
        [$scope,$params] = $this->itemScope((int) $row['proceso'],$table,'t.creado_por');
        $bounds = [];
        return array_map('intval',$this->repository->one("SELECT ".$this->progressColumns($bounds)."
            FROM $table item JOIN tareas t ON t.id=item.tarea WHERE item.tarea=? AND ($scope)",[...$bounds,$row['id'],...$params]));
    }

    public function listing(array $filters): array
    {
        $result = parent::listing($filters);
        $process = $this->context->process($filters['process'] ?? null);
        foreach (['individual'=>'tareas_asignaciones','colaborativa'=>'tareas_subtareas'] as $mode=>$table) {
            $ids = array_column(array_filter($result['rows'],static fn($row)=>$row['modalidad']===$mode),'id');
            if (!$ids) continue;
            [$scope,$parameters] = $this->itemScope($process,$table,'t.creado_por');
            $marks = implode(',',array_fill(0,count($ids),'?'));
            $bounds = [];
            $stats = array_column($this->repository->rows("SELECT t.id,".$this->progressColumns($bounds)."
                FROM $table item JOIN tareas t ON t.id=item.tarea WHERE t.id IN ($marks) AND ($scope) GROUP BY t.id",
                [...$bounds,...$ids,...$parameters]),null,'id');
            foreach ($result['rows'] as &$row) if ($row['modalidad'] === $mode && isset($stats[$row['id']])) {
                $row['progress'] = array_map('intval',array_diff_key($stats[$row['id']],['id'=>true]));
            }
            unset($row);
        }
        foreach ($result['rows'] as &$row) {
            $row = OperationalTime::present($row,['fecha'=>'registro_utc']);
            $row['inicio_programado_utc'] = OperationalTime::iso($row['inicio_programado_utc']);
            $row['limite_utc'] = OperationalTime::iso($row['limite_utc']);
        }
        return $result;
    }

    public function items(string $uuid,array $filters): array
    {
        $row = $this->context->record('tareas',$uuid,'tareas.ver');
        $table = $this->itemTable($row);
        [$scope,$args] = $this->itemScope((int) $row['proceso'],$table,'t.creado_por');
        $where = "item.tarea=? AND ($scope)";
        $parameters = [$row['id'],...$args];
        if (!empty($filters['search'])) {
            $where .= " AND CONCAT_WS(' ',p.nombre,p.paterno,p.materno) LIKE ?";
            $parameters[] = '%'.Values::text($filters['search'],150).'%';
        }
        if (!empty($filters['state'])) {
            $where .= ' AND item.estado=?';
            $parameters[] = Catalog::choice($filters['state'],['pendiente','en_proceso','validacion','correccion','completada']);
        }
        if (!empty($filters['compliance'])) {
            $compliance = Catalog::choice($filters['compliance'],['completed','open','overdue']);
            $where .= match ($compliance) {
                'completed'=>" AND item.estado='completada'",
                'open'=>" AND item.estado<>'completada'",
                'overdue'=>" AND item.estado NOT IN ('completada','validacion') AND t.estado<>'cancelada' AND ".self::overdue('t',$parameters),
            };
        }
        $title = $table === 'tareas_subtareas' ? 'item.titulo' : 'NULL';
        $result = $this->repository->page("SELECT item.id,item.uuid,item.estado,item.version,item.completada_en,item.completada_utc,item.registro_utc,
            approval.uuid approval_uuid,$title titulo,p.uuid persona_uuid,CONCAT_WS(' ',p.nombre,p.paterno,p.materno) persona_nombre
            FROM $table item JOIN tareas t ON t.id=item.tarea LEFT JOIN personas p ON p.id=item.persona
            LEFT JOIN aprobaciones approval ON approval.id=item.aprobacion WHERE $where ORDER BY item.id",$parameters,$filters);
        foreach ($result['rows'] as &$item) {
            foreach (['uuid','persona_uuid','approval_uuid'] as $key) if ($item[$key] !== null) $item[$key] = Values::uuidText($item[$key]);
            $item = OperationalTime::present($item,['completada_en'=>'completada_utc']);
            $item['registro_utc'] = OperationalTime::iso($item['registro_utc']);
        }
        return $result;
    }

    public function assign(string $uuid,array $data): array
    {
        return $this->repository->transaction(function() use ($uuid,$data) {
            $row = $this->context->record('tareas',$uuid,'tareas.editar',null,true);
            if ($row['modalidad'] !== 'individual' || in_array($row['estado'],['completada','cancelada'],true)) {
                throw new HttpError('Sólo se agregan asignaciones a una tarea individual abierta.',409);
            }
            $this->context->record('tareas',$uuid,'tareas.crear');
            $filters = ['process'=>$row['proceso'],'action'=>'editar','assignment'=>true];
            $selected = (new OptionsService($this->repository))->people('tareas',$filters,$data);
            if ($selected['total'] > 100) throw new HttpError('Selecciona hasta cien personas por operación.',422);
            $people = $selected['rows'];
            for ($offset=count($people); $offset<$selected['total']; $offset+=count($page)) {
                $page = (new OptionsService($this->repository))->people('tareas',[...$filters,'offset'=>$offset],$data)['rows'];
                if (!$page) break;
                array_push($people,...$page);
            }
            $inserted = 0;
            $instant = OperationalTime::now();
            foreach ($people as $person) {
                $assigned = $this->context->person($person['uuid'],'tareas.editar',(int) $row['proceso']);
                $this->context->person((int) $assigned['id'],'tareas.crear',(int) $row['proceso']);
                if ($this->repository->one('SELECT id FROM tareas_asignaciones WHERE tarea=? AND persona=?',[$row['id'],$assigned['id']])) continue;
                $this->repository->execute('INSERT INTO tareas_asignaciones (uuid,tarea,persona,registro_utc) VALUES (?,?,?,?)',
                    [Values::binary(Values::uuid()),$row['id'],$assigned['id'],$instant]);
                $this->notify($assigned,$row);
                $inserted++;
            }
            if ($inserted) $this->context->history('tareas',$row,'agregar_asignaciones','',null,['cantidad'=>$inserted],$instant);
            return ['added'=>$inserted];
        });
    }

    public function reopen(string $uuid,array $data): void
    {
        $this->repository->transaction(function() use ($uuid,$data) {
            $row = $this->context->record('tareas',$uuid,'tareas.editar',null,true);
            $table = $this->itemTable($row);
            $item = $this->repository->one("SELECT * FROM $table WHERE uuid=? AND tarea=? FOR UPDATE",
                [Values::binary($data['item'] ?? null),$row['id']]) ?? throw new HttpError('Asignación no disponible.',404);
            $this->authorizeItem($table,(int) $item['id'],'tareas.editar');
            $this->context->version($item,$data);
            if ($row['estado'] === 'cancelada' || $item['estado'] !== 'completada') throw new HttpError('La asignación no puede reabrirse.',409);
            $reason = Values::text($data['reason'] ?? null,500);
            $instant = OperationalTime::now();
            $this->repository->execute("UPDATE $table SET estado='correccion',version=version+1,completada_en=NULL,completada_utc=NULL,aprobacion=NULL WHERE id=?",[$item['id']]);
            $this->refreshState((int) $row['id'],$instant);
            $this->context->history('tareas',$row,'reabrir_asignacion',$reason,['estado'=>'completada'],['estado'=>'correccion'],$instant);
        });
    }

	public function authorizeItem(string $table,int $id,string $permission,?int $actor = null,?string $additional = null): array
	{
		Catalog::choice($table,['tareas_asignaciones','tareas_subtareas']);
		$item=$this->repository->one("SELECT * FROM $table WHERE id=?",[$id]) ?? throw new HttpError('Asignación no disponible.',404);
		$task=$this->context->record('tareas',(int) $item['tarea'],$permission,$actor); $actor ??= $this->context->actor();
		if ($item['persona']!==null) (new ScopeRepository($this->repository->connection()))->assertPerson((int) $item['persona'],$permission,(int) $task['proceso'],$actor);
		elseif ((int) $task['creado_por']!==$actor) {
			$effective=$this->context->require('tareas',(int) $task['proceso'],$permission,$actor);
			if (!$this->context->broad($effective,$permission) && (int) ($item['usuario_historico'] ?? 0)!==$actor) throw new HttpError('Subtarea fuera de tu alcance.',404);
		}
		if ($additional!==null) {
			$this->context->record('tareas',(int) $task['id'],$additional,$actor);
			if ($item['persona']!==null) (new ScopeRepository($this->repository->connection()))->assertPerson((int) $item['persona'],$additional,(int) $task['proceso'],$actor);
		}
		return [$item,$task];
	}
	public function state(string $uuid,array $data,?string $instant=null): array
	{
		return $this->repository->transaction(function() use($uuid,$data,$instant) {
			$row=$this->context->record('tareas',$uuid,'tareas.completar',null,true); $table=$this->itemTable($row);
			$item=$this->repository->one("SELECT * FROM $table WHERE uuid=? AND tarea=? FOR UPDATE",[Values::binary($data['item'] ?? null),$row['id']]) ?? throw new HttpError('Asignación no disponible.',404);
			$this->authorizeItem($table,(int) $item['id'],'tareas.completar'); $this->context->version($item,$data);
			if ($row['estado']==='cancelada' || $item['estado']==='validacion' || $item['estado']==='completada') throw new HttpError('La asignación ya fue cerrada o está pendiente de validación.',409);
			$state=Catalog::choice($data['state'] ?? null,['pendiente','en_proceso','completada']); $approval=null;
			$instant ??= OperationalTime::now();
			if ($state==='completada' && (int) $row['requiere_validacion']===1) {
				$reference=$data['approver'] ?? ($row['aprobador'] ? Values::uuidText($this->repository->one('SELECT uuid FROM usuarios WHERE id=?',[$row['aprobador']])['uuid']) : null);
				$approver=$this->context->approver('tareas',[...$row,'responsable'=>$item['persona']],'tareas.validar',$reference);
				$approval=(new ApprovalService($this->repository))->create((int) $row['organizacion'],(int) $row['proceso'],$table,(int) $item['id'],$this->context->actor(),[$approver],['version'=>(int) $item['version']+1,'parent_version'=>(int) $row['version']],['titulo'=>$row['titulo'],'operacion'=>'Validar cierre de tarea'],instant:$instant);
				$approvalId=$this->repository->one('SELECT id FROM aprobaciones WHERE uuid=?',[Values::binary($approval)])['id']; $state='validacion';
			} else $approvalId=null;
			$completed = $state === 'completada' ? $instant : null;
			$this->repository->execute("UPDATE $table SET estado=?,version=version+1,aprobacion=?,completada_en=?,completada_utc=? WHERE id=?",[$state,$approvalId,OperationalTime::local($completed),$completed,$item['id']]);
			$this->refreshState((int) $row['id'],$instant);
			$this->context->history('tareas',$row,'actualizar_estado',Values::text($data['reason'] ?? '',500,true),['estado'=>$item['estado']],['estado'=>$state],$instant);
			return ['state'=>$state,'approval'=>$approval];
		});
	}
	public function refreshState(int $id,?string $instant = null): void
	{
		$row=$this->repository->raw('tareas',$id); $progress=$this->progress($row);
		$state=$progress['total']>0 && $progress['completed']===$progress['total'] ? 'completada' : ($progress['validation']>0 ? 'validacion' : 'en_proceso');
		$instant ??= OperationalTime::now();
		$completed = $state === 'completada' ? $instant : null;
		$this->repository->execute('UPDATE tareas SET estado=?,estatus=?,f_finalizacion=?,finalizacion_utc=?,f_actualizacion=?,actualizacion_utc=? WHERE id=?',[$state,$state==='completada' ? 3 : 2,OperationalTime::local($completed),$completed,OperationalTime::local($instant),$instant,$id]);
        if ($state === 'completada') (new WorkMap($this->repository,'tareas'))->publish($row);
	}
	public function update(string $uuid,array $data): void
	{
		$this->repository->transaction(function() use($uuid,$data) {
			$row=$this->context->record('tareas',$uuid,'tareas.editar',null,true); $this->context->version($row,$data);
			$table=$this->itemTable($row);
			foreach ($this->repository->rows("SELECT persona FROM $table WHERE tarea=? AND persona IS NOT NULL",[$row['id']]) as $assigned) $this->context->person((int) $assigned['persona'],'tareas.editar',(int) $row['proceso'],false);
			if ($this->repository->one("SELECT id FROM $table WHERE tarea=? AND estado='validacion' LIMIT 1",[$row['id']])) throw new HttpError('Resuelve o cancela las validaciones antes de editar.',409);
			$instant = OperationalTime::now();
			$deadline = array_key_exists('deadline',$data) ? Catalog::dateTime($data['deadline'],true,new \DateTimeZone('UTC')) : $row['fecha_limite'];
			$changes=['titulo'=>Values::text($data['title'] ?? $row['titulo'],200),'descripcion'=>Values::text($data['description'] ?? $row['descripcion'] ?? '',10000,true),
				'fecha_limite'=>$deadline,'f_actualizacion'=>OperationalTime::local($instant),'actualizacion_utc'=>$instant];
			if ($changes['fecha_limite']!==null && $changes['fecha_limite']<$row['fecha_inicio']) throw new \InvalidArgumentException('Fecha límite inválida.');
			if ($deadline !== $row['fecha_limite']) {
				if ($deadline !== null && $row['zona_programacion'] === null) {
					Catalog::dateTime($deadline,false,OperationalTime::zone());
				}
				$changes['limite_utc'] = $deadline === null || $row['zona_programacion'] === null
					? null : OperationalTime::utc($deadline,new \DateTimeZone($row['zona_programacion']));
			}
			if (($data['state'] ?? '')==='cancelada') { $changes['estado']='cancelada'; $changes['estatus']=4; }
			$this->repository->updateRecord('tareas',(int) $row['id'],$changes); $this->context->history('tareas',$row,'editar','',null,$changes,$instant);
		});
	}
	public static function occurrence(string $first,int $number,array $rule): string
	{
		$date=new \DateTimeImmutable(Values::date($first),new \DateTimeZone('UTC')); $every=(int) $rule['every'];
		if ($rule['frequency']!=='mensual') return $date->modify('+'.($number*$every*($rule['frequency']==='semanal' ? 7 : 1)).' days')->format('Y-m-d');
		$month=$date->modify('first day of this month')->modify('+'.($number*$every).' months');
		return $month->setDate((int) $month->format('Y'),(int) $month->format('m'),min((int) $date->format('d'),(int) $month->format('t')))->format('Y-m-d');
	}
	public function schedule(\DateTimeImmutable $now): int
	{
		$count=0; $last=0;
		do {
			$rows=$this->repository->rows("SELECT * FROM tareas WHERE recurrencia IS NOT NULL AND serie_recurrente IS NULL AND estado<>'cancelada' AND id>? ORDER BY id LIMIT 100",[$last]);
			foreach ($rows as $row) {
				$last=(int) $row['id']; $rule=json_decode($row['recurrencia'],true,512,JSON_THROW_ON_ERROR); $first=substr($row['fecha_inicio'],0,10);
				$zone = $row['zona_programacion'] === null ? OperationalTime::zone() : new \DateTimeZone($row['zona_programacion']);
				$today = $now->setTimezone($zone)->format('Y-m-d');
				for ($n=1;$n<=10000;$n++) {
					$day=self::occurrence($first,$n,$rule); if ($day>$today || $day>$rule['until']) break;
					if ($this->repository->one('SELECT id FROM tareas WHERE serie_recurrente=? AND ocurrencia=?',[$row['id'],$day])) continue;
					try { $this->context->require('tareas',(int) $row['proceso'],'tareas.crear',(int) $row['creado_por']); }
					catch(HttpError) { break; }
					(new QueueService($this->repository))->enqueue('tarea_recurrente',['task'=>(int) $row['id'],'day'=>$day],(int) $row['organizacion'],(int) $row['proceso'],(int) $row['creado_por'],'tarea:'.$row['id'].':'.$day);
					if (++$count>=100) return $count;
				}
			}
		} while(count($rows)===100);
		return $count;
	}
	public function recur(int $id,string $day,?\DateTimeInterface $reference = null): void
	{
		Values::date($day);
		$this->repository->transaction(function() use($id,$day,$reference) {
			$row=$this->context->record('tareas',$id,'tareas.crear',null,true);
			if ($row['recurrencia']===null || $row['serie_recurrente']!==null || $row['estado']==='cancelada') throw new HttpError('La serie recurrente no está disponible.',409);
			if ($this->repository->one('SELECT id FROM tareas WHERE serie_recurrente=? AND ocurrencia=?',[$id,$day])) return;
			$rule=json_decode($row['recurrencia'],true); $valid=false;
			for ($n=1;$n<=10000;$n++) { $candidate=self::occurrence(substr($row['fecha_inicio'],0,10),$n,$rule); if ($candidate===$day) { $valid=true; break; } if ($candidate>$day) break; }
			$zone = $row['zona_programacion'] === null ? OperationalTime::zone() : new \DateTimeZone($row['zona_programacion']);
			if (!$valid || $day>$rule['until'] || $day>OperationalTime::instant($reference)->setTimezone($zone)->format('Y-m-d')) throw new \InvalidArgumentException('Ocurrencia inválida.');
			$table=$this->itemTable($row); $items=$this->repository->rows("SELECT item.*,p.uuid persona_uuid FROM $table item LEFT JOIN personas p ON p.id=item.persona WHERE tarea=? ORDER BY item.id LIMIT 101",[$id]);
			if (count($items)>100) throw new HttpError('La serie excede el límite de asignaciones.',422);
			$references=array_map(static fn($item)=>$item['persona_uuid']===null ? null : Values::uuidText($item['persona_uuid']),$items);
			$start = $day.substr($row['fecha_inicio'],10);
			$deadline = null;
			if ($row['fecha_limite'] !== null) {
				// Trasladar la distancia de calendario entre las horas civiles, incluidos los cambios de día.
				$seconds = max(0,OperationalTime::fromUtc($row['fecha_limite'])->getTimestamp()
					- OperationalTime::fromUtc($row['fecha_inicio'])->getTimestamp());
				$deadline = OperationalTime::fromUtc($start)->modify("+$seconds seconds")->format(OperationalTime::SQL);
			}
			$data=['process'=>$row['proceso'],'title'=>$row['titulo'],'description'=>$row['descripcion'],'priority'=>$this->repository->one('SELECT codigo FROM tareas_prioridades WHERE id=?',[$row['prioridad']])['codigo'],'start'=>$start,'deadline'=>$deadline,'mode'=>$row['modalidad'],'validation'=>$row['requiere_validacion'],'allow_pdf'=>$row['permite_pdf']];
			if ($row['modalidad']==='individual') $data['assignees']=$references;
			else $data['subtasks']=array_map(static fn($item,$reference)=>['title'=>$item['titulo'],'person'=>$reference],$items,$references);
			if ($row['persona']!==null) $data['person']=Values::uuidText($this->repository->one('SELECT uuid FROM personas WHERE id=?',[$row['persona']])['uuid']);
			if ($row['aprobador']!==null) $data['approver']=Values::uuidText($this->repository->one('SELECT uuid FROM usuarios WHERE id=?',[$row['aprobador']])['uuid']);
			if ($row['relacion_entidad']!==null) { $data['related_entity']=$row['relacion_entidad']; $data['related_record']=$row['relacion_entidad']==='personas' ? $row['relacion_id'] : Values::uuidText($this->repository->raw($row['relacion_entidad'],(int) $row['relacion_id'])['uuid']); }
			$created=$this->createScheduled($data,$zone,$day); $this->repository->execute('UPDATE tareas SET serie_recurrente=? WHERE uuid=?',[$id,Values::binary($created['uuid'])]);
		});
	}
}
