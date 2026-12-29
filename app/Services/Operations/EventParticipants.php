<?php

declare(strict_types=1);

namespace App\Services\Operations;

use App\Core\HttpError;
use App\Repositories\ScopeRepository;
use App\Services\Common\Values;

final class EventParticipants extends BaseService
{
    public const JOIN = 'eventos_participantes a LEFT JOIN personas_procesos pp ON pp.id=a.persona_proceso LEFT JOIN personas p ON p.id=COALESCE(pp.persona,a.persona_directa)';
    public const STATES = ['invitado','confirmado','asistio','no_asistio','cancelo'];
    private const NAME = "COALESCE(a.nombre_externo,TRIM(CONCAT_WS(' ',p.nombre,p.paterno,p.materno)))";

    protected function entity(): string { return 'eventos'; }

    public function visible(array $event, string $permission = 'eventos.ver'): array
    {
        $process = (int)$event['proceso'];
        $context = $this->context->require('eventos',$process,$permission);
        if ($this->context->broad($context,$permission)) return ['1=1',[]];
        [$where,$args] = (new ScopeRepository($this->repository->connection()))->predicate($permission,$process);
        return ["(($where) OR (p.id IS NULL AND ?=1))",[...$args,(int)$event['creado_por']===$context['actor'] ? 1 : 0]];
    }

    public function legacySummary(array $event): array
    {
        if ($event['control_participantes'] !== 'individual') return ['cantidad'=>$event['cantidad_asistentes']];
        [$where,$args] = $this->visible($event);
        return $this->repository->rows('SELECT a.estado, COUNT(*) cantidad FROM '.self::JOIN." WHERE a.evento=? AND ($where) GROUP BY a.estado",[$event['id'],...$args]);
    }

    private function summary(array $event, string $where, array $args): array
    {
        $summary = array_fill_keys([...self::STATES,'externos','total','agregado','porcentaje'],0);
        $summary['agregado'] = $event['cantidad_asistentes'] === null ? null : (int)$event['cantidad_asistentes'];
        if ($event['control_participantes'] !== 'individual') return $summary;
        $groups = $this->repository->rows('SELECT a.estado,COUNT(*) total,SUM(p.id IS NULL) external FROM '.self::JOIN." WHERE a.evento=? AND ($where) GROUP BY a.estado",[$event['id'],...$args]);
        foreach ($groups as $group) {
            $summary[$group['estado']] = (int)$group['total'];
            $summary['total'] += (int)$group['total'];
            $summary['externos'] += (int)$group['external'];
        }
        $denominator = $summary['total'] - $summary['cancelo'];
        $summary['porcentaje'] = $denominator ? round(100*$summary['asistio']/$denominator,1) : null;
        return $summary;
    }

    public function participants(string $uuid, array $filters): array
    {
        $event = $this->context->record('eventos',$uuid,'eventos.ver');
        [$scope,$scopeArgs] = $this->visible($event);
        $summary = $this->summary($event,$scope,$scopeArgs);
        $where = "a.evento=? AND ($scope)";
        $args = [$event['id'],...$scopeArgs];
        if (($filters['participant'] ?? '') !== '') {
            $where .= ' AND a.uuid=?';
            $args[] = Values::binary($filters['participant']);
        }
        if (($filters['state'] ?? '') !== '') {
            $where .= ' AND a.estado=?';
            $args[] = Catalog::choice($filters['state'],self::STATES);
        }
        if (($filters['kind'] ?? '') !== '') $where .= Catalog::choice($filters['kind'],['internal','external']) === 'internal' ? ' AND p.id IS NOT NULL' : ' AND p.id IS NULL';
        if (($filters['search'] ?? '') !== '') {
            $where .= ' AND '.self::NAME.' LIKE ?';
            $args[] = '%'.Values::text($filters['search'],150).'%';
        }
        $result = $this->repository->page('SELECT a.uuid,a.estado,a.fecha,a.registro_utc,a.asistencia_en,a.asistencia_utc,a.fecha_asistencia,a.importacion_utc,'
            .self::NAME.' nombre,a.nombre_externo,a.contacto_externo,p.uuid persona_uuid,u.nombre usuario_registro FROM '.self::JOIN." JOIN usuarios u ON u.id=a.registrado_por WHERE $where ORDER BY a.id DESC",$args,$filters);
        foreach ($result['rows'] as &$entry) {
            $entry['uuid'] = Values::uuidText($entry['uuid']);
            $entry['persona_uuid'] = $entry['persona_uuid'] === null ? null : Values::uuidText($entry['persona_uuid']);
            $entry['registro_ts'] = $entry['registro_utc'] === null ? null : OperationalTime::fromUtc($entry['registro_utc'])->getTimestamp();
            $entry['importacion_utc']=OperationalTime::iso($entry['importacion_utc']);
            $entry = OperationalTime::present($entry,['fecha'=>'registro_utc','asistencia_en'=>'asistencia_utc']);
        }
        return [...$result,'summary'=>$summary];
    }

