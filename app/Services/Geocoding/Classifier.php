<?php

declare(strict_types=1);

namespace App\Services\Geocoding;

final class Classifier
{
    private const SCORE = ['inmueble'=>6,'numero_aproximado'=>5,'calle'=>4,'colonia'=>3,'localidad'=>2,'municipio'=>1,'incorrecta'=>0];

    public function evaluate(Address $address, array $candidates): array
    {
        if ($candidates === []) return ['classification'=>'sin_resultado','candidates'=>[]];
        $evaluated = array_map(fn (Candidate $candidate)=>$this->assess($address,$candidate),$candidates);
        usort($evaluated,fn ($a,$b)=>[self::SCORE[$b['precision']],count($b['matches']),-count($b['differences'])]
            <=> [self::SCORE[$a['precision']],count($a['matches']),-count($a['differences'])]);
        $best = $evaluated[0];
        $class = $best['precision'];
        if ($class!=='incorrecta') {
            foreach (array_slice($evaluated,1) as $other) {
                if ($other['precision']===$class && count($other['matches'])===count($best['matches'])
                    && hypot($other['latitude']-$best['latitude'],$other['longitude']-$best['longitude'])>0.001) {
                    $class = 'ambigua';
                    break;
                }
            }
        }
        return ['classification'=>$class,'candidates'=>array_slice($evaluated,0,3)];
    }

    private function assess(Address $address, Candidate $candidate): array
    {
        $matches = $differences = [];
        foreach ($address->normalized as $field=>$expected) {
            $actual = $candidate->components[$field] ?? '';
            if ($expected === '' || $actual === '') continue;
            if (Address::compare($field,$actual)===Address::compare($field,$expected)) $matches[] = $field;
            else $differences[] = $field;
        }
        $matched = fn (string $field)=>in_array($field,$matches,true);
        $differs = fn (string $field)=>in_array($field,$differences,true);
        $territory = $matched('country') && $matched('state') && ($matched('municipality') || $matched('locality'));
        $compatible = $territory && !$differs('municipality') && !$differs('state');
        $sameRoad = $compatible && !$differs('locality') && $matched('street');
        $sameBuilding = $sameRoad && $matched('exterior_number') && !$differs('postal_code') && !$differs('neighborhood');
        $precision = match (true) {
            !$compatible => 'incorrecta',
            $sameBuilding && $candidate->buildingEvidence => 'inmueble',
            $sameBuilding && $candidate->interpolated => 'numero_aproximado',
            $sameRoad => 'calle',
            $matched('neighborhood') && !$differs('locality') => 'colonia',
            $matched('locality') => 'localidad',
            $matched('municipality') && !$differs('locality') => 'municipio',
            default => 'incorrecta',
        };
        return [
            'precision'=>$precision,'formatted'=>$candidate->formatted,'matches'=>$matches,'differences'=>$differences,
            'components'=>$candidate->components,'geometry'=>$candidate->geometry,'type'=>$candidate->type,
            'confidence'=>$candidate->confidence,'latitude'=>$candidate->coordinates->latitude,'longitude'=>$candidate->coordinates->longitude,
            'attribution'=>$candidate->attribution,
        ];
    }
}
