<?php
App\Core\View::extend('layouts/app', ['title' => 'Corte ' . $s['folio'], 'breadcrumbs' => [['Caja', '/app/cash'], [$s['folio'], null]]]);
$kinds = App\Domain\Cash\CashService::KINDS;
$tot = $s['status'] === 'closed' ? (json_decode((string) $s['totals'], true) ?: $s['live']) : $s['live'];
?>
<div class="page-header">
  <div><h1 class="page-title">Corte <?= e($s['folio']) ?></h1>
    <p class="page-subtitle"><?= e($s['branch_name']) ?> · <?= e($s['register_name']) ?> · abrió <?= e($s['opened_by_name']) ?> el <?= e(local_dt($s['opened_at'])) ?>
      <?= $s['closed_at'] ? ' · cerró ' . e($s['closed_by_name']) . ' el ' . e(local_dt($s['closed_at'])) : '' ?></p></div>
  <?= $s['status'] === 'closed' ? ui_badge('Cerrado · no modificable', 'gray') : ui_badge('Abierto', 'blue') ?>
</div>
<div class="grid gap-4 sm:grid-cols-3 lg:grid-cols-6">
  <div class="stat"><p class="stat-label">Fondo inicial</p><p class="stat-value text-xl"><?= e(money($s['opening_amount'])) ?></p></div>
  <?php foreach ($kinds as $k => $v): if ($k === 'other' && empty($tot['by_kind'][$k])) continue; ?>
    <div class="stat"><p class="stat-label"><?= e($v) ?></p><p class="stat-value text-xl"><?= e(money($tot['by_kind'][$k] ?? 0)) ?></p></div>
  <?php endforeach ?>
</div>
<?php if ($s['status'] === 'closed'): ?>
<div class="mt-4 grid gap-4 sm:grid-cols-3">
  <div class="stat"><p class="stat-label">Efectivo esperado</p><p class="stat-value"><?= e(money($s['expected_cash'])) ?></p></div>
  <div class="stat"><p class="stat-label">Efectivo contado</p><p class="stat-value"><?= e(money($s['counted_cash'])) ?></p></div>
  <div class="stat"><p class="stat-label">Diferencia</p><p class="stat-value <?= (float) $s['difference'] != 0 ? 'text-red-600' : 'text-green-700' ?>"><?= e(money($s['difference'])) ?></p>
    <p class="stat-foot"><?= (float) $s['difference'] > 0 ? 'Sobrante' : ((float) $s['difference'] < 0 ? 'Faltante' : 'Cuadra') ?></p></div>
</div>
<?php if ($s['notes']): ?><p class="mt-3 text-sm text-slate-600">Observaciones: <?= e($s['notes']) ?></p><?php endif ?>
<?php endif ?>
<?php if ($s['counts']): ?>
<section class="card mt-6"><h2 class="card-title">Arqueos</h2>
  <ul class="mt-2 divide-y divide-slate-100 text-sm"><?php foreach ($s['counts'] as $c): ?>
    <li class="flex justify-between py-2"><span><?= e(local_dt($c['created_at'])) ?> · <?= e($c['user_name']) ?> <?= $c['notes'] ? '· ' . e($c['notes']) : '' ?></span>
      <span>Esperado <?= e(money($c['expected'])) ?> · contado <?= e(money($c['counted'])) ?> · <b class="<?= (float) $c['difference'] != 0 ? 'text-red-700' : '' ?>"><?= e(money($c['difference'])) ?></b></span></li>
  <?php endforeach ?></ul></section>
<?php endif ?>
<section class="card mt-6 p-0">
  <h2 class="card-title px-5 py-4">Movimientos</h2>
  <div class="table-wrap"><table class="table text-sm">
    <thead><tr><th>Fecha</th><th>Tipo</th><th>Método</th><th>Descripción</th><th>Usuario</th><th class="text-right">Importe</th></tr></thead>
    <tbody>
    <?php foreach ($s['movements'] as $m): ?>
      <tr><td><?= e(local_dt($m['created_at'])) ?></td><td><?= e(label('cash_movement', $m['type'])) ?></td><td><?= e($kinds[$m['method_kind']] ?? $m['method_kind']) ?></td>
        <td><?php if ($m['payment_id']): ?><a class="link" href="<?= e(url("/app/payments/{$m['payment_id']}")) ?>"><?= e($m['description']) ?></a><?php else: ?><?= e($m['description']) ?><?php endif ?></td>
        <td><?= e($m['user_name']) ?></td><td class="text-right font-medium <?= (float) $m['amount'] < 0 ? 'text-red-700' : '' ?>"><?= e(money($m['amount'])) ?></td></tr>
    <?php endforeach ?>
    </tbody>
  </table></div>
</section>
