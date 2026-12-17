<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Controller;
use App\Core\Database;
use App\Core\Request;
use App\Core\Response;
use App\Repositories\CommonRepository;
use App\Services\Common\Access;
use App\Services\Common\Values;
use App\Services\Geocoding\Batches;
use App\Services\Geocoding\Geocoder;
use App\Services\Geocoding\Locations;

final class GeocodingController extends Controller
{
    private CommonRepository $repository;

    public function __construct()
    {
        parent::__construct();
        $this->repository = new CommonRepository((new Database())->getConnection());
    }

    public function configuration(Request $request, Response $response): void
    {
        $response->success((new Geocoder($this->repository))->configuration($request->method()==='PUT' ? $request->input() : null));
    }

    public function check(Request $request, Response $response): void
    {
        $response->success((new Geocoder($this->repository))->check($request->route('provider')));
    }

    private function organization(Request $request): int
    {
        (new Access($this->repository))->super();
        $organization = $this->repository->one('SELECT id FROM organizaciones WHERE uuid=?',
            [Values::binary($request->route('organization'))]);
        if (!$organization) throw new \App\Core\HttpError('Organización no disponible.',404);
        return (int) $organization['id'];
    }

    public function locations(Request $request, Response $response): void
    {
        $response->success((new Locations($this->repository))->listing($this->organization($request)));
    }

    public function manual(Request $request, Response $response): void
    {
        $response->success((new Locations($this->repository))->manual($this->organization($request),$request->route('location'),$request->input()));
    }

    public function territory(Request $request,Response $response): void
    {
        $locations = new Locations($this->repository);
        $row = $locations->get($this->organization($request),$request->route('location'));
        $response->success(['reference'=>$locations->territory($row),
            'official'=>$locations->officialTerritory($row,\App\Core\Auth::processId())]);
    }

    public function verify(Request $request, Response $response): void
    {
        $response->success((new Locations($this->repository))->verify($this->organization($request),$request->route('location'),$request->input()));
    }

    public function batches(Request $request, Response $response): void
    {
        $organization = $this->organization($request);
        $batches = new Batches($this->repository);
        if ($request->method()==='GET') {
            $response->success($batches->listing($organization));
            return;
        }
        $input = $request->input();
        if (array_diff(array_keys($input),['locations','mode','previous'])!==[] || !is_array($input['locations'] ?? null)) {
            throw new \InvalidArgumentException('Selecciona referencias del catálogo de ubicaciones autorizadas.');
        }
        $response->success($batches->start($organization,$input['locations'],Values::text($input['mode'] ?? 'configurada',24),
            (Values::text($input['previous'] ?? '',36,true) ?: null)), 'Trabajo solicitado.',202);
    }

    public function batch(Request $request, Response $response): void
    {
        $organization = $this->organization($request);
        $batches = new Batches($this->repository);
        $id = $request->route('batch');
        if ($request->method()==='PUT') $batches->control($organization,$id,Values::text($request->input('action'),24));
        $response->success($batches->detail($organization,$id));
    }

    public function review(Request $request, Response $response): void
    {
        $response->success((new Batches($this->repository))->review($this->organization($request),$request->route('batch'),
            $request->route('location'),$request->input()));
    }
}
