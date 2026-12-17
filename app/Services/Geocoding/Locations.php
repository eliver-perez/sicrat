<?php

declare(strict_types=1);

namespace App\Services\Geocoding;

use App\Core\HttpError;
use App\Repositories\CommonRepository;
use App\Services\Common\Access;
use App\Services\Common\AuditService;
use App\Services\Common\Values;
use App\Services\Operations\OperationalTime;

final class Locations
{
    private const PURPOSES = ['instalacion_publica','sede_publica','referencia_publica','domicilio_administrativo'];

    public function __construct(private CommonRepository $repository) {}

    public static function assertPurpose(string $purpose): void
    {
        if (in_array($purpose,self::PURPOSES,true)) return;
        if ($purpose==='sintetica' && self::syntheticEnabled()) return;
        throw new HttpError('La ubicación no está autorizada para geocodificación.',403);
    }

    private static function syntheticEnabled(): bool
    {
        return filter_var(env('GEOCODING_SYNTHETIC_ENABLED',false),FILTER_VALIDATE_BOOL);
    }

    public function listing(int $organization): array
    {
        (new Access($this->repository))->super();
        return array_map($this->present(...),$this->repository->rows(
            "SELECT * FROM geografia_ubicaciones WHERE organizacion=? AND (proposito<>'sintetica' OR ?=1) ORDER BY nombre,id LIMIT 500",
            [$organization,(int) self::syntheticEnabled()]));
    }

    public function get(int $organization, string $id, bool $lock = false): array
    {
        Values::binary($id);
        $row = $this->repository->one('SELECT * FROM geografia_ubicaciones WHERE organizacion=? AND uuid=?'.($lock ? ' FOR UPDATE' : ''),[$organization,$id])
            ?? throw new HttpError('Ubicación no disponible.',404);
        self::assertPurpose($row['proposito']);
        return $row;
    }

    public function present(array $row): array
    {
        return [
            'id'=>$row['uuid'],'name'=>$row['nombre'],'purpose'=>$row['proposito'],'source'=>$row['fuente'],
            'address'=>json_decode($row['domicilio'],true,512,JSON_THROW_ON_ERROR),'version'=>(int) $row['version'],'coordinate_revision'=>(int) $row['revision_coordenadas'],
            'latitude'=>$row['latitud'],'longitude'=>$row['longitud'],'origin'=>$row['origen'],'precision'=>$row['precision_ubicacion'],
            'provider'=>Geocoder::label($row['proveedor']),'obtained_at'=>$row['obtenida_en'],
            'obtained_at_utc'=>OperationalTime::iso($row['obtenida_en']),'verification'=>$row['verificacion'],
            'verified_at'=>$row['verificada_en'],'verified_at_utc'=>OperationalTime::iso($row['verificada_en']),
            'attribution'=>$row['atribucion'] ? json_decode($row['atribucion'],true) : [],
        ];
    }

    public function territory(array $row): ?array
    {
        if ($row['latitud']===null || $row['longitud']===null
            || !in_array($row['proposito'],['instalacion_publica','sede_publica','referencia_publica'],true)) return null;
        $address = json_decode($row['domicilio'],true,512,JSON_THROW_ON_ERROR);
        return (new \App\Services\Statistics\Geometries($this->repository))->verifyPoint(
            $address,(float)$row['longitud'],(float)$row['latitud']);
    }

