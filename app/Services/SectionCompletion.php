<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\{Auth,HttpError};
use App\Repositories\CommonRepository;
use App\Services\Common\{AuditService,Values};
use App\Services\Operations\OperationalTime;
use App\Services\Territory\Catalog;

/** Completa el registro operativo sin cambiar su identificación o evidencia oficial. */
final class SectionCompletion
{
    public function __construct(private CommonRepository $db) {}

    public function detail(array $section,array $enrollment): array
    {
        $release=$this->db->one('SELECT entidad,version FROM geo_territorial_versiones WHERE id=?',[$enrollment['origen_version']]);
        $relations=$this->db->rows("SELECT r.tipo_destino,r.clave_destino,d.nombre FROM geo_territorial_relaciones r
            LEFT JOIN geo_territorial_areas d ON d.id=r.destino AND d.version=r.version
            WHERE r.version=? AND r.origen=? AND r.tipo='pertenece'",[$enrollment['origen_version'],$enrollment['origen_area']]);
        return ['token'=>hash('sha256',serialize([$section['id'],$section['municipio'],$section['distrito_local'],$section['distrito_federal'],$enrollment])),
            'edition'=>$release['version'],'state'=>Catalog::STATES[$release['entidad']],
            'options'=>(new SectionEquivalences($this->db))->options((int)$section['estado'],(int)$enrollment['origen_version']),
            'relations'=>$relations];
    }

    public function save(array $section,array $enrollment,array $input,int $process): void
    {
        $detail=$this->detail($section,$enrollment);
        if (($input['completion_token'] ?? '')!==$detail['token']) throw new HttpError('El provisional cambió. Ábrelo de nuevo antes de guardar.',409);
        $organization=(int)$this->db->one('SELECT organizacion FROM procesos_electorales WHERE id=?',[$process])['organizacion'];
        $catalog=new Catalog($this->db);
        $policy=$catalog->effectivePolicy($organization,$process,Auth::id());
        $layers=$catalog->selectedLayers($policy);
        $authorized=false;
        foreach ($layers as $sources) if ((int)($sources['INE']['seccion']['id'] ?? 0)===(int)$enrollment['origen_version']) $authorized=true;
        if (!$authorized) throw new HttpError('La edición de origen ya no está autorizada en esta elección.',403);
        if ((int)($input['state'] ?? $section['estado'])!==(int)$section['estado'] || (int)($input['section'] ?? $section['seccion'])!==(int)$section['seccion']) throw new HttpError('La identificación oficial del provisional se conserva.',422);
        $values=[];
        foreach (['municipality'=>'municipality','local'=>'local_district','federal'=>'federal_district'] as $key=>$field) {
            $value=$input[$field] ?? null;
            $values[$key]=$value===null || $value==='' ? null : Values::integer($value,1,$key==='municipality' ? PHP_INT_MAX : 32767);
        }
        $values=SectionEquivalences::values($values,$detail['options']);
        $reason=Values::text($input['justification'] ?? '',1000,true);
        if (mb_strlen($reason)<15) throw new HttpError('Justifica la corrección con al menos 15 caracteres.',422);
        $official=[];
        foreach ($detail['relations'] as $relation) if ($relation['nombre']!==null) $official[$relation['tipo_destino']][]=$relation['clave_destino'];
        $complete=true;
        foreach (['municipio_electoral','distrito_local','distrito_federal'] as $type) if (count($official[$type] ?? [])!==1) $complete=false;
        foreach (['local'=>'distrito_local','federal'=>'distrito_federal'] as $key=>$type) {
            if ($values[$key]!==null && count($official[$type] ?? [])===1 && $values[$key] !== (int)$official[$type][0]) throw new HttpError('El distrito no corresponde al dato oficial de origen.',422);
        }
        $pending=!$complete || in_array(null,$values,true);
        $instant=OperationalTime::now();
        $this->db->execute('UPDATE secciones_electorales SET municipio=?,distrito_local=?,distrito_federal=?,f_actualizacion=?,actualizacion_utc=? WHERE id=?',
            [...array_values($values),OperationalTime::local($instant),$instant,$section['id']]);
        $this->db->execute('UPDATE secciones_procesos SET provisional=? WHERE proceso=? AND seccion=?',[$pending ? 1 : 0,$process,$section['id']]);
        (new AuditService($this->db))->record($organization,$process,'completar_provisional','secciones_electorales',(int)$section['id'],
            before:['municipality'=>$section['municipio'],'local'=>$section['distrito_local'],'federal'=>$section['distrito_federal'],'provisional'=>true],
            after:$values+['provisional'=>$pending],information:['justification'=>$reason,'edition'=>$detail['edition']],instant:$instant);
    }
}
