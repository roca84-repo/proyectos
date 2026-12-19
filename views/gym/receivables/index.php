<?php App\Core\View::extend('layouts/app', ['title' => 'Cartera', 'breadcrumbs' => [['Cartera', null]]]); ?>
<div class="page-header"><div><h1 class="page-title">Cartera (cuentas por cobrar)</h1><p class="page-subtitle">Saldos pendientes por antigüedad.</p></div>
  <?php if (can('reports.export')): ?><a class="btn btn-secondary" href="<?= e(url('/app/reports/export?r=receivables')) ?>"><?= icon('download', 'h-4 w-4') ?> Exportar</a><?php endif ?></div>
<div class="mb-6 grid gap-4 sm:grid-cols-5">
  <?php foreach ($rep['summary'] as [$k, $v]): ?><div class="stat"><p class="stat-label"><?= e($k) ?></p><p class="stat-value text-xl"><?= e($v) ?></p></div><?php endforeach ?>
</div>
<?php if (!$rep['rows']): ?><?= ui_empty('Sin saldos pendientes') ?><?php else: ?>
<div class="table-wrap card p-0"><table class="table">
  <thead><tr><?php foreach ($rep['columns'] as $c): ?><th><?= e($c) ?></th><?php endforeach ?></tr></thead>
  <tbody><?php foreach ($rep['rows'] as $r): ?><tr><?php foreach ($r as $cell): ?><td><?= e($cell) ?></td><?php endforeach ?></tr><?php endforeach ?></tbody>
  <tfoot><tr class="font-semibold"><?php foreach ($rep['totals'] as $cell): ?><td class="px-4 py-3"><?= e($cell) ?></td><?php endforeach ?></tr></tfoot>
</table></div>
<?php endif ?>