    public function officialTerritory(array $row, ?int $process): array
    {
        if ($row['latitud']===null || $row['longitud']===null
            || !in_array($row['proposito'],['instalacion_publica','sede_publica','referencia_publica'],true)) return [];
        $catalog = new \App\Services\Territory\Catalog($this->repository);
        $address = json_decode($row['domicilio'],true,512,JSON_THROW_ON_ERROR);
        if (empty($address['state'])) return [];
        $evidence = json_decode($row['evidencia'] ?? 'null',true,512,JSON_THROW_ON_ERROR);
        $accuracy = $row['origen']==='gps' && $row['verificacion']==='verificada'
            ? ($evidence['gps_metros'] ?? $evidence['coincidencia']['gps_metros'] ?? null) : null;
        $organization = (int)$row['organizacion'];
        $process = $process && $this->repository->one('SELECT id FROM procesos_electorales WHERE id=? AND organizacion=?',[$process,$organization])
            ? $process : null;
        $policy = $catalog->policy($organization,$process);
        $records = $this->repository->rows("SELECT DISTINCT entidad FROM geo_territorial_versiones WHERE publicado IS NOT NULL
            AND nombre_entidad COLLATE utf8mb4_unicode_ci=? COLLATE utf8mb4_unicode_ci",[$address['state']]);
        if (count($records)!==1) return [];
        $result = [];
        foreach ($catalog->index($policy)['states'] as $entity) {
            if ($entity['code']!==$records[0]['entidad']) continue;
            foreach ($entity['versions'] as $version) {
                if (!$version['preferred']) continue;
                $release = $catalog->release($entity['code'],$version['source'],$version['version']);
                foreach (array_intersect(array_keys($version['layers']),['municipio','municipio_electoral','distrito_local','distrito_federal','seccion']) as $type) {
                    $result[] = ['type'=>$type,'source'=>$version['source'],'version'=>$version['version'],'cutoff'=>$version['cutoff']]
                        + $catalog->locatePublic($release,$type,(float)$row['longitud'],(float)$row['latitud'],is_numeric($accuracy) ? (float)$accuracy : null);
                }
            }
        }
        return $result;
    }

    /** La admisión de fuentes revisadas se ejecuta exclusivamente con el comando del servidor. */
    public function register(int $organization, int $actor, array $data): void
    {
        $access = new Access($this->repository);
        $access->super($actor);
        $purpose = Values::text($data['purpose'] ?? null,32);
        self::assertPurpose($purpose);
        $key = Values::text($data['key'] ?? null,80);
        $name = Values::text($data['name'] ?? null,160);
        $source = Values::text($data['source'] ?? null,255);
        if (!preg_match('/^[a-zA-Z0-9_-]+$/D',$key) || $name==='' || $source===''
            || ($purpose!=='sintetica' && (!filter_var($source,FILTER_VALIDATE_URL) || parse_url($source,PHP_URL_SCHEME)!=='https'))) {
            throw new \InvalidArgumentException('Indica clave, nombre y fuente pública HTTPS verificable.');
        }
        $address = new Address($data['address'] ?? []);
        $this->repository->transaction(function () use ($organization,$actor,$purpose,$key,$name,$source,$address,$data) {
            $this->repository->one('SELECT id FROM organizaciones WHERE id=? FOR UPDATE',[$organization])
                ?? throw new HttpError('Organización no disponible.',404);
            $current = $this->repository->one('SELECT * FROM geografia_ubicaciones WHERE organizacion=? AND clave=? FOR UPDATE',[$organization,$key]);
            $inputPoint = isset($data['latitude']) || isset($data['longitude'])
                ? Coordinates::from($data['latitude'] ?? null,$data['longitude'] ?? null) : null;
            $instant=OperationalTime::now();
            if (!$current) {
                $id = $this->repository->insert('INSERT INTO geografia_ubicaciones (uuid,organizacion,clave,nombre,proposito,fuente,domicilio,
                    latitud,longitud,origen,obtenida_en,verificacion) VALUES (?,?,?,?,?,?,?,?,?,?,?,?)',
                    [Values::uuid(),$organization,$key,$name,$purpose,$source,Values::json($address->original),
                        $inputPoint?->latitude,$inputPoint?->longitude,$inputPoint ? 'importacion' : null,$inputPoint ? $instant : null,$inputPoint ? 'pendiente' : null]);
            } else {
                $id = (int) $current['id'];
                $changed = json_decode($current['domicilio'],true)!==$address->original || $current['proposito']!==$purpose || $current['fuente']!==$source;
                $this->repository->execute("UPDATE geografia_ubicaciones SET nombre=?,proposito=?,fuente=?,domicilio=?,version=version+?,
                    verificacion=IF(? AND latitud IS NOT NULL,'revision',verificacion) WHERE id=?",
                    [$name,$purpose,$source,Values::json($address->original), (int) $changed,(int) $changed,$id]);
            }
            (new AuditService($this->repository))->record($organization,null,'admitir','geografia_ubicaciones',$id,null,['proposito'=>$purpose],[],$actor,$instant);
        });
    }

