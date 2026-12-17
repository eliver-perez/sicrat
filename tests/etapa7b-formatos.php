<?php

declare(strict_types=1);

use App\Repositories\CommonRepository;
use App\Services\Common\ExportService;
use App\Services\Common\PrivateStorage;
use App\Services\Common\Values;
use App\Services\Operations\OperationalTime;

if (isset($phase6Start)===isset($stage4Checks)) {
    throw new RuntimeException('Usa --etapa7b-formatos con --phase6 o --etapa4 en corridas separadas.');
}

$reportChecks = $checks;
$reportRepository = new CommonRepository($connection);
$reportService = new ExportService($reportRepository,storage:new PrivateStorage($temporaryDirectory.'/private'));
$reportCases = [];

if (isset($phase6Start)) {
    phase6Api('/api/auth/election','POST',['process'=>$phase5ElectionUuid]);
    $dayFilter = ['desde'=>$effectiveDay6,'hasta'=>$effectiveDay6];
    $expenseReport = phase6Api('gastos','POST',[
        ...$expenseData,'concepto'=>'Gasto de corte bisiesto','fecha_operacion'=>$effectiveDay6,'autorizar'=>0,
    ]);
    $advanceReport = phase6Api('anticipos','POST',[
        'beneficiario'=>$personWithoutAccount,'concepto'=>'Anticipo de corte bisiesto','monto'=>'20.00','vence'=>$effectiveDay6,
    ]);
    $budgetReport = phase6Api('presupuestos/'.$phase6Budget);
    $incomeReport = phase6Api('ingresos/'.$promised);
    $cashReport = phase6Api('cash-flow?'.http_build_query($dayFilter));
    $stockReport = phase6Api('stocks')['rows'][0];
    $reportCases = [
        'finanzas_presupuestos'=>[[],['Folio'=>$budgetReport['folio'],'Inicio'=>$budgetReport['inicio'],
            'Fin'=>$budgetReport['fin'],'Presupuestado'=>$budgetReport['presupuestado']]],
        'finanzas_gastos'=>[$dayFilter,['Folio'=>$expenseReport['folio'],'Fecha'=>$effectiveDay6,'Monto'=>$expenseReport['monto']]],
        'finanzas_pagos'=>[$dayFilter,['Folio'=>$paymentDetail['folio'],'Fecha'=>$effectiveDay6,'Monto'=>$paymentDetail['monto']]],
        'finanzas_ingresos'=>[$dayFilter,['Folio'=>$incomeReport['folio'],'Fecha'=>$effectiveDay6,'Monto'=>$incomeReport['monto']]],
        'finanzas_anticipos'=>[[],['Folio'=>$advanceReport['folio'],'Vencimiento'=>$effectiveDay6]],
        'finanzas_reembolsos'=>[[],['Concepto'=>'Reembolso solicitado','Autorizado'=>'80.00','Pagado'=>'80.00']],
        'finanzas_aportaciones'=>[[],['Concepto'=>'Carpetas donadas','Cantidad'=>'3.000']],
        'inventario_articulos'=>[[],['Código'=>'CAR-001','Artículo'=>'Carpeta administrativa']],
        'inventario_almacenes'=>[[],['Almacén'=>'Almacén principal']],
        'inventario_movimientos'=>[$dayFilter,['Folio'=>$entryDetail['folio'],'Fecha'=>$effectiveDay6,'Cantidad'=>$entryDetail['cantidad']]],
        'finanzas_flujo'=>[$dayFilter,['Ingresos recibidos'=>$cashReport['ingresos_recibidos'],'Flujo neto'=>$cashReport['flujo']]],
        'inventario_existencias'=>[[],['Código'=>$stockReport['codigo'],'Almacén'=>$stockReport['almacen'],
            'Existencia'=>$stockReport['cantidad'],'Valor administrativo'=>$stockReport['valor']]],
    ];
}
if (isset($stage4Checks)) {
    phase3Ok('/api/auth/election','POST',['process'=>$processIds[0]]);
    $taskReport = phase3Ok('/api/operations/tareas','POST',[
        'title'=>'Tarea de corte bisiesto','start'=>'2024-02-28 12:15:00','deadline'=>'2024-02-29 23:45:00',
        'assignees'=>[$people4[1]],
    ])['uuid'];
    $taskReport = phase3Ok('/api/operations/tareas/'.$taskReport);
    $goalReport = phase3Ok('/api/operations/metas','POST',[
        'title'=>'Meta de corte bisiesto','start'=>'2024-02-28','end'=>'2024-02-29','mode'=>'general','quantity'=>2,
    ])['uuid'];
    $goalReport = phase3Ok('/api/operations/metas/'.$goalReport);
    $publishedReport = phase3Ok($surveys4.'/'.$version1.'/results')['periods'][0];
    $periodFilter = ['from'=>'2024-02-29','to'=>'2024-02-29'];
    $reportCases = [
        'tareas'=>[[...$periodFilter,'search'=>'Tarea de corte bisiesto'],
            ['Título'=>'Tarea de corte bisiesto','Inicio'=>$taskReport['fecha_inicio'],'Fecha límite'=>$taskReport['fecha_limite']]],
        'metas'=>[[...$periodFilter,'search'=>'Meta de corte bisiesto'],
            ['Título'=>'Meta de corte bisiesto','Inicio'=>$goalReport['fecha_inicio'],'Fin'=>$goalReport['fecha_fin'],'Avance'=>0]],
        'encuestas_resultados'=>[['survey'=>$version1],['Desde'=>$publishedReport['from'],'Hasta'=>$publishedReport['to']]],
    ];
}

