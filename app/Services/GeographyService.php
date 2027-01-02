<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Auth;
use App\Core\HttpError;
use App\Repositories\CommonRepository;
use App\Repositories\PermissionRepository;
use App\Services\Common\AuditService;
use App\Services\Common\Values;
use App\Services\Operations\OperationalTime;

final class GeographyService
{
    public function __construct(private CommonRepository $repository) {}
    public function boothTypes(): array
    {
        return $this->repository->rows('SELECT codigo,nombre FROM casillas_tipos WHERE activo=1 ORDER BY nombre');
    }
    public function boothType(mixed $value): string
    {
        $code=Values::text($value,20);
        return $this->repository->one('SELECT codigo FROM casillas_tipos WHERE codigo=? AND activo=1',[$code])['codigo'] ?? throw new \InvalidArgumentException('Selecciona un tipo de casilla activo.');
    }
    public function lockContext(): void
    {
        // Mismo orden que Jornada y administración: organización, elección, catálogo físico.
        if(Auth::isSuperAdmin())$this->repository->rows('SELECT id FROM organizaciones ORDER BY id FOR UPDATE');
        else $this->repository->one('SELECT id FROM organizaciones WHERE id=? FOR UPDATE',[Auth::organizationId()]);
        if(Auth::processId())$this->repository->one('SELECT id FROM procesos_electorales WHERE id=? FOR UPDATE',[Auth::processId()]);
    }
    public function process(): int {return Auth::processId() ?? throw new HttpError('Selecciona una elección de trabajo.',422);}
    public function authorize(string $kind,bool $write=false): void
    {
        if(Auth::isSuperAdmin())return;
        $permission=$kind.'.'.($write ? 'administrar' : 'ver');
        $effective=(new PermissionRepository($this->repository->connection()))->effective(Auth::id() ?? 0,$this->process());
        if($kind!=='secciones' || $write || !array_intersect(['personas.ver','personas.crear','personas.editar','permisos.administrar'],$effective['rights'])) {
            if(!in_array($permission,$effective['rights'],true))throw new HttpError('No tienes permiso para administrar este catálogo.',403);
            if(!array_intersect(['eleccion','organizacion'],$effective['scopes'][$permission] ?? []))throw new HttpError('El catálogo requiere alcance de elección.',403);
        }
    }
    public function assertSection(int $id,bool $active=true,?int $process=null): void
    {
        if(!$this->repository->one('SELECT seccion FROM secciones_procesos WHERE proceso=? AND seccion=?'.($active ? ' AND activo=1' : ''),[$process ?? $this->process(),$id]))throw new HttpError('Sección no disponible en esta elección.',404);
    }
    public function assertVerifiedSection(int $id,?int $process=null): void
    {
        $this->assertSection($id,true,$process);
        if ($this->repository->one('SELECT seccion FROM secciones_procesos WHERE seccion=? AND proceso=? AND provisional=1',[$id,$process ?? $this->process()])) throw new HttpError('Sección pendiente de completar; no admite responsabilidades territoriales.',422);
    }
    public function attachSection(int $section,?int $process=null,?string $instant=null): void
    {
        $process ??= Auth::processId();if(!$process)return;
        $instant ??= OperationalTime::now();
        $this->repository->execute('INSERT INTO secciones_procesos(proceso,seccion,activo,registrado_por,fecha,fecha_utc) VALUES(?,?,1,?,?,?)
            ON DUPLICATE KEY UPDATE activo=1',[$process,$section,Auth::id(),OperationalTime::local($instant),$instant]);
    }
    public function attachBooth(int $booth,int $section,?int $process=null,?string $instant=null): void
    {
        $instant ??= OperationalTime::now();
        $process ??= $this->process();$this->attachSection($section,$process,$instant);
        $this->repository->execute('INSERT INTO casillas_procesos(proceso,casilla,activo,registrado_por,fecha,fecha_utc) VALUES(?,?,1,?,?,?)
            ON DUPLICATE KEY UPDATE activo=1',[$process,$booth,Auth::id(),OperationalTime::local($instant),$instant]);
    }
    public function sectionsScope(): array
    {
        $this->authorize('secciones');
        return ['EXISTS(SELECT 1 FROM secciones_procesos sp WHERE sp.seccion=se.id AND sp.proceso=? AND sp.activo=1)',[Auth::processId() ?? 0]];
    }
    public function section(string $uuid): array
    {
        $this->authorize('secciones');$row=$this->repository->one('SELECT s.*,sp.activo,sp.provisional,sp.origen_area,sp.origen_version FROM secciones_electorales s LEFT JOIN secciones_procesos sp ON sp.seccion=s.id AND sp.proceso=? WHERE s.uuid=?',[Auth::processId() ?? 0,Values::binary($uuid)]) ?? throw new HttpError('Sección no disponible.',404);
        if (!empty($row['provisional'])) {
            $enrollment=$this->repository->one('SELECT * FROM secciones_procesos WHERE proceso=? AND seccion=?',[$this->process(),$row['id']]);
            $row['completion']=(new SectionCompletion($this->repository))->detail($row,$enrollment);
        }
        $this->assertSection((int)$row['id'],false);$row['shared']=(bool)$this->repository->one('SELECT proceso FROM secciones_procesos WHERE seccion=? AND proceso<>? LIMIT 1',[$row['id'],Auth::processId() ?? 0]);$row['history_locked']=(bool)$this->repository->one('SELECT jc.id FROM jornada_casillas jc JOIN casillas c ON c.id=jc.casilla JOIN jornada_resultados r ON r.casilla=jc.id JOIN jornada_versiones v ON v.resultado=r.id WHERE c.seccion=? LIMIT 1',[$row['id']]);$row['id']=$uuid;$row['uuid']=$uuid;
        return OperationalTime::present($row,['f_registro'=>'registro_utc','f_actualizacion'=>'actualizacion_utc']);
    }
    public function saveSection(string $uuid,array $data): array
    {
        $this->authorize('secciones',true);
        return $this->repository->transaction(function() use($uuid,$data){
            $this->lockContext();$this->authorize('secciones',true);
            $row=$this->repository->one('SELECT * FROM secciones_electorales WHERE uuid=? FOR UPDATE',[Values::binary($uuid)]) ?? throw new HttpError('Sección no disponible.',404);$this->assertSection((int)$row['id'],false);
            if(!Auth::isSuperAdmin() && $this->repository->one('SELECT proceso FROM secciones_procesos WHERE seccion=? AND proceso<>? LIMIT 1',[$row['id'],$this->process()]))throw new HttpError('La sección pertenece a varias elecciones. Los datos físicos compartidos requieren administración global.',409);
            if($this->repository->one('SELECT v.id FROM jornada_versiones v JOIN jornada_resultados r ON r.id=v.resultado JOIN jornada_casillas jc ON jc.id=r.casilla JOIN casillas c ON c.id=jc.casilla WHERE c.seccion=? LIMIT 1',[$row['id']]))throw new HttpError('La sección tiene actas y conserva su configuración histórica.',409);
            $enrollment=$this->repository->one('SELECT * FROM secciones_procesos WHERE proceso=? AND seccion=? FOR UPDATE',[$this->process(),$row['id']]);
            if (!empty($enrollment['origen_area']) && ((int)($data['state'] ?? $row['estado'])!==(int)$row['estado'] ||
                (int)($data['section'] ?? $row['seccion'])!==(int)$row['seccion'])) throw new HttpError('La identificación oficial de origen se conserva.',422);
            if (!empty($enrollment['provisional'])) {
                (new SectionCompletion($this->repository))->save($row,$enrollment,$data,$this->process());
                return $this->section($uuid);
            }
            $changes=['estado'=>Values::integer($data['state'] ?? $row['estado'],1),'municipio'=>Values::integer($data['municipality'] ?? $row['municipio'],1),'seccion'=>Values::integer($data['section'] ?? $row['seccion'],1),'distrito_local'=>array_key_exists('local_district',$data) ? (empty($data['local_district']) ? null : Values::integer($data['local_district'])) : $row['distrito_local'],'distrito_federal'=>array_key_exists('federal_district',$data) ? (empty($data['federal_district']) ? null : Values::integer($data['federal_district'])) : $row['distrito_federal']];
            if(!$this->repository->one('SELECT id FROM municipios WHERE id=? AND estado=?',[$changes['municipio'],$changes['estado']]))throw new \InvalidArgumentException('El municipio no pertenece al estado seleccionado.');
            if($this->repository->one('SELECT id FROM secciones_electorales WHERE estado=? AND seccion=? AND id<>?',[$changes['estado'],$changes['seccion'],$row['id']]))throw new HttpError('Ya existe esa sección en el estado.',409);
            $instant=OperationalTime::now();
            $this->repository->execute('UPDATE secciones_electorales SET estado=?,municipio=?,seccion=?,distrito_local=?,distrito_federal=?,f_actualizacion=?,actualizacion_utc=? WHERE id=?',
                [...array_values($changes),OperationalTime::local($instant),$instant,$row['id']]);
            (new AuditService($this->repository))->record((int)$this->repository->one('SELECT organizacion FROM procesos_electorales WHERE id=?',[$this->process()])['organizacion'],$this->process(),'editar','secciones_electorales',(int)$row['id'],$row,$changes,instant:$instant);
            return $this->section($uuid);
        });
    }
    public function booths(array $filters): array
    {
        $this->authorize('casillas');$params=[];$where='1=1';
        if(!Auth::isSuperAdmin()){$where='EXISTS(SELECT 1 FROM casillas_procesos cp WHERE cp.casilla=c.id AND cp.proceso=? AND cp.activo=1)';$params[]=$this->process();}
        if(!empty($filters['search'])){$where.=' AND (c.casilla LIKE ? OR CAST(s.seccion AS CHAR) LIKE ?)';$search='%'.Values::text($filters['search'],100).'%';$params=[...$params,$search,$search];}
        $limit=\App\Core\Pagination::limit($filters['limit'] ?? 25);$offset=\App\Core\Pagination::offset($filters['offset'] ?? 0);
        $rows=$this->repository->rows("SELECT c.*,s.seccion FROM casillas c JOIN secciones_electorales s ON s.id=c.seccion WHERE $where ORDER BY s.seccion,c.id LIMIT ".($limit+1).' OFFSET '.$offset,$params);
        $page=['rows'=>array_slice($rows,0,$limit),'pagination'=>\App\Core\Pagination::response($rows,$limit,$offset)];
        foreach($page['rows'] as &$row){$row['uuid']=Values::uuidText($row['uuid']);$row['label']='Sección '.$row['seccion'].' · '.$row['casilla'];
            $row=OperationalTime::present($row,['f_registro'=>'registro_utc','f_actualizacion'=>'actualizacion_utc']);}
        unset($row);return $page;
    }
    public function booth(string $uuid): array
    {
        $this->authorize('casillas');$row=$this->repository->one('SELECT c.*,s.seccion numero_seccion,s.uuid section_uuid FROM casillas c JOIN secciones_electorales s ON s.id=c.seccion WHERE c.uuid=?',[Values::binary($uuid)]) ?? throw new HttpError('Casilla no disponible.',404);
        if(!Auth::isSuperAdmin() && !$this->repository->one('SELECT casilla FROM casillas_procesos WHERE casilla=? AND proceso=?',[$row['id'],$this->process()]))throw new HttpError('Casilla no disponible en esta elección.',404);
        $row['history_locked']=(bool)$this->repository->one('SELECT jc.id FROM jornada_casillas jc JOIN jornada_resultados r ON r.casilla=jc.id JOIN jornada_versiones v ON v.resultado=r.id WHERE jc.casilla=? LIMIT 1',[$row['id']]);$row['uuid']=$uuid;$row['section_uuid']=Values::uuidText($row['section_uuid']);$row['shared']=(bool)$this->repository->one('SELECT proceso FROM casillas_procesos WHERE casilla=? AND proceso<>? LIMIT 1',[$row['id'],Auth::processId() ?? 0]);
        return OperationalTime::present($row,['f_registro'=>'registro_utc','f_actualizacion'=>'actualizacion_utc']);
    }
    public static function boothLocation(array $data,mixed $legacy): string
    {
        if (!array_key_exists('latitude',$data) && !array_key_exists('longitude',$data)) {
            return Values::text($legacy,255,true);
        }
        $latitude=$data['latitude'] ?? '';
        $longitude=$data['longitude'] ?? '';
        if ($latitude==='' && $longitude==='') return Values::text($legacy,255,true);
        if (!is_numeric($latitude) || !is_numeric($longitude)
            || !is_finite((float)$latitude) || !is_finite((float)$longitude)
            || abs((float)$latitude)>90 || abs((float)$longitude)>180) {
            throw new \InvalidArgumentException('Indica latitud y longitud válidas para la casilla.');
        }
        return sprintf('%.7F, %.7F',(float)$latitude,(float)$longitude);
    }

    public function insertBooth(string $bytes,int $section,string $name,string $type,string $location,string $address,string $instant): int
    {
        return $this->repository->insert('INSERT INTO casillas(uuid,seccion,casilla,tipo,ubicacion,domicilio,registro,f_registro,registro_utc)
            VALUES(?,?,?,?,?,?,?,?,?)',[$bytes,$section,$name,$type,$location,$address,Auth::id(),OperationalTime::local($instant),$instant]);
    }

    public function saveBooth(?string $uuid,array $data): array
    {
        $this->authorize('casillas',true);
        return $this->repository->transaction(function() use($uuid,$data){
            $this->lockContext();$this->authorize('casillas',true);
            $before=$uuid ? $this->booth($uuid) : null;
            if($before){$this->repository->one('SELECT id FROM casillas WHERE id=? FOR UPDATE',[$before['id']]);if(!Auth::isSuperAdmin() && $this->repository->one('SELECT proceso FROM casillas_procesos WHERE casilla=? AND proceso<>? LIMIT 1',[$before['id'],$this->process()]))throw new HttpError('La casilla es compartida. Los datos físicos requieren administración global.',409);}
            $section=isset($data['section']) ? $this->repository->one('SELECT id FROM secciones_electorales WHERE uuid=?',[Values::binary($data['section'])]) : ['id'=>$before['seccion'] ?? null];
            if(!$section || !$section['id'])throw new \InvalidArgumentException('Selecciona una sección.');$this->assertSection((int)$section['id']);
            $values=['seccion'=>(int)$section['id'],'casilla'=>Values::text($data['name'] ?? $before['casilla'] ?? null,60),'tipo'=>isset($data['type']) || !$before ? $this->boothType($data['type'] ?? null) : $before['tipo'],'ubicacion'=>self::boothLocation($data,$data['location'] ?? $before['ubicacion'] ?? ''),'domicilio'=>Values::text($data['address'] ?? $before['domicilio'] ?? '',255,true)];
            if($before && $this->repository->one('SELECT id FROM casillas WHERE seccion=? AND casilla=? AND tipo=? AND id<>?',[$values['seccion'],$values['casilla'],$values['tipo'],$before['id']]))throw new HttpError('Ya existe una casilla con esos datos en la sección.',409);
            $instant=OperationalTime::now();
            if($before) {
                if($this->repository->one('SELECT v.id FROM jornada_versiones v JOIN jornada_resultados r ON r.id=v.resultado JOIN jornada_casillas jc ON jc.id=r.casilla WHERE jc.casilla=? LIMIT 1',[$before['id']]))throw new HttpError('La casilla tiene actas; se conserva su configuración histórica.',409);
                $this->repository->execute('UPDATE casillas SET seccion=?,casilla=?,tipo=?,ubicacion=?,domicilio=?,f_actualizacion=?,actualizacion_utc=? WHERE id=?',
                    [...array_values($values),OperationalTime::local($instant),$instant,$before['id']]);
                $id=(int)$before['id'];
            } else {
                $this->repository->one('SELECT id FROM secciones_electorales WHERE id=? FOR UPDATE',[$section['id']]);
                $existing=$this->repository->one('SELECT id,uuid FROM casillas WHERE seccion=? AND casilla=? AND tipo=?',[$values['seccion'],$values['casilla'],$values['tipo']]);
                if($existing){$id=(int)$existing['id'];$uuid=Values::uuidText($existing['uuid']);}
                else {
                    $uuid=Values::uuid();
                    $id=$this->insertBooth(Values::binary($uuid),$values['seccion'],$values['casilla'],$values['tipo'],$values['ubicacion'],$values['domicilio'],$instant);
                }
            }
            if($before && Auth::isSuperAdmin())foreach($this->repository->rows('SELECT proceso FROM casillas_procesos WHERE casilla=? AND activo=1',[$id]) as $association)$this->attachSection((int)$section['id'],(int)$association['proceso'],$instant);
            $process=$this->process();
            $this->attachBooth($id,(int)$section['id'],$process,$instant);
            $organization=(int)$this->repository->one('SELECT organizacion FROM procesos_electorales WHERE id=?',[$process])['organizacion'];
            (new AuditService($this->repository))->record($organization,$process,$before ? 'editar' : 'crear','casillas',$id,$before,$values,instant:$instant);
            return $this->booth($uuid);
        });
    }
}