    public function mutable(string|int $reference, bool $lock = false): array
    {
        $event = $this->context->record('eventos',$reference,'eventos.asistencia',null,$lock);
        if ($event['estado'] === 'cancelado') throw new HttpError('El evento fue cancelado.',409);
        return $event;
    }

    private function individual(array $event): void
    {
        if ($event['control_participantes'] !== 'individual') throw new HttpError('El evento no usa registro individual.',422);
    }

    public function find(array $event, int $person): ?array
    {
        return $this->repository->one('SELECT a.* FROM '.self::JOIN.' WHERE a.evento=? AND p.id=?',[$event['id'],$person]);
    }

    public function entry(array $event, string $reference): array
    {
        $entry = $this->repository->one('SELECT a.*,p.id person_id FROM '.self::JOIN.' WHERE a.uuid=? AND a.evento=?',
            [Values::binary($reference),$event['id']]) ?? throw new HttpError('Participante no disponible.',404);
        if ($entry['person_id'] !== null) {
            $this->context->person((int)$entry['person_id'],'eventos.asistencia',(int)$event['proceso'],$entry['persona_directa']===null);
        } else {
            $this->externalAccess($event,'eventos.asistencia');
        }
        return $entry;
    }

    public function externalAccess(array $event, string $permission): void
    {
        $context = $this->context->require('eventos',(int)$event['proceso'],$permission);
        if (!$this->context->broad($context,$permission) && (int)$event['creado_por'] !== $context['actor']) {
            throw new HttpError('Se requiere alcance amplio o ser creador para registrar externos.',403);
        }
    }

    // Todos los escritores adquieren primero el bloqueo del evento, incluidas las vinculaciones de la cola.
    public function link(array $event, array $person, string $state): ?string
    {
        $this->individual($event);
        if ($this->find($event,(int)$person['id'])) return null;
        $administrative = (bool)$event['administrativo'];
        $participation = $administrative ? null : ($person['participation'] ?? throw new HttpError('La persona necesita participación activa.',422));
        return $this->insert($event,$state,$participation,$administrative ? (int)$person['id'] : null);
    }

