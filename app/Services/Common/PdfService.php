<?php

declare(strict_types=1);

namespace App\Services\Common;

use App\Services\Operations\OperationalTime;

class PdfService
{
	public function table(string $path,string $title,array $columns,iterable $rows,array $context,array $images = []): void
	{
		$pdf=new \TCPDF('L','mm','A4',true,'UTF-8',false);
        $statistics=($context['presentation'] ?? '')==='statistics';
		$pdf->SetCreator('SICRAT'); $pdf->SetAuthor($context['generator']); $pdf->SetTitle($title);
        $generated = OperationalTime::iso($context['generated_at'] ?? OperationalTime::now());
		$pdf->SetHeaderData('',0,$title,'SICRAT · Generado UTC '.$generated.' · '.$context['generator']);
		$pdf->setFooterData();
        if ($statistics) $pdf->SetFooterMargin(9);
        $pdf->SetMargins(10,$statistics ? 20 : 30,10);
        $pdf->SetAutoPageBreak(true,15); $pdf->SetFont('dejavusans','',8); $pdf->AddPage();
        $cutoff = OperationalTime::iso($context['cutoff_at'] ?? null);
        $caption = $statistics ? ($cutoff ? 'Corte de consulta UTC · '.$cutoff : '') : 'Filtros: '.Values::json($context['filters']);
		$pdf->MultiCell(0,10,$caption,0,'L',false,1);
		foreach ($images as $image) {
			// Sólo rutas privadas validadas por el módulo, nunca URL ni SVG recibido del navegador.
			if (!is_string($image) || !is_file($image) || !in_array((new \finfo(FILEINFO_MIME_TYPE))->file($image),['image/png','image/jpeg','image/webp'],true)) throw new \InvalidArgumentException('Imagen PDF inválida.');
            if ($statistics) {
                [$pixels,$height]=getimagesize($image);
                $width=175;
                $top=$pdf->GetY();
                $pdf->Image($image,10,$top,$width);
                $pdf->SetY($top+($height*$width/$pixels)+5);
            } else {
                $pdf->Image($image,'','',100);
                $pdf->Ln(55);
            }
		}
		$widths=$statistics ? [37,51,66,35,21,67] : array_fill(0,count($columns),277/count($columns));
        $header=function () use ($pdf,$columns,$widths,$statistics) {
            if ($statistics) { $pdf->SetFillColor(15,96,103); $pdf->SetTextColor(255,255,255); }
            else $pdf->SetFillColor(230,235,240);
            foreach ($columns as $index=>$column) $pdf->MultiCell($widths[$index],8,(string)$column,1,'L',true,0);
            $pdf->Ln(8);
            if ($statistics) $pdf->SetTextColor(20,38,56);
        };
		$header();
		foreach ($rows as $row) {
			$height=8; foreach ($row as $index=>$value) $height=max($height,$pdf->getStringHeight($widths[$index],(string) ($value ?? '')));
			if ($pdf->GetY()+$height>195) { $pdf->AddPage(); $header(); }
			$left=$pdf->GetX(); $x=$left; $y=$pdf->GetY();
			foreach ($row as $index=>$value) {
                $pdf->SetXY($x,$y);
                $pdf->MultiCell($widths[$index],$height,(string) ($value ?? ''),1,'L',false,0);
                $x+=$widths[$index];
            }
			$pdf->SetXY($left,$y+$height);
		}
		$pdf->Output($path,'F'); chmod($path,0600);
	}
}
