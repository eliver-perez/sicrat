<?php

declare(strict_types=1);

namespace App\Services\Operations;

use App\Core\Auth;
use App\Core\HttpError;
use App\Repositories\PermissionRepository;
use App\Repositories\PersonIdentityRepository;
use App\Repositories\PersonImportRepository;
use App\Services\Common\QueueService;
use App\Services\Common\Values;
use App\Services\PersonIdentityService;
use App\Services\{ImportGeography,PersonImportService,ImportProfile,PersonEvidence};

final class EventImport extends BaseService
{
    public const FIELDS = \App\Services\ImportProfile::LABELS;

    protected function entity(): string { return 'eventos'; }

    private function organizationPermission(string $permission, int $process): bool
    {
        try {
            $effective = (new PermissionRepository($this->repository->connection()))->require($this->context->actor(),$permission,$process);
            return $effective['super'] || in_array('organizacion',$effective['scopes'][$permission],true);
        } catch (HttpError $error) {
            if ($error->statusCode !== 403) throw $error;
            return false;
        }
    }

    public function allowed(array $event): bool
    {
        $process = (int)$event['proceso'];
        return (bool)$event['administrativo'] && $event['control_participantes'] === 'individual'
            && Auth::processId() === $process
            && $this->organizationPermission('personas.importar',$process)
            && $this->organizationPermission('personas.ver',$process)
            && (bool)$this->repository->one('SELECT id FROM eventos_tipos WHERE id=? AND organizacion=? AND proceso=? AND admite_importacion=1',
                [$event['tipo_operativo'],$event['organizacion'],$process]);
    }

    private function targets(string|int $reference, bool $lock = false): array
    {
        $event = (new EventParticipants($this->repository))->mutable($reference,$lock);
        if (!$this->allowed($event)) throw new HttpError('La importación requiere finalidad administrativa autorizada y alcance de organización en Personas.',403);
        return $event;
    }

    public function upload(string $reference, array $file, array $data, bool $sheets): array
    {
        $event = $this->targets($reference);
        $staging = new PersonImportRepository($this->repository->connection());
        $engine = new PersonImportService($staging);
        if ($sheets) return ['sheets'=>$engine->sheets($file)];
        $result = $engine->upload($file,Values::uuidText($staging->organizationUuid((int)$event['organizacion'])),
            $data['delimiter'] ?? ',',Values::integer($data['sheet'] ?? 0,0,199),Values::integer($data['header'] ?? 1,1,100),(int)$event['id']);
        return [...$result,'fields'=>self::FIELDS];
    }

    public function listingBatches(string $reference, array $filters): array
    {
        $event = $this->context->record('eventos',$reference,'eventos.ver');
        $page = $this->repository->page('SELECT b.id,b.total,b.estado,b.f_registro,b.registro_utc,j.estado job_state
            FROM personas_importaciones b LEFT JOIN trabajos j ON j.id=b.trabajo_evento
            WHERE b.evento=? AND b.usuario=? AND '.PersonImportRepository::ACTIVE.'
            ORDER BY b.registro_utc DESC,b.f_registro DESC,b.id',
            [$event['id'],$this->context->actor(),OperationalTime::now()],$filters);
        foreach ($page['rows'] as &$row) {
            $row['created_ts'] = $row['registro_utc'] === null ? null : OperationalTime::fromUtc($row['registro_utc'])->getTimestamp();
            $row = OperationalTime::present($row,['f_registro'=>'registro_utc']);
        }
        return $page;
    }

    public function command(string $reference, string $id, string $action, array $data): array
    {
        Values::binary($id);
        $event = $this->context->record('eventos',$reference,'eventos.ver');
        $staging = new PersonImportRepository($this->repository->connection());
        $staging->acquire($id);
        try {
            $import = $staging->get($id,(int)$event['id']);
            if (!in_array($action,['status','results'],true)) $event = $this->targets($reference);
            return match ($action) {
                'geography'=>(new ImportGeography($this->repository))->review($id,$data),
                'configure'=>$this->configure($staging,$import,$data),
                'review'=>$this->review($staging,$event,$import,$data),
                'decide'=>$this->decide($staging,$event,$import,$data),
                'confirm'=>$this->confirm($staging,$event,$import,$data),
                'resume'=>$this->resume($staging,$event,$import),
                'results'=>$this->results($staging,$import,$data),
                'status'=>$this->status($staging,$event,$import),
                default=>throw new HttpError('Acción de importación no disponible.',404),
            };
        } finally {
            $staging->release($id);
        }
    }

