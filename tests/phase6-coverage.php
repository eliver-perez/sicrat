<?php

use App\Services\Resources\Amount;
use App\Services\Common\Values;
use App\Services\Common\WorkerService;

$phase6CoverageStart=$checks;
// El contrato monetario rechaza floats, precisión sobrante, notación científica y formatos ambiguos.
foreach(['0.01'=>1,'1.1'=>110,'999999999999.99'=>Amount::MAX] as $text=>$expected) verify(Amount::parse((string) $text)===$expected,'Importe exacto: '.$text);
foreach([0.1,'1e3','1,000.00','1.001','-1.00','01.00','1000000000000','',null] as $value) { try { Amount::parse($value); verify(false,'Formato monetario inválido rechazado.'); } catch(InvalidArgumentException) { verify(true,'Formato monetario inválido rechazado.'); } }
verify(Amount::ratio(Amount::MAX,99999999999998,Amount::MAX)===99999999999998,'Multiplicación/división exacta sin desbordamiento del producto.');
for($i=1;$i<=50;$i++){ $a=7919*$i;$b=101*$i;$d=97+$i;verify(Amount::ratio($a,$b,$d,false)===intdiv($a*$b,$d),'Proporción exacta con resto: '.$i); }
$expenseData=['categoria'=>$phase6ExpenseCategory,'beneficiario'=>$phase5People[0],'concepto'=>'Gasto de comprobación','monto'=>'100.00','autorizar'=>1];
$paymentData=['cuenta'=>$phase6Account,'metodo'=>$phase6Method,'monto'=>'100.00','idempotencia'=>'pago-cobertura'];
// Presupuestos: revisiones, traslado autorizado y conservación de compromisos.
phase6Api('presupuestos/'.$phase6Budget.'/revise','POST',['monto'=>'34000.00','motivo'=>'Reducción incompatible'],'admin',409);
$revision=phase6Api('presupuestos/'.$phase6Budget.'/revise','POST',['monto'=>'110000.00','motivo'=>'Ampliación autorizada']); verify($revision['version']===2 && count($revision['revisiones'])===2,'Revisión incrementa versión y conserva inicial.');
$budgetHistory = array_column(phase6Api('presupuestos/'.$phase6Budget.'/history')['rows'],'fecha_utc','accion');
verify($revision['revisiones'][0]['fecha_utc']===$budgetHistory['revisar']
    && $revision['revisiones'][1]['fecha_utc']===$budgetHistory['crear']
    && $revision['revisiones'][1]['fecha_utc']===$revision['fecha_utc'],
    'Las revisiones inicial y de ampliación concuerdan con sus instantes de historial.');
$budgetDestination=phase6Api('presupuestos','POST',['nombre'=>'Presupuesto complementario','monto'=>'5000.00','inicio'=>date('Y-01-01'),'fin'=>date('Y-12-31')])['uuid'];
phase6Api('presupuestos/'.$phase6Budget.'/transfer','POST',['destino'=>$budgetDestination,'monto'=>'1000.00','motivo'=>'Redistribución autorizada']); verify(phase6Api('presupuestos/'.$phase6Budget)['monto']==='109000.00' && phase6Api('presupuestos/'.$budgetDestination)['monto']==='6000.00','Transferencia presupuestal conserva total entre ambos presupuestos.');
phase6Api('presupuestos/'.$phase6Budget.'/transfer','POST',['destino'=>$budgetDestination,'monto'=>'100000.00','motivo'=>'Exceso'],'admin',409);
phase6Api('gastos','POST',[...$expenseData,'categoria'=>$phase6IncomeCategory],'admin',422);
$registered=phase6Api('gastos','POST',[...$expenseData,'concepto'=>'Gasto registrado','autorizar'=>0])['uuid']; verify(phase6Api('gastos/'.$registered)['estado']==='registrado','Registro no implica autorización ni pago.');
phase6Api('gastos/'.$registered.'/pay','POST',$paymentData,'admin',409); phase6Api('gastos/'.$registered.'/commit','POST',[]); verify(phase6Api('gastos/'.$registered)['estado']==='comprometido','Compromiso tiene estado propio.');
phase6Api('gastos/'.$registered.'/submit','POST',[]); verify(phase6Api('gastos/'.$registered)['estado']==='aprobado','Modo sin aprobación sigue transición explícita de autorización.');
$fixed=phase6Api('gastos','POST',[...$expenseData,'tipo'=>'viatico','concepto'=>'Viático fijo'])['uuid']; verify(phase6Api('gastos/'.$fixed)['tipo']==='viatico' && (int) $phase5Repository->one('SELECT COUNT(*) n FROM finanzas_anticipos')['n']===0,'Viático fijo no genera un anticipo comprobable.');
$editing=phase6Api('gastos','POST',[...$expenseData,'beneficiario'=>$phase5People[1],'concepto'=>'Gasto ajeno Fase 6','autorizar'=>0])['uuid']; phase6Api('gastos/'.$editing,'PUT',['monto'=>'120.01','motivo'=>'Corrección de importe']); verify(phase6Api('gastos/'.$editing)['monto']==='120.01','Edición exacta antes de pagos.');
phase6Api('gastos/'.$editing,'PUT',['monto'=>'130.00','version'=>1,'motivo'=>'Versión anterior'],'admin',409);
// Pagos parciales, idempotencia y reversión mediante otro movimiento.
verify(phase6Api('gastos/'.$phase6Expense.'/pay','POST',['...'=>'ignored',...$paymentData,'monto'=>'20000.00','idempotencia'=>'pago-inicial'])['uuid']===$phase6Payment,'Reintento conserva el pago original.');
phase6Api('gastos/'.$phase6Expense.'/pay','POST',[...$paymentData,'monto'=>'100.00','idempotencia'=>'pago-inicial'],'admin',409);
$effectiveDay6='2024-02-29';
$partial=phase6Api('gastos/'.$registered.'/pay','POST',[...$paymentData,'monto'=>'25.01','idempotencia'=>'pago-parcial',
    'fecha_operacion'=>$effectiveDay6])['uuid'];
