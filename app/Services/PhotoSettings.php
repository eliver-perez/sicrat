<?php

declare(strict_types=1);

namespace App\Services;

use App\Repositories\{CommonRepository,SettingsRepository};
use App\Services\Common\{Access,AuditService,HeicImage,Values};

final class PhotoSettings
{
    private const RANGES = [
        'count'=>[1,100], 'megabytes'=>[1,50], 'edge'=>[320,4096],
        'quality'=>[1,100], 'thumbnail'=>[1,100],
    ];

    public function __construct(private CommonRepository $db) {}

    public function read(): array
    {
        $settings = new SettingsService(new SettingsRepository($this->db->connection()));
        $limits = [];
        foreach (self::RANGES as $key=>[$min,$max]) {
            $limits[$key] = Values::integer($settings->getGlobal('photo.'.$key),$min,$max);
        }
        $limits['bytes'] = min($limits['megabytes']*1048576,(int)env('PERSON_PHOTO_MAX_BYTES',52428800));
        $limits['formats'] = [];
        if (function_exists('imagewebp')) {
            if (function_exists('exif_read_data') && function_exists('imagecreatefromjpeg')) $limits['formats'][]='jpeg';
            if (function_exists('imagecreatefrompng')) $limits['formats'][]='png';
            if (function_exists('imagecreatefromwebp')) $limits['formats'][]='webp';
            if (HeicImage::available()) array_push($limits['formats'],'heic','heif');
        }
        $limits['pixels'] = Values::integer(env('PERSON_PHOTO_MAX_PIXELS',24000000),1,40000000);
        $limits['maxEdge'] = Values::integer(env('PERSON_PHOTO_MAX_EDGE',12000),512,16384);
        return $limits;
    }

    public function manage(?array $input): array
    {
        if ($input===null) return $this->read();
        (new Access($this->db))->super();
        return $this->db->transaction(function () use ($input) {
            $this->db->rows("SELECT clave FROM ajustes_globales WHERE clave LIKE 'photo.%' ORDER BY clave FOR UPDATE");
            $before = $this->read();
            foreach (self::RANGES as $key=>[$min,$max]) {
                $this->db->execute('UPDATE ajustes_globales SET valor=? WHERE clave=?',
                    [Values::integer($input[$key] ?? null,$min,$max),'photo.'.$key]);
            }
            $after = $this->read();
            (new AuditService($this->db))->record(null,null,'configurar_fotografias','ajustes_globales',null,$before,$after);
            return $after;
        });
    }
}
