<?php
/** Recibo de pago en HTML (mismo contenido que el PDF). Espera $p (pago) y $org (empresa). */
$tz = new DateTimeZone($org['timezone'] ?: 'America/Mexico_City');
$date = (new DateTimeImmutable($p['paid_at'], new DateTimeZone('UTC')))->setTimezone($tz)->format('d/m/Y H:i');
$advance = round((float) $p['amount'] - array_sum(array_column($p['applications'], 'amount')), 2);
$header = array_filter([$org['legal_name'] ?? null, !empty($org['rfc']) ? 'RFC ' . $org['rfc'] : null, $p['branch_name'] ?? null,
    trim(implode(', ', array_filter([$org['street'] ?? null, $org['city'] ?? null, $org['state'] ?? null]))), !empty($org['phone']) ? 'Tel. ' . $org['phone'] : null]);
?>
  <article class="rounded-xl border border-slate-200 bg-white p-5 font-sans text-sm text-slate-900 shadow-sm" aria-label="Recibo de pago <?= e($p['folio']) ?>">
    <header class="text-center">
      <p class="text-lg font-bold"><?= e($org['name']) ?></p>
      <?php foreach ($header as $line): ?><p class="text-xs text-slate-600"><?= e($line) ?></p><?php endforeach ?>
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
