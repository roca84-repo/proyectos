<?php
App\Core\View::extend('layouts/app', ['title' => $meta[0], 'breadcrumbs' => [['Reportes', '/app/reports'], [$meta[0], null]]]);
$noDates = in_array($key, ['receivables', 'members'], true);
$qs = http_build_query(array_filter(['r' => $key] + $f));
?>
<a href="<?= e(url('/app/reports')) ?>" class="btn btn-secondary btn-sm mb-3">‹ Reportes</a>
<div class="page-header"><div><h1 class="page-title"><?= e($meta[0]) ?></h1><p class="page-subtitle"><?= e($meta[1]) ?></p></div>
  <?php if (can('reports.export')): ?><a class="btn btn-secondary" href="<?= e(url('/app/reports/export?' . $qs)) ?>"><?= icon('download', 'h-4 w-4') ?> Exportar</a><?php endif ?></div>
<form method="get" action="<?= e(url('/app/reports/view')) ?>" class="card mb-4 flex flex-wrap items-end gap-3">
  <input type="hidden" name="r" value="<?= e($key) ?>">
  <?php if (!$noDates): ?><?= ui_field('from', 'Desde', $f['from'], ['type' => 'date']) ?><?= ui_field('to', 'Hasta', $f['to'], ['type' => 'date']) ?><?php endif ?>
  <?= ui_select('branch_id', 'Sucursal', array_column(array_filter($branches, fn ($b) => tenant()->canUseBranch((int) $b['id'])), 'name', 'id'), $f['branch_id'] ?? '', ['placeholder' => 'Todas']) ?>
  <?php if (in_array($key, ['income', 'sales'], true)): ?>
    <?= ui_select('method', 'Método', App\Domain\Cash\CashService::KINDS, $f['method'] ?? '', ['placeholder' => 'Todos']) ?>
  <?php endif ?>
  <?php if (in_array($key, ['income', 'sales', 'sales_products'], true)): ?>
    <?= ui_select('user_id', $key === 'income' ? 'Usuario' : 'Vendió', array_column($users, 'name', 'id'), $f['user_id'] ?? '', ['placeholder' => 'Todos']) ?>
  <?php endif ?>
  <?php if ($key === 'members'): ?><?= ui_select('status', 'Estado', app()->config('labels.member_status'), $f['status'] ?? '', ['placeholder' => 'Todos']) ?><?php endif ?>
  <button class="btn btn-primary">Ver</button>
</form>
<?php if (!empty($rep['summary'])): ?>
  <div class="mb-4 grid gap-4 sm:grid-cols-5"><?php foreach ($rep['summary'] as [$k, $v]): ?><div class="stat"><p class="stat-label"><?= e($k) ?></p><p class="stat-value text-xl"><?= e($v) ?></p></div><?php endforeach ?></div>
<?php endif ?>
<?php if (!$rep['rows']): ?><?= ui_empty('Sin datos para estos filtros') ?><?php else: ?>
<div class="table-wrap card p-0"><table class="table text-sm">
  <thead><tr><?php foreach ($rep['columns'] as $c): ?><th><?= e($c) ?></th><?php endforeach ?></tr></thead>
  <tbody><?php foreach ($rep['rows'] as $r): ?><tr><?php foreach ($r as $cell): ?><td><?= e($cell) ?></td><?php endforeach ?></tr><?php endforeach ?></tbody>
  <?php if ($rep['totals']): ?><tfoot><tr class="border-t-2 border-slate-200 font-semibold"><?php foreach ($rep['totals'] as $cell): ?><td class="px-4 py-3"><?= e($cell) ?></td><?php endforeach ?></tr></tfoot><?php endif ?>
</table></div>
<?php endif ?>
<?php if (!empty($rep['note'])): ?><p class="mt-3 text-xs text-slate-500"><?= e($rep['note']) ?></p><?php endif ?>
