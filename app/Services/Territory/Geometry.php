<?php

declare(strict_types=1);

namespace App\Services\Territory;

use InvalidArgumentException;

final class Geometry
{
    public static function bounds(array $geometry, bool $allowPoint): array
    {
        $coordinates = $geometry['coordinates'] ?? null;
        $bounds = [INF, INF, -INF, -INF];
        $add = static function ($point) use (&$bounds): void {
            if (!is_array($point) || !array_is_list($point) || count($point)!==2
                || !(is_int($point[0]) || is_float($point[0])) || !(is_int($point[1]) || is_float($point[1]))
                || !is_finite($point[0]) || !is_finite($point[1]) || abs($point[0]) > 180 || abs($point[1]) > 90) {
                throw new InvalidArgumentException('Coordenadas inválidas para WGS84.');
            }
            [$x,$y] = $point;
            $bounds = [min($bounds[0],$x),min($bounds[1],$y),max($bounds[2],$x),max($bounds[3],$y)];
        };
        if (($geometry['type'] ?? '')==='Point' && $allowPoint) {
            $add($coordinates);
            return $bounds;
        }
        foreach (self::polygons($geometry) as $polygon) {
            if (!$polygon || !array_is_list($polygon)) throw new InvalidArgumentException('Polígono sin anillos.');
            foreach ($polygon as $ring) {
                if (!is_array($ring) || !array_is_list($ring) || count($ring)<4 || $ring[0]!==end($ring)) {
                    throw new InvalidArgumentException('Anillo abierto o incompleto.');
                }
                foreach ($ring as $point) $add($point);
            }
        }
        return $bounds;
    }

    private static function polygons(array $geometry): array
    {
        $coordinates = $geometry['coordinates'] ?? null;
        if (!is_array($coordinates) || !array_is_list($coordinates) || !$coordinates) {
            throw new InvalidArgumentException('Geometría vacía.');
        }
        return match ($geometry['type'] ?? '') {
            'Polygon'=>[$coordinates], 'MultiPolygon'=>$coordinates,
            default=>throw new InvalidArgumentException('Tipo geométrico incompatible.'),
        };
    }

    public static function position(array $geometry, float $longitude, float $latitude, float $meters): string
    {
        $scaleY = 111_195;
        $scaleX = $scaleY*cos(deg2rad($latitude));
        $inside = false;
        foreach (self::polygons($geometry) as $polygon) {
            $insidePolygon = false;
            foreach ($polygon as $ring) {
                for ($i=1,$length=count($ring);$i<$length;$i++) {
                    [$ax,$ay] = $ring[$i-1];
                    [$bx,$by] = $ring[$i];
                    $x = ($ax-$longitude)*$scaleX;
                    $y = ($ay-$latitude)*$scaleY;
                    $dx = ($bx-$ax)*$scaleX;
                    $dy = ($by-$ay)*$scaleY;
                    $lengthSquared = $dx*$dx+$dy*$dy;
                    $t = $lengthSquared ? max(0,min(1,-($x*$dx+$y*$dy)/$lengthSquared)) : 0;
                    if (hypot($x+$t*$dx,$y+$t*$dy) <= max(.001,$meters)) return 'limite';
                    if (($ay>$latitude)!==($by>$latitude) && $longitude<($bx-$ax)*($latitude-$ay)/($by-$ay)+$ax) {
                        $insidePolygon = !$insidePolygon;
                    }
                }
            }
            $inside = $inside || $insidePolygon;
        }
        return $inside ? 'interior' : 'exterior';
    }
}
