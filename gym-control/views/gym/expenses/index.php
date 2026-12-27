<?php
App\Core\View::extend('layouts/app', ['title' => 'Egresos', 'breadcrumbs' => [['Egresos', null]]]);
$kinds = App\Domain\Cash\CashService::KINDS;
$total = array_sum(array_map(fn ($e) => $e['status'] === 'active' ? (float) $e['amount'] : 0, $rows));
?>
<div class="page-header"><div><h1 class="page-title">Egresos</h1><p class="page-subtitle"><?= e(local_date($from)) ?> – <?= e(local_date($to)) ?> · <?= e(money($total)) ?></p></div></div>
<div class="grid gap-6 lg:grid-cols-3">
  <div class="lg:col-span-2">
    <form method="get" class="card mb-4 flex flex-wrap items-end gap-3">
      <?= ui_field('from', 'Desde', $from, ['type' => 'date']) ?><?= ui_field('to', 'Hasta', $to, ['type' => 'date']) ?>
      <button class="btn btn-secondary">Filtrar</button>
    </form>
    <?php if (!$rows): ?><?= ui_empty('Sin egresos en el periodo') ?><?php else: ?>
    <div class="table-wrap card p-0"><table class="table text-sm">
      <thead><tr><th>Fecha</th><th>Concepto</th><th>Categoría</th><th>Método</th><th class="text-right">Importe</th><th></th></tr></thead>
      <tbody>
      <?php foreach ($rows as $e): ?>
        <tr class="<?= $e['status'] === 'cancelled' ? 'opacity-60' : '' ?>"><td><?= e(local_date($e['expense_date'])) ?></td>
          <td><?= e($e['concept']) ?><p class="text-xs text-slate-500"><?= e($e['supplier'] ?? '') ?> · <?= e($e['branch_name']) ?> · <?= e($e['user_name']) ?></p>
            <?php if ($e['status'] === 'cancelled'): ?><p class="text-xs text-red-700">Cancelado: <?= e($e['cancel_reason']) ?></p><?php endif ?></td>
          <td><?= e($e['category']) ?></td><td><?= e($kinds[$e['method_kind']]) ?><?= $e['cash_session_id'] ? '<p class="text-xs text-slate-500">desde caja</p>' : '' ?></td>
          <td class="text-right font-medium"><?= e(money($e['amount'])) ?></td>
          <td class="whitespace-nowrap text-right">
            <?php if ($e['receipt_path']): ?><a class="btn btn-secondary btn-sm" href="<?= e(url("/app/expenses/{$e['id']}/receipt")) ?>" target="_blank" rel="noopener">Comprobante</a><?php endif ?>
            <?php if ($e['status'] === 'active' && can('expenses.cancel')): ?>
              <form method="post" action="<?= e(url("/app/expenses/{$e['id']}/cancel")) ?>" class="inline" data-confirm="¿Cancelar este egreso?"><?= csrf_field() ?>
                <input type="hidden" name="reason" value="Cancelado por el usuario"><button class="btn btn-danger-soft btn-sm">Cancelar</button></form>
            <?php endif ?></td></tr>
      <?php endforeach ?>
      </tbody>
    </table></div>
    <?php endif ?>
  </div>
  <?php if (can('expenses.create')): ?>
  <div class="space-y-6">
    <form method="post" action="<?= e(url('/app/expenses')) ?>" enctype="multipart/form-data" class="card space-y-3" data-loading x-data="{ kind: 'cash' }">
      <?= csrf_field() ?><h2 class="card-title">Registrar egreso</h2>
      <?= ui_field('concept', 'Concepto', '', ['required' => true]) ?>
      <?= ui_field('amount', 'Importe', '', ['type' => 'number', 'step' => '0.01', 'min' => '0.01', 'required' => true]) ?>
      <?= ui_field('expense_date', 'Fecha', today_local(), ['type' => 'date', 'required' => true, 'max' => today_local()]) ?>
      <?= ui_select('expense_category_id', 'Categoría', array_column($categories, 'name', 'id'), null, ['required' => true]) ?>
      <?= ui_select('supplier_id', 'Proveedor', array_column($suppliers, 'name', 'id'), null, ['placeholder' => 'Sin proveedor']) ?>
      <div><label class="label" for="f_method_kind">Método</label>
        <select id="f_method_kind" name="method_kind" class="input" x-model="kind"><?php foreach ($kinds as $k => $v): ?><option value="<?= $k ?>"><?= e($v) ?></option><?php endforeach ?></select></div>
      <label class="flex items-center gap-2 text-sm" x-show="kind === 'cash'"><input type="checkbox" name="from_cash" value="1" class="checkbox" <?= $session ? 'checked' : 'disabled' ?>>
        Pagado con efectivo de la caja <?= $session ? '' : '(no hay caja abierta)' ?></label>
      <div><label class="label" for="receipt">Comprobante (PDF, XML o imagen)</label>
        <input id="receipt" type="file" name="receipt" accept="application/pdf,image/jpeg,image/png,.xml" class="block w-full text-sm file:mr-3 file:rounded-lg file:border-0 file:bg-brand-50 file:px-3 file:py-2 file:text-brand-800"></div>
      <button class="btn btn-primary w-full">Registrar</button>
    </form>
    <form method="post" action="<?= e(url('/app/expenses/catalog')) ?>" class="card space-y-3" data-loading x-data="{ kind: 'category' }">
      <?= csrf_field() ?><h2 class="card-title">Agregar categoría o proveedor</h2>
      <select name="kind" class="input" x-model="kind" aria-label="Tipo"><option value="category">Categoría</option><option value="supplier">Proveedor</option></select>
      <?= ui_field('name', 'Nombre', '', ['required' => true]) ?>
      <div x-show="kind === 'supplier'" x-cloak class="grid gap-3 sm:grid-cols-2"><?= ui_field('rfc', 'RFC', '') ?><?= ui_field('phone', 'Teléfono', '') ?></div>
      <button class="btn btn-secondary w-full">Agregar</button>
      <p class="text-sm">¿Tienes muchos? Impórtalos desde Excel:
        <a class="link" href="<?= e(url('/app/catalogs/import?kind=expense_categories')) ?>">categorías</a> ·
        <a class="link" href="<?= e(url('/app/catalogs/import?kind=suppliers')) ?>">proveedores</a></p>
    </form>
  </div>
  <?php endif ?>
</div>
