<?php

declare(strict_types=1);

namespace App\Services;

use App\Auth\Authorization;
use App\Core\{Auth,HttpError};
use App\Repositories\{CommonRepository,PermissionRepository,PersonIdentityRepository,ScopeRepository};
use App\Services\Common\Values;
use App\Services\Operations\OperationalTime;

final class PersonMerge
{
    private const LINKS=[
        'canales_contacto'=>['persona'],'consentimientos'=>['persona'],'encuestas'=>['persona'],
        'encuestas_aplicaciones'=>['persona_encuestada'],'eventos'=>['persona','responsable'],
        'finanzas_anticipos'=>['beneficiario','responsable'],'finanzas_aportaciones'=>['donante'],
        'finanzas_gastos'=>['beneficiario'],'finanzas_reembolsos'=>['beneficiario'],
        'incidencias'=>['persona','responsable'],'interacciones'=>['persona'],'inventario_movimientos'=>['responsable'],
        'metas'=>['persona','responsable'],'notificaciones_envios'=>['persona'],'peticiones'=>['persona','responsable'],
        'tareas'=>['persona'],'tareas_asignaciones'=>['persona'],'tareas_subtareas'=>['persona'],
        'transporte'=>['persona','coordinador','proveedor'],'personas_domicilios'=>['persona'],
        'estructura'=>['persona'],'estructura_integrantes_procesos'=>['persona'],
    ];

    public function __construct(private CommonRepository $db) {}

    private function authorize(int $organization,?int $process): void
    {
        Authorization::assertOrganization($organization);
        $permissions=new PermissionRepository($this->db->connection());
        foreach (['personas.ver','personas.editar','personas.fusionar'] as $permission) {
            $rights=$permissions->require(Auth::id(),$permission,$process);
            if (!$rights['super'] && !in_array('organizacion',$rights['scopes'][$permission],true)) {
                throw new HttpError('Se requiere alcance de organización para consolidar las relaciones.',403);
            }
        }
    }

