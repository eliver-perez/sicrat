<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Controller;
use App\Core\Database;
use App\Core\HttpError;
use App\Core\Request;
use App\Core\Response;
use App\Repositories\CommonRepository;
use App\Repositories\OperationsRepository;
use App\Services\Operations\Context;
use App\Services\Operations\EventLocation;
use App\Services\Operations\RecordIndicators;
use App\Services\Operations\RecordMap;
use App\Services\Operations\RecordQuery;
use App\Services\Common\Values;
use App\Services\Operations\BaseService;
use App\Services\Operations\Catalog;
use App\Services\Operations\CaseService;
use App\Services\Operations\EventService;
use App\Services\Operations\EventParticipants;
use App\Services\Operations\EventMap;
use App\Services\Operations\EventImport;
use App\Services\Operations\GoalService;
use App\Services\Operations\InteractionService;
use App\Services\Operations\MessagingService;
use App\Services\Operations\OptionsService;
use App\Services\Operations\SurveyService;
use App\Services\Operations\TaskService;
use App\Services\Operations\TimelineService;
use App\Services\Operations\TransportService;
use App\Services\Operations\WorkMap;

class OperationsController extends Controller
{
	private CommonRepository $repository;
	public function __construct() { parent::__construct(); $this->repository=new CommonRepository((new Database())->getConnection()); }
	private function service(string $entity): BaseService
	{
		Catalog::entity($entity);
		return match($entity) {
			'interacciones'=>new InteractionService($this->repository), 'encuestas'=>new SurveyService($this->repository),
			'tareas'=>new TaskService($this->repository), 'metas'=>new GoalService($this->repository), 'eventos'=>new EventService($this->repository),
			'peticiones','incidencias'=>new CaseService($this->repository,$entity), 'transporte'=>new TransportService($this->repository), 'conversaciones'=>new MessagingService($this->repository),
		};
	}
	public function index(Request $request,Response $response): void
	{
		$service=$this->service($request->route('entity'));
		if ($request->method()==='GET') $response->success($service->listing($request->query()));
		elseif ($service instanceof TransportService) throw new HttpError('Actualiza la logística desde la persona participante.',405);
		else $response->success($service->create($request->input()),'Registro creado.',201);
	}
	public function detail(Request $request,Response $response): void
	{
		$service=$this->service($request->route('entity')); $uuid=$request->route('id');
		if ($request->method()==='PUT') {
			if ($service instanceof InteractionService || $service instanceof MessagingService) throw new HttpError('Usa la acción específica del módulo.',405);
			$result=$service->update($uuid,$request->input());
			$response->success($result ?? null,'Cambios guardados.'); return;
		}
		$response->success($service->detail($uuid));
	}
	public function related(Request $request,Response $response): void
	{
		$entity=$request->route('entity');
		if (!in_array($entity,['interacciones','encuestas','tareas','metas','eventos','peticiones','incidencias'],true)) throw new HttpError('Consulta no disponible para este recurso.',405);
		$service=$this->service($entity); $uuid=$request->route('id');
		$action=$request->route('action') ?? basename($request->path());
		$result=match($action) {
			'history'=>$service->history($uuid,$request->query()), 'files'=>$service->files($uuid,$request->query()),
			default=>throw new \InvalidArgumentException('Consulta inválida.'),
		}; $response->success($result);
	}
	public function action(Request $request,Response $response): void
	{
		$entity=$request->route('entity'); $service=$this->service($entity); $uuid=$request->route('id'); $data=$request->input(); $action=$request->route('action');
		$result=match(true) {
			$action==='comment' && in_array($entity,['tareas','eventos','peticiones','incidencias'],true)=>$service->comment($uuid,$data),
			$service instanceof SurveyService && $action==='administer'=>$service->administer($uuid,$data),
			$service instanceof SurveyService && $action==='publish'=>$service->publish($uuid,$data),
			$service instanceof SurveyService && $action==='version'=>$service->newVersion($uuid,$data),
			$service instanceof SurveyService && $action==='release'=>$service->release($uuid,$data),
			$service instanceof SurveyService && $action==='answer'=>$service->answer($uuid,$data),
			$service instanceof TaskService && $action==='assign'=>$service->assign($uuid,$data),
			$service instanceof TaskService && $action==='reopen'=>$service->reopen($uuid,$data),
			$service instanceof TaskService && $action==='state'=>$service->state($uuid,$data),
			$service instanceof GoalService && $action==='progress'=>$service->recordProgress($uuid,$data),
			$service instanceof EventService && $action==='attendance'=>$service->attendance($uuid,$data),
			$service instanceof CaseService && $action==='reassign'=>$service->reassign($uuid,$data),
			$service instanceof CaseService && $action==='close'=>$service->close($uuid,$data),
			$service instanceof CaseService && $action==='cancel'=>$service->cancel($uuid,$data),
			$service instanceof TransportService && $action==='confirm'=>$service->confirm($uuid,$data),
			$service instanceof MessagingService && $action==='send'=>$service->send($uuid,$data),
			$service instanceof MessagingService && $action==='read'=>$service->read($uuid,$data),
			$service instanceof MessagingService && $action==='mute'=>$service->mute($uuid,$data),
			$service instanceof MessagingService && $action==='membership'=>$service->membership($uuid,$data),
			default=>throw new \InvalidArgumentException('Acción inválida para este módulo.'),
		}; $response->success(is_int($result) ? ['updated'=>$result] : $result,'Acción realizada.');
	}
	public function query(Request $request,Response $response): void
	{
		$service=$this->service($request->route('entity')); $uuid=$request->route('id'); $action=$request->route('action');
		$result=match(true) {
			$service instanceof SurveyService && $action==='versions'=>$service->versions($uuid,$request->query()),
			$service instanceof SurveyService && $action==='results'=>$service->results($uuid,$request->query()),
			$service instanceof SurveyService && $action==='applications'=>$service->applications($uuid,$request->query()),
			$service instanceof TaskService && $action==='items'=>$service->items($uuid,$request->query()),
			$service instanceof GoalService && $action==='children'=>$service->children($uuid,$request->query()),
			$service instanceof EventService && $action==='participants'=>$service->participants($uuid,$request->query()),
			$service instanceof MessagingService && $action==='messages'=>$service->messages($uuid,$request->query()),
			$service instanceof MessagingService && $action==='members'=>$service->members($uuid,$request->query()),
			default=>throw new \InvalidArgumentException('Consulta inválida para este módulo.'),
		}; $response->success($result);
	}
	public function people(Request $request,Response $response): void { $response->success((new OptionsService($this->repository))->people($request->route('entity'),$request->query())); }
    public function recordTools(Request $request,Response $response): void
    {
        $entity = Catalog::choice($request->route('entity'),RecordQuery::ENTITIES);
        $repository = new OperationsRepository($this->repository->connection());
        $context = new Context($repository);
        $filters = $request->query();
        $process = $context->process();
        $query = new RecordQuery($repository,$entity);
        $tool = $request->route('tool');
        $result = match ($tool) {
            'options'=>$query->options($filters),
            'create-options'=>$query->choices($process,'crear'),
            'indicators'=>(new RecordIndicators($repository,$entity))->report($filters,$process),
            'map'=>(new RecordMap($repository,$entity))->map($filters),
            'municipalities'=>$this->recordMunicipalities($repository,$context,$entity,$process,$filters),
            'sites'=>(new EventLocation($repository))->sites(
                $context->require($entity,$process,$entity.'.'.Catalog::choice($filters['action'] ?? 'crear',['crear','editar']))['organization'],
                $filters),
            default=>throw new HttpError('Consulta no disponible.',404),
        };
        $response->success($result);
    }

