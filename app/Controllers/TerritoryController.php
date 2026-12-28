<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\{Auth,Controller,Database,HttpError,Pagination,Request,Response};
use App\Repositories\CommonRepository;
use App\Services\Common\Access;
use App\Services\Territory\{Catalog,Explorer};
use InvalidArgumentException;

final class TerritoryController extends Controller
{
    private CommonRepository $db;
    private Catalog $catalog;

    public function __construct()
    {
        parent::__construct();
        $this->db = new CommonRepository((new Database())->getConnection());
        $this->catalog = new Catalog($this->db);
    }

    public function index(Request $request, Response $response): void
    {
        $explorer = new Explorer($this->db);
        $response->success($explorer->index($this->catalog->effectivePolicy(...$explorer->context())));
    }

    public function layer(Request $request, Response $response): void
    {
        $explorer = new Explorer($this->db);
        $policy = $this->catalog->effectivePolicy(...$explorer->context());
        $bbox = $this->query($request,'bbox',true);
        if ($bbox!==null) {
            $coordinates = explode(',',$bbox);
            if (count($coordinates)!==4 || array_filter($coordinates,static fn ($value)=>!is_numeric($value))) {
                throw new InvalidArgumentException('Extensión geográfica inválida.');
            }
            [$west,$south,$east,$north] = $bbox = array_map('floatval',$coordinates);
            if (!(-180<=$west && $west<$east && $east<=180 && -90<=$south && $south<$north && $north<=90)) {
                throw new InvalidArgumentException('Extensión geográfica fuera de WGS84.');
            }
        }
        $result = $explorer->layer($policy,$this->query($request,'state'),$this->query($request,'type'),
            $this->query($request,'mode',true) ?? 'view',$this->query($request,'code',true),$bbox,
            $this->query($request,'parent_type',true),$this->query($request,'parent_code',true),
            trim($this->query($request,'search',true) ?? ''),Pagination::offset($request->queryInt('offset',0)),
            Pagination::limit($request->queryInt('limit',30)),$this->query($request,'branch',true));
        $this->versioned($request,$result);
    }

    private function versioned(Request $request, array $result): void
    {
        $json = json_encode(['success'=>true,'message'=>'OK','data'=>$result],JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $etag = 'W/"'.hash('sha256',$json).'"';
        header('ETag: '.$etag);
        header('Vary: Cookie, Accept-Encoding');
        header('Cache-Control: private, no-cache');
        header('X-Content-Type-Options: nosniff');
        foreach (explode(',',(string)$request->header('If-None-Match')) as $candidate) {
            if (preg_replace('/^W\//','',trim($candidate))===substr($etag,2) || trim($candidate)==='*') {
                http_response_code(304);
                return;
            }
        }
        \App\Core\HttpCompression::start();
        header('Content-Type: application/json; charset=utf-8');
        echo $json;
    }

    private function query(Request $request, string $name, bool $optional = false): ?string
    {
        $value = $request->query($name);
        if ($value===null && $optional) return null;
        if (!is_string($value) || strlen($value)>128 || $value==='') throw new InvalidArgumentException('Parámetro territorial inválido.');
        return $value;
    }

    public function administration(Request $request, Response $response): void
    {
        (new Access($this->db))->super();
        $organizations = $this->db->rows('SELECT id,organizacion name FROM organizaciones ORDER BY organizacion');
        $elections = $this->db->rows('SELECT id,organizacion organization,proceso name FROM procesos_electorales ORDER BY proceso');
        $organization = $request->queryInt('organization') ?? Auth::organizationId() ?? (isset($organizations[0]) ? (int)$organizations[0]['id'] : null);
        $process = $request->queryInt('process');
        if ($organization && !in_array($organization,array_map('intval',array_column($organizations,'id')),true)
            || $process && !array_filter($elections,fn ($row)=>(int)$row['id']===$process && (int)$row['organization']===$organization)) {
            throw new HttpError('Contexto territorial no disponible.',404);
        }
        $user = $request->queryInt('user');
        $account = $user ? $this->db->one('SELECT id,nombre name,usuario login FROM usuarios WHERE id=? AND organizacion=?',
            [$user,$organization]) ?? throw new HttpError('Cuenta no disponible en la organización.',404) : null;
        if ($process && $user) throw new InvalidArgumentException('Selecciona una elección o una cuenta.');
        $search = $this->query($request,'account_search',true);
        if ($search !== null && $request->method()==='GET') {
            $response->success(['accounts'=>$this->db->rows('SELECT id,nombre name,usuario login FROM usuarios
                WHERE organizacion=? AND (LOCATE(?,nombre)>0 OR LOCATE(?,usuario)>0) ORDER BY nombre,id LIMIT 30',
                [$organization,$search,$search])]);
            return;
        }
        if ($request->method()==='PUT') {
            $selection = $request->input('selection');
            if (!$organization || !array_key_exists('selection',$request->input()) || $selection!==null && !is_array($selection)) {
                throw new InvalidArgumentException('Configuración territorial incompleta.');
            }
            if ($user) $this->catalog->setUserPolicy($organization,$user,$selection);
            else $this->catalog->setPolicy($organization,$process,$selection);
        }
        $states = [];
        foreach (Catalog::STATES as $code=>$name) $states[] = ['code'=>(string)$code,'name'=>$name];
        $response->success(['releases'=>$this->catalog->inventory(),'states'=>$states,'organizations'=>$organizations,'elections'=>$elections,
            'organization'=>$organization,'process'=>$process,'account'=>$account,
            'parent'=>$organization && ($process || $user) ? (object)($this->catalog->policy($organization,null) ?? []) : null,
            'selection'=>$user ? $this->catalog->userPolicy($organization,$user) : $this->catalog->policy($organization,$process,false)]);
    }
}
