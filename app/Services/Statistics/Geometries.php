<?php

declare(strict_types=1);

namespace App\Services\Statistics;

use App\Repositories\CommonRepository;
use App\Services\Common\Values;
use PDO;

final class Geometries
{
    public static function install(PDO $db,string $directory): void
    {
        $repository = new CommonRepository($db);
        $file = $directory.'/catalogo.json.gz';
        $raw = gzdecode(file_get_contents($file),12_000_000);
        if ($raw===false) throw new \InvalidArgumentException('Paquete geográfico inválido.');
        $bundle = json_decode($raw,true,512,JSON_THROW_ON_ERROR);
        $version = Values::text($bundle['version'],64);
        $date = Values::date($bundle['date']);
        $repository->transaction(function () use ($repository,$directory,$bundle,$version,$date) {
            $repository->execute("INSERT IGNORE INTO geo_versiones (version,fecha,fuente,atribucion)
                VALUES (?,?,'https://www.inegi.org.mx/servicios/catalogounico/','Fuente: INEGI, Marco Geoestadístico, servicio vectorial del Catálogo Único de Claves Geoestadísticas')",[$version,$date]);
            $id = $repository->one('SELECT id FROM geo_versiones WHERE version=? AND fecha=? FOR UPDATE',[$version,$date])['id']
                ?? throw new \InvalidArgumentException('La versión geográfica tiene una fecha distinta.');
            $checked = [];
            foreach ($bundle['features'] as $feature) {
                $code = $feature['code'];
                $state = $feature['state'];
                $original = $feature['original'];
                $source = $feature['source'];
                if (!preg_match('/^(0[1-9]|[12][0-9]|3[0-2])([0-9]{3})?$/D',$code) || $state!==substr($code,0,2)
                    || !preg_match('/^[a-zA-Z0-9_.-]+\.geojson\.gz$/D',$original)
                    || !preg_match('~^https://gaia\.inegi\.org\.mx/wscatgeo/v2/geo/(mgee|mgem)/[0-9]{2,5}$~D',$source)
                    || !in_array($feature['geometry']['type'],['Polygon','MultiPolygon'],true)) {
                    throw new \InvalidArgumentException('La geometría carece de una referencia oficial válida.');
                }
                if (!isset($checked[$original])) {
                    $bytes = gzdecode(file_get_contents($directory.'/'.$original),40_000_000);
                    if ($bytes===false) throw new \InvalidArgumentException('Archivo oficial inválido.');
                    $checked[$original] = hash('sha256',$bytes);
                }
                if (!hash_equals($checked[$original],$feature['original_sha256'])) {
                    throw new \InvalidArgumentException('Falló la comprobación de integridad del original.');
                }
                self::validate($feature['geometry']);
                $geometry = Values::json($feature['geometry']);
                $population = Values::json($feature['public_population'] ?? []);
                $fingerprint = hash('sha256',$checked[$original].$geometry.$population);
                $current = $repository->one('SELECT huella FROM geo_areas WHERE version=? AND clave=?',[$id,$code]);
                if ($current && !hash_equals($current['huella'],$fingerprint)) {
                    throw new \InvalidArgumentException('La versión ya contiene una geometría diferente.');
                }
                if (!$current) $repository->execute('INSERT INTO geo_areas VALUES (?,?,?,?,?,?,?,?)',
                    [$id,$code,Values::text($feature['name'],160),$state,$geometry,$fingerprint,$source,
                        $population]);
            }
            self::bind($repository,(int)$id);
        });
    }

    private static function validate(array $geometry): void
    {
        $polygons = $geometry['type']==='Polygon' ? [$geometry['coordinates']] : $geometry['coordinates'];
        if (!$polygons) throw new \InvalidArgumentException('Geometría sin polígonos.');
        foreach ($polygons as $rings) {
            if (!$rings) throw new \InvalidArgumentException('Polígono sin anillos.');
            foreach ($rings as $ring) {
                if (count($ring)<4 || $ring[0]!==$ring[count($ring)-1]) {
                    throw new \InvalidArgumentException('Anillo GeoJSON abierto o incompleto.');
                }
                foreach ($ring as $point) {
                    if (count($point)!==2 || !is_numeric($point[0]) || !is_numeric($point[1])
                        || abs($point[0])>180 || abs($point[1])>90) throw new \InvalidArgumentException('Punto fuera de WGS84.');
                }
            }
        }
    }

    private static function bind(CommonRepository $repository,int $version): void
    {
        // Sólo claves explícitas compatibles con el estado y nombre de la misma versión.
        $matches = $repository->rows("SELECT g.clave,MIN(m.id) municipio FROM geo_areas g
            JOIN geo_areas state ON state.clave=g.entidad AND state.version=g.version
            JOIN estados e ON e.estado COLLATE utf8mb4_unicode_ci=state.nombre COLLATE utf8mb4_unicode_ci
            JOIN municipios m ON m.estado=e.id AND m.municipio COLLATE utf8mb4_unicode_ci=g.nombre COLLATE utf8mb4_unicode_ci
                AND (m.clave=g.clave OR (CHAR_LENGTH(m.clave) BETWEEN 1 AND 3 AND LPAD(m.clave,3,'0')=RIGHT(g.clave,3)))
            WHERE g.version=? AND CHAR_LENGTH(g.clave)=5 GROUP BY g.clave HAVING COUNT(*)=1",[$version]);
        foreach ($matches as $match) {
            $repository->execute('INSERT IGNORE INTO geo_municipios_vinculos VALUES (?,?,?,?)',
                [$version,$match['clave'],$match['municipio'],'Clave, nombre municipal y entidad compatibles con la misma versión INEGI']);
        }
    }

    public function __construct(private CommonRepository $repository) {}

    public function version(?string $state=null): ?array
    {
        if ($state===null) return $this->repository->one('SELECT * FROM geo_versiones ORDER BY fecha DESC,id DESC LIMIT 1');
        return $this->repository->one('SELECT v.* FROM geo_versiones v JOIN geo_areas a ON a.version=v.id AND a.clave=?
            ORDER BY v.fecha DESC,v.id DESC LIMIT 1',[$state]);
    }

    public function states(): array
    {
        return array_column($this->repository->rows('SELECT clave,MIN(nombre) nombre FROM geo_areas WHERE CHAR_LENGTH(clave)=2 GROUP BY clave ORDER BY nombre'),'nombre','clave');
    }

    public function publicPopulation(): array
    {
        $rows = $this->repository->rows('SELECT g.nombre,g.datos_publicos,v.fecha,v.version FROM geo_areas g
            JOIN geo_versiones v ON v.id=g.version WHERE CHAR_LENGTH(g.clave)=2 AND NOT EXISTS (
                SELECT 1 FROM geo_areas recent JOIN geo_versiones candidate ON candidate.id=recent.version
                WHERE recent.clave=g.clave AND (candidate.fecha>v.fecha OR (candidate.fecha=v.fecha AND candidate.id>v.id))
            ) ORDER BY g.nombre');
        $output=[];
        foreach ($rows as $row) {
            $data=json_decode($row['datos_publicos'] ?? '[]',true,512,JSON_THROW_ON_ERROR);
            if ($data) $output[]=[$row['nombre'],$data['pob_total'] ?? null,$data['pob_femenina'] ?? null,
                $data['pob_masculina'] ?? null,$row['version'],$row['fecha']];
        }
        return $output;
    }

    public function state(string $state): array
    {
        if (!preg_match('/^(0[1-9]|[12][0-9]|3[0-2])$/D',$state)) throw new \InvalidArgumentException('Clave estatal inválida.');
        $release = $this->version($state);
        if (!$release) return ['features'=>[],'metadata'=>null];
        $rows = $this->repository->rows("SELECT g.clave,g.nombre,g.geometria,CONCAT_WS(', ',m.municipio,e.estado) linked
            FROM geo_areas g LEFT JOIN geo_municipios_vinculos link ON link.version=g.version AND link.clave=g.clave
            LEFT JOIN municipios m ON m.id=link.municipio LEFT JOIN estados e ON e.id=m.estado
            WHERE g.version=? AND g.entidad=? ORDER BY g.clave",[$release['id'],$state]);
        $features = [];
        foreach ($rows as $row) {
            $features[] = ['type'=>'Feature','geometry'=>json_decode($row['geometria'],true,512,JSON_THROW_ON_ERROR),
                'properties'=>['code'=>$row['clave'],'name'=>$row['nombre'],'linked'=>$row['linked'] ?: null]];
        }
        unset($release['id']);
        return ['features'=>$features,'metadata'=>$release];
    }

    public function verifyPoint(array $address,float $longitude,float $latitude): ?array
    {
        if (empty($address['state']) || empty($address['municipality'])) return null;
        $entry = $this->repository->one("SELECT g.clave,g.geometria,v.version FROM geo_areas g
            JOIN geo_versiones v ON v.id=g.version
            JOIN geo_municipios_vinculos link ON link.version=g.version AND link.clave=g.clave
            JOIN municipios m ON m.id=link.municipio JOIN estados e ON e.id=m.estado
            WHERE m.municipio=? AND e.estado=? ORDER BY v.fecha DESC,v.id DESC LIMIT 1",
            [$address['municipality'],$address['state']]);
        if (!$entry) return null;
        $geometry = json_decode($entry['geometria'],true,512,JSON_THROW_ON_ERROR);
        $polygons = $geometry['type']==='Polygon' ? [$geometry['coordinates']] : $geometry['coordinates'];
        $inside = false;
        foreach ($polygons as $rings) {
            $outer = array_shift($rings);
            if (!self::insideRing($outer,$longitude,$latitude)) continue;
            $hole = false;
            foreach ($rings as $ring) if (self::insideRing($ring,$longitude,$latitude)) { $hole = true; break; }
            if (!$hole) { $inside = true; break; }
        }
        return ['inside'=>$inside,'code'=>$entry['clave'],'version'=>$entry['version']];
    }

    private static function insideRing(array $ring,float $x,float $y): bool
    {
        $inside = false;
        for ($index=1,$length=count($ring);$index<$length;$index++) {
            [$x1,$y1] = $ring[$index-1];
            [$x2,$y2] = $ring[$index];
            if (($y1>$y)!==($y2>$y) && $x < ($x2-$x1)*($y-$y1)/($y2-$y1)+$x1) $inside = !$inside;
        }
        return $inside;
    }
}
