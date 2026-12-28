<?php

declare(strict_types=1);

namespace App\Services\Structure;

use App\Core\Auth;
use App\Core\HttpError;
use App\Core\Service;
use App\Repositories\ElectoralContextRepository;
use App\Repositories\ModuleRepository;
use App\Repositories\PermissionRepository;
use App\Repositories\ScopeRepository;
use App\Repositories\StructureRepository;
use App\Services\Operations\OperationalTime;
use App\Services\Territory\Geometry;
use InvalidArgumentException;

final class TerritorialResponsibilities extends Service
{
    public const READ = 'estructura.territorio_ver';
    public const ASSIGN = 'estructura.territorio_asignar';
    public const EDIT = 'estructura.territorio_modificar';
    public const MAP = 'estructura.territorio_mapa';
    public const HISTORY = 'estructura.territorio_historial';

    public function __construct(private StructureRepository $db) {}

    public static function rule(?string $stored): array
    {
        $defaults = ['enabled'=>false,'required'=>false,'types'=>[],'multiple'=>false,'shared'=>false];
        return $stored === null ? $defaults : array_replace($defaults,json_decode($stored,true,512,JSON_THROW_ON_ERROR));
    }

    public function configuration(mixed $data): array
    {
        if (!is_array($data)) throw new InvalidArgumentException('Configuración territorial inválida.');
        $flag = fn(string $key): bool => (bool)$this->normalizeStatus(is_bool($data[$key] ?? null) ? (int)$data[$key] : ($data[$key] ?? 0));
        if (!$flag('enabled')) return self::rule(null);
        $types = $data['types'] ?? [];
        if (!is_array($types) || $types === [] || array_filter($types,fn($type)=>!is_string($type) || !isset(TerritorialCatalog::TYPES[$type]))) {
            throw new InvalidArgumentException('Selecciona los tipos de territorio del nivel.');
        }
        return ['enabled'=>true,'required'=>$flag('required'),
            'types'=>array_values(array_unique($types)),'multiple'=>$flag('multiple'),
            'shared'=>$flag('shared')];
    }