$reportDirectory = $temporaryDirectory.'/etapa7b-formatos';
mkdir($reportDirectory,0700);
$reportManifest = [];
foreach ($reportCases as $type=>[$filters,$expected]) {
    foreach (['csv','xlsx','pdf'] as $format) {
        $request = phase3Api('/api/exports','POST',['type'=>$type,'format'=>$format,'filters'=>$filters]);
        verify($request['status']===202,'Solicitud de '.$type.' '.$format.' aceptada.');
        $uuid = $request['json']['data']['uuid'];
        $exportId = (int)$reportRepository->one('SELECT id FROM exportaciones WHERE uuid=?',[Values::binary($uuid)])['id'];
        $reportService->generate($exportId);
        $download = request('admin','GET','/api/exports/'.$uuid.'/download');
        verify($download['status']===200,'Descarga autorizada de '.$type.' '.$format.' (' . $download['status'] . ').');
        $record = $reportRepository->one('SELECT e.fecha_utc,e.generada_utc,e.expira_utc,a.registro_utc archivo_utc
            FROM exportaciones e JOIN archivos a ON a.id=e.archivo WHERE e.id=?',[$exportId]);
        verify($record['fecha_utc']<=$record['generada_utc'] && $record['generada_utc']<=$record['archivo_utc']
            && OperationalTime::fromUtc($record['expira_utc'])->getTimestamp()
                - OperationalTime::fromUtc($record['fecha_utc'])->getTimestamp()===604800,
            'Solicitud, generación y archivo están ordenados y el TTL es de siete días absolutos.');
        $file = "$type.$format";
        file_put_contents("$reportDirectory/$file",$download['body']);
        $reportManifest[$file] = ['expected'=>$expected,'generated_utc'=>OperationalTime::iso($record['generada_utc']),
            'sha256'=>hash('sha256',$download['body'])];
    }
}
file_put_contents("$reportDirectory/manifiesto.json",json_encode($reportManifest,JSON_THROW_ON_ERROR|JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE));
echo 'Etapa 7B formatos: '.($checks-$reportChecks)." comprobaciones HTTP/BD.\n";
