<?php

declare(strict_types=1);

namespace App\Services\Operations;

use App\Repositories\OperationsRepository;
use App\Services\Common\Values;

final class RecordQuery
{
    public const ENTITIES = ['peticiones','incidencias','interacciones'];
    public const OPEN = ['abierta','en_atencion','correccion','validacion'];
    public const LABELS = ['abierta'=>'Abierta','en_atencion'=>'En atención','correccion'=>'Requiere corrección',
        'validacion'=>'Pendiente de validación','cerrada'=>'Cerrada','cancelada'=>'Cancelada','registrada'=>'Registrada'];

    private Context $context;
    private array $definition;

    public function __construct(private OperationsRepository $repository, private string $entity)
    {
        Catalog::choice($entity,self::ENTITIES);
        $this->definition = Catalog::entity($entity);
        $this->context = new Context($repository);
    }

    public static function supports(string $entity): bool
    {
        return in_array($entity,self::ENTITIES,true);
    }

    public function canSearchPerson(int $process, ?int $actor = null): bool
    {
        $permission = $this->entity.'.ver';
        $context = $this->context->require($this->entity,$process,$permission,$actor);
        return $this->context->broad($context,$permission)
            && ($context['effective']['super'] || array_intersect(['eleccion','organizacion'],$context['effective']['scopes']['personas.ver'] ?? []));
    }

    public static function filters(array $filters): array
    {
        $clean = [];
        foreach (['search'=>150,'requester'=>150,'state'=>24,'priority'=>30] as $name=>$length) {
            if (($filters[$name] ?? '') !== '') $clean[$name] = Values::text($filters[$name],$length);
        }
        foreach (['from','to'] as $name) {
            if (($filters[$name] ?? '') !== '') $clean[$name] = Values::date($filters[$name]);
        }
        if (isset($clean['from'],$clean['to']) && $clean['from'] > $clean['to']) {
            throw new \InvalidArgumentException('La fecha final debe ser igual o posterior a la inicial.');
        }
        foreach (['person','responsible','recorder'] as $name) {
            if (($filters[$name] ?? '') === '') continue;
            $value = $filters[$name];
            $clean[$name] = $name === 'responsible' && $value === 'none' ? $value
                : ($name === 'person' && (is_int($value) || (is_string($value) && ctype_digit($value)))
                    ? Values::integer($value) : Values::uuidText(Values::binary($value)));
        }
        foreach (['category','type'] as $name) {
            $value = $filters[$name] ?? [];
            $items = is_array($value) ? Catalog::list(array_values($value),500) : ($value === '' ? [] : [$value]);
            if ($items) $clean[$name] = array_values(array_unique(array_map(
                $name === 'category' ? static fn($uuid)=>Values::uuidText(Values::binary($uuid))
                    : static fn($code)=>Values::text($code,30),$items)));
        }
        return $clean;
    }

    public function criteria(array $filters, int $process, ?int $actor = null, ?string $extra = null): array
    {
        $missing = !empty($filters['without_location']);
        $filters = self::filters($filters);
        $entity = $this->entity;
        $interaction = $entity === 'interacciones';
        $date = $this->definition['date'];
        $creator = $this->definition['creator'];
        [$where,$args] = $this->context->predicate($entity,$process,$entity.'.ver',$actor);
        if ($extra !== null) {
            [$additional,$params] = $this->context->predicate($entity,$process,$extra,$actor);
            $where .= " AND ($additional)";
            array_push($args,...$params);
        }
        $joins = "LEFT JOIN usuarios u ON u.id=r.$creator
            LEFT JOIN operaciones_sedes s ON s.entidad='$entity' AND s.registro=r.id";
        if (!$interaction) {
            $joins .= " LEFT JOIN casos_categorias c ON c.id=r.categoria_id AND c.tipo='$entity'
                LEFT JOIN tareas_prioridades pr ON pr.id=r.prioridad
                LEFT JOIN personas resp ON resp.id=r.responsable AND resp.organizacion=r.organizacion";
        }
        if ($entity !== 'peticiones') {
            $table = $interaction ? 'tipos_interaccion' : 'incidencias_tipos';
            $joins .= " LEFT JOIN $table t ON t.id=r.tipo";
        }
        if (isset($filters['search'])) {
            $where .= $interaction ? ' AND (r.resultado LIKE ? OR r.notas LIKE ?)'
                : ' AND (r.folio LIKE ? OR r.titulo LIKE ? OR r.descripcion LIKE ?)';
            array_push($args,...array_fill(0,$interaction ? 2 : 3,'%'.$filters['search'].'%'));
        }
        if (isset($filters['requester'])) {
            if (!$this->canSearchPerson($process,$actor)) throw new \App\Core\HttpError('La búsqueda por persona requiere alcance administrativo.',403);
            $joins .= ' LEFT JOIN personas subject ON subject.id=r.persona AND subject.organizacion=r.organizacion';
            $where .= " AND (CONCAT_WS(' ',subject.nombre,subject.paterno,subject.materno) LIKE ?".
                ($entity === 'peticiones' ? ' OR r.solicitante_externo LIKE ?' : '').')';
            array_push($args,...array_fill(0,$entity === 'peticiones' ? 2 : 1,'%'.$filters['requester'].'%'));
        }
        if (isset($filters['person'])) {
            $person = $this->context->person($filters['person'],$entity.'.ver',$process,false,$actor);
            $where .= ' AND r.persona=?';
            $args[] = $person['id'];
        }
        $columns = ['state'=>'r.estado','recorder'=>'u.uuid'];
        if (!$interaction) $columns['priority'] = 'pr.codigo';
        foreach ($columns as $filter=>$column) {
            if (!isset($filters[$filter])) continue;
            if ($filter === 'state' && !$interaction && $filters[$filter] === 'open') {
                $where .= ' AND r.estado IN ('.implode(',',array_fill(0,count(self::OPEN),'?')).')';
                array_push($args,...self::OPEN);
                continue;
            }
            $where .= " AND $column=?";
            $args[] = $filter === 'recorder' ? Values::binary($filters[$filter]) : $filters[$filter];
        }
        if (!$interaction && isset($filters['responsible'])) {
            $where .= $filters['responsible'] === 'none' ? ' AND r.responsable IS NULL' : ' AND resp.uuid=?';
            if ($filters['responsible'] !== 'none') $args[] = Values::binary($filters['responsible']);
        }
        foreach (['category'=>'c.uuid','type'=>'t.codigo'] as $name=>$column) {
            if (!isset($filters[$name]) || ($name === 'category' ? $interaction : $entity === 'peticiones')) continue;
            $items = $filters[$name];
            $where .= " AND $column IN (".implode(',',array_fill(0,count($items),'?')).')';
            array_push($args,...($name === 'category' ? array_map(Values::binary(...),$items) : $items));
        }
        foreach (['from'=>'>=','to'=>'<'] as $key=>$operator) {
            if (!isset($filters[$key])) continue;
            $boundary = OperationalTime::calendarBoundary($filters[$key],$key==='to');
            $where .= " AND ((r.fecha_utc IS NULL AND r.$date $operator ?) OR r.fecha_utc $operator ?)";
            $args[] = $boundary->format('Y-m-d H:i:s');
            $args[] = OperationalTime::now($boundary);
        }
        if ($missing) $where .= ' AND s.registro IS NULL';
        return ["FROM $entity r $joins WHERE $where",$args];
    }

