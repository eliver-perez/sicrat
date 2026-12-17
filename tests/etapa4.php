<?php

use App\Repositories\OperationsRepository;
use App\Services\Common\Values;

$stage4Checks = $checks;
$stage4Repo = new OperationsRepository($connection);
phase3Ok('/api/auth/election','POST',['process'=>$processIds[0]]);
foreach (['encuestas','tareas_metas'] as $module) {
    phase3Ok('/api/organizations/'.$organizationIds[0].'/modules/'.$module,'PUT',['authorized'=>1,'selected'=>1]);
}
$surveys4 = '/api/operations/encuestas';
$questions4 = [
    ['key'=>'uso','title'=>'¿Usó la biblioteca?','type'=>'SI_NO'],
    ['key'=>'area','title'=>'Área consultada','type'=>'SELECCION_UNICA','options'=>['Lectura','Préstamo']],
    ['key'=>'materiales','title'=>'Materiales consultados','type'=>'SELECCION_MULTIPLE','options'=>['Libros','Mapas']],
    ['key'=>'escala','title'=>'Valoración de la sala','type'=>'ESCALA'],
    ['key'=>'libros','title'=>'Libros prestados','type'=>'NUMERO','config'=>['min'=>0,'max'=>20]],
    ['key'=>'fecha','title'=>'Fecha de visita','type'=>'FECHA'],
    ['key'=>'breve','title'=>'Recurso consultado','type'=>'TEXTO'],
    ['key'=>'texto','title'=>'Sugerencia para la biblioteca','type'=>'TEXTO_LARGO'],
];
$version1 = phase3Ok($surveys4,'POST',['title'=>'QA1212 · Servicios de biblioteca','objective'=>20,'questions'=>$questions4])['uuid'];
phase3Ok("$surveys4/$version1/publish",'POST',[]);
$version2 = phase3Ok("$surveys4/$version1/version",'POST',[])['uuid'];
phase3Ok("$surveys4/$version2",'PUT',['questions'=>[['key'=>'nuevo','title'=>'Pregunta de la versión posterior','type'=>'TEXTO']]]);
phase3Ok("$surveys4/$version2/publish",'POST',[]);
$oldSurvey = $stage4Repo->raw('encuestas',$version1);
$people4 = $responses4 = [];
$measure4 = [];
$addPerson4 = static function(int $index) use ($stage4Repo,$organizationIds,$oldSurvey): string {
    $person = phase3Ok('/api/persons','POST',['organization'=>$organizationIds[0],'name'=>'Lector QA1212 '.sprintf('%02d',$index)]);
    $id = $stage4Repo->one('SELECT id FROM personas WHERE uuid=?',[Values::binary($person['id'])])['id'];
    $stage4Repo->insert('INSERT INTO personas_procesos (persona,proceso,activo,f_registro) VALUES (?,?,1,NOW())',[$id,$oldSurvey['proceso']]);
    return $person['id'];
};
$addAnswer4 = static function(int $index) use (&$people4,&$responses4,$addPerson4,$surveys4,$version1): void {
    $people4[$index] = $addPerson4($index);
    $odd = $index%2 === 1;
    $answers = ['uso'=>$odd ? 1 : 0,'area'=>$odd ? '1' : '2','materiales'=>$odd ? ['1','2'] : ['1'],'escala'=>4,
        'fecha'=>'2020-12-12','breve'=>'Enciclopedia','texto'=>'Comentario neutro de prueba'];
    if ($odd) $answers['libros'] = 3;
    $responses4[$index] = phase3Ok("$surveys4/$version1/answer",'POST',['person'=>$people4[$index],'answers'=>$answers])['uuid'];
};
for ($index=1; $index<=8; $index++) $addAnswer4($index);
verify(count(phase3Ok("$surveys4/$version1/applications")['rows'])===8,'Las ocho capturas están en su versión original.');
verify(phase3Ok("$surveys4/$version2/applications")['rows']===[],'La consulta de una sola versión vacía reproduce el resultado observado en QA1212.');
$series4 = phase3Ok("$surveys4/$version2/applications?version=all&limit=5");
verify(count($series4['rows'])===5 && $series4['pagination']['has_more'] && $series4['indicators']['total']===8,'La consulta de serie recupera las ocho capturas desde la versión vigente.');
$details4 = phase3Ok("$surveys4/$version1/responses/".$responses4[1]);
verify($details4['questions'][0]['key']==='uso' && count($details4['questions'])===8 && $details4['version']===1,'La consulta individual usa la definición original de ocho preguntas.');
phase3Status(404,"$surveys4/$version2/responses/".$responses4[1]);
phase3Status(422,"$surveys4/$version1/release",'POST',[]);
verify(phase3Ok("$surveys4/$version1/results")['responses']===0,'El grupo inferior a diez no se publica.');
for ($index=9; $index<=20; $index++) $addAnswer4($index);
$people4[21] = $addPerson4(21);
$draft4 = phase3Ok("$surveys4/$version1/answer",'POST',['person'=>$people4[21],'draft'=>1])['uuid'];
$sample4 = $temporaryDirectory.'/etapa4-evidencia.png';
$picture4 = imagecreatetruecolor(48,48);
imagefilledrectangle($picture4,0,0,48,48,imagecolorallocate($picture4,24,87,155));
imagepng($picture4,$sample4);
$upload4 = curl_init($baseUrl.'/api/files');
curl_setopt_array($upload4,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_POST=>true,CURLOPT_TIMEOUT=>10,
    CURLOPT_COOKIEFILE=>$temporaryDirectory.'/admin.cookies',CURLOPT_HTTPHEADER=>['X-CSRF-Token: '.$adminToken],
    CURLOPT_POSTFIELDS=>['entity'=>'encuestas_aplicaciones','record'=>$draft4,'process'=>$oldSurvey['proceso'],
        'file'=>new CURLFile($sample4,'image/png','muestra-sintetica.png')]]);
