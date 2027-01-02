<?php

declare(strict_types=1);

namespace App\Services;

use InvalidArgumentException;

/** Una misma tabla para todas las categorías; sólo se transmite la página solicitada. */
final class SectionBatchTable
{
    public static function record(array $item,string $status,string $message='',array $causes=[]): array
    {
        return ['section'=>$item['section'] ?? null,'code'=>$item['code'],'city'=>$item['cityName'] ?? '',
            'city_code'=>$item['city'] ?? '', 'local'=>$item['local'] ?? '', 'federal'=>$item['federal'] ?? '',
            'status'=>$status,'message'=>$message,'causes'=>$causes,'reviewable'=>!empty($item['id'])];
    }

    public function page(array $records,array $input): array
    {
        $limit=$input['limit'] ?? 10;
        if (!in_array($limit,[10,25,50],true)) throw new InvalidArgumentException('Elige 10, 25 o 50 filas.');
        $offset=$input['offset'] ?? 0;
        if (!is_int($offset) || $offset<0) throw new InvalidArgumentException('Página inválida.');
        $status=$input['status'] ?? 'all';
        if (!in_array($status,['all','new','registered','duplicate','review','discarded','provisional'],true)) throw new InvalidArgumentException('Categoría inválida.');
        $search=PostalCatalog::key(\App\Services\Common\Values::text($input['search'] ?? '',100,true));
        $filtered=array_values(array_filter($records,static function ($row) use ($status,$search) {
            return ($status==='all' || $row['status']===$status) && ($search==='' || str_contains(
                PostalCatalog::key(implode(' ',[$row['code'],$row['city'],$row['city_code'],$row['local'],$row['federal']])),$search));
        }));
        $sort=$input['sort'] ?? 'code';$direction=$input['direction'] ?? 'asc';
        if (!in_array($sort,['code','city','local','federal','status'],true) || !in_array($direction,['asc','desc'],true)) throw new InvalidArgumentException('Orden inválido.');
        usort($filtered,static fn($a,$b)=>(strnatcasecmp($a[$sort],$b[$sort]) ?: strnatcmp($a['code'],$b['code']))*($direction==='asc' ? 1 : -1));
        $total=count($filtered);
        $offset=min(intdiv($offset,$limit)*$limit,max(0,(int)ceil($total/$limit)-1)*$limit);
        return ['rows'=>array_slice($filtered,$offset,$limit),'recordsTotal'=>count($records),'pagination'=>[
            'offset'=>$offset,'limit'=>$limit,'total'=>$total,'has_more'=>$offset+$limit<$total]];
    }
}
