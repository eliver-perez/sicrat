<?php

declare(strict_types=1);

use App\Services\Common\Values;

// Sólo se generan fichas de laboratorio en el esquema desechable.

$mergePath='/api/person-merges';
for ($n=1;$n<=6;$n++) {
    $batchPerson->execute([random_bytes(16),'Caso de fusión','Control '.$n,'R2'.str_pad((string)$n,8,'0',STR_PAD_LEFT)]);
}
$users=$repo3->rows("SELECT id,uuid,codigo_persona FROM personas WHERE nombre='Caso de fusión' ORDER BY id DESC LIMIT 6");
$refs=array_map(Values::uuidText(...),array_column($users,'uuid'));
$numbers=array_column($users,'id');
$compare=static fn($ids)=>etapa3Json('/api/person-merges','POST',['ids'=>$ids]);
$insertMerge=static function ($ids) use ($compare) {
    $preview=$compare($ids);
    $choices=[];
    foreach ($preview['options'] as $key=>$values) $choices[$key]=array_key_first($values);
    return ['ids'=>$ids,'action'=>'merge','confirm'=>true,'reason'=>'Prueba controlada','same'=>true,
        'snapshot'=>$preview['snapshot'],'choices'=>$choices];
};
etapa3Json($mergePath,'POST',['action'=>'candidates','organization'=>$organizationIds[0]]);
$denied=request('capture','POST',$mergePath,['ids'=>array_slice($refs,0,2)],$captureToken,asJson:true);
verify(in_array($denied['status'],[401,403],true),'Captura sin permiso de fusión.');
$unrelated=Values::uuidText($repo3->one('SELECT uuid FROM personas WHERE organizacion=2 LIMIT 1')['uuid']);
etapa3Json($mergePath,'POST',['ids'=>[$refs[1],$unrelated]],409);
$repo3->execute('UPDATE personas SET f_nacimiento=? WHERE id=?',['1986-11-26',$numbers[3]]);
$repo3->execute('UPDATE personas SET f_nacimiento=? WHERE id=?',['1991-06-05',$numbers[4]]);
$repo3->execute('INSERT INTO personas_domicilios(persona,localidad,calle,principal) VALUES (?,1,?,1)',[$numbers[4],'Domicilio QA']);