    private function recordMunicipalities(OperationsRepository $repository,Context $context,string $entity,int $process,array $filters): array
    {
        Catalog::choice($entity,['peticiones','incidencias']);
        $action = Catalog::choice($filters['action'] ?? 'crear',['crear','editar']);
        $context->require($entity,$process,$entity.'.'.$action);
        return $repository->page("SELECT m.id,CONCAT_WS(', ',m.municipio,e.estado) nombre FROM municipios m
            JOIN estados e ON e.id=m.estado WHERE CONCAT_WS(' ',m.municipio,e.estado) LIKE ? ORDER BY m.municipio,e.estado,m.id",
            ['%'.Values::text($filters['search'] ?? '',150,true).'%'],$filters);
    }

    public function workMap(Request $request,Response $response): void
    {
        $service = new WorkMap($this->repository,$request->route('entity'));
        $data = $request->method() === 'GET' ? $request->query() : $request->input();
        $result = match ($request->route('tool')) {
            'map' => $service->map($data),
            'choices' => $service->choices($data),
            'sites' => $service->sites($data),
            'site' => $request->method() === 'POST' && $request->route('id') ? $service->location($request->route('id'),$data) : throw new HttpError('Indica la actividad que deseas actualizar.',405),
            default => throw new HttpError('Consulta geográfica no disponible.',404),
        };
        $response->success($result);
    }

    public function taskSelection(Request $request,Response $response): void
    {
        $data = $request->input();
        $selection = !empty($data['available']) ? null : $data;
        $response->success((new OptionsService($this->repository))->people('tareas',
            ['action'=>'editar','assignment'=>true,'search'=>$data['search'] ?? '','offset'=>$data['offset'] ?? 0],$selection));
    }

