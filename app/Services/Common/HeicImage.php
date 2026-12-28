<?php

declare(strict_types=1);

namespace App\Services\Common;

final class HeicImage
{
    public static function available(): bool
    {
        if (!function_exists('proc_open')) return false;
        $binary = (string)env('PERSON_PHOTO_MAGICK_BINARY','');
        try {
            if ($binary==='' && PHP_OS_FAMILY==='Darwin' && is_executable('/usr/bin/sips')) {
                return (bool)preg_match('/\bheic\b/i',self::run(['/usr/bin/sips','--formats']));
            }
            return str_starts_with($binary,'/') && is_executable($binary)
                && preg_match('/^\s*HEIC\*?\s+\S+\s+r/m',self::run([$binary,'-list','format']))===1;
        } catch (\InvalidArgumentException) { return false; }
    }

    public static function convert(string $source, string $target, int $maxPixels, int $maxEdge = 12000): void
    {
        $binary = (string) env('PERSON_PHOTO_MAGICK_BINARY', '');
        if (!function_exists('proc_open')) {
            throw new \InvalidArgumentException('La conversión HEIC no está disponible en esta instalación.');
        }
        if ($binary === '' && PHP_OS_FAMILY==='Darwin' && is_executable('/usr/bin/sips')) {
            $properties = self::run(['/usr/bin/sips','-g','pixelWidth','-g','pixelHeight',$source]);
            preg_match('/pixelWidth:\s*(\d+)/',$properties,$width);
            preg_match('/pixelHeight:\s*(\d+)/',$properties,$height);
            self::checkDimensions((int) ($width[1] ?? 0),(int) ($height[1] ?? 0),$maxPixels,$maxEdge);
            self::run(['/usr/bin/sips','-s','format','png',$source,'--out',$target]);
        } else {
            if ($binary === '' || !str_starts_with($binary,'/') || !is_executable($binary)) {
                throw new \InvalidArgumentException('La conversión HEIC no está disponible en esta instalación.');
            }
            $command = [$binary,'-limit','time','15','-limit','thread','2','-limit','memory','256MiB',
                '-limit','map','256MiB','-limit','disk','0','-limit','width',(string) $maxEdge,'-limit','height',(string) $maxEdge];
            $input = 'heic:'.$source.'[0]';
            $size = self::run([...$command,'-ping',$input,'-format','%w %h','info:']);
            preg_match('/^(\d+) (\d+)$/D',$size,$dimensions);
            self::checkDimensions((int) ($dimensions[1] ?? 0),(int) ($dimensions[2] ?? 0),$maxPixels,$maxEdge);
            self::run([...$command,$input,'-auto-orient','-strip','png:'.$target]);
        }
        clearstatcache(true,$target);
        if (!is_file($target) || !filesize($target)) throw new \InvalidArgumentException('No se pudo convertir la imagen HEIC.');
    }

    private static function checkDimensions(int $width, int $height, int $maxPixels,int $maxEdge): void
    {
        if (min($width,$height)<1 || max($width,$height)>$maxEdge || $width*$height>$maxPixels) {
            throw new \InvalidArgumentException('Imagen HEIC inválida o dimensiones excesivas.');
        }
    }

    private static function run(array $command): string
    {
        $process = proc_open($command,[0=>['file','/dev/null','r'],1=>['pipe','w'],2=>['file','/dev/null','w']],$pipes,null,null,['bypass_shell'=>true]);
        if (!is_resource($process)) throw new \InvalidArgumentException('No se pudo procesar la imagen HEIC.');
        $end = microtime(true)+20;
        $output = '';
        stream_set_blocking($pipes[1],false);
        try {
            do {
                $output .= stream_get_contents($pipes[1],4096);
                $status = proc_get_status($process);
                if (!$status['running']) break;
                if (microtime(true)>$end || strlen($output)>8192) {
                    proc_terminate($process,9);
                    throw new \InvalidArgumentException('La conversión HEIC superó el límite de procesamiento.');
                }
                usleep(25000);
            } while (true);
            $output .= stream_get_contents($pipes[1],4096);
        } finally {
            fclose($pipes[1]);
            $closed = proc_close($process);
        }
        if ($status['exitcode']!==0 && $closed!==0) throw new \InvalidArgumentException('La imagen HEIC no se puede decodificar en esta instalación.');
        return trim($output);
    }
}
