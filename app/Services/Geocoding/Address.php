<?php

declare(strict_types=1);

namespace App\Services\Geocoding;

use InvalidArgumentException;

final class Address
{
    public const FIELDS = ['street','exterior_number','neighborhood','locality','municipality','state','postal_code','country'];
    public readonly array $original;
    public readonly array $normalized;

    public function __construct(array $components)
    {
        $original = [];
        foreach (self::FIELDS as $key) {
            $value = $components[$key] ?? ($key==='country' ? 'MX' : '');
            if (!is_string($value) || !mb_check_encoding($value,'UTF-8') || mb_strlen($value)>150 || preg_match('/\p{C}/u',$value)) {
                throw new InvalidArgumentException('La dirección autorizada contiene un componente inválido.');
            }
            $original[$key] = $value;
        }
        if (strtoupper(trim($original['country'])) !== 'MX' || trim($original['state']) === '' || trim($original['municipality']) === '') {
            throw new InvalidArgumentException('La sede requiere municipio y estado de México.');
        }
        if ($original['postal_code'] !== '' && !preg_match('/^\d{5}$/D',trim($original['postal_code']))) {
            throw new InvalidArgumentException('El código postal requiere cinco dígitos.');
        }
        $this->original = $original;
        $this->normalized = array_map(self::normalize(...),$original);
    }

    public static function normalize(string $value): string
    {
        $value = mb_strtolower(trim($value),'UTF-8');
        $value = strtr($value,['á'=>'a','é'=>'e','í'=>'i','ó'=>'o','ú'=>'u','ü'=>'u']);
        $value = preg_replace('/[^\p{L}\p{N}]+/u',' ',$value);
        [$first] = explode(' ', $value, 2);
        $expand = ['av'=>'avenida','blvd'=>'bulevar','boulevard'=>'bulevar','carr'=>'carretera','calz'=>'calzada','prol'=>'prolongacion','priv'=>'privada','c'=>'calle'];
        if (isset($expand[$first]) && str_contains($value,' ')) $value = $expand[$first].substr($value,strlen($first));
        return trim($value);
    }

    public static function compare(string $component, string $value): string
    {
        $value = self::normalize($value);
        return match ($component) {
            'locality','municipality' => match (preg_replace('/^(ciudad|municipio de|heroica ciudad de) /','',$value)) {
                'san antonio de reyna','san antonio reyna' => 'san antonio reyna',
                default => preg_replace('/^(ciudad|municipio de|heroica ciudad de) /','',$value),
            },
            'street' => preg_replace('/^calle /','',$value),
            'neighborhood' => preg_replace('/^colonia /','',$value),
            default => $value,
        };
    }

    public function text(): string
    {
        $parts = $this->normalized;
        $street = trim($parts['street'].' '.$parts['exterior_number']);
        return implode(', ',array_unique(array_filter([$street,$parts['neighborhood'],$parts['locality'],
            $parts['municipality'],$parts['state'],$parts['postal_code'],'México'],fn ($value)=>$value!=='')));
    }

    public function fingerprint(): string
    {
        return hash('sha256',json_encode(['v1','es',$this->normalized],JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
    }
}
