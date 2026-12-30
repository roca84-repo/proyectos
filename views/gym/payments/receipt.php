<?php
App\Core\View::extend('layouts/app', ['title' => 'Recibo ' . $p['folio'], 'breadcrumbs' => [['Pagos', '/app/payments'], [$p['folio'], '/app/payments/' . $p['id']], ['Recibo', null]]]);
$pdf = url("/app/payments/{$p['id']}/receipt");
$file = 'recibo-' . $p['folio'] . '.pdf';
$tz = new DateTimeZone($org['timezone']);
$date = (new DateTimeImmutable($p['paid_at'], new DateTimeZone('UTC')))->setTimezone($tz)->format('d/m/Y H:i');
$advance = round((float) $p['amount'] - array_sum(array_column($p['applications'], 'amount')), 2);
$header = array_filter([$org['legal_name'], $org['rfc'] ? 'RFC ' . $org['rfc'] : null, $p['branch_name'],
    trim(implode(', ', array_filter([$org['street'], $org['city'], $org['state']]))), $org['phone'] ? 'Tel. ' . $org['phone'] : null]);
?>
<div x-data="shareFile(<?= e(json_encode(['url' => $pdf, 'name' => $file], JSON_UNESCAPED_SLASHES)) ?>)" class="mx-auto max-w-md">
  <div class="sticky top-0 z-10 -mx-1 mb-4 flex flex-wrap items-center gap-2 bg-slate-50/95 px-1 py-2 backdrop-blur">
    <a href="<?= e(url('/app/payments/' . (int) $p['id'])) ?>" @click="back($event)" class="btn btn-secondary">‹ Volver</a>
    <span class="flex-1"></span>
    <button type="button" class="btn btn-primary" x-show="canShare" x-cloak @click="share()" :disabled="busy">Compartir</button>
    <a href="<?= e($pdf) ?>" download="<?= e($file) ?>" class="btn btn-secondary"><?= icon('download', 'h-4 w-4') ?> PDF</a>
  </div>
  <p class="mb-3 text-sm text-red-700" x-show="err" x-text="err" role="alert"></p>

  <article class="rounded-xl border border-slate-200 bg-white p-5 font-sans text-sm text-slate-900 shadow-sm" aria-label="Recibo de pago <?= e($p['folio']) ?>">
    <header class="text-center">
      <p class="text-lg font-bold"><?= e($org['name']) ?></p>
      <?php foreach ($header as $l): ?><p class="text-xs text-slate-600"><?= e($l) ?></p><?php endforeach ?>
    </header>
    <hr class="my-3 border-slate-300">
    <p class="text-center text-base font-bold tracking-wide">RECIBO DE PAGO</p>
    <p class="text-center font-mono font-semibold"><?= e($p['folio']) ?></p>
    <dl class="mt-3 grid grid-cols-[6.5rem_1fr] gap-y-1">
      <?php foreach ([['Fecha', $date], ['Socio', '#' . $p['member_number'] . ' ' . $p['member_name']], ['Método', $p['method_name']], ['Referencia', $p['reference'] ?: '—'],
          ['Recibió', $p['received_by_name']], ['Caja', $p['session_folio'] ?: 'Pago en línea']] as [$k, $v]): ?>
        <dt class="font-semibold"><?= e($k) ?></dt><dd class="break-words"><?= e($v) ?></dd>
      <?php endforeach ?>
    </dl>
    <hr class="my-3 border-slate-200">
    <div class="flex justify-between font-semibold"><span>Concepto</span><span>Importe</span></div>
    <ul class="mt-1 space-y-1">
      <?php foreach ($p['applications'] as $a): ?>
        <li class="flex justify-between gap-3"><span><?= e($a['folio'] . ' · ' . $a['description']) ?></span><span class="shrink-0"><?= e(money($a['amount'])) ?></span></li>
      <?php endforeach ?>
      <?php if ($advance > 0): ?><li class="flex justify-between gap-3"><span>Anticipo (saldo a favor)</span><span class="shrink-0"><?= e(money($advance)) ?></span></li><?php endif ?>
    </ul>
    <hr class="my-3 border-slate-300">
    <div class="flex justify-between text-base font-bold"><span>TOTAL PAGADO</span><span><?= e(money($p['amount'])) ?></span></div>
    <?php if ($p['reversal']): ?>
      <p class="mt-3 text-center font-bold text-red-700">*** PAGO CANCELADO (REVERSADO) ***</p>
      <p class="text-center text-xs text-red-700">Motivo: <?= e($p['reversal']['reason'] ?? '') ?></p>
    <?php endif ?>
    <p class="mt-4 text-center text-xs text-slate-600">Este documento es un comprobante interno de pago. NO constituye un Comprobante Fiscal Digital por Internet (CFDI).</p>
    <p class="mt-2 text-center font-semibold">Gracias por su pago</p>
  </article>
</div>
