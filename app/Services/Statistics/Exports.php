<?php

declare(strict_types=1);

namespace App\Services\Statistics;

use App\Core\HttpError;
use App\Repositories\CommonRepository;
use App\Services\Common\{ExportRegistry,ExportWriter,PdfService,Values};
use App\Services\Operations\OperationalTime;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Writer\XLSX\Writer;

final class Exports
{
    private const COLUMNS = ['Sección','Conjunto','Etiqueta','Valor','Unidad','Metodología'];

    public static function register(ExportRegistry $registry,CommonRepository $repository): void
    {
        $registry->register('estadisticas','Indicadores de resultados',self::COLUMNS,
            static fn($context)=>self::rows($repository,$context),false);
        $registry->writer('estadisticas',self::write(...));
    }

    public static function filters(string $type,array $filters): array
    {
        if ($type!=='estadisticas') return [];
        $clean = Service::filters($filters);
        $section = $clean['report'] ?? 'overview';
        if ($section!=='all' && !isset(Access::SECTIONS[$section])) throw new \InvalidArgumentException('Sección inválida.');
        $clean['report'] = $section;
        $clean['_export_cutoff'] = OperationalTime::now();
        if (($clean['period'] ?? '')!=='all') {
            [$period,$previous] = Period::resolve($clean);
            // Persiste el corte original también cuando el trabajo se ejecute otro día.
            $clean['_export_period'] = [$period->from,$period->to,$previous?->from,$previous?->to];
        }
        return $clean;
    }

    public static function rows(CommonRepository $repository,array $context): iterable
    {
        $access = new Access($repository);
        $permission = $context['scope_permission'] ?? 'exportaciones.generar';
        if ($access->organization!==$context['organization'] || $access->process!==$context['process']
            || !$access->broad($permission)) throw new HttpError('La exportación requiere alcance de elección en el contexto consultado.',403);
        $filters = $context['filters'];
        $available = $access->sections();
        $section = $filters['report'] ?? 'overview';
        if ($section!=='all' && !isset($available[$section])) throw new HttpError('Sección estadística no disponible.',403);
        if ($section!=='all' && isset($filters['source']) && !isset($access->subsections($section)[$filters['source']])) {
            throw new HttpError('Origen estadístico no disponible.',403);
        }
        $sections = $section==='all' ? array_keys($available) : [$section];
        $service = new Service($repository);
        $selected = array_filter(explode(',',$filters['indicator'] ?? ''));
        $period = isset($filters['_export_period'])
            ? new Period($filters['_export_period'][0],$filters['_export_period'][1]) : new Period(null,null);
        $cutoff = $filters['_export_cutoff'] ?? null;
        foreach (['Organización'=>$access->context['organization'],'Contexto'=>$access->context['election'],
            'Periodo'=>$period->label(),'Selección'=>$section==='all' ? 'Secciones autorizadas' : ($available[$section] ?? ''),
            'Filtros'=>Values::json(array_intersect_key($filters,array_flip(['period','compare','state','mode','priority','concept','area'])))
        ] as $label=>$value) {
            yield self::row('Informe','Contexto',$label,$value);
        }
        if ($cutoff !== null) yield self::row('Informe','Contexto','Corte UTC',OperationalTime::iso($cutoff));
        foreach ($sections as $id) {
            if (!isset($available[$id])) throw new HttpError('Sección estadística no disponible.',403);
            $subsections = $access->subsections($id);
            $sources = $section==='all' && $subsections ? array_keys($subsections) : [null];
            foreach ($sources as $source) {
                $criteria = $section==='all' ? array_intersect_key($filters,array_flip(['period','from','to','compare'])) : $filters;
                if ($source!==null) $criteria['source']=$source;
                $calendar = $filters['_export_period'] ?? null;
                $compared = $calendar && $calendar[2] ? new Period($calendar[2],$calendar[3]) : null;
                $payload = $service->report($id,$criteria,false,$period,$compared,$cutoff);
                $name = $payload['title'].($source===null ? '' : ' · '.$subsections[$source]);
                foreach ($payload['metrics'] as $metric) {
                    if ($selected && !in_array($metric['id'],$selected,true)) continue;
                    yield self::row($name,'Indicadores',$metric['label'],$metric['value'],$metric['unit'],
                        $metric['definition']['source'].' · '.$metric['definition']['formula']);
                    if ($selected && $metric['previous']!==null) {
                        yield self::row($name,'Periodo anterior',$metric['label'],$metric['previous'],$metric['unit'],$payload['previous']);
                    }
                }
                if ($selected) continue;
                foreach ($payload['charts'] as $chart) foreach ($chart['rows'] as $point) {
                    yield self::row($name,$chart['label'],$point['label'],$point['value'],$chart['unit']);
                }
                foreach ($payload['tables'] as $table) foreach ($table['rows'] as $index=>$entry) {
                    foreach (array_values($entry) as $column=>$value) {
                        yield self::row($name,$table['label'],'Fila '.($index+1).' · '.$table['columns'][$column],$value);
                    }
                }
                foreach ($payload['notes'] as $note) yield self::row($name,'Metodología',$note,null);
            }
        }
    }

