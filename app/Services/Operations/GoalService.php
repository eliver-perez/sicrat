<?php

declare(strict_types=1);

namespace App\Services\Operations;

use App\Core\HttpError;
use App\Repositories\ScopeRepository;
use App\Services\Common\Values;

class GoalService extends BaseService
{
	public const INDICATORS=[
		'personas_incorporadas'=>['label'=>'Personas incorporadas','entity'=>'interacciones','permission'=>'personas.ver','module'=>null],
		'interacciones_realizadas'=>['label'=>'Interacciones realizadas','entity'=>'interacciones','permission'=>'interacciones.ver','module'=>'interacciones'],
		'tareas_completadas'=>['label'=>'Tareas completadas','entity'=>'tareas','permission'=>'tareas.ver','module'=>'tareas_metas'],
		'encuestas_aplicadas'=>['label'=>'Encuestas aplicadas','entity'=>'encuestas','permission'=>'encuestas.ver_resultados','module'=>'encuestas'],
		'asistencias_registradas'=>['label'=>'Asistencias registradas','entity'=>'eventos','permission'=>'eventos.ver','module'=>'eventos'],
	];
	protected function entity(): string { return 'metas'; }
	public function indicators(): array
	{
		$process=$this->context->process(); $this->context->require('metas',$process,'metas.ver'); $available=[];
		foreach (self::INDICATORS as $code=>$definition) {
			try { $this->metricAccess($code,$process); $available[]=['code'=>$code,'label'=>$definition['label']]; } catch(HttpError) {}
		}
		return $available;
	}
	private function metricAccess(string $indicator,int $process): string
	{
		$definition=self::INDICATORS[$indicator] ?? throw new \InvalidArgumentException('Indicador automático inválido.');
		(new \App\Services\Common\Access($this->repository))->context((int) $this->repository->one('SELECT organizacion FROM procesos_electorales WHERE id=?',[$process])['organizacion'],$process,$definition['permission']);
		if ($definition['module']!==null) (new \App\Repositories\ModuleRepository($this->repository->connection()))->require($definition['module'],$process);
		return $definition['permission'];
	}
	private function metricScope(string $permission,int $process): array
	{
		$effective=(new \App\Repositories\PermissionRepository($this->repository->connection()))->require($this->context->actor(),$permission,$process);
		if ($effective['super'] || array_intersect(['eleccion','organizacion'],$effective['scopes'][$permission])!==[]) return ['1=1',[]];
		return (new ScopeRepository($this->repository->connection()))->predicate($permission,$process);
	}
	public function create(array $data): array
	{
		$process=$this->context->process($data['process'] ?? null); $context=$this->context->require('metas',$process,'metas.crear');
		return $this->repository->transaction(function() use($process,$context,$data) {
			$origin=Catalog::choice($data['origin'] ?? 'manual',['manual','automatica']); $mode=Catalog::choice($data['mode'] ?? 'individual',['individual','equipo','general']);
			$indicator=$origin==='automatica' ? Catalog::choice($data['indicator'] ?? null,array_keys(self::INDICATORS)) : Values::text($data['indicator'] ?? 'Unidades registradas',40);
			if ($origin==='automatica') $this->metricAccess($indicator,$process);
			$start=Values::date($data['start'] ?? null); $end=Values::date($data['end'] ?? null);
			if ($end<$start) throw new \InvalidArgumentException('Periodo inválido.');
			$responsible=$this->personReference($data['responsible'] ?? null,'metas.crear',$process); $member=null;
			if ($mode!=='general' && $responsible===null) throw new \InvalidArgumentException('Selecciona responsable de la meta.');
			if ($mode==='equipo') {
				$member=$this->repository->one('SELECT ep.integrante FROM estructura_integrantes_procesos ep WHERE ep.persona=? AND ep.proceso=? AND ep.activo=1',[$responsible['id'],$process])['integrante'] ?? throw new HttpError('El responsable debe integrar una estructura activa en esta elección.',422);
			}
			if ($mode==='general' && !$this->context->broad($context,'metas.crear')) throw new HttpError('Las metas generales requieren alcance amplio.',403);
			$quantity=Values::integer($data['quantity'] ?? null,1,1000000000); $parent=null;
			if (($data['parent'] ?? '')!=='') {
				$this->lockFamily($this->context->record('metas',$data['parent'],'metas.crear'));
                $parent=$this->context->record('metas',$data['parent'],'metas.crear',null,true);
                $this->assertOpenAncestors($parent);
				if ((int) $parent['proceso']!==$process || $parent['origen']!==$origin || $parent['indicador']!==$indicator || $parent['fecha_inicio']!==$start || $parent['fecha_fin']!==$end || $responsible===null) throw new \InvalidArgumentException('Las distribuciones conservan elección, origen, indicador, periodo y un responsable.');
				if ((int) $parent['progreso_manual']!==0) throw new HttpError('Antes de distribuir una meta manual, concilia su avance propio con las nuevas distribuciones.',409);
				if ($parent['estado']!=='activa') throw new HttpError('La meta padre fue cancelada.',409);
				$allocated=(int) $this->repository->one('SELECT COALESCE(SUM(cantidad),0) total FROM metas WHERE padre=?',[$parent['id']])['total'];
				if ($allocated+$quantity>(int) $parent['cantidad']) throw new HttpError('La distribución excede la meta padre.',422);
				if ($this->repository->one('SELECT id FROM metas WHERE padre=? AND responsable=?',[$parent['id'],$responsible['id']])) throw new HttpError('Ese responsable ya tiene una distribución.',409);
				if ($parent['modalidad']==='individual' && (int) $parent['responsable']!==(int) $responsible['id']) throw new HttpError('La distribución sale de la responsabilidad de la meta padre.',422);
				if ($parent['modalidad']==='equipo' && !$this->repository->one('SELECT rel.ancestro FROM estructura_relaciones rel JOIN estructura e ON e.id=rel.descendiente WHERE rel.ancestro=? AND e.persona=?',[$parent['estructura'],$responsible['id']])) throw new HttpError('La distribución debe permanecer dentro del equipo padre.',422);
				$depth=0; $ancestor=$parent;
				while ($ancestor['padre']!==null) { if (++$depth>=20) throw new \InvalidArgumentException('Máximo veinte niveles de distribución.'); $ancestor=$this->repository->raw('metas',(int) $ancestor['padre']); }
			}
			$type=$this->repository->one("SELECT id FROM metas_tipos WHERE codigo='REGISTROS'")['id'];
			$instant = OperationalTime::now();
			$row=$this->newRow('metas',['organizacion'=>$context['organization'],'proceso'=>$process,'titulo'=>Values::text($data['title'] ?? null,180),'descripcion'=>Values::text($data['description'] ?? '',500,true),'origen'=>$origin,'indicador'=>$indicator,'modalidad'=>$mode,'responsable'=>$responsible['id'] ?? null,'persona'=>$responsible['id'] ?? null,'estructura'=>$member,'cantidad'=>$quantity,'fecha_inicio'=>$start,'fecha_fin'=>$end,'asignado_por'=>$context['actor'],'tipo'=>$type,'padre'=>$parent['id'] ?? null,'estado'=>'activa','fecha'=>OperationalTime::local($instant),'fecha_utc'=>$instant],instant:$instant);
			return ['uuid'=>$row['uuid']];
		});
	}
	private function subjects(array $row): array
	{
		if ($row['modalidad']==='general') return ['1=1',[]];
		if ($row['modalidad']==='individual') return ['p.id=?',[$row['responsable']]];
		return ['EXISTS (SELECT 1 FROM '.\App\Services\Structure\SharedCoordination::reach().' rel JOIN estructura e ON e.id=rel.descendiente JOIN estructura_integrantes_procesos ep ON ep.integrante=e.id AND ep.proceso=? AND ep.activo=1 WHERE rel.ancestro=? AND e.persona=p.id)',[$row['proceso'],$row['estructura']]];
	}
	public function progress(array $row,?string $extraPermission = null): int
	{
		$process=(int) $row['proceso'];
		if ($row['origen']==='manual') {
			[$scope,$parameters]=$this->context->predicate('metas',$process,'metas.ver');
			$sql="WITH RECURSIVE children AS (SELECT id FROM metas WHERE id=? UNION ALL SELECT m.id FROM metas m JOIN children c ON m.padre=c.id WHERE m.estado<>'cancelada') SELECT COALESCE(SUM(r.progreso_manual),0) total FROM children c JOIN metas r ON r.id=c.id WHERE NOT EXISTS (SELECT 1 FROM metas child WHERE child.padre=r.id) AND ($scope)";
			if ($extraPermission!==null) { [$extra,$args]=$this->context->predicate('metas',$process,$extraPermission); $sql.=" AND ($extra)"; $parameters=[...$parameters,...$args]; }
			return (int) $this->repository->one($sql,[$row['id'],...$parameters])['total'];
		}
		$sourcePermission=$this->metricAccess($row['indicador'],$process);
		[$scope,$params]=$this->metricScope('metas.ver',$process);
		[$sourceScope,$sourceParams]=$this->metricScope($sourcePermission,$process);
		[$subjects,$subjectParams]=$this->subjects($row);
		$sql=$this->metricSource($row['indicador']);
		$parameters=[$process,...$params,...$sourceParams,...$subjectParams];
		$period=Catalog::instantPeriod($parameters,['from'=>$row['fecha_inicio'],'to'=>$row['fecha_fin']],
			'source.fecha_utc','source.fecha');
		$query="SELECT COUNT(DISTINCT source.source_id) total FROM ($sql) source LEFT JOIN personas p ON p.id=source.persona
			WHERE source.proceso=? AND ($scope) AND ($sourceScope) AND ($subjects)$period";
		if ($extraPermission!==null) { [$extra,$arguments]=$this->metricScope($extraPermission,$process); $query.=" AND ($extra)"; $parameters=[...$parameters,...$arguments]; }
		return (int) $this->repository->one($query,$parameters)['total'];
	}
    private function metricSource(string $indicator): string
    {
        return match($indicator) {
			'personas_incorporadas'=>'SELECT pp.id source_id,pp.persona persona,pp.f_registro fecha,pp.registro_utc fecha_utc,pp.proceso FROM personas_procesos pp',
			'interacciones_realizadas'=>'SELECT i.id source_id,i.persona,i.f_interaccion fecha,i.fecha_utc,ip.proceso FROM interacciones i JOIN interacciones_procesos ip ON ip.interaccion=i.id',
			'tareas_completadas'=>"SELECT DISTINCT t.id source_id,COALESCE(a.persona,s.persona,t.persona,u.persona) persona,t.f_finalizacion fecha,t.finalizacion_utc fecha_utc,t.proceso FROM tareas t LEFT JOIN tareas_asignaciones a ON a.tarea=t.id LEFT JOIN tareas_subtareas s ON s.tarea=t.id LEFT JOIN usuarios u ON u.id=t.creado_por WHERE t.estado='completada'",
			'encuestas_aplicadas'=>"SELECT a.id source_id,a.persona_encuestada persona,a.enviada_en fecha,a.envio_utc fecha_utc,e.proceso FROM encuestas_aplicaciones a JOIN encuestas e ON e.id=a.encuesta WHERE a.estado='enviada' AND e.privacidad='identificada'",
			'asistencias_registradas'=>"SELECT a.id source_id,COALESCE(pp.persona,a.persona_directa) persona,COALESCE(a.fecha_asistencia,a.asistencia_en) fecha,a.asistencia_utc fecha_utc,e.proceso FROM eventos_participantes a JOIN eventos e ON e.id=a.evento LEFT JOIN personas_procesos pp ON pp.id=a.persona_proceso WHERE a.estado='asistio'",
		};
    }