    private function process(array $container, ?string $election = null): int
    {
        $organization = (int)$container['organizacion'];
        $process = $election === null ? Auth::processId()
            : (int)(new ElectoralContextRepository($this->db->connection()))->authorized($this->uuidStringToBinary($election),$organization)['id'];
        if (!$process || !(int)$container['activo'] || $this->db->rows('SELECT pe.id FROM estructuras_procesos ep
            JOIN procesos_electorales pe ON pe.id=ep.proceso AND pe.organizacion=?
            WHERE ep.estructura=? AND ep.proceso=? AND ep.activo=1',[$organization,$container['id'],$process]) === []) {
            throw new HttpError('La estructura no está disponible en esta elección.',404);
        }
        (new ModuleRepository($this->db->connection()))->require('estructura',$process);
        return $process;
    }

    private function permission(string $permission, int $process): array
    {
        return (new PermissionRepository($this->db->connection()))->require(Auth::id() ?? 0,$permission,$process);
    }

    private function scope(string $permission, int $process, string ...$additional): array
    {
        $scopes = new ScopeRepository($this->db->connection());
        $parts = $args = $seen = [];
        foreach (['estructura.ver',$permission,...$additional] as $right) {
            $predicate = $scopes->predicate($right,$process);
            if (in_array($predicate,$seen,true)) continue;
            [$where,$params] = $predicate;
            $parts[] = "($where)";
            array_push($args,...$params);
            $seen[] = $predicate;
        }
        return [implode(' AND ',$parts),$args];
    }

    private function memberScope(array $member, int $process, string $permission, bool $new = false): void
    {
        $scopes = new ScopeRepository($this->db->connection());
        if (!$new) $scopes->assertPerson((int)$member['persona'],'estructura.ver',$process);
        $scopes->assertPerson((int)$member['persona'],$permission,$process);
    }

    private function broad(string $permission, int $process): bool
    {
        $effective = $this->permission($permission,$process);
        return $effective['super'] || array_intersect(['eleccion','organizacion'],$effective['scopes'][$permission]) !== [];
    }

    private function levelRule(?int $level, int $process): array
    {
        $row = $level === null ? null : ($this->db->rows('SELECT regla_territorial FROM niveles_organizacionales WHERE id=? AND proceso=?',[$level,$process])[0] ?? null);
        return self::rule($row['regla_territorial'] ?? null);
    }

    private function current(int $member, int $process): array
    {
        $items = [];
        foreach ($this->db->rows('SELECT tipo type,referencia id FROM estructura_responsabilidades
            WHERE integrante=? AND proceso=? ORDER BY tipo,referencia',[$member,$process]) as $row) {
            $row['id'] = (string)$row['id'];
            $items[$row['type'].':'.$row['id']] = $row;
        }
        return $items;
    }

    private function keys(mixed $input): array
    {
        if (!is_array($input) || !array_is_list($input) || count($input)>10000) {
            throw new InvalidArgumentException('Indica una lista válida de territorios.');
        }
        $result = [];
        foreach ($input as $entry) {
            $type = $entry['type'] ?? null;
            $id = $entry['id'] ?? null;
            if (!is_string($type) || !isset(TerritorialCatalog::TYPES[$type]) ||
                !(is_string($id) || is_int($id)) || !preg_match('/^[1-9][0-9]{0,19}$/D',(string)$id)) {
                throw new InvalidArgumentException('Referencia territorial inválida.');
            }
            $result[$type.':'.$id] = ['type'=>$type,'id'=>(string)$id];
        }
        ksort($result,SORT_STRING);
        return $result;
    }

    private function revision(array $items): string
    {
        $keys = array_keys($items);
        sort($keys,SORT_STRING);
        return hash('sha256',implode('|',$keys));
    }

    private function checkPolicy(array $rule, array $items, bool $active): void
    {
        $types = array_column($items,'type');
        $message = match (true) {
            $active && $rule['required'] && $items === [] => 'El nivel exige al menos un territorio.',
            $items !== [] && !$rule['enabled'] => 'El nivel no admite responsabilidades territoriales.',
            array_diff($types,$rule['types']) !== [] => 'Hay tipos de territorio incompatibles con el nivel.',
            !$rule['multiple'] && count($items)>1 => 'El nivel admite un solo territorio.',
            default=>null,
        };
        if ($message !== null) throw new HttpError($message.' Resuelve las asignaciones territoriales y confirma el cambio.',409);
    }

    private function checkExclusivity(array $rule, array $items, int $member, int $process, TerritorialCatalog $catalog): void
    {
        foreach ($this->groups($items) as $type=>$ids) {
            foreach (array_chunk($ids,500) as $chunk) {
                $slots = implode(',',array_fill(0,count($chunk),'?'));
                $conflict = $this->db->rows("SELECT a.referencia,e.persona,CONCAT_WS(' ',p.nombre,p.paterno,p.materno) name,
                    n.nombre level_name FROM estructura_responsabilidades a
                    JOIN estructura_integrantes_procesos ep ON ep.integrante=a.integrante AND ep.proceso=a.proceso AND ep.activo=1
                    JOIN estructura e ON e.id=ep.integrante AND e.activo=1
                    JOIN estructuras_procesos c ON c.estructura=e.contenedor AND c.proceso=ep.proceso AND c.activo=1
                    JOIN estructuras_organizacionales structure ON structure.id=c.estructura AND structure.activo=1
                    JOIN personas p ON p.id=e.persona LEFT JOIN niveles_organizacionales n ON n.id=ep.nivel
                    WHERE a.proceso=? AND a.tipo=? AND a.referencia IN ($slots) AND a.integrante<>?
                    AND (?=0 OR COALESCE(JSON_UNQUOTE(JSON_EXTRACT(n.regla_territorial,'$.shared')),'false')<>'true')
                    ORDER BY a.referencia,e.id LIMIT 1",[$process,$type,...$chunk,$member,(int)$rule['shared']])[0] ?? null;
                if (!$conflict) continue;
                $territory = $catalog->items($type,[$conflict['referencia']],retained:true)[$conflict['referencia']];
                $description = $territory['name'].' · '.$territory['code'];
                try {
                    $this->memberScope($conflict,$process,self::READ);
                    $description .= ' · '.$conflict['name'].($conflict['level_name'] ? ' ('.$conflict['level_name'].')' : '');
                } catch (HttpError $error) {
                    if (!in_array($error->statusCode,[403,404],true)) throw $error;
                }
                throw new HttpError('La política de exclusividad impide asignar '.$description.'.',409);
            }
        }
    }

    private function groups(array $items): array
    {
        $groups = [];
        foreach ($items as $item) $groups[$item['type']][] = $item['id'];
        return $groups;
    }

    private function describe(TerritorialCatalog $catalog, array $items, bool $geometry = false): array
    {
        $result = [];
        foreach ($this->groups($items) as $type=>$ids) {
            foreach ($catalog->items($type,$ids,$geometry,true) as $row) $result[$type.':'.$row['id']] = $row;
        }
        return $result;
    }

    // Las escrituras comparten el bloqueo de organización con niveles, movimientos y altas.
    public function save(array $container, array $member, int $process, ?int $level, mixed $change, string $instant, bool $new = false, ?array $previousOwner = null, ?array $nextOwner = null): void
    {
        if ($change !== null && !is_array($change)) throw new InvalidArgumentException('Cambio territorial inválido.');
        $rule = $this->levelRule($level,$process);
        $id = (int)$member['id'];
        $before = $this->current($id,$process);
        $after = $change === null ? $before : $this->keys($change['items'] ?? null);
        $added = array_diff_key($after,$before);
        $removed = array_diff_key($before,$after);
        if ($added !== [] || $removed !== []) {
            $this->memberScope($member,$process,$before === [] ? self::ASSIGN : self::EDIT,$new);
        }
        if (isset($change['revision']) && $change['revision'] !== $this->revision($before)) {
            throw new HttpError('Las responsabilidades cambiaron. Vuelve a consultarlas antes de guardar.',409);
        }
        $this->checkPolicy($rule,$after,(bool)$member['activo']);
        if ($after === [] && $removed === []) return;
        $catalog = new TerritorialCatalog($this->db,$process,(int)$container['organizacion']);
        foreach ($this->groups($added) as $type=>$ids) {
            if (count($catalog->items($type,$ids)) !== count($ids)) {
                throw new HttpError('Uno de los territorios no está disponible en el catálogo de esta elección.',404);
            }
        }
        if ($member['activo'] && $after !== []) $this->checkExclusivity($rule,$after,$id,$process,$catalog);
        if ($added === [] && $removed === []) return;
        $reason = $change['reason'] ?? null;
        if ($reason !== null && (!is_string($reason) || mb_strlen($reason)>500)) throw new InvalidArgumentException('El motivo admite hasta 500 caracteres.');
        foreach ($this->groups($removed) as $type=>$ids) {
            foreach (array_chunk($ids,500) as $chunk) {
                $slots = implode(',',array_fill(0,count($chunk),'?'));
                $this->db->execute("DELETE FROM estructura_responsabilidades WHERE integrante=? AND proceso=? AND tipo=? AND referencia IN ($slots)",[$id,$process,$type,...$chunk]);
            }
        }
        foreach ($this->groups($added) as $type=>$ids) {
            $column = TerritorialCatalog::column($type);
            foreach (array_chunk($ids,500) as $chunk) {
                $slots = implode(',',array_fill(0,count($chunk),'(?,?,?,?)'));
                $args = [];
                foreach ($chunk as $reference) array_push($args,$id,$process,$type,$reference);
                $this->db->execute("INSERT INTO estructura_responsabilidades (integrante,proceso,tipo,$column) VALUES $slots",$args);
            }
        }
        $owner = $this->owner($member);
        $action = $added === [] ? 'territorial_retiro' : ($removed === [] ? 'territorial_asignacion' : 'territorial_modificacion');
        if ($previousOwner !== null || $nextOwner !== null) $action = 'territorial_reasignacion';
        $this->db->history((int)$container['id'],$id,$action,
            ['responsable'=>$previousOwner ?? ($removed ? $owner : null),'territorios'=>array_values($this->describe($catalog,$removed))],
            ['responsable'=>$nextOwner ?? ($added ? $owner : null),'territorios'=>array_values($this->describe($catalog,$added))],
            $process,$reason ? trim($reason) : null,$instant);
    }

    private function owner(array $member): array
    {
        $name = $this->db->rows("SELECT TRIM(CONCAT_WS(' ',nombre,paterno,materno)) name FROM personas WHERE id=?",[$member['persona']])[0]['name'];
        return ['id'=>$this->uuidBinaryToString($member['uuid']),'name'=>$name];
    }

    public function validateRule(int $level, int $process, array $rule): void
    {
        $rows = $this->db->rows('SELECT ep.integrante,e.activo, a.tipo,a.referencia FROM estructura_integrantes_procesos ep
            JOIN estructura e ON e.id=ep.integrante LEFT JOIN estructura_responsabilidades a
            ON a.integrante=ep.integrante AND a.proceso=ep.proceso
            WHERE ep.nivel=? AND ep.proceso=? AND (ep.activo=1 OR a.id IS NOT NULL)
            ORDER BY ep.integrante',[$level,$process]);
        $policies = [];
        foreach ($rows as $row) {
            $policies[$row['integrante']] ??= ['active'=>(bool)$row['activo'],'items'=>[]];
            if ($row['tipo'] !== null) $policies[$row['integrante']]['items'][] = ['type'=>$row['tipo'],'id'=>$row['referencia']];
        }
        foreach ($policies as $entry) $this->checkPolicy($rule,$entry['items'],$entry['active']);
        if (!$rule['shared'] && $this->db->rows('SELECT 1 FROM estructura_integrantes_procesos ep
            JOIN estructura_responsabilidades a ON a.integrante=ep.integrante AND a.proceso=ep.proceso
            JOIN estructura_responsabilidades other ON other.proceso=a.proceso AND other.tipo=a.tipo AND other.referencia=a.referencia AND other.integrante<>a.integrante
            JOIN estructura_integrantes_procesos oe ON oe.integrante=other.integrante AND oe.proceso=other.proceso AND oe.activo=1
            WHERE ep.nivel=? AND ep.proceso=? AND ep.activo=1 LIMIT 1',[$level,$process]) !== []) {
            throw new HttpError('Retira o reasigna los territorios compartidos antes de exigir exclusividad en el nivel.',409);
        }
    }

    public function participationChanged(array $container, array $member, int $process, bool $active, string $instant, ?string $reason = null): void
    {
        $items = $this->current((int)$member['id'],$process);
        if ($items === []) return;
        $catalog = new TerritorialCatalog($this->db,$process,(int)$container['organizacion']);
        $record = ['responsable'=>$this->owner($member),'territorios'=>array_values($this->describe($catalog,$items))];
        $this->db->history((int)$container['id'],(int)$member['id'],$active ? 'territorial_reactivacion' : 'territorial_suspension',
            $active ? null : $record,$active ? $record : null,$process,$reason,$instant);
    }

    public function update(array $container, array $member, array $data): void
    {
        $process = $this->process($container);
        $projection = $this->projection($member,$process);
        $permission = $this->current((int)$member['id'],$process) === [] ? self::ASSIGN : self::EDIT;
        $this->memberScope($member,$process,$permission);
        $this->save($container,[...$member,'activo'=>$projection['activo']],$process,isset($projection['nivel']) ? (int)$projection['nivel'] : null,$data,OperationalTime::now());
    }

    private function projection(array $member, int $process): array
    {
        return $this->db->rows('SELECT ep.nivel,ep.activo,n.regla_territorial FROM estructura_integrantes_procesos ep
            LEFT JOIN niveles_organizacionales n ON n.id=ep.nivel WHERE ep.integrante=? AND ep.proceso=?',[$member['id'],$process])[0]
            ?? throw new HttpError('El integrante no está disponible en esta elección.',404);
    }

    public function assignments(array $container, array $ids, int $process): array
    {
        if (!$ids) return [];
        [$scope,$args] = $this->scope(self::READ,$process);
        $slots = implode(',',array_fill(0,count($ids),'?'));
        $rows = $this->db->rows("SELECT a.integrante,a.tipo type,a.referencia id
            FROM estructura_responsabilidades a JOIN estructura e ON e.id=a.integrante JOIN personas p ON p.id=e.persona
            WHERE a.proceso=? AND e.contenedor=? AND a.integrante IN ($slots) AND ($scope)",[$process,$container['id'],...$ids,...$args]);
        $catalog = new TerritorialCatalog($this->db,$process,(int)$container['organizacion'],true);
        $rows = array_filter($rows,static fn($row)=>$row['type']!=='zona' || $catalog->authorizedStates()!==[]);
        $items = $this->describe($catalog,$rows);
        $assignments = [];
        foreach ($rows as $row) {
            $item = $items[$row['type'].':'.$row['id']] ?? null;
            if ($item) $assignments[$row['integrante']][] = $item['name'];
        }
        return $assignments;
    }

    public function member(array $container, array $member, ?string $election, bool $editor): array
    {
        $process = $this->process($container,$election);
        $projection = $this->projection($member,$process);
        $items = $this->current((int)$member['id'],$process);
        $canWrite = false;
        try {
            $this->memberScope($member,$process,$items === [] ? self::ASSIGN : self::EDIT);
            $canWrite = true;
        } catch (HttpError $error) {
            if (!in_array($error->statusCode,[403,404],true)) throw $error;
        }
        $canRead = false;
        try {
            $this->memberScope($member,$process,self::READ);
            $canRead = true;
        } catch (HttpError $error) {
            if (!$editor || !$canWrite || !in_array($error->statusCode,[403,404],true)) throw $error;
        }
        $catalog = new TerritorialCatalog($this->db,$process,(int)$container['organizacion']);
        return ['items'=>array_values($this->describe($catalog,$items)),'revision'=>$this->revision($items),
            'rule'=>self::rule($projection['regla_territorial']),'can_write'=>$canWrite,'can_read'=>$canRead,'active'=>(bool)$projection['activo']];
    }

    public function reassign(array $container, array $source, array $target, array $data): void
    {
        $process = $this->process($container);
        $this->memberScope($source,$process,self::EDIT);
        $sourceProjection = $this->projection($source,$process);
        $targetProjection = $this->projection($target,$process);
        $instant = OperationalTime::now();
        if (!(int)$targetProjection['activo'] || !(int)$target['activo'] || $source['id'] === $target['id']) {
            throw new InvalidArgumentException('Selecciona otro integrante activo como nuevo responsable.');
        }
        $current = $this->current((int)$source['id'],$process);
        $selected = $this->keys($data['items'] ?? null);
        if ($selected === [] || array_diff_key($selected,$current) !== []) throw new HttpError('Las asignaciones seleccionadas ya no están disponibles.',409);
        $this->save($container,[...$source,'activo'=>$sourceProjection['activo']],$process,
            isset($sourceProjection['nivel']) ? (int)$sourceProjection['nivel'] : null,
            [...$data,'items'=>array_values(array_diff_key($current,$selected))],$instant,nextOwner:$this->owner($target));
        $this->save($container,$target,$process,isset($targetProjection['nivel']) ? (int)$targetProjection['nivel'] : null,
            ['items'=>array_values($selected+$this->current((int)$target['id'],$process)),'reason'=>$data['reason'] ?? null],
            $instant,previousOwner:$this->owner($source));
    }

    private function mapScope(array $container, int $process): array
    {
        return $this->scope(self::READ,$process,self::MAP);
    }

    public function options(array $container, array $filters, array $page): array
    {
        $process = $this->process($container,$filters['election'] ?? null);
        $mode = $filters['mode'] ?? 'map';
        $full = false;
        if ($mode === 'editor') {
            $this->permission('estructura.ver',$process);
            try { $this->permission(self::ASSIGN,$process); }
            catch (HttpError $error) {
                if ($error->statusCode !== 403) throw $error;
                $this->permission(self::EDIT,$process);
            }
        } elseif ($mode === 'map') {
            $this->mapScope($container,$process);
            $full = $this->broad('estructura.ver',$process) && $this->broad(self::READ,$process) && $this->broad(self::MAP,$process);
        } else throw new InvalidArgumentException('Modo de consulta inválido.');
        $catalog = new TerritorialCatalog($this->db,$process,(int)$container['organizacion'],$mode==='map');
        if (empty($filters['type'])) {
            return ['types'=>TerritorialCatalog::TYPES,'states'=>$catalog->states(),'can_unassigned'=>$full,
                'levels'=>$mode === 'map' ? array_map(fn($row)=>['id'=>$this->uuidBinaryToString($row['uuid']),'name'=>$row['nombre']],
                    $this->db->rows('SELECT uuid,nombre FROM niveles_organizacionales WHERE proceso=? ORDER BY orden',[$process])) : []];
        }
        $unassigned = ($filters['unassigned'] ?? '') === '1';
        if ($unassigned && !$full) throw new HttpError('La consulta de territorios sin responsable requiere alcance de elección.',403);
        if ($unassigned && $filters['type'] !== 'zona' && empty($filters['state'])) {
            throw new InvalidArgumentException('Selecciona una entidad para consultar territorios sin responsable.');
        }
        $rows = $catalog->search($filters['type'],$filters['state'] ?? '',trim($filters['search'] ?? ''),$page,
            $unassigned ? (int)$container['id'] : null,$mode === 'map');
        return ['items'=>array_slice($rows,0,$page['limit']-1),'has_more'=>count($rows)>=$page['limit']];
    }

    private function mapMemberRows(array $container, int $process, array $filters, array $page, bool $withMap = true): array
    {
        if (($filters['mode'] ?? '') === 'reassign') {
            $this->permission(self::EDIT,$process);
            [$scope,$args] = $this->scope(self::EDIT,$process);
            try {
                [$assign,$assignArgs] = $this->scope(self::ASSIGN,$process);
                $scope = "($scope) OR ($assign)";
                $args = [...$args,...$assignArgs];
            } catch (HttpError $error) {
                if ($error->statusCode !== 403) throw $error;
            }
        } else [$scope,$args] = $withMap ? $this->mapScope($container,$process) : $this->scope(self::READ,$process);
        $where = "e.contenedor=? AND e.activo=1 AND ep.proceso=? AND ep.activo=1 AND ($scope)";
        $params = [$container['id'],$process,...$args];
        $search = trim($filters['search'] ?? '');
        if ($search !== '') {
            if (mb_strlen($search)>160) throw new InvalidArgumentException('La búsqueda es demasiado larga.');
            $where .= " AND (CONCAT_WS(' ',p.nombre,p.paterno,p.materno) LIKE ? OR p.codigo_persona LIKE ?)";
            array_push($params,'%'.$search.'%','%'.$search.'%');
        }
        if (!empty($filters['member'])) {
            $where .= ' AND e.uuid=?';
            $params[] = $this->uuidStringToBinary($filters['member']);
        }
        if (($filters['mode'] ?? '') === 'reassign' && !empty($filters['exclude'])) {
            $where .= ' AND e.uuid<>?';
            $params[] = $this->uuidStringToBinary($filters['exclude']);
        }
        return $this->db->rows("SELECT e.id,e.uuid,p.codigo_persona code,TRIM(CONCAT_WS(' ',p.nombre,p.paterno,p.materno)) name,
            n.nombre level_name FROM estructura e JOIN personas p ON p.id=e.persona
            JOIN estructura_integrantes_procesos ep ON ep.integrante=e.id
            LEFT JOIN niveles_organizacionales n ON n.id=ep.nivel WHERE $where
            ORDER BY p.nombre,p.paterno,e.id LIMIT ".(int)$page['limit'].' OFFSET '.(int)$page['offset'],$params);
    }

    public function members(array $container, array $filters, array $page): array
    {
        $process = $this->process($container);
        $rows = $this->mapMemberRows($container,$process,$filters,$page);
        return ['items'=>array_map(fn($row)=>['id'=>$this->uuidBinaryToString($row['uuid']),'name'=>$row['name'],
            'code'=>$row['code'],'level_name'=>$row['level_name']],array_slice($rows,0,$page['limit']-1)),
            'has_more'=>count($rows)>=$page['limit']];
    }

    public function reach(array $container, array $filters, array $page, bool $withMap = true): array
    {
        $process = $this->process($container);
        if (empty($filters['member'])) throw new InvalidArgumentException('Selecciona un integrante.');
        $anchor = $this->mapMemberRows($container,$process,['member'=>$filters['member']],['limit'=>1,'offset'=>0],$withMap)[0] ?? null;
        if (!$anchor) throw new HttpError('El integrante está fuera de tu alcance.',404);
        [$scope,$args] = $withMap ? $this->mapScope($container,$process) : $this->scope(self::READ,$process);
        $where = "r.ancestro=? AND e.contenedor=? AND e.activo=1 AND ($scope)";
        $params = [$process,$anchor['id'],$container['id'],...$args];
        if (!empty($filters['level'])) {
            $where .= ' AND n.uuid=?';
            $params[] = $this->uuidStringToBinary($filters['level']);
        }
        if (!empty($filters['type'])) {
            TerritorialCatalog::column($filters['type']);
            $where .= ' AND a.tipo=?';
            $params[] = $filters['type'];
        }
        $mode = $filters['reach'] ?? 'total';
        if (!in_array($mode,['total','direct','indirect'],true)) throw new InvalidArgumentException('Alcance territorial inválido.');
        $state = $filters['state'] ?? '';
        $catalog = new TerritorialCatalog($this->db,$process,(int)$container['organizacion'],$withMap);
        $catalog->assertState($state);
        $geographicJoins = '';
        if ($withMap || $state !== '') {
            $geographicJoins = 'LEFT JOIN municipios m ON m.id=a.municipio LEFT JOIN secciones_electorales s ON s.id=a.seccion
                LEFT JOIN geo_territorial_areas area ON area.id=a.area LEFT JOIN geo_territorial_versiones v ON v.id=area.version';
            $official = 'COALESCE(v.entidad,'.$catalog->stateCode('COALESCE(a.estado,m.estado,s.estado)').')';
            $states = $state !== '' ? [$state] : $catalog->authorizedStates();
            $where .= ' AND ('.($state === '' ? "a.tipo='zona' OR " : '').($states ?
                "$official IN (".implode(',',array_fill(0,count($states),'?')).')' : '1=0').')';
            array_push($params,...$states);
        }
        $reach = SharedCoordination::reach([(int)$anchor['id']]);
        $rows = $this->db->rows("SELECT a.tipo type,a.referencia id,MAX(r.profundidad=0) direct,MAX(r.profundidad>0) indirect,
                MAX(r.profundidad>0 AND principal.ancestro IS NOT NULL) via_primary,
                MAX(r.profundidad>0 AND shared.ancestro IS NOT NULL) via_shared
            FROM $reach r JOIN estructura e ON e.id=r.descendiente
            JOIN personas p ON p.id=e.persona
            JOIN estructura_integrantes_procesos ep ON ep.integrante=e.id AND ep.proceso=? AND ep.activo=1
            JOIN estructura_responsabilidades a ON a.integrante=e.id AND a.proceso=ep.proceso
            LEFT JOIN niveles_organizacionales n ON n.id=ep.nivel
            LEFT JOIN estructura_relaciones principal ON principal.ancestro=r.ancestro AND principal.descendiente=r.descendiente
            LEFT JOIN estructura_alcance_compartido shared ON shared.ancestro=r.ancestro AND shared.descendiente=r.descendiente
            $geographicJoins WHERE $where GROUP BY a.tipo,a.referencia ORDER BY a.tipo,a.referencia",$params);
        $counts = [];
        $filtered = [];
        foreach ($rows as $row) {
            $type = $row['type'];
            $counts[$type] ??= ['direct'=>0,'indirect'=>0,'total'=>0];
            $counts[$type]['direct'] += (int)$row['direct'];
            $counts[$type]['indirect'] += (int)$row['indirect'];
            $counts[$type]['total']++;
            if ($mode === 'total' || $row[$mode]) $filtered[] = $row;
        }
        $selected = array_slice($filtered,$page['offset'],$page['limit']-1);
        $items = $this->describe($catalog,$selected,$withMap);
        return ['items'=>array_map(static fn($row)=>[...$items[$row['type'].':'.$row['id']], 'direct'=>(bool)$row['direct'],
            'indirect'=>(bool)$row['indirect'],'via_primary'=>(bool)$row['via_primary'],
            'via_shared'=>(bool)$row['via_shared']],$selected),'counts'=>$counts,
            'has_more'=>count($filtered)>$page['offset']+$page['limit']-1];
    }

    public function territory(array $container, array $filters, array $page): array
    {
        $process = $this->process($container);
        [$scope,$args] = $this->mapScope($container,$process);
        $selected = array_values($this->keys([['type'=>$filters['type'] ?? null,'id'=>$filters['ref'] ?? null]]))[0];
        $catalog = new TerritorialCatalog($this->db,$process,(int)$container['organizacion'],true);
        $item = $catalog->items($selected['type'],[$selected['id']],true,true)[$selected['id']] ?? null;
        if (!$item) throw new HttpError('Territorio no disponible.',404);
        $params = [$container['id'],$process,...$args,$process,$selected['type'],$selected['id']];
        $where = '1=1';
        if (!empty($filters['level'])) {
            $where .= ' AND n.uuid=?';
            $params[] = $this->uuidStringToBinary($filters['level']);
        }
        $mode = $filters['reach'] ?? 'total';
        $where .= match ($mode) {
            'direct'=>' AND links.direct=1', 'indirect'=>' AND links.indirect=1','total'=>'',
            default=>throw new InvalidArgumentException('Alcance territorial inválido.'),
        };
        // Materializa la visibilidad antes de recorrer la relación inversa del territorio.
        $reach = SharedCoordination::reach();
        $rows = $this->db->rows("WITH visible AS (
                SELECT DISTINCT e.id,e.uuid,e.persona,ep.nivel
                FROM estructura e JOIN personas p ON p.id=e.persona
                JOIN estructura_integrantes_procesos ep ON ep.integrante=e.id AND ep.activo=1
                WHERE e.contenedor=? AND ep.proceso=? AND e.activo=1 AND ($scope)
            ), links AS (
                SELECT r.ancestro,MAX(r.profundidad=0) direct,MAX(r.profundidad>0) indirect
                FROM estructura_responsabilidades a
                JOIN visible owner ON owner.id=a.integrante
                JOIN $reach r ON r.descendiente=owner.id
                WHERE a.proceso=? AND a.tipo=? AND a.referencia=?
                GROUP BY r.ancestro
            )
            SELECT e.uuid,p.codigo_persona code,TRIM(CONCAT_WS(' ',p.nombre,p.paterno,p.materno)) name,
                n.nombre level_name,links.direct,links.indirect
            FROM links JOIN visible e ON e.id=links.ancestro
            JOIN personas p ON p.id=e.persona LEFT JOIN niveles_organizacionales n ON n.id=e.nivel
            WHERE $where ORDER BY links.direct DESC,p.nombre,p.paterno,e.id
            LIMIT ".(int)$page['limit'].' OFFSET '.(int)$page['offset'],$params);
        $full = $this->broad('estructura.ver',$process) && $this->broad(self::READ,$process) && $this->broad(self::MAP,$process);
        $hasOwner = $full ? $this->db->rows('SELECT 1 FROM estructura_responsabilidades a
            JOIN estructura e ON e.id=a.integrante AND e.activo=1 AND e.contenedor=?
            JOIN estructura_integrantes_procesos ep ON ep.integrante=a.integrante AND ep.proceso=a.proceso AND ep.activo=1
            WHERE a.proceso=? AND a.tipo=? AND a.referencia=? LIMIT 1',[$container['id'],$process,$selected['type'],$selected['id']]) !== [] : null;
        if (!$catalog->items($selected['type'],[$selected['id']]) && $rows === [] && !$hasOwner) {
            throw new HttpError('Territorio fuera del ámbito consultado.',404);
        }
        return ['territory'=>$item,'unassigned'=>$full ? !$hasOwner : null,'items'=>array_map(fn($row)=>[
            ...$row,'uuid'=>$this->uuidBinaryToString($row['uuid']),'direct'=>(bool)$row['direct'],'indirect'=>(bool)$row['indirect'],
        ],array_slice($rows,0,$page['limit']-1)),'has_more'=>count($rows)>=$page['limit']];
    }

    public function history(array $container, array $page, ?array $member): array
    {
        $process = $this->process($container);
        [$scope,$args] = $this->scope(self::HISTORY,$process);
        $scopeArgs = $args;
        $filter = '';
        if ($member) {
            $this->memberScope($member,$process,self::HISTORY);
            $filter = ' AND h.integrante=?';
            $args[] = $member['id'];
        }
        $rows = $this->db->rows("SELECT h.accion,h.antes,h.despues,h.motivo,h.fecha,h.fecha_utc,u.usuario,
            e.uuid,TRIM(CONCAT_WS(' ',p.nombre,p.paterno,p.materno)) integrante
            FROM estructura_historial h JOIN estructura e ON e.id=h.integrante JOIN personas p ON p.id=e.persona
            LEFT JOIN usuarios u ON u.id=h.usuario
            WHERE h.estructura=? AND h.proceso=? AND h.accion LIKE 'territorial\\_%' AND ($scope)$filter
            ORDER BY h.id DESC LIMIT ".(int)$page['limit'].' OFFSET '.(int)$page['offset'],[$container['id'],$process,...$args]);
        $visible = [];
        foreach ($rows as &$row) {
            $row = OperationalTime::present($row,['fecha'=>'fecha_utc']);
            $row['uuid'] = $this->uuidBinaryToString($row['uuid']);
            foreach (['antes','despues'] as $key) {
                $snapshot = $row[$key] === null ? null : json_decode($row[$key],true,512,JSON_THROW_ON_ERROR);
                $owner = $snapshot['responsable']['id'] ?? null;
                if ($owner && $owner !== $row['uuid']) {
                    $visible[$owner] ??= $this->db->rows("SELECT 1 FROM estructura e JOIN personas p ON p.id=e.persona
                        WHERE e.uuid=? AND e.contenedor=? AND ($scope)",[$this->uuidStringToBinary($owner),$container['id'],...$scopeArgs]) !== [];
                    if (!$visible[$owner]) $snapshot['responsable'] = null;
                }
                $row[$key] = $snapshot;
            }
        }
        return $rows;
    }

    public function zone(array $container, array $data): array
    {
        $process = $this->process($container);
        if (!$this->broad('niveles.administrar',$process)) throw new HttpError('Se requiere alcance de elección para registrar zonas.',403);
        $name = $this->normalizeRequiredText($data['name'] ?? null,'Indica el nombre de la zona.');
        $code = $this->normalizeRequiredText($data['code'] ?? null,'Indica la clave de la zona.');
        $geometry = $data['geometry'] ?? null;
        if (mb_strlen($name)>160 || !preg_match('/^[A-Z0-9_-]{1,20}$/iD',$code) ||
            !is_array($geometry) || strlen(json_encode($geometry,JSON_THROW_ON_ERROR))>1000000) {
            throw new InvalidArgumentException('Indica una clave válida y una geometría GeoJSON de hasta 1 MB.');
        }
        Geometry::bounds($geometry,false);
        $geometry = ['type'=>$geometry['type'],'coordinates'=>$geometry['coordinates']];
        if ($this->db->rows('SELECT id FROM estructura_zonas WHERE proceso=? AND clave=?',[$process,$code]) !== []) {
            throw new HttpError('Ya existe una zona con esa clave en la elección.',409);
        }
        $id = $this->db->insert('INSERT INTO estructura_zonas (proceso,clave,nombre,geometria) VALUES (?,?,?,?)',
            [$process,$code,$name,json_encode($geometry,JSON_THROW_ON_ERROR)]);
        (new \App\Services\Common\AuditService(new \App\Repositories\CommonRepository($this->db->connection())))->record(
            (int)$container['organizacion'],$process,'alta','estructura_zonas',$id,null,['code'=>$code,'name'=>$name]);
        return ['id'=>(string)$id,'name'=>$name,'code'=>$code,'type'=>'zona'];
    }
}
