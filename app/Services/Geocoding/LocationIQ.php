<?php

declare(strict_types=1);

namespace App\Services\Geocoding;

final class LocationIQ extends HttpProvider
{
    public function id(): string { return 'locationiq'; }
    public function label(): string { return 'LocationIQ'; }

    public function search(Address $address): array
    {
        [, $data] = $this->request('GET','https://us1.locationiq.com/v1/search',[
            'q'=>$address->text(),'countrycodes'=>'mx','format'=>'json','addressdetails'=>1,'normalizeaddress'=>1,
            'matchquality'=>1,'limit'=>8,'accept-language'=>'es',
        ],'key',null,true);
        if (!array_is_list($data)) throw new ProviderFailure('respuesta');
        return $this->candidates($data);
    }

    protected function candidate(array $row): Candidate
    {
        $address = $row['address'] ?? [];
        $match = $row['matchquality'] ?? [];
        $type = self::text($match['matchlevel'] ?? $row['type'] ?? '');
        $geometry = self::text($match['matchtype'] ?? '');
        $components = [];
        foreach (['street'=>['road','pedestrian'],'exterior_number'=>['house_number'],'neighborhood'=>['neighbourhood','suburb','quarter'],
            'locality'=>['village','city','town','hamlet'],'municipality'=>['municipality','county'],'state'=>['state'],
            'postal_code'=>['postcode'],'country'=>['country_code']] as $key=>$fields) {
            $components[$key] = '';
            foreach ($fields as $field) {
                if (empty($address[$field])) continue;
                $components[$key] = self::text($address[$field]);
                break;
            }
        }
        return new Candidate(Coordinates::from($row['lat'] ?? null,$row['lon'] ?? null),$components,self::text($row['display_name'] ?? ''),
            $type,$geometry,$type==='building' && $geometry==='point' && ($match['matchcode'] ?? '')==='exact',
            in_array($geometry,['interpolated','interpolation'],true),is_array($match) ? array_intersect_key($match,
                array_flip(['matchlevel','matchtype','matchcode'])) : [],[
                ['label'=>'Search by LocationIQ.com','url'=>'https://locationiq.com/'],
                ['label'=>'© OpenStreetMap contributors','url'=>'https://www.openstreetmap.org/copyright'],
            ]);
    }
}
