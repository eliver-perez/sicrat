<?php

declare(strict_types=1);

namespace App\Services\Operations;

use App\Core\HttpError;
use App\Repositories\CommonRepository;
use App\Repositories\OperationsRepository;
use App\Repositories\ScopeRepository;
use App\Services\Common\ExportRegistry;
use App\Services\Common\Values;

final class Exports
{
	public const TYPES=['interacciones','encuestas_resultados','tareas','metas','eventos','asistencias','peticiones','incidencias','transporte'];
	public static function register(ExportRegistry $registry,CommonRepository $repository): void
	{
		$definitions=[
			'interacciones'=>['Interacciones',['Fecha','Tipo','Responsable del registro','Estado']],
			'encuestas_resultados'=>['Resultados_de_encuesta',['Encuesta','Versión','Desde','Hasta','Capturas','Pregunta','Respuestas válidas','Omitidas','Opción','Conteo','Porcentaje']],
			'tareas'=>['Tareas',['Título','Modalidad','Estado','Inicio','Fecha límite','Completadas','Total']],
			'metas'=>['Metas',['Título','Indicador','Origen','Inicio','Fin','Objetivo','Avance']],
			'eventos'=>['Eventos',['Evento','Tipo','Inicio','Lugar','Control de participantes','Estado','Conteo agregado']],
			'asistencias'=>['Asistencias',['Evento','Nombre','Estado','Fecha de asistencia']],
			'peticiones'=>['Peticiones',['Folio','Categoría','Prioridad','Responsable','Estado','Fecha']],
			'incidencias'=>['Incidencias',['Folio','Tipo','Categoría','Prioridad','Responsable','Estado','Fecha']],
			'transporte'=>['Logistica_de_transporte',['Código','Persona','Necesidad','Coordinador','Proveedor','Observaciones']],
		];
		foreach ($definitions as $type=>[$title,$columns]) $registry->register($type,$title,$columns,static fn($context)=>self::rows(new OperationsRepository($repository->connection()),$type,$context),false);
	}
	public static function filters(string $type,array $filters): array
	{
		if (!in_array($type,self::TYPES,true)) return [];
        if (RecordQuery::supports($type)) return RecordQuery::filters($filters);
		$clean=[];
		if ($type==='transporte') {
			if (($filters['structure'] ?? '')!=='') $clean['structure']=Values::uuidText(Values::binary($filters['structure']));
			if (($filters['section_number'] ?? '')!=='') $clean['section_number']=TransportService::sectionNumber($filters['section_number']);
			if (($filters['coordination'] ?? '')!=='') $clean['coordination']=Catalog::choice($filters['coordination'],['pendiente','coordinada']);
			if (($filters['coordinator'] ?? '')!=='') {
				$clean['coordinator']=$filters['coordinator']==='none' ? 'none' : Values::uuidText(Values::binary($filters['coordinator']));
			}
		}
        if ($type === 'asistencias') {
            if (!empty($filters['event'])) $clean['event'] = Values::uuidText(Values::binary($filters['event']));
            if (!empty($filters['participant_state'])) $clean['participant_state'] = Catalog::choice($filters['participant_state'],EventParticipants::STATES);
            if (!empty($filters['participant_kind'])) $clean['participant_kind'] = Catalog::choice($filters['participant_kind'],['internal','external']);
            if (!empty($filters['participant_search'])) $clean['participant_search'] = Values::text($filters['participant_search'],150);
        }
		if ($type==='encuestas_resultados') $clean['survey']=Values::uuidText(Values::binary($filters['survey'] ?? null));
		foreach (['from','to'] as $date) if (($filters[$date] ?? '')!=='') $clean[$date]=Values::date($filters[$date]);
		if (($filters['state'] ?? '')!=='') $clean['state']=Values::text($filters['state'],24);
		return $clean;
	}
	private static function personScope(OperationsRepository $repository,int $process,string $permission,int $actor): array
	{
		$effective=(new \App\Repositories\PermissionRepository($repository->connection()))->require($actor,$permission,$process);
		if ($effective['super'] || array_intersect(['organizacion','eleccion'],$effective['scopes'][$permission])!==[]) return ['1=1',[]];
		return (new ScopeRepository($repository->connection()))->predicate($permission,$process,'p',$actor);
	}
	public static function rows(OperationsRepository $repository,string $type,array $context): iterable
	{
		if ($context['process']===null) throw new \InvalidArgumentException('Selecciona una elección para exportar operación.');
		$process=(int) $context['process']; $actor=(int) $context['actor']; $guard=new Context($repository);
		$entity=$type==='asistencias' ? 'eventos' : ($type==='encuestas_resultados' ? 'encuestas' : $type);
		$business=$type==='encuestas_resultados' ? 'encuestas.ver_resultados' : Catalog::entity($entity)['permission'].'.ver';
		$guard->require($entity,$process,$business,$actor);
		$extra=$context['scope_permission'] ?? 'exportaciones.generar'; $filters=$context['filters'];
        if (RecordQuery::supports($type)) {
            if ((int)$guard->require($type,$process,$business,$actor)['organization'] !== (int)$context['organization']) {
                throw new HttpError('Contexto de exportación no disponible.',404);
            }
            [$from,$args] = (new RecordQuery($repository,$type))->criteria($filters,$process,$actor,$extra);
            $date = Catalog::entity($type)['date'];
            $columns = match ($type) {
                'interacciones'=>"r.$date fecha,t.tipo,u.nombre registrador,r.estado",
                default=>'r.folio,'.($type === 'incidencias' ? 't.tipo,' : '').
                    "COALESCE(c.nombre,r.categoria) categoria,pr.prioridad,
                    TRIM(CONCAT_WS(' ',resp.nombre,resp.paterno,resp.materno)) responsable,r.estado,r.$date fecha",
            };
            $last = 0;
            do {
                $rows = $repository->rows("SELECT r.id source_id,$columns,r.fecha_utc $from AND r.id>? ORDER BY r.id LIMIT 250",[...$args,$last]);
                foreach ($rows as $row) {
                    $last = (int)$row['source_id'];
                    $row['fecha'] = OperationalTime::local($row['fecha_utc'],$row['fecha']);
                    $row['estado'] = self::label($row['estado']);
                    unset($row['fecha_utc']);
                    yield $row;
                }
            } while (count($rows) === 250);
            return;
        }
		if ($type==='encuestas_resultados') {
			$survey=$repository->raw('encuestas',$filters['survey']);
			if ((int) $survey['proceso']!==$process || (int) $survey['organizacion']!==$context['organization']) throw new HttpError('La encuesta pertenece a otro contexto de exportación.',404);
            $result = (new SurveyService($repository))->results($filters['survey'],$filters,$extra);
            $index = 0;
            foreach ($result['periods'] as $period) {
                foreach ($period['questions'] as $question) {
                    $values = $question['values'] ?: [['label'=>$question['reserved'] ? 'Reservado' : 'Resumen','count'=>null,'percent'=>null]];
                    foreach ($values as $value) yield ['source_id'=>$result['signature'].':'.++$index,
                        'encuesta'=>$result['survey'],'version'=>$result['version'],'desde'=>$period['from'],'hasta'=>$period['to'],
                        'capturas'=>$period['responses'],'pregunta'=>$question['title'],'validas'=>$question['answered'],'omitidas'=>$question['omitted'],
                        'opcion'=>$value['label'],'cantidad'=>$value['count'],'porcentaje'=>$value['percent']];
                }
            }
			return;
		}
		if ($type==='transporte') {
			[$where,$scopeParams]=(new TransportService($repository))->criteria([...$filters,'process'=>$process],$actor); [$export,$exportParams]=self::personScope($repository,$process,$extra,$actor);
			$sql="SELECT pp.id source_id,p.codigo_persona,CONCAT_WS(' ',p.nombre,p.paterno,p.materno) persona,pp.necesidad_transporte necesidad,CONCAT_WS(' ',co.nombre,co.paterno,co.materno) coordinador,COALESCE(NULLIF(t.proveedor_externo,''),CONCAT_WS(' ',provider.nombre,provider.paterno,provider.materno)) proveedor,t.observaciones_logisticas FROM personas_procesos pp JOIN personas p ON p.id=pp.persona LEFT JOIN transporte t ON t.persona_proceso=pp.id LEFT JOIN personas co ON co.id=t.coordinador LEFT JOIN personas provider ON provider.id=t.proveedor WHERE ($where) AND ($export)";
			$params=[...$scopeParams,...$exportParams]; $source='pp.id';
		} else {
			[$where,$params]=$guard->predicate($entity,$process,$business,$actor); [$extraScope,$extraParams]=$guard->predicate($entity,$process,$extra,$actor); $where.=" AND ($extraScope)"; $params=[...$params,...$extraParams];
			if (($filters['search'] ?? '')!=='') { $where.=' AND (r.'.Catalog::entity($entity)['name'].' LIKE ?'.(in_array($entity,['peticiones','incidencias'],true) ? ' OR r.folio LIKE ?' : '').')'; $params[]='%'.$filters['search'].'%'; if (in_array($entity,['peticiones','incidencias'],true)) $params[]='%'.$filters['search'].'%'; }
			if (($filters['state'] ?? '')!=='') { $where.=' AND '.($entity==='eventos' ? EventService::stateSql() : 'r.estado').'=?'; $params[]=$filters['state']; }
			$end = match($type) {
				'tareas'=>'COALESCE(r.fecha_limite,r.fecha_inicio)',
				'metas'=>'r.fecha_fin',
				default=>null,
			};
			$where .= Catalog::period($params,$filters,'r.fecha_inicio',$end);
			$source='r.id';
			$sql=match($type) {
				'tareas'=>"SELECT r.id source_id,r.titulo,r.modalidad,r.estado,r.fecha_inicio,r.fecha_limite FROM tareas r WHERE $where",
				'metas'=>"SELECT r.id source_id,r.uuid,r.titulo,r.indicador,r.origen,r.fecha_inicio,r.fecha_fin,r.cantidad FROM metas r WHERE $where",
				'eventos'=>"SELECT r.id source_id,r.evento,COALESCE(t.nombre,'Histórico') tipo,r.fecha_inicio,r.lugar,r.control_participantes,".EventService::stateSql()." estado,r.cantidad_asistentes FROM eventos r LEFT JOIN eventos_tipos t ON t.id=r.tipo_operativo WHERE $where",
				'asistencias'=>"SELECT a.id source_id,r.evento,COALESCE(a.nombre_externo,CONCAT_WS(' ',p.nombre,p.paterno,p.materno)) persona,a.estado,a.asistencia_en,a.asistencia_utc,a.fecha_asistencia FROM eventos r JOIN eventos_participantes a ON a.evento=r.id LEFT JOIN personas_procesos pp ON pp.id=a.persona_proceso LEFT JOIN personas p ON p.id=COALESCE(pp.persona,a.persona_directa) WHERE $where",
			};
			if ($type==='asistencias') {
				[$people,$args]=self::personScope($repository,$process,'eventos.ver',$actor); [$exports,$exportArgs]=self::personScope($repository,$process,$extra,$actor);
                if (($filters['event'] ?? '') !== '') {
                    $guard->record('eventos',$filters['event'],$business,$actor,false,$process);
                    $sql .= ' AND r.uuid=?';
                    $params[] = Values::binary($filters['event']);
                }
                if (($filters['participant_state'] ?? '') !== '') {
                    $sql .= ' AND a.estado=?';
                    $params[] = Catalog::choice($filters['participant_state'],EventParticipants::STATES);
                }
                if (($filters['participant_kind'] ?? '') !== '') {
                    $sql .= Catalog::choice($filters['participant_kind'],['internal','external']) === 'internal' ? ' AND p.id IS NOT NULL' : ' AND p.id IS NULL';
                }
                if (($filters['participant_search'] ?? '') !== '') {
                    $sql .= " AND COALESCE(a.nombre_externo,TRIM(CONCAT_WS(' ',p.nombre,p.paterno,p.materno))) LIKE ?";
                    $params[] = '%'.Values::text($filters['participant_search'],150).'%';
                }
                $sql.=" AND ($people) AND ($exports)"; $params=[...$params,...$args,...$exportArgs]; $source='a.id';
			}
		}
		$last=0;
		do {
			$rows=$repository->rows($sql." AND $source>? ORDER BY $source LIMIT 250",[...$params,$last]);
			foreach ($rows as $row) {
				$last=(int) $row['source_id'];
				if ($type==='tareas') {
					$task=$repository->raw('tareas',$last); $progress=(new TaskService($repository))->progress($task); $row['completadas']=$progress['completed']; $row['total']=$progress['total'];
				} elseif ($type==='metas') { unset($row['uuid']); $goal=$repository->raw('metas',$last); $row['indicador']=GoalService::INDICATORS[$goal['indicador']]['label'] ?? $goal['indicador']; $row['avance']=(new GoalService($repository))->progress($goal,$extra); }
                if ($type === 'asistencias') {
                    $row['asistencia_en'] = $row['fecha_asistencia'] ?? OperationalTime::local($row['asistencia_utc'],$row['asistencia_en']);
                    unset($row['asistencia_utc'],$row['fecha_asistencia']);
                }
				foreach (['estado','modalidad','origen','control_participantes','necesidad'] as $field) if (isset($row[$field])) $row[$field]=self::label($row[$field]);
				yield $row;
			}
		} while(count($rows)===250);
	}
	private static function label(string $value): string
	{
		return ['no_definido'=>'No definido','requiere'=>'Requiere transporte','propio'=>'Transporte propio','validacion'=>'Pendiente de validación','correccion'=>'Requiere corrección','asistio'=>'Asistió','no_asistio'=>'No asistió','ninguno'=>'Sin control de participantes','agregado'=>'Conteo agregado','automatica'=>'Calculada automáticamente','manual'=>'Capturada manualmente'][$value] ?? ucfirst(str_replace('_',' ',$value));
	}
}