    public function run(array $input): array
    {
        $action=$input['action'] ?? 'compare';
        $repo=new PersonIdentityRepository($this->db->connection());
        if (in_array($action,['candidates','history'],true)) {
            $org=(new PersonIdentityService($repo))->organization($input['organization'] ?? null);
            $this->authorize($org,Auth::processId());
            if ($action==='history') return $this->history($org);
            return $this->candidates($org,$input);
        }
        if (!is_array($input['ids'] ?? null)) throw new \InvalidArgumentException('Selecciona dos o más personas.');
        $ids=array_values(array_unique($input['ids']));
        if (count($ids)<2 || count($ids)>20) throw new \InvalidArgumentException('Selecciona de dos a veinte personas.');
        $org=(int)$repo->person(Values::binary($ids[0]))['organizacion'];
        $this->authorize($org,Auth::processId());
        return $this->db->transaction(function () use ($repo,$org,$action,$input,$ids) {
            $repo->policy($org,true);
            $marks=implode(',',array_fill(0,count($ids),'?'));
            $rows=$this->db->rows("SELECT * FROM personas WHERE organizacion=? AND fusionada_en IS NULL
                AND uuid IN ($marks) ORDER BY id FOR UPDATE",[$org,...array_map(Values::binary(...),$ids)]);
            if (count($rows)!==count($ids)) throw new HttpError('Una ficha fue consolidada o no está disponible.',409);
            $people=[];
            foreach ($rows as $row) {
                $uuid=Values::uuidText($row['uuid']);
                $people[$uuid]=$row;
            }
            $numbers=array_map('intval',array_column($rows,'id'));
            if ($action==='dismiss' && count($ids)===2) {
                $this->db->execute('INSERT IGNORE INTO personas_descartes VALUES (?,?,?,?)',[...$numbers,Auth::id(),OperationalTime::now()]);
                return ['dismissed'=>true];
            }
            $main=$input['main'] ?? $ids[0];
            $target=$people[$main] ?? throw new \InvalidArgumentException('Selecciona la ficha principal.');
            $primary=(int)$target['id'];
            $sources=implode(',',array_diff($numbers,[$primary]));
            $all=implode(',',$numbers);
            $processes=$this->db->rows("SELECT * FROM personas_procesos WHERE persona IN ($all) ORDER BY id FOR UPDATE");
            $elections=array_column($processes,'proceso');
            $elections=[...$elections,...array_column($this->db->rows("SELECT proceso FROM estructura_integrantes_procesos WHERE persona IN ($all)
                UNION SELECT proceso FROM estructura WHERE persona IN ($all) AND proceso IS NOT NULL
                UNION SELECT e.proceso FROM eventos_participantes a JOIN eventos e ON e.id=a.evento WHERE a.persona_directa IN ($all)"),'proceso')];
            foreach (['interacciones','eventos','metas','peticiones','incidencias','encuestas','tareas','transporte'] as $table) {
                $where=implode(' OR ',array_map(static fn($column)=>"$column IN ($all)",self::LINKS[$table]));
                $links=$this->db->rows("SELECT DISTINCT proceso,organizacion FROM $table WHERE $where");
                foreach ($links as $link) {
                    if ((int)$link['organizacion']!==$org) throw new HttpError('Existe una relación fuera de la organización.',409);
                    if ($link['proceso']!==null) $elections[]=$link['proceso'];
                }
            }
            foreach (array_unique($elections) as $election) {
                $this->authorize($org,(int)$election);
                if (!Auth::isSuperAdmin()) {
                    $context=(new \App\Repositories\ElectoralContextRepository($this->db->connection()));
                    $uuid=$this->db->one('SELECT uuid FROM procesos_electorales WHERE organizacion=? AND id=?',[$org,$election])['uuid']
                        ?? throw new HttpError('Una relación pertenece a otra organización.',409);
                    $context->authorized($uuid,$org,false);
                }
            }

            $conflicts=PersonEvidence::conflicts($rows);
            $before=$options=$counts=[];
            $prior=$this->db->rows("SELECT id,persona FROM usuarios WHERE persona IN ($all) FOR UPDATE");
            $photos=new PersonPhotoService($this->db);
            $fields=PersonIdentityService::FIELDS;
            foreach ($people as $uuid=>$row) {
                $address=$repo->address((int)$row['id'],true);
                $data=['code'=>$row['codigo_persona'],'photo'=>$photos->reference((int)$row['id'])];
                foreach ($fields as $key=>[$column]) $data[$key]=$row[$column];

                if ($address) {
                    $data['address']=trim(implode(' · ',array_filter([$address['calle'],$address['numero_exterior'],$address['numero_interior'],
                        $address['codigo_postal'],$address['referencias'],!empty($address['estado']) ? 'Estado '.$address['estado'] : null,
                        !empty($address['municipio']) ? 'Municipio '.$address['municipio'] : null,
                        !empty($address['colonia']) ? 'Colonia '.$address['colonia'] : null,
                        !empty($address['localidad']) ? 'Localidad '.$address['localidad'] : null]))) ?: 'Domicilio '.$address['id'];
                }
                $before[$uuid]=$data;
                foreach ($data as $key=>$value) {
                    if ($key!=='code' && $value!==null && $value!=='') $options[$key][$uuid]=$value;
                }
            }
            foreach (['personas_domicilios','canales_contacto','consentimientos','interacciones','peticiones','incidencias',
                'encuestas_aplicaciones','tareas_asignaciones','estructura','usuarios','transporte','personas_procesos'] as $table) {
                $column=$table==='encuestas_aplicaciones' ? 'persona_encuestada' : 'persona';
                $counts[$table]=(int)$this->db->one("SELECT COUNT(*) n FROM $table WHERE $column IN ($all)")['n'];
            }
            $entries=$this->db->rows("SELECT a.* FROM eventos_participantes a LEFT JOIN personas_procesos pp ON pp.id=a.persona_proceso
                WHERE a.persona_directa IN ($all) OR pp.persona IN ($all) ORDER BY a.evento,a.id FOR UPDATE");
            $counts['eventos']=count(array_unique(array_column($entries,'evento')));
            $counts['fotografias']=(int)$this->db->one("SELECT COUNT(*) n FROM archivos WHERE entidad='personas_fotografias' AND entidad_id IN ($all) AND organizacion=?",[$org])['n'];
            $blocks=$this->obstacles($primary,$all,$counts,$processes);
            $choices=$input['choices'] ?? [];
            if (!is_array($choices) || array_diff_key($choices,$options)) throw new \InvalidArgumentException('Selecciones inválidas.');
            $output=$required=[];
            foreach ($options as $key=>$values) {
                $different=count(array_unique(array_map(PersonEvidence::canonical(...),$values)))>1;
                if ($different) $required[]=$key;
                $source=$choices[$key] ?? null;
                if ($source && (!is_string($source) || !isset($values[$source]))) throw new \InvalidArgumentException('Valor de origen no disponible.');
                $output[$key]=$source ? $values[$source] : ($values[$main] ?? reset($values));
            }
            $snapshot=hash('sha256',serialize([$rows,$before,$entries,$processes,$counts,$blocks,$main]));
            $preview=['records'=>$before,'options'=>$options,'required'=>$required,'conflicts'=>$conflicts,'counts'=>$counts,
                'blocks'=>$blocks,'result'=>$output,'main'=>$main,'snapshot'=>$snapshot];
            if ($action==='compare') return $preview;
            if ($action!=='merge' || ($input['confirm'] ?? false)!==true || $blocks || ($input['snapshot'] ?? '')!==$snapshot) {
                throw new HttpError('Revisa de nuevo las fichas y resuelve los impedimentos antes de confirmar.',409);
            }
            $reason=Values::text($input['reason'] ?? '',500,!$conflicts);
            if ($conflicts && ($input['same'] ?? false)!==true) throw new HttpError('Confirma expresamente que es la misma persona.',422);
            foreach ($required as $key) if (empty($choices[$key])) throw new HttpError('Elige cada valor contradictorio.',422);
            $corrections=$input['corrections'] ?? [];
            if (!is_array($corrections) || array_diff_key($corrections,$fields)) throw new \InvalidArgumentException('Corrección inválida.');
            $output=[...$output,...$corrections];
            $photo=null;
            if (isset($output['photo'])) {
                $photo=$this->db->one("SELECT id FROM archivos WHERE uuid=? AND organizacion=? AND entidad_id IN ($all)
                    AND entidad='personas_fotografias' AND estado='activo' FOR UPDATE",[Values::binary($output['photo']),$org])['id']
                    ?? throw new HttpError('La fotografía ya no está disponible.',409);
            }
            $normalized=(new PersonIdentityService($repo))->normalize(array_intersect_key(array_diff_key($output,['section'=>1]),$fields));
            if (isset($output['section'])) (new GeographyService($this->db))->assertSection((int)$output['section']);
            $normalized['seccion']=$output['section'] ?? null;
            if ($normalized['nombre']===null) throw new HttpError('Se requiere el nombre de la persona.',422);
            $normalized['fotografia']=$photo;
            if (PersonEvidence::conflicts([$normalized])) throw new HttpError('Corrige las fechas de los identificadores seleccionados.',422);
            foreach (['curp','clave_elector','f_nacimiento'] as $identifier) {
                if (!empty($normalized[$identifier]) && !PersonEvidence::valid($identifier,$normalized[$identifier])) {
                    throw new HttpError('Corrige el formato de '.$identifier.' antes de consolidar.',422);
                }
            }
            $this->db->execute("UPDATE personas SET fusionada_en=?,activo=0,fotografia=NULL WHERE id IN ($sources)",[$primary]);
            $this->db->execute("UPDATE personas SET fusionada_en=? WHERE fusionada_en IN ($sources)",[$primary]);
            $inspection=(new PersonIdentityService($repo))->inspect($org,$normalized,false,$primary);
            if ($inspection['blocked']) throw new HttpError('Existe otra ficha con el identificador elegido.',409);
            $this->retainContacts($primary,$all,$normalized);
            $repo->update($primary,$normalized);
            $preferredAddress=$choices['address'] ?? (isset($options['address'][$main]) ? $main : array_key_first($options['address'] ?? []));
            $changes=$this->move($org,$primary,$sources,$all,$entries,$processes,(int)($people[$preferredAddress]['id'] ?? $primary));
            $log=$this->db->insert("INSERT INTO personas_fusiones
                (organizacion,proceso,principal,usuario,fecha_utc,origen,motivo,anteriores,resultado,relaciones,diferencias)
                VALUES (?,?,?,?,?,'manual',?,?,?,?,?)",[$org,Auth::processId(),$primary,Auth::id(),OperationalTime::now(),$reason,
                Values::json($before),Values::json(['id'=>$main,...$output]),Values::json($changes),Values::json($conflicts)]);
            return ['main'=>$main,'history'=>$log];
        });
    }

    private function obstacles(int $primary,string $all,array $counts,array $processes): array
    {
        $blocks=[];
        if ($counts['usuarios'] && !$this->db->one("SELECT id FROM usuarios WHERE persona IN ($all) AND persona=".(int)$primary)) {
            $blocks[]='Selecciona como principal la ficha con cuenta para preservar su acceso.';
        }
        if ($counts['usuarios']>1) $blocks[]='Cuentas distintas. Resuelve la vinculación en Usuarios.';
        if ($this->db->one("SELECT proceso FROM estructura_integrantes_procesos WHERE persona IN ($all) AND activo=1 GROUP BY proceso HAVING COUNT(*)>1")) {
            $blocks[]='Revisa las incorporaciones activas de Estructura en la misma elección.';
        }
        if ($counts['estructura']>1) $blocks[]='Revisa las posiciones y superiores en Estructura antes de fusionar.';
        if ($this->db->one("SELECT tarea FROM tareas_asignaciones WHERE persona IN ($all) GROUP BY tarea HAVING COUNT(*)>1")) {
            $blocks[]='Resuelve la doble asignación desde Tareas.';
        }
        $byProcess=[];
        foreach ($processes as $row) {
            $process=$row['proceso'];
            if (isset($byProcess[$process])) {
                $previous=$byProcess[$process];
                foreach (array_diff(array_keys($row),['id','persona','proceso','f_registro','f_actualizacion','registro_utc','actualizacion_utc']) as $key) {
                    if (($row[$key] ?? null)!==($previous[$key] ?? null)) $blocks[]='Concilia los datos de participación en la elección '.$process.'.';
                }
                $references=implode(',',[(int)$row['id'],(int)$previous['id']]);
                foreach (['transporte','personas_responsables'] as $table) {
                    if ($this->db->one("SELECT 1 FROM $table WHERE persona_proceso IN ($references) GROUP BY 1 HAVING COUNT(DISTINCT persona_proceso)>1")) {
                        $blocks[]='Resuelve asignaciones incompatibles de '.$table.' en la elección '.$process.'.';
                    }
                }
                if ($this->db->one("SELECT campana FROM campanas_destinatarios WHERE persona_proceso IN ($references) GROUP BY campana HAVING COUNT(*)>1")) $blocks[]='Revisa destinatarios de campaña repetidos.';
            }
            $byProcess[$process]=$row;
        }
        foreach (['peticiones','incidencias','encuestas','tareas_asignaciones','tareas_subtareas'] as $table) {
            if ($this->db->one("SELECT 1 FROM $table t JOIN aprobaciones a ON a.id=t.aprobacion WHERE t.persona IN ($all) AND a.estado='pendiente' LIMIT 1")) {
                $blocks[]='Resuelve la autorización pendiente en '.$table.'.';
            }
        }
        return array_values(array_unique($blocks));
    }

    private function retainContacts(int $primary,string $all,array $output): void
    {
        foreach (['telefono'=>'TELEFONO','telefono_alternativo'=>'TELEFONO','email'=>'EMAIL'] as $column=>$type) {
            $selected=$type==='EMAIL' ? [$output['email']] : [$output['telefono'],$output['telefono_alternativo']];
            $where=implode(' AND ',array_fill(0,count($selected),'NOT (p.'.$column.' <=> ?)'));
            $this->db->execute("INSERT INTO canales_contacto(persona,tipo,valor,principal,verificado,permite_contacto)
                SELECT DISTINCT ?,t.id,p.$column,0,0,0 FROM personas p JOIN canales_contacto_tipos t ON t.codigo=?
                WHERE p.id IN ($all) AND NULLIF(p.$column,'') IS NOT NULL AND $where
                AND NOT EXISTS (SELECT 1 FROM canales_contacto c WHERE c.persona IN ($all) AND c.tipo=t.id AND c.valor=p.$column)",
                [$primary,$type,...$selected]);
        }
    }

    private function move(int $org,int $primary,string $sources,string $all,array $entries,array $processes,int $addressOwner): array
    {
        $changes=[];
        $preferred=$this->db->one("SELECT id FROM personas_domicilios WHERE persona=? ORDER BY principal DESC,id LIMIT 1 FOR UPDATE",[$addressOwner]);
        if ($preferred) $this->db->execute("UPDATE personas_domicilios SET principal=(id=?) WHERE persona IN ($all)",[$preferred['id']]);
        $this->db->execute("UPDATE canales_contacto SET principal=0 WHERE persona IN ($sources)");
        $this->db->execute("DELETE c FROM canales_contacto c JOIN canales_contacto b ON b.id<c.id AND b.persona IN ($all)
            AND b.tipo=c.tipo AND b.valor=c.valor AND b.verificado=c.verificado AND b.permite_contacto=c.permite_contacto
            AND b.f_consentimiento <=> c.f_consentimiento AND b.principal=c.principal WHERE c.persona IN ($all)");
        foreach (self::LINKS as $table=>$columns) foreach ($columns as $column) {
            $count=$this->db->execute("UPDATE $table SET $column=? WHERE $column IN ($sources)",[$primary]);
            if ($count) $changes[$table.'.'.$column]=$count;
        }
        foreach (['eventos_responsables'=>['evento'],'operaciones_personas'=>['entidad','registro']] as $table=>$keys) {
            $columns=implode(',',$keys);
            $this->db->execute("INSERT IGNORE INTO $table ($columns,persona) SELECT DISTINCT $columns,? FROM $table WHERE persona IN ($sources)",[$primary]);
            $changes[$table]=$this->db->execute("DELETE FROM $table WHERE persona IN ($sources)");
        }
        $changes['archivos']=$this->db->execute("UPDATE archivos SET entidad_id=? WHERE entidad IN ('personas','personas_fotografias') AND entidad_id IN ($sources) AND organizacion=?",[$primary,$org]);

        $changes['eventos']=$this->attendance($entries,$primary);
        $survivors=[];
        foreach ($processes as $row) {
            $key=$row['proceso'];
            if (!isset($survivors[$key]) || (int)$row['persona']===$primary) $survivors[$key]=$row['id'];
        }
        $legacy=$this->db->rows("SELECT a.* FROM eventos_asistentes a JOIN personas_procesos pp ON pp.id=a.persona_proceso WHERE pp.persona IN ($sources) FOR UPDATE");
        foreach ($legacy as $item) {
            $process=$this->db->one('SELECT proceso FROM personas_procesos WHERE id=?',[$item['persona_proceso']])['proceso'];
            $keep=$survivors[$process];
            if ($keep==$item['persona_proceso']) continue;
            $this->db->execute("INSERT INTO eventos_asistentes(evento,persona_proceso,invitado,confirmado,asistio,registrado_por)
                VALUES (?,?,?,?,?,?) ON DUPLICATE KEY UPDATE invitado=GREATEST(invitado,VALUES(invitado)),
                confirmado=GREATEST(confirmado,VALUES(confirmado)),asistio=GREATEST(asistio,VALUES(asistio))",
                [$item['evento'],$keep,$item['invitado'],$item['confirmado'],$item['asistio'],$item['registrado_por']]);
            $this->db->execute('DELETE FROM eventos_asistentes WHERE evento=? AND persona_proceso=?',[$item['evento'],$item['persona_proceso']]);
        }
        $changes['asistentes_historicos']=$legacy;
        foreach ($processes as $row) {
            $id=(int)$row['id'];
            $keep=$survivors[$row['proceso']];
            if ($id==$keep) continue;
            foreach (['campanas_destinatarios','encuestas_aplicaciones','interacciones','personas_apoyo_historial','personas_responsables','tareas','transporte'] as $table) {
                $this->db->execute("UPDATE $table SET persona_proceso=? WHERE persona_proceso=?",[$keep,$id]);
            }
            $changes['participaciones_previas'][]=$row;
            $this->db->execute('DELETE FROM personas_procesos WHERE id=?',[$id]);
            $changes['participaciones'][]=[$id,$keep];
        }
        $this->db->execute("UPDATE personas_procesos SET persona=? WHERE persona IN ($sources)",[$primary]);
        return $changes;
    }

    private function attendance(array $entries,int $primary): array
    {
        $groups=$history=[];
        foreach ($entries as $entry) $groups[$entry['evento']][]=$entry;
        foreach ($groups as $event=>$rows) {
            $ranking=['asistio'=>5,'confirmado'=>4,'invitado'=>3,'no_asistio'=>2,'cancelo'=>1];
            usort($rows,static fn($a,$b)=>$ranking[$b['estado']]<=>$ranking[$a['estado']]);
            $winner=$rows[0];
            foreach ($rows as $row) {
                if (isset($row['operacion_externa'])) $row['operacion_externa']=bin2hex($row['operacion_externa']);
                $row['uuid']=Values::uuidText($row['uuid']);
                $history[]=$row;
            }
            $this->db->execute('DELETE FROM eventos_participantes WHERE evento=? AND id IN ('.implode(',',array_column(array_slice($rows,1),'id') ?: [0]).')',[$event]);
            $process=$this->db->one('SELECT proceso FROM eventos WHERE id=? FOR UPDATE',[$event])['proceso'];
            $links=$this->db->rows("SELECT id,persona FROM personas_procesos WHERE proceso=? AND persona IN (SELECT id FROM personas WHERE id=? OR fusionada_en=?) ORDER BY persona=? DESC,id",[$process,$primary,$primary,$primary]);
            $pp=$winner['persona_proceso'] ? ($links[0]['id'] ?? null) : null;
            $this->db->execute('UPDATE eventos_participantes SET persona_directa=?,persona_proceso=? WHERE id=?',[$pp ? null : $primary,$pp,$winner['id']]);
            foreach ($links as $link) {
                $this->db->execute('DELETE FROM eventos_asistentes WHERE evento=? AND persona_proceso=?',[$event,$link['id']]);
            }
            if ($pp) $this->db->execute("INSERT INTO eventos_asistentes(evento,persona_proceso,invitado,confirmado,asistio,registrado_por)
                VALUES (?,?,1,?,?,?)",[$event,$pp,(int)in_array($winner['estado'],['confirmado','asistio'],true),(int)($winner['estado']==='asistio'),$winner['registrado_por']]);
        }
        return $history;
    }

    private function history(int $org): array
    {
        $rows=$this->db->rows("SELECT f.id,f.fecha_utc,f.motivo,f.origen,f.anteriores,f.diferencias,p.codigo_persona,u.usuario
            FROM personas_fusiones f JOIN usuarios u ON u.id=f.usuario JOIN personas p ON p.id=f.principal AND p.organizacion=f.organizacion
            WHERE f.organizacion=? AND f.proceso <=> ? ORDER BY f.id DESC LIMIT 50",[$org,Auth::processId()]);
        foreach ($rows as &$row) {
            $row['fecha_utc']=OperationalTime::iso($row['fecha_utc']);
            $row['codes']=array_column(json_decode($row['anteriores'],true),'code');
            unset($row['anteriores']);
        }
        return ['history'=>$rows];
    }

    private function candidates(int $org,array $input): array
    {
        $filter=Values::text($input['search'] ?? '',100,true);
        $after=Values::integer($input['after'] ?? 0,0,PHP_INT_MAX);
        $rows=$this->db->rows("SELECT p.* FROM personas p WHERE p.organizacion=? AND p.fusionada_en IS NULL AND p.id>?
            AND (?='' OR p.nombre_busqueda LIKE ? OR p.codigo_persona=?) ORDER BY p.id LIMIT 51",
            [$org,$after,$filter,'%'.$filter.'%',$filter]);
        $repo=new PersonIdentityRepository($this->db->connection());
        $pairs=[];
        foreach (array_slice($rows,0,50) as $row) {
            $row+=$repo->address((int)$row['id']) ?? [];
            $matches=$repo->matches($org,$row,true,(int)$row['id']);
            foreach ($matches as $other) {
                if ($filter==='' && $row['id']>$other['id']) continue;
                $ids=[min($row['id'],$other['id']),max($row['id'],$other['id'])];
                if ($this->db->one('SELECT 1 FROM personas_descartes WHERE primera=? AND segunda=?',$ids)) continue;
                $pairs[implode('-',$ids)]=['ids'=>[Values::uuidText($row['uuid']),Values::uuidText($other['uuid'])],
                    'names'=>[$row['nombre_busqueda'],$other['nombre_busqueda']],...PersonEvidence::compare($row,$other)];
            }
        }
        return ['pairs'=>array_values($pairs),'after'=>isset($rows[50]) ? $rows[49]['id'] : null];
    }
}
