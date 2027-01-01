<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Controller;
use App\Core\Request;
use App\Core\Response;
use App\Core\Database;
use App\Repositories\LocationRepository;
use App\Services\LocationService;
use InvalidArgumentException;
use Throwable;

class LocationController extends Controller
{
    private function getService(): LocationService
    {
        $database = new Database();
        $conn = $database->getConnection();

        $repository = new LocationRepository($conn);

        return new LocationService($repository);
    }

    public function geography(Request $request,Response $response): void
    {
        $repo=new \App\Repositories\CommonRepository((new Database())->getConnection());
        $catalog=new \App\Services\PostalCatalog($repo);
        if ($request->method()==='GET') {
            $response->success(match($request->query('action')) {
                'context'=>$catalog->context(),
                'review'=>$this->postalReview($catalog,$request),
                default=>$catalog->search($request->query()),
            });
            return;
        }
        $input=$request->input();
        if ($request->route('action')==='capture') {
            \App\Auth\Authorization::requireOperation(!empty($input['person']) ? 'persons.update' : 'persons.create');
            if (!empty($input['person'])) {
                $person=(new \App\Repositories\PersonIdentityRepository($repo->connection()))->person(\App\Services\Common\Values::binary($input['person']));
                (new \App\Repositories\ScopeRepository($repo->connection()))->assertPerson((int)$person['id'],'personas.editar',\App\Core\Auth::processId());
            }
            $response->success($catalog->save(array_intersect_key($input,array_flip(['kind','municipality','name','cp','locality']))));
            return;
        }
        \App\Auth\Authorization::requireOperation('catalogs.create');
        $response->success(match($request->route('action')) {
            'save'=>$catalog->save($input),
            'annotate'=>$catalog->annotate($input),
            'merge'=>(new \App\Services\PostalMerge($repo))->run($input),
            default=>throw new InvalidArgumentException('Acción inválida.'),
        });
    }

    private function postalReview(\App\Services\PostalCatalog $catalog,Request $request): array
    {
        if (!\App\Core\Auth::isSuperAdmin()) throw new \App\Core\HttpError('Acceso reservado.',403);
        \App\Auth\Authorization::requireOperation('catalogs.create');
        return $catalog->differences($request->query());
    }

    public function states(Request $request, Response $response)
    {
        try {
            $service = $this->getService();

            $countryId = null;

            $search = $request->query('search');

            $states = $service->getStates($countryId, $search);

            return $response->json([
                'success' => true,
                'data' => [
                    'states' => $states
                ]
            ]);
        } catch (Throwable $e) {
            return $response->exception($e);
        }
    }

    public function municipalities(Request $request, Response $response, string $id)
    {
        try {
            $service = $this->getService();

            $search = $request->query('search');

            $municipalities = $service->getMunicipalities($this->routeId($id), $search);

            return $response->json([
                'success' => true,
                'data' => [
                    'municipalities' => $municipalities
                ]
            ]);
        } catch (Throwable $e) {
            return $response->exception($e);
        }
    }

    public function localities(Request $request, Response $response, string $id)
    {
        try {
            $service = $this->getService();

            $municipalityId = $this->routeId($id);

            $search = $request->query('search');

            $localities = $service->getLocalities($municipalityId, $search);

            return $response->json([
                'success' => true,
                'data' => [
                    'localities' => $localities
                ]
            ]);
        } catch (Throwable $e) {
            return $response->exception($e);
        }
    }

    public function neighborhoods(Request $request, Response $response, string $id)
    {
        try {
            $service = $this->getService();

            $localityId = $this->routeId($id);

            $search = $request->query('search');

            $neighborhoods = $service->getNeighborhoods($localityId, $search);

            return $response->json([
                'success' => true,
                'data' => [
                    'neighborhoods' => $neighborhoods,
                    'postal_codes' => $service->getPostalCodes($localityId)
                ]
            ]);
        } catch (Throwable $e) {
            return $response->exception($e);
        }
    }

    public function storeState(Request $request, Response $response)
    {
        try {
            $service = $this->getService();

            $input = $request->input();

            $stateId = $service->createState($input);

            return $response->json([
                'success' => true,
                'message' => 'Estado registrado correctamente.',
                'data' => [
                    'state_id' => $stateId
                ]
            ], 201);
        } catch (Throwable $e) {
            return $response->exception($e);
        }
    }

    public function storeMunicipality(Request $request, Response $response, string $id)
    {
        try {
            $service = $this->getService();

            $input = $request->input();
            $input['state_id'] = $this->routeId($id);

            $municipalityId = $service->createMunicipality($input);

            return $response->json([
                'success' => true,
                'message' => 'Municipio registrado correctamente.',
                'data' => [
                    'municipality_id' => $municipalityId
                ]
            ], 201);
        } catch (Throwable $e) {
            return $response->exception($e);
        }
    }

    public function storeLocality(Request $request, Response $response, string $id)
    {
        try {
            $service = $this->getService();

            $input = $request->input();
            $input['municipality_id'] = $this->routeId($id);

            $localityId = $service->createLocality($input);

            return $response->json([
                'success' => true,
                'message' => 'Localidad registrada correctamente.',
                'data' => [
                    'locality_id' => $localityId
                ]
            ], 201);
        } catch (Throwable $e) {
            return $response->exception($e);
        }
    }

    private function routeId(string $value): int
    {
        if (filter_var($value, FILTER_VALIDATE_INT) === false || (int) $value <= 0) {
            throw new InvalidArgumentException('El identificador no es válido.');
        }
        return (int) $value;
    }
}
