<?php
App\Core\View::extend('layouts/app', ['title' => 'Inventario físico ' . $c['folio'], 'breadcrumbs' => [['Inventario', '/app/inventory'], [$c['folio'], null]]]);
$open = $c['status'] === 'open';
$diffValue = 0.0;
$diffItems = 0;
foreach ($c['items'] as $i) {
    if ($i['counted'] !== null && (int) $i['counted'] !== (int) $i['expected']) {
        $diffItems++;
        $diffValue += ((int) $i['counted'] - (int) $i['expected']) * (float) $i['cost'];
    }
}
?>
<div class="page-header">
  <div><h1 class="page-title">Inventario físico <?= e($c['folio']) ?></h1>
    <p class="page-subtitle"><?= e($c['branch']) ?> · inició <?= e($c['user_name']) ?> el <?= e(local_dt($c['created_at'])) ?>
      <?php if ($c['status'] === 'applied'): ?> · aplicado por <?= e($c['applied_name']) ?> el <?= e(local_dt($c['applied_at'])) ?><?php endif ?></p></div>
  <?= ui_badge(['open' => 'Abierto', 'applied' => 'Aplicado', 'cancelled' => 'Cancelado'][$c['status']], ['open' => 'blue', 'applied' => 'green', 'cancelled' => 'gray'][$c['status']]) ?>
</div>
<?php if ($open): ?>
<p class="mb-4 max-w-3xl text-sm text-slate-600">Escribe lo que cuentes de cada producto y guarda las veces que quieras. Los que dejes en blanco no se ajustan.
  Al aplicar, la existencia de cada producto contado cambia por la diferencia contra lo que había al iniciar.</p>
<?php endif ?>
<form method="post" action="<?= e(url("/app/inventory/counts/{$c['id']}")) ?>" class="space-y-4" data-loading>
  <?= csrf_field() ?>
  <div class="table-wrap card p-0"><table class="table text-sm">
    <thead><tr><th>Producto</th><th class="text-right">Sistema</th><th class="w-32 text-right">Contado</th><th class="text-right">Diferencia</th></tr></thead>
    <tbody>
    <?php foreach ($c['items'] as $i): $d = $i['counted'] === null ? null : (int) $i['counted'] - (int) $i['expected']; ?>
      <tr><td><?= e($i['name']) ?><p class="font-mono text-xs text-slate-500"><?= e($i['sku']) ?></p></td>
        <td class="text-right"><?= (int) $i['expected'] ?></td>
        <td class="text-right"><?php if ($open): ?><input type="number" min="0" class="input text-right" name="counted[<?= (int) $i['product_id'] ?>]" value="<?= $i['counted'] === null ? '' : (int) $i['counted'] ?>" aria-label="Contado de <?= e($i['name']) ?>">
          <?php else: ?><?= $i['counted'] === null ? '—' : (int) $i['counted'] ?><?php endif ?></td>
        <td class="text-right font-medium <?= $d === null || $d === 0 ? 'text-slate-400' : ($d > 0 ? 'text-emerald-700' : 'text-red-700') ?>"><?= $d === null ? '' : ($d > 0 ? '+' . $d : $d) ?></td></tr>
    <?php endforeach ?>
    </tbody>
  </table></div>
  <p class="text-sm text-slate-600"><?= $diffItems ?> producto(s) con diferencia · valor al costo <?= e(money($diffValue)) ?></p>
  <?php if ($open && can('inventory.create')): ?>
  <div class="flex flex-wrap gap-2">
    <button class="btn btn-secondary">Guardar conteo</button>
    <?php if (can('inventory.authorize')): ?>
      <button class="btn btn-primary" name="apply" value="1" data-confirm-button>Guardar y aplicar ajustes</button>
    <?php else: ?><p class="self-center text-sm text-slate-500">Un supervisor con permiso de autorizar aplica los ajustes.</p><?php endif ?>
  </div>
  <?php endif ?>
</form>
<?php if ($open && can('inventory.create')): ?>
  <div class="mt-4"><?= ui_post_button("/app/inventory/counts/{$c['id']}/cancel", 'Cancelar conteo', '¿Cancelar este inventario físico? No se ajusta nada.', 'btn btn-danger-soft btn-sm') ?></div>
<?php endif ?>
