<?php

declare(strict_types=1);

namespace App\Services\Operations;

use App\Services\Common\Values;

final class Selection
{
    // El predicado de ámbito siempre se aplica por fuera de esta unión.
    public static function predicate(array $data, string $column, callable $filter): array
    {
        $where = [];
        $parameters = [];
        $ids = Catalog::list($data['ids'] ?? [],500);
        foreach (Catalog::list($data['queries'] ?? [],20) as $query) {
            if (!is_array($query)) throw new \InvalidArgumentException('Filtro de selección inválido.');
            [$sql,$args] = $filter($query);
            $where[] = "($sql)";
            array_push($parameters,...$args);
        }
        if ($ids) {
            $where[] = "$column IN (".implode(',',array_fill(0,count($ids),'?')).')';
            array_push($parameters,...array_map(Values::binary(...),$ids));
        }
        $where = $where ? implode(' OR ',$where) : '1=0';
        $except = Catalog::list($data['except'] ?? [],500);
        if ($except) {
            $where = "($where) AND $column NOT IN (".implode(',',array_fill(0,count($except),'?')).')';
            array_push($parameters,...array_map(Values::binary(...),$except));
        }
        return [$where,$parameters];
    }
}
