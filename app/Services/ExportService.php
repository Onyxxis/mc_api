<?php

namespace App\Services;

use Barryvdh\DomPDF\Facade\Pdf;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

/** Exports PDF / Excel d'un bilan. Ventes et transferts sont présentés dans des sections séparées. */
class ExportService
{
    /** @param array<string, mixed> $report */
    public function pdf(array $report, string $shopName): string
    {
        $h = fn (mixed $v) => e((string) $v);
        $html = '<html><head><meta charset="utf-8"><style>body{font-family:DejaVu Sans,sans-serif;font-size:12px}'
            .'table{width:100%;border-collapse:collapse;margin-bottom:14px}td,th{border:1px solid #ccc;padding:4px;text-align:left}h1{font-size:18px}h2{font-size:14px}</style></head><body>';
        $html .= '<h1>'.$h($shopName).' — Bilan du '.$h($report['from']).' au '.$h($report['to']).'</h1>';
        if (isset($report['sales'])) {
            $html .= '<h2>Ventes</h2><p>Total : '.$h($report['sales']['total']).' — Nombre : '.$h($report['sales']['count']).'</p>';
            $html .= '<table><tr><th>Date</th><th>Total</th><th>Nombre</th></tr>';
            foreach ($report['sales_by_day'] ?? [] as $r) {
                $html .= '<tr><td>'.$h($r['date']).'</td><td>'.$h($r['total']).'</td><td>'.$h($r['count']).'</td></tr>';
            }
            $html .= '</table><table><tr><th>Produit</th><th>Quantité</th><th>Total</th></tr>';
            foreach ($report['by_product'] ?? [] as $r) {
                $html .= '<tr><td>'.$h($r['name']).'</td><td>'.$h($r['quantity']).'</td><td>'.$h($r['total']).'</td></tr>';
            }
            $html .= '</table>';
        }
        if (isset($report['transfers'])) {
            $html .= '<h2>Transferts d\'argent (registre, hors chiffre d\'affaires)</h2><p>Total : '.$h($report['transfers']['total']).' — Nombre : '.$h($report['transfers']['count']).'</p>';
            $html .= '<table><tr><th>Type</th><th>Nombre</th><th>Total</th></tr>';
            foreach ($report['transfers']['by_type'] as $r) {
                $html .= '<tr><td>'.$h($r['type']).'</td><td>'.$h($r['count']).'</td><td>'.$h($r['total']).'</td></tr>';
            }
            $html .= '</table>';
        }

        return Pdf::loadHTML($html.'</body></html>')->setPaper('a4')->output();
    }

    /** @param array<string, mixed> $report */
    public function xlsx(array $report): string
    {
        $book = new Spreadsheet();
        $sales = $book->getActiveSheet()->setTitle('Ventes');
        $sales->fromArray([['Date', 'Total', 'Nombre']], null, 'A1');
        $row = 2;
        foreach ($report['sales_by_day'] ?? [] as $r) {
            $sales->fromArray([[$r['date'], (float) $r['total'], $r['count']]], null, 'A'.$row++);
        }
        $row += 1;
        $sales->fromArray([['Produit', 'Quantité', 'Total']], null, 'A'.$row++);
        foreach ($report['by_product'] ?? [] as $r) {
            $sales->fromArray([[$r['name'], (float) $r['quantity'], (float) $r['total']]], null, 'A'.$row++);
        }

        if (isset($report['transfers'])) {
            $tr = $book->createSheet()->setTitle('Transferts');
            $tr->fromArray([['Type', 'Nombre', 'Total']], null, 'A1');
            $row = 2;
            foreach ($report['transfers']['by_type'] as $r) {
                $tr->fromArray([[$r['type'], $r['count'], (float) $r['total']]], null, 'A'.$row++);
            }
        }
        // Neutralise l'injection de formules : toute cellule texte commençant par = + - @ est forcée en texte.
        foreach ($book->getAllSheets() as $sheet) {
            foreach ($sheet->getRowIterator() as $rowIt) {
                foreach ($rowIt->getCellIterator() as $cell) {
                    $v = $cell->getValue();
                    if (is_string($v) && $v !== '' && in_array($v[0], ['=', '+', '-', '@'], true)) {
                        $cell->setValueExplicit("'".$v, \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
                    }
                }
            }
        }
        $tmp = tempnam(sys_get_temp_dir(), 'mcx');
        (new Xlsx($book))->save($tmp);
        $bin = (string) file_get_contents($tmp);
        @unlink($tmp);

        return $bin;
    }
}
