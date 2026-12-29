<?php

declare(strict_types=1);

namespace App\Services\Operations;

use App\Core\HttpError;
use App\Services\Common\Values;
use chillerlan\QRCode\QRCode;
use chillerlan\QRCode\Output\QRGdImagePNG;

class EventService extends BaseService
{
	protected function entity(): string { return 'eventos'; }
    public const STATES = ['programado','en_curso','pendiente_cierre','finalizado','cancelado'];

    public static function stateSql(): string
    {
        // Usar la hora local sólo para eventos históricos sin instante verificable.
        $utc=OperationalTime::now();
        $local=OperationalTime::local($utc);
        return "CASE WHEN r.estado IN ('programado','en_curso') AND
            CASE WHEN r.fecha_fin IS NULL THEN COALESCE(r.inicio_programado_utc<='$utc',r.fecha_inicio<='$local')
                 ELSE COALESCE(r.fin_programado_utc<='$utc',r.fecha_fin<='$local') END
            THEN 'pendiente_cierre' ELSE r.estado END";
    }

    public function types(array $filters, ?array $data = null, ?string $reference = null): array
    {
        $process = $this->context->process($filters['process'] ?? $data['process'] ?? null);
        $organization = $this->context->require('eventos',$process,$data === null ? 'eventos.ver' : 'eventos.administrar')['organization'];
        if ($data !== null) $this->repository->transaction(function () use ($data,$reference,$process,$organization) {
            $current = $reference === null ? null : ($this->repository->one(
                'SELECT * FROM eventos_tipos WHERE uuid=? AND organizacion=? AND proceso=? FOR UPDATE',
                [Values::binary($reference),$organization,$process]) ?? throw new HttpError('Tipo no disponible.',404));
            $name = Values::text($data['name'] ?? $current['nombre'] ?? null,100);
            $description = Values::text($data['description'] ?? $current['descripcion'] ?? '',500,true);
            $active = Values::integer($data['active'] ?? $current['activo'] ?? 1,0,1);
            $import = Values::integer($data['allow_import'] ?? $current['admite_importacion'] ?? 0,0,1);
            $brigade = $current['es_brigada'] ?? (int) preg_match('/^Brigadas?(?:\s|$)/iu',$name);
            if ($import && !$this->context->broad($this->context->require('eventos',$process,'eventos.administrar'),'eventos.administrar')) {
                throw new HttpError('Se requiere alcance amplio para autorizar importación administrativa.',403);
            }
            try {
                if ($current) {
                    $id = (int) $current['id'];
                    $this->repository->execute('UPDATE eventos_tipos SET nombre=?,descripcion=?,activo=?,admite_importacion=? WHERE id=?',[$name,$description,$active,$import,$id]);
                } else {
                    $id = $this->repository->insert('INSERT INTO eventos_tipos (uuid,organizacion,proceso,nombre,descripcion,activo,admite_importacion,es_brigada) VALUES (?,?,?,?,?,?,?,?)',
                        [Values::binary(Values::uuid()),$organization,$process,$name,$description,$active,$import,$brigade]);
                }
            } catch (\PDOException $error) {
                if (($error->errorInfo[1] ?? 0) !== 1062) throw $error;
                throw new HttpError('Ya existe un tipo con ese nombre.',409);
            }
            (new \App\Services\Common\AuditService($this->repository))->record($organization,$process,$current ? 'editar' : 'crear',
                'eventos_tipos',$id,$current ? array_intersect_key($current,array_flip(['nombre','descripcion','activo','admite_importacion'])) : null,
                ['nombre'=>$name,'descripcion'=>$description,'activo'=>$active,'admite_importacion'=>$import]);
        });
        $active = !empty($filters['active']) ? ' AND t.activo=1' : '';
        $search = '%'.Values::text($filters['search'] ?? '',100,true).'%';
        [$eventScope,$parameters] = $this->context->predicate('eventos',$process,'eventos.ver');
        $result = $this->repository->page("SELECT t.uuid,t.nombre,t.descripcion,t.activo,t.admite_importacion,t.es_brigada,
            (SELECT COUNT(*) FROM eventos r WHERE r.tipo_operativo=t.id AND ($eventScope)) eventos
            FROM eventos_tipos t WHERE t.organizacion=? AND t.proceso=? AND t.nombre LIKE ?$active ORDER BY t.nombre,t.id",
            [...$parameters,$organization,$process,$search],$filters);
        foreach ($result['rows'] as &$type) $type['uuid'] = Values::uuidText($type['uuid']);
        return $result;
    }

