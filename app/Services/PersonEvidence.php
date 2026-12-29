<?php

declare(strict_types=1);

namespace App\Services;

final class PersonEvidence
{
    private const FORMATS=[
        'curp'=>'/^[A-ZÑ][AEIOUX][A-ZÑ]{2}\d{6}[HM][A-Z]{2}[A-ZÑ]{3}[A-Z0-9]\d$/uD',
        'clave_elector'=>'/^[A-ZÑ]{6}\d{8}[HM]\d{3}$/uD',
        'f_nacimiento'=>'/^\d{4}-\d{2}-\d{2}$/D',
    ];

    public static function phone(?string $value): string
    {
        $digits=preg_replace('/\D/','',$value ?? '');
        return strlen($digits)>=7 ? substr($digits,-10) : '';
    }

    public static function canonical(mixed $value): string
    {
        $text=mb_strtoupper(trim((string)$value));
        return strtr(preg_replace('/\s+/u',' ',$text),['Á'=>'A','É'=>'E','Í'=>'I','Ó'=>'O','Ú'=>'U','Ü'=>'U']);
    }

    public static function valid(string $key, mixed $value): bool
    {
        $value=self::canonical($value);
        if ($value==='') return false;
        if (!isset(self::FORMATS[$key])) return true;
        if (!preg_match(self::FORMATS[$key],$value)) return false;
        if ($key==='f_nacimiento') return checkdate((int)substr($value,5,2),(int)substr($value,8),(int)substr($value,0,4));
        $date=substr($value,$key==='curp' ? 4 : 6,6);
        return checkdate((int)substr($date,2,2),(int)substr($date,4),2000+(int)substr($date,0,2));
    }

    public static function conflicts(array $records): array
    {
        $conflicts=$dates=[];
        foreach (self::FORMATS as $key=>$_) {
            $values=[];
            foreach ($records as $row) {
                $value=self::canonical($row[$key] ?? '');
                if (!self::valid($key,$value)) continue;
                $values[$value]=true;
                $dates[$key][] = match ($key) {
                    'curp'=>substr($value,4,6),
                    'clave_elector'=>substr($value,6,6),
                    default=>substr(str_replace('-','',$value),2),
                };
            }
            if (count($values)>1) $conflicts[]=$key;
        }
        if (count(array_unique(array_merge([], ...array_values($dates))))>1) $conflicts[]='fecha en identificadores';
        return $conflicts;
    }

    public static function compare(array $a,array $b): array
    {
        $evidence=[];
        $conflicts=self::conflicts([$a,$b]);
        foreach (['curp','clave_elector','f_nacimiento','codigo_persona','seccion','email'] as $key) {
            if (self::valid($key,$a[$key] ?? '') && self::canonical($a[$key])===self::canonical($b[$key] ?? '')) $evidence[]=$key;
        }
        $name=static fn($p)=>self::canonical(implode(' ',array_filter([$p['nombre'] ?? '',$p['paterno'] ?? '',$p['materno'] ?? ''])));
        if ($name($a)!=='' && $name($a)===$name($b)) $evidence[]='nombre';
        $phones=static fn($p)=>array_filter(array_map(self::phone(...),[$p['telefono'] ?? '',$p['telefono_alternativo'] ?? '']));
        if (array_intersect($phones($a),$phones($b))) $evidence[]='teléfono';
        $address=static fn(array $row)=>array_map(self::canonical(...),array_intersect_key($row,
            array_flip(['calle','numero_exterior','colonia','codigo_postal'])));
        $sameAddress=array_filter(array_intersect_assoc($address($a),$address($b)));
        if (isset($sameAddress['calle']) && count($sameAddress)>=2) $evidence[]='domicilio';
        $strong=array_intersect($evidence,['codigo_persona','curp','clave_elector']);
        $corroborated=in_array('nombre',$evidence,true) && in_array('f_nacimiento',$evidence,true)
            && array_intersect($evidence,['teléfono','email']);
        $level=$conflicts ? 'conflicto' : ($strong || $corroborated ? 'confirmada' : ($evidence ? 'probable' : 'insuficiente'));
        return ['level'=>$level,'reasons'=>$evidence,'conflicts'=>$conflicts];
    }

    public static function classify(array $inspection): string
    {
        $matches=$inspection['matches'];
        if (!$matches) return 'nueva';
        if (in_array('conflicto',array_column($matches,'level'),true)) return 'conflicto';
        if (count($matches)>1 || !empty($inspection['more_matches'])) return 'probable';
        return $matches[0]['level'];
    }
}
