<?php

declare(strict_types=1);

namespace App\Services;

use InvalidArgumentException;
use OpenSpout\Common\Entity\Cell\FormulaCell;

final class ImportFile
{
    public const MAX_BYTES = 10485760;

    public function validateUpload(array $file): string
    {
        if (in_array($file['error'] ?? null, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)) throw new InvalidArgumentException('El archivo supera el límite de carga permitido por el servidor.');
        if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name'] ?? '')) throw new InvalidArgumentException('Selecciona un archivo válido.');
        if (($file['size'] ?? 0) < 1) throw new InvalidArgumentException('El archivo está vacío.');
        if (($file['size'] ?? 0) > self::MAX_BYTES || filesize($file['tmp_name']) > self::MAX_BYTES) throw new InvalidArgumentException('El archivo debe pesar como máximo 10 MB.');
        $extension = strtolower(pathinfo($file['name'] ?? '',PATHINFO_EXTENSION));
        if (!in_array($extension,['csv','xlsx'],true)) throw new InvalidArgumentException('Solo se admiten CSV y XLSX.');
        if ($extension === 'xlsx') $this->validateArchive($file['tmp_name']);
        return $extension;
    }

    public function sheets(array $file): array
    {
        $extension = $this->validateUpload($file);
        if ($extension === 'csv') return [];
        $reader = new \OpenSpout\Reader\XLSX\Reader();
        $sheets = [];
        try {
            $reader->open($file['tmp_name']);
            foreach ($reader->getSheetIterator() as $sheet) {
                $sheets[] = $sheet->getName();
                if (count($sheets) > 200) throw new InvalidArgumentException('El libro tiene demasiadas hojas.');
            }
        } catch (\OpenSpout\Common\Exception\SpoutException $exception) {
            throw new InvalidArgumentException('El XLSX está dañado o no puede leerse.',0,$exception);
        } finally { $reader->close(); }
        return $sheets;
    }

    private function validateArchive(string $path): void
    {
        $zip = new \ZipArchive();
        if ($zip->open($path) !== true) throw new InvalidArgumentException('El XLSX no es válido.');
        try {
            $total = 0;
            if ($zip->numFiles > 2000 || $zip->locateName('xl/workbook.xml') === false) throw new InvalidArgumentException('El XLSX no es válido o contiene demasiados componentes.');
            for ($index=0;$index<$zip->numFiles;$index++) {
                $entry = $zip->statIndex($index);
                $total += $entry['size'];
                if ($total > 104857600 || str_contains($entry['name'],'..') || preg_match('/(vbaProject|externalLinks|embeddings|\.bin$)/i',$entry['name'])) throw new InvalidArgumentException('No se admiten macros, objetos incrustados, vínculos externos o archivos descomprimidos de más de 100 MB.');
            }
        } finally { $zip->close(); }
    }

    public function readRows(string $path, string $extension, string $delimiter, int $selectedSheet, bool $preserveRows): \Generator
    {
        if ($extension === 'csv') {
            $handle = fopen($path,'rb');
            try { while (($row=fgetcsv($handle,0,$delimiter,'"','')) !== false) yield array_map(static fn ($value) => (string) ($value ?? ''),$row); }
            finally { fclose($handle); }
            return;
        }
        // OpenSpout lee secuencialmente; no evalúa fórmulas. Estas se rechazan explícitamente.
        $temporary = sys_get_temp_dir() . '/sicrat-xlsx-' . bin2hex(random_bytes(8));
        mkdir($temporary,0700);
        $options = new \OpenSpout\Reader\XLSX\Options();
        $options->setTempFolder($temporary);
        $options->SHOULD_PRESERVE_EMPTY_ROWS = $preserveRows;
        $reader = new \OpenSpout\Reader\XLSX\Reader($options);
        try {
            $reader->open($path);
            $index = 0;
            foreach ($reader->getSheetIterator() as $sheet) {
                if ($index++ !== $selectedSheet) continue;
                foreach ($sheet->getRowIterator() as $row) {
                    $values = [];
                    foreach ($row->getCells() as $cell) {
                        if ($cell instanceof FormulaCell) throw new InvalidArgumentException('El XLSX contiene fórmulas. Usa valores de texto o fecha.');
                        $value = $cell->getValue();
                        $values[] = $value instanceof \DateTimeInterface ? $value->format('Y-m-d') : (string) ($value ?? '');
                    }
                    yield $values;
                }
                return;
            }
            throw new InvalidArgumentException('La hoja elegida no existe.');
        } catch (\OpenSpout\Common\Exception\SpoutException $exception) {
            throw new InvalidArgumentException('El XLSX está dañado o no puede leerse.', 0, $exception);
        } finally { $reader->close(); @rmdir($temporary); }
    }
}