    public function criteria(array $filters): array
    {
        $process = $this->context->process($filters['process'] ?? null);
        [$where,$parameters] = $this->context->predicate('eventos',$process,'eventos.ver');
        if (($filters['search'] ?? '') !== '') {
            $where .= ' AND r.evento LIKE ?';
            $parameters[] = '%'.Values::text($filters['search'],150).'%';
        }
        if (($filters['state'] ?? '') === 'upcoming') {
            $now = OperationalTime::instant()->setTimezone(OperationalTime::zone());
            $end = $now->modify('+7 days');
            $where .= " AND (".self::stateSql().")<>'pendiente_cierre'";
            $where .= " AND r.estado IN ('programado','en_curso') AND
                ((r.inicio_programado_utc>=? AND r.inicio_programado_utc<?) OR
                (r.inicio_programado_utc IS NULL AND r.fecha_inicio>=? AND r.fecha_inicio<?))";
            array_push($parameters,OperationalTime::now($now),OperationalTime::now($end),
                $now->format(OperationalTime::SQL),$end->format(OperationalTime::SQL));
        } elseif (($filters['state'] ?? '') !== '') {
            $where .= ' AND '.self::stateSql().'=?';
            $parameters[] = Catalog::choice($filters['state'],self::STATES);
        }
        if (($filters['type'] ?? '') !== '') {
            $where .= ' AND t.uuid=?';
            $parameters[] = Values::binary($filters['type']);
        }
        foreach (['from'=>['>=','00:00:00'],'to'=>['<=','23:59:59']] as $key=>[$operator,$hour]) {
            if (($filters[$key] ?? '') === '') continue;
            $where .= " AND r.fecha_inicio$operator?";
            $parameters[] = Catalog::dateTime(Values::text($filters[$key],10).' '.$hour);
        }
        return [$where,$parameters];
    }

