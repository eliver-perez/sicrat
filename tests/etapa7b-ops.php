<?php

declare(strict_types=1);

use App\Core\HttpError;
use App\Services\Common\ActorContext;
use App\Services\Common\Values;
use App\Services\Operations\{ActivitySeries,Exports,GoalService,OperationalTime,SurveyService,TaskService,WorkMap};

$beforeOps = $checks;
$zoneBefore = $_ENV['APP_TIMEZONE'] ?? null;
try {
    (new ActorContext($stage4Repo))->run((int)$oldSurvey['creado_por'],(int)$oldSurvey['proceso'],
        function () use ($stage4Repo,$people4,$oldSurvey,$questions4) {
            $_ENV['APP_TIMEZONE'] = 'America/Matamoros';
            $tasks = new TaskService($stage4Repo);
            $created = $tasks->create(['title'=>'Serie ficticia de cambio estacional','assignees'=>[$people4[1]],
                'start'=>'2027-03-13 02:30:00','deadline'=>'2027-03-13 03:30:00',
                'recurrence'=>['frequency'=>'diario','until'=>'2027-03-14']]);
            $series = $stage4Repo->raw('tareas',$created['uuid']);
            $key = hash('sha256','tarea:'.$series['id'].':2027-03-14');
            $_ENV['APP_TIMEZONE'] = 'UTC';
            $tasks->schedule(OperationalTime::fromUtc('2027-03-14 05:59:59'));
            verify($stage4Repo->one('SELECT id FROM trabajos WHERE idempotencia=?',[$key])===null,
                'La serie conserva el día de su zona aunque la zona operativa ya cambió de fecha.');
            $midnight = OperationalTime::fromUtc('2027-03-14 06:00:00');
            $tasks->schedule($midnight);
            verify($stage4Repo->one('SELECT id FROM trabajos WHERE idempotencia=?',[$key])!==null,'El scheduler encola al llegar al día en la zona de la serie.');
            $tasks->recur((int)$series['id'],'2027-03-14',$midnight);
            $child = $stage4Repo->one('SELECT id,zona_programacion,fecha_inicio,fecha_limite,inicio_programado_utc,limite_utc,registro_utc
                FROM tareas WHERE serie_recurrente=? AND ocurrencia=?',[$series['id'],'2027-03-14']);
            verify($child['zona_programacion']==='America/Matamoros' && $child['fecha_inicio']==='2027-03-14 03:30:00'
                && $child['fecha_limite']==='2027-03-14 04:30:00' && $child['inicio_programado_utc']==='2027-03-14 08:30:00'
                && $child['limite_utc']==='2027-03-14 09:30:00','La ocurrencia desplaza el intervalo civil al cruzar una hora inexistente.');
            $item = $stage4Repo->one('SELECT uuid,registro_utc FROM tareas_asignaciones WHERE tarea=?',[$child['id']]);
            verify($item['registro_utc']===$child['registro_utc'],'Una asignación inicial comparte la marca de creación de la tarea.');
            $uuid = Values::uuidText($stage4Repo->raw('tareas',(int)$child['id'])['uuid']);
            $tasks->state($uuid,['item'=>Values::uuidText($item['uuid']),'state'=>'completada']);
            $detail = $tasks->detail($uuid);
            verify($detail['finalizacion_utc']===$detail['items']['rows'][0]['completada_utc']
                && $detail['finalizacion_utc']===$tasks->history($uuid,['limit'=>1])['rows'][0]['fecha_utc'],
                'La finalización de tarea, la asignación y el historial comparten el instante.');
            $tasks->update($uuid,['deadline'=>'2027-03-14 06:15:00']);
            $task = $tasks->detail($uuid);
            $taskPeriod = ['search'=>'Serie ficticia de cambio estacional','from'=>'2027-03-14','to'=>'2027-03-14'];
            $taskList = array_column($tasks->listing($taskPeriod)['rows'],null,'uuid')[$uuid];
            $taskMap = (new WorkMap($stage4Repo,'tareas'))->choices(['ids'=>[$uuid]])['rows'][0];
            $taskExport = iterator_to_array(Exports::rows($stage4Repo,'tareas',[
                'process'=>(int)$oldSurvey['proceso'],'organization'=>(int)$oldSurvey['organizacion'],
                'actor'=>(int)$oldSurvey['creado_por'],'filters'=>$taskPeriod,
            ]));
            verify($task['limite_utc']==='2027-03-14T11:15:00Z'
                && $task['zona_programacion']==='America/Matamoros'
                && $taskList['limite_utc']===$task['limite_utc']
                && $taskList['limite']===$taskMap['fin']
                && count($taskExport)===1 && $taskExport[0]['fecha_limite']===$taskMap['fin']
                && $task['actualizacion_utc']===$tasks->history($uuid,['limit'=>1])['rows'][0]['fecha_utc'],
                'La reprogramación usa la zona guardada y coincide en listado, detalle, mapa, historial y exportación.');

            $_ENV['APP_TIMEZONE'] = 'America/Matamoros';
            $surveys = new SurveyService($stage4Repo);
            $hourly = $surveys->create(['title'=>'Frecuencia absoluta ficticia','questions'=>[$questions4[0]],'frequency'=>'multiple',
                'unit'=>'horas','start'=>'2027-03-14 00:30:00','end'=>'2027-03-14 05:00:00'])['uuid'];
            $daily = $surveys->create(['title'=>'Frecuencia civil ficticia','questions'=>[$questions4[0]],'frequency'=>'multiple','unit'=>'dias'])['uuid'];
            $surveys->publish($hourly,[]);
            $surveys->publish($daily,[]);
            $_ENV['APP_TIMEZONE'] = 'UTC';
            $survey = $surveys->detail($hourly);
            verify($survey['zona_vigencia']==='America/Matamoros' && $survey['inicio_utc']==='2027-03-14T06:30:00Z'
                && $survey['fin_utc']==='2027-03-14T10:00:00Z','La vigencia de la encuesta conserva sus dos límites al cambiar de zona.');
            $answer = ['person'=>$people4[1],'answers'=>['uso'=>true]];
            $first = $surveys->answer($hourly,$answer,OperationalTime::fromUtc('2027-03-14 07:30:00'));
            try {
                $surveys->answer($hourly,$answer,OperationalTime::fromUtc('2027-03-14 08:29:59'));
                verify(false,'La hora absoluta aún no transcurrió.');
            } catch (HttpError $e) {
                verify($e->statusCode===409,'El salto estacional no adelanta una frecuencia por horas.');
            }
            $second = $surveys->answer($hourly,$answer,OperationalTime::fromUtc('2027-03-14 08:30:00'));
            verify($surveys->response($hourly,$first['uuid'])['envio_utc']==='2027-03-14T07:30:00Z'
                && $surveys->response($hourly,$second['uuid'])['envio_utc']==='2027-03-14T08:30:00Z','Se admite el segundo envío exactamente al cumplirse la hora.');
            $surveys->answer($daily,$answer,OperationalTime::fromUtc('2027-03-13 18:00:00'));
            $next = $surveys->answer($daily,$answer,OperationalTime::fromUtc('2027-03-14 17:00:00'));
            verify($surveys->response($daily,$next['uuid'])['envio_utc']==='2027-03-14T17:00:00Z',
                'Un día de calendario puede abarcar 23 horas durante el horario estacional.');
            $version = $surveys->newVersion($hourly,['title'=>'Vigencia versionada ficticia'])['uuid'];
            $surveys->update($version,['end'=>'2027-03-14 06:15:00']);
            $surveys->publish($version,[]);
            $surveys->administer($version,['state'=>'archivada','end'=>'2027-03-14 07:15:00']);
            $archived = $surveys->detail($version);
            $versionHistory = array_column($surveys->history($version,['limit'=>10])['rows'],'fecha_utc','accion');
            $archivedMap = (new WorkMap($stage4Repo,'encuestas'))->choices(['ids'=>[$version]])['rows'][0];
            verify($archived['zona_vigencia']==='America/Matamoros'
                && $archived['inicio_utc']===$survey['inicio_utc']
                && $archived['fin_utc']==='2027-03-14T12:15:00Z'
                && $archived['fin']===$archivedMap['fin']
                && $archived['archivada_utc']===$versionHistory['administrar_periodo']
                && $archived['publicada_utc']===$versionHistory['publicar'],
                'La versión, su publicación y el archivo conservan zona y límites con marcas técnicas separadas.');
            $surveys->administer($version,['state'=>'publicada']);
            $surveyList = array_column($surveys->listing(['search'=>'Vigencia versionada ficticia'])['rows'],null,'uuid')[$version];
            verify($surveys->detail($version)['archivada_utc']===null && $surveyList['fin']===$archivedMap['fin']
                && $surveyList['fin_utc']===$archived['fin_utc']
                && $surveys->detail($hourly)['fin_utc']===$survey['fin_utc'],
                'Reabrir la versión limpia el instante de archivo y conserva los límites de ambas versiones.');

            $_ENV['APP_TIMEZONE'] = 'America/Matamoros';
            $identified = $surveys->create(['title'=>'Cohorte identificada ficticia','questions'=>[$questions4[0]]])['uuid'];
            $anonymous = $surveys->create(['title'=>'Cohorte anónima ficticia','privacy'=>'anonima',
                'questions'=>[$questions4[0]]])['uuid'];
            $surveys->publish($identified,[]);
            $surveys->publish($anonymous,[]);
            $_ENV['APP_TIMEZONE'] = 'UTC';
            $monthBoundary = OperationalTime::fromUtc('2027-04-01 04:30:00');
            foreach (array_slice($people4,0,10) as $person) {
                $surveys->answer($identified,[...$answer,'person'=>$person],$monthBoundary);
                $surveys->answer($anonymous,['submission'=>Values::uuid(),'answers'=>$answer['answers']],$monthBoundary);
            }
            foreach ([$identified,$anonymous] as $uuid) {
                $surveys->release($uuid,[]);
                $publication = $surveys->results($uuid);
                verify($publication['responses']===10 && array_column($publication['periods'],'from')===['2027-03-01'],
                    'La cohorte publicada usa el mes de la zona guardada de la encuesta.');
                $surveyId = $stage4Repo->raw('encuestas',$uuid)['id'];
                $event = $stage4Repo->one("SELECT id,fecha_utc FROM operaciones_historial
                    WHERE entidad='encuestas' AND registro=? AND accion='publicar_resultados'",[$surveyId]);
                verify($publication['published_at_utc']===OperationalTime::iso($event['fecha_utc']),
                    'La publicación expone el mismo instante UTC que su historial.');
                $stage4Repo->execute("UPDATE operaciones_historial SET fecha='2020-01-02 03:04:05',fecha_utc=NULL WHERE id=?",[$event['id']]);
                $historic = $surveys->results($uuid);
                verify($historic['published_at']==='2020-01-02 03:04:05' && $historic['published_at_utc']===null
                    && $historic['periods']===$publication['periods'],
                    'La publicación histórica conserva la marca civil y su cohorte congelada.');
            }

            $stage4Repo->execute("UPDATE tareas SET f_finalizacion='2027-04-01 04:30:00',finalizacion_utc='2027-04-01 04:30:00'
                WHERE id=?",[$child['id']]);
            $_ENV['APP_TIMEZONE'] = 'America/Matamoros';
            $goals = new GoalService($stage4Repo);
            $goalTemplate = ['title'=>'Corte ficticio de metas','origin'=>'automatica','mode'=>'general',
                'indicator'=>'tareas_completadas','quantity'=>1];
            $march = $goals->create([...$goalTemplate,'start'=>'2027-03-30','end'=>'2027-03-31'])['uuid'];
            $april = $goals->create([...$goalTemplate,'start'=>'2027-04-01','end'=>'2027-04-01'])['uuid'];
            $goalProgress = array_column($goals->listing(['search'=>$goalTemplate['title']])['rows'],'progress','uuid');
            verify($goalProgress[$march]===1 && $goalProgress[$april]===0 && $goals->detail($march)['progress']===1
                && $goals->detail($april)['progress']===0,'Detalle y listado cuentan la tarea completada en el día civil de la meta.');
            $dateFilter = ['from'=>'2027-03-31','to'=>'2027-03-31'];
            $export = iterator_to_array(Exports::rows($stage4Repo,'metas',[
                'process'=>(int)$oldSurvey['proceso'],'organization'=>(int)$oldSurvey['organizacion'],
                'actor'=>(int)$oldSurvey['creado_por'],'filters'=>[...$dateFilter,'search'=>$goalTemplate['title']],
            ]));
            verify(count($export)===1 && $export[0]['avance']===1 && $export[0]['fecha_inicio']==='2027-03-30',
                'La exportación conserva el avance y selecciona la meta cuyo periodo abarca el día filtrado.');
            $stage4Repo->execute("UPDATE metas SET fecha='2027-04-01 04:30:00',fecha_utc=IF(uuid=?,'2027-04-01 04:30:00',NULL)
                WHERE uuid IN (?,?)",[Values::binary($march),Values::binary($march),Values::binary($april)]);
            $goalDates = array_column($goals->listing(['search'=>$goalTemplate['title']])['rows'],null,'uuid');
            verify($goalDates[$march]['fecha']==='2027-03-30' && $goalDates[$april]['fecha']==='2027-04-01'
                && ($goalDates[$march]['fecha_registro'] ?? null)==='2027-03-31 23:30:00'
                && ($goalDates[$march]['fecha_utc'] ?? null)===$goals->detail($march)['fecha_utc']
                && ($goalDates[$april]['fecha_registro'] ?? null)==='2027-04-01 04:30:00'
                && array_key_exists('fecha_utc',$goalDates[$april]) && $goalDates[$april]['fecha_utc']===null,
                'El listado de Metas presenta el alta canónica como el detalle y conserva la marca histórica.');
        });
    $_ENV['APP_TIMEZONE'] = 'UTC';
    $connection->exec('CREATE TEMPORARY TABLE tiempo_de_prueba (civil DATETIME NOT NULL, instante DATETIME NULL)');
    try {
        $connection->exec("INSERT INTO tiempo_de_prueba VALUES ('2027-06-30 18:00:00',NULL),('2027-06-30 18:00:00','2027-07-01 00:00:00')");
        $activity = new ActivitySeries($stage4Repo);
        $monthly = $activity->monthlyForSource('FROM tiempo_de_prueba WHERE 1=1',[],'civil','instante','2027-06-30','2027-07-01');
        $daily = $activity->dailyForSource('FROM tiempo_de_prueba WHERE 1=1',[],'civil','instante',OperationalTime::calendarBoundary('2027-06-30'),2);
        verify($monthly===[['label'=>'2027-06','value'=>1],['label'=>'2027-07','value'=>1]]
            && array_column($daily,'value')===[1,1],'Las series diaria y mensual comparten los límites UTC y civiles de los mismos registros.');
    } finally { $connection->exec('DROP TEMPORARY TABLE tiempo_de_prueba'); }
} finally {
    if ($zoneBefore === null) unset($_ENV['APP_TIMEZONE']);
    else $_ENV['APP_TIMEZONE'] = $zoneBefore;
}
echo 'Etapa 7B: '.($checks-$beforeOps)." comprobaciones de recurrencia, vigencia, frecuencia y periodos.\n";
