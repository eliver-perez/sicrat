<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Auth;
use App\Repositories\CommonRepository;
use App\Services\Common\{AuditService,Values};
use InvalidArgumentException;

final class PostalCatalog
{
    public function __construct(private CommonRepository $db) {}

    public static function key(string $name): string
    {
        $name=trim(preg_replace('/[^\p{L}\p{N}]+/u',' ',PersonEvidence::canonical($name)));
        $name=preg_replace('/^(?:COLONIA|COL)\s+/u','',$name);
        return trim(strtr(" $name ",[' SN '=>' SAN ',' STA '=>' SANTA ',' STO '=>' SANTO ',' FRACC '=>' FRACCIONAMIENTO ',
            ' AV '=>' AVENIDA ',' GRAL '=>' GENERAL ',' LIC '=>' LICENCIADO ']));
    }

    public static function postal(mixed $value): ?string
    {
        $cp=trim((string)$value);
        if ($cp==='' || preg_match('/^0+$/D',$cp)) return null;
        if (!preg_match('/^\d{5}$/D',$cp)) throw new InvalidArgumentException('El código postal debe contener cinco dígitos.');
        return $cp;
    }

    public function context(): array
    {
        $row=$this->db->one('SELECT IF(COUNT(DISTINCT s.estado)=1,MIN(s.estado),NULL) state,
            IF(COUNT(DISTINCT s.municipio)=1,MIN(s.municipio),NULL) municipality
            FROM secciones_procesos sp JOIN secciones_electorales s ON s.id=sp.seccion
            WHERE sp.proceso=? AND sp.activo=1',[Auth::processId()]);
        if (!$row['state'] && Auth::organizationId()) {
            $policy=(new Territory\Catalog($this->db))->effectivePolicy(Auth::organizationId(),Auth::processId(),Auth::id());
            if (count($policy)===1) {
                $code=str_pad((string)array_key_first($policy),2,'0',STR_PAD_LEFT);
                $row['state']=$this->db->one('SELECT id FROM estados WHERE estado=?',[Territory\Catalog::STATES[$code]])['id'] ?? null;
            }
        }
        return ['defaults'=>$row,'states'=>$this->db->rows('SELECT id,estado FROM estados ORDER BY estado')];
    }

    public function search(array $input): array
    {
        $kind=$input['kind'] ?? 'colonia';
        $where=['1=1'];
        $args=[];
        $query=Values::text($input['search'] ?? '',150,true);
        $city=(int)($input['municipality'] ?? 0);
        $state=(int)($input['state'] ?? 0);
        $offset=Values::integer($input['offset'] ?? 0,0,1000000);
        $admin=!empty($input['admin']);
        if ($admin) \App\Auth\Authorization::requireOperation('catalogs.create');
        $browse=!empty($input['browse']) && \App\Auth\Authorization::canAny([
            'niveles.administrar','permisos.administrar','modulos.seleccionar'
        ]);
        if ($kind==='estado') {
            $sql='SELECT e.id,e.estado name FROM estados e';
            $name='e.estado';
        } elseif ($kind==='municipio') {
            $sql='SELECT m.id,m.municipio name,m.estado state,e.estado FROM municipios m JOIN estados e ON e.id=m.estado';
            $name='m.municipio';
        } else {
            [$table,$column]=self::table($kind);
            if (!$city && !$admin && !$browse && !($kind==='colonia' && preg_match('/^\d{5}$/D',$query))) return [];
            $extra=$kind==='colonia' ? ',g.localidad locality,l.localidad' : '';
            if ($kind==='colonia' && $admin) $extra.=',(SELECT MAX(r.edicion) FROM geografia_postal r WHERE r.colonia=g.id) edition';
            $join=$kind==='colonia' ? ' LEFT JOIN localidades l ON l.id=g.localidad' : '';
            $sql="SELECT g.id,g.$column name,g.codigo_postal cp,g.origen,g.activo,g.municipio municipality,
                m.municipio,m.estado state,e.estado $extra FROM $table g JOIN municipios m ON m.id=g.municipio
                JOIN estados e ON e.id=m.estado $join";
            if (!$admin) $where[]='g.activo=1';
            if ($city) { $where[]='g.municipio=?'; $args[]=$city; }
            if ($kind==='colonia' && !empty($input['locality'])) {
                $where[]='(g.localidad IS NULL OR g.localidad=?)';
                $args[]=Values::integer($input['locality']);
            }
            if (!empty($input['id'])) { $where[]='g.id=?'; $args[]=Values::integer($input['id']); }
            if (preg_match('/^\d{5}$/D',$query)) {
                $where[]='(g.codigo_postal=? OR EXISTS (SELECT 1 FROM codigos_postales cp WHERE cp.'.$column.'=g.id AND cp.codigo_postal=?))';
                array_push($args,$query,$query);
                $query='';
            } elseif ($query!=='') {
                $where[]="(g.codigo_postal LIKE ? OR g.normalizado LIKE ? OR g.$column LIKE ? OR EXISTS
                    (SELECT 1 FROM geografia_alias a WHERE a.tipo=? AND a.destino=g.id AND a.municipio=g.municipio AND a.alias LIKE ?))";
                $key=self::key($query);
                array_push($args,$query.'%',"%$key%","%$query%",$kind,"%$key%");
                $query='';
            }
            $name="g.$column";
        }
        if ($kind==='municipio' && !empty($input['id'])) {
            $where[]='m.id=?';
            $args[]=Values::integer($input['id']);
        }
        if ($kind==='municipio' && $city) { $where[]='m.id=?'; $args[]=$city; }
        if ($state) { $where[]='e.id=?'; $args[]=$state; }
        if ($query!=='') { $where[]="$name LIKE ?"; $args[]="%$query%"; }
        $rows=$this->db->rows($sql.' WHERE '.implode(' AND ',$where)." ORDER BY $name,1 LIMIT 50 OFFSET $offset",$args);
        if ($rows && isset($table)) {
            $ids=implode(',',array_map('intval',array_column($rows,'id')));
            if ($kind==='colonia') {
                $postal=$this->db->rows("SELECT colonia,GROUP_CONCAT(DISTINCT codigo_postal ORDER BY codigo_postal SEPARATOR ', ') codes
                    FROM codigos_postales WHERE colonia IN ($ids) GROUP BY colonia");
                $codes=array_column($postal,'codes','colonia');
                foreach ($rows as &$item) {
                    $item['codes']=$codes[$item['id']] ?? $item['cp'];
                    if (!$admin && $item['codes']) {
                        $available=explode(', ',$item['codes']);
                        $item['cp']=count($available)===1 ? $available[0] : null;
                    }
                }
                unset($item);
            }
        }
        foreach ($rows as &$row) {
            $row['label']=$row['name'].(array_key_exists('cp',$row) ? ' ['.(($row['codes'] ?? $row['cp']) ?: 'Sin CP').']' : '');
            if (!$city && isset($row['municipality'])) $row['label'].=' · '.$row['municipio'].' · '.$row['estado'];
        }
        unset($row);
        if ($admin && $rows && isset($table)) {
            $aliases=$this->db->rows("SELECT destino,alias,cp FROM geografia_alias WHERE tipo=? AND destino IN ($ids)",[$kind]);
            foreach ($rows as &$item) $item['aliases']=array_values(array_filter($aliases,fn($a)=>$a['destino']==$item['id']));
        }
        return $rows;
    }

    public function differences(array $input): array
    {
        $where=['p.revision IS NOT NULL'];
        $args=[];
        $offset=Values::integer($input['offset'] ?? 0,0,1000000);
        $query=Values::text($input['search'] ?? '',150,true);
        if (!empty($input['state'])) {
            $state=$this->db->one('SELECT estado FROM estados WHERE id=?',[Values::integer($input['state'])]);
            $code=array_search($state['estado'] ?? '',Territory\Catalog::STATES,true);
            if ($code===false) return [];
            $where[]='p.entidad=?';
            $args[]=$code;
        }
        if (!empty($input['municipality'])) {
            $where[]='c.municipio=?';
            $args[]=Values::integer($input['municipality']);
        }
        if ($query!=='') {
            $where[]='(p.cp=? OR p.nombre LIKE ? OR p.municipio_fuente LIKE ? OR CONCAT(p.entidad,p.clave)=?)';
            array_push($args,$query,"%$query%","%$query%",$query);
        }
        return $this->db->rows('SELECT p.*,c.colonia local_name,c.codigo_postal local_cp FROM geografia_postal p
            LEFT JOIN colonias c ON c.id=p.colonia WHERE '.implode(' AND ',$where)." ORDER BY entidad,clave,asentamiento LIMIT 50 OFFSET $offset",$args);
    }

    public function annotate(array $input): array
    {
        $key=$input['reference'] ?? '';
        if (!is_string($key) || !preg_match('/^\d{9}$/D',$key)) throw new InvalidArgumentException('Referencia postal inválida.');
        $note=Values::text($input['note'] ?? '',500);
        return $this->db->transaction(function () use ($key,$note) {
            $args=[substr($key,0,2),substr($key,2,3),substr($key,5)];
            $where='entidad=? AND clave=? AND asentamiento=?';
            $row=$this->db->one("SELECT * FROM geografia_postal WHERE $where AND revision IS NOT NULL FOR UPDATE",$args);
            if (!$row) throw new InvalidArgumentException('Diferencia no disponible.');
            $this->db->execute("UPDATE geografia_postal SET nota=?,revisor=? WHERE $where",[$note,Auth::id(),...$args]);
            (new AuditService($this->db))->record(null,null,'revisar','geografia_postal',$key,$row,['nota'=>$note]);
            return ['saved'=>true];
        });
    }

    public static function table(string $kind): array
    {
        return match($kind) {
            'colonia'=>['colonias','colonia'],
            'localidad'=>['localidades','localidad'],
            default=>throw new InvalidArgumentException('Selecciona colonia o localidad.'),
        };
    }

    public function save(array $data,string $source='manual'): array
    {
        $kind=$data['kind'] ?? '';
        [$table,$column]=self::table($kind);
        $municipality=Values::integer($data['municipality'] ?? null);
        $name=Values::text($data['name'] ?? '',150);
        $key=self::key($name);
        if ($key==='') throw new InvalidArgumentException('Indica el nombre del asentamiento.');
        $cp=self::postal($data['cp'] ?? null);
        $id=Values::integer($data['id'] ?? 0,0);
        $locality=$kind==='colonia' && !empty($data['locality']) ? Values::integer($data['locality']) : null;
        return $this->db->transaction(function () use ($municipality,$name,$key,$cp,$table,$column,$kind,$source,$locality,$id,$data) {
            if (!$this->db->one('SELECT id FROM municipios WHERE id=? FOR UPDATE',[$municipality])) throw new InvalidArgumentException('Municipio inválido.');
            if ($locality && !$this->db->one('SELECT id FROM localidades WHERE id=? AND municipio=? AND activo=1 FOR UPDATE',[$locality,$municipality])) {
                throw new InvalidArgumentException('Localidad incompatible con el municipio.');
            }
            $same=$this->db->rows("SELECT * FROM $table WHERE municipio=? AND (normalizado=? OR $column=?) AND cp_unicidad=? AND activo=1".
                ($kind==='colonia' ? ' AND (localidad IS NULL OR ? IS NULL OR localidad=?)' : '').' LIMIT 2 FOR UPDATE',
                [$municipality,$key,$name,$cp ?? '',...($kind==='colonia' ? [$locality,$locality] : [])]);
            if (!$id && count($same)===1) return ['id'=>$same[0]['id'],'name'=>$same[0][$column],'cp'=>$same[0]['codigo_postal'],'created'=>false];
            if (count($same)>1 || ($same && $same[0]['id']!=$id)) throw new InvalidArgumentException('Hay coincidencias en el catálogo. Revisa la posible duplicidad.');
            $before=null;
            $columns=[$column=>$name,'normalizado'=>$key,'codigo_postal'=>$cp,'municipio'=>$municipality];
            if ($kind==='colonia') $columns['localidad']=$locality;
            if ($id) {
                $before=$this->db->one("SELECT * FROM $table WHERE id=? AND municipio=? FOR UPDATE",[$id,$municipality]);
                if (!$before || $this->db->one('SELECT 1 FROM geografia_fusiones WHERE tabla=? AND origen=?',[$table,$id])) throw new InvalidArgumentException('Registro no disponible.');
                $columns['activo']=Values::integer($data['active'] ?? 1,0,1);
                if ($kind==='colonia' && $locality && $this->db->one('SELECT id FROM personas_domicilios WHERE colonia=? AND localidad IS NOT NULL AND localidad<>? LIMIT 1',[$id,$locality])) throw new InvalidArgumentException('Revisa los domicilios de otras localidades.');
                $this->db->execute("UPDATE $table SET ".implode('=?,',array_keys($columns)).'=? WHERE id=?',[...array_values($columns),$id]);
                if (isset($data['aliases'])) {
                    $this->db->execute('DELETE FROM geografia_alias WHERE tipo=? AND destino=?',[$kind,$id]);
                    foreach ($data['aliases'] as $alias) $this->alias($kind,$municipality,$alias['name'],$alias['cp'] ?? null,$id);
                }
            } else {
                $columns['origen']=$source;
                $id=$this->db->insert("INSERT INTO $table (".implode(',',array_keys($columns)).') VALUES ('.implode(',',array_fill(0,count($columns),'?')).')',array_values($columns));
            }
            if ($kind==='colonia') {
                if ($before) {
                    // El CP principal cambia sin destruir las asociaciones históricas ni los CP particulares.
                    $this->db->execute('UPDATE codigos_postales SET localidad=?,municipio=? WHERE colonia=?',[$locality,$municipality,$id]);
                    $this->db->execute("UPDATE geografia_postal SET revision='Diferencia con edición administrativa' WHERE colonia=? AND (nombre<>? OR cp<>? OR ?=0)",[$id,$name,$cp ?? '',$columns['activo']]);
                }
                if ($cp && !$this->db->one('SELECT id FROM codigos_postales WHERE colonia=? AND codigo_postal=?',[$id,$cp])) {
                    $this->db->execute('INSERT INTO codigos_postales(codigo_postal,municipio,localidad,colonia) VALUES (?,?,?,?)',[$cp,$municipality,$locality,$id]);
                }
            }
            (new AuditService($this->db))->record(null,null,$before ? 'editar' : 'crear',$table,$id,$before,$columns);
            return ['id'=>$id,'name'=>$name,'cp'=>$cp,'created'=>!$before];
        });
    }

    public function alias(string $kind,int $city,string $name,?string $cp,int $target): void
    {
        [$table]=self::table($kind);
        $key=self::key(Values::text($name,150));
        if (!$key || !$this->db->one("SELECT id FROM $table WHERE municipio=? AND id=? AND activo=1",[$city,$target])) throw new InvalidArgumentException('Alias o destino inválido.');
        $this->db->execute('INSERT INTO geografia_alias(tipo,municipio,alias,cp,destino,usuario) VALUES(?,?,?,?,?,?)
            ON DUPLICATE KEY UPDATE destino=VALUES(destino),usuario=VALUES(usuario)',[$kind,$city,$key,self::postal($cp) ?? '',$target,Auth::id()]);
    }
}
