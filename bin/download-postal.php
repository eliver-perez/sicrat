<?php
declare(strict_types=1);

// Los datos quedan fuera del repositorio y de la raíz pública. No reenviar el ZIP a terceros.
if (PHP_SAPI!=='cli') exit(1);
if (empty($argv[1]) || !is_dir($argv[1])) exit("php bin/download-postal.php /directorio/privado [19]\n");
$directory=realpath($argv[1]);
if (str_starts_with($directory.'/',dirname(__DIR__).'/') || $directory==='/') throw new RuntimeException('Usa una carpeta privada fuera del proyecto.');
$entity=$argv[2] ?? '00';
if (!preg_match('/^(0\d|[12]\d|3[012])$/D',$entity)) throw new InvalidArgumentException('Usa una clave de entidad de dos cifras.');
$ch=curl_init();
curl_setopt_array($ch,[CURLOPT_COOKIEFILE=>'',CURLOPT_USERAGENT=>'Mozilla/5.0 SICRAT/RC2']);
$download=static function(string $url,array $post=[]) use ($ch): string {
    curl_setopt($ch,CURLOPT_URL,$url);
    if (!$post) curl_setopt_array($ch,[CURLOPT_HTTPGET=>true,CURLOPT_REFERER=>null]);
    curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_CONNECTTIMEOUT=>15,CURLOPT_TIMEOUT=>300,
        CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS,CURLOPT_FAILONERROR=>true,CURLOPT_MAXFILESIZE=>15000000]);
    if ($post) curl_setopt_array($ch,[CURLOPT_REFERER=>$url,CURLOPT_POSTFIELDS=>http_build_query($post)]);
    $response=curl_exec($ch);
    if (!$response || curl_getinfo($ch,CURLINFO_HTTP_CODE)!==200) throw new RuntimeException('No se pudo consultar '.$url.' '.curl_error($ch));
    return $response;
};
$write=static function(string $name,string $contents) use ($directory): void {
    $path=$directory.'/'.$name;
    $temporary=tempnam($directory,'descarga-');
    try {
        if (file_put_contents($temporary,$contents)!==strlen($contents) || !rename($temporary,$path)) throw new RuntimeException("No se pudo guardar $name.");
    } finally { if (is_file($temporary)) unlink($temporary); }
};
$url='https://www.correosdemexico.gob.mx/SSLServicios/ConsultaCP/CodigoPostal_Exportar.aspx';
$html=mb_convert_encoding($download($url),'UTF-8','Windows-1252');
preg_match_all('/name="(__\w+)" id="[^"]+" value="([^"]*)"/',$html,$matches);
if (!preg_match('/id="lblfec"[^>]*>[^:]+:\s+(\p{L}+) (\d+) de (\d{4})/u',$html,$stamp) || !$matches[1]) {
    throw new RuntimeException('Verifica la fecha en la descarga oficial de SEPOMEX.');
}
$months=explode(' ','enero febrero marzo abril mayo junio julio agosto septiembre octubre noviembre diciembre');
$month=array_search(mb_strtolower($stamp[1]),$months,true);
if ($month===false || !checkdate(1+$month,(int)$stamp[2],(int)$stamp[3])) throw new RuntimeException('Fecha de catálogo desconocida.');
$date=sprintf('%04d-%02d-%02d',$stamp[3],$month+1,$stamp[2]);
$parameters=array_combine($matches[1],$matches[2])+['cboEdo'=>$entity,'rblTipo'=>'txt','btnDescarga.x'=>15,'btnDescarga.y'=>9];
$name="sepomex-$entity-$date.zip";
$zip=$download($url,$parameters);
// Al pedir una sola entidad Correos entrega el TXT directamente.
if (!str_starts_with($zip,"PK\x03\x04")) {
    if (!preg_match('/^El Cat[^\n]+\n+d_codigo\|d_asenta\|d_tipo_asenta\|D_mnpio\|/',$zip)) {
        throw new RuntimeException('Formato inesperado. Verifica el formulario de Correos de México.');
    }
    $temporary=tempnam($directory,'postal-');
    try {
        $archive=new ZipArchive();
        if ($archive->open($temporary,ZipArchive::OVERWRITE)!==true ||
            !$archive->addFromString('CPdescarga.txt',$zip) || !$archive->close()) throw new RuntimeException('No se pudo empaquetar el TXT.');
        $zip=file_get_contents($temporary);
    } finally { if (is_file($temporary)) unlink($temporary); }
}
$write($name,$zip);
$files=[];
foreach (range(1,32) as $number) {
    $code=sprintf('%02d',$number);
    if ($entity!=='00' && $entity!==$code) continue;
    $json=$download('https://gaia.inegi.org.mx/wscatgeo/v2/mgem/'.$code);
    if (!isset(json_decode($json,true,512,JSON_THROW_ON_ERROR)['datos'][0]['cvegeo'])) throw new RuntimeException("Catálogo INEGI $code no disponible.");
    $file="sicrat-inegi-$code.json";
    $write($file,$json);
    $files[$file]=hash('sha256',$json);
}
$write($name.'.json',json_encode(['url'=>$url,'date'=>$date,'sha256'=>hash('sha256',$zip),'inegi'=>$files],JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR));
echo "Origen $url\nArchivo $directory/$name\nEdición $date\nSHA-256 ".hash('sha256',$zip).PHP_EOL;