verify(phase6Api('gastos/'.$registered)['estado']==='parcial' && phase6Api('gastos/'.$registered)['saldo']==='74.99','Pago parcial mantiene saldo exacto.');
$paymentDetail=phase6Api('pagos/'.$partial);
$paymentHistory=phase6Api('pagos/'.$partial.'/history')['rows'][0];
$paymentCash=$phase5Repository->one("SELECT fecha,monto FROM finanzas_caja WHERE tipo='pago' AND registro=?",[$paymentDetail['id']]);
verify($paymentDetail['fecha_operacion']===$effectiveDay6 && $paymentHistory['despues']['fecha_operacion']===$effectiveDay6
    && $paymentHistory['fecha_utc']===$paymentDetail['fecha_utc']
    && $paymentCash['fecha']===$effectiveDay6 && $paymentCash['monto']==='25.01',
    'Pago, caja e historial se vinculan sin convertir el día efectivo en un instante.');
phase6Api('gastos/'.$registered.'/pay','POST',[...$paymentData,'monto'=>'75.00','idempotencia'=>'pago-excesivo'],'admin',409);
$full=phase6Api('gastos/'.$registered.'/pay','POST',[...$paymentData,'monto'=>'74.99','idempotencia'=>'pago-final'])['uuid']; verify(phase6Api('gastos/'.$registered)['estado']==='pagado','Varios pagos cubren una sola obligación.');
phase6Api('gastos/'.$registered,'PUT',['monto'=>'110.00','motivo'=>'Cambio con pagos'],'admin',409); phase6Api('gastos/'.$registered.'/cancel','POST',['motivo'=>'Cancelar con pagos'],'admin',409);
phase6Api('pagos/'.$full.'/reverse','POST',['motivo'=>'Pago registrado por error']); phase6Api('pagos/'.$partial.'/reverse','POST',['motivo'=>'Reversión administrativa']); verify(phase6Api('gastos/'.$registered)['pagado']==='0.00','Reversiones conservan pagos y restauran saldo.');
phase6Api('pagos/'.$full.'/reverse','POST',['motivo'=>'Segunda reversión'],'admin',409); phase6Api('gastos/'.$registered.'/cancel','POST',['motivo'=>'Cancelación después de reversión']); verify(count(phase6Api('gastos/'.$registered)['pagos'])===4,'La cancelación conserva dos pagos y dos reversiones.');
// Ingresos prometidos y transferencias internas no se cuentan como ingreso recibido.
$flowBefore=phase6Api('cash-flow'); $promised=phase6Api('ingresos','POST',['categoria'=>$phase6IncomeCategory,'concepto'=>'Promesa administrativa','fuente'=>'Aportación futura','monto'=>'500.00'])['uuid']; verify(phase6Api('cash-flow')['flujo']===$flowBefore['flujo'],'Ingreso prometido no aumenta caja.');
$received = phase6Api('ingresos/'.$promised.'/receive','POST',[
    'cuenta'=>$phase6Account,'metodo'=>$phase6Method,'fecha_operacion'=>$effectiveDay6,
]);
$civilFlow = phase6Api('cash-flow?desde='.$effectiveDay6.'&hasta='.$effectiveDay6);
$incomeList = array_column(phase6Api('ingresos?desde='.$effectiveDay6.'&hasta='.$effectiveDay6)['rows'],null,'uuid');
verify($received['fecha_operacion']===$effectiveDay6 && $incomeList[$promised]['fecha_operacion']===$effectiveDay6
    && $civilFlow['ingresos_recibidos']==='500.00' && $civilFlow['pagos_reales']==='25.01',
    'El ingreso recibido cae en el día efectivo tanto en el listado como en el flujo filtrado.');