$uploaded4 = json_decode(curl_exec($upload4),true);
verify(curl_getinfo($upload4,CURLINFO_HTTP_CODE)===200,'Se adjunta evidencia a la captura en borrador.');
$evidence4 = phase3Ok("$surveys4/$version1/responses/$draft4")['evidence'];
verify($evidence4[0]['uuid']===$uploaded4['data']['uuid'] && request('admin','GET','/media/'.$evidence4[0]['uuid'])['status']===200,
    'La consulta individual incluye evidencia autorizada y descarga protegida.');
$counts4 = phase3Ok("$surveys4/$version2/applications?version=all&state=borrador");
verify($counts4['rows'][0]['uuid']===$draft4 && $counts4['indicators']['drafts']===1,'El estado filtra las filas y los indicadores conservan el desglose.');
verify(count(phase3Ok("$surveys4/$version2/applications?version=all&search=QA1212+01")['rows'])===1,'La búsqueda de nombre se aplica antes de paginar.');
phase3Ok("$surveys4/$version1/release",'POST',[]);
$release4 = phase3Ok("$surveys4/$version1/results");
$published4 = array_column($release4['periods'][0]['questions'],null,'type');
verify($release4['responses']===20 && count($published4)===8,'Cada captura completada se cuenta una sola vez.');
verify(array_column($published4['SELECCION_MULTIPLE']['values'],'percent','label')===['Libros'=>100,'Mapas'=>50],'La selección múltiple usa como denominador las capturas que respondieron.');
verify($published4['NUMERO']['answered']===10 && $published4['NUMERO']['omitted']===10,'Los valores numéricos ausentes nunca se cuentan como cero.');
verify($published4['TEXTO_LARGO']['values']===[] && $published4['FECHA']['values'][0]['label']==='2020-12','La publicación reserva texto libre y agrupa fechas por mes.');
verify(phase3Ok("$surveys4/$version1/results?from=2020-01-01&to=2020-12-31")['responses']===0,'Los filtros seleccionan meses ya publicados.');
phase3Ok("$surveys4/$version1/responses/".$responses4[1],'PUT',['answers'=>['uso'=>0],'reason'=>'Corrección sintética','revision'=>1]);
verify(phase3Ok("$surveys4/$version1/results")['signature']===$release4['signature'],'Una corrección no permite obtener diferencias entre publicaciones de la misma versión.');
phase3Status(409,"$surveys4/$version1/responses/".$responses4[1],'PUT',['answers'=>['uso'=>1],'reason'=>'Revisión anterior','revision'=>1]);
phase3Ok("$surveys4/$version1/administer",'POST',['state'=>'archivada']);
$map4 = phase3Ok('/api/operations/work/encuestas/map','POST',['ids'=>[$version1,$version2]]);
verify($map4['totals']['records']===2 && $map4['points']===[] && $map4['coverage'][0]['minimum']===20,'La suma geográfica usa bandas publicadas y ninguna coordenada personal.');
$onlyMap4 = phase3Ok('/api/operations/work/encuestas/map','POST',['queries'=>[['search'=>'biblioteca']],'except'=>[$version2]]);
verify($onlyMap4['coverage']===$map4['coverage'] && $onlyMap4['totals']['records']===1,'Agregar una versión sin publicación no revela subgrupos.');

