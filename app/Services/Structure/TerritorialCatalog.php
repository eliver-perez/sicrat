<?php

declare(strict_types=1);

namespace App\Services\Structure;

use App\Core\{Auth,HttpError};
use App\Repositories\CommonRepository;
use App\Repositories\StructureRepository;
use App\Services\Territory\Catalog;
use InvalidArgumentException;

final class TerritorialCatalog
{
    public const TYPES = [
        'estado'=>'Estado', 'municipio'=>'Municipio', 'distrito_federal'=>'Distrito federal',
        'distrito_local'=>'Distrito local', 'seccion'=>'Sección electoral', 'zona'=>'Zona personalizada',
    ];

    private ?array $selection;
    private array $releases = [];
    private array $stateCodes = [];
    private array $periods = [];

    public function __construct(private StructureRepository $db, private int $process, int $organization,
        private bool $forMap = false)
    {
        $catalog = new Catalog(new CommonRepository($db->connection()));
        if ($forMap) {
            $this->selection = $catalog->effectivePolicy($organization,$process,Auth::id());
            foreach ($catalog->selectedLayers($this->selection) as $sources) {
                foreach ($sources as $source=>$types) {
                    $release = reset($types);
                    $this->releases[$source][] = (int)$release['id'];
                    $this->periods[$release['id']] = Catalog::historicalPeriod($release);
                }
            }
            $names = [];
            foreach (Catalog::STATES as $code=>$name) $names[self::normalizeStateName($name)] = (string)$code;
            $names += ['coahuila'=>'05','distrito federal'=>'09','estado de mexico'=>'15','michoacan'=>'16','veracruz'=>'30'];
            foreach ($db->rows('SELECT id,estado FROM estados') as $row) {
                $code = $names[self::normalizeStateName($row['estado'])] ?? null;
                if ($code !== null) $this->stateCodes[(int)$row['id']] = $code;
            }
            return;
        }
        $this->selection = $catalog->policy($organization,$process);
        $versions = $db->rows("SELECT v.id,v.entidad,v.fuente,v.version,(active.version=v.id) activa
            FROM geo_territorial_versiones v LEFT JOIN geo_territorial_activas active
            ON active.entidad=v.entidad AND active.fuente=v.fuente WHERE v.publicado IS NOT NULL");
        foreach ($versions as $version) {
            $state = $version['entidad'];
            if (!$this->allowed($state)) continue;
            $pin = $this->selection[$state][$version['fuente']] ?? null;
            if ($pin !== null ? $pin === $version['version'] : $version['activa']) {
                $this->releases[$version['fuente']][] = (int)$version['id'];
            }
        }
    }

    private function allowed(string $state): bool
    {
        return $this->selection === null || array_key_exists($state,$this->selection);
    }

    private static function normalizeStateName(string $name): string
    {
        return strtr(mb_strtolower(trim($name),'UTF-8'),['á'=>'a','é'=>'e','í'=>'i','ó'=>'o','ú'=>'u']);
    }

    public function authorizedStates(): array
    {
        return array_map('strval',array_keys($this->selection ?? []));
    }

    public function assertState(string $state): void
    {
        if ($state !== '' && (!Catalog::validState($state) || !$this->allowed($state))) {
            throw new HttpError('Estado fuera del ámbito cartográfico.',404);
        }
    }

    public function stateCode(string $column): string
    {
        if (!$this->forMap) return "LPAD($column,2,0)";
        if (!$this->stateCodes) return 'NULL';
        $cases = [];
        foreach ($this->stateCodes as $id=>$code) $cases[] = "WHEN $id THEN '$code'";
        return "CASE $column ".implode(' ',$cases).' END';
    }

    public static function column(string $type): string
    {
        return match ($type) {
            'estado'=>'estado', 'municipio'=>'municipio', 'seccion'=>'seccion', 'zona'=>'zona',
            'distrito_federal','distrito_local'=>'area',
            default=>throw new InvalidArgumentException('Tipo de territorio inválido.'),
        };
    }

    private function releaseIds(string $source): string
    {
        return implode(',',$this->releases[$source] ?? [0]);
    }

    public function states(): array
    {
        if ($this->forMap) {
            $states = [];
            foreach ($this->authorizedStates() as $code) $states[] = ['code'=>$code,'name'=>Catalog::STATES[$code]];
            return $states;
        }
        $rows = $this->db->rows('SELECT LPAD(id,2,0) code,estado name FROM estados ORDER BY estado');
        return array_values(array_filter($rows,fn(array $row)=>$this->allowed($row['code'])));
    }

    public function search(string $type, string $state, string $search, array $page, ?int $unassignedContainer = null, bool $bounding = false): array
    {
        $this->assertState($state);
        if (mb_strlen($search)>160) throw new InvalidArgumentException('La búsqueda es demasiado larga.');
        [$sql,$args] = $this->source($type);
        $where = ['1=1'];
        if ($type !== 'zona') {
            if ($this->selection !== null) {
                if ($this->selection === []) return [];
                $states = array_map('strval',array_keys($this->selection));
                $where[] = 'c.state IN ('.implode(',',array_fill(0,count($states),'?')).')';
                array_push($args,...$states);
            }
            if ($state !== '') { $where[]='c.state=?'; $args[]=$state; }
        }
        if ($search !== '') {
            $where[]='(c.name LIKE ? OR c.code LIKE ? OR c.context LIKE ?)';
            array_push($args,...array_fill(0,3,'%'.$search.'%'));
        }
        if ($unassignedContainer !== null) {
            $where[]="NOT EXISTS (SELECT 1 FROM estructura_responsabilidades a
                JOIN estructura_integrantes_procesos ep ON ep.integrante=a.integrante AND ep.proceso=a.proceso AND ep.activo=1
                JOIN estructura e ON e.id=a.integrante AND e.activo=1 AND e.contenedor=?
                WHERE a.proceso=? AND a.tipo=? AND a.referencia=c.id)";
            array_push($args,$unassignedContainer,$this->process,$type);
        }
        $rows = $this->db->rows("SELECT c.id,c.code,c.name,c.state,c.context FROM ($sql) c WHERE ".implode(' AND ',$where)
            .' ORDER BY c.state,c.code,c.id LIMIT '.(int)$page['limit'].' OFFSET '.(int)$page['offset'],$args);
        return array_values($this->present($type,$rows,$bounding));
    }

