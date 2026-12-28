<?php

declare(strict_types=1);

namespace App\Services\Common;

class ImageProcessor
{
	public function __construct(private int $maximum = 1920,private int $quality = 80,private int $thumbnail = 320, private int $maxPixels = 24000000, private int $maxEdge = 24000000,private int $thumbQuality = 85) {}
	public function process(string $source,string $normal,string $thumb, ?array $crop = null): array
	{
		if (!extension_loaded('gd') || !function_exists('imagewebp')) throw new ServiceFailure('Se requiere GD con soporte WebP para procesar imágenes.',false);
		$info=@getimagesize($source);
		if (!$info || !in_array($info[2],[IMAGETYPE_JPEG,IMAGETYPE_PNG,IMAGETYPE_WEBP],true) || $info[0]<1 || $info[1]<1 || $info[0]*$info[1]>$this->maxPixels || max($info[0],$info[1])>$this->maxEdge) throw new ServiceFailure('Imagen inválida o dimensiones excesivas.',false);
		$budget = ini_parse_quantity((string)ini_get('memory_limit'));
		$estimate = $info[0]*$info[1]*10 + min($this->maximum**2,$info[0]*$info[1])*6 + 8388608;
		if ($budget>0 && memory_get_usage(true)+$estimate>$budget) throw new ServiceFailure('Imagen inválida o demasiado grande para la memoria disponible.',false);
		$image=match ($info[2]) { IMAGETYPE_JPEG=>@imagecreatefromjpeg($source),IMAGETYPE_PNG=>@imagecreatefrompng($source),IMAGETYPE_WEBP=>@imagecreatefromwebp($source) };
		if (!$image) throw new ServiceFailure('La imagen no puede decodificarse.',false);
		try {
			if ($info[2]===IMAGETYPE_JPEG) {
				if (!function_exists('exif_read_data')) throw new ServiceFailure('Se requiere EXIF para corregir orientación JPEG.',false);
				$exif=@exif_read_data($source,'IFD0'); $orientation=(int) ($exif['Orientation'] ?? 1);
				if (in_array($orientation,[2,4,5,7],true)) imageflip($image,in_array($orientation,[2,5,7],true) ? IMG_FLIP_HORIZONTAL : IMG_FLIP_VERTICAL);
				$rotation=match ($orientation) { 3=>180,6,7=>-90,5,8=>90,default=>0 };
				if ($rotation!==0) { $rotated=imagerotate($image,$rotation,0); if (!$rotated) throw new ServiceFailure('No se pudo orientar la imagen.',false); $image=$rotated; }
			}
			$edge = max(320,min(4096,$this->maximum));
			// El navegador ya redujo algunas fotos. Sólo reutilizar un único cuadro WebP
			// decodificado por GD, sin contenedor extendido, EXIF, GPS ni datos anexos.
			if ($crop!==null && $info[2]===IMAGETYPE_WEBP && max($info[0],$info[1])<=$edge
				&& $this->simpleWebp($source)) {
				if (!copy($source,$normal)) throw new ServiceFailure('No se pudo guardar la imagen.');
				chmod($normal,0600);
				$normalInfo = ['width'=>imagesx($image),'height'=>imagesy($image)];
			} else {
				$normalInfo=$this->variant($image,$normal,$edge,null);
			}
			$thumbInfo=$this->variant($image,$thumb,max(64,min(640,$this->thumbnail)), $crop);
			return ['normal'=>$normalInfo,'thumb'=>$thumbInfo];
		} finally { unset($image); }
	}
	private function simpleWebp(string $source): bool
	{
		$header = file_get_contents($source,false,null,0,20);
		if (strlen($header)!==20 || substr($header,0,4)!=='RIFF' || substr($header,8,8)!=='WEBPVP8 ') return false;
		$size = filesize($source);
		$chunk = unpack('V',substr($header,16,4))[1];
		return unpack('V',substr($header,4,4))[1]+8===$size && 20+$chunk+($chunk%2)===$size;
	}

	public function reframe(string $source,string $path,array $crop): array
	{
		$image = @imagecreatefromwebp($source);
		if (!$image) throw new ServiceFailure('La fotografía privada no puede decodificarse.',false);
		return $this->variant($image,$path,$this->thumbnail,$crop);
	}

	private function variant(\GdImage $source,string $path,int $maximum, ?array $crop): array
	{
		$sourceWidth = imagesx($source);
		$sourceHeight = imagesy($source);
		$x = $y = 0;
		if ($crop !== null) {
			$height = max(1,(int)round(min($sourceHeight,$sourceWidth*4/3)/$crop['zoom']));
			$width = min($sourceWidth,max(1,(int)round($height*3/4)));
			$x = (int)round(($sourceWidth-$width)*$crop['x']);
			$y = (int)round(($sourceHeight-$height)*$crop['y']);
			$sourceWidth = $width;
			$sourceHeight = $height;
		}
		$ratio = min(1, $maximum / max($sourceWidth, $sourceHeight));
		$width = max(1, (int) round($sourceWidth * $ratio));
		$height = max(1, (int) round($sourceHeight * $ratio));
		$target=imagecreatetruecolor($width,$height); imagealphablending($target,false); imagesavealpha($target,true);
		imagefilledrectangle($target,0,0,$width,$height,imagecolorallocatealpha($target,0,0,0,127));
		try {
			imagecopyresampled($target,$source,0,0,$x,$y,$width,$height,$sourceWidth,$sourceHeight);
			if (!imagewebp($target,$path,max(1,min(100,$crop===null ? $this->quality : $this->thumbQuality)))) throw new ServiceFailure('No se pudo escribir la imagen.');
			chmod($path,0600);
			return ['width'=>$width,'height'=>$height];
		} finally { unset($target); }
	}
}
