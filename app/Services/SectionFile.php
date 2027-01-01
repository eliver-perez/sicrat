<?php

declare(strict_types=1);

namespace App\Services;

use App\Services\Common\Values;
use InvalidArgumentException;

final class SectionFile
{
    private const HEADERS = [
        'section'=>['SECCION','SECCION ELECTORAL','NUMERO DE SECCION','NUM SECCION','NO SECCION','CLAVE SECCION','SECC','SECTION'],
        'state'=>['ESTADO','ENTIDAD','ENTIDAD FEDERATIVA','CVE ENT','CVE ENTIDAD','STATE'],
        'city'=>['MUNICIPIO','MUNICIPIO ELECTORAL','CVE MUN','CVE MUNICIPIO','MUNICIPALITY'],
        'local'=>['DISTRITO LOCAL','DISTRITO ELECTORAL LOCAL','DISTRITO LOC','DL','LOCAL DISTRICT'],
        'federal'=>['DISTRITO FEDERAL','DISTRITO ELECTORAL FEDERAL','DISTRITO FED','DF','FEDERAL DISTRICT'],
        'type'=>['TIPO DISTRITO','TIPO DE DISTRITO','TIPO','DISTRICT TYPE'],
        'district'=>['DISTRITO','NUMERO DISTRITO','NUMERO DE DISTRITO','NUM DISTRITO','NO DISTRITO','DISTRICT'],
    ];

    public function read(array $file,array $input): array
    {
        $reader=new ImportFile();
        $extension=$reader->validateUpload($file);
        $separator=$input['delimiter'] ?? ',';
        if (!in_array($separator,[',',';',"\t"],true)) throw new InvalidArgumentException('Separador inválido.');
        $sheet=Values::integer($input['sheet'] ?? 0,0,199);
        $header=Values::integer($input['header'] ?? 1,1,100);
        $line=0;
        $rows=[];
        $map=[];
        $columns=[];
        foreach ($reader->readRows($file['tmp_name'],$extension,$separator,$sheet,true) as $cells) {
            if (++$line<$header) continue;
            if (count($cells)>50) throw new InvalidArgumentException('El archivo admite hasta 50 columnas.');
            foreach ($cells as $cell) Values::text($cell,256,true);
            if ($line===$header) {
                $columns=array_map(static fn($v)=>trim(str_replace("\xEF\xBB\xBF",'',$v)),$cells);
                foreach ($columns as $index=>$name) {
                    $keyName=PostalCatalog::key($name);
                    foreach (self::HEADERS as $key=>$variants) {
                        if (in_array($keyName,$variants,true)) $map[$key] ??= $index;
                    }
                }
                if (($input['action'] ?? '')==='headers') return ['columns'=>$columns,'mapping'=>$map];
                $map=$input['mapping'] ?? $map;
                if (!is_array($map) || !isset($map['section']) || array_diff_key($map,self::HEADERS)
                    || count(array_unique($map,SORT_REGULAR))!==count($map)) {
                    throw new InvalidArgumentException('Relaciona la sección y usa una columna distinta por campo.');
                }
                foreach ($map as $key=>$index) $map[$key]=Values::integer($index,0,count($columns)-1);
                continue;
            }
            if (!array_filter($cells,static fn($v)=>trim($v)!=='')) continue;
            if (count($rows)>=PersonImportService::MAX_ROWS) throw new InvalidArgumentException('Máximo 20 000 filas por archivo.');
            $rows[$line]=array_map(static fn($index)=>trim($cells[$index] ?? ''),$map);
        }
        if (!$rows) throw new InvalidArgumentException('No hay filas para importar. Revisa la hoja y el encabezado.');
        return $rows;
    }
}
