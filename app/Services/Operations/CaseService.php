<?php

declare(strict_types=1);

namespace App\Services\Operations;

use App\Core\HttpError;
use App\Repositories\CommonRepository;
use App\Services\Common\ApprovalService;
use App\Services\Common\Values;

class CaseService extends BaseService
{
	public function __construct(CommonRepository $repository,private string $kind) { Catalog::choice($kind,['peticiones','incidencias']); parent::__construct($repository); }
	protected function entity(): string { return $this->kind; }
    public function listing(array $filters): array
    {
        return (new RecordQuery($this->repository,$this->kind))->listing($filters);
    }

    private function priority(string $code): int
    {
        return (int)($this->repository->one('SELECT id FROM tareas_prioridades WHERE codigo=? AND activo=1',[$code])['id']
            ?? throw new \InvalidArgumentException('Prioridad inválida.'));
    }

    private function municipality(mixed $reference): ?array
    {
        if ($reference === null || $reference === '') return null;
        return $this->repository->one("SELECT m.id,CONCAT_WS(', ',m.municipio,e.estado) nombre
            FROM municipios m JOIN estados e ON e.id=m.estado WHERE m.id=?",[Values::integer($reference)])
            ?? throw new \InvalidArgumentException('Selecciona un municipio del catálogo.');
    }

	public function create(array $data): array
	{
		$entity=$this->kind; $process=$this->context->process($data['process'] ?? null); $context=$this->context->require($entity,$process,$entity.'.crear');
		return $this->repository->transaction(function() use($entity,$process,$context,$data) {
			$instant = OperationalTime::now();
			$category=(new CaseCategories($this->repository))->resolve($entity,$process,$data,instant:$instant);
			$person=$this->personReference($data['person'] ?? null,$entity.'.crear',$process);
			$responsible=$this->personReference($data['responsible'] ?? null,$entity.'.crear',$process);
            $priority = $this->priority($data['priority'] ?? 'NORMAL');
            $location = new RecordLocation($this->repository,$entity);
			$record=['organizacion'=>$context['organization'],'proceso'=>$process,'persona'=>$person['id'] ?? null,'descripcion'=>Values::text($data['description'] ?? null,10000),'categoria'=>Values::text($data['category'] ?? 'General',100),'prioridad'=>$priority,'responsable'=>$responsible['id'] ?? null,'estado'=>'abierta','folio'=>$this->repository->folio($context['organization'],$entity,$instant),'requiere_validacion'=>Values::integer($data['validation'] ?? 0,0,1),'permite_pdf'=>Values::integer($data['allow_pdf'] ?? 0,0,1)];
			$record['titulo'] = Values::text($data['title'] ?? '',180,true) ?: null;
            $record['lugar'] = $location->place($data);
            $record['municipio_procedencia'] = $this->municipality($data['origin_municipality'] ?? null)['id'] ?? null;
            $record['fecha_utc'] = $instant;
            if ($entity==='peticiones') {
                $record['capturado_por']=$context['actor']; $record['fecha']=OperationalTime::local($instant);
				$record['solicitante_externo']=$person===null ? Values::text($data['external_name'] ?? null,180) : null;
				$record['contacto_externo']=$person===null ? Values::text($data['external_contact'] ?? '',150,true) : null;
			} else {
				$record['tipo']=$this->repository->one('SELECT id FROM incidencias_tipos WHERE codigo=? AND activo=1',[$data['type'] ?? 'OTRA'])['id'] ?? throw new \InvalidArgumentException('Tipo de incidencia inválido.');
				$record['estatus']=1; $record['reportado_por']=$context['actor']; $record['f_reporte']=OperationalTime::local($instant);
				$event=($data['event'] ?? '')!=='' ? $this->context->record('eventos',$data['event'],'eventos.ver') : null;
				if ($event!==null && (int) $event['proceso']!==$process) throw new HttpError('El evento corresponde a otra elección.',422);
				$record['evento']=$event['id'] ?? null;
			}
			$row=$this->newRow($entity,[...$record,...$category],'',$instant);
            $location->save($row,$data,$row['lugar'],$instant);
			foreach (Catalog::list($data['related_people'] ?? []) as $reference) {
				$related=$this->context->person($reference,$entity.'.crear',$process);
				$this->repository->execute('INSERT IGNORE INTO operaciones_personas (entidad,registro,persona) VALUES (?,?,?)',[$entity,$row['id'],$related['id']]);
			}
			if (($data['approver'] ?? '')!=='') {
				$approver=$this->context->approver($entity,$row,$entity.'.validar',$data['approver']);
				$this->repository->execute("UPDATE $entity SET aprobador=? WHERE id=?",[$approver,$row['id']]);
			}
			return ['uuid'=>$row['uuid'],'folio'=>$row['folio']];
		});
	}
	public function detail(string $uuid): array
	{
		$process = $this->context->process();
        $row = $this->context->record($this->kind,$uuid,$this->kind.'.ver',null,false,$process); $row['permisos_capturista']=$row['permisos_capturista']===null ? null : json_decode($row['permisos_capturista'],true);
		$category=$row['categoria_id'] ? $this->repository->one('SELECT uuid,nombre FROM casos_categorias WHERE id=?',[$row['categoria_id']]) : null;
		$row['categoria_uuid']=$category ? Values::uuidText($category['uuid']) : null;$row['categoria_nombre']=$category['nombre'] ?? $row['categoria'];
		$row['approval_uuid']=$row['aprobacion'] ? Values::uuidText($this->repository->one('SELECT uuid FROM aprobaciones WHERE id=?',[$row['aprobacion']])['uuid']) : null;
        foreach (['persona','responsable'] as $field) {
            $person = $row[$field] === null ? null : $this->repository->one(
                "SELECT uuid,CONCAT_WS(' ',nombre,paterno,materno) nombre FROM personas WHERE id=? AND organizacion=?",
                [$row[$field],$row['organizacion']]);
            $row[$field.'_nombre'] = $person['nombre'] ?? null;
        }
        $row['person_card'] = $this->personCard($row['persona'],$process);
        $row['origin_municipality'] = $this->municipality($row['municipio_procedencia']);
        unset($row['municipio_procedencia']);
        $row['site'] = (new RecordLocation($this->repository,$this->kind))->read((int)$row['id']);
        $actions = ['editar','comentar','transferir','cerrar','cancelar','validar'];
        $access = $this->context->require($this->kind,$process,$this->kind.'.ver');
        $row['actions'] = $access['effective']['super'] ? array_fill_keys($actions,true) : $this->actions($uuid,$actions);
        if (!array_filter($row['actions'],static fn($allowed,$action)=>$allowed && $action !== 'cancelar',ARRAY_FILTER_USE_BOTH)) {
            unset($row['contacto_externo']);
        }
        $row['options'] = (new RecordQuery($this->repository,$this->kind))->choices($process,'ver');
        $row['priority'] = $this->repository->one('SELECT codigo,prioridad FROM tareas_prioridades WHERE id=?',[$row['prioridad']]);
        $row['type'] = $this->kind === 'incidencias' ? $this->repository->one('SELECT tipo FROM incidencias_tipos WHERE id=?',[$row['tipo']])['tipo'] : null;
        $date = Catalog::entity($this->kind)['date'];
        $row[$date] = OperationalTime::local($row['fecha_utc'],$row[$date]);
        $row['fecha_utc'] = OperationalTime::iso($row['fecha_utc']);
        if ($this->kind === 'incidencias') {
            $row['resolucion_utc'] = $row['estado'] === 'cerrada' ? $this->repository->one(
                "SELECT MIN(fecha_utc) AS cierre FROM operaciones_historial
                WHERE entidad='incidencias' AND registro=? AND estado_resultante='cerrada'
                    AND accion IN ('solicitar_cierre','validacion')",[$row['id']])['cierre'] : null;
            $row = OperationalTime::present($row,['f_resolucion'=>'resolucion_utc']);
        }
		$row['capturista_nombre']=$this->repository->one('SELECT nombre FROM usuarios WHERE id=?',[$row[Catalog::entity($this->kind)['creator']]])['nombre'];
		return $row;
	}
	public function update(string $uuid,array $data): void
	{
		$entity=$this->kind;
		$this->repository->transaction(function() use($entity,$uuid,$data) {
			$row=$this->context->record($entity,$uuid,$entity.'.editar',null,true,$this->context->process()); $this->context->version($row,$data);
			if (in_array($row['estado'],['cerrada','cancelada','validacion'],true)) throw new HttpError('Resuelve la validación o revisa el cierre antes de editar.',409);
			$instant = OperationalTime::now();
			$changes=['descripcion'=>Values::text($data['description'] ?? $row['descripcion'],10000),...(new CaseCategories($this->repository))->resolve($entity,(int)$row['proceso'],$data,$row,$instant)];
            if (isset($data['state'])) $changes['estado'] = Catalog::choice($data['state'],['abierta','en_atencion','correccion']);
            if (isset($data['priority'])) $changes['prioridad'] = $this->priority($data['priority']);
            if ($entity === 'incidencias' && isset($data['type'])) {
                $current = $this->repository->one('SELECT codigo FROM incidencias_tipos WHERE id=?',[$row['tipo']])['codigo'];
                if ($current !== $data['type']) $changes['tipo'] = $this->repository->one(
                    'SELECT id FROM incidencias_tipos WHERE codigo=? AND activo=1',[$data['type']])['id']
                    ?? throw new \InvalidArgumentException('Tipo de incidencia inválido.');
            }
            if (isset($data['title'])) $changes['titulo'] = Values::text($data['title'],180,true) ?: null;
            $location = new RecordLocation($this->repository,$entity);
            $changes['lugar'] = $location->place($data,$row['lugar']);
            if (array_key_exists('origin_municipality',$data)) {
                $changes['municipio_procedencia'] = $this->municipality($data['origin_municipality'])['id'] ?? null;
            }
            $location->save($row,$data,$changes['lugar'],$instant);
            $this->repository->updateRecord($entity,(int)$row['id'],$changes);
            $fields = array_intersect_key($row,$changes+['estado'=>null]);
            $changes['estado'] ??= $row['estado'];
            if (array_key_exists('location',$data)) $changes['ubicacion_actualizada'] = true;
            $this->context->history($entity,$row,'editar',Values::text($data['reason'] ?? '',4000,true),$fields,$changes,$instant);
		});
	}
	public function reassign(string $uuid,array $data): void
	{
		$entity=$this->kind;
		$this->repository->transaction(function() use($entity,$uuid,$data) {
			$row=$this->context->record($entity,$uuid,$entity.'.transferir',null,true,$this->context->process()); $this->context->version($row,$data);
			if (in_array($row['estado'],['cerrada','cancelada'],true)) throw new HttpError('El registro está cerrado.',409);
			$person=$this->context->person($data['responsible'] ?? null,$entity.'.transferir',(int) $row['proceso']);
			$permissions=$data['retained'] ?? ['ver'=>true]; if (!is_array($permissions) || count($permissions)>5) throw new \InvalidArgumentException('Permisos conservados inválidos.');
			$clean=[];
			foreach ($permissions as $action=>$value) {
				Catalog::choice($action,['ver','comentar','editar','transferir','cancelar']); $enabled=Values::integer($value,0,1)===1;
				if ($enabled) $this->context->record($entity,(int) $row['id'],$entity.'.'.$action);
				$clean[$action]=$enabled;
			}
			$reason=Values::text($data['reason'] ?? null,500);
			if ($row['aprobacion']!==null) (new ApprovalService($this->repository))->withdrawForResource((int) $row['aprobacion'],$entity,(int) $row['id'],$entity.'.transferir','Reasignación: '.$reason);
			$this->repository->updateRecord($entity,(int) $row['id'],['responsable'=>$person['id'],'permisos_capturista'=>Values::json($clean),'aprobador'=>null,'estado'=>'en_atencion','aprobacion'=>null]);
			$this->context->history($entity,$row,'reasignar',$reason,['responsable'=>$row['responsable'],'estado'=>$row['estado']],['responsable'=>$person['id'],'permisos_capturista'=>$clean,'estado'=>'en_atencion']);
		});
	}
	public function close(string $uuid,array $data): array
	{
		$entity=$this->kind;
		return $this->repository->transaction(function() use($entity,$uuid,$data) {
			$row=$this->context->record($entity,$uuid,$entity.'.cerrar',null,true,$this->context->process()); $this->context->version($row,$data);
			if (in_array($row['estado'],['cerrada','cancelada','validacion'],true)) throw new HttpError('El registro está cerrado o pendiente de validación.',409);
			$reason=Values::text($data['resolution'] ?? null,4000);
			$instant = OperationalTime::now();
            $changes=['resolucion'=>$reason,'estado'=>'cerrada']; $approval=null;
			if ((int) $row['requiere_validacion']) {
				$reference=$data['approver'] ?? ($row['aprobador'] ? Values::uuidText($this->repository->one('SELECT uuid FROM usuarios WHERE id=?',[$row['aprobador']])['uuid']) : null);
				$approver=$this->context->approver($entity,$row,$entity.'.validar',$reference);
				$approval=(new ApprovalService($this->repository))->create((int) $row['organizacion'],(int) $row['proceso'],$entity,(int) $row['id'],$this->context->actor(),[$approver],['version'=>(int) $row['version']+1,'responsable'=>$row['responsable']],['titulo'=>$row['folio'],'operacion'=>'Validar cierre']);
				$changes['estado']='validacion'; $changes['aprobacion']=$this->repository->one('SELECT id FROM aprobaciones WHERE uuid=?',[Values::binary($approval)])['id'];
			} elseif ($entity==='incidencias') { $changes['f_resolucion']=OperationalTime::local($instant); $changes['estatus']=4; }
			$this->repository->updateRecord($entity,(int) $row['id'],$changes); $this->context->history($entity,$row,'solicitar_cierre',$reason,['estado'=>$row['estado']],['estado'=>$changes['estado']],$instant);
			return ['state'=>$changes['estado'],'approval'=>$approval];
		});
	}
	public function cancel(string $uuid,array $data): void
	{
		$entity=$this->kind;
		$this->repository->transaction(function() use($entity,$uuid,$data) {
			$row=$this->context->record($entity,$uuid,$entity.'.cancelar',null,true,$this->context->process()); $this->context->version($row,$data);
			if ($row['estado']==='cerrada' || $row['estado']==='cancelada') throw new HttpError('El registro ya terminó.',409);
			if ($row['aprobacion']!==null) throw new HttpError('Cancela la validación pendiente antes de cancelar el registro.',409);
			$this->repository->updateRecord($entity,(int) $row['id'],['estado'=>'cancelada']); $this->context->history($entity,$row,'cancelar',Values::text($data['reason'] ?? null,500),['estado'=>$row['estado']],['estado'=>'cancelada']);
		});
	}
}
