<?php

declare(strict_types=1);

namespace App\Services\Geocoding;

use App\Core\HttpError;
use App\Repositories\CommonRepository;
use App\Services\Common\Access;
use App\Services\Common\AuditService;
use App\Services\Common\Values;

final class Geocoder
{
    private array $providers;
    private ProviderBudget $budget;
    private const NAMES = ['geoapify'=>'Geoapify','locationiq'=>'LocationIQ'];

    public function __construct(private CommonRepository $repository, ?array $providers = null)
    {
        $this->providers = $providers ?? [
            'geoapify'=>new Geoapify((string) env('GEOAPIFY_API_KEY','')),
            'locationiq'=>new LocationIQ((string) env('LOCATIONIQ_ACCESS_TOKEN','')),
        ];
        $this->budget = new ProviderBudget($repository);
    }

    public function configuration(?array $data = null): array
    {
        (new Access($this->repository))->super();
        if ($data !== null) {
            $this->repository->transaction(function () use ($data) {
                $previous = $this->settings();
                $mode = $data['mode'] ?? $previous['modalidad'];
                $principal = $data['primary'] ?? $previous['principal'];
                if (!in_array($mode,['automatica',...array_keys($this->providers)],true) || !is_string($principal) || !isset($this->providers[$principal])) {
                    throw new \InvalidArgumentException('Selecciona una modalidad y un proveedor válidos.');
                }
                $this->repository->execute('UPDATE geocodificacion_config SET modalidad=?,principal=? WHERE id=1',[$mode,$principal]);
                if (isset($data['provider'])) {
                    $provider = $this->provider($data['provider']);
                    $row = $this->budget->status($provider);
                    $values = [
                        Values::integer($data['enabled'] ?? (int) $row['enabled'],0,1),
                        Values::integer($data['daily'] ?? $row['daily'],1,1000000),
                        Values::integer($data['second'] ?? $row['second'],1,500),
                        Values::integer($data['minute'] ?? $row['minute'],0,30000),
                        Values::integer($data['margin'] ?? $row['margin'],0,90),
                    ];
                    // Un límite de servidor evita aumentos accidentales sobre el plan efectivo.
                    $ceilings = ProviderBudget::ceilings($provider->id());
                    foreach ([$values[1],$values[2],$values[3]] as $index=>$value) {
                        if ($ceilings[$index]>0 && ($value>$ceilings[$index] || $value===0)) {
                            throw new \InvalidArgumentException('El límite supera el tope autorizado en el servidor.');
                        }
                    }
                    $this->repository->execute('UPDATE geocodificacion_proveedores SET habilitado=?,tope_diario=?,por_segundo=?,por_minuto=?,margen=? WHERE proveedor=?',
                        [...$values,$provider->id()]);
                }
                (new AuditService($this->repository))->record(null,null,'configurar','geocodificacion',null,$previous,
                    ['modalidad'=>$mode,'principal'=>$principal,'proveedor'=>$data['provider'] ?? null]);
            });
        }
        $settings = $this->settings();
        return ['mode'=>$settings['modalidad'],'primary'=>$settings['principal'],
            'providers'=>array_values(array_map($this->budget->status(...),$this->providers))];
    }

    private function settings(): array
    {
        return $this->repository->one('SELECT modalidad,principal FROM geocodificacion_config WHERE id=1');
    }

    public function order(string $mode = 'configurada'): array
    {
        $settings = $this->settings();
        if ($mode==='configurada') $mode = $settings['modalidad'];
        if ($mode!=='automatica') return [$this->provider($mode)];
        $main = $this->provider($settings['principal']);
        $others = array_filter($this->providers,fn (Provider $provider)=>$provider!==$main);
        return [$main,...array_values($others)];
    }

    public function provider(mixed $id): Provider
    {
        if (!is_string($id) || !isset($this->providers[$id])) throw new \InvalidArgumentException('Proveedor desconocido.');
        return $this->providers[$id];
    }

    public function check(string $id): array
    {
        (new Access($this->repository))->super();
        $provider = $this->provider($id);
        $public = new Address(['locality'=>'Miguel Alemán','municipality'=>'Miguel Alemán','state'=>'Tamaulipas']);
        try {
            $this->budget->call($provider,'comprobacion',1,null,fn ()=>$provider->search($public));
            $result = 'disponible';
        } catch (ProviderFailure $error) {
            $result = $error->reason;
        }
        return ['result'=>$result,'provider'=>$this->budget->status($provider)];
    }

    public function call(Provider $provider, string $action, float $units, ?string $lot, callable $request, ?callable $beforeSend = null): mixed
    {
        return $this->budget->call($provider,$action,$units,$lot,$request,$beforeSend);
    }

    public static function label(?string $provider): ?string { return $provider===null ? null : (self::NAMES[$provider] ?? null); }
}