$anonymous4 = phase3Ok($surveys4,'POST',['title'=>'QA1212 · Buzón anónimo','privacy'=>'anonima','questions'=>[$questions4[0]]])['uuid'];
phase3Ok("$surveys4/$anonymous4/publish",'POST',[]);
verify(!in_array($anonymous4,array_column(phase3Ok("$surveys4?capture=identificada")['rows'],'uuid'),true),
    'La ficha de Persona sólo ofrece encuestas administrativas identificadas.');
phase3Status(422,"$surveys4/$anonymous4/answer",'POST',['submission'=>Values::uuid(),'person'=>$people4[1],'answers'=>['uso'=>1]]);
$anonymousSubmission4 = ['submission'=>Values::uuid(),'answers'=>['uso'=>1]];
for ($index=0; $index<10; $index++) phase3Ok("$surveys4/$anonymous4/answer",'POST',[...$anonymousSubmission4,'submission'=>$index===0 ? $anonymousSubmission4['submission'] : Values::uuid()]);
phase3Ok("$surveys4/$anonymous4/answer",'POST',$anonymousSubmission4);
$anonData4 = $stage4Repo->rows('SELECT * FROM encuestas_envios_anonimos WHERE encuesta=?',[$stage4Repo->raw('encuestas',$anonymous4)['id']]);
verify(count($anonData4)===10 && count(array_unique(array_column($anonData4,'mes')))===1,'El reenvío es idempotente y sólo se registra el mes.');
verify(array_keys($anonData4[0]) === ['encuesta','comprobante','mes','respuestas'],'No hay relaciones de identidad, instantes ni identificadores secuenciales en los envíos anónimos.');
verify(phase3Ok("$surveys4/$anonymous4/applications?search=Lector")['indicators']===null,'Un filtro por persona no devuelve metadatos de envíos anónimos.');
phase3Status(404,"$surveys4/$anonymous4/responses/".Values::uuidText($anonData4[0]['comprobante']));
phase3Ok("$surveys4/$anonymous4/release",'POST',[]);
verify(phase3Ok("$surveys4/$anonymous4/results")['responses']===10,'El buzón publica el corte mínimo sin identidad.');

