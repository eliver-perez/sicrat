<?php

use App\Services\Common\{ActorContext,Values};
use App\Services\Operations\{CaseService,Exports,RecordIndicators,RecordMap,RecordQuery};

$bench5=[];
$query5=new RecordQuery($repo5,'peticiones');
$indicator5=new RecordIndicators($repo5,'peticiones');
$geo5=new RecordMap($repo5,'peticiones');
$caseService5=new CaseService($repo5,'peticiones');
$marker5='QA volumen';
$records5=$repo5->one('SELECT id FROM casos_categorias WHERE uuid=?',[Values::binary($cat5[0])])['id'];
$priority5=$repo5->one("SELECT id FROM tareas_prioridades WHERE codigo='NORMAL'")['id'];
$read5=static function(callable $operation) use ($connection): array {
    $queries=static fn()=>(int)$connection->query("SHOW SESSION STATUS LIKE 'Questions'")->fetchColumn(1);
    $before=$queries();memory_reset_peak_usage();
    $start=hrtime(true);
    $result=$operation();
    return [$result,['ms'=>round((hrtime(true)-$start)/1e6,2),'sql'=>$queries()-$before-1,
        'memory_mib'=>round(memory_get_peak_usage(true)/1048576,2)]];
};
$previous5=0;
foreach ([100,500,1000,3000,10000] as $volume) {
    $repo5->transaction(static function() use ($connection,$previous5,$volume,$records5,$process5,$priority5) {
        $insert=$connection->prepare("INSERT INTO peticiones(uuid,organizacion,proceso,capturado_por,categoria,categoria_id,
            descripcion,titulo,prioridad,estado,fecha,fecha_utc,folio) VALUES (?,1,?,1,'Alumbrado municipal',?,
            'Referencia sintética de biblioteca','QA volumen',?,?,'2026-12-12 09:41:58','2026-12-12 15:41:58',?)");
        $event=$connection->prepare("INSERT INTO operaciones_historial (organizacion,proceso,entidad,registro,usuario,accion,nota,fecha,fecha_utc,estado_resultante,asignacion)
            VALUES (1,?,'peticiones',?,1,?,'Ficticio','2026-12-12 12:41:58','2026-12-12 18:41:58',?,?)");
        $site=$connection->prepare("INSERT INTO operaciones_sedes(entidad,registro,lugar,latitud,longitud,origen_ubicacion,precision_ubicacion,verificacion_ubicacion)
            VALUES ('peticiones',?,'Alameda Central',?,?,'manual','punto','pendiente')");
        for ($index=$previous5;$index<$volume;$index++) {
            $closed=$index%2===0;
            $insert->execute([random_bytes(16),$process5,$records5,$priority5,$closed ? 'cerrada' : 'en_atencion','QA-V-'.$index]);
            $id=(int)$connection->lastInsertId();
            $event->execute([$process5,$id,'reasignar','en_atencion',1]);
            if ($closed) $event->execute([$process5,$id,'solicitar_cierre','cerrada',0]);
            if ($index%4===0) $site->execute([$id,19.43+($index%50)/10000,-99.14+($index%30)/10000]);
        }
    });
    $previous5=$volume;
    $bench5[$volume]=(new ActorContext($repo5))->run(1,$process5,static function() use (
        $query5,$indicator5,$geo5,$caseService5,$repo5,$process5,$case5,$read5,$volume,$cat5,$marker5
    ): array {
        $filters=['search'=>$marker5];
        [$page,$pageTime]=$read5(fn()=>$query5->listing([...$filters,'limit'=>25,'offset'=>25]));
        verify(count($page['rows'])===25,'El volumen conserva páginas de 25 registros.');
        [, $searchTime]=$read5(fn()=>$query5->listing(['search'=>'QA-V-19']));
        [, $filterTime]=$read5(fn()=>$query5->listing(['state'=>'cerrada','category'=>[$cat5[0]],'from'=>'2026-12-12','to'=>'2026-12-12']));
        [$indicators,$indicatorTime]=$read5(fn()=>$indicator5->report($filters,$process5));
        verify($indicators['totals']['records']===$volume && (float)$indicators['times']['resolution_median']===10800.0,
            'Agregación temporal y mediana de duración del volumen.');
        [, $detailTime]=$read5(fn()=>$caseService5->detail($case5));
        [, $historyTime]=$read5(fn()=>$caseService5->history($case5,[]));
        [$map,$mapTime]=$read5(fn()=>$geo5->map([...$filters,'south'=>19.42,'north'=>19.45,'west'=>-99.15,'east'=>-99.12]));
        verify(count($map['points'])===min(600,(int)ceil($volume/4)), 'La consulta de área conserva el límite de 600 puntos.');
        [$count,$exportTime]=$read5(static function() use ($repo5,$process5,$filters) {
            $count=0;
            foreach (Exports::rows($repo5,'peticiones',['process'=>$process5,'organization'=>1,'actor'=>1,'filters'=>$filters]) as $row) $count++;
            return $count;
        });
        verify($count===$volume,'La exportación pagina en lotes sin perder registros.');
        return ['page'=>$pageTime,'search'=>$searchTime,'filter'=>$filterTime,'indicators_series_times'=>$indicatorTime,
            'detail'=>$detailTime,'history'=>$historyTime,'map'=>$mapTime,'export_rows'=>$exportTime];
    });
    $queued=phase3Api('/api/exports','POST',['type'=>'peticiones','format'=>'csv','filters'=>['search'=>$marker5]]);
    verify($queued['status']===202,'Exportación de volumen admitida.');
    $start=hrtime(true);
    runStage5Cli('worker.php',['--type=exportacion','--once']);
    $bench5[$volume]['worker_ms']=round((hrtime(true)-$start)/1e6,2);
    verify(request('admin','GET','/api/exports/'.$queued['json']['data']['uuid'].'/download')['status']===200,'CSV de volumen descargado.');
}
[$planFrom,$planArgs]=$query5->criteria(['search'=>$marker5],$process5,1);
file_put_contents($temporaryDirectory.'/etapa5-volumen.json',json_encode([
    'engine'=>$connection->query('SELECT VERSION()')->fetchColumn(),'php'=>PHP_VERSION,'volumes'=>$bench5,
    'plan'=>$repo5->rows("EXPLAIN SELECT r.id $planFrom ORDER BY r.id DESC LIMIT 25",$planArgs)
],JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR));
