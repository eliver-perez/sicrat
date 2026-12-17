<?php

declare(strict_types=1);

namespace App\Services\Geocoding;

final class Geoapify extends HttpProvider implements BatchProvider
{
    private const BASE = 'https://api.geoapify.com/v1/';
    private const OPTIONS = ['lang'=>'es','filter'=>'countrycode:mx','format'=>'json'];

    public function id(): string { return 'geoapify'; }
    public function label(): string { return 'Geoapify'; }
    public function batchUnits(int $size): float { return 1 + $size * 0.5; }

    public function search(Address $address): array
    {
        [, $data] = $this->request('GET',self::BASE.'geocode/search',
            [...self::OPTIONS,'text'=>$address->text(),'limit'=>8],'apiKey');
        if (!isset($data['results']) || !is_array($data['results'])) throw new ProviderFailure('respuesta');
        return $this->candidates($data['results']);
    }

    public function submit(array $addresses): string
    {
        [, $data] = $this->request('POST',self::BASE.'batch/geocode/search',self::OPTIONS,'apiKey',
            array_map(fn (Address $address)=>$address->text(),$addresses));
        $id = $data['id'] ?? null;
        if (!is_string($id) || !preg_match('/^[a-zA-Z0-9_-]{1,128}$/D',$id)) throw new ProviderFailure('respuesta');
        return $id;
    }

    public function poll(string $remoteId): ?array
    {
        [$status,$data] = $this->request('GET',self::BASE.'batch/geocode/search',['id'=>$remoteId,'format'=>'json'],'apiKey');
        if ($status===202 || ($data['status'] ?? '')==='pending') return null;
        if (!array_is_list($data)) throw new ProviderFailure('respuesta');
        $result = [];
        foreach ($data as $row) {
            $text = $row['query']['text'] ?? null;
            if (!is_string($text)) throw new ProviderFailure('respuesta');
            $result[$text] = array_merge($result[$text] ?? [],$this->candidates([$row]));
        }
        return $result;
    }

    protected function candidate(array $row): Candidate
    {
        $type = self::text($row['result_type'] ?? '');
        $rank = is_array($row['rank'] ?? null) ? array_intersect_key($row['rank'],
            array_flip(['confidence','confidence_street_level','confidence_building_level','confidence_city_level','match_type'])) : [];
        $match = $rank['match_type'] ?? '';
        $building = $type==='building' && in_array($match,['full_match','match_by_building'],true)
            && is_numeric($rank['confidence_building_level'] ?? null) && (float) $rank['confidence_building_level']>=0.9;
        $components = [];
        foreach (['street'=>'street','exterior_number'=>'housenumber','neighborhood'=>'suburb','locality'=>'city',
            'municipality'=>'county','state'=>'state','postal_code'=>'postcode','country'=>'country_code'] as $key=>$field) {
            $components[$key] = self::text($row[$field] ?? ($key==='locality' ? ($row['village'] ?? '') : ''));
        }
        return new Candidate(Coordinates::from($row['lat'] ?? null,$row['lon'] ?? null),$components,self::text($row['formatted'] ?? ''),
            $type,$building ? 'point' : 'unspecified',$building,false,$rank,[
                ['label'=>'Powered by Geoapify','url'=>'https://www.geoapify.com/'],
                ['label'=>'© OpenStreetMap contributors','url'=>'https://www.openstreetmap.org/copyright'],
                ['label'=>self::text($row['datasource']['attribution'] ?? ''),'url'=>null],
            ]);
    }
}
