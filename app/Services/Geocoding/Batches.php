<?php

declare(strict_types=1);

namespace App\Services\Geocoding;

use App\Core\HttpError;
use App\Repositories\CommonRepository;
use App\Services\Common\Access;
use App\Services\Common\AuditService;
use App\Services\Common\QueueService;
use App\Services\Common\Values;
use App\Services\Operations\OperationalTime;

final class Batches
{
    private QueueService $queue;
    private Locations $locations;
    private Geocoder $geocoder;
    private Classifier $classifier;

    public function __construct(private CommonRepository $repository, ?Geocoder $geocoder = null)
    {
        $this->queue = new QueueService($repository);
        $this->locations = new Locations($repository);
        $this->geocoder = $geocoder ?? new Geocoder($repository);
        $this->classifier = new Classifier();
    }

    public function start(int $organization, array $ids, string $mode, ?string $replaces = null): array
    {
        $access = new Access($this->repository);
        $access->super();
        $actor = $access->actor();
        if ($ids===[] || count($ids)>250 || array_filter($ids,fn ($id)=>!is_string($id))!==[]) {
            throw new \InvalidArgumentException('Selecciona de una a 250 ubicaciones autorizadas.');
        }
        if (!in_array($mode,['configurada','automatica','geoapify','locationiq'],true)) {
            throw new \InvalidArgumentException('Selecciona una modalidad válida.');
        }
        if ($replaces!==null) {
            $old = $this->lot($organization,$replaces);
            if ($old['estado']!=='completado' || count($ids)!==1) throw new HttpError('La búsqueda anterior debe estar terminada.',409);
            $target = $this->locations->get($organization,reset($ids));
            $previous = $this->repository->one('SELECT i.proveedor,i.estado FROM geocodificacion_destinos d JOIN geocodificacion_items i ON i.id=d.item
                WHERE d.lote=? AND d.ubicacion=? AND d.version=?',[$replaces,$target['id'],$target['version']]);
            if (!$previous || !$previous['proveedor'] || $previous['proveedor']===$mode || !in_array($mode,['geoapify','locationiq'],true)) {
                throw new HttpError('Selecciona una búsqueda con el proveedor alternativo.',409);
            }
        }
        return $this->repository->transaction(function () use ($organization,$ids,$mode,$actor) {
            $this->repository->one('SELECT id FROM organizaciones WHERE id=? FOR UPDATE',[$organization])
                ?? throw new HttpError('Organización no disponible.',404);
            $targets = array_map(fn ($id)=>$this->locations->get($organization,$id,true),array_values(array_unique($ids)));
            $lot = Values::uuid();
            $now=OperationalTime::instant();
            $instant=OperationalTime::now($now);
            $this->repository->execute("INSERT INTO geocodificacion_lotes
                (id,organizacion,usuario,modo,estado,seleccionados,creado_en,actualizado_en)
                VALUES (?,?,?,?,'pendiente',?,?,?)",[$lot,$organization,$actor,$mode,count($ids),$instant,$instant]);
            $items = [];
            foreach ($targets as $target) {
                $address = new Address(json_decode($target['domicilio'],true,512,JSON_THROW_ON_ERROR));
                $hash = $address->fingerprint();
                $items[$hash] ??= $this->repository->insert("INSERT INTO geocodificacion_items
                    (lote,huella,domicilio,estado,intentos) VALUES (?,?,?,'pendiente','{}')",[$lot,$hash,Values::json($address->original)]);
                $this->repository->execute('INSERT INTO geocodificacion_destinos (lote,ubicacion,version,item) VALUES (?,?,?,?)',
                    [$lot,$target['id'],$target['version'],$items[$hash]]);
            }
            $this->dispatch($this->lot($organization,$lot),$now);
            (new AuditService($this->repository))->record($organization,null,'solicitar','geocodificacion',$lot,null,
                ['seleccionados'=>count($ids),'unicos'=>count($items)],instant:$instant);
            return ['id'=>$lot,'selected'=>count($ids),'unique'=>count($items)];
        });
    }

    public function listing(int $organization): array
    {
        (new Access($this->repository))->super();
        return array_map(fn ($row)=>$this->summary($row),
            $this->repository->rows('SELECT * FROM geocodificacion_lotes WHERE organizacion=? ORDER BY creado_en DESC,id LIMIT 25',[$organization]));
    }

    public function detail(int $organization, string $id): array
    {
        (new Access($this->repository))->super();
        $lot = $this->lot($organization,$id);
        $rows = $this->repository->rows('SELECT u.uuid,u.nombre,u.version actual,d.version,d.revision,i.estado,i.proveedor,
            IF(i.expira_en>?,i.sugerencia,NULL) sugerencia
            FROM geocodificacion_destinos d JOIN geografia_ubicaciones u ON u.id=d.ubicacion
            JOIN geocodificacion_items i ON i.id=d.item WHERE d.lote=? AND u.organizacion=? ORDER BY u.nombre,u.id',[OperationalTime::now(),$id,$organization]);
        return [...$this->summary($lot),'locations'=>array_map(fn ($row)=>[
            'id'=>$row['uuid'],'name'=>$row['nombre'],'current'=>(int) $row['actual']===(int) $row['version'],
            'state'=>$row['estado'],'review'=>$row['revision'],'provider'=>Geocoder::label($row['proveedor']),
            'provider_id'=>$row['proveedor'],'suggestion'=>$row['sugerencia'] ? json_decode($row['sugerencia'],true) : null,
        ],$rows)];
    }

    public function control(int $organization, string $id, string $action, ?string $remote = null, ?int $actor = null): void
    {
        $access = new Access($this->repository);
        $access->super($actor);
        $this->withLock('lote:'.$id,function () use ($organization,$id,$action,$remote,$actor) {
            $this->repository->transaction(function () use ($organization,$id,$action,$remote,$actor) {
                $lot = $this->lot($organization,$id);
                $state = $lot['estado'];
                $next = match (true) {
                    $action==='pausar' && $state==='pendiente' => 'pausado',
                    $action==='reanudar' && $state==='pausado' => 'pendiente',
                    $action==='reanudar' && $state==='conciliacion' && $lot['remoto']!=='enviando' => 'pendiente',
                    $action==='conciliar' && $state==='conciliacion' && $lot['remoto']==='enviando' &&
                        $actor!==null && $remote!==null && preg_match('/^[a-zA-Z0-9_-]{1,128}$/D',$remote) && $remote!=='enviando' => 'pendiente',
                    $action==='recuperar' && $state==='pendiente' && $this->recoverable($lot) => 'pendiente',
                    $action==='cancelar' && in_array($state,['pendiente','pausado','conciliacion'],true) => 'cancelado',
                    default => throw new HttpError('La acción no está disponible para el estado actual.',409),
                };
                $now=OperationalTime::instant();
                $instant=OperationalTime::now($now);
                $this->repository->execute('UPDATE geocodificacion_lotes SET estado=?,generacion=generacion+1,sondeos=0,
                    remoto=COALESCE(?,remoto),actualizado_en=? WHERE id=?',[$next,$action==='conciliar' ? $remote : null,$instant,$id]);
                if ($next==='pendiente') $this->dispatch($this->lot($organization,$id),$now);
                if ($next==='cancelado') $this->releasePoll($id);
                (new AuditService($this->repository))->record($organization,null,$action,'geocodificacion',$id,['estado'=>$state],['estado'=>$next],[],$actor,$instant);
            });
        });
    }

    public function review(int $organization, string $id, string $location, array $data): array
    {
        $access = new Access($this->repository);
        $access->super();
        return $this->repository->transaction(function () use ($organization,$id,$location,$data,$access) {
            $lot = $this->lot($organization,$id);
            if ($lot['estado']==='cancelado') throw new HttpError('El trabajo fue cancelado.',409);
            $target = $this->locations->get($organization,$location,true);
            $row = $this->repository->one('SELECT d.revision,d.version,i.proveedor,i.expira_en,i.sugerencia FROM geocodificacion_destinos d
                JOIN geocodificacion_items i ON i.id=d.item WHERE d.lote=? AND d.ubicacion=? FOR UPDATE',[$id,$target['id']]);
            $instant=OperationalTime::now();
            if (!$row || !$row['sugerencia'] || $row['expira_en']===null || $row['expira_en']<=$instant
                || (int) $row['version']!==(int) $target['version'] || $row['revision']!==null) {
                throw new HttpError('La sugerencia caducó, cambió o ya fue revisada.',409);
            }
            $action = $data['action'] ?? '';
            if ($action==='confirmar') {
                $result = json_decode($row['sugerencia'],true,512,JSON_THROW_ON_ERROR);
                if ($result['classification']!=='inmueble' || $target['latitud']!==null) {
                    throw new HttpError('La sugerencia requiere evidencia de inmueble y una ubicación sin coordenadas previas.',409);
                }
                $candidate = $result['candidates'][0];
                $point = Coordinates::from($candidate['latitude'],$candidate['longitude']);
                $evidence = array_intersect_key($candidate,array_flip(['matches','differences','geometry','type','confidence']));
                $this->repository->execute("UPDATE geografia_ubicaciones SET latitud=?,longitud=?,origen='geocodificacion',
                    precision_ubicacion='inmueble',proveedor=?,obtenida_en=?,verificacion='verificada',
                    verificada_en=?,verificada_por=?,evidencia=?,atribucion=?,revision_coordenadas=revision_coordenadas+1 WHERE id=?",
                    [$point->latitude,$point->longitude,$row['proveedor'],$instant,$instant,$access->actor(),Values::json($evidence),Values::json($candidate['attribution']),$target['id']]);
            } elseif ($action!=='descartar') throw new \InvalidArgumentException('Selecciona una acción de revisión.');
            $this->repository->execute('UPDATE geocodificacion_destinos SET revision=? WHERE lote=? AND ubicacion=?',
                [$action==='confirmar' ? 'confirmada' : 'descartada',$id,$target['id']]);
            (new AuditService($this->repository))->record($organization,null,$action,'geografia_ubicaciones',(int) $target['id'],
                null,['proveedor'=>$row['proveedor']],instant:$instant);
            return $this->locations->present($this->locations->get($organization,$location));
        });
    }

    public function tick(string $id, int $organization, int $generation, int $step): void
    {
        $this->withLock('lote:'.$id,function () use ($id,$organization,$generation,$step) {
            $lot = $this->lot($organization,$id);
            if ($lot['estado']!=='pendiente' || (int) $lot['generacion']!==$generation || (int) $lot['paso']!==$step) return;
            try { (new Access($this->repository))->super((int) $lot['usuario']); }
            catch (HttpError) { $this->state($id,'cancelado'); $this->releasePoll($id); return; }
            $delay = $this->withLock('organizacion:'.$organization,fn ()=>$this->process($lot),2);
            $this->repository->transaction(function () use ($id,$organization,$delay) {
                $current = $this->lot($organization,$id);
                if ($current['estado']!=='pendiente') return;
                if (!$this->repository->one("SELECT id FROM geocodificacion_items WHERE lote=? AND estado='pendiente' LIMIT 1",[$id])) {
                    $this->state($id,'completado');
                } else {
                    $now=OperationalTime::instant();
                    $this->repository->execute('UPDATE geocodificacion_lotes SET paso=paso+1,actualizado_en=? WHERE id=?',[OperationalTime::now($now),$id]);
                    $this->dispatch($this->lot($organization,$id),$now,$delay);
                }
            });
        },2);
    }

    private function process(array $lot): int
    {
        $id = $lot['id'];
        if ($lot['remoto']==='enviando') {
            $this->state($id,'conciliacion');
            return 0;
        }
        if ($lot['remoto']!==null) return $this->poll($lot);

        $items = $this->repository->rows("SELECT i.* FROM geocodificacion_items i WHERE i.lote=? AND i.estado='pendiente' ORDER BY i.id",[$id]);
        $providers = $this->geocoder->order($lot['modo']);
        if ($items===[]) return 0;
        $eligible = array_values(array_filter($items,function ($item) use ($lot) {
            // Sólo la versión admitida puede generar una consulta. Cada destino conserva su propia revisión.
            $targets = $this->repository->rows('SELECT u.proposito FROM geocodificacion_destinos d
                JOIN geografia_ubicaciones u ON u.id=d.ubicacion AND u.version=d.version
                WHERE d.item=? AND u.organizacion=?',[$item['id'],$lot['organizacion']]);
            foreach ($targets as $target) {
                try { Locations::assertPurpose($target['proposito']); return true; }
                catch (HttpError) { continue; }
            }
            $this->finish($item,'error',null);
            return false;
        }));
        if ($eligible===[]) return 0;

        $primary = $providers[0];
        if ($primary instanceof BatchProvider) {
            $batch = [];
            foreach ($eligible as $item) {
                if ($this->attempts($item)!==[] || $this->cached($lot,$item,$primary)!==null) continue;
                if ($this->otherRemote($lot,$item)) continue;
                $batch[] = $item;
                if (count($batch)>=100) break;
            }
            if (count($batch)>1) {
                $delay = $this->submit($lot,$batch,$primary);
                if ($delay!==null) return $delay;
            }
        }
        return $this->single($lot,$eligible[0],$providers);
    }

    private function submit(array $lot, array $items, BatchProvider $provider): ?int
    {
        $id = $lot['id'];
        $addresses = [];
        $ids = [];
        foreach ($items as $item) {
            $address = $this->address($item);
            $addresses[$address->text()] = $address;
            $ids[] = (int) $item['id'];
        }
        try {
            $remote = $this->geocoder->call($provider,'alta_lote',$provider->batchUnits(count($addresses)),$id,
                fn ()=>$provider->submit(array_values($addresses)),function () use ($id,$ids,$provider) {
                    $this->repository->execute("UPDATE geocodificacion_lotes SET remoto='enviando',remoto_proveedor=?,remotos_items=?,sondeos=0 WHERE id=?",
                        [$provider->id(),Values::json($ids),$id]);
                });
            $this->repository->execute('UPDATE geocodificacion_lotes SET remoto=? WHERE id=?',[$remote,$id]);
            return 15;
        } catch (ProviderFailure $error) {
            if (in_array($error->reason,['timeout','conexion','respuesta','proveedor'],true)) {
                // El servidor pudo haber aceptado el lote antes de perderse el acuse.
                $this->state($id,'conciliacion');
                return 0;
            }
            $this->releasePoll($id);
            $this->repository->execute('UPDATE geocodificacion_lotes SET remoto=NULL,remoto_proveedor=NULL,remotos_items=NULL WHERE id=?',[$id]);
            return null;
        }
    }

    private function releasePoll(string $id): void
    {
        $this->repository->execute("DELETE FROM geocodificacion_consumo WHERE lote=? AND operacion='reserva_sondeo' AND estado='reservado'",[$id]);
    }

    private function poll(array $lot): int
    {
        $id = $lot['id'];
        $provider = $this->geocoder->provider($lot['remoto_proveedor']);
        if (!$provider instanceof BatchProvider) throw new \LogicException('Se requiere un adaptador de lotes.');
        if ((int) $lot['sondeos']>=12) {
            $this->state($id,'conciliacion');
            return 0;
        }
        try {
            $results = $this->geocoder->call($provider,'sondeo',1,$id,fn ()=>$provider->poll($lot['remoto']),fn ()=>
                $this->repository->execute('UPDATE geocodificacion_lotes SET sondeos=sondeos+1 WHERE id=?',[$id]));
        } catch (ProviderFailure $error) {
            if (in_array($error->reason,['credenciales','solicitud','deshabilitado','limite_configurado'],true)) {
                $this->state($id,'conciliacion');
                return 0;
            }
            return max(30,$error->retryAfter);
        }
        if ($results===null) return min(240,20*(1+(int) $lot['sondeos']));

        $ids = json_decode($lot['remotos_items'],true,512,JSON_THROW_ON_ERROR);
        $items = $this->repository->rows('SELECT * FROM geocodificacion_items WHERE lote=? AND id IN ('
            .implode(',',array_fill(0,count($ids),'?')).')',[$id,...$ids]);
        $fallback = count($this->geocoder->order($lot['modo']))>1;
        $this->repository->transaction(function () use ($lot,$items,$results,$provider,$fallback,$id) {
            foreach ($items as $item) {
                $address = $this->address($item);
                $result = $this->classifier->evaluate($address,$results[$address->text()] ?? []);
                $expiresAt=$this->cache($lot,$item,$provider,$result);
                $this->accept($item,$provider,$result,$fallback,$expiresAt);
            }
            $this->repository->execute('UPDATE geocodificacion_lotes SET remoto=NULL,remoto_proveedor=NULL,remotos_items=NULL WHERE id=?',[$id]);
        });
        return 0;
    }

    private function single(array $lot, array $item, array $providers): int
    {
        $attempts = $this->attempts($item);
        $delays = [];
        foreach ($providers as $index=>$provider) {
            $providerId = $provider->id();
            $attempt = $attempts[$providerId] ?? ['count'=>0,'done'=>false];
            if ($attempt['done']) continue;
            if ($this->otherRemote($lot,$item)) return 20;
            $cached = $this->cached($lot,$item,$provider);
            if ($cached !== null) {
                $this->repository->execute('UPDATE geocodificacion_items SET reutilizada=1 WHERE id=?',[$item['id']]);
                $this->accept($item,$provider,$cached['result'],$index+1<count($providers),$cached['expires_at']);
                return 0;
            }
            if (($attempt['retry_at'] ?? 0)>time()) {
                $delays[] = $attempt['retry_at']-time();
                continue;
            }
            try {
                $result = $this->classifier->evaluate($this->address($item),
                    $this->geocoder->call($provider,'consulta',1,$lot['id'],fn ()=>$provider->search($this->address($item))));
                $this->repository->transaction(function () use ($lot,$item,$provider,$result,$index,$providers) {
                    $expiresAt=$this->cache($lot,$item,$provider,$result);
                    $this->accept($item,$provider,$result,$index+1<count($providers),$expiresAt);
                });
                return 0;
            } catch (ProviderFailure $error) {
                if (in_array($error->reason,['espera','frecuencia','cuota'],true)) {
                    $delays[] = max(2,$error->retryAfter);
                    continue;
                }
                $count = $attempt['count']+1;
                $permanent = in_array($error->reason,['credenciales','deshabilitado','solicitud','limite_configurado'],true) || $count>=3;
                $delay = 15 * 2**($count-1);
                $attempts[$providerId] = ['count'=>$count,'done'=>$permanent,'retry_at'=>time()+$delay,'reason'=>$error->reason];
                $this->saveAttempts($item,$attempts);
                if (!$permanent) $delays[] = $delay;
            }
        }
        if ($delays!==[]) return min($delays);
        if ($item['sugerencia']!==null) {
            $stored = json_decode($item['sugerencia'],true,512,JSON_THROW_ON_ERROR);
            $this->finish($item,$stored['classification'],$item['proveedor']);
        } else $this->finish($item,'error',null);
        return 0;
    }

    private function accept(array $item, Provider $provider, array $result, bool $alternate, string $expiresAt): void
    {
        $classification = $result['classification'];
        $allowedFallback = in_array($classification,['sin_resultado','incorrecta'],true);
        $attempts = $this->attempts($item);
        $attempts[$provider->id()] = ['count'=>($attempts[$provider->id()]['count'] ?? 0)+1,'done'=>true];
        $this->saveAttempts($item,$attempts);
        $state = $allowedFallback && $alternate ? 'pendiente' : $classification;
        $this->repository->execute('UPDATE geocodificacion_items SET estado=?,proveedor=?,sugerencia=?,
            expira_en=? WHERE id=?',
            [$state,$provider->id(),Values::json($result),$expiresAt,$item['id']]);
    }

    private function otherRemote(array $lot, array $item): bool
    {
        $others = $this->repository->rows("SELECT l.remotos_items,i.id FROM geocodificacion_lotes l JOIN geocodificacion_items i ON i.lote=l.id
            WHERE l.organizacion=? AND l.id<>? AND l.estado IN ('pendiente','conciliacion') AND l.remoto IS NOT NULL
            AND i.estado='pendiente' AND i.huella=?",[$lot['organizacion'],$lot['id'],$item['huella']]);
        foreach ($others as $other) {
            if (in_array((int) $other['id'],json_decode($other['remotos_items'],true) ?? [],true)) return true;
        }
        return false;
    }

    private function cached(array $lot, array $item, Provider $provider): ?array
    {
        $row = $this->repository->one('SELECT resultado,expira_en FROM geocodificacion_cache WHERE organizacion=? AND proveedor=?
            AND huella=? AND expira_en>?',[$lot['organizacion'],$provider->id(),$item['huella'],OperationalTime::now()]);
        return $row ? ['result'=>json_decode($row['resultado'],true,512,JSON_THROW_ON_ERROR),'expires_at'=>$row['expira_en']] : null;
    }

    private function cache(array $lot, array $item, Provider $provider, array $result): string
    {
        $expiresAt=OperationalTime::now(OperationalTime::instant()->add(new \DateInterval('PT24H')));
        $this->repository->execute('INSERT INTO geocodificacion_cache (organizacion,proveedor,huella,resultado,expira_en)
            VALUES (?,?,?,?,?) ON DUPLICATE KEY UPDATE
            resultado=VALUES(resultado),expira_en=VALUES(expira_en)',[$lot['organizacion'],$provider->id(),$item['huella'],Values::json($result),$expiresAt]);
        return $expiresAt;
    }

    private function summary(array $lot): array
    {
        $id = $lot['id'];
        $states = array_map('intval',array_column($this->repository->rows('SELECT estado,COUNT(*) total FROM geocodificacion_items WHERE lote=? GROUP BY estado',[$id]),'total','estado'));
        $count = array_sum($states);
        $pending = $states['pendiente'] ?? 0;
        $cost = $this->repository->rows("SELECT proveedor,
            SUM(CASE WHEN operacion='reserva_sondeo' THEN 0 ELSE unidades END) total,
            SUM(CASE WHEN operacion='reserva_sondeo' AND fecha>UTC_TIMESTAMP(6)-INTERVAL 24 HOUR THEN unidades ELSE 0 END) reserved,
            SUM(operacion<>'reserva_sondeo') calls FROM geocodificacion_consumo WHERE lote=? GROUP BY proveedor",[$id]);
        $cacheHits = (int) $this->repository->one('SELECT COUNT(*) total FROM geocodificacion_items WHERE lote=? AND reutilizada=1',[$id])['total'];
        return ['id'=>$id,'state'=>$lot['estado'],'can_poll'=>$lot['remoto']!==null && $lot['remoto']!=='enviando',
            'recoverable'=>$lot['estado']==='pendiente' && $this->recoverable($lot),'mode'=>$lot['modo'],'created_at'=>$lot['creado_en'],
            'created_at_utc'=>OperationalTime::iso($lot['creado_en']),'updated_at_utc'=>OperationalTime::iso($lot['actualizado_en']),'selected'=>(int) $lot['seleccionados'],
            'unique'=>$count,'avoided'=>max(0,(int) $lot['seleccionados']-$count)+$cacheHits,'pending'=>$pending,'processed'=>$count-$pending,
            'useful'=>($states['inmueble'] ?? 0)+array_sum(array_intersect_key($states,array_flip(['numero_aproximado','calle','colonia','localidad','municipio']))),
            'approximate'=>array_sum(array_intersect_key($states,array_flip(['numero_aproximado','calle','colonia','localidad','municipio']))),
            'review'=>($states['ambigua'] ?? 0)+($states['inmueble'] ?? 0),
            'unmatched'=>($states['sin_resultado'] ?? 0)+($states['incorrecta'] ?? 0),'errors'=>$states['error'] ?? 0,
            'usage'=>array_map(fn ($row)=>['provider'=>Geocoder::label($row['proveedor']),'units'=>(float) $row['total'],'reserved'=>(float) $row['reserved'],'calls'=>(int) $row['calls']],$cost)];
    }

    private function recoverable(array $lot): bool
    {
        $key = hash('sha256',$lot['id'].':'.$lot['generacion'].':'.$lot['paso']);
        $step = $this->repository->one("SELECT estado FROM trabajos WHERE tipo='geocodificacion' AND idempotencia=?",[$key]);
        return in_array($step['estado'] ?? '',['fallido','cancelado'],true);
    }

    public function prune(?\DateTimeInterface $reference=null): void
    {
        $instant=OperationalTime::now($reference);
        $this->repository->execute('DELETE FROM geocodificacion_cache WHERE expira_en<=? LIMIT 5000',[$instant]);
        $this->repository->execute('UPDATE geocodificacion_items SET sugerencia=NULL WHERE expira_en<=? AND sugerencia IS NOT NULL LIMIT 5000',[$instant]);
    }

    private function lot(int $organization, string $id): array
    {
        Values::binary($id);
        return $this->repository->one('SELECT * FROM geocodificacion_lotes WHERE id=? AND organizacion=?',[$id,$organization])
            ?? throw new HttpError('Trabajo de geocodificación no disponible.',404);
    }

    private function state(string $id, string $state): void
    {
        $this->repository->execute('UPDATE geocodificacion_lotes SET estado=?,actualizado_en=? WHERE id=?',[$state,OperationalTime::now(),$id]);
    }

    private function finish(array $item, string $state, ?string $provider): void
    {
        $this->repository->execute('UPDATE geocodificacion_items SET estado=?,proveedor=? WHERE id=?',[$state,$provider,$item['id']]);
    }

    private function address(array $item): Address { return new Address(json_decode($item['domicilio'],true,512,JSON_THROW_ON_ERROR)); }
    private function attempts(array $item): array { return json_decode($item['intentos'],true,512,JSON_THROW_ON_ERROR); }
    private function saveAttempts(array $item, array $attempts): void
    {
        $this->repository->execute('UPDATE geocodificacion_items SET intentos=? WHERE id=?',[Values::json($attempts),$item['id']]);
    }

    private function dispatch(array $lot, \DateTimeImmutable $now, int $delay = 0): void
    {
        $id = $lot['id'];
        $generation = (int) $lot['generacion'];
        $step = (int) $lot['paso'];
        $delay = max(0,min(86400,$delay));
        $available = $delay ? $now->modify("+$delay seconds") : null;
        $this->queue->enqueue('geocodificacion',['lote'=>$id,'generacion'=>$generation,'paso'=>$step],
            (int) $lot['organizacion'],null,(int) $lot['usuario'],"$id:$generation:$step",0,10,$available,$now);
    }

    private function withLock(string $key, callable $work, int $timeout = 0): mixed
    {
        $database = $this->repository->connection()->query('SELECT DATABASE()')->fetchColumn();
        $name = 'sicrat:geo:'.substr(hash('sha256',$database.':'.$key),0,48);
        if (!(int) $this->repository->one('SELECT GET_LOCK(?,?) adquirido',[$name,$timeout])['adquirido']) {
            if ($timeout>0) throw new \App\Services\Common\ServiceFailure('La geocodificación espera a otro trabajador.');
            throw new HttpError('El trabajo está completando una operación. Vuelve a intentarlo.',409);
        }
        try { return $work(); }
        finally { $this->repository->one('SELECT RELEASE_LOCK(?) liberado',[$name]); }
    }
}
