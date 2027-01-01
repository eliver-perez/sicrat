<?php

declare(strict_types=1);

namespace App\Services\Territory;

use App\Core\HttpError;
use App\Repositories\CommonRepository;
use App\Services\Common\Values;
use App\Services\Operations\OperationalTime;
use InvalidArgumentException;

final class Catalog
{
    public const TYPES = [
        'INEGI'=>['estado','municipio','localidad'],
        'INE'=>['estado','municipio_electoral','distrito_local','distrito_federal','seccion'],
    ];
    public const LABELS = [
        'estado'=>'Entidad federativa','municipio'=>'Municipios geoestadísticos','municipio_electoral'=>'Municipios electorales',
        'distrito_local'=>'Distritos electorales locales','distrito_federal'=>'Distritos electorales federales',
        'seccion'=>'Secciones electorales','localidad'=>'Localidades geoestadísticas',
    ];

    // Claves oficiales de entidad. La tabla operativa estados utiliza identificadores internos.
    public const STATES = [
        '01'=>'Aguascalientes','02'=>'Baja California','03'=>'Baja California Sur','04'=>'Campeche',
        '05'=>'Coahuila de Zaragoza','06'=>'Colima','07'=>'Chiapas','08'=>'Chihuahua','09'=>'Ciudad de México',
        '10'=>'Durango','11'=>'Guanajuato','12'=>'Guerrero','13'=>'Hidalgo','14'=>'Jalisco','15'=>'México',
        '16'=>'Michoacán de Ocampo','17'=>'Morelos','18'=>'Nayarit','19'=>'Nuevo León','20'=>'Oaxaca',
        '21'=>'Puebla','22'=>'Querétaro','23'=>'Quintana Roo','24'=>'San Luis Potosí','25'=>'Sinaloa',
        '26'=>'Sonora','27'=>'Tabasco','28'=>'Tamaulipas','29'=>'Tlaxcala','30'=>'Veracruz de Ignacio de la Llave',
        '31'=>'Yucatán','32'=>'Zacatecas',
    ];

    public function __construct(private CommonRepository $db) {}

    public static function validState(mixed $state): bool
    {
        return is_string($state) && preg_match('/^(0[1-9]|[12][0-9]|3[0-2])$/D',$state)===1;
    }

    public static function validVersion(mixed $version): bool
    {
        return is_string($version) && preg_match('/^[A-Za-z0-9][A-Za-z0-9_.-]{0,63}$/D',$version)===1;
    }

    public static function validCode(mixed $code): bool
    {
        return is_string($code) && preg_match('/^[A-Za-z0-9][A-Za-z0-9_.-]{0,19}$/D',$code)===1;
    }

    public function release(string $state, string $source, string $version, bool $published = true): array
    {
        if (!self::validState($state) || !isset(self::TYPES[$source]) || !self::validVersion($version)) {
            throw new InvalidArgumentException('Identidad territorial inválida.');
        }
        return $this->db->one('SELECT * FROM geo_territorial_versiones WHERE fuente=? AND entidad=? AND version=?'
            .($published ? ' AND publicado IS NOT NULL' : ''),[$source,$state,$version])
            ?? throw new HttpError('Versión territorial no disponible.',404);
    }

