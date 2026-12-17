<?php

declare(strict_types=1);

namespace App\Services\Statistics;

use App\Services\Operations\ActivitySeries;

final class Definitions
{
    private const METRICS = [
        'people'=>['Personas','Personas con participación o estructura activa en la elección','personas.ver'],
        'people_created'=>['Personas','Personas de la cohorte activa capturadas durante el periodo','personas.ver'],
        'structure_people'=>['Estructura','Integrantes activos en estructuras activas vinculadas a la elección','estructura.ver'],
        'structure_levels'=>['Estructura','Niveles distintos de integrantes activos','estructura.ver'],
        'task_fulfilment'=>['Tareas','100 × tareas completadas ÷ (tareas visibles − canceladas)','tareas.ver'],
        'tasks_overdue'=>['Tareas','Tareas abiertas con fecha límite pasada y trabajo pendiente de atención','tareas.ver'],
        'goals_reached'=>['Metas','Metas activas con avance autorizado mayor o igual al objetivo','metas.ver'],
        'goals_exceeded'=>['Metas','Metas activas con avance autorizado estrictamente mayor al objetivo','metas.ver'],
        'goals_finished'=>['Metas','Metas con estado formal Finalizada','metas.ver'],
        'age_mean'=>['Publicación demográfica','Media de edades enteras conocidas al corte, redondeada a años','personas.ver amplio'],
        'published_captures'=>['Resultados publicados','Suma de capturas de meses completos congelados y visibles','encuestas.ver_resultados amplio'],
        'attendance_rate'=>['Eventos','100 × asistencias ÷ participaciones individuales no canceladas de eventos finalizados','eventos.ver'],
        'unique_attendance'=>['Eventos','Personas internas distintas con asistencia registrada','eventos.ver amplio'],
        'aggregate_attendance'=>['Eventos','Suma de conteos informados por eventos de modalidad agregada','eventos.ver'],
        'finance_income'=>['Caja','Ingresos y reversas con su signo en la fecha de movimiento','finanzas.ver amplio'],
        'finance_expense'=>['Caja','Pagos y anticipos menos devoluciones y reversas, en pesos y centavos','finanzas.ver amplio'],
        'finance_flow'=>['Caja','Ingresos menos egresos netos, sin traspasos internos','finanzas.ver amplio'],
        'inventory_in'=>['Inventario','Número de movimientos aplicados con cantidad positiva en la elección','inventario.ver'],
        'inventory_out'=>['Inventario','Número de movimientos aplicados con cantidad negativa en la elección','inventario.ver'],
    ];

    public static function for(string $id,string $label,string $unit,string $nature): array
    {
        $entity = explode('_',$id,2)[0];
        [$source,$formula,$permission] = self::METRICS[$id] ?? match (true) {
            str_ends_with($id,'_activity') && isset(ActivitySeries::LABELS[$entity]) =>
                ['Operación',ActivitySeries::LABELS[$entity].' por su fecha canónica o fecha civil registrada',"$entity.ver"],
            in_array($entity,['peticiones','incidencias'],true) =>
                ['Atención',str_ends_with($id,'_resolution')
                    ? '100 × casos cerrados ÷ (casos del periodo − cancelados)' : 'Conteo autorizado de la cohorte de altas del periodo',"$entity.ver"],
            str_starts_with($id,'quality_')=>['Calidad administrativa',$label.' en los registros autorizados','personas.ver amplio'],
            str_starts_with($id,'catalog_')=>['Catálogos geográficos','Conteo de referencias del catálogo','estadisticas.ver'],
            default=>['Registros administrativos',$label.' según el estado y ámbito visible','Permiso de origen']
        };
        return ['source'=>$source,'formula'=>$formula,'permission'=>$permission,'unit'=>$unit,'nature'=>$nature];
    }
}