    private static function row(string $section,string $group,string $label,mixed $value,string $unit='',string $formula=''): array
    {
        if (is_string($value) && $unit!=='' && preg_match('/^-?[0-9]+(?:\.[0-9]+)?$/D',$value)) {
            // El cálculo ya fue efectuado con DECIMAL o enteros. OpenSpout necesita un tipo numérico.
            $value += 0;
        }
        $row = [$section,$group,$label,$value,$unit,$formula];
        return ['source_id'=>hash('sha256',Values::json($row)),...$row];
    }

    public static function write(string $format,string $path,array $descriptor,iterable $rows,array $context): void
    {
        $data = iterator_to_array($rows,false);
        $generated = OperationalTime::iso($context['generated_at'] ?? OperationalTime::now());
        $front = ['Informe','Contexto','Generación UTC',$generated,'',''];
        array_unshift($data,$front);
        if ($format==='csv') {
            unset($descriptor['writer']);
            (new ExportWriter())->write($format,$path,$descriptor,$data,$context);
            return;
        }
        if ($format==='xlsx') {
            self::workbook($path,$data);
            return;
        }
        $chart = self::chart($path,$data);
        try {
            (new PdfService())->table($path,'Indicadores de resultados',self::COLUMNS,$data,
                [...$context,'presentation'=>'statistics'],$chart ? [$chart] : []);
        } finally {
            if ($chart) unlink($chart);
        }
    }

    private static function workbook(string $path,array $data): void
    {
        $writer = new Writer();
        $writer->openToFile($path);
        try {
            $header=(new Style())->setFontBold()->setFontColor('FFFFFF')->setBackgroundColor('0F6067');
            $money=(new Style())->setFormat('#,##0.00');
            $decimal=(new Style())->setFormat('0.0');
            $text=(new Style())->setShouldWrapText();
            $sheets = [];
            foreach ($data as $row) $sheets[$row[0]][] = array_slice($row,1);
            $first = true;
            $index = 0;
            foreach ($sheets as $title=>$rows) {
                $sheet = $first ? $writer->getCurrentSheet() : $writer->addNewSheetAndMakeItCurrent();
                $sheet->setName(mb_substr($title,0,26).' '.++$index);
                $sheet->setColumnWidth(34,1);
                $sheet->setColumnWidth(49,2);
                $sheet->setColumnWidth(24,3);
                $sheet->setColumnWidth(17,4);
                $sheet->setColumnWidth(70,5);
                $first = false;
                $writer->addRow(Row::fromValues(array_slice(self::COLUMNS,1),$header));
                foreach ($rows as $row) {
                    $styles=[1=>$text,4=>$text];
                    if ($row[3]==='MXN') $styles[2]=$money;
                    if ($row[3]==='%') $styles[2]=$decimal;
                    $writer->addRow(Row::fromValuesWithStyles(array_map(ExportWriter::safeCell(...),$row),null,$styles));
                }
            }
        } finally {
            $writer->close();
        }
        chmod($path,0600);
    }

    private static function chart(string $path,array $data): ?string
    {
        $groups = [];
        foreach ($data as [$section,$set,$label,$value,$unit]) {
            if ($set==='Indicadores' || $section==='Informe' || !is_numeric($value) || $unit==='') continue;
            if ($value<0) continue;
            $group = $section.' · '.$set.' · '.$unit;
            if (count($groups[$group] ?? []) < 6) $groups[$group][] = [$label,(float)$value];
        }
        uasort($groups,static fn($a,$b)=>count($b)<=>count($a));
        $group = array_key_first($groups);
        $points = $groups[$group] ?? [];
        if (!$points || !extension_loaded('gd')) return null;
        $image = imagecreatetruecolor(650,40+25*count($points));
        $white = imagecolorallocate($image,255,255,255);
        $ink = imagecolorallocate($image,19,49,72);
        $blue = imagecolorallocate($image,15,118,110);
        imagefill($image,0,0,$white);
        $maximum = max(1,max(array_column($points,1)));
        $ascii = static fn(string $value): string => iconv('UTF-8','ASCII//TRANSLIT//IGNORE',strtr($value,[
            'á'=>'a','é'=>'e','í'=>'i','ó'=>'o','ú'=>'u','ñ'=>'n','Á'=>'A','É'=>'E','Í'=>'I','Ó'=>'O','Ú'=>'U','Ñ'=>'N'
        ])) ?: '';
        imagestring($image,4,8,8,substr($ascii($group),0,84),$ink);
        foreach ($points as $index=>[$label,$value]) {
            $top = 33 + 25*$index;
            imagestring($image,3,8,$top,substr($ascii((string)$label),0,30),$ink);
            imagefilledrectangle($image,230,$top,230+(int)round(320*$value/$maximum),$top+12,$blue);
            imagestring($image,3,562,$top,(string)$value,$ink);
        }
        $file=$path.'.png';
        imagepng($image,$file);
        imagedestroy($image);
        return $file;
    }
}
