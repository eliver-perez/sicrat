<?php
declare(strict_types=1);

namespace App\Services;

use App\Repositories\CommonRepository;
use App\Services\Common\Values;
use App\Core\HttpError;
use InvalidArgumentException;

final class ImportGeography
{
    private const PARTS=['state','municipality','locality','neighborhood','postal_code'];
    private array $cache=[];
    private array $groups=[];
    private PostalCatalog $catalog;

    public function __construct(private CommonRepository $db,private array $options=[],private ?string $batch=null)
    {
        $this->catalog=new PostalCatalog($db);
    }

    public function options(array $input): array
    {
        $state=Values::integer($input['state'] ?? 0,0);
        $city=Values::integer($input['municipality'] ?? 0,0);
        if ($city) {
            $parent=$this->db->one('SELECT estado FROM municipios WHERE id=?',[$city]);
            if (!$parent || ($state && $state!=$parent['estado'])) throw new InvalidArgumentException('Municipio predeterminado incompatible.');
            $state=(int)$parent['estado'];
        }
        if ($state && !$this->db->one('SELECT id FROM estados WHERE id=?',[$state])) throw new InvalidArgumentException('Estado predeterminado inexistente.');
        return ['state'=>$state,'municipality'=>$city,'defaults'=>!empty($input['defaults']),
            'create'=>!empty($input['create']),'complete'=>!empty($input['complete'])];
    }

    private function lookup(string $sql,array $args): array
    {
        $key=Values::json([$sql,$args]);
        return $this->cache[$key] ??= $this->db->rows($sql,$args);
    }

