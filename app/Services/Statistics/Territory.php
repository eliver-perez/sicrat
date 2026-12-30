<?php

declare(strict_types=1);

namespace App\Services\Statistics;

use App\Repositories\{CommonRepository,OperationsRepository};
use App\Services\Operations\{EventMap,RecordMap};

final class Territory
{
    public function __construct(private CommonRepository $repository,private Access $access) {}

    public function read(array $filters,Report $report,bool $includeGeometry): void
    {
        $process = $this->access->process;
        $catalog = $this->repository->one('SELECT (SELECT COUNT(*) FROM municipios) municipalities,
            (SELECT COUNT(*) FROM localidades) localities,(SELECT COUNT(*) FROM colonias) neighborhoods');
        foreach (['municipalities'=>'Municipios del catálogo','localities'=>'Localidades del catálogo','neighborhoods'=>'Colonias del catálogo'] as $key=>$label) {
            $report->metric('catalog_'.$key,$label,(int)$catalog[$key],'referencias','catalogo');
        }
        if ($this->access->source('personas') && $this->access->broad('personas.ver')) {
            [$where,$args] = $this->access->personScope();
            $row = $this->repository->one("SELECT COUNT(*) total,COALESCE(SUM(EXISTS(
                SELECT 1 FROM personas_domicilios d LEFT JOIN colonias c ON c.id=d.colonia
                LEFT JOIN localidades l ON l.id=COALESCE(d.localidad,c.localidad) JOIN municipios m ON m.id=COALESCE(l.municipio,c.municipio,d.municipio)
                WHERE d.persona=p.id AND (d.localidad IS NULL OR d.colonia IS NULL OR c.localidad IS NULL OR d.localidad=c.localidad))),0) linked
                FROM personas p WHERE $where",$args);
            $report->metric('territory_linked','Registros con referencia territorial',(int)$row['linked'],'registros','actual');
            $report->metric('territory_missing','Registros sin referencia territorial',(int)$row['total']-(int)$row['linked'],'registros','actual');
        }
        $sources=[];
        foreach (['peticiones'=>'Sedes públicas de peticiones','incidencias'=>'Sedes públicas de incidencias',
            'interacciones'=>'Sedes públicas de interacciones','eventos'=>'Cobertura publicada de eventos'] as $entity=>$label) {
            if ($this->access->source($entity) && $this->access->broad("$entity.ver")) $sources[$entity]=$label;
        }
        $report->option('layer','Publicación territorial',$sources);
        $layer = $filters['layer'] ?? array_key_first($sources);
        if ($layer!==null && !isset($sources[$layer])) throw new \App\Core\HttpError('Capa no autorizada.',403);
        $coverage = match ($layer) {
            null=>[],
            'eventos'=>(new EventMap($this->repository))->publishedCoverage($process),
            default=>(new RecordMap(new OperationsRepository($this->repository->connection()),$layer))->coverage($process)
        };
        $geom = new Geometries($this->repository);
        $states = $geom->states();
        $report->option('area','Área geoestadística estatal',$states);
        $default = array_key_first($states);
        $state = $filters['area'] ?? ($default===null ? null : (string)$default);
        if ($state!==null && !isset($states[$state])) throw new \InvalidArgumentException('Área geoestadística no disponible.');
        $bands = array_column($coverage,null,'name');
        $features = $state===null || !$includeGeometry ? ['features'=>[],'metadata'=>null] : $geom->state($state);
        $known = [];
        foreach ($features['features'] as &$feature) {
            $properties = &$feature['properties'];
            $label = $properties['linked'] ?? '';
            $official = strlen($properties['code'])===5;
            $band = $official ? ($bands[$label] ?? null) : null;
            $properties['minimum'] = $band['minimum'] ?? null;
            $properties['maximum'] = $band['maximum'] ?? null;
            $properties['status'] = !$official ? 'estado' : ($band ? 'publicado' : ($label==='' ? 'sin_vinculo' : 'sin_publicacion'));
            if ($band) $known[$label] = $properties['code'];
            unset($properties);
        }
        unset($feature);
        $matches = $this->repository->rows("SELECT g.clave,CONCAT_WS(', ',m.municipio,e.estado) label
            FROM geo_municipios_vinculos link JOIN geo_areas g ON g.version=link.version AND g.clave=link.clave
            JOIN municipios m ON m.id=link.municipio JOIN estados e ON e.id=m.estado
            ORDER BY link.version");
        $known += array_column($matches,'clave','label');
        foreach ($coverage as $row) $rows[] = [$row['name'],$known[$row['name']] ?? null,$row['minimum'],$row['maximum'],
            isset($known[$row['name']]) ? 'Geometría vinculada' : 'Sin geometría vinculada'];
        $report->table($sources[$layer] ?? 'Cobertura publicada',['Área','Clave oficial','Desde','Hasta','Geometría'],$rows ?? []);
        if ($features['features']) {
            $report->map = ['collection'=>['type'=>'FeatureCollection','features'=>$features['features']],
                'metadata'=>$features['metadata'],'label'=>$sources[$layer] ?? 'Marco geoestadístico'];
        }
        $report->notes[] = 'Cohorte territorial completa de la elección. Los intervalos de cobertura conservan los límites publicados y no cambian al variar el periodo general.';
        $report->notes[] = 'Sin publicación significa que la fuente no distingue ausencia de datos y reserva. Un área sin vínculo oficial no recibe la cifra de un catálogo histórico.';
    }
}
