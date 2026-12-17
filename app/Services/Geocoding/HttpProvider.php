<?php

declare(strict_types=1);

namespace App\Services\Geocoding;

use App\Core\Http\HttpClient;
use App\Core\Http\HttpException;

abstract class HttpProvider implements Provider
{
    public function __construct(private string $secret, private ?\Closure $transport = null) {}

    public function configured(): bool { return $this->secret !== ''; }

    protected function request(string $method, string $url, array $query, string $key, ?array $body = null, bool $allowEmpty = false): array
    {
        if (!$this->configured()) throw new ProviderFailure('credenciales');
        $query[$key] = $this->secret;
        $options = ['headers'=>['Accept'=>'application/json'],'connect_timeout'=>5,'timeout'=>18];
        if ($body !== null) $options['json'] = $body;
        try {
            $transport = $this->transport ?? HttpClient::request(...);
            $response = $transport($method,$url.'?'.http_build_query($query,'','&',PHP_QUERY_RFC3986),$options);
        } catch (HttpException $error) {
            throw new ProviderFailure($error->getCode()===28 ? 'timeout' : 'conexion');
        }
        if ($allowEmpty && $response->statusCode===404) return [200,[]];
        if ($response->statusCode===429) {
            $header = $response->header('Retry-After') ?? '';
            $delay = ctype_digit($header) ? (int) $header : max(0,(strtotime($header) ?: 0)-time());
            $daily = stripos($response->body,'day')!==false || stripos($response->body,'daily')!==false;
            throw new ProviderFailure($daily ? 'cuota' : 'frecuencia',max($daily ? 3600 : 60,$delay));
        }
        if (in_array($response->statusCode,[401,403],true)) throw new ProviderFailure('credenciales');
        if (!$response->successful()) throw new ProviderFailure($response->serverError() ? 'proveedor' : 'solicitud');
        try {
            return [$response->statusCode,$response->json()];
        } catch (HttpException) {
            throw new ProviderFailure('respuesta');
        }
    }

    protected function candidates(array $rows): array
    {
        $result = [];
        foreach (array_slice($rows,0,8) as $row) {
            if (!is_array($row)) continue;
            try { $result[] = $this->candidate($row); }
            catch (\InvalidArgumentException) { /* El candidato no contiene coordenadas utilizables. */ }
        }
        return $result;
    }

    protected static function text(mixed $value): string
    {
        return is_scalar($value) ? mb_substr(trim((string) $value),0,450) : '';
    }

    abstract protected function candidate(array $row): Candidate;
}