    private function named(string $kind,int $city,string $text,?string $cp,?int $parent): array
    {
        [$table,$name]=PostalCatalog::table($kind);
        $key=PostalCatalog::key($text);
        if (ctype_digit($text)) {
            $byId=$this->lookup("SELECT id,codigo_postal cp,$name name".($kind==='colonia' ? ',localidad' : '')." FROM $table
                WHERE id=? AND municipio=? AND activo=1".($parent ? ' AND (localidad IS NULL OR localidad=?)' : ''),[$text,$city,...($parent ? [$parent] : [])]);
            if ($byId) return $byId;
        }
        $extra=$kind==='colonia' ? ',localidad' : '';
        $filter=$parent ? ' AND (localidad IS NULL OR localidad=?)' : '';
        $alias=$this->lookup('SELECT destino FROM geografia_alias WHERE tipo=? AND municipio=? AND alias=? AND cp IN (?,?) ORDER BY cp DESC LIMIT 1',
            [$kind,$city,$key,$cp ?? '','']);
        $criteria=$alias ? 'id=?' : '(normalizado=? OR (normalizado IS NULL AND '.$name.'=?))';
        $values=$alias ? [$alias[0]['destino']] : [$key,$text];
        $rows=$this->lookup("SELECT id,codigo_postal cp,$name name $extra FROM $table WHERE municipio=? AND activo=1 AND $criteria $filter LIMIT 100",
            [$city,...$values,...($parent ? [$parent] : [])]);
        if (!$rows && $parent && $kind==='colonia') {
            $rows=$this->lookup('SELECT c.id,c.localidad,c.colonia name,c.codigo_postal cp FROM colonias c WHERE c.localidad=? AND c.colonia=? AND c.activo=1 LIMIT 2',[$parent,$text]);
        }
        if (count($rows)===100) return array_slice($rows,0,2);
        if ($cp && count($rows)>1) {
            $matching=array_filter($rows,fn($row)=>$row['cp']===$cp);
            if ($matching) $rows=array_values($matching);
        }
        return $rows;
    }

    // Una distancia corta sólo sugiere revisar. Nunca identifica automáticamente un destino.
    private function similar(int $city,string $name,?string $cp): ?string
    {
        $key=PostalCatalog::key($name);
        if (mb_strlen($key)<5) return null;
        $filter=$cp ? 'codigo_postal=?' : 'normalizado LIKE ?';
        $candidates=$this->lookup("SELECT colonia,normalizado FROM colonias
            WHERE municipio=? AND activo=1 AND $filter LIMIT 150",[$city,$cp ?: mb_substr($key,0,3).'%']);
        foreach ($candidates as $candidate) {
            if (!$candidate['normalizado'] || abs(strlen($candidate['normalizado'])-strlen($key))>2) continue;
            if (levenshtein($candidate['normalizado'],$key)<= (mb_strlen($key)>10 ? 2 : 1)) return $candidate['colonia'];
        }
        return null;
    }

    public function resolve(array $data): array
    {
        $raw=array_map(fn($value)=>trim((string)$value),array_intersect_key($data,array_flip(self::PARTS)));
        $data=array_diff_key($data,$raw);
        ksort($raw);
        if (!array_filter($raw,fn($item)=>$item!=='') && empty($data['street']) && empty($data['exterior_number']) && empty($data['references'])) return $data;
        $group=hash('sha256',Values::json(array_map(PostalCatalog::key(...),$raw)));
        if (!isset($this->groups[$group])) {
            $this->groups[$group]=$this->propose($raw);
        }
        if ($this->batch && isset($this->groups[$group]['reason'])) {
            $this->db->execute('INSERT INTO geografia_referencias(lote,clave,original,propuesta) VALUES(?,?,?,?)
                    ON DUPLICATE KEY UPDATE total=total+VALUES(total),propuesta=VALUES(propuesta)',[$this->batch,$group,Values::json($raw),Values::json($this->groups[$group])]);
        }
        $proposal=$this->groups[$group];
        $resolved=$proposal['fields'];
        if (!empty($proposal['reason']) || !empty($proposal['create'])) {
            $resolved['_geo']=['raw'=>$raw,'group'=>$group,'pending'=>!empty($proposal['reason']),
                'reason'=>$proposal['reason'] ?? null,'create'=>$proposal['create'] ?? false];
        }
        return [...$data,...$resolved];
    }

    private function propose(array $raw): array
    {
        $fields=[];
        $default=!empty($this->options['defaults']);
        $state=($raw['state'] ?? '') ?: null;
        $city=($raw['municipality'] ?? '') ?: null;
        $name=$raw['neighborhood'] ?? '';
        $local=$raw['locality'] ?? '';
        $postal=$raw['postal_code'] ?? '';
        $reason=null;
        if (ctype_digit($postal) && strlen($postal)<5 && (int)$postal) $postal=str_pad($postal,5,'0',STR_PAD_LEFT);
        try { $cp=PostalCatalog::postal($postal); }
        catch (InvalidArgumentException) { $cp=null; $reason='CP inválido'; }
        if ($cp) $fields['postal_code']=$cp;
        if ($state) {
            $states=$this->lookup('SELECT id FROM estados WHERE '.(ctype_digit($state) ? 'id' : 'estado').'=?',[$state]);
            if (!$states) return ['fields'=>$fields,'reason'=>'Estado para revisar'];
            $state=(int)$states[0]['id'];
        } elseif ($default) $state=$this->options['state'] ?: null;
        if ($state) $fields['state']=$state;
        if (!$city && $default && (!$state || $state==$this->options['state'])) $city=(string)$this->options['municipality'];
        if ($city) {
            $matches=$this->lookup('SELECT id,estado FROM municipios WHERE '.(ctype_digit($city) ? 'id' : 'municipio').'=?'.($state ? ' AND estado=?' : '').' LIMIT 2',
                [$city,...($state ? [$state] : [])]);
            if (!$matches && empty($raw['state']) && $default && $state) {
                $matches=$this->lookup('SELECT id,estado FROM municipios WHERE '.(ctype_digit($city) ? 'id' : 'municipio').'=? LIMIT 2',[$city]);
            }
            if (count($matches)!==1) return ['fields'=>$fields,'reason'=>'Municipio sin identificar'];
            $city=$fields['municipality']=(int)$matches[0]['id'];
            $fields['state']=(int)$matches[0]['estado'];
            if ($default && (($this->options['municipality'] && $city!=$this->options['municipality']) ||
                ($this->options['state'] && $fields['state']!=$this->options['state']))) $reason='Se respetó el municipio o estado del archivo';
        } elseif ($local || $name || $cp) {
            // Inferir sólo si la evidencia devuelve un único municipio.
            $table=$name || !$local ? 'colonias' : 'localidades';
            $column=$name ? 'colonia' : 'localidad';
            $filter=$name || $local ? "g.$column=?" : 'g.codigo_postal=?';
            $rows=$this->lookup("SELECT DISTINCT m.id,m.estado FROM $table g LEFT JOIN localidades l ON l.id=".
                ($table==='colonias' ? 'g.localidad' : 'g.id')." JOIN municipios m ON m.id=COALESCE(g.municipio,l.municipio)
                WHERE g.activo=1 AND $filter".($state ? ' AND m.estado=?' : '').($cp ? ' AND g.codigo_postal=?' : '').' LIMIT 2',
                [$name ?: ($local ?: $cp),...($state ? [$state] : []),...($cp ? [$cp] : [])]);
            if (count($rows)!==1) return ['fields'=>$fields,'reason'=>'Municipio pendiente'];
            $city=$fields['municipality']=(int)$rows[0]['id'];
            $fields['state']=(int)$rows[0]['estado'];
        }
        if (!$city) return ['fields'=>$fields,'reason'=>$reason ?? 'Municipio pendiente'];
        if ($cp && !$reason && $this->lookup('SELECT id FROM colonias WHERE codigo_postal=? AND activo=1 LIMIT 1',[$cp])
            && !$this->lookup('SELECT id FROM colonias WHERE codigo_postal=? AND municipio=? AND activo=1 LIMIT 1',[$cp,$city])) {
            $reason='El CP apunta a otro municipio. Se conservó el domicilio del archivo';
        }
        if ($local) {
            $matches=$this->named('localidad',$city,$local,$cp,null);
            if (count($matches)===1) $fields['locality']=$matches[0]['id'];
            else $reason='Localidad pendiente';
        }
        if (!$name && !$cp) return array_filter(['fields'=>$fields,'reason'=>$reason]);
        $rows=$name ? $this->named('colonia',$city,$name,$cp,$fields['locality'] ?? null)
            : $this->lookup('SELECT id,codigo_postal cp,localidad FROM colonias WHERE municipio=? AND codigo_postal=? AND activo=1 LIMIT 2',[$city,$cp]);
        if ($name && !$rows && !$reason && !empty($fields['locality']) && $this->named('colonia',$city,$name,$cp,null)) {
            $reason='La colonia y la localidad requieren conciliación';
        }
        if ($name && !$rows && !$reason && ($near=$this->similar($city,$name,$cp))) {
            $reason='Nombre parecido a '.$near.'. Verifica la colonia';
        }
        if (count($rows)===1) {
            $found=$rows[0];
            $fields['neighborhood']=$found['id'];
            if ($found['localidad']) $fields['locality']=$found['localidad'];
            if (!$cp && !empty($this->options['complete']) && $found['cp']) {
                $codes=$this->lookup('SELECT DISTINCT codigo_postal FROM codigos_postales WHERE colonia=? LIMIT 2',[$found['id']]);
                if (!$codes || (count($codes)===1 && $codes[0]['codigo_postal']===$found['cp'])) $fields['postal_code']=$found['cp'];
                else $reason='Varios códigos asociados. Se dejó vacío el CP';
            }
            if ($cp && $found['cp'] && $cp!==$found['cp']) $reason='Se conservó el CP del domicilio';
        } elseif ($name && !ctype_digit($name) && !$rows && !$reason && !empty($this->options['create']) && mb_strlen($name)<=150 && PostalCatalog::key($name)!=='') {
            return ['fields'=>$fields,'create'=>true];
        } else $reason ??= $rows ? 'Varias colonias posibles' : 'Asentamiento pendiente';
        return array_filter(['fields'=>$fields,'reason'=>$reason]);
    }

    public function review(string $id,array $input): array
    {
        if (isset($input['key'])) {
            return $this->db->transaction(fn()=>$this->decide($id,$input));
        }
        return $this->remaining($id);
    }

    private function decide(string $id,array $input): array
    {
        $stage=$this->db->one('SELECT estado FROM personas_importaciones WHERE id=? FOR UPDATE',[$id]);
        if (!in_array($stage['estado'] ?? '',['revision','revisado'],true)) throw new HttpError('Revisión cerrada.',409);
        $key=Values::text($input['key'],64);
        $row=$this->db->one('SELECT * FROM geografia_referencias WHERE lote=? AND clave=? FOR UPDATE',[$id,$key]);
        if (!$row) throw new HttpError('Referencia no disponible.',404);
        $raw=json_decode($row['original'],true);
        $action=$input['action'] ?? '';
        if (!in_array($action,['link','create','pending','correct'],true)) throw new InvalidArgumentException('Acción geográfica inválida.');
        $city=Values::integer($input['municipality'] ?? 0,0);
        $choice=['action'=>$action];
        if ($action!=='pending') {
            $municipality=$this->db->one('SELECT id,estado FROM municipios WHERE id=?',[$city]);
            if (!$municipality) throw new InvalidArgumentException('Selecciona un municipio válido.');
            $choice+=['municipality'=>$city,'state'=>$municipality['estado']];
            if ($action==='link') {
                $target=$this->db->one('SELECT id,localidad FROM colonias WHERE id=? AND municipio=? AND activo=1',[$input['neighborhood'] ?? 0,$city]);
                if (!$target) throw new InvalidArgumentException('Colonia no disponible en este municipio.');
                $choice+=['neighborhood'=>$target['id'],'locality'=>$target['localidad']];
                if (!empty($input['remember'])) {
                    \App\Auth\Authorization::requireOperation('catalogs.create');
                    $proposal=json_decode($row['propuesta'],true);
                    $this->catalog->alias('colonia',$city,$raw['neighborhood'] ?? '',$proposal['fields']['postal_code'] ?? null,$target['id']);
                }
            } elseif ($action==='correct') {
                if ($city==($raw['municipality'] ?? '')) throw new InvalidArgumentException('Selecciona un municipio distinto.');
            } else {
                $choice['name']=Values::text($input['name'] ?? '',150);
                if (!$choice['name']) throw new InvalidArgumentException('Escribe el nombre para el alta.');
            }
        }
        $this->db->execute('UPDATE geografia_referencias SET decision=? WHERE lote=? AND clave=?',[Values::json($choice),$id,$key]);
        return $this->remaining($id);
    }

    private function remaining(string $id): array
    {
        return $this->db->rows('SELECT clave,original,propuesta,decision,total FROM geografia_referencias WHERE lote=? AND decision IS NULL ORDER BY clave LIMIT 50',[$id]);
    }

    // Aplicar sólo al escribir. Una previsualización cancelada nunca da de alta asentamientos.
    public function apply(array $data,string $id): array
    {
        if (empty($data['_geo'])) return $data;
        $geo=$data['_geo'];
        $choice=[];
        if ($geo['pending']) {
            $item=$this->db->one('SELECT decision FROM geografia_referencias WHERE lote=? AND clave=? FOR UPDATE',[$id,$geo['group']]);
            $choice=json_decode($item['decision'] ?? '{}',true);
            if (!$choice || $choice['action']==='pending') return $data;
            if ($choice['action']==='link' && !$this->db->one('SELECT id FROM colonias WHERE id=? AND municipio=? AND activo=1 FOR UPDATE',[$choice['neighborhood'],$choice['municipality']])) return $data;
            unset($data['neighborhood']);
            if (($data['municipality'] ?? null)!=$choice['municipality']) unset($data['locality']);
            $data=array_replace($data,array_intersect_key($choice,array_flip(self::PARTS)));
            if (empty($choice['locality']) && !empty($data['locality']) && $choice['action']==='link') unset($data['locality']);
            if ($choice['action']==='correct') {
                $raw=$geo['raw'];
                $raw['municipality']=(string)$choice['municipality'];
                $raw['state']=(string)$choice['state'];
                $proposal=$this->propose($raw);
                $data=array_replace($data,$proposal['fields']);
                $geo['reason']=$proposal['reason'] ?? null;
                $geo['create']=$proposal['create'] ?? false;
            }
            $geo['pending']=$choice['action']==='correct' && !empty($geo['reason']);
        }
        if (!empty($geo['create']) || ($choice['action'] ?? '')==='create') {
            try {
                $row=$this->catalog->save(['kind'=>'colonia','municipality'=>$data['municipality'],
                'name'=>$choice['name'] ?? $geo['raw']['neighborhood'],'cp'=>$data['postal_code'] ?? null,
                'locality'=>$data['locality'] ?? null],'importacion');
                $data['neighborhood']=$row['id'];
            } catch (InvalidArgumentException $error) {
                // El catálogo pudo cambiar después de la vista previa.
                $geo['pending']=true;
                $geo['reason']=$error->getMessage();
            }
        }
        $data['_geo']=$geo;
        return $data;
    }
}
