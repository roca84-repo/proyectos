<?php
declare(strict_types=1);

namespace App\Domain\Billing;

use App\Support\Pdf;

/** Recibo interno de pago en PDF (formato ticket de 80 mm). No es un CFDI. */
final class Receipt
{
    public static function render(array $p, array $org): string
    {
        // Dos pasadas: la primera mide el alto del ticket, la segunda dibuja sin espacio sobrante.
        $height = self::draw(new Pdf(80, 1000), $p, $org);
        $pdf = new Pdf(80, $height + 8);
        self::draw($pdf, $p, $org);
        return $pdf->output();
    }

    private static function draw(Pdf $pdf, array $p, array $org): float
    {
        $y = 10;
        $c = 40;
        $pdf->text($c, $y, $org['name'], 11, true, 'C');
        $y += 5;
        foreach (array_filter([$org['legal_name'], $org['rfc'] ? 'RFC ' . $org['rfc'] : null, $p['branch_name'],
            trim(implode(', ', array_filter([$org['street'], $org['city'], $org['state']]))), $org['phone'] ? 'Tel. ' . $org['phone'] : null]) as $l) {
            foreach (Pdf::wrap($l, 70, 7) as $w) {
                $pdf->text($c, $y, $w, 7, false, 'C');
                $y += 3.5;
            }
        }
        $y += 2;
        $pdf->line(5, $y, 75, $y);
        $y += 5;
        $pdf->text($c, $y, 'RECIBO DE PAGO', 10, true, 'C');
        $y += 5;
        $pdf->text($c, $y, $p['folio'], 9, true, 'C');
        $y += 6;
        $tz = new \DateTimeZone($org['timezone']);
        $date = (new \DateTimeImmutable($p['paid_at'], new \DateTimeZone('UTC')))->setTimezone($tz)->format('d/m/Y H:i');
        foreach ([['Fecha', $date], ['Socio', '#' . $p['member_number'] . ' ' . $p['member_name']], ['Método', $p['method_name']],
            ['Referencia', $p['reference'] ?: '—'], ['Recibió', $p['received_by_name']], ['Caja', $p['session_folio']]] as [$k, $v]) {
            $pdf->text(5, $y, $k, 7, true);
            $first = true;
            foreach (Pdf::wrap($v, 48, 7) as $w) {
                $pdf->text(27, $y, $w, 7);
                $y += 3.6;
                $first = false;
            }
        }
        $y += 1;
        $pdf->line(5, $y, 75, $y, 0.2);
        $y += 4;
        $pdf->text(5, $y, 'Concepto', 7, true);
        $pdf->text(75, $y, 'Importe', 7, true, 'R');
        $y += 4;
        foreach ($p['applications'] as $a) {
            foreach (Pdf::wrap($a['folio'] . ' · ' . $a['description'], 50, 7) as $i => $w) {
                $pdf->text(5, $y, $w, 7);
                if ($i === 0) {
                    $pdf->text(75, $y, money($a['amount']), 7, false, 'R');
                }
                $y += 3.6;
            }
        }
        $advance = round((float) $p['amount'] - array_sum(array_column($p['applications'], 'amount')), 2);
        if ($advance > 0) {
            $pdf->text(5, $y, 'Anticipo (saldo a favor)', 7);
            $pdf->text(75, $y, money($advance), 7, false, 'R');
            $y += 3.6;
        }
        $y += 1;
        $pdf->line(5, $y, 75, $y, 0.2);
        $y += 5;
        $pdf->text(5, $y, 'TOTAL PAGADO', 9, true);
        $pdf->text(75, $y, money($p['amount']), 9, true, 'R');
        $y += 7;
        if ($p['status'] === 'reversed') {
            $pdf->text($c, $y, '*** PAGO CANCELADO (REVERSADO) ***', 9, true, 'C');
            $y += 5;
            foreach (Pdf::wrap('Motivo: ' . ($p['reversal']['reason'] ?? ''), 70, 7) as $w) {
                $pdf->text($c, $y, $w, 7, false, 'C');
                $y += 3.6;
            }
            $y += 2;
        }
        foreach (Pdf::wrap('Este documento es un comprobante interno de pago. NO constituye un Comprobante Fiscal Digital por Internet (CFDI).', 68, 6.5) as $w) {
            $pdf->text($c, $y, $w, 6.5, false, 'C');
            $y += 3.2;
        }
        $y += 2;
        $pdf->text($c, $y, 'Gracias por su pago', 7, true, 'C');
        return $y;
    }
}