    private function lockFamily(array $row): void
    {
        $root = $this->repository->one('WITH RECURSIVE parents AS (
            SELECT id,padre FROM metas WHERE id=? UNION ALL SELECT m.id,m.padre FROM metas m JOIN parents p ON p.padre=m.id
            ) SELECT id FROM parents WHERE padre IS NULL',[$row['id']]);
        $this->repository->raw('metas',(int) $root['id'],true);
    }

    private function assertOpenAncestors(array $row): void
    {
        while ($row['padre'] !== null) {
            $row = $this->repository->raw('metas',(int) $row['padre'],true);
            if ($row['estado'] !== 'activa') throw new HttpError('Reabre la meta superior antes de cambiar sus distribuciones.',409);
        }
    }

    public function listing(array $filters): array
    {
        $result = parent::listing($filters);
        $result['rows'] = $this->withProgress($result['rows'],$this->context->process($filters['process'] ?? null));
        foreach ($result['rows'] as &$row) $row = OperationalTime::present($row,['fecha_registro'=>'fecha_utc']);
        return $result;
    }

    public function activeSummary(int $process, ?int $person,?string $mode=null): array
    {
        [$where,$args] = $this->context->predicate('metas',$process,'metas.ver');
        if ($mode!==null) {
            $where .= ' AND r.modalidad=?';
            $args[] = Catalog::choice($mode,['individual','equipo','general']);
        }
        $canClose = $person !== null && $this->context->allowed('metas.editar',$process);
        $closable = '0';
        $closeArgs = [];
        if ($canClose) {
            [$edit,$editArgs] = $this->context->predicate('metas',$process,'metas.editar');
            $closable = "(r.responsable=? AND ($edit) AND NOT EXISTS (
                SELECT 1 FROM metas child WHERE child.padre=r.id AND child.estado='activa'
            ))";
            $closeArgs = [$person,...$editArgs];
        }
        $summary = ['total'=>0,'reached'=>0,'exceeded'=>0,'unknown'=>0,'percent_total'=>0.0,'percent_count'=>0,'pending'=>[]];
        $last = 0;
        do {
            $rows = $this->repository->rows("SELECT r.id,r.uuid,r.titulo,r.cantidad,r.origen,r.indicador,r.fecha_inicio inicio,r.fecha_fin limite,
                r.padre,$closable closable FROM metas r
                WHERE ($where) AND r.estado='activa' AND r.id>? ORDER BY r.id LIMIT 250",
                [...$closeArgs,...$args,$last]);
            $summary['total'] += count($rows);
            foreach ($this->withProgress($rows,$process) as $row) {
                $last = (int)$row['id'];
                if ($row['progress'] === null) {
                    $summary['unknown']++;
                    continue;
                }
                if ((int)$row['cantidad'] > 0) {
                    $summary['percent_total'] += 100 * $row['progress'] / (int)$row['cantidad'];
                    $summary['percent_count']++;
                }
                if ($row['progress'] >= (int)$row['cantidad']) {
                    $summary['reached']++;
                    if ($row['progress'] > (int)$row['cantidad']) $summary['exceeded']++;
                    if ($row['closable'] && count($summary['pending']) < 12 && $this->ancestorsOpen($row)) {
                        $summary['pending'][] = ['uuid'=>Values::uuidText($row['uuid']),'title'=>$row['titulo']];
                    }
                }
            }
        } while (count($rows) === 250);
        return $summary;
    }

    private function ancestorsOpen(array $row): bool
    {
        if ($row['padre'] === null) return true;
        return $this->repository->one("WITH RECURSIVE ancestors AS (
            SELECT id,padre,estado FROM metas WHERE id=?
            UNION ALL SELECT m.id,m.padre,m.estado FROM metas m JOIN ancestors a ON a.padre=m.id
        ) SELECT id FROM ancestors WHERE estado<>'activa' LIMIT 1",[$row['padre']]) === null;
    }

    private function withProgress(array $rows,int $process): array
    {
        if (!$rows) return [];
        $totals = [];
        $ids = array_column(array_filter($rows,static fn($row)=>$row['origen'] === 'manual'),'id');
        if ($ids) {
            $marks = implode(',',array_fill(0,count($ids),'?'));
            [$scope,$args] = $this->context->predicate('metas',$process,'metas.ver');
            $totals = array_column($this->repository->rows("WITH RECURSIVE children AS (
                SELECT id root,id FROM metas WHERE id IN ($marks)
                UNION ALL SELECT c.root,m.id FROM metas m JOIN children c ON m.padre=c.id WHERE m.estado<>'cancelada')
                SELECT c.root,SUM(r.progreso_manual) total FROM children c JOIN metas r ON r.id=c.id
                WHERE NOT EXISTS (SELECT 1 FROM metas child WHERE child.padre=r.id) AND ($scope) GROUP BY c.root",
                [...$ids,...$args]),'total','root');
        }
        $byIndicator = [];
        foreach ($rows as $row) if ($row['origen'] === 'automatica') $byIndicator[$row['indicador']][] = $row;
        if ($byIndicator) {
            [$scope,$args] = $this->metricScope('metas.ver',$process);
            $reach = \App\Services\Structure\SharedCoordination::reach();
            foreach ($byIndicator as $indicator=>$goals) {
                try { $permission = $this->metricAccess($indicator,$process); }
                catch (HttpError) { continue; }
                [$sourceScope,$sourceArgs] = $this->metricScope($permission,$process);
                $source = $this->metricSource($indicator);
                $limits = [];
                $parameters = [];
                foreach ($goals as $goal) {
                    $limits[] = 'SELECT CAST(? AS UNSIGNED) id,CAST(? AS DATETIME) inicio_utc,CAST(? AS DATETIME) fin_utc';
                    array_push($parameters,$goal['id'],
                        OperationalTime::now(OperationalTime::calendarBoundary($goal['inicio'])),
                        OperationalTime::now(OperationalTime::calendarBoundary($goal['limite'],true)));
                }
                $periods = implode(' UNION ALL ',$limits);
                $found = array_column($this->repository->rows("SELECT r.id,COUNT(DISTINCT source.source_id) total
                    FROM ($periods) bounds JOIN metas r ON r.id=bounds.id
                    LEFT JOIN ($source) source ON source.proceso=r.proceso
                        AND ((source.fecha_utc>=bounds.inicio_utc AND source.fecha_utc<bounds.fin_utc)
                            OR (source.fecha_utc IS NULL AND source.fecha>=r.fecha_inicio
                                AND source.fecha<DATE_ADD(r.fecha_fin,INTERVAL 1 DAY)))
                    LEFT JOIN personas p ON p.id=source.persona WHERE ($scope) AND ($sourceScope)
                    AND (r.modalidad='general' OR (r.modalidad='individual' AND r.responsable=p.id)
                        OR (r.modalidad='equipo' AND EXISTS (
                            SELECT 1 FROM $reach rel JOIN estructura e ON e.id=rel.descendiente
                            JOIN estructura_integrantes_procesos ep ON ep.integrante=e.id AND ep.proceso=r.proceso AND ep.activo=1
                            WHERE rel.ancestro=r.estructura AND e.persona=p.id)))
                    GROUP BY r.id",[...$parameters,...$args,...$sourceArgs]),'total','id');
                foreach ($goals as $goal) $totals[$goal['id']] = $found[$goal['id']] ?? 0;
            }
        }
        foreach ($rows as &$row) {
            $row['progress'] = $row['origen'] === 'manual' || isset($totals[$row['id']]) ? (int) ($totals[$row['id']] ?? 0) : null;
            unset($row['indicador']);
        }
        return $rows;
    }

	public function detail(string $uuid): array
	{
		$row=parent::detail($uuid); $row['progress']=$this->progress($row); $row['indicator_label']=self::INDICATORS[$row['indicador']]['label'] ?? ($row['indicador']==='historico' ? 'Unidad histórica' : $row['indicador']);
		$row['origin_label']=$row['origen']==='manual' ? 'Avance capturado manualmente' : 'Calculado con registros del sistema';
        if ($row['responsable'] !== null) {
            try {
                $owner = $this->context->person((int) $row['responsable'],'metas.ver',(int) $row['proceso'],false);
                $row['owner'] = ['uuid'=>Values::uuidText($owner['uuid']),'name'=>trim(implode(' ',array_filter([$owner['nombre'],$owner['paterno'],$owner['materno']])))];
            } catch (HttpError) {}
        }
        $row['actions'] = $this->actions($uuid,['crear','editar','registrar']);
        $row['site'] = (new WorkMap($this->repository,'metas'))->site($row);
        $row['distributed'] = $this->repository->one('SELECT 1 FROM metas WHERE padre=? LIMIT 1',[$row['id']]) !== null;
        [$scope,$params] = $this->context->predicate('metas',(int) $row['proceso'],'metas.ver');
        $row['participants'] = $row['distributed'] ? (int) $this->repository->one("SELECT COUNT(DISTINCT r.responsable) total
            FROM metas r WHERE r.padre=? AND r.estado<>'cancelada' AND ($scope)",[$row['id'],...$params])['total'] : ($row['responsable']===null ? 0 : 1);
        return OperationalTime::present($row,['fecha'=>'fecha_utc']);
    }

    public function children(string $uuid,array $filters): array
	{
		$row=$this->context->record('metas',$uuid,'metas.ver'); [$where,$params]=$this->context->predicate('metas',(int) $row['proceso'],'metas.ver');
        if (!empty($filters['search'])) {
            $where .= " AND CONCAT_WS(' ',p.nombre,p.paterno,p.materno) LIKE ?";
            $params[] = '%'.Values::text($filters['search'],150).'%';
        }
        if (!empty($filters['state'])) {
            $where .= ' AND r.estado=?';
            $params[] = Catalog::choice($filters['state'],['activa','finalizada','cancelada']);
        }
        if (!empty($filters['compliance'])) {
            $condition = Catalog::choice($filters['compliance'],['closed','open','overdue']);
            $where .= match ($condition) {
                'closed'=>" AND r.estado='finalizada'",
                'open'=>" AND r.estado='activa'",
                'overdue'=>" AND r.estado='activa' AND r.fecha_fin<?",
            };
            if ($condition === 'overdue') $params[] = OperationalTime::instant()->setTimezone(OperationalTime::zone())->format('Y-m-d');
        }
        [$people,$peopleArgs] = $this->metricScope('metas.ver',(int) $row['proceso']);
        $result = $this->repository->page("SELECT r.id,r.uuid,r.titulo,r.cantidad,r.origen,r.estado,r.indicador,r.fecha_inicio inicio,r.fecha_fin limite,
            CONCAT_WS(' ',p.nombre,p.paterno,p.materno) responsable,p.uuid persona_uuid
            FROM metas r LEFT JOIN personas p ON p.id=r.responsable AND ($people)
            WHERE r.padre=? AND ($where) ORDER BY r.id",[...$peopleArgs,$row['id'],...$params],$filters);
        $result['rows'] = $this->withProgress($result['rows'],(int) $row['proceso']);
        foreach ($result['rows'] as &$child) {
            unset($child['id'],$child['inicio'],$child['limite']);
            $child['uuid'] = Values::uuidText($child['uuid']);
            if ($child['persona_uuid'] !== null) $child['persona_uuid'] = Values::uuidText($child['persona_uuid']);
        }
        return $result;
	}
	public function recordProgress(string $uuid,array $data): void
	{
		$this->repository->transaction(function() use($uuid,$data) {
			$this->lockFamily($this->context->record('metas',$uuid,'metas.registrar'));
            $row=$this->context->record('metas',$uuid,'metas.registrar',null,true); $this->context->version($row,$data);
            $this->assertOpenAncestors($row);
			if ($row['estado']!=='activa') throw new HttpError('La meta está cerrada.',409);
			if ($row['origen']!=='manual') throw new HttpError('Una meta automática se calcula; no admite avance manual.',422);
			if ($this->repository->one('SELECT id FROM metas WHERE padre=? LIMIT 1',[$row['id']])) throw new HttpError('Captura el avance en las distribuciones; la meta padre lo suma sin duplicarlo.',422);
			$progress=Values::integer($data['progress'] ?? null,0,1000000000); $reason=Values::text($data['reason'] ?? null,500);
			$this->repository->updateRecord('metas',(int) $row['id'],['progreso_manual'=>$progress]); $this->context->history('metas',$row,'registrar_avance',$reason,['cantidad'=>$row['progreso_manual']],['cantidad'=>$progress,'origen'=>'manual']);
		});
	}
    public function update(string $uuid,array $data): void
    {
        $this->repository->transaction(function() use ($uuid,$data) {
            $this->lockFamily($this->context->record('metas',$uuid,'metas.editar'));
            $row = $this->context->record('metas',$uuid,'metas.editar',null,true);
            $this->context->version($row,$data);
            $state = Catalog::choice($data['state'] ?? $row['estado'],['activa','cancelada','finalizada']);
            if ($state !== $row['estado']) $this->assertOpenAncestors($row);
            $reason = Values::text($data['reason'] ?? '',500,true);
            if ($state === 'finalizada' && $row['estado'] !== 'finalizada') {
                if ($row['estado'] !== 'activa' || $this->progress($row) < (int) $row['cantidad']) {
                    throw new HttpError('Para finalizar, la meta debe estar activa y haber alcanzado su objetivo.',409);
                }
                if ($this->repository->one("SELECT id FROM metas WHERE padre=? AND estado='activa' LIMIT 1 FOR UPDATE",[$row['id']])) {
                    throw new HttpError('Finaliza o cancela las distribuciones activas antes de cerrar la meta.',409);
                }
                if ($reason === '') throw new \InvalidArgumentException('Indica el motivo de la finalización.');
                (new WorkMap($this->repository,'metas'))->publish($row);
            }
            $this->repository->updateRecord('metas',(int) $row['id'],[
                'titulo'=>Values::text($data['title'] ?? $row['titulo'],180),
                'descripcion'=>Values::text($data['description'] ?? $row['descripcion'] ?? '',500,true),'estado'=>$state]);
            $action = $state === $row['estado'] ? 'editar' : match ($state) {
                'activa'=>'reabrir_meta','cancelada'=>'cancelar_meta','finalizada'=>'finalizar_meta',
            };
            $this->context->history('metas',$row,$action,$reason,['estado'=>$row['estado']],['estado'=>$state]);
        });
    }
}