verify(count($refs)===6,'Fichas sintéticas disponibles.');
$pair=array_slice($refs,0,2);
$historical=$build('Control histórico',$type,['administrative'=>1,'held'=>1]);
$historyPath=$eventsPath.'/'.$historical;
verify(phase3Ok($historyPath)['estado']==='finalizado','Confirmación expresa al registrar evento histórico.');
etapa3Json($historyPath.'/invite','POST',['ids'=>$pair,'state'=>'invitado','expected'=>2]);
$entry=phase3Ok($historyPath.'/participants')['rows'][0];
etapa3Json($historyPath.'/attendance','POST',['participant'=>$entry['uuid'],'state'=>'asistio','expected_state'=>$entry['estado']]);
$photo=$repo3->insert("INSERT INTO archivos(uuid,organizacion,entidad,entidad_id,nombre_original,ruta,subido_por,f_registro,estado)
    VALUES (?,1,'personas_fotografias',?,'ensayo.webp','qa-rc2.webp',1,NOW(),'activo')",[random_bytes(16),$numbers[1]]);
$repo3->execute('UPDATE personas SET fotografia=? WHERE id=?',[$photo,$numbers[1]]);
$repo3->execute("UPDATE personas SET telefono=? WHERE id=?",['8110000001',$numbers[0]]);
$repo3->execute("UPDATE personas SET telefono=? WHERE id=?",['8110000002',$numbers[1]]);
$payload=$insertMerge($pair);
$payload['choices']['phone']=$pair[0];
$connection->exec("CREATE TRIGGER rc2_failure BEFORE INSERT ON personas_fusiones FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Reversión simulada'");
etapa3Json($mergePath,'POST',$payload,500);
$connection->exec('DROP TRIGGER rc2_failure');
verify(count($compare($pair)['records'])===2,'Rollback conserva ambas fichas.');
etapa3Json($mergePath,'POST',$payload);
verify((int)$repo3->one('SELECT entidad_id FROM archivos WHERE id=?',[$photo])['entidad_id']===(int)$numbers[0]
    && (int)$repo3->one('SELECT fotografia FROM personas WHERE id=?',[$numbers[0]])['fotografia']===$photo,'El perfil y la galería mantienen el archivo.');
verify(phase3Ok($historyPath.'/participants')['summary']['total']===1,'Un participante por identidad consolidada.');
etapa3Json($mergePath,'POST',$payload,409);
verify((int)$repo3->one('SELECT COUNT(*) n FROM canales_contacto WHERE persona=? AND valor=? AND permite_contacto=0',[$numbers[0],'8110000002'])['n']===1,
    'El teléfono anterior se conserva como canal sin otorgar permiso de contacto.');
$oldCode=$users[1]['codigo_persona'];
$located=phase3Ok('/api/persons?search='.$oldCode)['persons'];
verify(array_column($located,'id')===[$refs[0]],'Una clave secundaria encuentra únicamente la ficha principal.');
$past=$build('Cierre confirmado de prueba',$type,['administrative'=>1]);
$pastPath=$eventsPath.'/'.$past;
verify(phase3Ok($pastPath)['display_state']==='pendiente_cierre','Transcurrir el plazo requiere una decisión de cierre.');
$plain=$temporaryDirectory.'/codigo-anterior.csv';
file_put_contents($plain,"Código\n".$oldCode."\n");
$batch=etapa3File($pastPath.'/imports/upload',$plain);
$batchPath=$pastPath.'/imports/'.$batch['id'];
etapa3Json($batchPath.'/configure','POST',['mapping'=>['code'=>0]]);
$first=etapa3Json($batchPath.'/review','POST',[])['rows'][0];
verify($first['decision']['person']===$refs[0] && $first['review']['matches'][0]['code']===$users[0]['codigo_persona'],
    'Una clave histórica vincula al principal en la revisión del evento.');
etapa3Json($batchPath.'/confirm','POST',['state'=>'asistio','finalize'=>1]);
$worker->run(4,30,'eventos_importacion');
verify(phase3Ok($pastPath)['estado']==='finalizado' && phase3Ok($batchPath.'/results')['summary']['attended']===1,
    'Una sola asistencia y cierre solicitado al terminar el lote limpio.');
$triple=array_slice($refs,2,3);
$unsafe=$insertMerge($triple);
$unsafe['same']=false;
etapa3Json($mergePath,'POST',$unsafe,422);
etapa3Json($mergePath,'POST',$insertMerge($triple));
verify(count(array_filter(etapa3Json($mergePath,'POST',['action'=>'history','organization'=>$organizationIds[0]])['history'],static fn($entry)=>$entry['origen']==='manual'))===2,'Historial de dos y tres fichas.');


foreach ([0,5] as $i) {
    $repo3->execute("INSERT INTO usuarios(uuid,organizacion,usuario,nombre,password_hash,tipo_usuario,f_registro,persona)
        VALUES (?,1,?,'Ensayo','bloqueada',8,NOW(),?)",[random_bytes(16),'rc2-bloc-'.$i,$numbers[$i]]);
    $repo3->execute("INSERT INTO estructura(uuid,proceso,persona,f_asignacion) VALUES (?,1,?,NOW())",[random_bytes(16),$numbers[$i]]);
}
$blocked=$compare([$refs[0],$refs[5]]);
verify(count($blocked['blocks'])>=2,'Dos cuentas y dos posiciones requieren conciliación previa.');
$evidence=\App\Services\PersonEvidence::class;
foreach (['curp'=>['ZAXZ000101HDFXXX01','ZAXZ000102HDFXXX02'],
    'clave_elector'=>['ZAXZXX00010110H001','ZAXZXX00010210H002'],'f_nacimiento'=>['1990-03-01','1990-03-02']] as $key=>[$a,$b]) {
    verify($evidence::compare([$key=>$a],[$key=>$b])['level']==='conflicto','Se detecta la contradicción en '.$key);
}
$geo=new \App\Services\ImportProfile($connection);
$zone=$repo3->insert("INSERT INTO colonias(localidad,colonia,codigo_postal) VALUES (?,'Colonia de ensayo','01010')",[$smallerLocality]);
$qaSection=$repo3->insert("INSERT INTO secciones_electorales(uuid,estado,municipio,seccion,distrito_local,registro,f_registro)
    VALUES (?,1,?,99991,11,1,NOW())",[random_bytes(16),$smaller]);
$repo3->execute("INSERT INTO secciones_procesos(proceso,seccion,activo,registrado_por,fecha,fecha_utc) VALUES (1,?,1,1,NOW(),UTC_TIMESTAMP())",[$qaSection]);
$section=$repo3->one("SELECT s.uuid,s.estado,s.seccion FROM secciones_electorales s JOIN secciones_procesos sp ON sp.seccion=s.id WHERE sp.proceso=1 AND sp.activo=1 AND s.seccion=99991 LIMIT 1");
$parsed=$geo->resolve(['locality'=>'Sector sintético','neighborhood'=>'COLONIA DE ENSAYO','municipality'=>'Municipio pequeno sintetico','postal_code'=>'01010']);
verify((int)$parsed['neighborhood']===$zone && (int)$parsed['locality']===$smallerLocality,'Coincidencia geográfica inequívoca en el catálogo.');
verify(!empty($section),'Sección sintética habilitada.');
if ($section) {
    $resolved=$geo->resolve(['section'=>(string)$section['seccion'],'state'=>(string)$section['estado']]);
    verify($resolved['section']===Values::uuidText($section['uuid']) && !isset($resolved['municipality']),'Sección resuelta en contexto, sin inferir domicilio.');
    try {
        $geo->resolve(['section'=>$resolved['section'],'local_district'=>'99999']);
        verify(false,'El distrito debe concordar con la sección.');
    } catch (InvalidArgumentException) {
        verify(true,'Distrito contradictorio enviado a revisión.');
    }
}
$measure=$connection->prepare("INSERT INTO personas(uuid,organizacion,nombre,paterno,codigo_persona,telefono,registrado_por,f_registro)
    VALUES (?,1,?,?,?,?,1,NOW())");
$connection->beginTransaction();
for ($seq=1;$seq<=10000;$seq++) {
    $measure->execute([random_bytes(16),'Ensayo '.$seq,'Control','ZX'.str_pad((string)$seq,8,'0',STR_PAD_LEFT),(string)(8800000000+$seq)]);
}
$connection->commit();
$identityRepo=new \App\Repositories\PersonIdentityRepository($connection);
$time=hrtime(true);
for ($seq=1;$seq<=100;$seq++) {
    $hits=$identityRepo->matches(1,['nombre'=>'Ensayo '.$seq,'paterno'=>'Control','telefono'=>'+52 '.(8800000000+$seq)],true);
    verify(count($hits)===1 && $hits[0]['nombre']==='Ensayo '.$seq,'Consulta de identidad con teléfono y nombre.');
}
echo 'RC2 100 consultas indexadas con 10 000 personas adicionales (ms) '.round((hrtime(true)-$time)/1e6,2)."\n";

$variants=[['Nombre(s)','Apellido paterno','Apellido materno','Teléfono 1','Teléfono 2','Calle'],
    ['Nombre(s)','Apellido paterno','Apellido materno','CURP','Edad','Sexo','Teléfono 1','Teléfono 2','Calle']];
foreach ([29,32,34,32,32,32,32] as $index=>$width) {
    $event=$build('Control histórico '.($index+1),$type,['administrative'=>1]);
    $base=$eventsPath.'/'.$event.'/imports';
    $file=$temporaryDirectory.'/control-'.$index.'.xlsx';
    $headers=$variants[(int)($index>0)];
    if ($index===2) array_splice($headers,8,0,['Teléfono 3','Teléfono 4']);
    $headers=array_pad($headers,$width,'');
    $writer=new \OpenSpout\Writer\XLSX\Writer();
    $writer->openToFile($file);
    $writer->addRow(\OpenSpout\Common\Entity\Row::fromValues($headers));
    $mapping=['name'=>0,'last_name'=>1,'last_name_2'=>2,'phone'=>$index ? 6 : 3,'alternate_phone'=>$index ? 7 : 4,'street'=>$index===2 ? 10 : ($index ? 8 : 5)];
    if ($index) $mapping['curp']=3;
    foreach (range(1,20) as $number) {
        $serial=$index && $number<=4 ? $number : $index*100+$number;
        if ($number===17 && $index) $serial=1;
        $row=array_fill(0,$width,'');
        $row[0]='Muestra '.$serial;
        $row[1]='Prueba';
        $row[2]='Ejemplo';
        $row[$mapping['phone']]=$number===19 ? '812-000-0099' : '812000'.str_pad((string)$serial,4,'0',STR_PAD_LEFT);
        if ($number===18) $row[$mapping['phone']]='8120000099';
        if ($number===20) $row[1]=$row[2]='';
        if ($number===4 && $index>0) $row[$mapping['street']]='Vialidad de control';
        if ($number<=4 && $index) $row[3]='ZAXZ00010'.$number.'HDFXXX0'.$number;
        if ($number===17 && $index) $row[3]='ZAXZ000101HDFXXX01';
        if ($index>1 && $number===2) $row[3]='ZAXZ010101HDFXXX01';
        $writer->addRow(\OpenSpout\Common\Entity\Row::fromValues($row));
    }
    $writer->close();
    $runBatch=static function(bool $repeat) use ($base,$file,$mapping,$worker,$index) {
        $batch=etapa3File($base.'/upload',$file);
        if ($index || $repeat) verify(!empty($batch['templates']),'Plantilla reutilizada en otro evento.');
        $path=$base.'/'.$batch['id'];
        etapa3Json($path.'/configure','POST',['mapping'=>$mapping,'template'=>'Lista controlada']);
        $preview=etapa3Json($path.'/review','POST',[]);
        $choices=[];
        foreach ($preview['rows'] as $row) {
            $level=$row['review']['level'] ?? '';
            if ($row['review']['kind']==='nueva') $choices[]=['row'=>$row['row'],'action'=>'new'];
            elseif ($level==='confirmada' && count($row['review']['matches'])===1) {
                $choices[]=['row'=>$row['row'],'action'=>'fill','person'=>$row['review']['matches'][0]['id']];
            }
        }
        if ($choices) etapa3Json($path.'/decide','POST',['rows'=>$choices]);
        etapa3Json($path.'/confirm','POST',['state'=>'asistio']);
        $worker->run(4,30,'eventos_importacion');
        return phase3Ok($path.'/results')['summary'];
    };
    $metrics=$runBatch(false);
    $record=$repo3->one("SELECT p.fecha_asistencia,p.asistencia_utc,p.asistencia_en,p.importacion_utc,e.fecha_inicio
        FROM eventos_participantes p JOIN eventos e ON e.id=p.evento WHERE e.uuid=? AND p.estado='asistio' LIMIT 1",[Values::binary($event)]);
    verify($record['fecha_asistencia']===substr($record['fecha_inicio'],0,10) && !$record['asistencia_utc'] && !$record['asistencia_en'] && $record['importacion_utc'],
        'Se conserva el día histórico y se distingue del instante de importación.');
    if ($index===1) verify($metrics['filled']>=1,'El permiso de edición completa datos faltantes con identidad confirmada.');
    if (!$index) {
        // Un operador incorporó posteriormente identificadores sintéticos a cuatro fichas.
        for ($k=1;$k<=4;$k++) $repo3->execute("UPDATE personas SET curp=? WHERE nombre=? AND organizacion=1",
            ['ZAXZ00010'.$k.'HDFXXX0'.$k,'Muestra '.$k]);
    }
    echo 'RC2 L'.($index+1).' '.Values::json($metrics)."\n";
    verify($metrics['created']>0 && $metrics['attended']===$metrics['linked'],'El lote histórico registra asistencias sin horas simuladas.');
    if (!$index) {
        $second=$runBatch(true);
        verify(!$second['linked'] && !$second['created'],'Reimportación sin enlaces duplicados.');
    }
}