    public function items(string $type, array $ids, bool $geometry = false, bool $retained = false): array
    {
        if ($ids === []) return [];
        [$sql,$args] = $this->source($type,$retained);
        $rows = [];
        foreach (array_chunk($ids,500) as $chunk) {
            $slots = implode(',',array_fill(0,count($chunk),'?'));
            array_push($rows,...$this->db->rows("SELECT c.id,c.code,c.name,c.state,c.context FROM ($sql) c WHERE c.id IN ($slots)",[...$args,...$chunk]));
        }
        if (!$retained || $this->forMap) {
            $rows = array_filter($rows,fn(array $row)=>$type==='zona' || ($row['state'] !== null && $this->allowed($row['state'])));
        }
        return $this->present($type,$rows,$geometry);
    }

    private function source(string $type, bool $retained = false): array
    {
        $ine = $this->releaseIds('INE');
        $districtContext = $this->forMap ? 'v.nombre_entidad' : "CONCAT_WS(' · ',v.nombre_entidad,v.version)";
        return match ($type) {
            'estado'=>["SELECT id,{$this->stateCode('id')} code,estado name,{$this->stateCode('id')} state,NULL context FROM estados",[]],
            'municipio'=>["SELECT m.id,COALESCE(NULLIF(m.clave,''),CAST(m.id AS CHAR)) code,m.municipio name,
                {$this->stateCode('m.estado')} state,e.estado context FROM municipios m JOIN estados e ON e.id=m.estado",[]],
            'seccion'=>["SELECT s.id,CAST(s.seccion AS CHAR) code,CONCAT('Sección ',s.seccion) name,
                {$this->stateCode('s.estado')} state,CONCAT_WS(' · ',e.estado,m.municipio) context FROM secciones_electorales s
                JOIN estados e ON e.id=s.estado JOIN municipios m ON m.id=s.municipio
                WHERE EXISTS(SELECT 1 FROM secciones_procesos sp WHERE sp.seccion=s.id AND sp.proceso=? AND sp.activo=1 AND sp.provisional=0)",[$this->process]],
            'distrito_federal','distrito_local'=>[
                "SELECT a.id,a.clave code,a.nombre name,v.entidad state,$districtContext context
                FROM geo_territorial_areas a JOIN geo_territorial_versiones v ON v.id=a.version AND v.publicado IS NOT NULL
                WHERE a.tipo=? AND v.fuente='INE'".($retained ? '' : " AND a.version IN ($ine)"),[$type],
            ],
            'zona'=>['SELECT id,clave code,nombre name,NULL state,NULL context FROM estructura_zonas WHERE proceso=?',[$this->process]],
            default=>throw new InvalidArgumentException('Tipo de territorio inválido.'),
        };
    }

    private function present(string $type, array $rows, bool $geometry): array
    {
        $items = [];
        foreach ($rows as $row) {
            $row['id'] = (string)$row['id'];
            $row['type'] = $type;
            $items[$row['id']] = $row;
        }
        if (!$geometry || $items === []) return $items;
        foreach (array_chunk(array_keys($items),300) as $ids) {
            foreach ($this->geometries($type,$ids) as $row) {
                $id = $row['ref'];
                if (isset($items[$id]['geometry']) || $row['geometry'] === null) continue;
                $json = $row['compressed'] ? gzdecode($row['geometry']) : $row['geometry'];
                $items[$id]['geometry'] = json_decode($json,true,512,JSON_THROW_ON_ERROR);
                $items[$id]['attribution'] = $row['attribution'];
                if (isset($this->periods[$row['version'] ?? 0])) $items[$id]['historical'] = $this->periods[$row['version']];
            }
        }
        return $items;
    }

    private function geometries(string $type, array $ids): array
    {
        $slots = implode(',',array_fill(0,count($ids),'?'));
        if ($type === 'zona') {
            return $this->db->rows("SELECT id ref,geometria geometry,0 compressed,NULL attribution
                FROM estructura_zonas WHERE proceso=? AND id IN ($slots)",[$this->process,...$ids]);
        }
        $inegi = $this->releaseIds('INEGI');
        $ine = $this->releaseIds('INE');
        $ref = match ($type) {
            'estado'=>$this->forMap ? 'e.id' : 'CAST(a.clave AS UNSIGNED)', 'municipio'=>'a.municipio', 'seccion'=>'a.seccion', default=>'a.id',
        };
        $stateLink = $this->forMap ? $this->stateCode('e.id').' = a.clave' : 'e.id=CAST(a.clave AS UNSIGNED)
                AND e.estado COLLATE utf8mb4_unicode_ci=v.nombre_entidad COLLATE utf8mb4_unicode_ci';
        $sectionLink = $this->forMap ? $this->stateCode('s.estado').' = v.entidad' : 's.estado=CAST(v.entidad AS UNSIGNED)';
        $verifiedJoin = match ($type) {
            'estado'=>"JOIN estados e ON $stateLink",
            'seccion'=>"JOIN secciones_electorales s ON s.id=a.seccion AND s.seccion=CAST(a.clave AS UNSIGNED) AND $sectionLink",
            default=>'',
        };
        $where = match ($type) {
            'estado'=>"a.tipo='estado' AND a.version IN ($inegi,$ine)",
            'municipio'=>"((a.tipo='municipio' AND a.version IN ($inegi)) OR
                (a.tipo='municipio_electoral' AND a.version IN ($ine)))",
            'seccion'=>"a.tipo='seccion' AND a.version IN ($ine)",
            default=>'a.tipo=?'.($this->forMap ? " AND a.version IN ($ine)" : ''),
        };
        $args = in_array($type,['estado','municipio','seccion'],true) ? $ids : [$type,...$ids];
        return $this->db->rows("SELECT $ref ref,COALESCE(a.vista,a.detalle,old.geometria) geometry,
                (a.vista IS NULL AND a.detalle IS NOT NULL) compressed,v.atribucion attribution,v.id version
            FROM geo_territorial_areas a JOIN geo_territorial_versiones v ON v.id=a.version
            $verifiedJoin
            LEFT JOIN geo_areas old ON old.version=v.version_heredada AND old.clave=a.clave
            WHERE $where AND $ref IN ($slots)
            ORDER BY (v.fuente='INEGI') DESC,a.id DESC",$args);
    }
}
