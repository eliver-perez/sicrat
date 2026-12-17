<?php

declare(strict_types=1);

namespace App\Services\Statistics;

final class Report
{
    public array $metrics = [];
    public array $charts = [];
    public array $tables = [];
    public array $notes = [];
    public array $options = [];
    public array $links = [];
    public ?array $map = null;

    public function metric(string $id,string $label,int|float|string|null $value,string $unit='registros',string $nature='periodo',int|float|string|null $previous=null): void
    {
        $this->metrics[] = compact('id','label','value','unit','nature','previous');
    }

    public function chart(string $label,array $rows,string $type='bar',string $unit='registros'): void
    {
        if (!$rows) return;
        $this->charts[] = compact('label','rows','type','unit');
    }

    public function table(string $label,array $columns,array $rows): void
    {
        $this->tables[] = compact('label','columns','rows');
    }

    public function option(string $key,string $label,array $choices): void
    {
        if ($choices) $this->options[$key] = compact('label','choices');
    }
}
