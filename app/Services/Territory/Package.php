<?php

declare(strict_types=1);

namespace App\Services\Territory;

use App\Repositories\CommonRepository;
use App\Services\Common\Values;
use App\Services\Operations\OperationalTime;
use InvalidArgumentException;

final class Package
{
    private array $manifest;
    private string $fingerprint;
    private int $bytes = 0;

    public function __construct(private string $directory)
    {
        $raw = file_get_contents($this->file('manifest.json'));
        $m = $this->manifest = json_decode($raw,true,512,JSON_THROW_ON_ERROR);
        $this->fingerprint = hash('sha256',$raw);
        $source = $m['source'] ?? '';
        $types = Catalog::TYPES[$source] ?? [];
        if (($m['format'] ?? null)!==2 || !$types || !Catalog::validState($m['state'] ?? '')
            || !Catalog::validVersion($m['version'] ?? '') || empty($m['layers']['estado']) || empty($m['originals'])
            || array_diff(array_keys($m['layers']),$types) || ($m['validation']['status'] ?? '')!=='verified') {
            throw new InvalidArgumentException('Manifiesto territorial inválido.');
        }
        foreach (['cutoff','valid_from','valid_to','catalog_cutoff'] as $date) {
            if (isset($m[$date])) Values::date($m[$date]);
        }
        Values::date($m['downloaded']);
        if (isset($m['valid_from'],$m['valid_to']) && $m['valid_from']>$m['valid_to']) {
            throw new InvalidArgumentException('Intervalo de vigencia inválido.');
        }
        foreach (['entity_name'=>160,'attribution'=>255,'reference'=>512] as $field=>$limit) Values::text($m[$field] ?? '',$limit);
        if (!self::official($source,$m['reference']) || isset($m['process']) && !self::official($source,$m['process_evidence'] ?? '')) {
            throw new InvalidArgumentException('Falta una referencia oficial verificable.');
        }
        $required = ['relations.json.gz'];
        foreach ($m['originals'] as $asset) {
            if (!self::official($source,$asset['url'] ?? '') || ($m['files'][$asset['file']] ?? null)!==$asset['sha256']) {
                throw new InvalidArgumentException('Referencia del original inválida.');
            }
            $required[] = $asset['file'];
        }
        foreach ($m['layers'] as $type=>$layer) {
            $required[] = $type.'.ndjson.gz';
            if (!is_int($layer['count']) || $layer['count']<1 || $layer['count']!==$layer['expected'] || !$layer['original_crs']
                || !$layer['catalogs'] || array_diff($layer['catalogs'],array_keys($m['originals']))) {
                throw new InvalidArgumentException('El inventario no coincide con el catálogo oficial de '.$type.'.');
            }
        }
        if (array_diff($required,array_keys($m['files']))) throw new InvalidArgumentException('Faltan archivos declarados en el paquete.');
        foreach ($m['files'] as $name=>$hash) {
            $file = $this->file($name);
            if (!is_string($hash) || !hash_equals($hash,hash_file('sha256',$file))) {
                throw new InvalidArgumentException('Falló SHA-256 para '.$name.'.');
            }
            $this->bytes += filesize($file);
        }
        foreach ($m['originals'] as $name=>$asset) {
            $originalHash = $asset['sha256'];
            if ($asset['file']!==$name) {
                $stream = gzopen($this->file($asset['file']),'rb');
                if (!$stream) throw new InvalidArgumentException('Archivo original ilegible: '.$name);
                $digest = hash_init('sha256');
                try {
                    while (!gzeof($stream)) {
                        $bytes = gzread($stream,1_048_576);
                        if ($bytes===false) throw new InvalidArgumentException('Archivo original incompleto: '.$name);
                        hash_update($digest,$bytes);
                    }
                } finally {
                    gzclose($stream);
                }
                $originalHash = hash_final($digest);
            }
            if (!hash_equals($originalHash,$asset['original_sha256'] ?? '')) {
                throw new InvalidArgumentException('Falló la huella del original: '.$name.'.');
            }
        }
    }

    public static function official(string $source, string $url): bool
    {
        $domains = $source==='INE' ? ['ine.mx','ieepcnl.mx','ietam.org.mx'] : ['inegi.org.mx'];
        $location = parse_url($url);
        $host = $location['host'] ?? '';
        if (($location['scheme'] ?? '')!=='https') return false;
        foreach ($domains as $domain) {
            if ($host===$domain || str_ends_with($host,'.'.$domain)) return true;
        }
        return false;
    }

