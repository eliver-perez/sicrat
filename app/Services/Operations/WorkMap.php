<?php

declare(strict_types=1);

namespace App\Services\Operations;

use App\Core\HttpError;
use App\Repositories\CommonRepository;
use App\Services\Common\Values;

final class WorkMap extends BaseService
{
    public function __construct(CommonRepository $repository,private string $entity)
    {
        parent::__construct($repository);
        Catalog::choice($entity,['encuestas','tareas','metas']);
    }

    protected function entity(): string { return $this->entity; }

    private function permission(): string
    {
        return $this->entity === 'encuestas' ? 'encuestas.ver_resultados' : $this->entity.'.ver';
    }

    public function sites(array $filters): array
    {
        if ($this->entity === 'encuestas') throw new HttpError('La encuesta sólo muestra cobertura agregada.',405);
        $context = $this->context->require($this->entity,$this->context->process(),$this->entity.'.editar');
        $result = (new EventLocation($this->repository))->sites($context['organization'],$filters);
        foreach ($result['rows'] as &$row) $row['uuid'] = Values::uuidText($row['uuid']);
        return $result;
    }

    public function location(string $uuid,array $data): void
    {
        if ($this->entity === 'encuestas') throw new HttpError('La encuesta sólo muestra cobertura agregada.',405);
        if (!array_key_exists('location',$data)) throw new \InvalidArgumentException('Selecciona una sede o retira la ubicación.');
        $this->repository->transaction(function() use ($uuid,$data) {
            $row = $this->context->record($this->entity,$uuid,$this->entity.'.editar',null,true,$this->context->process());
            $this->context->version($row,$data);
            if (in_array($row['estado'],['cancelada','finalizada','completada'],true)) throw new HttpError('La actividad está cerrada.',409);
            $fields = (new EventLocation($this->repository))->changes((int) $row['organizacion'],$data['location']);
            $this->repository->execute('DELETE FROM operaciones_sedes WHERE entidad=? AND registro=?',[$this->entity,$row['id']]);
            if ($fields['latitud'] !== null) {
                if ($fields['origen_ubicacion'] !== 'catalogo' && Values::integer($data['public_site'] ?? 0,0,1) !== 1) {
                    throw new \InvalidArgumentException('Confirma que la sede es pública y corresponde a una actividad administrativa.');
                }
                $place = $fields['ubicacion_catalogo'] !== null
                    ? $this->repository->one('SELECT nombre FROM geografia_ubicaciones WHERE id=?',[$fields['ubicacion_catalogo']])['nombre']
                    : Values::text($data['place'] ?? null,200);
                $this->repository->execute('INSERT INTO operaciones_sedes
                    (entidad,registro,lugar,latitud,longitud,ubicacion_catalogo,origen_ubicacion,precision_ubicacion,precision_metros,verificacion_ubicacion,atribucion_ubicacion)
                    VALUES (?,?,?,?,?,?,?,?,?,?,?)',[$this->entity,$row['id'],$place,...array_values($fields)]);
            }
            $this->repository->execute("UPDATE {$this->entity} SET version=version+1 WHERE id=?",[$row['id']]);
            $this->context->history($this->entity,$row,'actualizar_sede');
        });
    }

    public function site(array $row): ?array
    {
        return $this->repository->one('SELECT lugar,latitud,longitud,origen_ubicacion,verificacion_ubicacion
            FROM operaciones_sedes WHERE entidad=? AND registro=?',[$this->entity,$row['id']]);
    }

    private function selection(array $data): array
    {
        $process = $this->context->process();
        $permission = $this->permission();
        $context = $this->context->require($this->entity,$process,$permission);
        [$where,$parameters] = $this->context->predicate($this->entity,$process,$permission);
        $name = Catalog::entity($this->entity)['name'];
        $date = $this->entity === 'encuestas' ? 'COALESCE(r.inicio,r.fecha)' : 'r.fecha_inicio';
        $end = match ($this->entity) { 'encuestas'=>'COALESCE(r.fin,r.inicio,r.fecha)', 'tareas'=>'COALESCE(r.fecha_limite,r.fecha_inicio)', 'metas'=>'r.fecha_fin' };
        [$chosen,$args] = Selection::predicate($data,'r.uuid',static function(array $filter) use ($name,$date,$end): array {
            $sql = '1=1'; $params = [];
            foreach (['state'=>'estado','mode'=>'modalidad'] as $key=>$column) if (!empty($filter[$key]) && ($key !== 'mode' || $name !== 'encuesta')) {
                $sql .= " AND r.$column=?";
                $params[] = Values::text($filter[$key],24);
            }
            if (!empty($filter['search'])) { $sql .= " AND r.$name LIKE ?"; $params[] = '%'.Values::text($filter['search'],150).'%'; }
            $sql .= Catalog::period($params,$filter,$date,$end);
            return [$sql,$params];
        });
        if ($this->entity === 'encuestas') $where .= " AND r.estado IN ('publicada','archivada')";
        return ["FROM {$this->entity} r WHERE ($where) AND ($chosen)",[...$parameters,...$args],$date,$end,
            $this->context->broad($context,$permission)];
    }

    public function choices(array $data): array
    {
        [$from,$parameters,$date,$end] = $this->selection($data);
        $name = Catalog::entity($this->entity)['name'];
        $extra = $this->entity === 'encuestas' ? ',r.numero_version' : ',r.modalidad';
        $page = $this->repository->page("SELECT r.uuid,r.$name titulo,r.estado,$date inicio,$end fin$extra $from ORDER BY r.id DESC",$parameters,$data);
        foreach ($page['rows'] as &$row) $row['uuid'] = Values::uuidText($row['uuid']);
        return [...$page,'total'=>(int) $this->repository->one("SELECT COUNT(*) total $from",$parameters)['total']];
    }

    public function map(array $data): array
    {
        [$from,$parameters,,,$broad] = $this->selection($data);
        $selection = "SELECT r.id,r.".Catalog::entity($this->entity)['name']." title $from";
        $total = (int) $this->repository->one("SELECT COUNT(*) total $from",$parameters)['total'];
        $points = $this->repository->rows("SELECT s.title,o.lugar place,o.latitud latitude,o.longitud longitude,o.atribucion_ubicacion attribution
            FROM ($selection) s JOIN operaciones_sedes o ON o.registro=s.id AND o.entidad=? ORDER BY s.id LIMIT 3000",
            [...$parameters,$this->entity]);
        $located = count($points);
        if ($located === 3000) $located = (int) $this->repository->one("SELECT COUNT(*) total FROM ($selection) s
            JOIN operaciones_sedes o ON o.registro=s.id AND o.entidad=?",[...$parameters,$this->entity])['total'];
        foreach ($points as &$point) $point['attribution'] = json_decode($point['attribution'] ?? '[]',true);
        $coverage = [];
        if ($broad) foreach ($this->repository->rows("SELECT p.datos FROM ($selection) s
            JOIN operaciones_publicaciones p ON p.registro=s.id AND p.entidad=? AND p.clase='territorio'",
            [...$parameters,$this->entity]) as $publication) {
            foreach (json_decode($publication['datos'],true,512,JSON_THROW_ON_ERROR) as $area) {
                $name = $area['name'];
                $coverage[$name] ??= ['name'=>$name,'minimum'=>0,'maximum'=>0];
                $coverage[$name]['minimum'] += $area['minimum'];
                $coverage[$name]['maximum'] += $area['maximum'];
            }
        }
        ksort($coverage,SORT_NATURAL|SORT_FLAG_CASE);
        return ['points'=>$points,'coverage'=>array_values($coverage),'threshold'=>SurveyResults::MINIMUM,
            'totals'=>['records'=>$total,'located'=>$located,'missing'=>$total-$located]];
    }

    public function publish(array $row): void
    {
        if ($this->repository->one("SELECT registro FROM operaciones_publicaciones WHERE entidad=? AND registro=? AND clase='territorio'",[$this->entity,$row['id']])) return;
        $subjectQuery = match ($this->entity) {
            'encuestas' => "SELECT COALESCE(a.persona_encuestada,pp.persona) persona,a.id
                FROM encuestas_aplicaciones a LEFT JOIN personas_procesos pp ON pp.id=a.persona_proceso
                WHERE a.encuesta=? AND a.estado='enviada'",
            'tareas' => 'SELECT persona,id FROM '.($row['modalidad'] === 'individual' ? 'tareas_asignaciones' : 'tareas_subtareas').' WHERE tarea=?',
            'metas' => "SELECT COALESCE(m.responsable,root.responsable) persona,COALESCE(m.id,root.id) id
                FROM metas root LEFT JOIN metas m ON m.padre=root.id AND m.estado<>'cancelada' WHERE root.id=?",
        };
        $groups = $this->repository->rows("SELECT m.municipio,e.estado,COUNT(*) total,
            COUNT(DISTINCT p.id) personas
            FROM ($subjectQuery) s LEFT JOIN personas p ON p.id=s.persona AND p.organizacion=?
            LEFT JOIN personas_domicilios d ON d.persona=p.id AND d.principal=1 AND NOT EXISTS (
                SELECT 1 FROM personas_domicilios other WHERE other.persona=d.persona AND other.principal=1 AND other.id<>d.id)
            LEFT JOIN colonias c ON c.id=d.colonia LEFT JOIN localidades l ON l.id=COALESCE(d.localidad,c.localidad)
            LEFT JOIN municipios m ON m.id=COALESCE(l.municipio,c.municipio,d.municipio) LEFT JOIN estados e ON e.id=m.estado
            GROUP BY m.id,m.municipio,e.estado HAVING personas>=?",
            [$row['id'],$row['organizacion'],SurveyResults::MINIMUM]);
        if (($row['privacidad'] ?? null) === 'anonima') {
            $anonymous = (int) $this->repository->one('SELECT COUNT(*) total FROM encuestas_envios_anonimos WHERE encuesta=?',[$row['id']])['total'];
            if ($anonymous >= SurveyResults::MINIMUM) $groups[] = ['municipio'=>null,'estado'=>null,'total'=>$anonymous];
        }
        $areas = array_map(static function(array $group): array {
            $minimum = intdiv((int) $group['total'],SurveyResults::MINIMUM)*SurveyResults::MINIMUM;
            return ['name'=>$group['municipio'] === null ? 'Sin territorio disponible' : $group['municipio'].', '.$group['estado'],
                'minimum'=>$minimum,'maximum'=>$minimum+SurveyResults::MINIMUM-1];
        },$groups);
        $this->repository->insert("INSERT INTO operaciones_publicaciones (entidad,registro,clase,datos)
            VALUES (?,?,'territorio',?)",[$this->entity,$row['id'],Values::json($areas)]);
    }
}