verify(Amount::signed(phase6Api('cash-flow')['flujo'])===Amount::signed($flowBefore['flujo'])+50000,'Recepción aumenta caja una sola vez.'); phase6Api('ingresos/'.$promised.'/receive','POST',['cuenta'=>$phase6Account,'metodo'=>$phase6Method]); verify(Amount::signed(phase6Api('cash-flow')['flujo'])===Amount::signed($flowBefore['flujo'])+50000,'Repetir recepción no duplica el ingreso.');
phase6Api('ingresos/'.$promised.'/cancel','POST',['motivo'=>'Ingreso recibido por error']); verify(phase6Api('cash-flow')['flujo']===$flowBefore['flujo'],'Cancelación conserva un movimiento compensatorio de caja.');
$accountTwo=phase6Api('cuentas','POST',['nombre'=>'Fondo secundario'])['uuid']; $beforeTransfer=phase6Api('cash-flow'); phase6Api('transferencias','POST',['origen'=>$phase6Account,'destino'=>$accountTwo,'monto'=>'5000.00','motivo'=>'Distribución de fondos','idempotencia'=>'transferencia-caja']); verify(phase6Api('cash-flow')===$beforeTransfer,'Transferencia interna no altera ingresos, gastos ni flujo total.');
verify(phase6Api('cuentas/'.$accountTwo)['saldo']==='5000.00','La cuenta destino refleja la transferencia.');
phase6Api('transferencias','POST',['origen'=>$accountTwo,'destino'=>$phase6Account,'monto'=>'6000.00','motivo'=>'Exceso','idempotencia'=>'transferencia-exceso'],'admin',409);
// Anticipo comprobable, persona sin cuenta, varias comprobaciones y devolución.
$personWithoutAccount=phase6Api('/api/persons','POST',['organization'=>$organizationIds[0],'name'=>'Beneficiario sin cuenta Fase 6'])['id'];
$advance=phase6Api('anticipos','POST',['beneficiario'=>$personWithoutAccount,'concepto'=>'Gastos por comprobar','monto'=>'300.00','vence'=>date('Y-m-d')])['uuid']; phase6Api('anticipos/'.$advance.'/deliver','POST',['cuenta'=>$phase6Account,'metodo'=>$phase6Method]); $flowAdvance=phase6Api('cash-flow');
$advanceExpense=[];foreach(['100.00','50.00'] as $index=>$amount){$advanceExpense[$index]=phase6Api('gastos','POST',[...$expenseData,'beneficiario'=>$personWithoutAccount,'concepto'=>'Comprobante del anticipo '.$index,'monto'=>$amount])['uuid'];phase6Api('anticipos/'.$advance.'/justify','POST',['gasto'=>$advanceExpense[$index],'monto'=>$amount,'idempotencia'=>'comprobacion-'.$index]);}
verify(phase6Api('anticipos/'.$advance)['comprobado']==='150.00' && phase6Api('anticipos/'.$advance)['saldo_comprobar']==='150.00','Varias comprobaciones disminuyen sólo el saldo del anticipo.'); verify(phase6Api('cash-flow')===$flowAdvance,'Comprobar anticipo no duplica salida de caja.');
phase6Api('anticipos/'.$advance.'/return','POST',['monto'=>'151.00','motivo'=>'Exceso','idempotencia'=>'devolucion-exceso'],'admin',409); phase6Api('anticipos/'.$advance.'/return','POST',['monto'=>'150.00','motivo'=>'Saldo no utilizado','idempotencia'=>'devolucion-total']); verify(phase6Api('anticipos/'.$advance)['estado_calculado']==='comprobado','Comprobaciones y devolución liquidan el anticipo.');
phase6Api('anticipos/'.$advance.'/justify','POST',['gasto'=>$advanceExpense[0],'monto'=>'100.00','idempotencia'=>'comprobacion-0']); verify(phase6Api('anticipos/'.$advance)['comprobado']==='150.00','Reintentar comprobación no duplica el pago interno.');
$overdue=phase6Api('anticipos','POST',['beneficiario'=>$personWithoutAccount,'concepto'=>'Anticipo vencido','monto'=>'20.00','vence'=>date('Y-m-d',strtotime('-1 day'))])['uuid']; phase6Api('anticipos/'.$overdue.'/deliver','POST',['cuenta'=>$phase6Account,'metodo'=>$phase6Method]); verify(phase6Api('anticipos/'.$overdue)['estado_calculado']==='vencido','Saldo pendiente después de vencimiento se identifica como vencido.');
$advanceDetail=phase6Api('anticipos/'.$overdue);
$advanceHistory=phase6Api('anticipos/'.$overdue.'/history')['rows'];
$advancedByAction=array_column($advanceHistory,'fecha_utc','accion');
verify($advanceDetail['entregado_utc']!==null && $advanceDetail['entregado_utc']===$advancedByAction['entregar']
    && $advanceDetail['fecha_utc']===$advancedByAction['crear'],'Anticipo e historial comparten los instantes de creación y entrega.');