    private function configure(PersonImportRepository $staging, array $import, array $data): array
    {
        if ($import['estado'] !== 'cargado') throw new HttpError('El mapeo ya fue fijado.',409);
        $mapping = PersonImportService::mapping($import,$data['mapping'] ?? [],self::FIELDS);
        if (!array_intersect(['name','code','curp','elector_key'],array_keys($mapping))) throw new \InvalidArgumentException('Relaciona Nombre o Código de Persona.');
        if (count(array_unique($mapping)) !== count($mapping)) throw new \InvalidArgumentException('Asigna cada columna a un solo campo.');
        (new ImportProfile($staging->connection()))->save($import,$mapping,$data['template'] ?? null,$data['geography'] ?? []);
        $staging->updateImport($import['id'],['mapeo'=>Values::json($mapping),'estado'=>'revision']);
        return ['total'=>(int)$import['total']];
    }

    private function review(PersonImportRepository $staging, array $event, array $import, array $data): array
    {
        if (!in_array($import['estado'],['revision','revisado'],true)) throw new HttpError('Revisa el mapeo antes de continuar.',409);
        $id = $import['id'];
        $after = Values::integer($data['after'] ?? 0,0,PersonImportService::MAX_ROWS);
        $pending = $staging->firstPending($id);
        if ($pending !== null && $after >= $pending) throw new HttpError('Revisa los lotes en orden.',409);
        $mapping = json_decode($import['mapeo'],true,512,JSON_THROW_ON_ERROR);
        $people = new PersonIdentityService(new PersonIdentityRepository($this->repository->connection()));
        $profile=(new ImportProfile($staging->connection()))->batch($import);
        $rows = [];
        foreach ($staging->rows($id,$after) as $row) {
            if ($row['estado'] === 'pendiente') $row = $this->inspectRow($staging,$people,$event,$id,$row,$mapping,$profile);
            $visible=json_decode($row['normalizados'] ?? '{}',true);
            unset($visible['_geo']);
            $rows[] = ['row'=>(int)$row['fila'],'data'=>$visible,
                'review'=>json_decode($row['revision'] ?? '{}',true),'decision'=>json_decode($row['decision'] ?? 'null',true)];
        }
        $summary = $staging->summary($id);
        if (!$summary['pendiente']) $staging->updateImport($id,['estado'=>'revisado']);
        return ['rows'=>$rows,'summary'=>$summary,'next_after'=>$rows ? end($rows)['row'] : $after,'total'=>(int)$import['total'],
            'fields'=>self::FIELDS,
            'can_fill'=>$this->organizationPermission('personas.editar',(int)$event['proceso']),
            'can_create'=>$this->organizationPermission('personas.crear',(int)$event['proceso'])];
    }

