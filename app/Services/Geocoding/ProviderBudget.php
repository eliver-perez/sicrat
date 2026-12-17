<?php

declare(strict_types=1);

namespace App\Services\Geocoding;

use App\Repositories\CommonRepository;

final class ProviderBudget
{
    public function __construct(private CommonRepository $repository) {}

    public static function ceilings(string $provider): array
    {
        $defaults = match ($provider) {
            'geoapify'=>[3000,5,0],
            'locationiq'=>[5000,2,60],
            default=>[1,1,60],
        };
        $prefix = strtoupper($provider).'_MAX_';
        return [
            max(1,(int) env($prefix.'DAILY',$defaults[0])),
            max(1,(int) env($prefix.'SECOND',$defaults[1])),
            max(0,(int) env($prefix.'MINUTE',$defaults[2])),
        ];
    }

    private function limits(array $row): array
    {
        [$day,$second,$minute] = self::ceilings($row['proveedor']);
        $configuredMinute = (int) $row['por_minuto'];
        return [min($day,(int) $row['tope_diario']), min($second,(int) $row['por_segundo']),
            !$minute || !$configuredMinute ? max($minute,$configuredMinute) : min($minute,$configuredMinute)];
    }

    public function status(Provider $provider): array
    {
        $row = $this->repository->one('SELECT * FROM geocodificacion_proveedores WHERE proveedor=?',[$provider->id()]);
        [$day,$second,$minute] = $this->limits($row);
        return [
            'id'=>$provider->id(),'label'=>$provider->label(),'configured'=>$provider->configured(),
            'enabled'=>(bool) $row['habilitado'],'daily'=>$day,'second'=>$second,
            'minute'=>$minute,'margin'=>(int) $row['margen'],
            'last_request'=>$row['ultima_consulta'],'last_check'=>$row['ultima_comprobacion'],
            'last_error'=>$row['ultimo_error'],'availability'=>$row['disponibilidad'],'retry_at'=>$row['bloqueado_hasta'],
            'estimated'=>$this->usage($provider->id()),
            'confirmed_balance'=>null,
        ];
    }

