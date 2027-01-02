<?php

declare(strict_types=1);

namespace App\Services\Territory;

use App\Auth\Authorization;
use App\Core\{Auth,Pagination};
use App\Repositories\{CommonRepository,ModuleRepository,PersonsRepository,ScopeRepository,StructureRepository};
use App\Services\Common\Values;
use App\Services\Structure\{SharedCoordination,TerritorialCatalog,TerritorialResponsibilities};

/** Sólo recibe áreas resueltas por Explorer dentro de la política efectiva. */
final class AreaRecords
{
    public function __construct(private CommonRepository $db) {}

    public function query(array $context,string $state,string $type,array $area,?array $sections,array $parents,
        string $mode,string $search,int $offset,int $limit,?string $branch): array
    {
        [$organization,$process] = $context;
        if (!$process || $type==='localidad') return [];
        $catalog = new TerritorialCatalog(new StructureRepository($this->db->connection()),$process,$organization,true);
        $sectionWhere = match (true) {
            $type==='seccion'=>'a.id='.(int)$area['id'],
            $type==='estado'=>'1=1',
            (bool)$parents=>Catalog::sectionMembership($parents),
            default=>'0=1',
        };
        $sectionArgs = [$process,$state,...(in_array($type,['seccion','estado'],true) ? [] : $parents)];
        $version = (int)($sections['id'] ?? 0);
        $electoral = "SELECT a.seccion FROM geo_territorial_areas a JOIN secciones_electorales s ON s.id=a.seccion
            JOIN secciones_procesos sp ON sp.seccion=s.id AND sp.proceso=? AND sp.activo=1 AND sp.provisional=0
            WHERE a.version=$version AND a.tipo='seccion' AND s.seccion=CAST(a.clave AS UNSIGNED)
            AND ".$catalog->stateCode('s.estado')."=? AND ($sectionWhere)";
        $result = [];
        $enabled = (new ModuleRepository($this->db->connection()))->enabledCodes($organization,$process);
        $nominal = in_array('personas',$enabled,true) && Authorization::canAny(['personas.ver']);
        if ($version && ($parents || in_array($type,['estado','seccion'],true)) && $nominal) {
            $people = new PersonsRepository($this->db->connection());
            $result['people'] = $people->inTerritory($electoral,$sectionArgs,$organization,$process,
                $mode==='people' ? $search : '',$offset,$limit,$mode!=='people');
        }
        if ($mode==='people') return $result['people'] ?? [];
        if (!in_array('estructura',$enabled,true) || !Authorization::canAny(['estructura.ver']) || !Authorization::canAny([TerritorialResponsibilities::READ])) return $result;
        $scope = new ScopeRepository($this->db->connection());
        [$visible,$args] = $scope->predicate('estructura.ver',$process);
        [$assigned,$extra] = $scope->predicate(TerritorialResponsibilities::READ,$process);
        $members = " FROM estructura e JOIN estructura_integrantes_procesos ep ON ep.integrante=e.id AND ep.activo=1
            JOIN estructuras_organizacionales c ON c.id=e.contenedor AND c.activo=1
            JOIN estructuras_procesos pe ON pe.estructura=c.id AND pe.proceso=ep.proceso AND pe.activo=1
            JOIN personas p ON p.id=e.persona LEFT JOIN niveles_organizacionales n ON n.id=ep.nivel
            WHERE e.activo=1 AND c.organizacion=? AND ep.proceso=? AND ($visible) AND ($assigned)";
        $params = [$organization,$process,...$args,...$extra];
        $direct = match ($type) {
            'estado'=>'a.estado IN (SELECT st.id FROM estados st WHERE '.$catalog->stateCode('st.id').'=?)',
            'municipio'=>'a.municipio=?',
            'distrito_federal','distrito_local'=>'a.area=?',
            'seccion'=>"a.seccion IN ($electoral)",
        };
        $directArgs = match ($type) {
            'estado'=>[$state],
            'municipio'=>[$area['municipio']],
            'seccion'=>$sectionArgs,
            default=>[$area['id']],
        };
        if ($version && $type!=='seccion' && ($parents || $type==='estado')) {
            $direct .= " OR a.seccion IN ($electoral)";
            array_push($directArgs,...$sectionArgs);
        }
        $reach = SharedCoordination::reach();
        [$personVisible,$personArgs] = $nominal ? $scope->predicate('personas.ver',$process) : ['0=1',[]];
        $params = [...$personArgs,...$params];
        $sql = "WITH visible AS (SELECT e.id,e.uuid,e.nodo_padre,c.uuid structure_uuid,c.nombre structure_name,
            CASE WHEN ($personVisible) THEN p.uuid END person_uuid,TRIM(CONCAT_WS(' ',p.nombre,p.paterno,p.materno)) name,n.nombre level_name $members),
            owners AS (SELECT DISTINCT a.integrante FROM estructura_responsabilidades a JOIN visible v ON v.id=a.integrante
                WHERE a.proceso=? AND ($direct)),
            links AS (SELECT r.ancestro,MAX(r.profundidad=0) direct,MAX(r.profundidad>0) indirect,
                MAX(shared.ancestro IS NOT NULL) shared_path
                FROM $reach r JOIN owners o ON o.integrante=r.descendiente
                LEFT JOIN estructura_alcance_compartido shared ON shared.ancestro=r.ancestro AND shared.descendiente=r.descendiente
                GROUP BY r.ancestro),
            related AS (SELECT v.*,l.direct,l.indirect,l.shared_path FROM links l JOIN visible v ON v.id=l.ancestro)
            SELECT v.*,b.name boss,EXISTS(SELECT 1 FROM related child WHERE child.nodo_padre=v.id) expandable
                FROM related v LEFT JOIN related b ON b.id=v.nodo_padre";
        $params = [...$params,$process,...$directArgs];
        if ($mode!=='members') {
            $counts = $this->db->one("SELECT COUNT(*) total,COALESCE(SUM(direct),0) leaders FROM ($sql) summary",$params);
            $result['members'] = (int)$counts['total'];
            $result['leaders'] = (int)$counts['leaders'];
            return $result;
        }
        $conditions = [];
        if ($branch!==null) {
            if ($branch==='roots') {
                if ($search==='') $conditions[] = 'b.id IS NULL';
            } else {
                $conditions[] = 'b.uuid=?';
                $params[] = Values::binary($branch);
            }
        }
        if ($search!=='') {
            $conditions[] = 'v.name LIKE ?';
            $params[] = "%$search%";
        }
        if ($conditions) $sql .= ' WHERE '.implode(' AND ',$conditions);
        $rows = $this->db->rows($sql.' ORDER BY v.name,v.id LIMIT '.($limit+1).' OFFSET '.$offset,$params);
        return ['items'=>array_map(static fn($row)=>[
            'id'=>Values::uuidText($row['uuid']),'structure'=>Values::uuidText($row['structure_uuid']),
            'person'=>$row['person_uuid'] ? Values::uuidText($row['person_uuid']) : null,'expandable'=>(bool)$row['expandable'],
            'name'=>$row['name'],'level'=>$row['level_name'],'container'=>$row['structure_name'],'boss'=>$row['boss'],
            'direct'=>(bool)$row['direct'],'indirect'=>(bool)$row['indirect'],'shared'=>(bool)$row['shared_path'],
        ],array_slice($rows,0,$limit)),'pagination'=>Pagination::response($rows,$limit,$offset)];
    }
}