    private function file(string $name): string
    {
        $path = $this->directory.'/'.$name;
        if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9_.-]{0,159}$/D',$name) || is_link($path) || !is_file($path)) {
            throw new InvalidArgumentException('Archivo faltante o inválido: '.$name);
        }
        return $path;
    }

    public function summary(?CommonRepository $db = null): array
    {
        $m = $this->manifest;
        $summary = array_intersect_key($m,array_flip(['state','source','version','cutoff','downloaded','layers','validation']));
        return $summary + ['sha256'=>$this->fingerprint,'bytes'=>$this->bytes,'existing'=>$db ? $this->existing($db)!==null : null];
    }

    private function existing(CommonRepository $db, bool $lock = false): ?array
    {
        $m = $this->manifest;
        return $db->one('SELECT id,huella FROM geo_territorial_versiones WHERE fuente=? AND entidad=? AND version=?'.($lock ? ' FOR UPDATE' : ''),
            [$m['source'],$m['state'],$m['version']]);
    }

    private function features(string $type): iterable
    {
        $stream = gzopen($this->file($type.'.ndjson.gz'),'rb');
        try {
            while (($line = gzgets($stream))!==false) {
                $feature = json_decode($line,true,512,JSON_THROW_ON_ERROR);
                $code = $feature['code'] ?? '';
                if (!Catalog::validCode($code) || !isset($this->manifest['originals'][$feature['asset'] ?? ''])) {
                    throw new InvalidArgumentException('Clave o archivo original inválido en '.$type.'.');
                }
                $bounds = Geometry::bounds($feature['exact'],$type==='localidad');
                Geometry::bounds($feature['geometry'],$type==='localidad');
                yield [$feature,$bounds];
            }
        } finally {
            gzclose($stream);
        }
    }

    public function validate(?CommonRepository $db = null, bool $install = false): array
    {
        $m = $this->manifest;
        $scan = function () use ($m,$db,$install): array {
            $previous = $db ? $this->existing($db,$install) : null;
            if ($previous && !hash_equals($previous['huella'],$this->fingerprint)) {
                throw new InvalidArgumentException('Ya existe una versión con el mismo identificador y otro contenido.');
            }
            if ($previous && $install) return $this->summary($db);
            $release = null;
            if ($install) {
                $instant=OperationalTime::now();
                $db->execute('INSERT INTO geo_territorial_versiones
                    (fuente,entidad,nombre_entidad,version,corte,extraccion,vigencia_desde,vigencia_hasta,proceso,evidencia_proceso,atribucion,referencia,huella,manifiesto,bytes,importado,importado_utc)
                    VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)',[$m['source'],$m['state'],$m['entity_name'],$m['version'],$m['cutoff'] ?? null,$m['downloaded'],
                    $m['valid_from'] ?? null,$m['valid_to'] ?? null,$m['process'] ?? null,$m['process_evidence'] ?? null,
                    $m['attribution'],$m['reference'],$this->fingerprint,Values::json($m),$this->bytes,OperationalTime::local($instant),$instant]);
                $release = (int)$db->connection()->lastInsertId();
            }
            $all = [];
            $insert = $install ? $db->connection()->prepare('INSERT INTO geo_territorial_areas
                (version,tipo,clave,nombre,oeste,sur,este,norte,vista,detalle,huella,original) VALUES (?,?,?,?,?,?,?,?,?,?,?,?)') : null;
            foreach ($m['layers'] as $type=>$info) {
                foreach ($this->features($type) as [$feature,$bounds]) {
                    $code = $feature['code'];
                    if (isset($all[$type][$code]) || $type==='estado' && $code!==$m['state']) {
                        throw new InvalidArgumentException('Clave repetida o incompatible: '.$type.'/'.$code);
                    }
                    $name = Values::text($feature['name'] ?? '',160,true) ?: Catalog::LABELS[$type].' '.$code;
                    $all[$type][$code] = true;
                    if ($insert) {
                        $exact = Values::json($feature['exact']);
                        $view = $feature['geometry']===$feature['exact'] ? null : Values::json($feature['geometry']);
                        $insert->execute([$release,$type,$code,$name,...$bounds,$view,gzencode($exact,6),
                            hash('sha256',$m['originals'][$feature['asset']]['original_sha256'].$exact),$feature['asset']]);
                        $all[$type][$code] = (int)$db->connection()->lastInsertId();
                    }
                }
                if (count($all[$type] ?? [])!==$info['count']) throw new InvalidArgumentException('Cantidad inesperada de '.$type.'.');
            }
            $seen = $this->relations($m,$all,$db,$release);
            if ($install) (new Catalog($db))->link($release);
            if (isset($m['equivalences'])) {
                $equivalences = $m['equivalences'];
                if (!is_array($equivalences) || !array_is_list($equivalences)) throw new InvalidArgumentException('Equivalencias inválidas.');
                foreach ($equivalences as $entry) {
                    $evidence = $m['originals'][$entry['asset'] ?? ''] ?? null;
                    $origin = $all[$entry['from_type'] ?? ''][$entry['from_code'] ?? ''] ?? null;
                    $type = $entry['to_type'] ?? '';
                    $code = $entry['to_code'] ?? '';
                    $targetSource = $entry['source'] ?? '';
                    $targetVersion = $entry['version'] ?? '';
                    if (!$evidence || !$origin || !isset(Catalog::TYPES[$targetSource]) || !Catalog::validVersion($targetVersion)
                        || !in_array($type,Catalog::TYPES[$targetSource],true) || !Catalog::validCode($code)
                        || !is_bool($entry['confirmed'] ?? null) || [$targetSource,$targetVersion]===[$m['source'],$m['version']]) {
                        throw new InvalidArgumentException('Equivalencia sin referencia territorial o evidencia oficial.');
                    }
                    if (!$db) continue;
                    $target = (new Catalog($db))->release($m['state'],$targetSource,$targetVersion,false);
                    $area = $db->one('SELECT id FROM geo_territorial_areas WHERE version=? AND tipo=? AND clave=?',[$target['id'],$type,$code]);
                    if ($entry['confirmed'] && !$area) throw new InvalidArgumentException('Una equivalencia confirmada requiere la geometría de destino.');
                    if ($install) $db->execute('INSERT INTO geo_territorial_equivalencias VALUES (?,?,?,?,?,?,?)',
                        [$origin,$target['id'],$entry['confirmed'] ? $area['id'] : null,$type,$code,$evidence['url'],$evidence['original_sha256']]);
                }
            }
            return $this->summary() + ['already_imported'=>$previous!==null,'imported'=>$install,'relations'=>$seen];
        };
        return $install ? $db->transaction($scan) : $scan();
    }

    private function relations(array $m, array $all, ?CommonRepository $db, ?int $release): int
    {
        $raw = gzdecode(file_get_contents($this->file('relations.json.gz')),35_000_000);
        $relations = json_decode($raw,true,512,JSON_THROW_ON_ERROR);
        $seen = [];
        $pending = 0;
        $insert = $release ? $db->connection()->prepare('INSERT INTO geo_territorial_relaciones
            (version,origen,destino,tipo,tipo_destino,clave_destino,evidencia) VALUES (?,?,?,?,?,?,?)') : null;
        foreach ($relations as [$fromType,$from,$kind,$toType,$to,$evidence,$verified]) {
            $origin = $all[$fromType][$from] ?? null;
            $target = $all[$toType][$to] ?? null;
            $key = "$fromType/$from/$kind/$toType/$to";
            if (!$origin || !is_bool($verified) || $verified && !$target || isset($seen[$key])
                || !Catalog::validCode($to) || !isset(Catalog::LABELS[$toType]) || $kind!=='pertenece'
                || !self::official($m['source'],$evidence)) {
                throw new InvalidArgumentException('Relación territorial inválida: '.$key);
            }
            $seen[$key] = true;
            if (!$verified) $pending++;
            $insert?->execute([$release,$origin,$verified ? $target : null,$kind,$toType,$to,$evidence]);
        }
        if (count($relations)!==$m['validation']['relations'] || $pending!==$m['validation']['pending']) {
            throw new InvalidArgumentException('Cantidad de relaciones distinta del manifiesto.');
        }
        return count($relations);
    }
}
