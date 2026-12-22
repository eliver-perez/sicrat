<?php

declare(strict_types=1);

namespace App\Services\Structure;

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

    public function __construct(private StructureRepository $db, private int $process, int $organization)
    {
        $this->selection = (new Catalog(new CommonRepository($db->connection())))->policy($organization,$process);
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
        $rows = $this->db->rows('SELECT LPAD(id,2,0) code,estado name FROM estados ORDER BY estado');
        return array_values(array_filter($rows,fn(array $row)=>$this->allowed($row['code'])));
    }

    public function search(string $type, string $state, string $search, array $page, ?int $unassignedContainer = null, bool $bounding = false): array
    {
        if ($state !== '' && (!Catalog::validState($state) || !$this->allowed($state))) {
            throw new InvalidArgumentException('Entidad fuera del ámbito cartográfico.');
        }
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
        if (!$retained) {
            $rows = array_filter($rows,fn(array $row)=>$row['state'] === null || $this->allowed($row['state']));
        }
        return $this->present($type,$rows,$geometry);
    }

    private function source(string $type, bool $retained = false): array
    {
        $ine = $this->releaseIds('INE');
        return match ($type) {
            'estado'=>["SELECT id,LPAD(id,2,0) code,estado name,LPAD(id,2,0) state,NULL context FROM estados",[]],
            'municipio'=>["SELECT m.id,COALESCE(NULLIF(m.clave,''),CAST(m.id AS CHAR)) code,m.municipio name,
                LPAD(m.estado,2,0) state,e.estado context FROM municipios m JOIN estados e ON e.id=m.estado",[]],
            'seccion'=>["SELECT s.id,CAST(s.seccion AS CHAR) code,CONCAT('Sección ',s.seccion) name,
                LPAD(s.estado,2,0) state,CONCAT_WS(' · ',e.estado,m.municipio) context FROM secciones_electorales s
                JOIN estados e ON e.id=s.estado JOIN municipios m ON m.id=s.municipio",[]],
            'distrito_federal','distrito_local'=>[
                "SELECT a.id,a.clave code,a.nombre name,v.entidad state,CONCAT_WS(' · ',v.nombre_entidad,v.version) context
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
            'estado'=>'CAST(a.clave AS UNSIGNED)', 'municipio'=>'a.municipio', 'seccion'=>'a.seccion', default=>'a.id',
        };
        $verifiedJoin = match ($type) {
            'estado'=>"JOIN estados e ON e.id=CAST(a.clave AS UNSIGNED)
                AND e.estado COLLATE utf8mb4_unicode_ci=v.nombre_entidad COLLATE utf8mb4_unicode_ci",
            'seccion'=>"JOIN secciones_electorales s ON s.id=a.seccion AND s.seccion=CAST(a.clave AS UNSIGNED)
                AND s.estado=CAST(v.entidad AS UNSIGNED)",
            default=>'',
        };
        $where = match ($type) {
            'estado'=>"a.tipo='estado' AND a.version IN ($inegi,$ine)",
            'municipio'=>"((a.tipo='municipio' AND a.version IN ($inegi)) OR
                (a.tipo='municipio_electoral' AND a.version IN ($ine)))",
            'seccion'=>"a.tipo='seccion' AND a.version IN ($ine)",
            default=>'a.tipo=?',
        };
        $args = in_array($type,['estado','municipio','seccion'],true) ? $ids : [$type,...$ids];
        return $this->db->rows("SELECT $ref ref,COALESCE(a.vista,a.detalle,old.geometria) geometry,
                (a.vista IS NULL AND a.detalle IS NOT NULL) compressed,v.atribucion attribution
            FROM geo_territorial_areas a JOIN geo_territorial_versiones v ON v.id=a.version
            $verifiedJoin
            LEFT JOIN geo_areas old ON old.version=v.version_heredada AND old.clave=a.clave
            WHERE $where AND $ref IN ($slots)
            ORDER BY (v.fuente='INEGI') DESC,a.id DESC",$args);
    }
}
