<?php

declare(strict_types=1);

namespace App\Services\Territory;

use App\Core\{Auth,HttpError,Pagination};
use App\Repositories\{CommonRepository,ModuleRepository};
use App\Services\Common\Access;
use InvalidArgumentException;

final class Explorer
{
    private const DIVISIONS = [
        'municipio'=>'Municipios','distrito_federal'=>'Distritos federales','distrito_local'=>'Distritos locales',
        'seccion'=>'Secciones electorales','estado'=>'Estado','localidad'=>'Localidades',
    ];

    private Catalog $catalog;

    public function __construct(private CommonRepository $db)
    {
        $this->catalog = new Catalog($db);
    }

    public function context(): array
    {
        $access = new Access($this->db);
        $actor = $access->actor();
        $process = Auth::processId();
        $modules = new ModuleRepository($this->db->connection());
        $organization = Auth::isSuperAdmin() && $process !== null ? $modules->processOrganization($process) : Auth::organizationId();
        if (!$organization) throw new HttpError('Selecciona una organización de trabajo.',403);
        $access->context($organization,$process,'territorio.ver',$actor);
        if (!in_array('territorio',$modules->enabledCodes($organization,$process),true)) {
            throw new HttpError('Territorio no está habilitado en este contexto.',403);
        }
        return [$organization,$process,$actor];
    }

    public function index(array $policy): array
    {
        $layers = $this->catalog->selectedLayers($policy);
        $states = [];
        foreach (Catalog::STATES as $code=>$name) {
            if (!array_key_exists($code,$policy)) continue;
            $resolved = $this->divisions($layers[$code] ?? []);
            $states[] = ['code'=>(string)$code,'name'=>$name,'divisions'=>array_map(
                static fn($release)=>['available'=>true,'historical'=>Catalog::historicalPeriod($release)],$resolved)];
        }
        return ['states'=>$states,'types'=>self::DIVISIONS];
    }

    private function divisions(array $sources): array
    {
        $geographic = $sources['INEGI'] ?? [];
        $electoral = $sources['INE'] ?? [];
        return array_filter([
            'estado'=>$geographic['estado'] ?? $electoral['estado'] ?? null,
            'municipio'=>$geographic['municipio'] ?? $electoral['municipio_electoral'] ?? null,
            'distrito_federal'=>$electoral['distrito_federal'] ?? null,
            'distrito_local'=>$electoral['distrito_local'] ?? null,
            'seccion'=>$electoral['seccion'] ?? null,
            'localidad'=>$geographic['localidad'] ?? null,
        ]);
    }

    public function layer(array $policy, string $state, string $type, string $mode, ?string $code, ?array $bbox,
        ?string $parentType, ?string $parentCode, string $search, int $offset, int $limit, ?string $branch = null): array
    {
        if (!Catalog::validState($state) || !array_key_exists($state,$policy)) throw new HttpError('Estado no autorizado.',404);
        if (!isset(self::DIVISIONS[$type]) || $code !== null && !Catalog::validCode($code)
            || ($parentType !== null || $parentCode !== null) && (!$parentType || !Catalog::validCode($parentCode) || $type !== 'seccion')) {
            throw new InvalidArgumentException('Consulta territorial inválida.');
        }
        $layers = $this->divisions($this->catalog->selectedLayers([$state=>$policy[$state]])[$state] ?? []);
        $release = $layers[$type] ?? throw new HttpError('Cartografía no disponible para esta división.',404);
        $parents = $parentType !== null ? $this->parentIds($layers,
            $this->area($layers[$parentType] ?? throw new HttpError('Territorio no disponible.',404),$parentCode),$parentType) : [];
        if ($parentType !== null && !$parents) throw new HttpError('No hay una relación oficial disponible.',404);

        if ($mode === 'list') return $this->listing($release,$parents,$search,$offset,$limit);
        if (in_array($mode,['info','people','members'],true)) {
            $area = $this->area($release,$code ?? '',$parents);
            $records = (new AreaRecords($this->db))->query($this->context(),$state,$type,$area,$layers['seccion'] ?? null,
                $this->parentIds($layers,$area,$type),$mode,$search,$offset,$limit,$branch);
            if ($mode!=='info') {
                if (!isset($records['items'])) throw new HttpError('La consulta nominal no está disponible en este contexto.',403);
                return $records;
            }
            $result = $this->info($layers,$release,$area,$type) + $records;
            return $result + ['state'=>Catalog::STATES[$state]];
        }
        if (in_array($mode,['view','detail'],true)) {
            $collection = $this->catalog->shapes($release,$release['tipo'],$bbox,$code,$mode==='detail',$parents,false);
            foreach ($collection['features'] as &$feature) $feature['properties']['type'] = $type;
            return $collection;
        }
        throw new InvalidArgumentException('Modo territorial inválido.');
    }

