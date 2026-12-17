<?php

use App\Services\Statistics\Service;
use App\Repositories\CommonRepository;

// Sólo se invoca desde la base temporal de integration.php. Carga incremental y ficticia.
$connection->exec('CREATE TABLE stage6_digits (n INT PRIMARY KEY)');
$connection->exec('INSERT INTO stage6_digits VALUES (0),(1),(2),(3),(4),(5),(6),(7),(8),(9)');
$connection->exec('CREATE TEMPORARY TABLE stage6_sequence (n INT PRIMARY KEY)');
$connection->exec('INSERT INTO stage6_sequence
    SELECT 1+a.n+10*b.n+100*c.n+1000*d.n+10000*e.n FROM stage6_digits a
    CROSS JOIN stage6_digits b CROSS JOIN stage6_digits c CROSS JOIN stage6_digits d CROSS JOIN stage6_digits e');
$seed = $connection->prepare("INSERT INTO peticiones
    (uuid,organizacion,proceso,persona,capturado_por,categoria,descripcion,prioridad,estado,responsable,fecha,folio,fecha_utc)
    SELECT UNHEX(MD5(CONCAT('stage6-volume-',n))),1,?,?,1,'Servicios sintéticos','Registro ficticio de volumen',
    (n MOD 4)+1,CASE WHEN n MOD 4=0 THEN 'cerrada' WHEN n MOD 3=0 THEN 'en_atencion' ELSE 'abierta' END,
    ?,DATE_SUB(CURRENT_DATE,INTERVAL (n MOD 360) DAY),CONCAT('VOL6-',n),
    DATE_SUB(UTC_TIMESTAMP(),INTERVAL (n MOD 360) DAY)
    FROM stage6_sequence WHERE n>? AND n<=?");
$history = $connection->prepare("INSERT INTO operaciones_historial
    (organizacion,proceso,entidad,registro,usuario,accion,nota,fecha,fecha_utc,estado_resultante)
    SELECT r.organizacion,r.proceso,'peticiones',r.id,1,'solicitar_cierre','Transición sintética',
    DATE_ADD(r.fecha,INTERVAL 6 HOUR),DATE_ADD(r.fecha_utc,INTERVAL 6 HOUR),'cerrada'
    FROM stage6_sequence n JOIN peticiones r ON r.uuid=UNHEX(MD5(CONCAT('stage6-volume-',n.n)))
    WHERE r.organizacion=1 AND r.proceso=? AND r.estado='cerrada' AND n.n>? AND n.n<=?");
$ref=static function(string $table,string $uuid) use($connection): int {
    $stmt=$connection->prepare("SELECT id FROM $table WHERE uuid=?");
    $stmt->execute([App\Services\Common\Values::binary($uuid)]);
    return (int)$stmt->fetchColumn();
};
$bankId=$ref('finanzas_cuentas',$bank);
$incomeCategoryId=$ref('finanzas_categorias',$incomeCategory);
$productId=$ref('inventario_articulos',$stockProduct);
$warehouseId=$ref('inventario_almacenes',$warehouse);
$volumeIncome=$connection->prepare("INSERT INTO finanzas_ingresos
    (uuid,organizacion,proceso,creado_por,fecha,folio,estado,categoria,concepto,fuente,monto,cuenta,fecha_operacion)
    SELECT UNHEX(MD5(CONCAT('vol6income-',n))),1,?,1,NOW(),CONCAT('VOL6-I-',n),'recibido',?,'Ingreso ficticio de volumen',
        'Ensayo',1.13,?,DATE_SUB(CURRENT_DATE,INTERVAL (n MOD 360) DAY)
    FROM stage6_sequence WHERE n>? AND n<=?");
$volumeCash=$connection->prepare("INSERT INTO finanzas_caja (organizacion,proceso,cuenta,tipo,registro,signo,monto,fecha,usuario)
    SELECT e.organizacion,e.proceso,e.cuenta,'ingreso',e.id,1,e.monto,e.fecha_operacion,1 FROM stage6_sequence n
    JOIN finanzas_ingresos e ON e.uuid=UNHEX(MD5(CONCAT('vol6income-',n.n))) WHERE n.n>? AND n.n<=?");
$volumeInventory=$connection->prepare("INSERT INTO inventario_movimientos
    (uuid,organizacion,proceso,creado_por,fecha,folio,estado,articulo,almacen,tipo,cantidad,valor,operacion,idempotencia,motivo,fecha_operacion)
    SELECT UNHEX(MD5(CONCAT('vol6stock-',n))),1,?,1,NOW(),CONCAT('VOL6-S-',n),'aplicado',?,?,'entrada',1.000,0.00,
        UNHEX(MD5(CONCAT('vol6operation-',n))),CONCAT('vol6stock-',n),'Volumen ficticio',DATE_SUB(CURRENT_DATE,INTERVAL (n MOD 360) DAY)
    FROM stage6_sequence WHERE n>? AND n<=?");
$volumePersons=$connection->prepare("INSERT INTO personas(uuid,codigo_persona,organizacion,seccion,nombre,registrado_por,f_registro)
    SELECT UNHEX(MD5(CONCAT('vol6person-',n))),CONCAT('QV',LPAD(n,8,'0')),1,1,'Ficha sintética',1,
        DATE_SUB(CURRENT_DATE,INTERVAL (n MOD 360) DAY) FROM stage6_sequence WHERE n>? AND n<=?");
$volumeMembership=$connection->prepare("INSERT INTO personas_procesos(persona,proceso,activo,f_registro)
    SELECT p.id,?,1,p.f_registro FROM stage6_sequence n JOIN personas p ON p.uuid=UNHEX(MD5(CONCAT('vol6person-',n.n)))
    WHERE n.n>? AND n.n<=?");
class Stage6MeasuresPDO extends PDO {
    public float $ms = 0;
    public int $queries = 0;
    public function __construct(string $dsn,string $user,string $password,array $options) {
        parent::__construct($dsn,$user,$password,$options);
        $this->setAttribute(PDO::ATTR_STATEMENT_CLASS,[Stage6MeasuresStatement::class,[$this]]);
    }
}
class Stage6MeasuresStatement extends PDOStatement {
    protected function __construct(private Stage6MeasuresPDO $metrics) {}
    public function execute(?array $params=null): bool {
        $start=hrtime(true);
        try {return parent::execute($params);} finally {
            $this->metrics->queries++;
            $this->metrics->ms+=(hrtime(true)-$start)/1e6;
        }
    }
}
$dsn='mysql:host='.env('DB_HOST').';port='.env('DB_PORT').';dbname='.$databaseName.';charset=utf8mb4';
$meter=new Stage6MeasuresPDO($dsn,env('DB_USERNAME'),env('DB_PASSWORD'),[
    PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false
]);
$prior=0;
$results=[];
foreach ([100,1000,3000,10000,25000,50000,100000] as $size) {
    $seed->execute([$dashboardProcess,$personA,$personA,$prior,$size]);
    $history->execute([$dashboardProcess,$prior,$size]);
    $smallPrior=intdiv($prior,10);
    $smallSize=intdiv($size,10);
    $volumeIncome->execute([$dashboardProcess,$incomeCategoryId,$bankId,$smallPrior,$smallSize]);
    $volumeCash->execute([$smallPrior,$smallSize]);
    $volumeInventory->execute([$dashboardProcess,$productId,$warehouseId,$smallPrior,$smallSize]);
    $volumePersons->execute([$smallPrior,$smallSize]);
    $volumeMembership->execute([$dashboardProcess,$smallPrior,$smallSize]);
    $prior=$size;
    $result=['cases'=>$size,'histories'=>intdiv($size,4),'additional_each'=>$smallSize,'samples'=>[]];
    $_SESSION=['SICRAT_ID'=>1,'SICRAT_ORGANIZATION_PROCESS_ID'=>$dashboardProcess];
    $analytics=new Service(new CommonRepository($meter));
    foreach (['overview','care','quality','territory','finance','inventory','dashboard'] as $section) {
        $samples=[];
        for ($i=0;$i<3;$i++) {
            gc_collect_cycles();
            memory_reset_peak_usage();
            $start=hrtime(true);
            $meter->queries=0;$meter->ms=0;
            $data=match ($section) {
                'dashboard'=>(new App\Services\Dashboard\Summary(new CommonRepository($meter)))->get(),
                'finance'=>$analytics->report('resources',['period'=>'all','source'=>'finanzas'],false),
                'inventory'=>$analytics->report('resources',['period'=>'all','source'=>'inventario'],false),
                default=>$analytics->report($section,['period'=>'all'],$section==='territory')
            };
            $samples[]=['backend_ms'=>round((hrtime(true)-$start)/1e6,3),'sql_execute_ms'=>round($meter->ms,3),
                'queries'=>$meter->queries,'bytes'=>strlen(json_encode($data)),'memory_bytes'=>memory_get_peak_usage(true)];
        }
        usort($samples,static fn($a,$b)=>$a['backend_ms']<=>$b['backend_ms']);
        $result['samples'][$section]=['median'=>$samples[1],'min_ms'=>$samples[0]['backend_ms'],'max_ms'=>$samples[2]['backend_ms']];
    }
    $_SESSION=[];
    $results[]=$result;
    echo 'Volumen '.$size.' casos · mediana de atención '.$result['samples']['care']['median']['backend_ms']." ms\n";
}
$concurrent=[];
$children=[];
for ($index=0;$index<3;$index++) {
    $child=proc_open([PHP_BINARY,__DIR__.'/etapa6-load.php',(string)$dashboardProcess],
        [0=>['pipe','r'],1=>['pipe','w'],2=>STDERR],$loadPipes,dirname(__DIR__),$environment);
    fclose($loadPipes[0]);
    $children[]=[$child,$loadPipes[1]];
}
foreach ($children as [$child,$stream]) {
    $concurrent[]=json_decode(stream_get_contents($stream),true,512,JSON_THROW_ON_ERROR);
    fclose($stream);
    verify(proc_close($child)===0,'Lectura concurrente de atención.');
}
$plan=$connection->query('EXPLAIN SELECT COUNT(*) FROM peticiones WHERE organizacion=1 AND proceso='.(int)$dashboardProcess
    ." AND fecha>=CURRENT_DATE-INTERVAL 30 DAY")->fetchAll(PDO::FETCH_ASSOC);
file_put_contents($temporaryDirectory.'/etapa6-volumen.json',json_encode([
    'engine'=>$connection->query('SELECT VERSION()')->fetchColumn(),'scenario'=>'Peticiones de una elección y un responsable ficticio, una transición UTC por cada cuatro casos. Por cada diez casos se agrega una persona con participación, un ingreso con asiento de caja y una entrada aplicada de inventario.',
    'measurements'=>$results,'concurrent_care'=>$concurrent,'plan'=>$plan
],JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR));
