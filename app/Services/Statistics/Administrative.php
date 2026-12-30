<?php

declare(strict_types=1);

namespace App\Services\Statistics;

use App\Core\HttpError;
use App\Repositories\{CommonRepository,OperationsRepository,ScopeRepository};
use App\Services\Common\Values;
use App\Services\Operations\{ActivitySeries,OperationalTime,SurveyResults};

final class Administrative
{
    public function __construct(private CommonRepository $repository,private Access $access) {}

    public function people(Period $period,?Period $previous,Report $report): void
    {
        [$where,$args] = $this->access->personScope();
        $from = "FROM personas p WHERE $where";
        $total = (int)$this->repository->one("SELECT COUNT(*) total $from",$args)['total'];
        $report->metric('people','Personas registradas',$total,'personas','actual');
        $monthly = $this->registrations($from,$args,$period);
        $prior = $previous ? array_sum(array_column($this->registrations($from,$args,$previous),'value')) : null;
        $report->metric('people_created','Nuevos registros',array_sum(array_column($monthly,'value')),'personas','periodo',$prior);
        $report->chart('Evolución mensual de registros',$monthly,'line','personas');
    }

    private function registrations(string $from,array $args,Period $period): array
    {
        $series = new ActivitySeries(new OperationsRepository($this->repository->connection()));
        return $series->monthlyForSource($from,$args,'p.f_registro','p.registro_utc',$period->from,$period->to);
    }