    private function inspectRow(PersonImportRepository $staging, PersonIdentityService $identity, array $event, string $id, array $row, array $mapping,ImportProfile $profile): array
    {
        $values = json_decode($row['datos'],true,512,JSON_THROW_ON_ERROR);
        $data = [];
        $state = 'decision';
        $decision = null;
        $fields = [];
        $code = '';
        try {
            foreach ($mapping as $name=>$column) $data[$name] = trim($values[$column] ?? '');
            $data=ImportProfile::clean($data);
            $code = Values::text($data['code'] ?? '',32,true);
            $review = ['kind'=>'insuficiente','message'=>'Se requiere un nombre con apellido o un código válido.','matches'=>[]];
            if ($code !== '' || !empty($data['curp']) || !empty($data['elector_key']) || (!empty($data['name']) && (!empty($data['last_name']) || !empty($data['last_name_2'])))) {
                $data=$profile->resolve($data);
                $address=$identity->addressFields($data);
                $identity->addressChanges($address);
                $fields = $identity->normalize($data,empty($data['name']));
                $fields+=$address;
                $fields['nombre_completo'] = trim(implode(' ',array_filter([$fields['nombre'] ?? '',$fields['paterno'] ?? '',$fields['materno'] ?? ''])));
                if (PersonEvidence::conflicts([$fields])) throw new \InvalidArgumentException('Las fechas de los documentos de identidad no concuerdan.');
                if ($code !== '') {
                    $match = $this->repository->one('SELECT COALESCE(f.uuid,p.uuid) uuid,COALESCE(f.codigo_persona,p.codigo_persona) codigo_persona FROM personas p LEFT JOIN personas f ON f.id=p.fusionada_en WHERE p.organizacion=? AND p.codigo_persona=?',[$event['organizacion'],$code]);
                    if (!$match) throw new \InvalidArgumentException('El código no corresponde a una Persona de la organización.');
                    $person = $this->context->person(Values::uuidText($match['uuid']),'eventos.asistencia',(int)$event['proceso'],false);
                    $data['code']=$match['codigo_persona'];
                    $linked = (new EventParticipants($this->repository))->find($event,(int)$person['id']);
                    $profiles=new PersonIdentityRepository($staging->connection());
                    $person=$profiles->person($match['uuid']);
                    $person+=$profiles->address((int)$person['id']) ?? [];
                    $differences = [];
                    $fields['codigo_persona']=$data['code'];
                    $quality=PersonEvidence::compare($person,$fields);
                    foreach (['nombre','paterno','materno','telefono','email','curp','clave_elector','f_nacimiento','seccion'] as $key) {
                        if (!empty($fields[$key]) && mb_strtolower($fields[$key]) !== mb_strtolower((string)$person[$key])) $differences[] = $key;
                    }
                    $reference = Values::uuidText($match['uuid']);
                    $review = ['level'=>$quality['level'],'kind'=>$linked ? 'vinculada' : ($differences ? 'ambigua' : 'existente'),'matches'=>[
                        [...$quality,'id'=>$reference,'code'=>$match['codigo_persona'],'name'=>trim(implode(' ',array_filter([$person['nombre'],$person['paterno'],$person['materno']])))]],
                        'differences'=>$differences];
                    $duplicate = $this->repository->one("SELECT fila FROM personas_importacion_filas WHERE importacion=? AND fila<?
                        AND codigo_evento=? ORDER BY fila LIMIT 1",[$id,$row['fila'],$code]);
                    if ($duplicate) $review = ['kind'=>'duplicada','message'=>'Código repetido en la fila '.(int)$duplicate['fila'].'.'];
                    if (($review['level'] ?? '')==='conflicto') $differences[]='identidad';
                    if (!$duplicate && !$differences && !$linked) $decision = ['action'=>'existing','person'=>$reference];
                    if ($duplicate) $decision = ['action'=>'skip'];
                    // Una asistencia comprobada puede actualizar un vínculo existente, previa confirmación del lote.
                    if (($review['level'] ?? '')==='conflicto') $review['differences']=$differences;
                    if (!$duplicate && !$differences && $linked) $decision = ['action'=>'existing','person'=>$reference];
                } else {
                    $inspection = $identity->inspect((int)$event['organizacion'],$fields);
                    $matches = [];
                    foreach ($inspection['matches'] as $match) {
                        try { $this->context->person($match['id'],'eventos.asistencia',(int)$event['proceso'],false); $matches[] = $match; }
                        catch (HttpError $error) { if (!in_array($error->statusCode,[403,404],true)) throw $error; }
                    }
                    $fileMatches = $staging->fileMatches($id,(int)$row['fila'],$fields,true);
                    $level=PersonEvidence::classify($inspection);
                    $review = ['level'=>$level,'blocked'=>$inspection['blocked'],'kind'=>$inspection['matches'] || $fileMatches ? 'ambigua' : 'nueva','matches'=>$matches,
                        'rows'=>array_map('intval',array_column($fileMatches,'fila'))];
                    if (empty($data['name']) && !$matches) {
                        $review=['kind'=>'insuficiente','message'=>'El identificador no corresponde a una ficha disponible.'];
                    }
                    if ($level==='confirmada' && count($matches)===1 && !$fileMatches) {
                        $decision=['action'=>'existing','person'=>$matches[0]['id']];
                        $review['kind']='existente';
                    }
                    if ($fileMatches) {
                        $review['message'] = 'Coincidencia con otra fila. Usa un código para diferenciar homónimos.';
                        foreach ($fileMatches as $match) {
                            $earlier = $staging->rows($id,(int)$match['fila']-1,1)[0];
                            $sameContact = (!empty($fields['telefono']) && $fields['telefono'] === $earlier['telefono'])
                                || (!empty($fields['email']) && strcasecmp($fields['email'],$earlier['email'] ?? '') === 0);
                            $prior=json_decode($earlier['normalizados'] ?? '{}',true);
                            $conflicts=PersonEvidence::conflicts([$fields,$identity->normalize($prior ?? [],true)]);
                            if ($conflicts) {
                                $review['level']='conflicto';
                                $review['differences']=$conflicts;
                                continue;
                            }
                            if ($sameContact && PersonEvidence::canonical($fields['nombre_completo'])===PersonEvidence::canonical($earlier['nombre_completo'] ?? '')
                                && PersonEvidence::compare($fields,$identity->normalize($prior ?? [],true))['level']==='confirmada') {
                                $review = ['kind'=>'duplicada','message'=>'Nombre y contacto repetidos en la fila '.(int)$match['fila'].'.'];
                                $decision = ['action'=>'skip'];
                                break;
                            }
                        }
                    }
                }
            }
        } catch (\InvalidArgumentException|HttpError $error) {
            $review = ['kind'=>'invalida','message'=>$error->getMessage()];
        }
        if (in_array($review['kind'],['invalida','insuficiente'],true)) $state = 'invalido';
        elseif ($decision) $state = 'listo';
        $review['geography']=$data['_geo']['reason'] ?? null;
        $update = ['datos'=>'[]','normalizados'=>Values::json($data),'revision'=>Values::json($review),'estado'=>$state,
            'decision'=>$decision ? Values::json($decision) : null,'nombre_completo'=>$fields['nombre_completo'] ?? null,
            'curp'=>$fields['curp'] ?? null,'clave_elector'=>$fields['clave_elector'] ?? null,
            'telefono'=>$fields['telefono'] ?? null,'email'=>$fields['email'] ?? null,'codigo_evento'=>$code ?: null];
        $staging->updateRow($id,(int)$row['fila'],$update);
        return [...$row,...$update];
    }

    private function decide(PersonImportRepository $staging, array $event, array $import, array $data): array
    {
        if (!in_array($import['estado'],['revision','revisado'],true)) throw new HttpError('El lote ya fue confirmado.',409);
        $references = Catalog::list($data['rows'] ?? [],100);
        $updates = [];
        foreach ($references as $choice) {
            if (!is_array($choice)) throw new \InvalidArgumentException('Decisión inválida.');
            $number = Values::integer($choice['row'] ?? null,1,PersonImportService::MAX_ROWS);
            $row = $staging->rows($import['id'],$number-1,1)[0] ?? [];
            if ((int)($row['fila'] ?? 0) !== $number || !in_array($row['estado'],['decision','listo'],true)) throw new HttpError('Fila no disponible.',404);
            $review = json_decode($row['revision'],true,512,JSON_THROW_ON_ERROR);
            $action = Catalog::choice($choice['action'] ?? null,['existing','new','skip','pending','fill']);
            $decision = ['action'=>$action];
            if ($action==='new') $decision['reviewed']=array_column($review['matches'] ?? [],'id');
            if ($action === 'new' && (!in_array($review['kind'],['nueva','ambigua'],true) || !empty($review['blocked']) || !$this->organizationPermission('personas.crear',(int)$event['proceso']))) {
                throw new HttpError('Se requiere una fila nueva y permiso de alta con alcance de organización.',403);
            }
            if (in_array($action,['existing','fill'],true)) {
                if ($action==='fill' && (($review['level'] ?? null)!=='confirmada' || !$this->organizationPermission('personas.editar',(int)$event['proceso']))) {
                    throw new HttpError('Completar requiere identidad confirmada y permiso de edición.',403);
                }
                $person = $choice['person'] ?? '';
                if (!in_array($person,array_column($review['matches'] ?? [],'id'),true)) throw new HttpError('Persona no disponible para esa fila.',404);
                $decision['person'] = $person;
            }
            $updates[$number] = $action === 'pending' ? null : Values::json($decision);
        }
        $this->repository->transaction(function () use ($staging,$import,$updates) {
            foreach ($updates as $number=>$decision) $staging->updateRow($import['id'],$number,['decision'=>$decision,'estado'=>$decision === null ? 'decision' : 'listo']);
        });
        return ['summary'=>$staging->summary($import['id'])];
    }

    private function confirm(PersonImportRepository $staging, array $event, array $import, array $data): array
    {
        if (in_array($import['estado'],['confirmado','terminado'],true)) return $this->status($staging,$event,$import);
        if ($import['estado'] !== 'revisado') throw new HttpError('Completa la revisión de filas.',409);
        $state = Catalog::choice($data['state'] ?? 'invitado',['invitado','asistio']);
        $finalize = (bool)Values::integer($data['finalize'] ?? 0,0,1);
        if ($finalize && ($state !== 'asistio' || !EventService::canFinalizeImport($event))) throw new HttpError('Este lote no puede finalizar el evento.',422);
        if ($finalize) $this->context->record('eventos',(int)$event['id'],'eventos.editar');
        return $this->repository->transaction(function () use ($staging,$event,$import,$state,$finalize) {
            $id = $import['id'];
            $now = OperationalTime::instant();
            $instant = OperationalTime::now($now);
            $expiry = OperationalTime::now($now->modify('+7 days'));
            $job = $this->enqueue($event,$id,'inicio',$now);
            $staging->updateImport($id,['estado'=>'confirmado','configuracion_evento'=>Values::json(['state'=>$state,'finalize'=>$finalize]),
                'trabajo_evento'=>$job,'expira_en'=>OperationalTime::local($expiry),'expira_utc'=>$expiry]);
            $this->context->history('eventos',$event,'importacion_encolada','Lote '.$id,null,['lote'=>$id,'filas'=>(int)$import['total']],$instant);
            return $this->status($staging,$event,[...$import,'estado'=>'confirmado','trabajo_evento'=>$job,'expira_utc'=>$expiry]);
        });
    }

    private function enqueue(array $event, string $id, string $step, ?\DateTimeImmutable $now=null): string
    {
        return (new QueueService($this->repository))->enqueue('eventos_importacion',['batch'=>$id,'event'=>(int)$event['id']],
            (int)$event['organizacion'],(int)$event['proceso'],$this->context->actor(),$id.':'.$step,createdAt:$now);
    }

    private function resume(PersonImportRepository $staging, array $event, array $import): array
    {
        return $this->repository->transaction(function () use ($staging,$event,$import) {
            $job = $this->repository->one('SELECT estado FROM trabajos WHERE id=? FOR UPDATE',[$import['trabajo_evento']]);
            if ($import['estado'] === 'confirmado' && in_array($job['estado'] ?? '',['fallido','cancelado'],true)) {
                $now = OperationalTime::instant();
                $next = $this->enqueue($event,$import['id'],'reanudacion:'.$import['trabajo_evento'],$now);
                $staging->updateImport($import['id'],['trabajo_evento'=>$next]);
                $import['trabajo_evento'] = $next;
                $this->context->history('eventos',$event,'importacion_reanudada','Lote '.$import['id'],instant:OperationalTime::now($now));
            }
            return $this->status($staging,$event,$import);
        });
    }

    public function tick(int $record, string $id, string $job): void
    {
        $staging = new PersonImportRepository($this->repository->connection());
        $staging->acquire($id);
        try {
            $import = $staging->get($id,$record);
            if ($import['estado'] !== 'confirmado' || $import['trabajo_evento'] !== $job) return;
            $event = $this->targets($record);
            $options = json_decode($import['configuracion_evento'],true,512,JSON_THROW_ON_ERROR);
            $rows = $this->repository->rows("SELECT * FROM personas_importacion_filas WHERE importacion=?
                AND estado IN ('listo','decision','invalido') ORDER BY fila LIMIT 100",[$id]);
            foreach ($rows as $row) $this->applyRow($staging,$event,$id,$row,$options['state']);
            $this->repository->transaction(function () use ($staging,$event,$import,$id,$job,$options,$rows) {
                if (count($rows) === 100) {
                    $staging->updateImport($id,['trabajo_evento'=>$this->enqueue($event,$id,$job)]);
                    return;
                }
                $this->finish($staging,$event,$import,$options);
            });
        } finally {
            $staging->release($id);
        }
    }

    private function applyRow(PersonImportRepository $staging, array $event, string $id, array $row, string $state): void
    {
        $number = (int)$row['fila'];
        $review = json_decode($row['revision'],true,512,JSON_THROW_ON_ERROR);
        $decision = json_decode($row['decision'] ?? 'null',true);
        try {
            $this->repository->transaction(function () use ($staging,$event,$id,$row,$number,$review,$decision,$state) {
                $result = ['kind'=>$review['kind'],'level'=>$review['level'] ?? 'insuficiente'];
                $status = 'omitido';
                $participants = new EventParticipants($this->repository);
                $current = $this->targets((int)$event['id'],true);
                if ($row['estado'] === 'invalido') {
                    $status = 'rechazado';
                    $result['message'] = $review['message'];
                } elseif ($decision === null) {
                    $status = 'rechazado';
                    $result['kind'] = 'pendiente_revision';
                    $result['message'] = 'Falta una decisión explícita.';
                } elseif ($decision['action'] !== 'skip') {
                    if ($decision['action'] === 'new') {
                        if (!$this->organizationPermission('personas.crear',(int)$event['proceso'])) throw new HttpError('Se retiró el permiso de alta de Personas.',422);
                        $identityRepository = new PersonIdentityRepository($this->repository->connection());
                        $identityRepository->policy((int)$event['organizacion'],true);
                        $identity = new PersonIdentityService($identityRepository);
                        $source = json_decode($row['normalizados'],true,512,JSON_THROW_ON_ERROR);
                        $source=(new ImportGeography($this->repository))->apply($source,$id);
                        $again=$identity->inspect((int)$event['organizacion'],$identity->normalize($source));
                        if ($again['blocked'] || array_diff(array_column($again['matches'],'id'),$decision['reviewed'] ?? [])) {
                            throw new HttpError('Apareció una coincidencia desde la revisión. Revisa la identidad.',422);
                        }
                        $data = [...$source,'confirm_duplicate'=>true];
                        $created = $identity->create([...$data,'organization'=>Values::uuidText($staging->organizationUuid((int)$event['organizacion']))]);
                        if (!$created['created']) throw new HttpError('Apareció una coincidencia desde la revisión. Revisa la identidad.',422);
                        $person = ['id'=>$created['record']];
                    } else {
                        $person = $this->context->person($decision['person'],'eventos.asistencia',(int)$event['proceso'],false);
                        $normalized = json_decode($row['normalizados'],true);
                        if ($decision['action']==='fill') $normalized=(new ImportGeography($this->repository))->apply($normalized,$id);
                        if ($decision['action']==='fill') {
                            if (!$this->organizationPermission('personas.editar',(int)$event['proceso'])) throw new HttpError('Permiso de edición retirado.',422);
                            $repo=new PersonIdentityRepository($staging->connection());
                            $identity=new PersonIdentityService($repo);
                            $repo->policy((int)$event['organizacion'],true);
                            $locked=$repo->person(Values::binary($decision['person']),true);
                            $fields=$identity->normalize($normalized,true);
                            $fields['codigo_persona']=$normalized['code'] ?? '';
                            if (PersonEvidence::compare($fields,$locked)['level']!=='confirmada') throw new HttpError('Revisa la identidad actual.',422);
                            $result['filled']=$identity->enrich($decision['person'],[...$normalized,'batch_id'=>$id]);
                        }
                        if (!empty($normalized['code']) && !$this->repository->one('SELECT id FROM personas WHERE organizacion=? AND codigo_persona=? AND COALESCE(fusionada_en,id)=?',[$current['organizacion'],$normalized['code'],$person['id']])) {
                            throw new HttpError('El código de Persona cambió desde la revisión.',422);
                        }
                    }
                    $existing = $participants->find($current,(int)$person['id']);
                    if ($existing) {
                        $status = 'omitido';
                        $result['kind'] = 'vinculada';
                        if ($state === 'asistio' && $existing['estado'] === 'asistio') $result['confirmed'] = true;
                        if ($state === 'asistio' && in_array($existing['estado'],['invitado','confirmado'],true)) {
                            $participants->change($current,$existing,$state);
                            $status = 'completado';
                        } elseif ($state === 'asistio' && in_array($existing['estado'],['cancelo','no_asistio'],true)) {
                            throw new HttpError('La participación requiere una corrección individual.',422);
                        }
                    } else {
                        if (!$participants->link($current,$person,$state)) throw new HttpError('No se pudo vincular a la persona.',422);
                        $status = $decision['action'] === 'new' ? 'nuevo' : 'vinculado';
                    }
                }
                if (in_array($status,['nuevo','vinculado','completado'],true)) {
                    $participants->imported($current,(int)$person['id'],$state);
                    $result['attendance']=$state==='asistio';
                }
                $staging->updateRow($id,$number,['estado'=>$status,'resultado'=>Values::json($result)]);
            });
        } catch (\InvalidArgumentException|HttpError $error) {
            if ($error instanceof HttpError && !in_array($error->statusCode,[404,422],true)) throw $error;
            $staging->updateRow($id,$number,['estado'=>'rechazado','resultado'=>Values::json(['kind'=>'error','message'=>$error->getMessage()])]);
        }
    }

    private function finish(PersonImportRepository $staging, array $event, array $import, array $options): void
    {
        $event = $this->targets((int)$event['id'],true);
        $id = $import['id'];
        $summary = $this->results($staging,$import,[])['summary'];
        $closure = 'no_solicitada';
        $reviewed = !$summary['rejected'] && !$summary['unresolved'] && !$summary['skipped_review'] && $summary['attested'] > 0;
        if ($options['state'] === 'asistio' && $reviewed && $event['estado'] === 'finalizado') (new EventMap($this->repository))->publish($event);
        if ($options['finalize']) {
            $closure = 'requiere_revision';
            if ($reviewed && EventService::canFinalizeImport($event) && (new EventService($this->repository))->canRecord($event,'eventos.editar')) {
                (new EventService($this->repository))->update($event['uuid'],['state'=>'finalizado']);
                $closure = 'finalizado';
            }
        }
        $staging->updateImport($id,['estado'=>'terminado','resultado_evento'=>Values::json(['closure'=>$closure])]);
        $this->repository->execute("UPDATE personas_importacion_filas SET datos='[]',normalizados=NULL,telefono=NULL,email=NULL,
            nombre_completo=NULL,curp=NULL,clave_elector=NULL,codigo_evento=NULL,decision=NULL,revision=NULL WHERE importacion=?",[$id]);
        $this->context->history('eventos',$event,'importacion_terminada','Lote '.$id,null,['lote'=>$id,'cierre'=>$closure,...$summary]);
    }

    private function status(PersonImportRepository $staging, array $event, array $import): array
    {
        $job = empty($import['trabajo_evento']) ? null : $this->repository->one('SELECT estado FROM trabajos WHERE id=?',[$import['trabajo_evento']]);
        return ['id'=>$import['id'],'state'=>$import['estado'],'headers'=>json_decode($import['encabezados'],true),
            'templates'=>(new ImportProfile($staging->connection()))->templates((int)$event['organizacion']),'fields'=>self::FIELDS,
            'total'=>(int)$import['total'],'summary'=>$staging->summary($import['id']),'job'=>$job['estado'] ?? null,'job_id'=>$import['trabajo_evento'],
            'created_at_utc'=>OperationalTime::iso($import['registro_utc']),'expires_at_utc'=>OperationalTime::iso($import['expira_utc']),
            'can_finalize'=>EventService::canFinalizeImport($event) && (new EventService($this->repository))->canRecord($event,'eventos.editar'),
            'outcome'=>json_decode($import['resultado_evento'] ?? 'null',true)];
    }

    public function incidentReport(string $reference,string $id): iterable
    {
        Values::binary($id);
        $event = $this->context->record('eventos',$reference,'eventos.ver');
        $staging = new PersonImportRepository($this->repository->connection());
        $import = $staging->get($id,(int)$event['id']);
        if ($import['estado'] !== 'terminado') throw new HttpError('El informe estará disponible cuando termine el lote.',409);
        yield ['Fila','Estado','Incidencia'];
        $after = 0;
        do {
            $rows = $this->repository->rows("SELECT fila,estado,resultado FROM personas_importacion_filas WHERE importacion=? AND fila>?
                AND estado IN ('rechazado','omitido','error') ORDER BY fila LIMIT 250",[$id,$after]);
            foreach ($rows as $row) {
                $after = (int)$row['fila'];
                $result = json_decode($row['resultado'] ?? '{}',true);
                yield [$after,$row['estado'],$result['message'] ?? $result['kind'] ?? ''];
            }
        } while (count($rows) === 250);
    }

    private function results(PersonImportRepository $staging, array $import, array $data): array
    {
        $id = $import['id'];
        $states = $staging->summary($id);
        $groups = $this->repository->rows("SELECT JSON_UNQUOTE(JSON_EXTRACT(resultado,'$.kind')) kind,COUNT(*) total
            FROM personas_importacion_filas WHERE importacion=? AND resultado IS NOT NULL GROUP BY kind",[$id]);
        $byKind = array_map('intval',array_column($groups,'total','kind'));
        $summary = ['read'=>(int)$import['total'],'valid'=>(int)$import['total']-$states['invalido']-($byKind['invalida'] ?? 0)-($byKind['insuficiente'] ?? 0),
            'existing'=>$states['vinculado']+($byKind['vinculada'] ?? 0),'created'=>$states['nuevo'],'linked'=>$states['vinculado']+$states['nuevo'],
            'updated'=>$states['completado'],'already_linked'=>($byKind['vinculada'] ?? 0),'duplicates'=>($byKind['duplicada'] ?? 0),
            'unresolved'=>$byKind['pendiente_revision'] ?? 0,'rejected'=>$states['rechazado']+$states['error']];
        $summary['skipped_review'] = (int)$this->repository->one("SELECT COUNT(*) total FROM personas_importacion_filas
            WHERE importacion=? AND estado='omitido' AND JSON_UNQUOTE(JSON_EXTRACT(resultado,'$.kind')) IN ('ambigua','nueva')",[$id])['total'];
        $summary['existing'] += (int)$this->repository->one("SELECT COUNT(*) total FROM personas_importacion_filas
            WHERE importacion=? AND estado='omitido' AND JSON_UNQUOTE(JSON_EXTRACT(resultado,'$.kind'))='existente'",[$id])['total'];
        $summary['attested'] = (int)$this->repository->one("SELECT COUNT(*) total FROM personas_importacion_filas
            WHERE importacion=? AND (estado IN ('nuevo','vinculado','completado') OR
            (estado='omitido' AND JSON_UNQUOTE(JSON_EXTRACT(resultado,'$.confirmed'))='true'))",[$id])['total'];
        $after = Values::integer($data['after'] ?? 0,0,PersonImportService::MAX_ROWS);
        $counts=$this->repository->one("SELECT SUM(JSON_UNQUOTE(JSON_EXTRACT(resultado,'$.attendance'))='true') attended,
            SUM(JSON_UNQUOTE(JSON_EXTRACT(resultado,'$.filled'))='true') filled,
            SUM(JSON_UNQUOTE(JSON_EXTRACT(resultado,'$.level'))='conflicto') conflicts
            FROM personas_importacion_filas WHERE importacion=?",[$id]);
        $summary+=array_map('intval',$counts);
        $rows = array_map(static fn($row)=>['row'=>(int)$row['fila'],'state'=>$row['estado'],...json_decode($row['resultado'] ?? '{}',true)],$staging->rows($id,$after));
        return ['summary'=>$summary,'rows'=>$rows,'next_after'=>$rows ? end($rows)['row'] : $after,'outcome'=>json_decode($import['resultado_evento'] ?? 'null',true)];
    }
}
