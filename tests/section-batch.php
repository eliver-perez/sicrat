<?php

declare(strict_types=1);

use App\Repositories\CommonRepository;
use App\Services\Territory\Catalog;

$db=new CommonRepository($connection);
$batch='/api/sections/batch';
$call=static function (array $payload,int $expected=200,?string $file=null) use ($batch,$adminToken,$temporaryDirectory,$baseUrl): array {
    if ($file) {
        $curl=curl_init($baseUrl.$batch);
        curl_setopt_array($curl,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_COOKIEFILE=>$temporaryDirectory.'/admin.cookies',
            CURLOPT_POSTFIELDS=>['file'=>new CURLFile($file),'payload'=>json_encode($payload)],
            CURLOPT_HTTPHEADER=>['X-CSRF-Token: '.$adminToken]]);
        $body=curl_exec($curl);
        $status=curl_getinfo($curl,CURLINFO_HTTP_CODE);
        $json=json_decode($body,true);
    } else {
        $reply=request('admin','POST',$batch,$payload,$adminToken,asJson:true);
        ['status'=>$status,'body'=>$body,'json'=>$json]=$reply;
    }
    verify($status===$expected,'Alta masiva '.$payload['action'].' · '.substr($body,0,400));
    return $json['data'] ?? [];
};
verify(request('capture','POST',$batch,['action'=>'context'],$captureToken)['status']===403,'Sin administración de secciones.');
verify(request('capture','GET','/api/geography?action=review')['status']===403,'Revisión postal restringida.');
verify(request('admin','POST','/api/auth/election',['process'=>$processIds[0]],$adminToken)['status']===200,'Elección A.');
$db->execute('DELETE FROM secciones_procesos WHERE proceso=2'); // Contexto B vacío para el ensayo de aislamiento.
$stateA=$db->insert("INSERT INTO estados(estado) VALUES('Tamaulipas')",[]);
$cityA=$db->insert("INSERT INTO municipios(estado,municipio) VALUES(?,'Miguel Alemán')",[$stateA]);
foreach (range(722,728) as $number) {
    $id=$db->insert('INSERT INTO secciones_electorales(uuid,estado,municipio,seccion,registro,f_registro) VALUES(?,?,?,?,1,NOW())',[random_bytes(16),$stateA,$cityA,$number]);
    $db->execute('INSERT INTO secciones_procesos(proceso,seccion,activo,fecha) VALUES(1,?,1,NOW())',[$id]);
}
$foreign=App\Services\Common\Values::uuidText($db->one('SELECT uuid FROM secciones_electorales WHERE seccion=722')['uuid']);
verify(request('admin','POST','/api/auth/election',['process'=>$processIds[1]],$adminToken)['status']===200,'Cambiar organización.');
verify(request('admin','GET','/api/sections')['json']['data']['sections']===[],'LFD inicia sin secciones, incluso para Superadministrador.');
verify(request('admin','GET','/api/sections/'.$foreign)['status']===404,'UUID de otra organización rechazado.');
verify(request('admin','POST','/api/persons',['organization'=>$organizationIds[1],'name'=>'Solicitud manipulada','section'=>$foreign],$adminToken)['status']===404,'Personas rechaza UUID de sección ajena.');
verify(request('admin','POST','/api/persons',['organization'=>$organizationIds[1],'name'=>'Solicitud manipulada','section'=>'0722'],$adminToken)['status']===422,'La resolución numérica usada en importaciones respeta el contexto.');
verify(request('admin','PUT','/api/sections/'.$foreign,['section'=>999],$adminToken)['status']===404,'Edición ajena rechazada.');
verify(request('admin','POST','/api/auth/election',['process'=>$processIds[0]],$adminToken)['status']===200,'Volver a la organización A.');
$call(['action'=>'options','state'=>'19'],403);
$catalog=new Catalog($db);
$catalog->setPolicy(1,null,['19'=>[],'28'=>[]]);
$call(['action'=>'options','state'=>'28'],422);
$db->execute("UPDATE estados SET estado='Nuevo León' WHERE id=1");
$db->execute("UPDATE municipios SET municipio='Monterrey',clave='039' WHERE id=1");
$cityB=$db->insert("INSERT INTO municipios(estado,municipio,clave) VALUES (1,'San Nicolás','046')",[]);
$version=$db->insert("INSERT INTO geo_territorial_versiones
    (fuente,entidad,nombre_entidad,version,atribucion,referencia,huella,manifiesto,bytes,publicado)
    VALUES ('INE','19','Nuevo León','qa-masiva','QA','https://example.test/qa',?,'{}',0,NOW())",[str_repeat('0',64)]);
$db->execute("INSERT INTO geo_territorial_activas (fuente,entidad,version) VALUES ('INE','19',?)",[$version]);
$area=static fn($kind,$code,$name,$city=null)=>$db->insert("INSERT INTO geo_territorial_areas
    (version,tipo,clave,nombre,municipio,huella) VALUES (?,?,?,?,?,?)",[$version,$kind,$code,$name,$city,str_repeat('1',64)]);
$links=[];
foreach ([['municipio_electoral','039','Monterrey',1],['municipio_electoral','046','San Nicolás',$cityB],
    ['distrito_local','01','Local 1'],['distrito_local','02','Local 2'],['distrito_federal','03','Federal 3']] as $values) {
    $links[$values[0]][$values[1]]=$area(...$values);
}
foreach (['0100','0101','0102','0103','0104','0105'] as $index=>$number) {
    $id=$area('seccion',$number,'Sección '.$number);
    foreach (['municipio_electoral'=>$index<2?'039':'046','distrito_local'=>$index%2?'01':'02','distrito_federal'=>'03'] as $kind=>$code) {
        if ($index===5 && $kind==='distrito_federal') continue;
        $db->execute("INSERT INTO geo_territorial_relaciones(version,origen,destino,tipo,tipo_destino,clave_destino,evidencia)
            VALUES(?,?,?,'pertenece',?,?,?)",[$version,$id,$links[$kind][$code],$kind,$code,'Prueba']);
    }
}
$db->execute("UPDATE geo_territorial_versiones SET vigencia_hasta='2000-01-01' WHERE id=?",[$version]);
$call(['action'=>'options','state'=>'19'],422);
$db->execute("UPDATE geo_territorial_versiones SET vigencia_hasta=NULL WHERE id=?",[$version]);
$call(['action'=>'options','state'=>'19']);
$base=['state'=>'19','release'=>$version,'action'=>'preview','method'=>'catalog'];
$city=$base+['criteria'=>['city'=>['039']]];
$districts=$base+['criteria'=>['local'=>['01','02']]];
$union=$base+['criteria'=>['city'=>['039'],'local'=>['01','02']]];
$csv=$temporaryDirectory.'/qa.csv';
file_put_contents($csv,"Sección,Entidad,Municipio,Tipo de distrito,Número de distrito\n0100,NUEVO LEON,Monterrey,Local,02\n100,19,039,Federal,03\n0101,19,Monterrey,Local,02\n0105,,,,\n0006,,,,\nX,,,,\n");
$xlsx=$temporaryDirectory.'/qa.xlsx';
$writer=new \OpenSpout\Writer\XLSX\Writer();
$writer->openToFile($xlsx);
foreach ([['Dato','Entidad'],[102,'19'],['0102','19'],['0103','28']] as $cells) {
    $writer->addRow(\OpenSpout\Common\Entity\Row::fromValues($cells));
}
$writer->close();
$cityPlan=$call($city);
verify($cityPlan['summary']['found']===2,'Municipio completo.');
verify($call($districts)['summary']['found']===5,'Dos distritos sin inventar una relación federal.');
$plan=$call($union);
verify($plan['summary']['duplicates']===2 && $plan['summary']['found']===5 && $plan['summary']['conflicts']===1,'Unión y relaciones incompletas.');
verify($call($base+['all'=>true])['summary']['found']===5,'Entidad completa.');
$incomplete=$call(array_replace($base,['all'=>true,'action'=>'review','section'=>105]));
verify($incomplete['section']['causes']===['federal_missing'] && !$incomplete['can_resolve'] && $incomplete['official']['federal']===null,'Una relación federal ausente se explica y no admite equivalencias inventadas.');
$count=static fn($process)=>(int)$db->one('SELECT COUNT(*) n FROM secciones_procesos WHERE proceso=? AND activo=1',[$process])['n'];
$other=$count(2);
$before=$db->one('SELECT * FROM secciones_electorales WHERE seccion=100');
$confirm=array_replace($union,['action'=>'confirm','preview'=>$plan['preview']]);
$call(array_replace($confirm,['preview'=>$cityPlan['preview']]),409);
$call($confirm);
verify($count(1)===12 && $count(2)===$other,'Sólo se habilitaron las secciones en la elección de destino.');
verify($call($confirm)['summary']['new']===0,'La reejecución es idempotente.');
verify($db->one('SELECT * FROM secciones_electorales WHERE seccion=100')===$before,'Se conserva el registro físico.');
verify((int)$db->one("SELECT COUNT(*) n FROM auditoria WHERE accion='alta_masiva' AND proceso=1 AND organizacion=1")['n']===2,'Auditoría en el proceso.');
$import=array_replace($base,['method'=>'file']);
$map=$call(['action'=>'headers'],200,$csv)['mapping'];
verify(count($map)===5,'Reconoce encabezados con acentos.');
$preview=$call($import+['mapping'=>$map],200,$csv);
verify($preview['summary']['registered']===1 && $preview['summary']['duplicates']===1 && $preview['summary']['conflicts']===4,'CSV con conflictos, duplicados y ceros.');
$preview=$call($import+['mapping'=>['section'=>0,'state'=>1]],200,$xlsx);
verify($preview['registered']===['0102'] && count($preview['duplicates'])===1 && count($preview['issues'])===1,'Excel con mapeo manual.');
verify(request('admin','POST','/api/auth/election',['process'=>$processIds[1]],$adminToken)['status']===200,'Elección B.');
$call($confirm,403);
verify($count(2)===$other,'La confirmación no cruza organizaciones.');

require __DIR__.'/section-batch-decisions.php';

if (in_array('--electoral-official',$argv,true)) require __DIR__.'/electoral-official.php';

if (in_array('--browser',$argv,true)) {
    $beforeChromeA=$count(1);
    $catalog->setPolicy(2,null,['19'=>['INE'=>'qa-masiva']]);
    file_put_contents($temporaryDirectory.'/session.json',json_encode([$password,$processIds[1],$reviewProcessUuid ?? null]));
    $chrome=proc_open(['node',__DIR__.'/phase3-browser.js',$baseUrl,$temporaryDirectory,'--section-batch'],
        [0=>['pipe','r'],1=>STDOUT,2=>STDERR],$chromePipes,dirname(__DIR__),$environment);
    fclose($chromePipes[0]);
    $exit=proc_close($chrome);
    unlink($temporaryDirectory.'/session.json');
    verify($exit===0,'Chrome en escritorio y móvil.');
    verify($count(1)===$beforeChromeA && $count(2)===$other+2,'Chrome confirma únicamente la sección válida de Excel en la segunda organización.');
    verify($db->one('SELECT COUNT(*) n FROM secciones_electorales WHERE seccion=102')['n']==1,'Se reutiliza la sección física sin duplicarla.');
}
