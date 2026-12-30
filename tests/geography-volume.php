<?php
// Ejecución opcional desde la base desechable de Etapa 3.
use OpenSpout\Writer\XLSX\Writer;
use OpenSpout\Common\Entity\Row;

$people51=in_array('--geography-people',$argv,true);
$state51=$repo3->insert("INSERT INTO estados(estado) VALUES('Nuevo León')",[]);
$city51=$repo3->insert("INSERT INTO municipios(estado,municipio) VALUES(?,'Monterrey')",[$state51]);
$repo3->execute("INSERT INTO colonias(municipio,colonia,codigo_postal,normalizado) VALUES (?,'San Bernabé','64100','SAN BERNABE')",[$city51]);
$metric51=['upload'=>0,'review'=>0,'decide'=>0,'worker'=>0];
$serial51=0;
foreach ([11347,1261,1319,323,313,146,267,503,503,503,503,503,503,503,503] as $i51=>$size51) {
    $file51=$temporaryDirectory.'/volumen-'.$i51.'.xlsx';
    $writer51=new Writer();
    $writer51->openToFile($file51);
    $width51=[29,32,34][$i51%3];
    $writer51->addRow(Row::fromValues(array_pad(['Nombre(s)','Apellido paterno','Teléfono 1','Colonia','Código postal'],$width51,'')));
    for ($n51=0;$n51<$size51;$n51++) {
        ++$serial51;
        $writer51->addRow(Row::fromValues(array_pad(['Prueba '.$serial51,'Volumen',(string)(8111000000+$serial51),
            $n51%10===0 ? 'Alta sintética '.($n51%300) : 'COL. SAN BERNABE','64100'],$width51,'')));
    }
    $writer51->close();
    if ($people51) {
        $start51=microtime(true);
        $batch51=apiData(uploadImport('capture',$captureToken,$file51,$organizationIds[0]));
        $path51='/api/person-imports/'.$batch51['id'];
        apiData(request('capture','PUT',$path51.'/mapping',['mapping'=>['name'=>0,'last_name'=>1,'phone'=>2,'neighborhood'=>3,'postal_code'=>4],
            'geography'=>['defaults'=>true,'state'=>$state51,'municipality'=>$city51,'create'=>true,'complete'=>true]],$captureToken));
        $elapsed51=['upload'=>microtime(true)-$start51,'review'=>0,'decide'=>0];
        $after51=0;
        do {
            $start51=microtime(true);
            $preview51=apiData(request('capture','POST',$path51.'/preview',['after'=>$after51],$captureToken));
            $elapsed51['review']+=microtime(true)-$start51;
            $after51=$preview51['next_after'];
        } while (!$preview51['review_complete']);
        $start51=microtime(true);
        $summary51=finishImport($batch51['id'],$captureToken);
        $elapsed51['worker']=microtime(true)-$start51;
        verify($summary51['nuevo']===$size51,json_encode($summary51));
    } else {
        $event51=$build('Volumen '.$i51,$type,['administrative'=>1]);
        $start51=microtime(true);
        $base51=$eventsPath.'/'.$event51.'/imports';
        $batch51=etapa3File($base51.'/upload',$file51);
        $path51=$base51.'/'.$batch51['id'];
        etapa3Json($path51.'/configure','POST',['mapping'=>['name'=>0,'last_name'=>1,'phone'=>2,'neighborhood'=>3,'postal_code'=>4],
            'geography'=>['defaults'=>true,'state'=>$state51,'municipality'=>$city51,'create'=>true,'complete'=>true]]);
        $elapsed51=['upload'=>microtime(true)-$start51,'review'=>0,'decide'=>0];
        for ($after51=0;$after51<$size51;$after51+=100) {
            $start51=microtime(true);
            $preview51=etapa3Json($path51.'/review','POST',['after'=>$after51]);
            $elapsed51['review']+=microtime(true)-$start51;
            $choices51=[];
            foreach ($preview51['rows'] as $row51) {
                verify($row51['review']['kind']==='nueva',json_encode($row51['review']));
                $choices51[]=['row'=>$row51['row'],'action'=>'new'];
            }
            $start51=microtime(true);
            etapa3Json($path51.'/decide','POST',['rows'=>$choices51]);
            $elapsed51['decide']+=microtime(true)-$start51;
        }
        $start51=microtime(true);
        etapa3Json($path51.'/confirm','POST',['state'=>'asistio']);
        for ($tries51=0;$tries51<250;$tries51++) {
            if (!$worker->run(30,45,'eventos_importacion')) break;
        }
        $elapsed51['worker']=microtime(true)-$start51;
        $summary51=phase3Ok($path51.'/results')['summary'];
        verify($summary51['created']===$size51 && $summary51['attended']===$size51,json_encode($summary51));
    }
    $addresses51=$repo3->one("SELECT COUNT(*) n FROM personas_domicilios d JOIN personas p ON d.persona=p.id
        WHERE p.paterno='Volumen' AND d.colonia IS NOT NULL AND d.municipio=?",[$city51]);
    verify($addresses51['n']==$serial51,'Domicilios completos por archivo');
    foreach ($elapsed51 as $key51=>$seconds51) $metric51[$key51]+=$seconds51;
    echo 'CP51 '.$size51.' '.json_encode($elapsed51).PHP_EOL;
}
verify($repo3->one('SELECT COUNT(*) n FROM colonias WHERE municipio=?',[$city51])['n']==31,'Altas únicas reutilizadas entre archivos.');
echo 'Total '.$serial51.' '.json_encode($metric51).PHP_EOL;
