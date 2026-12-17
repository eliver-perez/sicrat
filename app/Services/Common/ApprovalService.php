<?php

declare(strict_types=1);

namespace App\Services\Common;

use App\Core\Auth;
use App\Core\HttpError;
use App\Core\Pagination;
use App\Repositories\CommonRepository;
use App\Services\Operations\OperationalTime;

class ApprovalService
{
	public function __construct(private CommonRepository $repository,private ?ResourceRegistry $owners = null) { $this->owners ??= new ResourceRegistry($repository); }
	// Punto de integración interno: cada módulo entrega pasos explícitos y su snapshot, después de validar su regla.
	public function create(int $organization,?int $process,string $entity,int $record,int $requester,array $approvers,array $snapshot,array $information = [],?string $expires = null,?string $instant = null): string
	{
		$this->owners->authorize($entity,$record,$organization,$process,'write',$requester);
		if (count($approvers)<1 || count($approvers)>20) throw new \InvalidArgumentException('Se requieren entre uno y veinte pasos.');
		$access = new Access($this->repository);
		foreach ($approvers as $approver) {
			$access->context($organization,$process,'aprobaciones.resolver',Values::integer($approver));
			$this->owners->authorize($entity,$record,$organization,$process,'read',(int) $approver,'aprobaciones.resolver');
		}
		$deadline = $expires === null ? null : OperationalTime::utc($expires);
		return $this->repository->transaction(function () use ($organization,$process,$entity,$record,$requester,$approvers,$snapshot,$information,$expires,$deadline,$instant) {
			$instant ??= OperationalTime::now();
			if ($deadline !== null && $deadline <= $instant) throw new \InvalidArgumentException('Caducidad inválida.');
			$uuid = Values::uuid();
			$id=$this->repository->insert('INSERT INTO aprobaciones (uuid,organizacion,proceso,entidad,entidad_id,solicitante,regla,informacion,fecha,fecha_utc,vence_en,vence_utc) VALUES (?,?,?,?,?,?,?,?,?,?,?,?)',[Values::binary($uuid),$organization,$process,Values::text($entity,80),$record,$requester,Values::json(Sanitizer::clean($snapshot)),Values::json(Sanitizer::clean($information)),OperationalTime::local($instant),$instant,$expires,$deadline]);
			foreach (array_values($approvers) as $position=>$approver) $this->repository->execute('INSERT INTO aprobaciones_pasos (aprobacion,orden,aprobador) VALUES (?,?,?)',[$id,$position+1,$approver]);
			(new AuditService($this->repository))->record($organization,$process,'solicitar','aprobaciones',$id,null,['pasos'=>count($approvers),'regla'=>$snapshot],[], $requester,$instant);
			return $uuid;
		});
	}
	private function view(array $row,int $actor): void
	{
		(new Access($this->repository))->context((int) $row['organizacion'],$row['proceso']===null ? null : (int) $row['proceso'],'aprobaciones.ver',$actor);
		$isParticipant=(int) $row['solicitante']===$actor || $this->repository->one('SELECT orden FROM aprobaciones_pasos WHERE aprobacion=? AND aprobador=?',[$row['id'],$actor]);
		if (!$isParticipant) (new Access($this->repository))->broad((int) $row['organizacion'],$row['proceso']===null ? null : (int) $row['proceso'],'aprobaciones.ver',$actor);
		$this->owners->authorize($row['entidad'],(int) $row['entidad_id'],(int) $row['organizacion'],$row['proceso']===null ? null : (int) $row['proceso'],'read',$actor,'aprobaciones.ver');
	}
	public function detail(string $uuid): array
	{
		$row=$this->repository->one('SELECT * FROM aprobaciones WHERE uuid=?',[Values::binary($uuid)]) ?? throw new HttpError('Solicitud no disponible.',404);
		$this->view($row,(new Access($this->repository))->actor());
		$row['uuid']=$uuid; $row['regla']=json_decode($row['regla'],true); $row['informacion']=json_decode($row['informacion'] ?? 'null',true);
		$row['steps']=$this->repository->rows('SELECT s.orden,s.aprobador,u.nombre aprobador_nombre,s.estado,s.resuelto_por,s.motivo,s.fecha,s.fecha_utc FROM aprobaciones_pasos s JOIN usuarios u ON u.id=s.aprobador WHERE s.aprobacion=? ORDER BY s.orden',[$row['id']]);
		$row['can_resolve'] = $row['estado'] === 'pendiente' && !ApprovalState::expired($row, OperationalTime::now());
		foreach ($row['steps'] as &$step) self::presentTime($step, ['fecha'=>'fecha_utc']);
		self::presentTime($row, ['fecha'=>'fecha_utc','vence_en'=>'vence_utc','resuelta_en'=>'resuelta_utc']);
		return $row;
	}
	// Todos los consumidores bloquean primero el recurso, luego la solicitud y sus pasos.
	private function locked(string $uuid): array
	{
		$row=$this->repository->one('SELECT * FROM aprobaciones WHERE uuid=?',[Values::binary($uuid)]) ?? throw new HttpError('Solicitud no disponible.',404);
		$this->owners->lock($row['entidad'],(int) $row['entidad_id']);
		return $this->repository->one('SELECT * FROM aprobaciones WHERE id=? FOR UPDATE',[$row['id']]);
	}
	public function resolve(string $uuid,bool $approved,string $reason): void
	{
		$actor=(new Access($this->repository))->actor(); $reason=Values::text($reason,500);
		$this->repository->transaction(function () use ($uuid,$approved,$reason,$actor) {
			$row=$this->locked($uuid);
			ApprovalState::pending($row['estado']);
			$process=$row['proceso']===null ? null : (int) $row['proceso'];
			$effective=(new Access($this->repository))->context((int) $row['organizacion'],$process,'aprobaciones.resolver',$actor);
			$this->owners->authorize($row['entidad'],(int) $row['entidad_id'],(int) $row['organizacion'],$process,'read',$actor,'aprobaciones.resolver');
			$step=$this->repository->one("SELECT * FROM aprobaciones_pasos WHERE aprobacion=? AND estado='pendiente' ORDER BY orden LIMIT 1 FOR UPDATE",[$row['id']]);
			ApprovalState::resolver((int) $step['aprobador'],$actor,$effective['super']);
			$instant = OperationalTime::now();
			if (ApprovalState::expired($row, $instant)) throw new HttpError('La solicitud ha expirado.',409);
			$state=ApprovalState::decision($approved);
			$this->repository->execute('UPDATE aprobaciones_pasos SET estado=?,resuelto_por=?,motivo=?,fecha=?,fecha_utc=? WHERE aprobacion=? AND orden=?',[$state,$actor,$reason,OperationalTime::local($instant),$instant,$row['id'],$step['orden']]);
			$pending=$this->repository->one("SELECT orden FROM aprobaciones_pasos WHERE aprobacion=? AND estado='pendiente' LIMIT 1",[$row['id']]);
			if (!$approved || !$pending) {
				$this->settle($row,$state,$instant,$actor);
			}
			(new AuditService($this->repository))->record((int) $row['organizacion'],$process,$approved ? 'aprobar' : 'rechazar','aprobaciones',(int) $row['id'],['estado'=>'pendiente'],['estado'=>$pending && $approved ? 'pendiente' : $state,'paso'=>$step['orden'],'motivo'=>$reason],[],$actor,$instant);
		});
	}
	public function cancel(string $uuid,string $reason): void
	{
		$actor=(new Access($this->repository))->actor();
		$this->repository->transaction(function () use ($uuid,$reason,$actor) {
			$row=$this->locked($uuid);
			$this->view($row,$actor); ApprovalState::pending($row['estado']);
			if ((int) $row['solicitante']!==$actor) (new Access($this->repository))->super($actor);
			$instant = OperationalTime::now();
			$this->settle($row,'cancelada',$instant,$actor);
			(new AuditService($this->repository))->record((int) $row['organizacion'],$row['proceso']===null ? null : (int) $row['proceso'],'cancelar','aprobaciones',(int) $row['id'],null,['motivo'=>Values::text($reason,500)],[],$actor,$instant);
		});
	}
	// Integración interna: una reasignación autorizada retira el cierre pendiente antes de cambiar responsable.
	public function withdrawForResource(int $id,string $entity,int $record,string $permission,string $reason): void
	{
		$actor=(new Access($this->repository))->actor();
		$this->repository->transaction(function() use($id,$entity,$record,$permission,$reason,$actor) {
			$row=$this->repository->one('SELECT * FROM aprobaciones WHERE id=? AND entidad=? AND entidad_id=? FOR UPDATE',[$id,$entity,$record]) ?? throw new HttpError('Solicitud no disponible.',404);
			ApprovalState::pending($row['estado']);
			$this->owners->authorize($entity,$record,(int) $row['organizacion'],$row['proceso']===null ? null : (int) $row['proceso'],'write',$actor,$permission);
			$instant = OperationalTime::now();
			$this->settle($row,'cancelada',$instant,$actor);
			(new AuditService($this->repository))->record((int) $row['organizacion'],$row['proceso']===null ? null : (int) $row['proceso'],'cancelar','aprobaciones',$id,null,['motivo'=>Values::text($reason,500),'origen'=>'reasignacion'],[],$actor,$instant);
		});
	}
	public function expire(?\DateTimeImmutable $now = null): int
	{
		$instant = OperationalTime::now($now);
		$rows=$this->repository->rows("SELECT uuid FROM aprobaciones WHERE estado='pendiente'
			AND (vence_utc<=? OR (vence_utc IS NULL AND vence_en<=?)) ORDER BY id LIMIT 100",[$instant,ApprovalState::legacyClock($instant)]);
		$expired = 0;
		foreach ($rows as $candidate) {
			$expired += $this->repository->transaction(function () use ($candidate,$instant): int {
				$row=$this->locked(Values::uuidText($candidate['uuid']));
				if ($row['estado']!=='pendiente' || !ApprovalState::expired($row,$instant)) return 0;
				$this->settle($row,'expirada',$instant,(int) $row['solicitante']);
				(new AuditService($this->repository))->record((int) $row['organizacion'],$row['proceso']===null ? null : (int) $row['proceso'],'expirar','aprobaciones',(int) $row['id'],instant:$instant);
				return 1;
			});
		}
		return $expired;
	}
	private function settle(array $row,string $state,string $instant,int $actor): void
	{
		$this->repository->execute('UPDATE aprobaciones SET estado=?,resuelta_en=?,resuelta_utc=? WHERE id=?',[$state,OperationalTime::local($instant),$instant,$row['id']]);
		$this->owners->decision([...$row,'resuelta_utc'=>$instant],$state,$actor);
	}
	private static function presentTime(array &$row,array $columns): void
	{
		foreach ($columns as $display=>$canonical) {
			$row[$display] = OperationalTime::local($row[$canonical],$row[$display]);
			$row[$canonical] = OperationalTime::iso($row[$canonical]);
		}
	}
	public function listing(array $filters): array
	{
		$actor=(new Access($this->repository))->actor(); $process=Auth::processId(); $organization=Auth::organizationId();
		if ($organization===null) { (new Access($this->repository))->super(); $where='1=1'; $params=[]; }
		else { (new Access($this->repository))->context($organization,$process,'aprobaciones.ver'); $where='organizacion=?'; $params=[$organization]; }
		// El listado siempre se restringe a participantes; el detalle puede autorizar administradores de alcance amplio.
		if (!Auth::isSuperAdmin()) { $where.=' AND (solicitante=? OR EXISTS (SELECT 1 FROM aprobaciones_pasos s WHERE s.aprobacion=a.id AND s.aprobador=?))'; $params[]=$actor; $params[]=$actor; }
		if ($process!==null) { $where.=' AND proceso=?'; $params[]=$process; }
		if (!Auth::isSuperAdmin()) {
			[$scope,$scopeParameters]=$this->owners->listingPredicate($process,$actor,'aprobaciones.ver');
			$where.=" AND ($scope)"; $params=[...$params,...$scopeParameters];
		}
		$limit=Pagination::limit($filters['limit'] ?? 25); $offset=Pagination::offset($filters['offset'] ?? 0);
		$rows=$this->repository->rows("SELECT id,uuid,estado,entidad,entidad_id,fecha,fecha_utc,solicitante,
			(SELECT TRIM(CONCAT_WS(' ',u.nombre,u.paterno,u.materno)) FROM usuarios u WHERE u.id=a.solicitante) solicitante_nombre
			FROM aprobaciones a WHERE $where ORDER BY id DESC LIMIT ".($limit+1).' OFFSET '.$offset,$params);
		foreach ($rows as &$row) {
			$row['uuid']=Values::uuidText($row['uuid']);
			self::presentTime($row,['fecha'=>'fecha_utc']);
		}
		return ['rows'=>array_slice($rows,0,$limit),'pagination'=>Pagination::response($rows,$limit,$offset)];
	}
}