$advanceClock=new \DateTimeImmutable('2024-01-02T02:00:00Z');
$advanceService=new \App\Services\Resources\AdvanceService(new \App\Repositories\CommonRepository($connection));
[$advancePredicate,$advanceParams]=$advanceService->statePredicate('vencido',$advanceClock);
verify(!str_contains($advancePredicate,'CURRENT_DATE') && $advanceParams===[$advanceClock->setTimezone(\App\Services\Operations\OperationalTime::zone())->format('Y-m-d')],'El filtro de anticipo aplica el día de la zona operativa.');
phase6Api('anticipos/'.$overdue.'/cancel','POST',['motivo'=>'Cancelar sin devolución'],'admin',409);
// Reembolso: solicitante distinto de revisor, autorización parcial, rechazo y pago separado.
$claim=phase6Api('reembolsos','POST',['beneficiario'=>$phase5People[0],'categoria'=>$phase6ExpenseCategory,'concepto'=>'Reembolso solicitado','solicitado'=>'100.00'],'phase5-0')['uuid']; phase6Api('reembolsos/'.$claim.'/review','POST',['autorizado'=>'80.00','motivo'=>'Autorización parcial'],'phase5-0',403);
$claimApproved=phase6Api('reembolsos/'.$claim.'/review','POST',['autorizado'=>'80.00','motivo'=>'Comprobación administrativa parcial']); verify($claimApproved['solicitado']==='100.00' && $claimApproved['autorizado']==='80.00' && $claimApproved['gasto_uuid']!==null,'Reembolso conserva solicitado y autorizado separados.');
phase6Api('reembolsos/'.$claim.'/pay','POST',[...$paymentData,'monto'=>'30.00','idempotencia'=>'reembolso-parcial']); phase6Api('reembolsos/'.$claim.'/pay','POST',[...$paymentData,'monto'=>'50.00','idempotencia'=>'reembolso-final']); verify(phase6Api('reembolsos/'.$claim)['estado']==='pagado','Pagos múltiples completan el reembolso autorizado.');
$rejected=phase6Api('reembolsos','POST',['beneficiario'=>$phase5People[1],'categoria'=>$phase6ExpenseCategory,'concepto'=>'Solicitud rechazada','solicitado'=>'25.00'],'phase5-1')['uuid']; phase6Api('reembolsos/'.$rejected.'/review','POST',['autorizado'=>'0.00','motivo'=>'Comprobante insuficiente']); verify((phase6Api('reembolsos/'.$rejected)['gasto_uuid'] ?? null)===null,'Rechazo no inventa gasto ni anticipo.');
// Política por monto con varios pasos, snapshot, orden y ausencia de autoaprobación incluso para Root.
$policy=phase6Api('politicas','POST',['nombre'=>'Rangos de autorización','modo'=>'por_monto','rangos'=>[['desde'=>'0','hasta'=>'99.99','pasos'=>[['tipo'=>'usuario','referencia'=>$phase5Accounts[1]]]],['desde'=>'100.00','hasta'=>null,'pasos'=>[['tipo'=>'usuario','referencia'=>$phase5Accounts[1]],['tipo'=>'usuario','referencia'=>$phase5Accounts[2]]]]]])['uuid'];
$needsApproval=phase6Api('gastos','POST',[...$expenseData,'concepto'=>'Solicitud con dos pasos'],'phase5-0'); verify($needsApproval['estado']==='validacion','Gasto mayor utiliza varios pasos del rango correspondiente.');
phase6Api('gastos/'.$needsApproval['uuid'].'/pay','POST',[...$paymentData,'idempotencia'=>'pago-sin-autorizacion'],'admin',409);
phase6Api('/api/approvals/'.$needsApproval['aprobacion_uuid'],'PUT',['approved'=>1,'reason'=>'Paso posterior adelantado'],'phase5-2',403);
phase6Api('/api/approvals/'.$needsApproval['aprobacion_uuid'],'PUT',['approved'=>1,'reason'=>'Solicitante propio'],'phase5-0',403);
phase6Api('/api/approvals/'.$needsApproval['aprobacion_uuid'],'PUT',['approved'=>1,'reason'=>'Root no sustituye aprobador financiero'],'admin',403);
$snapshot=phase6Api('/api/approvals/'.$needsApproval['aprobacion_uuid'])['regla']; phase6Api('politicas/'.$policy,'PUT',['modo'=>'sin_aprobacion','motivo'=>'Política para futuras solicitudes']); verify(phase6Api('/api/approvals/'.$needsApproval['aprobacion_uuid'])['regla']===$snapshot,'Cambiar política no altera el snapshot solicitado.');
phase6Api('/api/approvals/'.$needsApproval['aprobacion_uuid'],'PUT',['approved'=>1,'reason'=>'Primer paso revisado'],'phase5-1'); verify(phase6Api('gastos/'.$needsApproval['uuid'])['estado']==='validacion','Primer paso no autoriza antes del último.');
phase6Api('/api/approvals/'.$needsApproval['aprobacion_uuid'],'PUT',['approved'=>1,'reason'=>'Segundo paso revisado'],'phase5-2'); verify(phase6Api('gastos/'.$needsApproval['uuid'])['estado']==='aprobado','Último paso aplica autorización en la misma transacción.');
$allPolicy=['modo'=>'todos','rangos'=>[['desde'=>'0','hasta'=>null,'pasos'=>[['tipo'=>'usuario','referencia'=>$phase5Accounts[1]]]]]];phase6Api('politicas/'.$policy,'PUT',[...$allPolicy,'motivo'=>'Revisión de todos los gastos']);
$pendingEdit=phase6Api('gastos','POST',[...$expenseData,'concepto'=>'Cambio material pendiente'],'phase5-0'); phase6Api('gastos/'.$pendingEdit['uuid'],'PUT',['monto'=>'120.00','motivo'=>'Nuevo monto sujeto a revisión']); $edited=phase6Api('gastos/'.$pendingEdit['uuid']); verify($edited['aprobacion_uuid']!==$pendingEdit['aprobacion_uuid'] && phase6Api('/api/approvals/'.$pendingEdit['aprobacion_uuid'])['estado']==='cancelada','Edición material retira autorización anterior y crea otra.');
phase6Api('/api/approvals/'.$pendingEdit['aprobacion_uuid'],'PUT',['approved'=>1,'reason'=>'Solicitud antigua'],'phase5-1',409); phase6Api('/api/approvals/'.$edited['aprobacion_uuid'],'PUT',['approved'=>0,'reason'=>'Falta evidencia'],'phase5-1'); verify(phase6Api('gastos/'.$edited['uuid'])['estado']==='correccion','Rechazo conserva gasto y compromiso, sin permitir pago.');
phase6Api('gastos','POST',[...$expenseData,'concepto'=>'Autoaprobación prohibida'],'phase5-1',422);
phase6Api('politicas/'.$policy,'PUT',['modo'=>'sin_aprobacion','motivo'=>'Fin de los escenarios de autorización']);
// Compartir entre elecciones mantiene una sola entidad y asigna hasta el último centavo.
$shared=phase6Api('gastos','POST',[...$expenseData,'concepto'=>'Gasto compartido','monto'=>'0.03','distribucion'=>'porcentajes','elecciones'=>[['proceso'=>$phase5ElectionUuid,'porcentaje'=>'33.33'],['proceso'=>$processIds[0],'porcentaje'=>'66.67']]]); verify(array_sum(array_map(fn($row)=>Amount::parse($row['monto'],2,true),$shared['elecciones']))===3 && count($shared['elecciones'])===2,'Distribución proporcional conserva exactamente tres centavos.');
phase6Api('gastos','POST',[...$expenseData,'monto'=>'100.00','distribucion'=>'porcentajes','elecciones'=>[['proceso'=>$phase5ElectionUuid,'porcentaje'=>'20.00'],['proceso'=>$processIds[0],'porcentaje'=>'60.00']]],'admin',422);
phase6Api('gastos','POST',[...$expenseData,'elecciones'=>[['proceso'=>$phase5ElectionUuid,'monto'=>'50.00'],['proceso'=>$processIds[0],'monto'=>'40.00']]],'admin',422);
// Entradas, salidas, devolución, transferencia atómica y costo promedio.
$warehouseTwo=phase6Api('almacenes','POST',['nombre'=>'Almacén secundario'])['uuid'];
$entryTwo=phase6Api('movimientos','POST',['tipo'=>'entrada','articulo'=>$phase6Item,'almacen'=>$phase6Warehouse,'cantidad'=>'10.000',
    'costo_unitario'=>'100.00','motivo'=>'Segunda recepción','idempotencia'=>'entrada-segunda','fecha_operacion'=>$effectiveDay6])['uuid'];