function runStage4Cli(string $file,array $options = [],array $overrides = []): string
{
    global $environment;
    $process = proc_open([PHP_BINARY,dirname(__DIR__).'/bin/'.$file,...$options],
        [0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes,dirname(__DIR__),[...$environment,...$overrides]);
    fclose($pipes[0]);
    $output = stream_get_contents($pipes[1]).stream_get_contents($pipes[2]);
    fclose($pipes[1]); fclose($pipes[2]);
    verify(proc_close($process)===0,$output);
    return $output;
}
$files4 = [];
foreach (['csv','csv','xlsx','pdf'] as $format4) {
    $requested = phase3Api('/api/exports','POST',['type'=>'encuestas_resultados','format'=>$format4,'filters'=>['survey'=>$version1]]);
    verify($requested['status']===202,'La exportación se encola en '.$format4.' '.$requested['body']);
    $files4[] = $requested['json']['data']['uuid'];
}
runStage4Cli('scheduler.php');
verify((int)$stage4Repo->one("SELECT COUNT(*) n FROM exportaciones WHERE tipo='encuestas_resultados' AND estado='pendiente'")['n']===4,'El scheduler por sí solo no procesa las exportaciones pendientes.');
$start4 = hrtime(true);
runStage4Cli('worker.php',['--type=exportacion','--max=10']);
$measure4['export_4_ms']=(hrtime(true)-$start4)/1e6;
foreach ($files4 as $index=>$file) {
    $download=request('admin','GET','/api/exports/'.$file.'/download');
    verify($download['status']===200,'Se recupera la exportación '.$index.' después de ejecutar el worker.');
    if ($index<2) verify(str_contains($download['body'],'Libros,20,100') && !str_contains($download['body'],'Comentario neutro'),'El CSV conserva los valores publicados sin texto privado.');
    else verify(str_starts_with($download['body'],$index===2 ? 'PK' : '%PDF-'),'El formato descargado coincide con el solicitado.');
}

$retry4 = phase3Api('/api/exports','POST',['type'=>'encuestas_resultados','format'=>'csv','filters'=>['survey'=>$version1]])['json']['data']['uuid'];
$retryExport4 = $stage4Repo->one('SELECT id FROM exportaciones WHERE uuid=?',[Values::binary($retry4)])['id'];
$retryJob4 = $stage4Repo->one("SELECT id FROM trabajos WHERE tipo='exportacion' AND idempotencia=?",[hash('sha256','exportacion:'.$retryExport4)])['id'];
runStage4Cli('worker.php',['--type=exportacion','--once'],['PRIVATE_STORAGE_PATH'=>$sample4]);
$failed4 = $stage4Repo->one('SELECT estado,error FROM exportaciones WHERE id=?',[$retryExport4]);
verify($failed4['estado']==='fallida' && str_contains($failed4['error'],'privado'),'Una ruta de almacenamiento inválida produce un estado final y un mensaje útil.');
phase3Ok('/api/jobs/'.$retryJob4.'/retry','POST',[]);
runStage4Cli('worker.php',['--type=exportacion','--once']);
verify(request('admin','GET','/api/exports/'.$retry4.'/download')['status']===200,'El trabajo fallido puede recuperarse con el almacenamiento correcto.');

$tasks4 = '/api/operations/tareas';
$individual4 = phase3Ok($tasks4,'POST',['title'=>'QA1212 · Inventario individual','deadline'=>'2021-01-01 12:00:00',
    'start'=>'2020-12-12 10:00:00','assignees'=>[$people4[1],$people4[2]]])['uuid'];
$collab4 = phase3Ok($tasks4,'POST',['title'=>'QA1212 · Organización colaborativa','mode'=>'colaborativa',
    'subtasks'=>[['title'=>'Clasificar libros','person'=>$people4[1]],['title'=>'Ordenar estantes','person'=>$people4[2]]]])['uuid'];
$items4=phase3Ok("$tasks4/$individual4/items?compliance=overdue");
verify(count($items4['rows'])===2,'Se filtran asignaciones vencidas en el servidor.');
verify(count(phase3Ok("$tasks4/$individual4/items?search=QA1212+01")['rows'])===1,'La búsqueda no carga todas las personas.');
verify(phase3Ok("$tasks4/$individual4/assign",'POST',['ids'=>[$people4[2],$people4[3]]])['added']===1,'La operación en lote omite asignaciones duplicadas.');
verify(phase3Ok("$tasks4/$individual4/assign",'POST',['ids'=>[$people4[2],$people4[3]]])['added']===0,'El reenvío de la asignación es idempotente.');
phase3Status(409,"$tasks4/$collab4/assign",'POST',['ids'=>[$people4[3]]]);
$item4=$items4['rows'][0];
phase3Ok("$tasks4/$individual4/state",'POST',['item'=>$item4['uuid'],'state'=>'completada','version'=>$item4['version']]);
phase3Status(409,"$tasks4/$individual4/state",'POST',['item'=>$item4['uuid'],'state'=>'completada','version'=>$item4['version']]);
phase3Ok("$tasks4/$individual4/reopen",'POST',['item'=>$item4['uuid'],'reason'=>'Revisión de inventario']);
verify(phase3Ok("$tasks4/$individual4/items?state=correccion")['rows'][0]['uuid']===$item4['uuid'],'La reapertura conserva la asignación y registra corrección.');
phase3Ok("/api/operations/work/tareas/$individual4/site",'POST',['place'=>'Biblioteca municipal ficticia','public_site'=>1,
    'location'=>['source'=>'manual','latitude'=>25.68,'longitude'=>-100.31]]);
phase3Ok("/api/operations/work/tareas/$collab4/site",'POST',['place'=>'Archivo público ficticio','public_site'=>1,
    'location'=>['source'=>'gps','latitude'=>25.67,'longitude'=>-100.32,'accuracy'=>12]]);
$taskMap4=phase3Ok('/api/operations/work/tareas/map','POST',['ids'=>[$individual4,$collab4]]);
verify($taskMap4['totals']['located']===2 && $taskMap4['points'][0]['place']!==$taskMap4['points'][1]['place'],'Selección de tareas muestra únicamente las sedes registradas.');

$goals4='/api/operations/metas';
$goalBase4=['quantity'=>10,'indicator'=>'Libros catalogados','start'=>'2020-12-12','end'=>date('Y-m-d',strtotime('+1 month'))];
$goal4=phase3Ok($goals4,'POST',['title'=>'QA1212 · Catalogación individual','responsible'=>$people4[1],...$goalBase4])['uuid'];
$parent4=phase3Ok($goals4,'POST',['title'=>'QA1212 · Catalogación colaborativa','mode'=>'general',...$goalBase4])['uuid'];
$part4=phase3Ok($goals4,'POST',['title'=>'QA1212 · Colección infantil','responsible'=>$people4[2],'parent'=>$parent4,...$goalBase4])['uuid'];
foreach ([$goal4,$parent4] as $goalWithSite4) {
    phase3Ok("/api/operations/work/metas/$goalWithSite4/site",'POST',['place'=>'Centro público de catalogación','public_site'=>1,
        'location'=>['source'=>'manual','latitude'=>25.68,'longitude'=>-100.31]]);
}
verify(phase3Ok('/api/operations/work/metas/map','POST',['ids'=>[$goal4,$parent4,$individual4]])['totals']['located']===2,
    'El mapa de metas conserva las sedes propias y excluye referencias de tareas.');
phase3Ok("$goals4/$part4/progress",'POST',['progress'=>6,'reason'=>'Primer conteo']);
verify(phase3Ok("$goals4/$parent4")['progress']===6,'El padre suma aportaciones validadas por sus reglas de registro.');
phase3Ok("$goals4/$part4",'PUT',['state'=>'cancelada']);
verify(phase3Ok("$goals4/$parent4")['progress']===0,'La cancelación excluye el avance de la distribución.');
phase3Ok("$goals4/$part4",'PUT',['state'=>'activa']);
phase3Ok("$goals4/$goal4/progress",'POST',['progress'=>10,'reason'=>'Objetivo registrado']);
$atGoal4=phase3Ok("$goals4/$goal4");
verify($atGoal4['estado']==='activa' && $atGoal4['progress']===10,'Al alcanzar 100 % la meta sigue abierta.');
phase3Ok("$goals4/$goal4/progress",'POST',['progress'=>12,'reason'=>'Dos registros adicionales','version'=>$atGoal4['version']]);
phase3Status(409,"$goals4/$goal4/progress",'POST',['progress'=>11,'reason'=>'Revisión concurrente','version'=>$atGoal4['version']]);
phase3Ok("$goals4/$goal4",'PUT',['state'=>'finalizada','reason'=>'Cierre administrativo explícito']);
verify(phase3Ok("$goals4/$goal4")['progress']===12,'Cerrar conserva el valor superior al objetivo.');
phase3Status(409,"$goals4/$goal4/progress",'POST',['progress'=>9,'reason'=>'Requiere reapertura']);
phase3Ok("$goals4/$goal4",'PUT',['state'=>'activa']);
phase3Ok("$goals4/$goal4/progress",'POST',['progress'=>10,'reason'=>'Recuento definitivo']);
verify(phase3Ok("$goals4/$goal4")['estado']==='activa','La reapertura permite corregir el avance.');
verify(count(phase3Ok("$goals4/$goal4/history")['rows'])>=6,'El historial conserva avances, cierre y reapertura.');

// Dos procesos independientes comparten las versiones y las restricciones de unicidad.
function raceEtapa4(array $jobs): array
{
    global $environment,$oldSurvey;
    $writers = [];
    $start = hrtime(true);
    foreach ($jobs as $job) {
        $writer = proc_open([PHP_BINARY,__DIR__.'/operations-writer.php'],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes,dirname(__DIR__),$environment);
        fwrite($pipes[0],Values::json([...$job,'actor'=>(int) $oldSurvey['creado_por'],'process'=>(int) $oldSurvey['proceso']]));
        fclose($pipes[0]); $writers[] = [$writer,$pipes];
    }
    $results = [];
    foreach ($writers as [$writer,$pipes]) {
        $text = stream_get_contents($pipes[1]);
        $error = stream_get_contents($pipes[2]);
        fclose($pipes[1]); fclose($pipes[2]);
        verify(proc_close($writer)===0,'Conexión concurrente: '.$error);
        $results[] = json_decode($text,true,512,JSON_THROW_ON_ERROR);
    }
    return [$results,round((hrtime(true)-$start)/1e6,2)];
}
[$race4,$measure4['parallel_assign_ms']] = raceEtapa4(array_fill(0,2,['action'=>'task_assign','uuid'=>$individual4,'data'=>['ids'=>[$people4[4],$people4[5]]]]));
verify(array_sum(array_column(array_column($race4,'data'),'added'))===2,'Dos lotes concurrentes no duplican asignaciones.');
$current4 = phase3Ok("$goals4/$part4")['version'];
[$race4,$measure4['parallel_progress_ms']] = raceEtapa4(array_fill(0,2,['action'=>'goal_progress','uuid'=>$part4,
    'data'=>['version'=>$current4,'progress'=>8,'reason'=>'Actualización concurrente']]));
$codes4 = array_column($race4,'status'); sort($codes4);
verify($codes4===[200,409] && phase3Ok("$goals4/$parent4")['progress']===8,'El bloqueo y la versión impiden duplicar aportaciones.');

$other4 = phase3Ok('/api/users','POST',['organization'=>$organizationIds[1],'username'=>'qa1212-externo',
    'password'=>'Clave ficticia QA1212','type'=>2,'name'=>'Cuenta ficticia de otra organización'])['id'];
phase3Ok('/api/users/'.$other4.'/accesses','POST',['process'=>$processIds[1],'type'=>2]);
$phase3Tokens['etapa4-other']=login('etapa4-other','qa1212-externo','Clave ficticia QA1212');
$restricted4=phase3Api("$surveys4/$version1/responses/".$responses4[1],'GET',null,'etapa4-other');
verify(in_array($restricted4['status'],[403,404],true) && !str_contains($restricted4['body'],'Lector QA1212'),'La otra organización no obtiene la captura mediante su referencia.');
$restricted4=phase3Api('/api/operations/work/tareas/map','POST',['ids'=>[$individual4]],'etapa4-other');
verify(in_array($restricted4['status'],[200,403,404],true) && !str_contains($restricted4['body'],'Biblioteca municipal ficticia'),'Un mapa no cruza organizaciones por referencias explícitas.');

$draftSurvey4 = phase3Ok($surveys4,'POST',['title'=>'QA1212 · Evaluación de talleres','questions'=>[$questions4[0]]])['uuid'];
file_put_contents($temporaryDirectory.'/etapa4.json',Values::json([
    'survey'=>$version1,'recent'=>$version2,'anonymous'=>$anonymous4,'draft'=>$draftSurvey4,
    'individual'=>$individual4,'collaborative'=>$collab4,'goal'=>$goal4,'parent'=>$parent4,'person'=>$people4[1],
    'process'=>$processIds[0],'metrics'=>$measure4,
]));
if (in_array('--etapa4-volumen',$argv,true)) require __DIR__.'/etapa4-volume.php';
if (in_array('--etapa7b-ops',$argv,true)) require __DIR__.'/etapa7b-ops.php';
printf("Etapa 4: %d comprobaciones.\n",$checks-$stage4Checks);
