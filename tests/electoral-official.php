<?php
// Sólo se ejecuta dentro del esquema desechable de integration.php.
$package=dirname(__DIR__).'/storage/private/cartografia/package-19-ine-2026';
(new App\Services\Territory\Package($package))->validate($db,true);
$officialVersion='ine-pef-2026-2027-octubre';
$versionRow=$db->one('SELECT id FROM geo_territorial_versiones WHERE version=?',[$officialVersion]);
$catalog->activate('19','INE',$officialVersion);
$catalog->setPolicy(1,null,['19'=>['INE'=>$officialVersion]]);
foreach ($db->rows("SELECT nombre,clave FROM geo_territorial_areas WHERE version=? AND tipo='municipio_electoral'",[$versionRow['id']]) as $city) {
    $name=$city['nombre']==='CARMEN' ? 'El Carmen' : $city['nombre'];
    if (!$db->one('SELECT id FROM municipios WHERE estado=1 AND municipio=?',[$name])) {
        $db->execute('INSERT INTO municipios(estado,municipio,clave) VALUES(1,?,?)',[$name,$city['clave']]);
    }
}
$catalog->link((int)$versionRow['id']);
verify(request('admin','POST','/api/auth/election',['process'=>$processIds[0]],$adminToken)['status']===200,'Contexto de prueba oficial.');
$baseOfficial=['state'=>'19','release'=>(int)$versionRow['id'],'method'=>'catalog','action'=>'preview'];
require __DIR__.'/section-batch-review.php';
$sets=[['city'=>['040']],['local'=>['01','26']],['city'=>['040'],'local'=>['01','26']],[]];
foreach ($sets as $index=>$criteria) {
    $payload=$baseOfficial+['criteria'=>$criteria,'all'=>$index===3];
    $plan=$call($payload);
    if ($index===0) verify($plan['summary']['found']===747,'Las 747 secciones oficiales de Monterrey.');
    if ($index===3) verify($plan['summary']['found']+$plan['summary']['conflicts']===3156,'Cobertura estatal oficial con conflictos previos separados.');
    $confirmOfficial=array_replace($payload,['action'=>'confirm','preview'=>$plan['preview']]);
    $call($confirmOfficial);
    verify($call($confirmOfficial)['summary']['new']===0,'Repetición idempotente del catálogo oficial.');
    echo 'INE oficial criterio '.($index+1).' '.json_encode($plan['summary']).PHP_EOL;
}
verify($db->one('SELECT * FROM secciones_electorales WHERE seccion=100')===$before,'Alta oficial conserva la sección previa incompatible.');
verify($db->one('SELECT COUNT(*) total FROM geo_territorial_areas WHERE version=?',[$version])['total']>0,'Se conserva la edición previa.');

$historical=dirname(__DIR__).'/storage/private/cartografia/package-19-ine';
(new App\Services\Territory\Package($historical))->validate($db,true);
$catalog->activate('19','INE','ieepcnl-pe-2023-2024',true);
$catalog->setPolicy(1,null,['19'=>['INE'=>'ieepcnl-pe-2023-2024']]);
$history=$call(['action'=>'options','state'=>'19']);
verify($history['version']==='ieepcnl-pe-2023-2024','La edición histórica autorizada permite vista previa sin inventar fecha electoral.');
$catalog->setPolicy(1,null,['19'=>['INE'=>$officialVersion]]);
$db->execute("INSERT INTO modulos_organizaciones(organizacion,modulo,autorizado,seleccionado,fecha) VALUES(1,'territorio',1,1,NOW())");
$territory=request('admin','GET','/api/territory');
verify($territory['status']===200 && isset($territory['json']['data']['states'][0]['divisions']['seccion']),'Territorio utiliza la edición autorizada con secciones oficiales.');

// Prepara el mismo escenario inicial para Chrome, sólo dentro de la base desechable.
$db->execute('DELETE FROM secciones_procesos WHERE proceso=?',[$reviewProcess]);
$db->execute('DELETE FROM geo_secciones_resoluciones WHERE version=?',[$versionRow['id']]);
$db->execute("UPDATE geo_territorial_areas SET municipio=NULL WHERE version=? AND tipo='seccion'",[$versionRow['id']]);
foreach ($alignedPhysical as $id=>$data) $db->execute('UPDATE secciones_electorales SET municipio=?,distrito_local=?,distrito_federal=? WHERE id=?',[...$data,$id]);