verify(phase6Api('stocks')['rows'][0]['costo_promedio']==='75.00','Costo promedio pondera entradas de costos distintos.');
$entryDetail=phase6Api('movimientos/'.$entryTwo);
$entryHistory=phase6Api('movimientos/'.$entryTwo.'/history')['rows'][0];
$entryAudit=$phase5Repository->one("SELECT fecha_utc,datos_nuevos FROM auditoria
    WHERE entidad='inventario_movimientos' AND entidad_id=? AND accion='entrada' ORDER BY id DESC LIMIT 1",[$entryDetail['id']]);
verify($entryDetail['fecha_operacion']===$effectiveDay6 && $entryHistory['despues']['fecha_operacion']===$effectiveDay6
    && $entryHistory['fecha_utc']===$entryDetail['fecha_utc']
    && $entryHistory['fecha_utc']===App\Services\Operations\OperationalTime::iso($entryAudit['fecha_utc'])
    && json_decode($entryAudit['datos_nuevos'],true)['fecha_operacion']===$effectiveDay6,
    'Movimiento, historial y auditoría comparten el instante y conservan el día efectivo.');
$out=phase6Api('movimientos','POST',['tipo'=>'entrega','articulo'=>$phase6Item,'almacen'=>$phase6Warehouse,'cantidad'=>'6.000','responsable'=>$personWithoutAccount,'evento'=>$phase5Event,'motivo'=>'Entrega a evento','idempotencia'=>'salida-evento'])['uuid'];
phase6Api('movimientos/'.$out.'/return','POST',['cantidad'=>'7.000','motivo'=>'Devolución imposible','idempotencia'=>'retorno-exceso'],'admin',409); phase6Api('movimientos/'.$out.'/return','POST',['cantidad'=>'2.000','motivo'=>'Material no utilizado','idempotencia'=>'retorno-evento']); verify(phase6Api('stocks')['rows'][0]['cantidad']==='16.000','Devolución ligada restaura existencia al almacén original.');
$flowStock=phase6Api('cash-flow'); phase6Api('stock-transfers','POST',['articulo'=>$phase6Item,'origen'=>$phase6Warehouse,'destino'=>$warehouseTwo,'cantidad'=>'5.000','motivo'=>'Traslado administrativo','idempotencia'=>'traslado-almacenes']); $stocks=phase6Api('stocks')['rows']; verify(array_sum(array_map(fn($row)=>Amount::signed($row['cantidad'],3),$stocks))===16000,'Transferencia no cambia existencia de la organización.'); verify(phase6Api('cash-flow')===$flowStock,'Distribuir inventario no vuelve a crear gasto financiero.');
phase6Api('movimientos','POST',['tipo'=>'consumo','articulo'=>$phase6Item,'almacen'=>$phase6Warehouse,'cantidad'=>'100.000','motivo'=>'Exceso','idempotencia'=>'stock-exceso'],'admin',409);
$beforeFailedTransfer=count(phase6Api('movimientos')['rows']); phase6Api('stock-transfers','POST',['articulo'=>$phase6Item,'origen'=>$phase6Warehouse,'destino'=>$warehouseTwo,'cantidad'=>'100.000','motivo'=>'Exceso','idempotencia'=>'traslado-exceso'],'admin',409); verify(count(phase6Api('movimientos')['rows'])===$beforeFailedTransfer,'Transferencia fallida no deja una mitad registrada.');
phase6Api('movimientos/'.$phase6Movement.'/reverse','POST',['motivo'=>'Entrada ya utilizada'],'admin',409);
phase6Api('stock-minimum','PUT',['articulo'=>$phase6Item,'almacen'=>$phase6Warehouse,'cantidad'=>'12.000','motivo'=>'Mínimo de operación']); verify(count(phase6Api('stocks?bajo_minimo=1')['rows'])===1,'Mínimo por almacén reemplaza el mínimo general.');
// Compra, gasto, pago y recepción conservan operaciones separadas.
$purchase=phase6Api('gastos','POST',[...$expenseData,'tipo'=>'compra','concepto'=>'Compra de carpetas','monto'=>'200.00','autorizar'=>0])['uuid']; $purchaseReceipt=phase6Api('movimientos','POST',['tipo'=>'compra','articulo'=>$phase6Item,'almacen'=>$phase6Warehouse,'cantidad'=>'2.000','costo_unitario'=>'100.00','gasto'=>$purchase,'motivo'=>'Recepción de compra','idempotencia'=>'compra-recepcion'])['uuid']; verify(phase6Api('gastos/'.$purchase)['pagado']==='0.00','Recibir artículos no convierte la compra en pagada.');
phase6Api('movimientos','POST',['tipo'=>'compra','articulo'=>$phase6Item,'almacen'=>$phase6Warehouse,'cantidad'=>'1.000','costo_unitario'=>'1.00','gasto'=>$purchase,'motivo'=>'Exceso de compra','idempotencia'=>'compra-exceso'],'admin',409); phase6Api('gastos/'.$purchase.'/cancel','POST',['motivo'=>'Compra recibida'],'admin',409);
// Donaciones en especie: directa validada y recepción posterior idempotente.
$beforeDonation=phase6Api('stocks')['rows'][0]['cantidad']; $donation=phase6Api('aportaciones','POST',['tipo'=>'especie','donante_externo'=>'Donante administrativo','concepto'=>'Carpetas donadas','articulo'=>$phase6Item,'almacen'=>$phase6Warehouse,'cantidad'=>'3.000','costo_unitario'=>'25.00','recepcion'=>'posterior'])['uuid']; verify(phase6Api('stocks')['rows'][0]['cantidad']===$beforeDonation,'Registrar donación posterior no aumenta existencia.');
phase6Api('aportaciones/'.$donation.'/validate','POST',['motivo'=>'Validación administrativa']); verify(phase6Api('stocks')['rows'][0]['cantidad']===$beforeDonation,'Validación administrativa no simula recepción posterior.'); phase6Api('aportaciones/'.$donation.'/receive','POST',['motivo'=>'Recepción física confirmada']); $afterDonation=phase6Api('stocks')['rows'][0]['cantidad']; phase6Api('aportaciones/'.$donation.'/receive','POST',['motivo'=>'Reintento de recepción']); verify(phase6Api('stocks')['rows'][0]['cantidad']===$afterDonation,'Recepción repetida conserva un solo movimiento.');
$directDonation=phase6Api('aportaciones','POST',['tipo'=>'especie','donante_externo'=>'Donante directo','concepto'=>'Recepción directa','articulo'=>$phase6Item,'almacen'=>$warehouseTwo,'cantidad'=>'1.000','recepcion'=>'directa'])['uuid']; phase6Api('aportaciones/'.$directDonation.'/validate','POST',['motivo'=>'Administración confirma existencia recibida']); verify(phase6Api('aportaciones/'.$directDonation)['estado']==='recibida','Modalidad directa entra al inventario después de validación administrativa.');
phase6Api('aportaciones/'.$donation.'/cancel','POST',['motivo'=>'Donación recibida'],'admin',409);
// Ajustes y reversión conservan movimientos originales.
$adjustment=phase6Api('movimientos','POST',['tipo'=>'ajuste_entrada','articulo'=>$phase6Item,'almacen'=>$warehouseTwo,'cantidad'=>'1.000','costo_unitario'=>'10.00','motivo'=>'Ajuste autorizado','idempotencia'=>'ajuste-autorizado'])['uuid']; phase6Api('movimientos/'.$adjustment.'/reverse','POST',['motivo'=>'Revertir ajuste']); phase6Api('movimientos/'.$adjustment.'/reverse','POST',['motivo'=>'Reversión duplicada'],'admin',409);
$lossStore=phase6Api('almacenes','POST',['nombre'=>'Almacén con validación','validar_mermas'=>1])['uuid'];phase6Api('movimientos','POST',['tipo'=>'entrada','articulo'=>$phase6Item,'almacen'=>$lossStore,'cantidad'=>'5.000','motivo'=>'Existencia inicial de merma','idempotencia'=>'merma-inicial']);
$loss=phase6Api('movimientos','POST',['tipo'=>'dano','articulo'=>$phase6Item,'almacen'=>$lossStore,'cantidad'=>'1.000','motivo'=>'Daño en recepción','idempotencia'=>'merma-pendiente','aprobador'=>$phase5Accounts[1]],'phase5-0'); verify($loss['estado']==='validacion','Configuración del almacén crea aprobación común de merma.'); $lossApproval=Values::uuidText($phase5Repository->one('SELECT a.uuid FROM aprobaciones a JOIN inventario_movimientos m ON m.aprobacion=a.id WHERE m.uuid=?',[Values::binary($loss['uuid'])])['uuid']);phase6Api('/api/approvals/'.$lossApproval,'PUT',['approved'=>1,'reason'=>'Daño comprobado'],'phase5-1');verify(phase6Api('movimientos/'.$loss['uuid'])['estado']==='aplicado','Merma autorizada afecta existencias una sola vez.');
$lossResolution = phase6Api('/api/approvals/'.$lossApproval)['resuelta_utc'];
$lossHistory = array_column(phase6Api('movimientos/'.$loss['uuid'].'/history')['rows'],'fecha_utc','accion');
$lossAudit = $phase5Repository->one("SELECT fecha_utc FROM auditoria
    WHERE entidad='inventario_movimientos' AND entidad_id=? AND accion='resolver_merma'",[$loss['id']]);
verify($lossHistory['resolver_merma']===$lossResolution
    && $lossResolution===App\Services\Operations\OperationalTime::iso($lossAudit['fecha_utc']),
    'Aprobación de merma, historial del movimiento y auditoría comparten su instante de resolución.');
// Alcances propios, revocaciones, contexto ajeno y módulos deshabilitados.
phase3Grant($phase5Accounts[0],'finanzas.ver',$phase5ElectionUuid,'propio'); $privateList=phase6Api('gastos','GET',null,'phase5-0'); verify(!in_array($editing,array_column($privateList['rows'],'uuid'),true),'Alcance propio no lista gasto de otro beneficiario y capturista.'); phase6Api('gastos/'.$editing,'GET',null,'phase5-0',404); phase3Grant($phase5Accounts[0],'finanzas.ver',$phase5ElectionUuid,'organizacion');
$phase3Tokens['phase6-capture']=login('phase6-capture','captura-a',' legacy secret '); phase6Api('gastos','GET',null,'phase6-capture',403); verify(request('admin','POST','/api/resources/gastos',$expenseData)['status']===403,'CSRF protege finanzas.');
phase6Api('/api/organizations/'.$organizationIds[0].'/modules/finanzas','PUT',['selected'=>0]); phase6Api('gastos/'.$phase6Expense,'GET',null,'admin',403); phase6Api('gastos','POST',$expenseData,'admin',403); phase6Api('gastos/'.$phase6Expense.'/pay','POST',[...$paymentData,'idempotencia'=>'pago-modulo-apagado'],'admin',403); phase6Api('/api/operations/transporte/'.$phase5People[0],'GET');
phase6Api('/api/organizations/'.$organizationIds[0].'/modules/finanzas','PUT',['selected'=>1]); phase6Api('/api/organizations/'.$organizationIds[0].'/modules/inventario','PUT',['selected'=>0]); phase6Api('stocks','GET',null,'admin',403);phase6Api('movimientos','POST',['tipo'=>'entrada','articulo'=>$phase6Item,'almacen'=>$phase6Warehouse,'cantidad'=>'1.000','motivo'=>'Bloqueado','idempotencia'=>'stock-apagado'],'admin',403);phase6Api('/api/operations/eventos/'.$phase5Event,'GET'); phase6Api('/api/organizations/'.$organizationIds[0].'/modules/inventario','PUT',['selected'=>1]);
verify((int) $phase5Repository->one("SELECT implementado FROM modulos WHERE codigo='jornada_electoral'")['implementado']===1,'La migración 008 incorpora Jornada sin alterar finanzas ni inventario.');
require __DIR__.'/phase6-concurrency.php';
require __DIR__.'/phase6-services.php';
file_put_contents($temporaryDirectory.'/phase6-fixtures.json',json_encode(['organization'=>$organizationIds[0],'election'=>$phase5ElectionUuid,'expense'=>$phase6Expense,'budget'=>$phase6Budget,'category'=>$phase6ExpenseCategory,'income_category'=>$phase6IncomeCategory,'account'=>$phase6Account,'method'=>$phase6Method,'item'=>$phase6Item,'warehouse'=>$phase6Warehouse,'warehouse_two'=>$warehouseTwo,'advance'=>$advance,'policy'=>$policy,'person'=>$phase5People[0],'pending_expense'=>$browserApprovalExpense['uuid'],'pending_approval'=>$browserApprovalExpense['aprobacion_uuid']],JSON_PRETTY_PRINT));
echo 'Fase 6 cobertura: '.($checks-$phase6CoverageStart)." comprobaciones correctas.\n";
