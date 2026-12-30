<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Controller;
use App\Core\Database;
use App\Core\Request;
use App\Core\Response;
use App\Repositories\CommonRepository;
use App\Services\PersonPhotoService;
use App\Repositories\PersonIdentityRepository;
use App\Services\PersonIdentityService;

class PersonIdentityController extends Controller
{
    private function service(): PersonIdentityService { return new PersonIdentityService(new PersonIdentityRepository((new Database())->getConnection())); }

    private function manualInput(Request $request): array
    {
        $values=$request->input();
        unset($values['_geo']);
        return $values;
    }

    public function store(Request $request, Response $response): void
    {
        $db = (new Database())->getConnection();
        $identity = new PersonIdentityService(new PersonIdentityRepository($db));
        $file = $request->file('photo');
        $person = $file === null || ($file['error'] ?? null) === UPLOAD_ERR_NO_FILE
            ? $identity->create($this->manualInput($request))
            : (new PersonPhotoService(new CommonRepository($db)))->create($file,$this->manualInput($request),$identity);
        if (!$person['created']) {
            $response->json(['success' => false, 'message' => $person['blocked'] ? 'Ya existe una persona con ese identificador.' : 'Hay posibles coincidencias. Revisa antes de continuar.', 'data' => $person], 409);
            return;
        }
        $response->success(['id' => $person['uuid'], 'code' => $person['code']], 'Persona registrada.', 201);
    }

    public function photoSettings(Request $request, Response $response): void
    {
        $settings = new \App\Services\PhotoSettings(new CommonRepository((new Database())->getConnection()));
        $response->success($settings->manage($request->method()==='GET' ? null : $request->input()));
    }

    public function gallery(Request $request, Response $response): void
    {
        $service = new PersonPhotoService(new CommonRepository((new Database())->getConnection()));
        $response->success($service->gallery($request->route('id')));
    }

    public function photo(Request $request, Response $response): void
    {
        $needsUpload = in_array($request->input('action','replace'),['add','replace'],true);
        $file = $request->method()==='DELETE' || !$needsUpload ? null : ($request->file('photo') ?? []);
        $photo = (new PersonPhotoService(new CommonRepository((new Database())->getConnection())))->change($request->route('id'),$file,$request->input());
        $response->success(['photo'=>$photo],$request->method()==='DELETE' ? 'Fotografía retirada.' : 'Fotografía actualizada.');
    }

    public function merge(Request $request, Response $response): void
    {
        $db=new CommonRepository((new Database())->getConnection());
        $response->success((new \App\Services\PersonMerge($db))->run($request->input()));
    }

    public function show(Request $request, Response $response): void { if (!is_uuid($request->route('id'))) throw new \App\Core\HttpError('La persona no está disponible.',404); $response->success($this->service()->detail($request->route('id'))); }
    public function update(Request $request, Response $response): void { $response->success($this->service()->update($request->route('id'), $this->manualInput($request)), 'Información guardada.'); }
    public function participation(Request $request, Response $response): void { $this->service()->participation($request->route('id'), $request->input()); $response->success(null, 'Participación actualizada.'); }
    public function mapSettings(Request $request, Response $response): void { $response->success($this->service()->mapSettings($request->route('id'),$request->method()==='GET' ? null : $request->input())); }
    public function policy(Request $request, Response $response): void { $response->success($this->service()->policy($request->route('id'), $request->method() === 'GET' ? null : $request->input()), 'Configuración de identidad.'); }
    public function duplicates(Request $request, Response $response): void
    {
        $service = $this->service();
        $data = $request->input();
        $response->success($service->inspect($service->organization($data['organization'] ?? null), $service->normalize($data)));
    }
}