    private function insert(array $event, string $state, ?int $participation, ?int $person, ?string $name = null, ?string $contact = null, ?string $key = null): string
    {
        $reference = Values::uuid();
        $instant = OperationalTime::now();
        $local = OperationalTime::local($instant);
        $attended = $state === 'asistio';
        $id = $this->repository->insert('INSERT INTO eventos_participantes
            (uuid,evento,persona_proceso,persona_directa,nombre_externo,contacto_externo,estado,registrado_por,fecha,registro_utc,asistencia_en,asistencia_utc,operacion_externa)
            VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)',
            [Values::binary($reference),$event['id'],$participation,$person,$name,$contact,$state,$this->context->actor(),$local,$instant,$attended ? $local : null,$attended ? $instant : null,$key]);
        $this->mirror($event,$participation,$state);
        $this->context->history('eventos',$event,'registrar_asistencia','',null,['participacion'=>$id,'estado'=>$state],$instant);
        return $reference;
    }

    public function change(array $event, array $entry, string $state): bool
    {
        if ($entry['estado'] === $state) return false;
        $instant = OperationalTime::now();
        $attendance = $state === 'asistio' ? $instant : null;
        $this->repository->execute("UPDATE eventos_participantes SET estado=?,asistencia_en=?,asistencia_utc=?,fecha_asistencia=NULL,registrado_por=? WHERE id=?",
            [$state,OperationalTime::local($attendance),$attendance,$this->context->actor(),$entry['id']]);
        $this->mirror($event,$entry['persona_proceso'] === null ? null : (int)$entry['persona_proceso'],$state);
        $this->context->history('eventos',$event,'corregir_asistencia','',
            ['participacion'=>(int)$entry['id'],'estado'=>$entry['estado'],'asistencia_en'=>$entry['asistencia_en'],'asistencia_utc'=>$entry['asistencia_utc'],'registrado_por'=>(int)$entry['registrado_por']],
            ['participacion'=>(int)$entry['id'],'estado'=>$state],$instant);
        return true;
    }

    public function imported(array $event, int $person, string $state): void
    {
        $entry=$this->find($event,$person);
        if (!$entry) throw new HttpError('Participación no disponible.',409);
        $instant=OperationalTime::now();
        $day=$state==='asistio' ? substr($event['fecha_inicio'],0,10) : null;
        $this->repository->execute('UPDATE eventos_participantes SET fecha_asistencia=?,importacion_utc=?,
            asistencia_en=NULL,asistencia_utc=NULL WHERE id=?',[$day,$instant,$entry['id']]);
        $this->context->history('eventos',$event,'asistencia_importada','',null,
            ['participacion'=>(int)$entry['id'],'fecha_asistencia'=>$day,'importacion_utc'=>$instant],$instant);
    }

    private function mirror(array $event, ?int $participation, string $state): void
    {
        if ($participation === null) return;
        $this->repository->execute('INSERT INTO eventos_asistentes (evento,persona_proceso,invitado,confirmado,asistio,registrado_por)
            VALUES (?,?,1,?,?,?) ON DUPLICATE KEY UPDATE confirmado=VALUES(confirmado),asistio=VALUES(asistio),registrado_por=VALUES(registrado_por)',
            [$event['id'],$participation,(int)in_array($state,['confirmado','asistio'],true),(int)($state==='asistio'),$this->context->actor()]);
    }

    public function attendance(string $uuid, array $data): array
    {
        return $this->repository->transaction(function () use ($uuid,$data) {
            $event = $this->mutable($uuid,true);
            $this->context->version($event,$data);
            if ($event['control_participantes'] === 'agregado') {
                $count = Values::integer($data['count'] ?? null,0,10000000);
                if ($event['cantidad_asistentes'] === null || (int)$event['cantidad_asistentes'] !== $count) {
                    $this->repository->updateRecord('eventos',(int)$event['id'],['cantidad_asistentes'=>$count]);
                    $this->context->history('eventos',$event,'registrar_conteo','',['cantidad'=>$event['cantidad_asistentes']],['cantidad'=>$count]);
                }
                return ['count'=>$count];
            }
            $this->individual($event);
            $state = Catalog::choice($data['state'] ?? 'invitado',self::STATES);
            if (($data['participant'] ?? '') !== '') {
                $entry = $this->entry($event,$data['participant']);
                if (!empty($data['expected_state']) && $entry['estado'] !== $data['expected_state'] && $entry['estado'] !== $state) {
                    throw new HttpError('La participación cambió. Actualiza la tabla antes de corregirla.',409);
                }
                $this->change($event,$entry,$state);
                return ['uuid'=>Values::uuidText($entry['uuid']),'state'=>$state];
            }
            $person = $this->personReference($data['person'] ?? null,'eventos.asistencia',(int)$event['proceso'],!(bool)$event['administrativo']);
            if ($person !== null) {
                $reference = $this->link($event,$person,$state) ?? throw new HttpError('La persona ya participa en este evento. Actualiza su registro.',409);
                return ['uuid'=>$reference,'state'=>$state];
            }
            if (!$event['permite_externos']) throw new HttpError('Este evento no admite invitados externos.',422);
            $this->externalAccess($event,'eventos.asistencia');
            $key = empty($data['idempotency']) ? null : Values::binary($data['idempotency']);
            if ($key !== null && ($existing=$this->repository->one('SELECT uuid,estado FROM eventos_participantes WHERE evento=? AND operacion_externa=?',[$event['id'],$key]))) {
                return ['uuid'=>Values::uuidText($existing['uuid']),'state'=>$existing['estado']];
            }
            $reference = $this->insert($event,$state,null,null,Values::text($data['external_name'] ?? null,180),Values::text($data['external_contact'] ?? '',150,true),$key);
            return ['uuid'=>$reference,'state'=>$state];
        });
    }

    public function batch(string $uuid, array $data): array
    {
        $references = array_values(array_unique(array_map(static fn($value)=>Values::text($value,36),Catalog::list($data['participants'] ?? [],500))));
        return $this->repository->transaction(function () use ($uuid,$references) {
            $event = $this->mutable($uuid,true);
            $this->individual($event);
            $result = ['updated'=>0,'skipped'=>0,'rejected'=>0,'issues'=>[]];
            foreach ($references as $reference) {
                try {
                    $entry = $this->entry($event,$reference);
                    if (in_array($entry['estado'],['cancelo','no_asistio'],true)) throw new HttpError('Requiere una corrección individual.',409);
                    $result[$this->change($event,$entry,'asistio') ? 'updated' : 'skipped']++;
                } catch (HttpError|\InvalidArgumentException $error) {
                    $result['rejected']++;
                    $result['issues'][] = ['participant'=>$reference,'message'=>'Participación no disponible para confirmar en bloque.'];
                }
            }
            return $result;
        });
    }

    private function candidates(array $event, array $filters): array
    {
        $this->individual($event);
        $process = (int)$event['proceso'];
        [$scope,$args] = (new ScopeRepository($this->repository->connection()))->predicate('eventos.asistencia',$process);
        $from = ' FROM personas p LEFT JOIN personas_procesos current_pp ON current_pp.persona=p.id AND current_pp.proceso=?';
        $where = "p.organizacion=? AND ($scope)
            AND NOT EXISTS (SELECT 1 FROM eventos_participantes a WHERE a.evento=? AND a.persona_directa=p.id)
            AND NOT EXISTS (SELECT 1 FROM eventos_participantes a WHERE a.evento=? AND a.persona_proceso=current_pp.id)";
        $args = [$process,$event['organizacion'],...$args,$event['id'],$event['id']];
        if (!$event['administrativo']) $where .= ' AND current_pp.activo=1';
        $search = $filters['search'] ?? '';
        if ($search !== '') {
            $where .= " AND (CONCAT_WS(' ',p.nombre,p.paterno,p.materno) LIKE ? OR p.codigo_persona LIKE ?)";
            $term = '%'.Values::text($search,100).'%';
            array_push($args,$term,$term);
        }
        return [$from,$where,$args];
    }

    public function options(string $uuid, array $filters): array
    {
        $event = $this->mutable($uuid);
        [$from,$where,$args] = $this->candidates($event,$filters);
        $select = "SELECT p.uuid,p.codigo_persona,CONCAT_WS(' ',p.nombre,p.paterno,p.materno) nombre";
        $result = $this->repository->page("$select $from WHERE $where ORDER BY p.nombre,p.id",$args,$filters);
        foreach ($result['rows'] as &$person) $person['uuid'] = Values::uuidText($person['uuid']);
        return [...$result,'total'=>(int)$this->repository->one("SELECT COUNT(*) total $from WHERE $where",$args)['total']];
    }

    private function selection(array $event, array $data): array
    {
        [$from,$where,$args] = $this->candidates($event,[]);
        [$selection,$parameters] = Selection::predicate($data,'p.uuid',static function (array $filter): array {
            $search = Values::text($filter['search'] ?? '',100,true);
            if ($search === '') return ['1=1',[]];
            $term = '%'.$search.'%';
            return ["(CONCAT_WS(' ',p.nombre,p.paterno,p.materno) LIKE ? OR p.codigo_persona LIKE ?)",[$term,$term]];
        });
        return [$from,"$where AND ($selection)",[...$args,...$parameters]];
    }

    public function select(string $uuid, array $data, bool $save): array
    {
        return $this->repository->transaction(function () use ($uuid,$data,$save) {
            $event = $this->mutable($uuid,$save);
            [$from,$where,$args] = $this->selection($event,$data);
            $total = (int)$this->repository->one("SELECT COUNT(*) total $from WHERE $where",$args)['total'];
            if (!$save) {
                $page = $this->repository->page("SELECT p.uuid,p.codigo_persona,CONCAT_WS(' ',p.nombre,p.paterno,p.materno) nombre
                    $from WHERE $where ORDER BY p.nombre,p.id",$args,$data);
                foreach ($page['rows'] as &$person) $person['uuid'] = Values::uuidText($person['uuid']);
                return [...$page,'total'=>$total];
            }
            if (isset($data['expected']) && $total > Values::integer($data['expected'],0,20000)) {
                throw new HttpError('La selección creció. Revisa el total antes de confirmar.',409);
            }
            $state = Catalog::choice($data['state'] ?? 'invitado',['invitado','asistio']);
            if ($total > 20000) throw new HttpError('Divide el registro en grupos de hasta 20 000 personas.',422);
            $updated = 0;
            $last = 0;
            do {
                $rows = $this->repository->rows("SELECT p.id,current_pp.id participation $from WHERE $where AND p.id>? ORDER BY p.id LIMIT 250",[...$args,$last]);
                foreach ($rows as $person) {
                    $last = (int)$person['id'];
                    // La consulta ya excluye a todas las personas vinculadas al evento bloqueado.
                    $administrative = (bool)$event['administrativo'];
                    $this->insert($event,$state,$administrative ? null : (int)$person['participation'],$administrative ? $last : null);
                    $updated++;
                }
            } while (count($rows) === 250);
            return ['updated'=>$updated,'skipped'=>max(0,(int)($data['expected'] ?? $total)-$updated)];
        });
    }
}
