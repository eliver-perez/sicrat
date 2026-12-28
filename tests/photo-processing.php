<?php

declare(strict_types=1);

use App\Services\Common\ImageProcessor;

require dirname(__DIR__).'/vendor/autoload.php';

// Texturas sintéticas reproducibles. No se requieren fotografías del padrón.
$directory = sys_get_temp_dir().'/gallery-'.bin2hex(random_bytes(8));
mkdir($directory,0700);
$source = $directory.'/input.jpg';
$normal = $directory.'/normal.webp';
$thumb = $directory.'/thumb.webp';
$processor = new ImageProcessor(1920,90,320,24000000,12000,85);
$crop = ['x'=>.5,'y'=>.5,'zoom'=>1];
mt_srand(20261227);
try {
    $example = imagecreatetruecolor(960,1280);
    imagefilledrectangle($example,300,200,960,900,0x123f6b);
    foreach (['png','webp'] as $format) {
        $save = 'image'.$format;
        $save($example,$source);
        clearstatcache();
        $processor->process($source,$normal,$thumb,$crop);
        if (getimagesize($normal)[0]!==960 || getimagesize($thumb)[1]!==320) throw new RuntimeException('Variante inválida de '.$format);
        if ($format==='webp' && hash_file('sha256',$source)!==hash_file('sha256',$normal)) {
            throw new RuntimeException('Se recodificó un WebP simple y validado.');
        }
        unlink($normal);
        unlink($thumb);
    }
    unset($example);
    foreach ([[1280,1024,1],[2160,2880,5],[4200,3000,10],[4000,5500,25]] as [$width,$height,$target]) {
        $image = imagecreatetruecolor($width,$height);
        for ($y=0;$y<$height;$y++) {
            $green = (int)(175*$y/$height);
            for ($x=0;$x<$width;$x++) {
                $red = (int)(170*$x/$width);
                $grain = mt_rand(0,75);
                $blue = (int)(130*(1-$x/$width))+40;
                imagesetpixel($image,$x,$y,(($red+$grain)<<16) | (($green+$grain)<<8) | ($blue+$grain));
            }
        }
        $low = 65;
        $high = 100;
        $best = $distance = PHP_INT_MAX;
        while ($low<=$high) {
            $quality = intdiv($low+$high,2);
            imagejpeg($image,$source,$quality);
            clearstatcache(true,$source);
            $size = filesize($source);
            if ($size<=25*1048576 && abs($size-$target*1048576)<$distance) {
                $best = $quality;
                $distance = abs($size-$target*1048576);
            }
            if ($size>$target*1048576) $high=$quality-1;
            else $low=$quality+1;
        }
        imagejpeg($image,$source,$best);
        unset($image);
        clearstatcache();
        $input = filesize($source);
        $processor->process($source,$normal,$thumb,$crop);
        clearstatcache();
        [$w,$h,$type]=getimagesize($normal);
        [$tw,$th,$thumbType]=getimagesize($thumb);
        if ($type!==IMAGETYPE_WEBP || $thumbType!==IMAGETYPE_WEBP || $tw!==240 || $th!==320
            || max($w,$h)!==min(1920,max($width,$height)) || abs($w/$h-$width/$height)>.001) {
            throw new RuntimeException('Dimensiones, proporción o formato incorrectos.');
        }
        $full = filesize($normal);
        $small = filesize($thumb);
        printf("%dx%d\t%d\t%dx%d\t%d\t%dx%d\t%d\t%.2f%%\n",
            $width,$height,$input,$w,$h,$full,$tw,$th,$small,100*(1-($full+$small)/$input));
    }
} finally {
    foreach ([$source,$normal,$thumb] as $path) if (is_file($path)) unlink($path);
    rmdir($directory);
}
