<?php

declare(strict_types=1);

namespace App\Services\Statistics;

use App\Repositories\{CommonRepository,ResourcesRepository};
use App\Services\Resources\{Amount,Context,InventoryService,TreasuryService};
use App\Services\Common\Values;

final class ResourceReports
{
    private Context $context;

    public function __construct(private CommonRepository $repository,private Access $access)
    {
        $this->context = new Context(new ResourcesRepository($repository->connection()));
    }

    public function finance(Period $period,?Period $previous,array $filters,Report $report): void
    {
        if (!$this->access->broad('finanzas.ver')) {
            $report->notes[] = 'El flujo de caja requiere alcance de elección, igual que en Finanzas.';
            return;
        }
        $flow = $this->flows($period);
        $prior = $previous ? $this->flows($previous) : null;
        foreach (['income'=>'Ingresos del periodo','expense'=>'Egresos netos del periodo','flow'=>'Flujo neto'] as $key=>$label) {
            $report->metric('finance_'.$key,$label,$flow[$key],'MXN','periodo',$prior[$key] ?? null);
        }
        $args = [$this->access->organization,$this->access->process];
        $date = $period->sql('c.fecha',$args);
        $movements = $this->repository->rows("SELECT DATE_FORMAT(c.fecha,'%Y-%m') month,
            COALESCE(SUM(CASE WHEN c.tipo LIKE 'ingreso%' THEN c.monto*c.signo ELSE 0 END),0) income,
            COALESCE(SUM(CASE WHEN c.tipo NOT LIKE 'ingreso%' THEN -c.monto*c.signo ELSE 0 END),0) expense,
            COALESCE(SUM(c.monto*c.signo),0) flow,COUNT(*) total
            FROM finanzas_caja c WHERE c.organizacion=? AND c.proceso=? AND c.tipo<>'transferencia' $date
            GROUP BY month ORDER BY month",$args);
        $report->metric('finance_movements','Movimientos externos de caja',array_sum(array_column($movements,'total')),'movimientos');
        $report->table('Flujo mensual',['Mes','Ingresos MXN','Egresos netos MXN','Flujo neto MXN','Movimientos'],array_map('array_values',$movements));
        foreach (['income'=>'Ingresos','expense'=>'Egresos netos','flow'=>'Flujo neto'] as $key=>$label) {
            $report->chart($label.' por mes',array_map(static fn($row)=>['label'=>$row['month'],'value'=>$row[$key]],$movements),'line','MXN');
        }
        $concept = empty($filters['concept']) ? '' : Values::text($filters['concept'],150);
        foreach (['gastos'=>['finanzas.ver','Egresos pagados por concepto','concepto'],
            'ingresos'=>['finanzas.ingresos.ver','Ingresos recibidos por categoría','categoria']] as $entity=>[$permission,$label,$group]) {
            if (!$this->access->allowed($permission)) continue;
            [$where,$args] = $this->context->predicate($entity,$permission,$this->access->process);
            $report->chart($entity==='gastos' ? 'Estado de gastos' : 'Estado de ingresos',
                $this->repository->rows("SELECT r.estado label,COUNT(*) value FROM finanzas_$entity r
                    WHERE ($where) AND r.proceso=? GROUP BY label ORDER BY label",[...$args,$this->access->process]),'horizontal');
            $args[] = $this->access->process;
            $date = $period->sql('c.fecha',$args);
            $extra = '';
            if ($concept!=='') {
                $extra = ' AND r.concepto=?';
                $args[] = $concept;
            }
            if ($entity==='gastos') {
                $sql = "SELECT r.concepto label,SUM(-c.signo*c.monto) value
                    FROM finanzas_gastos r JOIN finanzas_pagos p ON p.gasto=r.id
                    JOIN finanzas_caja c ON c.registro=p.id AND c.tipo IN ('pago','pago_reversa')";
                $concepts = $this->repository->rows("SELECT DISTINCT r.concepto FROM finanzas_gastos r WHERE ($where)
                    AND r.proceso=? ORDER BY r.concepto LIMIT 150",array_slice($args,0,count($args)-($period->from ? 2 : 0)-($concept!=='' ? 1 : 0)));
                $report->option('concept','Concepto en el detalle de movimientos',array_column($concepts,'concepto','concepto'));
            } else {
                $sql = "SELECT cat.nombre label,SUM(c.signo*c.monto) value
                    FROM finanzas_ingresos r JOIN finanzas_categorias cat ON cat.id=r.categoria
                    JOIN finanzas_caja c ON c.registro=r.id AND c.tipo IN ('ingreso','ingreso_reversa')";
                if ($extra!=='') {array_pop($args);$extra='';}
            }
            $report->chart($label,$this->repository->rows("$sql WHERE ($where) AND r.proceso=?
                AND c.organizacion=r.organizacion AND c.proceso=r.proceso $date $extra
                GROUP BY label ORDER BY value DESC,label LIMIT 100",$args),'horizontal','MXN');
        }
        $report->notes[] = 'Flujo de caja de la elección. Excluye traspasos internos e incluye movimientos de reversa en su fecha real. Los saldos de cuentas requieren el contexto organizacional.';
    }

    private function flows(Period $period): array
    {
        $flow = (new TreasuryService($this->repository))->flow(['desde'=>$period->from,'hasta'=>$period->to]);
        $expense = Amount::signed($flow['pagos_reales']) + Amount::signed($flow['anticipos_entregados']) - Amount::signed($flow['devoluciones']);
        return ['income'=>$flow['ingresos_recibidos'],'expense'=>Amount::format($expense),'flow'=>$flow['flujo']];
    }

    public function inventory(Period $period,array $filters,Report $report): void
    {
        $process = $this->access->process;
        [$articles,$articleArgs] = $this->context->predicate('articulos','inventario.ver',$process);
        $catalog = $this->repository->one("SELECT COUNT(*) total,COALESCE(SUM(r.activo=1),0) active
            FROM inventario_articulos r WHERE $articles",$articleArgs);
        $report->metric('products','Productos registrados',(int)$catalog['total'],'productos','actual');
        $report->metric('products_active','Productos activos',(int)$catalog['active'],'productos','actual');
        $products = $this->repository->rows("SELECT r.uuid,r.nombre,r.codigo FROM inventario_articulos r WHERE $articles ORDER BY r.nombre,r.id LIMIT 200",$articleArgs);
        $options = [];
        foreach ($products as $product) $options[Values::uuidText($product['uuid'])] = $product['nombre'].' · '.$product['codigo'];
        $report->option('product','Producto',$options);
        $selected = empty($filters['product']) ? null : $filters['product'];
        if ($selected && !isset($options[$selected])) throw new \InvalidArgumentException('Producto no disponible.');
        [$where,$args] = $this->context->predicate('movimientos','inventario.ver',$process);
        // Los movimientos asociados a otras elecciones quedan fuera, incluso con permiso amplio.
        $where .= ' AND r.proceso=?';
        $args[] = $process;
        if ($selected) {
            $where .= ' AND item.uuid=?';
            $args[] = Values::binary($selected);
        }
        $date = $period->sql('r.fecha_operacion',$args);
        $source = "FROM inventario_movimientos r JOIN inventario_articulos item ON item.id=r.articulo
            WHERE $where AND r.estado='aplicado' $date";
        $movements = $this->repository->one("SELECT COUNT(*) total,COALESCE(SUM(r.cantidad>0),0) inputs,
            COALESCE(SUM(r.cantidad<0),0) outputs $source",$args);
        $report->metric('inventory_movements','Movimientos aplicados',(int)$movements['total'],'movimientos');
        $report->metric('inventory_in','Movimientos de entrada',(int)$movements['inputs'],'movimientos');
        $report->metric('inventory_out','Movimientos de salida',(int)$movements['outputs'],'movimientos');
        $rows = $this->repository->rows("SELECT DATE_FORMAT(r.fecha_operacion,'%Y-%m') month,item.unidad,
            SUM(CASE WHEN r.cantidad>0 THEN r.cantidad ELSE 0 END) entrada,
            SUM(CASE WHEN r.cantidad<0 THEN -r.cantidad ELSE 0 END) salida
            $source GROUP BY month,item.unidad ORDER BY month,item.unidad",$args);
        $report->table('Cantidades mensuales por unidad',['Mes','Unidad','Entradas','Salidas'],array_map('array_values',$rows));
        $report->chart('Movimientos por mes',$this->repository->rows("SELECT DATE_FORMAT(r.fecha_operacion,'%Y-%m') label,
            COUNT(*) value $source GROUP BY label ORDER BY label",$args),'line','movimientos');
        $report->chart('Movimientos por categoría',$this->repository->rows("SELECT cat.nombre label,COUNT(*) value FROM
            (SELECT item.categoria $source) data JOIN inventario_categorias cat ON cat.id=data.categoria GROUP BY label ORDER BY value DESC,label",$args),'horizontal','movimientos');
        $service = new InventoryService($this->repository);
        $stock = $service->stocks(['limit'=>100,...($selected ? ['search'=>explode(' · ',$options[$selected])[1]] : [])]);
        $balances = [];
        $low = [];
        foreach ($stock['rows'] as $row) {
            if ($selected && $row['articulo_uuid']!==$selected) continue;
            $entry = [$row['articulo'],$row['almacen'],$row['unidad'],$row['cantidad'],$row['minimo']];
            $balances[] = $entry;
            if ($row['bajo_minimo']) $low[] = $entry;
        }
        $columns = ['Producto','Almacén','Unidad','Existencia','Mínimo'];
        $report->table('Existencias al corte operativo',$columns,$balances);
        $report->table('Existencias bajo mínimo',$columns,$low);
        $report->notes[] = 'Las existencias son organizacionales por almacén autorizado. La tabla muestra hasta 100 combinaciones. Las cantidades conservan la unidad del producto.';
    }
}