    public function activate(string $state, string $source, string $version, bool $historical = false): void
    {
        $this->db->transaction(function () use ($state,$source,$version,$historical) {
            $release = $this->release($state,$source,$version,false);
            $manifest = $this->manifest($release);
            if (!$historical && ($manifest['historical_only'] ?? false)) {
                throw new InvalidArgumentException('Esta edición se publicó para consulta histórica.');
            }
            $layers = array_column($this->db->rows('SELECT tipo,COUNT(*) total FROM geo_territorial_areas WHERE version=? GROUP BY tipo',
                [$release['id']]),'total','tipo');
            $required = array_diff(self::TYPES[$source],['localidad']);
            $current = $this->db->one('SELECT version FROM geo_territorial_activas WHERE fuente=? AND entidad=? FOR UPDATE',[$source,$state]);
            if ($current && !$historical) {
                $previousTypes = $this->db->rows('SELECT DISTINCT tipo FROM geo_territorial_areas WHERE version=?',[$current['version']]);
                $required = array_unique([...$required,...array_column($previousTypes,'tipo')]);
            }
            if (array_diff($required,array_keys($layers)) || ($manifest['validation']['pending'] ?? 0)>0) {
                throw new InvalidArgumentException('Versión incompleta. Revisa capas y relaciones pendientes.');
            }
            if ($source==='INE') {
                $gap = $this->db->one("SELECT a.id FROM geo_territorial_areas a WHERE a.version=? AND a.tipo='seccion'
                    AND (SELECT COUNT(DISTINCT r.tipo_destino) FROM geo_territorial_relaciones r WHERE r.origen=a.id
                    AND r.destino IS NOT NULL AND r.tipo_destino IN ('municipio_electoral','distrito_local','distrito_federal'))<>3 LIMIT 1",[$release['id']]);
                if ($gap) throw new InvalidArgumentException('Hay secciones sin relaciones electorales oficiales completas.');
            }
            $instant=OperationalTime::now();
            $this->db->execute('UPDATE geo_territorial_versiones SET publicado=?,publicado_utc=? WHERE id=? AND publicado IS NULL',[
                OperationalTime::local($instant),$instant,$release['id'],
            ]);
            if ($historical) return;
            $this->db->execute('INSERT INTO geo_territorial_activas (fuente,entidad,version,activado_utc) VALUES (?,?,?,?)
                ON DUPLICATE KEY UPDATE activado_utc=IF(version=VALUES(version),activado_utc,VALUES(activado_utc)),
                version=VALUES(version)',[$source,$state,$release['id'],$instant]);
        });
    }

    private function manifest(array $release): array
    {
        return json_decode($release['manifiesto'],true,512,JSON_THROW_ON_ERROR);
    }

    private function metadata(array $row): array
    {
        return ['state'=>$row['entidad'],'name'=>$row['nombre_entidad'],'source'=>$row['fuente'],'version'=>$row['version'],
            'cutoff'=>$row['corte'],'catalog_cutoff'=>$this->manifest($row)['catalog_cutoff'] ?? null,'downloaded'=>$row['extraccion'],'attribution'=>$row['atribucion'],'reference'=>$row['referencia'],
            'valid_from'=>$row['vigencia_desde'],'valid_to'=>$row['vigencia_hasta'],'process'=>$row['proceso'],'process_evidence'=>$row['evidencia_proceso']];
    }

    public function inventory(): array
    {
        $rows = $this->db->rows('SELECT v.*,a.version activa,a.activado_utc FROM geo_territorial_versiones v
            LEFT JOIN geo_territorial_activas a ON a.version=v.id ORDER BY v.nombre_entidad,v.fuente,v.corte DESC,v.id DESC');
        $layers = $this->db->rows('SELECT a.version,a.tipo,COUNT(*) total,
                SUM(a.municipio IS NOT NULL OR a.seccion IS NOT NULL OR m.municipio IS NOT NULL) vinculados
            FROM geo_territorial_areas a JOIN geo_territorial_versiones v ON v.id=a.version
            LEFT JOIN geo_municipios_vinculos m ON m.version=v.version_heredada AND m.clave=a.clave GROUP BY a.version,a.tipo');
        $relations = $this->db->rows('SELECT version,COUNT(destino) total FROM geo_territorial_relaciones GROUP BY version');
        $byVersion = [];
        foreach ($layers as $layer) $byVersion[$layer['version']][$layer['tipo']] = ['count'=>(int)$layer['total'],'linked'=>(int)$layer['vinculados']];
        $verified = array_column($relations,'total','version');
        return array_map(fn ($row)=>$this->metadata($row) + [
            'status'=>$row['activa'] ? 'activa' : ($row['publicado'] ? 'histórica' : 'preparada'),
            'layers'=>$byVersion[$row['id']] ?? [],'relations'=>(int)($verified[$row['id']] ?? 0),
            'validation'=>$this->manifest($row)['validation'],'bytes'=>(int)$row['bytes'],
            'imported'=>OperationalTime::local($row['importado_utc'],$row['importado']),
            'importado_utc'=>OperationalTime::iso($row['importado_utc']),'publicado_utc'=>OperationalTime::iso($row['publicado_utc']),
            'activado_utc'=>OperationalTime::iso($row['activado_utc']),
        ],$rows);
    }

    public function policy(?int $organization, ?int $process, bool $inherit = true): ?array
    {
        if ($process) {
            $row = $this->db->one('SELECT t.seleccion,e.organizacion FROM procesos_electorales e
                LEFT JOIN geo_territorial_eleccion t ON e.id=t.contexto WHERE e.id=?',[$process]);
            if (isset($row['seleccion'])) return json_decode($row['seleccion'],true,512,JSON_THROW_ON_ERROR);
            if (!$inherit) return null;
            $organization = isset($row['organizacion']) ? (int)$row['organizacion'] : $organization;
        }
        $row = $organization ? $this->db->one('SELECT seleccion FROM geo_territorial_organizacion WHERE contexto=?',[$organization]) : null;
        return $row ? json_decode($row['seleccion'],true,512,JSON_THROW_ON_ERROR) : null;
    }

    public function effectivePolicy(int $organization, ?int $process, ?int $user = null): array
    {
        $selection = $this->policy($organization,null) ?? [];
        $election = $process ? $this->policy($organization,$process,false) : null;
        if ($election !== null) {
            $selection = array_intersect_key($selection,$election);
            foreach ($selection as $state=>&$pin) $pin = $election[$state] + $pin;
            unset($pin);
        }
        $individual = $user ? $this->userPolicy($organization,$user) : null;
        return $individual === null ? $selection : array_intersect_key($selection,array_flip($individual));
    }

    public function userPolicy(int $organization, int $user): ?array
    {
        $row = $this->db->one('SELECT seleccion FROM geo_territorial_usuario WHERE organizacion=? AND usuario=?',[$organization,$user]);
        return $row ? json_decode($row['seleccion'],true,512,JSON_THROW_ON_ERROR) : null;
    }

    public function setUserPolicy(int $organization, int $user, ?array $selection): void
    {
        if ($selection !== null && (!array_is_list($selection) || array_filter($selection,static fn($state)=>!self::validState($state)))) {
            throw new InvalidArgumentException('Selección territorial inválida.');
        }
        $this->db->transaction(function () use ($organization,$user,$selection) {
            $this->lockOrganization($organization);
            if (!$this->db->one('SELECT id FROM usuarios WHERE id=? AND organizacion=? FOR UPDATE',[$user,$organization])) {
                throw new HttpError('Cuenta no disponible en la organización.',404);
            }
            if ($selection === null) {
                $this->db->execute('DELETE FROM geo_territorial_usuario WHERE organizacion=? AND usuario=?',[$organization,$user]);
                return;
            }
            if (array_diff($selection,array_keys($this->policy($organization,null) ?? []))) {
                throw new InvalidArgumentException('Selecciona estados autorizados para la organización.');
            }
            $this->db->execute('INSERT INTO geo_territorial_usuario (organizacion,usuario,seleccion) VALUES (?,?,?)
                ON DUPLICATE KEY UPDATE seleccion=VALUES(seleccion)',[$organization,$user,Values::json(array_values(array_unique($selection)))]);
        });
    }

    private function lockOrganization(int $organization): void
    {
        if (!$this->db->one('SELECT id FROM organizaciones WHERE id=? FOR UPDATE',[$organization])) {
            throw new HttpError('Organización no disponible.',404);
        }
    }

    public function setPolicy(int $organization, ?int $process, ?array $selection): void
    {
        $this->db->transaction(function () use ($organization,$process,$selection) {
            $this->lockOrganization($organization);
            if ($process && !$this->db->one('SELECT id FROM procesos_electorales WHERE id=? AND organizacion=?',[$process,$organization])) {
                throw new HttpError('Contexto territorial no disponible.',404);
            }
            $table = $process ? 'geo_territorial_eleccion' : 'geo_territorial_organizacion';
            $context = $process ?? $organization;
            if ($selection === null) {
                $this->db->execute("DELETE FROM $table WHERE contexto=?",[$context]);
                return;
            }
            if ($process && array_diff_key($selection,$this->policy($organization,null) ?? [])) {
                throw new InvalidArgumentException('Selecciona estados autorizados para la organización.');
            }
            foreach ($selection as $state=>$pin) {
                if (!self::validState((string)$state) || !is_array($pin) || array_diff(array_keys($pin),array_keys(self::TYPES))) {
                    throw new InvalidArgumentException('Selección territorial inválida.');
                }
                foreach ($pin as $source=>$version) {
                    if (!self::validVersion($version)) throw new InvalidArgumentException('Versión territorial inválida.');
                    $release = $this->release((string)$state,$source,$version);
                    if ($process && $source==='INE' && !$release['evidencia_proceso']) {
                        throw new InvalidArgumentException('La versión carece de evidencia oficial de proceso electoral.');
                    }
                }
            }
            $this->db->execute("INSERT INTO $table (contexto,seleccion) VALUES (?,?) ON DUPLICATE KEY UPDATE seleccion=VALUES(seleccion)",
                [$context,Values::json((object)$selection)]);
        });
    }

    /** Capas publicadas que coinciden con la versión preferida o activa de cada fuente. */
    public function selectedLayers(array $selection): array
    {
        if ($selection === []) return [];
        $states = implode(',',array_fill(0,count($selection),'?'));
        $rows = $this->db->rows("SELECT v.id,v.entidad,v.fuente,v.version,v.version_heredada,v.atribucion,v.referencia,
                v.proceso,v.vigencia_desde,v.vigencia_hasta,v.corte,(active.version=v.id) activa,a.tipo
            FROM geo_territorial_versiones v
            LEFT JOIN geo_territorial_activas active ON active.entidad=v.entidad AND active.fuente=v.fuente
            JOIN (SELECT version,tipo FROM geo_territorial_areas GROUP BY version,tipo) a ON a.version=v.id
            WHERE v.publicado IS NOT NULL AND v.entidad IN ($states)",array_keys($selection));
        $layers = [];
        foreach ($rows as $row) {
            $pin = $selection[$row['entidad']][$row['fuente']] ?? null;
            if ($pin === null ? $row['activa'] : $pin === $row['version']) {
                $layers[$row['entidad']][$row['fuente']][$row['tipo']] = $row;
            }
        }
        return $layers;
    }

    public static function historicalPeriod(array $release): ?string
    {
        if ($release['activa']) return null;
        if ($release['proceso']) return $release['proceso'];
        $start = $release['vigencia_desde'];
        $end = $release['vigencia_hasta'];
        return $start && $end ? "$start a $end" : ($start ?? $end ?? $release['corte'] ?? 'Periodo sin confirmar');
    }

    public function index(?array $policy): array
    {
        $states = [];
        foreach ($this->inventory() as $release) {
            $state = $release['state'];
            if ($release['status']==='preparada' || $policy!==null && !array_key_exists($state,$policy)) continue;
            $pin = $policy[$state][$release['source']] ?? null;
            $release = array_intersect_key($release,array_flip(['source','version','cutoff','status','layers','process']));
            $release['preferred'] = $pin ? $pin===$release['version'] : $release['status']==='activa';
            $states[$state] ??= ['code'=>$state,'name'=>$this->stateName($state),'versions'=>[]];
            $states[$state]['versions'][] = $release;
        }
        return ['states'=>array_values($states),'types'=>self::LABELS];
    }

    private function stateName(string $state): string
    {
        return $this->db->one("SELECT nombre_entidad FROM geo_territorial_versiones WHERE entidad=? AND publicado IS NOT NULL
            ORDER BY (fuente='INEGI') DESC,corte DESC,id DESC LIMIT 1",[$state])['nombre_entidad'];
    }

    public function areas(array $release, string $type): array
    {
        $this->assertType($release,$type);
        return $this->db->rows('SELECT clave code,nombre name,oeste west,sur south,este east,norte north FROM geo_territorial_areas
            WHERE version=? AND tipo=? ORDER BY clave',[$release['id'],$type]);
    }

    private function assertType(array $release, string $type): void
    {
        if (!in_array($type,self::TYPES[$release['fuente']],true)) throw new InvalidArgumentException('División territorial inválida.');
    }

    public function shapes(array $release, string $type, ?array $bbox = null, ?string $code = null, bool $detail = false, array $parents = [], bool $technical = true): array
    {
        $this->assertType($release,$type);
        if (($detail || $code!==null) && !self::validCode($code)) throw new InvalidArgumentException('Clave oficial inválida.');
        $where = ['a.version=?','a.tipo=?'];
        $params = [$release['id'],$type];
        if ($parents) {
            $where[] = self::sectionMembership($parents);
            array_push($params,...$parents);
        }
        if ($code!==null) {
            $where[] = 'a.clave=?';
            $params[] = $code;
        } elseif ($bbox!==null) {
            [$west,$south,$east,$north] = $bbox;
            $where[] = '(a.oeste IS NULL OR (a.oeste<=? AND a.este>=? AND a.sur<=? AND a.norte>=?))';
            array_push($params,$east,$west,$north,$south);
        } elseif (!$parents && in_array($type,['seccion','localidad'],true)) {
            throw new InvalidArgumentException('Indica el área visible para esta división territorial.');
        }
        $limit = $code===null && in_array($type,['seccion','localidad'],true) ? ($technical ? 1500 : 450) : 1000;
        $field = $detail ? 'COALESCE(a.detalle,old.geometria)' : 'COALESCE(a.vista,a.detalle,old.geometria)';
        $compressed = $detail ? 'a.detalle IS NOT NULL' : 'a.vista IS NULL AND a.detalle IS NOT NULL';
        $rows = $this->db->rows("SELECT a.clave,a.nombre,$field geometria,($compressed) comprimida
            FROM geo_territorial_areas a LEFT JOIN geo_areas old ON old.version=? AND old.clave=a.clave WHERE ".implode(' AND ',$where)
            .' ORDER BY a.clave LIMIT '.($limit+1),[$release['version_heredada'],...$params]);
        $features = [];
        foreach (array_slice($rows,0,$limit) as $row) {
            $geometry = $row['comprimida'] ? gzdecode($row['geometria']) : $row['geometria'];
            $features[] = ['type'=>'Feature','geometry'=>json_decode($geometry,true,512,JSON_THROW_ON_ERROR),
                'properties'=>['code'=>$row['clave'],'name'=>$row['nombre'],'type'=>$type]];
        }
        return ['type'=>'FeatureCollection','features'=>$features,'truncated'=>count($rows)>$limit,'metadata'=>$technical ? $this->metadata($release) : self::credits($release)];
    }

    public static function sectionMembership(array $parents): string
    {
        $slots = implode(',',array_fill(0,count($parents),'?'));
        return "a.id IN (SELECT r.origen FROM geo_territorial_relaciones r
            WHERE r.destino IN ($slots) AND r.tipo='pertenece' AND r.version=a.version)";
    }

    public static function credits(array $release): array
    {
        return ['attribution'=>$release['atribucion'],'reference'=>$release['referencia'],
            'historical'=>self::historicalPeriod($release)];
    }

    public function item(array $release, string $type, string $code): array
    {
        $this->assertType($release,$type);
        if (!self::validCode($code)) throw new InvalidArgumentException('Clave oficial inválida.');
        $area = $this->db->one('SELECT id,clave code,nombre name FROM geo_territorial_areas WHERE version=? AND tipo=? AND clave=?',
            [$release['id'],$type,$code]) ?? throw new HttpError('Área territorial no disponible.',404);
        $relations = $this->db->rows('SELECT r.tipo_destino type,r.clave_destino code,d.nombre name,r.evidencia evidence
            FROM geo_territorial_relaciones r LEFT JOIN geo_territorial_areas d ON d.id=r.destino WHERE r.origen=? ORDER BY r.tipo_destino',[$area['id']]);
        $equivalences = $this->db->rows('SELECT v.fuente source,v.version,e.tipo_destino type,e.clave_destino code,a.nombre name,e.evidencia evidence
            FROM geo_territorial_equivalencias e JOIN geo_territorial_versiones v ON v.id=e.version_destino AND v.publicado IS NOT NULL
            LEFT JOIN geo_territorial_areas a ON a.id=e.destino WHERE e.origen=? ORDER BY v.fuente,v.version,e.clave_destino',[$area['id']]);
        $sections = $this->db->one("SELECT COUNT(*) total FROM geo_territorial_relaciones r
            JOIN geo_territorial_areas a ON a.id=r.origen AND a.tipo='seccion' WHERE r.destino=?",[$area['id']]);
        $item = ['code'=>$area['code'],'name'=>$area['name'],'type'=>$type,'relations'=>$relations,'equivalences'=>$equivalences,
            'sections'=>(int)$sections['total'] ?: null,'metadata'=>$this->metadata($release)];
        return $item;
    }

    private static function municipalityName(string $name): string
    {
        $name=\App\Services\PostalCatalog::key($name);
        return trim(strtr(" $name ",[' DR '=>' DOCTOR ',' GRAL '=>' GENERAL ']));
    }

    public function link(int $release): void
    {
        // La coincidencia exige clave y nombre oficiales bajo la entidad del paquete, con una sola fila candidata.
        $rows = $this->db->rows("SELECT a.id,MIN(m.id) municipio FROM geo_territorial_areas a
            JOIN geo_territorial_versiones v ON v.id=a.version
            JOIN estados e ON e.estado COLLATE utf8mb4_unicode_ci=v.nombre_entidad COLLATE utf8mb4_unicode_ci
            JOIN municipios m ON m.estado=e.id AND m.municipio COLLATE utf8mb4_unicode_ci=a.nombre COLLATE utf8mb4_unicode_ci
            AND (m.clave=a.clave OR (CHAR_LENGTH(m.clave) BETWEEN 1 AND 3 AND LPAD(m.clave,3,'0')=RIGHT(a.clave,3)))
            WHERE v.fuente<>'INE' AND a.version=? AND a.tipo IN ('municipio','municipio_electoral') GROUP BY a.id HAVING COUNT(*)=1",[$release]);
        foreach ($rows as $row) $this->db->execute('UPDATE geo_territorial_areas SET municipio=? WHERE id=?',[$row['municipio'],$row['id']]);
        // Las claves municipales electorales del INE y las geoestadísticas de INEGI difieren.
        // Sólo se vincula una coincidencia nominal única dentro de la misma entidad.
        $releaseRow=$this->db->one('SELECT fuente,nombre_entidad FROM geo_territorial_versiones WHERE id=?',[$release]);
        if ($releaseRow && $releaseRow['fuente']==='INE') {
            $municipalities=$this->db->rows('SELECT m.id,m.municipio FROM municipios m JOIN estados e ON e.id=m.estado WHERE e.estado=?',[$releaseRow['nombre_entidad']]);
            $byName=[];
            foreach ($municipalities as $city) $byName[self::municipalityName($city['municipio'])][]=(int)$city['id'];
            foreach ($this->db->rows("SELECT id,nombre FROM geo_territorial_areas WHERE version=? AND tipo='municipio_electoral'",[$release]) as $area) {
                $matches=$byName[self::municipalityName($area['nombre'])] ?? [];
                if (count($matches)===1) $this->db->execute('UPDATE geo_territorial_areas SET municipio=? WHERE id=?',[$matches[0],$area['id']]);
            }
        }
        $sections = $this->db->rows("SELECT a.id,MIN(s.id) seccion FROM geo_territorial_areas a
            JOIN geo_territorial_relaciones rm ON rm.origen=a.id AND rm.tipo_destino='municipio_electoral'
            JOIN geo_territorial_areas m ON m.id=rm.destino AND m.municipio IS NOT NULL
            JOIN geo_territorial_relaciones rl ON rl.origen=a.id AND rl.tipo_destino='distrito_local' AND rl.destino IS NOT NULL
            JOIN geo_territorial_relaciones rf ON rf.origen=a.id AND rf.tipo_destino='distrito_federal' AND rf.destino IS NOT NULL
            JOIN secciones_electorales s ON s.municipio=m.municipio AND s.seccion=CAST(a.clave AS UNSIGNED)
              AND s.distrito_local=CAST(rl.clave_destino AS UNSIGNED) AND s.distrito_federal=CAST(rf.clave_destino AS UNSIGNED)
            WHERE a.version=? AND a.tipo='seccion' AND a.clave REGEXP '^[0-9]+$'
            GROUP BY a.id HAVING COUNT(*)=1",[$release]);
        foreach ($sections as $row) $this->db->execute('UPDATE geo_territorial_areas SET seccion=? WHERE id=?',[$row['seccion'],$row['id']]);
    }

    /** Recibe una ubicación pública ya autorizada por el módulo que la obtiene. */
    public function locatePublic(array $release, string $type, float $longitude, float $latitude, ?float $precision): array
    {
        $this->assertType($release,$type);
        if (!is_finite($longitude) || !is_finite($latitude) || abs($longitude)>180 || abs($latitude)>90) {
            throw new InvalidArgumentException('Ubicación inválida.');
        }
        if ($precision===null || !is_finite($precision) || $precision<0 || $precision>150 || $release['version_heredada']) {
            return ['status'=>'precision_insuficiente','matches'=>[]];
        }
        $m = max(.01,$precision);
        $dx = $m/max(1,111_195*cos(deg2rad($latitude)));
        $dy = $m/111_195;
        $rows = $this->db->rows('SELECT clave code,nombre name,detalle FROM geo_territorial_areas WHERE version=? AND tipo=?
            AND oeste<=? AND este>=? AND sur<=? AND norte>=?',[$release['id'],$type,$longitude+$dx,$longitude-$dx,$latitude+$dy,$latitude-$dy]);
        $matches = [];
        $ambiguous = false;
        foreach ($rows as $row) {
            $geometry = json_decode(gzdecode($row['detalle']),true,512,JSON_THROW_ON_ERROR);
            if ($geometry['type']==='Point') continue;
            $position = Geometry::position($geometry,$longitude,$latitude,$precision);
            if ($position==='limite') $ambiguous = true;
            if ($position!=='exterior') $matches[] = ['code'=>$row['code'],'name'=>$row['name'],'position'=>$position];
        }
        return ['status'=>$ambiguous || count($matches)>1 ? 'limite_ambiguo' : ($matches ? 'interior' : 'exterior'),'matches'=>$matches];
    }
}
