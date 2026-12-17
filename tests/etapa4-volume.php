<?php

use App\Services\Common\{ActorContext,Values};
use App\Services\Operations\{SurveyService,TaskService};

$testActor4 = new ActorContext($stage4Repo);
$surveyService4 = new SurveyService($stage4Repo);
$taskService4 = new TaskService($stage4Repo);
$database4 = $connection->query('SELECT VERSION()')->fetchColumn();
$process4 = (int) $oldSurvey['proceso'];
$actor4 = (int) $oldSurvey['creado_por'];
$samples4 = $stage4Repo->rows('SELECT persona, id FROM personas_procesos WHERE proceso=? ORDER BY id DESC LIMIT 20',[$process4]);
$benchmarks4 = [];
$timed4 = static function(callable $operation) use ($connection): array {
    $status = static fn()=>(int) $connection->query("SHOW SESSION STATUS LIKE 'Questions'")->fetchColumn(1);
    $before = $status();
    memory_reset_peak_usage();
    $start = hrtime(true);
    $result = $operation();
    return [$result,['ms'=>round((hrtime(true)-$start)/1e6,2),'sql'=>$status()-$before-1,'peak_mib'=>round(memory_get_peak_usage(true)/1048576,2)]];
};
foreach ([100,500,1000,3000,10000] as $volume4) {
    $survey4 = phase3Ok($surveys4,'POST',['title'=>'Volumen sintético '.$volume4,'questions'=>[$questions4[0],$questions4[1],$questions4[2]]])['uuid'];
    phase3Ok("$surveys4/$survey4/publish",'POST',[]);
    $task4 = phase3Ok($tasks4,'POST',['title'=>'Subtareas de volumen '.$volume4,'mode'=>'colaborativa','subtasks'=>[['title'=>'Base']]])['uuid'];
    $surveyId4 = (int) $stage4Repo->raw('encuestas',$survey4)['id'];
    $taskId4 = (int) $stage4Repo->raw('tareas',$task4)['id'];
    $questionIds4 = array_column($stage4Repo->rows('SELECT id FROM encuestas_preguntas WHERE encuesta=? ORDER BY id',[$surveyId4]),'id');
    $stage4Repo->transaction(function() use ($connection,$surveyId4,$taskId4,$volume4,$samples4,$actor4,$questionIds4) {
        $capture = $connection->prepare("INSERT INTO encuestas_aplicaciones
            (uuid,encuesta,persona_proceso,aplicado_por,persona_encuestada,capturado_por,modalidad,estado,f_aplicacion,enviada_en)
            VALUES (?,?,?,?,?,?,'asistida','enviada','2020-12-12 12:00:00','2020-12-12 12:00:00')");
        $answer = $connection->prepare('INSERT INTO encuestas_respuestas (aplicacion,pregunta,respuesta) VALUES (?,?,?),(?,?,?),(?,?,?)');
        $item = $connection->prepare("INSERT INTO tareas_subtareas (uuid,tarea,persona,titulo,estado) VALUES (?,?,?,'Subtarea sintética',?)");
        for ($i=0;$i<$volume4;$i++) {
            $person = $samples4[$i%count($samples4)];
            $capture->execute([random_bytes(16),$surveyId4,$person['id'],$actor4,$person['persona'],$actor4]);
            $id = (int) $connection->lastInsertId();
            $answer->execute([$id,$questionIds4[0],'true',$id,$questionIds4[1],'"1"',$id,$questionIds4[2],'["1","2"]']);
            $item->execute([random_bytes(16),$taskId4,$person['persona'],$i%2 === 0 ? 'completada' : 'pendiente']);
        }
    });
    $benchmarks4[$volume4] = $testActor4->run($actor4,$process4,function() use ($timed4,$surveyService4,$taskService4,$stage4Repo,$survey4,$task4,$volume4) {
        [$page,$captureTime] = $timed4(fn()=>$surveyService4->applications($survey4,['limit'=>25,'offset'=>25]));
        verify(count($page['rows'])===25 && $page['indicators']['total']===$volume4,'La captura paginada mantiene el volumen correcto.');
        [, $releaseTime] = $timed4(fn()=>$surveyService4->release($survey4,[]));
        [$result,$resultsTime] = $timed4(fn()=>$surveyService4->results($survey4));
        verify($result['responses']===$volume4,'La publicación de volumen coincide con las capturas almacenadas.');
        [$taskItems,$itemsTime] = $timed4(fn()=>$taskService4->items($task4,['limit'=>25,'offset'=>25]));
        verify(count($taskItems['rows'])===25,'La página de subtareas de volumen conserva su límite.');
        [$detail,$taskTime] = $timed4(fn()=>$taskService4->detail($task4));
        verify($detail['progress']['completed']===$volume4/2,'El indicador de avance coincide con las subtareas completadas.');
        return ['captures'=>$captureTime,'publication'=>$releaseTime,'results'=>$resultsTime,'items'=>$itemsTime,'task'=>$taskTime];
    });
    $requested = phase3Api('/api/exports','POST',['type'=>'encuestas_resultados','format'=>'csv','filters'=>['survey'=>$survey4]]);
    $exportRef = $requested['json']['data']['uuid'];
    $start = hrtime(true);
    runStage4Cli('worker.php',['--type=exportacion','--once']);
    $benchmarks4[$volume4]['worker_csv_ms'] = round((hrtime(true)-$start)/1e6,2);
    verify(request('admin','GET','/api/exports/'.$exportRef.'/download')['status']===200,'Se descarga CSV de volumen.');
}
file_put_contents($temporaryDirectory.'/etapa4-volumen.json',Values::json([
    'engine'=>$database4,'php'=>PHP_VERSION,'volumes'=>$benchmarks4,
    'capture_plan'=>$stage4Repo->rows("EXPLAIN SELECT id FROM encuestas_aplicaciones WHERE encuesta=? AND estado='enviada' ORDER BY id LIMIT 250",[$surveyId4]),
    'task_plan'=>$stage4Repo->rows('EXPLAIN SELECT id FROM tareas_subtareas WHERE tarea=? ORDER BY id LIMIT 25',[$taskId4]),
]));
