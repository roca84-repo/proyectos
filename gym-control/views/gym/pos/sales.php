<?php
App\Core\View::extend('layouts/app', ['title' => 'Ventas', 'breadcrumbs' => [['Ventas', null]]]);
$net = 0.0;
$units = 0;
foreach ($rows as $s) {
    $net += (float) $s['total'] - (float) $s['refunded'];
    $units += (int) $s['units'];
}
$query = http_build_query(array_filter(['from' => $from, 'to' => $to, 'q' => $q, 'branch' => $branch]));
?>
<div class="page-header">
  <div><h1 class="page-title">Ventas</h1>
    <p class="page-subtitle"><?= e(local_date($from)) ?><?= $from !== $to ? ' – ' . e(local_date($to)) : '' ?> · <?= count($rows) ?> venta(s) · <?= $units ?> pieza(s) · neto <?= e(money($net)) ?></p></div>
  <div class="flex gap-2">
    <?php if (can('reports.export') && $rows): ?><a class="btn btn-secondary" href="<?= e(url('/app/pos/sales?' . $query . '&export=1')) ?>"><?= icon('download', 'h-4 w-4') ?> Excel</a><?php endif ?>
    <?php if (can('pos.create')): ?><a class="btn btn-primary" href="<?= e(url('/app/pos')) ?>"><?= icon('cart', 'h-4 w-4') ?> Vender</a><?php endif ?>
  </div>
</div>
<form method="get" class="card mb-4 flex flex-wrap items-end gap-3">
  <?= ui_field('from', 'Desde', $from, ['type' => 'date']) ?><?= ui_field('to', 'Hasta', $to, ['type' => 'date']) ?>
  <?php if (count($branches) > 1 && tenant()->hasAllBranches()): ?>
    <?= ui_select('branch', 'Sucursal', array_column($branches, 'name', 'id'), $branch, ['placeholder' => 'Todas']) ?>
  <?php endif ?>
  <?= ui_field('q', 'Folio o cliente', (string) $q) ?>
  <button class="btn btn-secondary">Filtrar</button>
</form>
<?php if (!$rows): ?><?= ui_empty('Sin ventas en el periodo') ?><?php else: ?>
<div class="table-wrap card p-0"><table class="table text-sm">
  <thead><tr><th>Folio</th><th>Fecha</th><th>Cliente</th><th class="text-right">Piezas</th><th>Método</th><th class="text-right">Total</th><th>Estado</th></tr></thead>
  <tbody>
  <?php foreach ($rows as $s): ?>
    <tr><td><a class="link font-mono text-xs" href="<?= e(url("/app/pos/sales/{$s['id']}")) ?>"><?= e($s['folio']) ?></a></td>
      <td><?= e(local_dt($s['created_at'])) ?><p class="text-xs text-slate-500"><?= e($s['branch_name']) ?> · <?= e($s['seller']) ?></p></td>
      <td><?= e($s['member_name'] ?: ($s['customer_name'] ?: 'Público en general')) ?></td>
      <td class="text-right"><?= (int) $s['units'] ?></td><td><?= e($s['method_name']) ?></td>
      <td class="text-right font-medium"><?= e(money($s['total'])) ?><?php if ((float) $s['discount'] > 0): ?><p class="text-xs text-slate-500">desc. <?= e(money($s['discount'])) ?></p><?php endif ?>
        <?php if ((float) $s['refunded'] > 0): ?><p class="text-xs text-red-700">devuelto <?= e(money($s['refunded'])) ?></p><?php endif ?></td>
      <td><?= ui_badge(label('sale_status', $s['status']), $s['status'] === 'completed' ? 'green' : ($s['status'] === 'returned' ? 'red' : 'yellow')) ?></td></tr>
  <?php endforeach ?>
  </tbody>
</table></div>
<?php endif ?>