    public function manual(int $organization, string $id, array $input): array
    {
        $access = new Access($this->repository);
        $access->super();
        $point = Coordinates::from($input['latitude'] ?? null,$input['longitude'] ?? null);
        $source = ($input['origin'] ?? '')==='gps' ? 'gps' : 'manual';
        $accuracy = $source==='gps' && is_numeric($input['accuracy'] ?? null) ? (float)$input['accuracy'] : null;
        if ($accuracy!==null && (!is_finite($accuracy) || $accuracy<=0)) throw new \InvalidArgumentException('Precisión GPS inválida.');
        return $this->repository->transaction(function () use ($organization,$id,$input,$point,$source,$access,$accuracy) {
            $row = $this->get($organization,$id,true);
            if ((int) $row['version']!==Values::integer($input['version'] ?? null)
                || (int) $row['revision_coordenadas']!==Values::integer($input['coordinate_revision'] ?? null)
                || ($row['latitud']!==null && ($input['replace'] ?? false)!==true)) {
                throw new HttpError('La ubicación ya tiene coordenadas o cambió desde que se abrió la revisión.',409);
            }
            $instant=OperationalTime::now();
            $this->repository->execute("UPDATE geografia_ubicaciones SET latitud=?,longitud=?,origen=?,precision_ubicacion=NULL,
                proveedor=NULL,obtenida_en=?,verificacion='pendiente',verificada_en=NULL,verificada_por=NULL,
                evidencia=?,atribucion=NULL,revision_coordenadas=revision_coordenadas+1 WHERE id=?",
                [$point->latitude,$point->longitude,$source,$instant,$accuracy===null ? null : Values::json(['gps_metros'=>$accuracy]),$row['id']]);
            (new AuditService($this->repository))->record($organization,null,'ubicar','geografia_ubicaciones',(int) $row['id'],null,['origen'=>$source],[],$access->actor(),$instant);
            return $this->present($this->get($organization,$id));
        });
    }
    public function verify(int $organization, string $id, array $input): array
    {
        $access = new Access($this->repository);
        $access->super();
        return $this->repository->transaction(function () use ($organization,$id,$input,$access) {
            $row = $this->get($organization,$id,true);
            if ($row['latitud']===null || $row['longitud']===null
                || (int) $row['version']!==Values::integer($input['version'] ?? null)
                || (int) $row['revision_coordenadas']!==Values::integer($input['coordinate_revision'] ?? null)) {
                throw new HttpError('La ubicación cambió o carece de coordenadas.',409);
            }
            $evidence = Values::text($input['evidence'] ?? null,300);
            if (trim($evidence)==='') throw new \InvalidArgumentException('Describe la evidencia utilizada para verificar el punto.');
            $priorEvidence = $row['evidencia'] ? json_decode($row['evidencia'],true) : null;
            $verification = ['verificacion_manual'=>$evidence,'coincidencia'=>$priorEvidence];
            if ($row['origen']==='gps' && isset($priorEvidence['gps_metros'])) $verification['gps_metros'] = $priorEvidence['gps_metros'];
            $instant=OperationalTime::now();
            $this->repository->execute("UPDATE geografia_ubicaciones SET verificacion='verificada',verificada_en=?,
                verificada_por=?,evidencia=?,revision_coordenadas=revision_coordenadas+1 WHERE id=?",
                [$instant,$access->actor(),Values::json($verification),$row['id']]);
            (new AuditService($this->repository))->record($organization,null,'verificar','geografia_ubicaciones',(int) $row['id'],
                ['verificacion'=>$row['verificacion']],['verificacion'=>'verificada'],instant:$instant);
            return $this->present($this->get($organization,$id));
        });
    }
}