    public function publish(): array
    {
        if (!$this->access->source('personas') || !$this->access->broad('personas.ver') || !$this->access->broad('estadisticas.publicar')) {
            throw new HttpError('La publicación requiere acceso amplio de Personas y autorización de publicación.',403);
        }
        return $this->repository->transaction(function () {
            $process = $this->access->process;
            $this->repository->one('SELECT id FROM procesos_electorales WHERE id=? FOR UPDATE',[$process]);
            if ($this->repository->one('SELECT proceso FROM estadisticas_publicaciones WHERE proceso=?',[$process])) {
                throw new HttpError('La elección ya cuenta con una publicación congelada.',409);
            }
            $instant = OperationalTime::now();
            $reference = OperationalTime::local($instant,format:'Y-m-d');
            [$where,$args] = $this->access->personScope();
            $cohort = "SELECT CASE WHEN p.f_nacimiento BETWEEN '1900-01-01' AND ? THEN
                TIMESTAMPDIFF(YEAR,p.f_nacimiento,?) END age,
                CASE p.genero WHEN 'H' THEN 'Hombre' WHEN 'M' THEN 'Mujer' ELSE 'Sin dato' END sex
                FROM personas p WHERE $where";
            $parameters = [$reference,$reference,...$args];
            $summary = $this->repository->one("SELECT COUNT(*) total,COUNT(age) known,COUNT(*)-COUNT(age) unknown_age,
                COALESCE(SUM(sex='Sin dato'),0) unknown_sex,
                COALESCE(SUM(age IS NOT NULL OR sex<>'Sin dato'),0) identified,AVG(age) average FROM ($cohort) cohort",$parameters);
            $total = (int)$summary['total'];
            if ($total < SurveyResults::MINIMUM) throw new HttpError('El grupo todavía no admite una publicación agregada.',422);
            $age = $this->repository->rows("SELECT CASE WHEN age IS NULL THEN 'Sin dato' WHEN age<18 THEN '0–17'
                WHEN age<30 THEN '18–29' WHEN age<45 THEN '30–44' WHEN age<60 THEN '45–59' ELSE '60 o más' END label,
                COUNT(*) value FROM ($cohort) cohort GROUP BY label ORDER BY label",$parameters);
            $sex = $this->repository->rows("SELECT sex label,COUNT(*) value FROM ($cohort) cohort GROUP BY label ORDER BY label",$parameters);
            $published = ['total'=>$total,'age'=>self::protectedDistribution($age),'sex'=>self::protectedDistribution($sex),
                'average'=>(int)$summary['known'] >= SurveyResults::MINIMUM ? round((float)$summary['average'],0) : null];
            foreach (['unknown_age','unknown_sex','identified'] as $field) {
                $count = (int)$summary[$field];
                $published[$field] = self::safeCount($count,$total);
            }
            $this->repository->execute('INSERT INTO estadisticas_publicaciones (proceso,organizacion,autor,corte,fecha,datos) VALUES (?,?,?,?,?,?)',
                [$process,$this->access->organization,$this->access->actor,$reference,$instant,Values::json($published)]);
            return ['published'=>true,'cutoff'=>$reference];
        });
    }

    private static function safeCount(int $count,int $total): ?int
    {
        $minimum=SurveyResults::MINIMUM;
        return ($count===0 || $count >= $minimum) && ($count===$total || $total-$count >= $minimum) ? $count : null;
    }

    private static function protectedDistribution(array $rows): array
    {
        foreach ($rows as $row) if ((int)$row['value'] < SurveyResults::MINIMUM) return [];
        return $rows;
    }

    public function population(Report $report): void
    {
        $public = (new Geometries($this->repository))->publicPopulation();
        if ($public) {
            $report->table('Contexto público del catálogo INEGI',['Área estatal','Población','Femenina','Masculina','Versión de consulta','Fecha de consulta'],$public);
            $report->notes[] = 'La población pública procede de los atributos del servicio de INEGI. La fecha corresponde a la extracción, no al levantamiento censal.';
        }
        $row = $this->repository->one('SELECT corte,fecha,datos FROM estadisticas_publicaciones WHERE proceso=? AND organizacion=?',
            [$this->access->process,$this->access->organization]);
        if (!$row) {
            $report->notes[] = 'Esta elección todavía no cuenta con una publicación demográfica autorizada.';
            return;
        }
        $data = json_decode($row['datos'],true,512,JSON_THROW_ON_ERROR);
        $report->metric('population','Registros administrativos',$data['total'],'personas','publicacion');
        $report->metric('demography_available','Con información demográfica',$data['identified'],'personas','publicacion');
        $report->metric('age_mean','Edad promedio conocida',$data['average'],'años','publicacion');
        $report->metric('age_unknown','Sin edad conocida',$data['unknown_age'],'personas','publicacion');
        $report->metric('sex_unknown','Sin sexo registrado',$data['unknown_sex'],'personas','publicacion');
        $report->chart('Grupos de edad',$data['age'],'bar','personas');
        $report->chart('Sexo registrado',$data['sex'],'donut','personas');
        $report->table('Publicación administrativa',['Fecha de referencia','Publicación UTC','Disponibilidad de edad','Disponibilidad de sexo'],
            [[$row['corte'],OperationalTime::iso($row['fecha']),$data['age'] ? 'Publicada' : 'Reservada',$data['sex'] ? 'Publicada' : 'Reservada']]);
        $report->notes[] = 'La publicación fija utiliza una sola cohorte por elección. Los cortes, comparaciones y filtros de otras secciones no alteran esta cohorte.';
        $report->notes[] = 'El registro administrativo no dispone de escolaridad ni ocupación.';
    }

    public function quality(Report $report): void
    {
        [$where,$args] = $this->access->personScope();
        $facts = $this->repository->one("SELECT COUNT(*) total,
            SUM(TRIM(p.nombre)<>'' AND se.id IS NOT NULL AND TRIM(p.codigo_persona)<>'') complete,
            SUM(COALESCE(p.email,'')<>'' OR COALESCE(p.telefono,'')<>'' OR COALESCE(p.telefono_alternativo,'')<>'') contact,
            SUM(EXISTS(SELECT 1 FROM personas_domicilios d WHERE d.persona=p.id)) address,
            SUM(EXISTS(SELECT 1 FROM personas_domicilios d LEFT JOIN colonias c ON c.id=d.colonia
                WHERE d.persona=p.id AND COALESCE(d.localidad,c.localidad) IS NOT NULL)) locality,
            SUM(EXISTS(SELECT 1 FROM personas_domicilios d WHERE d.persona=p.id
                AND d.codigo_postal REGEXP '^[0-9]{5}$')) postal,
            SUM(EXISTS(SELECT 1 FROM personas_domicilios d LEFT JOIN colonias c ON c.id=d.colonia
                LEFT JOIN localidades l ON l.id=COALESCE(d.localidad,c.localidad) JOIN municipios m ON m.id=COALESCE(l.municipio,c.municipio,d.municipio)
                WHERE d.persona=p.id AND (d.colonia IS NULL OR d.localidad IS NULL OR c.localidad IS NULL OR c.localidad=d.localidad))) valid
            FROM personas p LEFT JOIN secciones_electorales se ON se.id=p.seccion WHERE $where",$args);
        $total = (int)$facts['total'];
        $report->metric('quality_total','Registros revisados',$total,'personas','actual');
        $definitions = ['complete'=>'Campos requeridos completos','contact'=>'Información de contacto disponible',
            'address'=>'Domicilio registrado','locality'=>'Localidad identificada','postal'=>'Código postal con formato válido',
            'valid'=>'Referencia territorial coherente'];
        $rows = [];
        foreach ($definitions as $key=>$label) {
            $count = self::safeCount((int)$facts[$key],$total);
            $report->metric('quality_'.$key,$label,$count,'personas','actual');
            if ($count!==null) $rows[] = ['label'=>$label,'value'=>$count];
        }
        $report->chart('Disponibilidad y validez de campos',$rows,'horizontal','personas');
        if ($this->access->allowed('personas.editar')) {
            $report->links[]=['label'=>'Revisar registros en Personas','url'=>'persons/'];
        }
        if ($this->access->source('estructura') && $this->access->allowed('estructura.administrar')) {
            $report->links[]=['label'=>'Revisar vínculos de estructura','url'=>'structure/'];
        }
        if ($this->access->allowed('superadmin')) {
            $count = $this->repository->one("SELECT COUNT(*) total FROM geografia_ubicaciones WHERE organizacion=?
                AND proposito IN ('sede_publica','instalacion_publica','referencia_publica')
                AND verificacion IN ('revision','pendiente') AND latitud IS NOT NULL",[$this->access->organization]);
            $report->metric('quality_review','Ubicaciones pendientes de revisión',(int)$count['total'],'ubicaciones','actual');
            $report->links[]=['label'=>'Revisar ubicaciones en Geocodificación','url'=>'administration/?tab=geocoding'];
        }
        $report->notes[] = 'Completitud requiere nombre, código y sección referenciada. Disponibilidad de contacto no equivale a verificación. Un domicilio rural puede carecer de colonia.';
        $report->notes[] = 'La serie histórica de calidad y una cifra global de posibles duplicados no cuentan con una fuente consolidada.';
    }

    public function structure(Period $period,Report $report,bool $detail=true): void
    {
        [$scope,$args] = (new ScopeRepository($this->repository->connection()))->predicate('estructura.ver',$this->access->process);
        $base = "FROM estructura_integrantes_procesos ep JOIN personas p ON p.id=ep.persona JOIN estructura e ON e.id=ep.integrante
            JOIN estructuras_organizacionales c ON c.id=e.contenedor JOIN estructuras_procesos cp ON cp.estructura=c.id AND cp.proceso=ep.proceso";
        $args = [$this->access->process,$this->access->organization,...$args];
        $where = "ep.proceso=? AND c.organizacion=? AND ($scope)";
        $active = "$where AND ep.activo=1 AND e.activo=1 AND c.activo=1 AND cp.activo=1";
        $totals = $this->repository->one("SELECT COUNT(*) people,COUNT(DISTINCT ep.nivel) levels,COUNT(DISTINCT e.contenedor) branches,
            COALESCE(SUM(ep.nivel IS NULL),0) missing $base WHERE $active",$args);
        foreach (['people'=>'Integrantes de estructura','levels'=>'Niveles utilizados','branches'=>'Estructuras activas','missing'=>'Integrantes sin nivel asignado'] as $key=>$label) {
            $report->metric('structure_'.$key,$label,(int)$totals[$key],'registros','actual');
        }
        if (!$detail) return;
        $review = $this->repository->one("SELECT COUNT(*) total $base WHERE $active AND e.nodo_padre IS NOT NULL
            AND NOT EXISTS (SELECT 1 FROM estructura parent JOIN estructura_integrantes_procesos relationship
            ON relationship.integrante=parent.id AND relationship.proceso=ep.proceso AND relationship.activo=1
            WHERE parent.id=e.nodo_padre AND parent.contenedor=e.contenedor AND parent.activo=1)",$args);
        $report->metric('structure_review','Relaciones jerárquicas para revisión',(int)$review['total'],'relaciones','actual');
        $report->chart('Distribución por nivel',$this->repository->rows("SELECT COALESCE(n.nombre,'Sin nivel') label,COUNT(*) value
            $base LEFT JOIN niveles_organizacionales n ON n.id=ep.nivel WHERE $active GROUP BY label ORDER BY value DESC,label",$args),'horizontal');
        if ($this->access->allowed('usuarios.administrar')) {
            $report->chart('Roles administrativos de las cuentas vinculadas',$this->repository->rows("SELECT t.tipo label,COUNT(DISTINCT u.id) value
                $base JOIN usuarios u ON u.persona=p.id AND u.activo=1
                JOIN usuarios_procesos up ON up.usuario=u.id AND up.proceso=ep.proceso AND up.activo=1 AND up.f_baja IS NULL
                JOIN usuarios_tipos t ON t.id=up.tipo_usuario WHERE $active GROUP BY label ORDER BY value DESC,label",$args),'horizontal');
        }
        $history = "$base JOIN estructura_historial h ON h.integrante=e.id AND h.proceso=ep.proceso AND h.estructura=c.id
            WHERE $where AND h.accion=?";
        $series = new ActivitySeries(new OperationsRepository($this->repository->connection()));
        $hasHistory = false;
        foreach (['alta'=>'Altas','baja'=>'Bajas','reactivacion'=>'Reactivaciones'] as $action=>$label) {
            $rows = $series->monthlyForSource($history,[...$args,$action],'h.fecha','h.fecha_utc',$period->from,$period->to);
            $hasHistory = $hasHistory || $rows !== [];
            $report->chart($label.' con historial electoral verificable',$rows,'line');
        }
        if (!$hasHistory) $report->notes[] = 'No hay eventos de estructura con elección explícita en este periodo.';
        $report->notes[] = 'La evolución muestra transiciones registradas. Los movimientos sin elección explícita quedan fuera.';
    }
}
