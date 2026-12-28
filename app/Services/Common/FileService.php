<?php

declare(strict_types=1);

namespace App\Services\Common;

use App\Core\HttpError;
use App\Repositories\CommonRepository;
use App\Services\Operations\OperationalTime;

class FileService
{
	private PrivateStorage $storage;
	private ResourceRegistry $owners;
	public function __construct(private CommonRepository $repository,?PrivateStorage $storage = null,?ResourceRegistry $owners = null)
	{
		$this->storage=$storage ?? new PrivateStorage(); $this->owners=$owners ?? new ResourceRegistry($repository);
	}
	public function listing(int $organization,?int $process,array $filters): array
	{
		$access=new Access($this->repository);
		$actor=$access->actor();
		$access->context($organization,$process,'archivos.ver',$actor);
		[$scope,$params]=$this->owners->listingPredicate($process,$actor,'archivos.ver',['personas']);
		$limit=\App\Core\Pagination::limit($filters['limit'] ?? 25);
		$offset=\App\Core\Pagination::offset($filters['offset'] ?? 0);
		$rows=$this->repository->rows("SELECT a.uuid,a.nombre_original,a.mime_type,a.tamanio,a.f_registro,a.registro_utc,a.estado
			FROM archivos a JOIN archivos_variantes v ON v.archivo=a.id AND v.variante='normal'
			WHERE a.organizacion=? AND a.proceso <=> ? AND a.estado='activo' AND ($scope)
			ORDER BY a.registro_utc DESC,a.f_registro DESC,a.id DESC LIMIT ".($limit+1).' OFFSET '.$offset,[$organization,$process,...$params]);
		foreach ($rows as &$row) {
			$row['uuid']=Values::uuidText($row['uuid']);
			$row = OperationalTime::present($row,['f_registro'=>'registro_utc']);
		}
		return ['rows'=>array_slice($rows,0,$limit),'pagination'=>\App\Core\Pagination::response($rows,$limit,$offset)];
	}
	public function upload(array $file,int $organization,?int $process,string $entity,int $record): array
	{
		$actor=(new Access($this->repository))->actor();
		$this->authorizeUpload($entity,$record,$organization,$process,$actor);
		$source=$file['tmp_name'] ?? '';
		if (in_array($file['error'] ?? null,[UPLOAD_ERR_INI_SIZE,UPLOAD_ERR_FORM_SIZE],true)) {
			throw new \InvalidArgumentException('El archivo supera el límite de carga del servidor. Elige una imagen de menor tamaño.');
		}
		if (in_array($file['error'] ?? null,[UPLOAD_ERR_INI_SIZE,UPLOAD_ERR_FORM_SIZE],true)) {
			throw new \InvalidArgumentException('La imagen supera el límite de carga de PHP. Prueba con una fotografía más pequeña.');
		}
		if (($file['error'] ?? UPLOAD_ERR_NO_FILE)!==UPLOAD_ERR_OK || !is_string($source) || !is_uploaded_file($source)) throw new \InvalidArgumentException('Carga inválida.');
		$clientPath=$file['full_path'] ?? $file['name'] ?? '';
		if (!is_string($clientPath) || $clientPath!==basename(str_replace('\\','/',$clientPath))) throw new \InvalidArgumentException('La carga no admite rutas del cliente.');
		return $this->ingestUpload($source,Values::text($file['name'] ?? null,255),$organization,$process,$entity,$record,$actor);
	}
	private function authorizeUpload(string $entity,int $record,int $organization,?int $process,int $actor): void
	{
		// El acta pertenece a una captura autorizada; no requiere el permiso genérico de archivos.
		if ($entity==='jornada_borradores') {
			$this->owners->authorize($entity,$record,$organization,$process,'write',$actor);
			return;
		}
		(new Access($this->repository))->context($organization,$process,'archivos.subir',$actor);
		$this->owners->authorize($entity,$record,$organization,$process,'write',$actor);
		$this->owners->authorize($entity,$record,$organization,$process,'write',$actor,'archivos.subir');
	}
	// El origen interno lo usa el motor de exportación, nunca una ruta recibida del navegador.
	public function ingestUpload(string $source,string $name,int $organization,?int $process,string $entity,int $record,int $actor): array
	{
		if ($name!==basename(str_replace('\\','/',$name)) || str_contains($name,'..') || preg_match('/[\x00-\x1f\x7f]/',$name) || preg_match('/\.(php\d*|phtml|phar|exe|sh|js|html|svg|mp4|mov|avi|webm)(\.|$)/i',$name)) throw new \InvalidArgumentException('Nombre de archivo no permitido.');
		$size=is_file($source) ? filesize($source) : false;
		if (!$size || $size>Values::integer(env('PRIVATE_FILE_MAX_BYTES',10485760),1024,52428800)) throw new \InvalidArgumentException('Archivo vacío o tamaño excedido.');
		$mime=(new \finfo(FILEINFO_MIME_TYPE))->file($source);
		$extension=strtolower(pathinfo($name,PATHINFO_EXTENSION));
		$allowed=['image/jpeg'=>['jpg','jpeg'],'image/png'=>['png'],'image/webp'=>['webp'],'application/pdf'=>['pdf']];
		if (!isset($allowed[$mime]) || !in_array($extension,$allowed[$mime],true)) throw new \InvalidArgumentException('El tipo real y la extensión del archivo no están permitidos.');
		$this->owners->validateFile($entity,$record,$mime);
		if ($mime==='application/pdf') {
			$handle=fopen($source,'rb'); $header=fread($handle,8); fseek($handle,max(0,$size-1024)); $tail=stream_get_contents($handle); fclose($handle);
			if (!str_starts_with($header,'%PDF-') || !str_contains($tail,'%%EOF')) throw new \InvalidArgumentException('Documento PDF inválido.');
		}
		return (new OperationLock($this->repository))->run('almacenamiento',function () use ($source,$name,$organization,$process,$entity,$record,$actor,$mime) {
			$uuid=Values::uuid(); $normal='archivos/'.$uuid.'/normal.'.($mime==='application/pdf' ? 'pdf' : 'webp');
			$paths=[$normal]; $variants=[];
			try {
				if ($mime==='application/pdf') { if (!copy($source,$this->storage->path($normal,true))) throw new ServiceFailure('No se pudo guardar el documento.'); chmod($this->storage->path($normal),0600); $variants['normal']=['path'=>$normal,'mime'=>$mime,'width'=>null,'height'=>null]; }
				else {
					$thumb='archivos/'.$uuid.'/thumb.webp'; $paths[]=$thumb;
					$processor=new ImageProcessor((int) env('IMAGE_MAX_DIMENSION',1920),(int) env('IMAGE_WEBP_QUALITY',80),(int) env('IMAGE_THUMB_DIMENSION',320));
					$dimensions=$processor->process($source,$this->storage->path($normal,true),$this->storage->path($thumb,true));
					foreach (['normal'=>$normal,'thumb'=>$thumb] as $variant=>$path) $variants[$variant]=['path'=>$path,'mime'=>'image/webp',...$dimensions[$variant]];
				}
				$id=$this->store($uuid,$organization,$process,$entity,$record,$actor,$name,$variants,$mime==='application/pdf' ? 'DOCUMENTO' : 'EVIDENCIA');
				return ['uuid'=>$uuid,'mime'=>$variants['normal']['mime'],'size'=>filesize($this->storage->path($normal)),'width'=>$variants['normal']['width'],'height'=>$variants['normal']['height']];
			} catch (\Throwable $error) { foreach ($paths as $path) $this->storage->remove($path); throw $error; }
		});
	}
	/**
	 * El propietario se crea o autoriza dentro de la misma transacción que su fotografía.
	 * Los archivos de la versión anterior se retiran después de confirmar la referencia nueva.
	 */
	public function personPhoto(?array $file, array $crop, callable $person,string $operation='replace',?string $target=null): array
	{
		$source = $file === null ? null : $this->photoSource($file);
		$actor = (new Access($this->repository))->actor();
		return (new OperationLock($this->repository))->run('almacenamiento', function () use ($source,$crop,$person,$actor,$operation,$target) {
			$createdPaths = $retiredPaths = [];
			try {
				$result = $this->repository->transaction(function () use ($source,$crop,$person,$actor,$operation,$target,&$createdPaths,&$retiredPaths) {
					$result = $person();
					if (!isset($result['record'])) return $result;
					$record = $result['record'];
					$organization = $result['organization'];
					$old = $this->repository->one('SELECT fotografia FROM personas WHERE id=? AND organizacion=? FOR UPDATE',[$record,$organization]);
					if (!$old) throw new HttpError('La persona no está disponible.',404);
					$previous = $old['fotografia'] ?? null;
					$limits = (new \App\Services\PhotoSettings($this->repository))->read();
					$gallery = $this->repository->rows("SELECT id,uuid,ruta FROM archivos WHERE entidad='personas_fotografias'
						AND entidad_id=? AND organizacion=? AND estado='activo' ORDER BY id FOR UPDATE",[$record,$organization]);
					$selected = $previous;
					if ($previous!==null && !in_array($previous,array_column($gallery,'id'),true)) {
						throw new HttpError('Verifica primero el archivo de perfil existente.',409);
					}
					if ($target !== null) {
						$selected = array_column($gallery,'id','uuid')[Values::binary($target)] ?? throw new HttpError('Fotografía no disponible en esta ficha.',404);
					}
					$instant = OperationalTime::now();
					$new = $previous;
					$processor = new ImageProcessor($limits['edge'],$limits['quality'],320,$limits['pixels'],$limits['maxEdge'],$limits['thumbnail']);
					if ($operation==='replace' && !$previous && count($gallery)>=$limits['count']) {
						throw new HttpError('La galería llegó al límite. Selecciona una fotografía para sustituir.',409);
					}
					if ($operation==='profile') {
						$new = $selected;
					} elseif ($operation==='crop') {
						$normal = $this->repository->one("SELECT ruta,sha256 FROM archivos_variantes WHERE archivo=? AND variante='normal'",[$selected]);
						$path = $this->storage->path($normal['ruta']);
						if (!is_file($path) || !hash_equals($normal['sha256'],hash_file('sha256',$path))) throw new HttpError('No se pudo verificar la fotografía.',409);
						$retiredPaths[] = $this->repository->one("SELECT ruta FROM archivos_variantes WHERE archivo=? AND variante='thumb'",[$selected])['ruta'];
						$createdPaths['thumb'] = 'archivos/fotografias/'.Values::uuid().'/thumb.webp';
						$thumb = $this->storage->path($createdPaths['thumb'],true);
						$dimensions = $processor->reframe($path,$thumb,$crop);
						$this->repository->execute("UPDATE archivos_variantes SET ruta=?,tamanio=?,sha256=?,ancho=?,alto=? WHERE archivo=? AND variante='thumb'",
							[$createdPaths['thumb'],filesize($thumb),hash_file('sha256',$thumb),$dimensions['width'],$dimensions['height'],$selected]);
					} elseif ($operation==='delete') {
						if (!$selected) return $result;
						if ($selected==$previous) {
							$new = null;
							foreach ($gallery as $item) if ($item['id']!=$selected) { $new=$item['id']; break; }
						}
					} else {
						if ($operation==='add' && count($gallery)>=$limits['count']) throw new HttpError('Se alcanzó el límite de fotografías de esta persona.',409);
						if (!$source) throw new \InvalidArgumentException('Selecciona una fotografía.');
						if (filesize($source)>$limits['bytes']) throw new \InvalidArgumentException('La fotografía supera el límite permitido.');
						$maxPixels = $limits['pixels'];
						$maxEdge = $limits['maxEdge'];
						$uuid = Values::uuid();
						$directory = "archivos/fotografias/$uuid";
						$createdPaths = ['normal'=>"$directory/normal.webp",'thumb'=>"$directory/thumb.webp"];
						$converted = null;
						try {
							if (in_array((new \finfo(FILEINFO_MIME_TYPE))->file($source),['image/heic','image/heif'],true)) {
								$converted = $this->storage->temporary();
								HeicImage::convert($source,$converted,$maxPixels,$maxEdge);
							}
							$dimensions = $processor->process($converted ?? $source,$this->storage->path($createdPaths['normal'],true),
								$this->storage->path($createdPaths['thumb'],true),$crop);
						} catch (ServiceFailure $error) {
							if (!$error->retryable && str_starts_with($error->getMessage(),'Imagen inválida')) {
								throw new \InvalidArgumentException($error->getMessage());
							}
							if (!$error->retryable && str_contains($error->getMessage(),'decodificarse')) {
								throw new \InvalidArgumentException($error->getMessage());
							}
							throw $error;
						} finally { if ($converted !== null) @unlink($converted); }
						$variants = [];
						foreach ($createdPaths as $variant=>$path) {
							$variants[$variant] = ['path'=>$path,'mime'=>'image/webp',...$dimensions[$variant]];
						}
						$instant = OperationalTime::now();
						$new = $this->store($uuid,$organization,null,'personas_fotografias',$record,$actor,'fotografia.webp',$variants,'EVIDENCIA',$instant);
						$stored = $new;
						if (($operation==='add' && $previous!==null) || ($operation==='replace' && $selected!=$previous)) $new=$previous;
					}
					if (($operation==='delete' || $operation==='replace') && $selected!==null) {
						$retiredPaths = array_column($this->repository->rows('SELECT ruta FROM archivos_variantes WHERE archivo=?',[$selected]),'ruta');
						$this->repository->execute("UPDATE archivos SET estado='eliminado',retiro_utc=? WHERE id=?",[$instant,$selected]);
					}
					$this->repository->execute('UPDATE personas SET fotografia=?,f_actualizacion=?,actualizacion_utc=? WHERE id=?',[$new,OperationalTime::local($instant),$instant,$record]);
					$result['photo'] = $this->profileReference($new,$record,$organization);
					(new AuditService($this->repository))->record($organization,null,match ($operation) {
						'delete'=>'retirar_fotografia', 'replace'=>'sustituir_fotografia', 'profile'=>'perfil_fotografia',
						'crop'=>'encuadrar_fotografia', default=>'agregar_fotografia'
					},'personas',$record,['perfil'=>$previous,'archivo'=>$selected],
						['perfil'=>$new,'archivo'=>$stored ?? $selected],[],$actor,$instant);
					return $result;
				});
			} catch (\Throwable $error) {
				$this->removePhotoPaths($createdPaths);
				throw $error;
			}
			$this->removePhotoPaths($retiredPaths);
			return $result;
		});
	}

	private function profileReference(?int $id,int $record,int $organization): ?string
	{
		if (!$id) return null;
		$row = $this->repository->one("SELECT uuid FROM archivos WHERE id=? AND organizacion=? AND entidad_id=?
			AND entidad='personas_fotografias' AND estado='activo'",[$id,$organization,$record]);
		if (!$row) throw new HttpError('La referencia de perfil no es válida.',409);
		return Values::uuidText($row['uuid']);
	}

	private function photoSource(array $file): string
	{
		$source = $file['tmp_name'] ?? null;
		if (in_array($file['error'] ?? null,[UPLOAD_ERR_INI_SIZE,UPLOAD_ERR_FORM_SIZE],true)) {
			throw new \InvalidArgumentException('El archivo supera el límite de carga de PHP. Elige una imagen más pequeña.');
		}
		if (($file['error'] ?? UPLOAD_ERR_NO_FILE)!==UPLOAD_ERR_OK || !is_string($source) || !is_uploaded_file($source)) {
			throw new \InvalidArgumentException('No se recibió una fotografía válida. Revisa el límite de carga.');
		}
		$size = filesize($source);
		$settings = (new \App\Services\PhotoSettings($this->repository))->read();
		if (!$size || $size > $settings['bytes']) {
			throw new \InvalidArgumentException('La fotografía está vacía o supera el tamaño permitido.');
		}
		$mime = (new \finfo(FILEINFO_MIME_TYPE))->file($source);
		$formats = $settings['formats'];
		if (!in_array($mime,array_map(fn($format)=>'image/'.$format,$formats),true)) {
			throw new \InvalidArgumentException('Formatos disponibles en este servidor: '.strtoupper(implode(', ',$formats)).'.');
		}
		return $source;
	}

	private function removePhotoPaths(array $paths): void
	{
		foreach ($paths as $path) {
			try { $this->storage->remove($path); }
			catch (\Throwable $error) { error_log('No fue posible limpiar una variante de fotografía; quedará para mantenimiento.'); }
		}
		if ($paths !== []) {
			try { @rmdir(dirname($this->storage->path(reset($paths)))); }
			catch (\Throwable) { /* El mantenimiento volverá a comprobar el directorio. */ }
		}
	}

	public function prunePersonPhotos(): void
	{
		(new OperationLock($this->repository))->run('almacenamiento', function () {
			$paths = glob($this->storage->path('archivos/fotografias').'/*/normal.webp') ?: [];
			$paths = [...$paths, ...(glob($this->storage->path('archivos/fotografias').'/*/thumb.webp') ?: [])];
			$active = array_flip(array_column($this->repository->rows("SELECT v.ruta FROM archivos_variantes v
				JOIN archivos a ON a.id=v.archivo JOIN personas p ON p.id=a.entidad_id AND p.organizacion=a.organizacion
				WHERE a.entidad='personas_fotografias' AND a.estado='activo'"),'ruta'));
			foreach ($paths as $path) {
				$relative = substr($path,strlen($this->storage->root())+1);
				if (!isset($active[$relative])) $this->removePhotoPaths([$relative]);
			}
		});
	}

	public function generated(string $source,int $organization,?int $process,int $export,int $actor,string $name,string $mime,?string $instant = null): int
	{
		if (!in_array($mime,['application/pdf','text/csv','application/vnd.openxmlformats-officedocument.spreadsheetml.sheet','application/zip'],true)) throw new \InvalidArgumentException('Formato de exportación inválido.');
		return (new OperationLock($this->repository))->run('almacenamiento',function () use ($source,$organization,$process,$export,$actor,$name,$mime,$instant) {
			$uuid=Values::uuid(); $path='archivos/'.$uuid.'/normal.'.pathinfo($name,PATHINFO_EXTENSION);
			if (!copy($source,$this->storage->path($path,true))) throw new ServiceFailure('No se pudo guardar la exportación.'); chmod($this->storage->path($path),0600);
			try { return $this->store($uuid,$organization,$process,'exportaciones',$export,$actor,$name,['normal'=>['path'=>$path,'mime'=>$mime,'width'=>null,'height'=>null]],'DOCUMENTO',$instant); }
			catch (\Throwable $error) { $this->storage->remove($path); throw $error; }
		});
	}
	private function store(string $uuid,int $organization,?int $process,string $entity,int $record,int $actor,string $name,array $variants,string $type,?string $instant = null): int
	{
		return $this->repository->transaction(function () use ($uuid,$organization,$process,$entity,$record,$actor,$name,$variants,$type,$instant) {
			if (!in_array($entity, ['exportaciones','personas_fotografias'], true)) {
				$this->owners->lock($entity,$record);
				$this->authorizeUpload($entity,$record,$organization,$process,$actor);
			}
			$normal=$variants['normal']; $path=$this->storage->path($normal['path']);
			$typeId=$this->repository->one('SELECT id FROM archivos_tipos WHERE codigo=?',[$type])['id'];
			$instant ??= OperationalTime::now();
			$id=$this->repository->insert("INSERT INTO archivos (uuid,organizacion,proceso,entidad,entidad_id,tipo,nombre_original,ruta,mime_type,tamanio,sha256,estado,subido_por,ancho,alto,f_registro,registro_utc) VALUES (?,?,?,?,?,?,?,?,?,?,?,'activo',?,?,?,?,?)",[Values::binary($uuid),$organization,$process,$entity,$record,$typeId,$name,$normal['path'],$normal['mime'],filesize($path),hash_file('sha256',$path),$actor,$normal['width'],$normal['height'],OperationalTime::local($instant),$instant]);
			foreach ($variants as $variant=>$info) { $path=$this->storage->path($info['path']); $this->repository->execute('INSERT INTO archivos_variantes (archivo,variante,ruta,mime,tamanio,sha256,ancho,alto) VALUES (?,?,?,?,?,?,?,?)',[$id,$variant,$info['path'],$info['mime'],filesize($path),hash_file('sha256',$path),$info['width'],$info['height']]); }
			(new AuditService($this->repository))->record($organization,$process,'subir','archivos',$id,null,['tipo'=>$type,'entidad'=>$entity,'registro'=>$record],[],$actor,$instant);
			return $id;
		});
	}
	public function authorized(string $uuid,string $variant = 'normal',bool $audit = true): array
	{
		if (!in_array($variant,['normal','thumb'],true)) throw new \InvalidArgumentException('Variante inválida.');
		$row=$this->repository->one("SELECT a.*,v.ruta variante_ruta,v.mime,v.tamanio variante_tamanio,v.sha256 variante_hash FROM archivos a JOIN archivos_variantes v ON v.archivo=a.id AND v.variante=? WHERE a.uuid=? AND a.estado='activo' AND (a.entidad<>'personas_fotografias' OR EXISTS
			(SELECT 1 FROM personas p WHERE p.id=a.entidad_id AND p.organizacion=a.organizacion))",[$variant,Values::binary($uuid)]) ?? throw new HttpError('Archivo no disponible.',404);
		$actor=(new Access($this->repository))->actor(); $process=$row['proceso']===null ? null : (int) $row['proceso'];
		$permission=match ($row['entidad']) {
			'personas_fotografias' => 'personas.ver',
			'exportaciones' => 'exportaciones.descargar',
			default => 'archivos.ver',
		};
		if ($row['entidad']==='personas_fotografias' && !\App\Core\Auth::isSuperAdmin()) $process=\App\Core\Auth::processId();
		(new Access($this->repository))->context((int) $row['organizacion'],$process,$permission,$actor);
		$this->owners->authorize($row['entidad'],(int) $row['entidad_id'],(int) $row['organizacion'],$process,'read',$actor);
		$this->owners->authorize($row['entidad'],(int) $row['entidad_id'],(int) $row['organizacion'],$process,'read',$actor,$permission);
		if ($row['entidad']==='personas') (new \App\Repositories\ScopeRepository($this->repository->connection()))->assertPerson((int) $row['entidad_id'],$permission,$process,$actor);
		$path=$this->storage->path($row['variante_ruta']);
		if (!is_file($path) || filesize($path)!=(int) $row['variante_tamanio'] || !hash_equals($row['variante_hash'],hash_file('sha256',$path))) throw new HttpError('Archivo no disponible o integridad inválida.',404);
		if ($audit) (new AuditService($this->repository))->record((int) $row['organizacion'],$process,'descargar','archivos',(int) $row['id'],null,null,['variante'=>$variant]);
		$name=$row['mime']==='image/webp' ? pathinfo($row['nombre_original'],PATHINFO_FILENAME).'.webp' : $row['nombre_original'];
		return ['path'=>$path,'mime'=>$row['mime'],'size'=>(int) $row['variante_tamanio'],'name'=>$name,'original_name'=>$row['nombre_original'],'attachment'=>!str_starts_with($row['mime'],'image/') && !($row['entidad']==='mensajes' && $row['mime']==='application/pdf')];
	}
	public function packageSources(int $organization,?int $process,array $filters = []): iterable
	{
		$last=0; $filter=''; $parameters=[];
		if (($filters['search'] ?? '')!=='') { $filter.=' AND (p.codigo_persona LIKE ? OR CONCAT_WS(\' \',p.nombre,p.paterno,p.materno) LIKE ?)'; $search='%'.$filters['search'].'%'; $parameters[]=$search; $parameters[]=$search; }
		if (($filters['section'] ?? null)!==null) { $filter.=' AND p.seccion=?'; $parameters[]=$filters['section']; }
		do {
			$rows=$this->repository->rows("SELECT a.id,a.uuid FROM archivos a LEFT JOIN personas p ON a.entidad='personas' AND p.id=a.entidad_id WHERE a.organizacion=? AND (a.proceso IS NULL OR a.proceso <=> ?) AND a.entidad NOT IN ('exportaciones','mensajes','personas_fotografias') AND a.estado='activo' AND a.id>? $filter ORDER BY a.id LIMIT 100",[$organization,$process,$last,...$parameters]);
			foreach ($rows as $row) {
				$last=(int) $row['id']; $uuid=Values::uuidText($row['uuid']);
				try { $file=$this->authorized($uuid,'normal',false); yield ['uuid'=>$uuid,...$file]; }
				catch (HttpError $error) { if (!in_array($error->statusCode,[403,404],true)) throw $error; }
			}
		} while (count($rows)===100);
	}
	public function delete(string $uuid): void
	{
		$row=$this->repository->one("SELECT * FROM archivos WHERE uuid=? AND estado='activo'",[Values::binary($uuid)]) ?? throw new HttpError('Archivo no disponible.',404);
		$actor=(new Access($this->repository))->actor(); $process=$row['proceso']===null ? null : (int) $row['proceso'];
		(new Access($this->repository))->context((int) $row['organizacion'],$process,'archivos.eliminar');
		$this->owners->authorize($row['entidad'],(int) $row['entidad_id'],(int) $row['organizacion'],$process,'write',$actor);
		$this->owners->authorize($row['entidad'],(int) $row['entidad_id'],(int) $row['organizacion'],$process,'write',$actor,'archivos.eliminar');
		if ($row['entidad']==='personas') (new \App\Repositories\ScopeRepository($this->repository->connection()))->assertPerson((int) $row['entidad_id'],'archivos.eliminar',$process);
		$this->repository->transaction(function () use ($row,$process,$actor) {
			$this->owners->lock($row['entidad'],(int)$row['entidad_id']);
			$current=$this->repository->one('SELECT estado FROM archivos WHERE id=? FOR UPDATE',[$row['id']]);
			if(($current['estado'] ?? null)!=='activo') throw new HttpError('El archivo ya fue retirado.',409);
			(new Access($this->repository))->context((int)$row['organizacion'],$process,'archivos.eliminar',$actor);
			$this->owners->authorize($row['entidad'],(int)$row['entidad_id'],(int)$row['organizacion'],$process,'write',$actor,'archivos.eliminar');
			$instant = OperationalTime::now();
			$this->repository->execute("UPDATE archivos SET estado='eliminado',retiro_utc=? WHERE id=?",[$instant,$row['id']]);
			(new AuditService($this->repository))->record((int) $row['organizacion'],$process,'baja','archivos',(int) $row['id'],['estado'=>'activo'],['estado'=>'eliminado'],[], $actor,$instant);
		});
	}
}