    public function listing(array $filters): array
    {
        [$where,$parameters] = $this->criteria($filters);
        $order = ($filters['state'] ?? '') === 'upcoming' ? 'r.inicio_programado_utc IS NULL,r.inicio_programado_utc,r.fecha_inicio,r.id' : 'r.id DESC';
        $result = $this->repository->page("SELECT r.uuid,r.evento titulo," . self::stateSql() . " estado,r.fecha_inicio fecha,r.version,
            r.zona_programacion,r.inicio_programado_utc,COALESCE(t.nombre,'Histórico') tipo,r.lugar FROM eventos r LEFT JOIN eventos_tipos t ON t.id=r.tipo_operativo
            WHERE $where ORDER BY $order",$parameters,$filters);
        foreach ($result['rows'] as &$event) {
            $event['uuid'] = Values::uuidText($event['uuid']);
            $event['inicio_programado_utc'] = OperationalTime::iso($event['inicio_programado_utc']);
        }
        return $result;
    }

    public function upcoming(): array
    {
        [$where,$args] = $this->criteria(['state'=>'upcoming']);
        $total = $this->repository->one("SELECT COUNT(*) total FROM eventos r WHERE $where",$args);
        $rows = $this->repository->rows("SELECT r.uuid,r.evento title,r.fecha_inicio date,".self::stateSql()." state,r.zona_programacion,r.inicio_programado_utc,
            COALESCE(t.nombre,'Histórico') type FROM eventos r LEFT JOIN eventos_tipos t ON t.id=r.tipo_operativo
            WHERE $where ORDER BY r.inicio_programado_utc IS NULL,r.inicio_programado_utc,r.fecha_inicio,r.id LIMIT 6",$args);
        foreach ($rows as &$row) {
            $row['uuid'] = Values::uuidText($row['uuid']);
            $row['inicio_programado_utc'] = OperationalTime::iso($row['inicio_programado_utc']);
        }
        return ['total'=>(int)$total['total'],'rows'=>$rows];
    }

    public function sites(array $filters): array
    {
        $process = $this->context->process($filters['process'] ?? null);
        $permission = $this->context->allowed('eventos.crear',$process) ? 'eventos.crear' : 'eventos.editar';
        $organization = $this->context->require('eventos',$process,$permission)['organization'];
        return (new EventLocation($this->repository))->sites($organization,$filters);
    }
	public function create(array $data): array
	{
		$process=$this->context->process($data['process'] ?? null); $context=$this->context->require('eventos',$process,'eventos.crear');
		return $this->repository->transaction(function() use($process,$context,$data) {
			$type=$this->repository->one('SELECT id,admite_importacion FROM eventos_tipos WHERE uuid=? AND proceso=? AND activo=1 FOR UPDATE',[Values::binary($data['type'] ?? null),$process]) ?? throw new HttpError('Tipo de evento no disponible.',422);
			$mode=Catalog::choice($data['attendance'] ?? 'individual',['individual','agregado','ninguno']);
			$start=Catalog::dateTime($data['start'] ?? null); $end=Catalog::dateTime($data['end'] ?? null,true);
			if ($end!==null && $end<$start) throw new \InvalidArgumentException('El evento termina antes de comenzar.');
			$references=Catalog::list($data['responsibles'] ?? []); $persons=[];
			foreach ($references as $reference) { $person=$this->context->person($reference,'eventos.crear',$process); $persons[$person['id']]=$person; }
            $administrative = Values::integer($data['administrative'] ?? 0,0,1);
            if ($administrative && (!(int)$type['admite_importacion'] || $mode !== 'individual')) {
                throw new HttpError('El tipo debe autorizar la finalidad administrativa y usar registro individual.',422);
            }
            $location = (new EventLocation($this->repository))->changes($context['organization'],$data['location'] ?? null);
            $instant = OperationalTime::now();
            $state='programado';
            if (Values::integer($data['held'] ?? 0,0,1)) {
                $this->context->require('eventos',$process,'eventos.editar');
                if (OperationalTime::utc($end ?? $start)>$instant) throw new HttpError('La fecha prevista aún no termina.',422);
                $state='finalizado';
            }
			$row=$this->newRow('eventos',[...$location,...$this->schedule($start,$end,OperationalTime::zone()),'registro_utc'=>$instant,'administrativo'=>$administrative,'organizacion'=>$context['organization'],'proceso'=>$process,'evento'=>Values::text($data['title'] ?? null,180),'descripcion'=>Values::text($data['description'] ?? '',10000,true),'tipo_operativo'=>$type['id'],'control_participantes'=>$mode,'lugar'=>Values::text($data['place'] ?? '',255,true),'fecha_inicio'=>$start,'fecha_fin'=>$end,'creado_por'=>$context['actor'],'responsable'=>array_key_first($persons),'estado'=>$state,'notas'=>Values::text($data['notes'] ?? '',4000,true),'permite_externos'=>$mode==='individual' ? Values::integer($data['external'] ?? 0,0,1) : 0,'qr_habilitado'=>$mode==='individual' ? Values::integer($data['qr'] ?? 0,0,1) : 0],instant:$instant);
			foreach ($persons as $person) {
				$this->repository->execute('INSERT INTO eventos_responsables (evento,persona) VALUES (?,?)',[$row['id'],$person['id']]);
				$this->repository->execute('INSERT INTO operaciones_personas (entidad,registro,persona) VALUES (\'eventos\',?,?)',[$row['id'],$person['id']]);
			}
			return ['uuid'=>$row['uuid']];
		});
	}
	public function detail(string $uuid): array
	{
		$row=parent::detail($uuid);
        $row['display_state']=self::canFinalizeImport($row) ? 'pendiente_cierre' : $row['estado'];
        $row['historical']=($row['inicio_programado_utc'] ?? OperationalTime::utc($row['fecha_inicio'])) < OperationalTime::now();
		$row['type_name']=$row['tipo_operativo']===null ? 'Histórico' : $this->repository->one('SELECT nombre FROM eventos_tipos WHERE id=?',[$row['tipo_operativo']])['nombre'];
        $type = $row['tipo_operativo'] === null ? null : $this->repository->one('SELECT uuid FROM eventos_tipos WHERE id=?',[$row['tipo_operativo']]);
        $row['type_uuid'] = $type ? Values::uuidText($type['uuid']) : null;
        $row['attendance_summary'] = (new EventParticipants($this->repository))->legacySummary($row);
        $row['can_edit'] = $this->canRecord($row,'eventos.editar');
        $row['can_attend'] = $row['estado'] !== 'cancelado' && $this->canRecord($row,'eventos.asistencia');
        $row['can_external'] = false;
        if ($row['can_attend'] && $row['permite_externos']) {
            try { (new EventParticipants($this->repository))->externalAccess($row,'eventos.asistencia'); $row['can_external'] = true; }
            catch (HttpError $error) { if ($error->statusCode !== 403) throw $error; }
        }
        $row['can_designate_import'] = $row['can_edit'] && $row['estado'] !== 'cancelado' && !$row['administrativo']
            && $row['control_participantes'] === 'individual' && $this->canDesignateImport((int)$row['proceso']);
        $row['can_import'] = $row['can_attend'] && (new EventImport($this->repository))->allowed($row);
        $row['can_finalize_import'] = $row['can_edit'] && self::canFinalizeImport($row);
		$row['inventory_summary']=(new \App\Services\Resources\Related($this->repository))->eventInventory((int) $row['id'],(int) $row['proceso']);
		$row['financial_references']=(new \App\Services\Resources\Related($this->repository))->financial('eventos',(int) $row['id'],(int) $row['proceso']);
        foreach (['registro_utc','inicio_programado_utc','fin_programado_utc'] as $column) {
            $row[$column] = OperationalTime::iso($row[$column]);
        }
		return $row;
	}
	public function update(string $uuid,array $data): void
	{
		$this->repository->transaction(function() use($uuid,$data) {
			$row=$this->context->record('eventos',$uuid,'eventos.editar',null,true); $this->context->version($row,$data);
			$state=Catalog::choice($data['state'] ?? $row['estado'],['programado','en_curso','finalizado','cancelado']);
			if ($row['estado']==='cancelado') throw new HttpError('El evento fue cancelado.',409);
			$neutral = new \DateTimeZone('UTC');
			$start=Catalog::dateTime($data['start'] ?? $row['fecha_inicio'],false,$neutral); $end=Catalog::dateTime(array_key_exists('end',$data) ? $data['end'] : $row['fecha_fin'],true,$neutral);
			if ($end!==null && $end<$start) throw new \InvalidArgumentException('Periodo inválido.');
			$changes=['evento'=>Values::text($data['title'] ?? $row['evento'],180),'descripcion'=>Values::text($data['description'] ?? $row['descripcion'] ?? '',10000,true),'lugar'=>Values::text($data['place'] ?? $row['lugar'] ?? '',255,true),'fecha_inicio'=>$start,'fecha_fin'=>$end,'estado'=>$state,'notas'=>Values::text($data['notes'] ?? $row['notas'] ?? '',4000,true)];
            $changedStart = $start !== $row['fecha_inicio'];
            $changedEnd = $end !== $row['fecha_fin'];
            $knownZone = $row['zona_programacion'] !== null;
            if (($knownZone && ($changedStart || $changedEnd)) || (!$knownZone && $changedStart && ($changedEnd || $end === null))) {
                $zone = $knownZone ? new \DateTimeZone($row['zona_programacion']) : OperationalTime::zone();
                $changes += $this->schedule($start,$end,$zone);
            }
            if (array_key_exists('location',$data)) $changes += (new EventLocation($this->repository))->changes((int)$row['organizacion'],$data['location']);
            if (($data['type'] ?? '') !== '') {
                $type = $this->repository->one('SELECT id,activo,admite_importacion FROM eventos_tipos WHERE uuid=? AND organizacion=? AND proceso=? FOR UPDATE',
                    [Values::binary($data['type']),$row['organizacion'],$row['proceso']]);
                if (!$type || (!(int)$type['activo'] && (int)$type['id'] !== (int)$row['tipo_operativo']) || ($row['administrativo'] && !$type['admite_importacion'])) {
                    throw new HttpError('Tipo de evento no disponible para este registro.',422);
                }
                $changes['tipo_operativo'] = $type['id'];
            }
            if (Values::integer($data['designate_admin'] ?? 0,0,1) && !$row['administrativo']) {
                if (!$this->canDesignateImport((int)$row['proceso'])) throw new HttpError('Se requiere administración de tipos con alcance amplio.',403);
                $typeId = $changes['tipo_operativo'] ?? $row['tipo_operativo'];
                $authorized = $this->repository->one('SELECT id FROM eventos_tipos WHERE id=? AND organizacion=? AND proceso=? AND admite_importacion=1 FOR UPDATE',
                    [$typeId,$row['organizacion'],$row['proceso']]);
                if (!$authorized || $row['control_participantes'] !== 'individual' || $state === 'cancelado') {
                    throw new HttpError('La finalidad administrativa requiere un tipo autorizado y control de asistencia individual.',422);
                }
                $changes['administrativo'] = 1;
            }
            if ($row['estado'] !== 'finalizado' && $state === 'finalizado' && ($changes['administrativo'] ?? $row['administrativo'])) {
                (new EventMap($this->repository))->publish($row);
            }
            $this->repository->updateRecord('eventos',(int) $row['id'],$changes);
            $auditFields = array_flip(['estado','tipo_operativo','administrativo','latitud','longitud','origen_ubicacion',
                'fecha_inicio','fecha_fin','zona_programacion','inicio_programado_utc','fin_programado_utc']);
            $audit = array_intersect_key($changes,$auditFields);
            $finished = $state==='finalizado' && $row['estado']!==$state;
            $this->context->history('eventos',$row,$state==='cancelado' ? 'cancelar' : ($finished ? 'finalizar' : 'editar'),'',
                array_intersect_key($row,$audit),$audit);
		});
	}
    private function schedule(string $start,?string $end,\DateTimeZone $zone): array
    {
        return ['zona_programacion'=>$zone->getName(),'inicio_programado_utc'=>OperationalTime::utc($start,$zone),
            'fin_programado_utc'=>$end === null ? null : OperationalTime::utc($end,$zone)];
    }

    private function canDesignateImport(int $process): bool
    {
        $permission = 'eventos.administrar';
        return $this->context->allowed($permission,$process)
            && $this->context->broad($this->context->require('eventos',$process,$permission),$permission);
    }

    public function canRecord(array $event, string $permission): bool
    {
        try {
            $this->context->record('eventos',(int)$event['id'],$permission);
            return true;
        } catch (HttpError $error) {
            if (!in_array($error->statusCode,[403,404],true)) throw $error;
            return false;
        }
    }

    public static function canFinalizeImport(array $row,?\DateTimeInterface $reference = null): bool
    {
        $deadline = isset($row['fecha_fin']) ? ($row['fin_programado_utc'] ?? null) : ($row['inicio_programado_utc'] ?? null);
        $now = OperationalTime::now($reference);
        return in_array($row['estado'],['programado','en_curso'],true)
            && ($deadline === null ? ($row['fecha_fin'] ?? $row['fecha_inicio']) <= OperationalTime::local($now) : $deadline <= $now);
    }

    public function participants(string $uuid, array $filters): array
    {
        return (new EventParticipants($this->repository))->participants($uuid,$filters);
    }

    public function attendance(string $uuid, array $data): array
    {
        return (new EventParticipants($this->repository))->attendance($uuid,$data);
    }
	public function qr(string $uuid,string $participant): array
	{
		$row=$this->context->record('eventos',$uuid,'eventos.asistencia');
		if (!(int) $row['qr_habilitado'] || $row['control_participantes']!=='individual') throw new HttpError('El evento no utiliza QR.',422);
		$entry=$this->repository->one('SELECT a.*,COALESCE(pp.persona,a.persona_directa) persona FROM eventos_participantes a LEFT JOIN personas_procesos pp ON pp.id=a.persona_proceso WHERE a.uuid=? AND a.evento=?',[Values::binary($participant),$row['id']]) ?? throw new HttpError('Participante no disponible.',404);
		if ($entry['persona']!==null) $this->context->person((int) $entry['persona'],'eventos.asistencia',(int) $row['proceso'],$entry['persona_directa']===null); else (new EventParticipants($this->repository))->externalAccess($row,'eventos.asistencia');
		$url=base_url('/operations/?module=eventos&event='.$uuid.'&participant='.$participant);
		return ['image'=>(new QRCode(['outputInterface'=>QRGdImagePNG::class,'outputBase64'=>true,'scale'=>4]))->render($url),'url'=>$url];
	}
}
