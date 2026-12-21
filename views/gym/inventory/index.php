<?php
App\Core\View::extend('layouts/app', ['title' => 'Inventario', 'breadcrumbs' => [['Inventario', null]]]);
$open = array_values(array_filter($docs['counts'], fn ($c) => $c['status'] === 'open'));
?>
<div class="page-header">
  <div><h1 class="page-title">Inventario</h1><p class="page-subtitle">Compras a proveedores, traspasos entre sucursales e inventario físico.</p></div>
  <div class="flex flex-wrap gap-2">
    <a class="btn btn-secondary" href="<?= e(url('/app/products')) ?>">Productos</a>
    <?php if (can('inventory.create') && $branch): ?>
      <a class="btn btn-secondary" href="<?= e(url('/app/inventory/transfers/create')) ?>">Traspaso</a>
      <a class="btn btn-primary" href="<?= e(url('/app/inventory/purchases/create')) ?>"><?= icon('plus', 'h-4 w-4') ?> Registrar compra</a>
    <?php endif ?>
  </div>
</div>
<?php if (!$branch): ?><?= ui_empty('Elige una sucursal', 'El inventario se opera por sucursal: selecciónala en la parte superior.') ?><?php else: ?>
<div class="grid gap-6 lg:grid-cols-3">
  <div class="space-y-6 lg:col-span-2">
    <section class="card">
      <h2 class="card-title">Compras</h2>
      <?php if (!$docs['purchases']): ?><p class="mt-2 text-sm text-slate-500">Aún no hay compras en esta sucursal.</p><?php else: ?>
      <div class="table-wrap -mx-5 mt-2"><table class="table text-sm">
        <thead><tr><th>Folio</th><th>Fecha</th><th>Proveedor</th><th class="text-right">Total</th></tr></thead>
        <tbody><?php foreach ($docs['purchases'] as $p): ?>
          <tr><td><a class="link font-mono text-xs" href="<?= e(url("/app/inventory/purchases/{$p['id']}")) ?>"><?= e($p['folio']) ?></a></td>
            <td><?= e(local_dt($p['created_at'])) ?><p class="text-xs text-slate-500"><?= e($p['user_name']) ?></p></td>
            <td><?= e($p['supplier'] ?? '—') ?><?= $p['supplier_invoice'] ? '<p class="text-xs text-slate-500">Factura ' . e($p['supplier_invoice']) . '</p>' : '' ?></td>
            <td class="text-right font-medium"><?= e(money($p['total'])) ?></td></tr>
        <?php endforeach ?></tbody>
      </table></div>
      <?php endif ?>
    </section>
    <section class="card">
      <h2 class="card-title">Traspasos</h2>
      <?php if (!$docs['transfers']): ?><p class="mt-2 text-sm text-slate-500">Sin traspasos.</p><?php else: ?>
      <div class="table-wrap -mx-5 mt-2"><table class="table text-sm">
        <thead><tr><th>Folio</th><th>Fecha</th><th>De → a</th><th class="text-right">Piezas</th></tr></thead>
        <tbody><?php foreach ($docs['transfers'] as $t): ?>
          <tr><td class="font-mono text-xs"><?= e($t['folio']) ?></td><td><?= e(local_dt($t['created_at'])) ?><p class="text-xs text-slate-500"><?= e($t['user_name']) ?></p></td>
            <td><?= e($t['from_name']) ?> → <?= e($t['to_name']) ?><?= $t['notes'] ? '<p class="text-xs text-slate-500">' . e($t['notes']) . '</p>' : '' ?></td>
            <td class="text-right"><?= (int) $t['units'] ?></td></tr>
        <?php endforeach ?></tbody>
      </table></div>
      <?php endif ?>
    </section>
  </div>
  <aside class="space-y-6">
    <section class="card">
      <h2 class="card-title">Inventario físico</h2>
      <p class="card-subtitle">Cuenta lo que hay en anaquel y el sistema ajusta las diferencias. Hazlo en un momento sin ventas.</p>
      <?php if ($open): ?>
        <a class="btn btn-primary mt-3 w-full" href="<?= e(url("/app/inventory/counts/{$open[0]['id']}")) ?>">Continuar conteo <?= e($open[0]['folio']) ?></a>
      <?php elseif (can('inventory.create')): ?>
        <form method="post" action="<?= e(url('/app/inventory/counts')) ?>" class="mt-3 space-y-3" data-loading><?= csrf_field() ?>
          <?= ui_select('category_id', 'Qué contar', array_column($categories, 'name', 'id'), null, ['placeholder' => 'Todos los productos']) ?>
          <?= ui_field('notes', 'Nota', '', ['maxlength' => 500]) ?>
          <button class="btn btn-secondary w-full">Iniciar conteo</button>
        </form>
      <?php endif ?>
      <?php if ($docs['counts']): ?>
      <ul class="mt-4 divide-y divide-slate-100 text-sm">
        <?php foreach ($docs['counts'] as $c): ?>
          <li class="flex items-center justify-between py-2"><span><a class="link font-mono text-xs" href="<?= e(url("/app/inventory/counts/{$c['id']}")) ?>"><?= e($c['folio']) ?></a>
            <span class="text-xs text-slate-500">· <?= e(local_date(substr($c['created_at'], 0, 10))) ?> · <?= (int) $c['counted_items'] ?>/<?= (int) $c['total_items'] ?></span></span>
            <?= ui_badge(['open' => 'Abierto', 'applied' => 'Aplicado', 'cancelled' => 'Cancelado'][$c['status']], ['open' => 'blue', 'applied' => 'green', 'cancelled' => 'gray'][$c['status']]) ?></li>
        <?php endforeach ?>
      </ul>
      <?php endif ?>
    </section>
  </aside>
</div>
<?php endif ?>