	public function capabilities(Request $request,Response $response): void
	{
		$process=\App\Core\Auth::processId();
		$organization=$process ? $this->repository->one('SELECT organizacion FROM procesos_electorales WHERE id=?',[$process])['organizacion'] : null;
		$modules=$organization===null ? [] : (new \App\Repositories\ModuleRepository($this->repository->connection()))->catalog((int) $organization,$process);
		$election=$process ? $this->repository->one('SELECT uuid,proceso nombre FROM procesos_electorales WHERE id=?',[$process]) : null;
		if ($election) $election['uuid']=\App\Services\Common\Values::uuidText($election['uuid']);
		$response->success(['election'=>$election,'modules'=>array_values(array_map(static fn($module)=>['code'=>$module['codigo'],'enabled'=>$module['habilitado'] && (bool) $module['implementado']],$modules))]);
	}
	public function elections(Request $request,Response $response): void { $response->success((new OptionsService($this->repository))->elections($request->query())); }
	public function approvers(Request $request,Response $response): void { $response->success((new OptionsService($this->repository))->approvers($request->route('entity'),$request->query())); }
	public function timeline(Request $request,Response $response): void { $response->success((new TimelineService($this->repository))->activity($request->route('id'),$request->query())); }
	public function personActions(Request $request,Response $response): void
	{
		$response->success((new OptionsService($this->repository))->personActions($request->route('id')));
	}
	public function types(Request $request,Response $response): void { $response->success((new EventService($this->repository))->types($request->query(),$request->method()==='GET' ? null : $request->input(),$request->route('id'))); }
    public function eventTools(Request $request,Response $response): void
    {
        $event = $request->route('id');
        $action = $request->route('tool') ?? basename($request->path());
        $data = $request->method()==='GET' ? $request->query() : $request->input();
        $participants = new EventParticipants($this->repository);
        $import = new EventImport($this->repository);
        $result = match ($action) {
            'candidates'=>$participants->options($event,$data),
            'selection'=>$participants->select($event,$data,false),
            'invite'=>$participants->select($event,$data,true),
            'confirm-attendance'=>$participants->batch($event,$data),
            'event-map'=>(new EventMap($this->repository))->map($data),
            'event-selection'=>(new EventMap($this->repository))->choices($data),
            'event-sites'=>(new EventService($this->repository))->sites($data),
            'sheets','upload'=>$import->upload($event,$request->file('file') ?? [],$data,$action==='sheets'),
            'imports'=>$import->listingBatches($event,$data),
            default=>throw new HttpError('Acción de evento no disponible.',404),
        };
        $response->success($result);
    }
    public function eventImportReport(Request $request,Response $response): void
    {
        $id = $request->route('batch');
        $report = (new EventImport($this->repository))->incidentReport($request->route('id'),$id);
        // La autorización se comprueba al abrir el cursor, antes de enviar encabezados.
        $report->rewind();
        header('Content-Type: text/csv; charset=UTF-8');
        header('Content-Disposition: attachment; filename="incidencias-evento-'.$id.'.csv"');
        header('Cache-Control: private, no-store');
        header('X-Content-Type-Options: nosniff');
        $file = fopen('php://output','wb');
        fwrite($file,"\xEF\xBB\xBF");
        foreach ($report as $row) {
            fputcsv($file,array_map(\App\Services\Common\ExportWriter::safeCell(...),$row),',','"','');
        }
        fclose($file);
    }
    public function eventImportRead(Request $request,Response $response): void
    {
        $action = Catalog::choice($request->route('tool'),['status','results']);
        $response->success((new EventImport($this->repository))->command($request->route('id'),$request->route('batch'),$action,$request->query()));
    }
    public function eventImportWrite(Request $request,Response $response): void
    {
        $action = Catalog::choice($request->route('tool'),['configure','geography','review','decide','confirm','resume']);
        $response->success((new EventImport($this->repository))->command($request->route('id'),$request->route('batch'),$action,$request->input()));
    }
	public function categories(Request $request,Response $response): void {
		$service=new \App\Services\Operations\CaseCategories($this->repository);$kind=$request->route('kind');
		$response->success($request->method()==='GET' ? $service->categories($kind,$request->query()) : $service->save($kind,$request->route('id'),$request->input()));
	}
	public function indicators(Request $request,Response $response): void { $response->success((new GoalService($this->repository))->indicators()); }
	public function transportSummary(Request $request,Response $response): void { $response->success((new TransportService($this->repository))->summary($request->query())); }
	public function transportMap(Request $request,Response $response): void { $response->success((new TransportService($this->repository))->map($request->query())); }
	public function transportCoordinators(Request $request,Response $response): void { $response->success((new TransportService($this->repository))->coordinators($request->query())); }
	public function contacts(Request $request,Response $response): void { $response->success((new MessagingService($this->repository))->contacts($request->query())); }
	public function policy(Request $request,Response $response): void { $response->success((new MessagingService($this->repository))->policy($request->query(),$request->method()==='PUT' ? $request->input() : null)); }
	public function outgoing(Request $request,Response $response): void { $response->success(['id'=>(new MessagingService($this->repository))->outgoing($request->input())],'Comunicación autorizada en cola.',202); }
	public function qr(Request $request,Response $response): void { $response->success((new EventService($this->repository))->qr($request->route('id'),$request->route('participant'))); }
	public function surveyResponse(Request $request,Response $response): void
	{
		$service=new SurveyService($this->repository);
		if ($request->method()==='PUT') $service->correct($request->route('id'),$request->route('response'),$request->input());
		$response->success($service->response($request->route('id'),$request->route('response')));
	}
	public function receipts(Request $request,Response $response): void { $response->success((new MessagingService($this->repository))->receipts($request->route('id'),$request->route('message'),$request->query())); }
	public function moderate(Request $request,Response $response): void { (new MessagingService($this->repository))->moderate($request->route('id'),$request->route('message'),$request->input()); $response->success(); }
}