    private function usage(string $provider): array
    {
        $row = $this->repository->one("SELECT COALESCE(SUM(unidades),0) total,
            COALESCE(SUM(CASE WHEN estado='reservado' THEN unidades END),0) reserved,
            COALESCE(SUM(operacion<>'reserva_sondeo' AND fecha>UTC_TIMESTAMP(6)-INTERVAL 1 SECOND),0) last_second,
            COALESCE(SUM(operacion<>'reserva_sondeo' AND fecha>UTC_TIMESTAMP(6)-INTERVAL 1 MINUTE),0) last_minute
            FROM geocodificacion_consumo WHERE proveedor=? AND fecha>UTC_TIMESTAMP(6)-INTERVAL 24 HOUR",[$provider]);
        return ['units'=>(float) $row['total'],'reserved'=>(float) $row['reserved'],
            'second'=>(int) $row['last_second'],'minute'=>(int) $row['last_minute']];
    }

    public function call(Provider $provider, string $operation, float $cost, ?string $lot, callable $request, ?callable $beforeSend = null): mixed
    {
        $id = $provider->id();
        $check = $operation==='comprobacion';
        try {
            $reservation = $this->repository->transaction(function () use ($provider,$id,$operation,$cost,$lot,$check,$beforeSend) {
                $row = $this->repository->one("SELECT *,GREATEST(0,COALESCE(TIMESTAMPDIFF(SECOND,UTC_TIMESTAMP(),bloqueado_hasta),0)) espera
                    FROM geocodificacion_proveedores WHERE proveedor=? FOR UPDATE",[$id]);
                if (!$row || !(int) $row['habilitado']) throw new ProviderFailure('deshabilitado');
                if (!$provider->configured() || (!$check && $row['disponibilidad']==='credenciales')) throw new ProviderFailure('credenciales');
                if ((int) $row['espera']>0) throw new ProviderFailure('espera',(int) $row['espera']);
                $usage = $this->usage($id);
                [$day,$second,$minute] = $this->limits($row);
                $limit = floor($day*(100-$row['margen'])/100);
                $prepaid = $operation==='sondeo' ? $this->repository->one("SELECT id FROM geocodificacion_consumo
                    WHERE proveedor=? AND lote=? AND operacion='reserva_sondeo' AND estado='reservado'
                    AND fecha>UTC_TIMESTAMP(6)-INTERVAL 24 HOUR ORDER BY id LIMIT 1 FOR UPDATE",[$id,$lot]) : null;
                $minimum = $operation==='alta_lote' ? $cost+1 : ($prepaid ? 0 : $cost);
                if ($minimum>$limit) throw new ProviderFailure('limite_configurado');
                if (!$prepaid && $usage['units']+$minimum>$limit) {
                    $delay = $this->repository->one("SELECT TIMESTAMPDIFF(SECOND,UTC_TIMESTAMP(),
                        DATE_ADD(MIN(fecha),INTERVAL 24 HOUR))+1 espera FROM geocodificacion_consumo
                        WHERE proveedor=? AND fecha>UTC_TIMESTAMP(6)-INTERVAL 24 HOUR",[$id])['espera'];
                    throw new ProviderFailure('espera',max(5,(int) ($delay ?? 60)));
                }
                if ($usage['second']>=$second || ($minute && $usage['minute']>=$minute)) {
                    throw new ProviderFailure('espera',$usage['second']>=$second ? 2 : 30);
                }
                if ($beforeSend!==null) $beforeSend();
                $this->repository->execute('UPDATE geocodificacion_proveedores SET ultima_consulta=UTC_TIMESTAMP() WHERE proveedor=?',[$id]);
                if ($prepaid) {
                    $this->repository->execute("UPDATE geocodificacion_consumo SET operacion='sondeo',fecha=UTC_TIMESTAMP(6) WHERE id=?",[$prepaid['id']]);
                    return (int) $prepaid['id'];
                }
                if ($operation==='alta_lote') {
                    $this->repository->execute("INSERT INTO geocodificacion_consumo
                        (proveedor,operacion,lote,unidades,estado,fecha) VALUES (?,'reserva_sondeo',?,1,'reservado',UTC_TIMESTAMP(6))",[$id,$lot]);
                }
                return $this->repository->insert("INSERT INTO geocodificacion_consumo
                    (proveedor,operacion,lote,unidades,estado,fecha) VALUES (?,?,?,?,'reservado',UTC_TIMESTAMP(6))",[$id,$operation,$lot,$cost]);
            });
        } catch (ProviderFailure $error) {
            if ($check) $this->repository->execute('UPDATE geocodificacion_proveedores SET ultima_comprobacion=UTC_TIMESTAMP() WHERE proveedor=?',[$id]);
            throw $error;
        }

        $reason = null;
        $delay = 0;
        try {
            return $request();
        } catch (ProviderFailure $error) {
            $reason = $error->reason;
            $delay = $error->retryAfter;
            throw $error;
        } finally {
            $delay = max(0,min(86400,$delay));
            $this->repository->transaction(function () use ($reservation,$id,$reason,$delay,$check) {
                $this->repository->execute("UPDATE geocodificacion_consumo SET estado='estimado' WHERE id=?",[$reservation]);
                $this->repository->execute("UPDATE geocodificacion_proveedores SET disponibilidad=?,
                    ultimo_error=COALESCE(?,ultimo_error),
                    bloqueado_hasta=CASE WHEN ?>0 THEN GREATEST(COALESCE(bloqueado_hasta,UTC_TIMESTAMP()),
                        DATE_ADD(UTC_TIMESTAMP(),INTERVAL $delay SECOND))
                        WHEN bloqueado_hasta<=UTC_TIMESTAMP() THEN NULL ELSE bloqueado_hasta END"
                    .($check ? ',ultima_comprobacion=UTC_TIMESTAMP()' : '').' WHERE proveedor=?',
                    [$reason ?? 'disponible',$reason,$delay,$id]);
            });
        }
    }
}
