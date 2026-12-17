<?php

declare(strict_types=1);

use App\Core\Migrations;

return static function (PDO $db, Migrations $schema): void {
    $tables = [
        'finanzas_categorias','finanzas_metodos','finanzas_cuentas','finanzas_politicas',
        'finanzas_presupuestos','finanzas_presupuestos_revisiones','finanzas_gastos',
        'finanzas_anticipos','finanzas_reembolsos','finanzas_pagos','finanzas_devoluciones',
        'finanzas_ingresos','finanzas_transferencias','finanzas_aportaciones',
        'inventario_categorias','inventario_origenes','inventario_articulos','inventario_almacenes',
        'inventario_movimientos','recursos_historial','recursos_avisos',
    ];
    foreach ($tables as $table) {
        if (!$schema->columnExists($table,'fecha_utc')) $db->exec("ALTER TABLE $table ADD fecha_utc DATETIME NULL");
    }
    foreach (['finanzas_anticipos'=>'entregado_utc','finanzas_gastos'=>'autorizado_utc'] as $table=>$column) {
        if (!$schema->columnExists($table,$column)) $db->exec("ALTER TABLE $table ADD $column DATETIME NULL");
    }
};