    private function area(array $release, string $code, array $parents = []): array
    {
        $where = $parents ? ' AND '.Catalog::sectionMembership($parents) : '';
        return $this->db->one("SELECT a.id,a.version,a.clave code,a.nombre name,COALESCE(a.municipio,legacy.municipio) municipio
            FROM geo_territorial_areas a LEFT JOIN geo_municipios_vinculos legacy ON legacy.version=? AND legacy.clave=a.clave
            WHERE a.version=? AND a.tipo=? AND a.clave=?$where",
            [$release['version_heredada'],$release['id'],$release['tipo'],$code,...$parents])
            ?? throw new HttpError('Territorio no disponible.',404);
    }

    private function listing(array $release, array $parents, string $search, int $offset, int $limit): array
    {
        $where = $parents ? ' AND '.Catalog::sectionMembership($parents) : '';
        $params = [$release['id'],$release['tipo'],...$parents];
        if ($search !== '') {
            $where .= " AND (LOCATE(?,a.clave)>0 OR LOCATE(?,a.nombre COLLATE utf8mb4_unicode_ci)>0)";
            array_push($params,$search,$search);
        }
        $rows = $this->db->rows("SELECT a.clave code,a.nombre name FROM geo_territorial_areas a
            WHERE a.version=? AND a.tipo=?$where ORDER BY a.clave LIMIT ".($limit+1)." OFFSET $offset",$params);
        return ['areas'=>array_slice($rows,0,$limit),'pagination'=>Pagination::response($rows,$limit,$offset)];
    }

    private function parentIds(array $layers, array $area, string $type): array
    {
        $sections = $layers['seccion'] ?? null;
        if ($sections && $type==='estado') {
            return array_column($this->db->rows("SELECT id FROM geo_territorial_areas WHERE version=? AND tipo='municipio_electoral'",[$sections['id']]),'id');
        }
        if (!$sections || !in_array($type,['municipio','distrito_local','distrito_federal'],true)) return [];
        if ((int)$area['version'] === (int)$sections['id']) return [$area['id']];
        if ($type !== 'municipio') return [];
        $rows = $this->db->rows("SELECT a.id FROM geo_territorial_areas a
            WHERE a.version=? AND a.tipo='municipio_electoral' AND (
                a.municipio=? OR EXISTS (SELECT 1 FROM geo_territorial_equivalencias e WHERE e.origen=? AND e.destino=a.id)
                OR EXISTS (SELECT 1 FROM geo_territorial_equivalencias e WHERE e.origen=a.id AND e.destino=?))",
            [$sections['id'],$area['municipio'],$area['id'],$area['id']]);
        return array_column($rows,'id');
    }

    private function info(array $layers, array $release, array $area, string $type): array
    {
        $result = ['code'=>$area['code'],'name'=>$area['name'],'type'=>$type];
        if ($type === 'seccion') {
            $result['relations'] = $this->db->rows("SELECT d.tipo type,d.clave code,d.nombre name
                FROM geo_territorial_relaciones r JOIN geo_territorial_areas d ON d.id=r.destino
                WHERE r.version=? AND r.origen=? AND r.tipo='pertenece'
                AND d.tipo IN ('municipio_electoral','distrito_federal','distrito_local') ORDER BY d.tipo",[$release['id'],$area['id']]);
        }
        $parents = $this->parentIds($layers,$area,$type);
        if (!$parents) return $result;

        $result['sections'] = (int)$this->db->one("SELECT COUNT(*) total FROM geo_territorial_areas a
            WHERE a.version=? AND a.tipo='seccion' AND ".Catalog::sectionMembership($parents),[$layers['seccion']['id'],...$parents])['total'];
        if ($type !== 'municipio') {
            $result['municipalities'] = array_column($this->db->rows("SELECT DISTINCT m.nombre FROM geo_territorial_areas a
                JOIN geo_territorial_relaciones r ON r.origen=a.id AND r.version=a.version AND r.tipo='pertenece'
                JOIN geo_territorial_areas m ON m.id=r.destino AND m.tipo='municipio_electoral'
                WHERE a.version=? AND a.tipo='seccion' AND ".Catalog::sectionMembership($parents).' ORDER BY m.nombre',
                [$layers['seccion']['id'],...$parents]),'nombre');
        }
        return $result;
    }
}