    public function listing(array $filters): array
    {
        [$from,$args] = $this->criteria($filters,$this->context->process($filters['process'] ?? null));
        $title = $this->entity === 'interacciones' ? 'LEFT(r.resultado,180)' : "COALESCE(r.titulo,LEFT(r.descripcion,120))";
        $extra = $this->entity === 'interacciones' ? 't.tipo type,u.nombre recorder'
            : "r.folio,COALESCE(c.nombre,r.categoria) category,pr.codigo priority_code,pr.prioridad priority,
                TRIM(CONCAT_WS(' ',resp.nombre,resp.paterno,resp.materno)) responsible";
        $date = $this->definition['date'];
        $page = $this->repository->page("SELECT r.id,r.uuid,$title titulo,r.estado,r.version,r.$date fecha,r.fecha_utc,$extra
            $from ORDER BY r.id DESC",$args,$filters);
        foreach ($page['rows'] as &$row) {
            $row['uuid'] = Values::uuidText($row['uuid']);
            $row['fecha'] = OperationalTime::local($row['fecha_utc'],$row['fecha']);
            $row['fecha_utc'] = OperationalTime::iso($row['fecha_utc']);
        }
        return $page;
    }

    public function options(array $filters): array
    {
        $process = $this->context->process();
        [$from,$args] = $this->criteria([],$process);
        $entity = $this->entity;
        $kind = $filters['kind'] ?? '';
        if ($kind === 'type' && $entity !== 'peticiones') {
            $table = $entity === 'interacciones' ? 'tipos_interaccion' : 'incidencias_tipos';
            return $this->repository->page("SELECT codigo id,tipo nombre FROM $table WHERE tipo LIKE ? ORDER BY tipo,id",
                ['%'.Values::text($filters['search'] ?? '',150,true).'%'],$filters);
        }
        if (in_array($kind,['responsible','recorder'],true)) {
            $responsible = $kind === 'responsible' && $entity !== 'interacciones';
            $column = $responsible ? 'resp.uuid' : 'u.uuid';
            $label = $responsible ? "TRIM(CONCAT_WS(' ',resp.nombre,resp.paterno,resp.materno))" : 'u.nombre';
            $page = $this->repository->page("SELECT DISTINCT $column uuid,$label nombre $from
                AND $column IS NOT NULL AND $label LIKE ? ORDER BY nombre,uuid",
                [...$args,'%'.Values::text($filters['search'] ?? '',150,true).'%'],$filters);
            foreach ($page['rows'] as &$row) $row['uuid'] = Values::uuidText($row['uuid']);
            return $page;
        }
        return ['requester'=>$this->canSearchPerson($process),...$this->choices($process,'ver')];
    }

    public function choices(int $process, string $action): array
    {
        $this->context->require($this->entity,$process,$this->entity.'.'.$action);
        $entity = $this->entity;
        $types = match ($entity) {
            'incidencias'=>$this->repository->rows('SELECT codigo id,tipo nombre,activo FROM incidencias_tipos ORDER BY tipo'),
            'interacciones'=>$this->repository->rows('SELECT codigo id,tipo nombre,1 activo FROM tipos_interaccion ORDER BY tipo'),
            default=>[],
        };
        $priorities = $entity === 'interacciones' ? [] : $this->repository->rows(
            'SELECT codigo id,prioridad nombre,activo FROM tareas_prioridades ORDER BY id');
        return ['types'=>$types,'priorities'=>$priorities,'now'=>OperationalTime::local(OperationalTime::now(),format:'Y-m-d\TH:i:s')];
    }
}
