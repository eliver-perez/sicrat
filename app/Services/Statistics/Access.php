<?php

declare(strict_types=1);

namespace App\Services\Statistics;

use App\Core\{Auth,HttpError};
use App\Repositories\{CommonRepository,ModuleRepository,PermissionRepository,ScopeRepository};

final class Access
{
    public const MODULES = [
        'personas'=>'personas', 'estructura'=>'estructura','eventos'=>'eventos','tareas'=>'tareas_metas',
        'metas'=>'tareas_metas','interacciones'=>'interacciones','peticiones'=>'peticiones_incidencias',
        'incidencias'=>'peticiones_incidencias','encuestas'=>'encuestas','finanzas'=>'finanzas','inventario'=>'inventario',
    ];
    public const SECTIONS = [
        'overview'=>'Panorama general','population'=>'Composición poblacional','territory'=>'Distribución territorial',
        'structure'=>'Composición organizacional','operations'=>'Seguimiento operativo','care'=>'Atención y solicitudes',
        'surveys'=>'Encuestas','resources'=>'Recursos','quality'=>'Calidad de información',
    ];

    public readonly int $process;
    public readonly int $organization;
    public readonly int $actor;
    public readonly array $context;
    private array $effective;
    private array $modules;

    public function __construct(private CommonRepository $repository)
    {
        $this->actor = Auth::id() ?? throw new HttpError('No autenticado.',401);
        $this->process = Auth::processId() ?? throw new HttpError('Selecciona una elección de trabajo.',422);
        $this->effective = (new PermissionRepository($repository->connection()))->require($this->actor,'estadisticas.ver',$this->process);
        $this->context = $repository->one('SELECT pe.organizacion id,o.organizacion organization,pe.proceso election
            FROM procesos_electorales pe JOIN organizaciones o ON o.id=pe.organizacion WHERE pe.id=? AND pe.estatus=1',
            [$this->process]) ?? throw new HttpError('Elección no disponible.',404);
        $this->organization = (int)$this->context['id'];
        if (!$this->effective['super'] && (int)$this->effective['user']['organizacion'] !== $this->organization) {
            throw new HttpError('Elección no disponible.',404);
        }
        $this->modules = (new ModuleRepository($repository->connection()))->enabledCodes($this->organization,$this->process);
        if (!in_array('estadisticas',$this->modules,true) || !$this->broad('estadisticas.ver')) {
            throw new HttpError('Las estadísticas requieren habilitación y alcance de elección.',403);
        }
    }

    public function allowed(string $permission): bool
    {
        return $this->effective['super'] || in_array($permission,$this->effective['rights'],true);
    }

    public function broad(string $permission): bool
    {
        return $this->effective['super'] || array_intersect(['organizacion','eleccion'],$this->effective['scopes'][$permission] ?? [])!==[];
    }

    public function source(string $entity,?string $permission=null): bool
    {
        return in_array(self::MODULES[$entity],$this->modules,true) && $this->allowed($permission ?? "$entity.ver");
    }

    public function personScope(string $permission='personas.ver'): array
    {
        [$scope,$args] = (new ScopeRepository($this->repository->connection()))->predicate($permission,$this->process);
        return ["p.organizacion=? AND ($scope) AND (
            EXISTS (SELECT 1 FROM personas_procesos pp WHERE pp.persona=p.id AND pp.proceso=? AND pp.activo=1)
            OR EXISTS (SELECT 1 FROM estructura_integrantes_procesos ep WHERE ep.persona=p.id AND ep.proceso=? AND ep.activo=1)
        )",[$this->organization,...$args,$this->process,$this->process]];
    }

    public function subsections(string $section): array
    {
        $sources = match ($section) {
            'operations'=>['eventos'=>'Eventos y brigadas','tareas'=>'Tareas','metas'=>'Metas','interacciones'=>'Interacciones'],
            'care'=>['peticiones'=>'Peticiones','incidencias'=>'Incidencias'],
            'resources'=>['finanzas'=>'Finanzas','inventario'=>'Inventario'],
            default=>[]
        };
        return array_filter($sources,fn($label,$source)=>$this->source($source)
            && ($source!=='finanzas' || $this->broad('finanzas.ver')),ARRAY_FILTER_USE_BOTH);
    }

    public function sections(): array
    {
        return array_filter(self::SECTIONS,fn($label,$section)=>match ($section) {
            'overview'=>true,
            'population','quality'=>$this->source('personas') && $this->broad('personas.ver'),
            'structure'=>$this->source('estructura'),
            'territory'=>($this->source('personas') && $this->broad('personas.ver')) ||
                ($this->source('peticiones') && $this->broad('peticiones.ver')) ||
                ($this->source('incidencias') && $this->broad('incidencias.ver')) ||
                ($this->source('eventos') && $this->broad('eventos.ver')),
            'surveys'=>$this->source('encuestas') || $this->source('encuestas','encuestas.ver_resultados'),
            default=>$this->subsections($section)!==[]
        },ARRAY_FILTER_USE_BOTH);
    }
}
