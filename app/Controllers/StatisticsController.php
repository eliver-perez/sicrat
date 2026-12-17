<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\{Controller,Database,Request,Response};
use App\Repositories\CommonRepository;
use App\Services\Statistics\{Geometries,Service};

final class StatisticsController extends Controller
{
    private CommonRepository $repository;
    private Service $service;

    public function __construct()
    {
        parent::__construct();
        $this->repository = new CommonRepository((new Database())->getConnection());
        $this->service = new Service($this->repository);
    }

    public function metadata(Request $request,Response $response): void
    {
        $response->success($this->service->metadata());
    }

    public function report(Request $request,Response $response): void
    {
        $response->success($this->service->report($request->route('section'),$request->query()));
    }

    public function publish(Request $request,Response $response): void
    {
        $response->success($this->service->publish());
    }

    public function geometries(Request $request,Response $response): void
    {
        $catalog = new Geometries($this->repository);
        $state = $request->query('area');
        $response->success($state===null ? ['states'=>$catalog->states()] : $catalog->state($state));
    }
}
