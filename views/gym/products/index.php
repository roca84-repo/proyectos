<?php
App\Core\View::extend('layouts/app', ['title' => 'Productos', 'breadcrumbs' => [['Productos', null]]]);
$value = array_sum(array_map(fn ($p) => $p['track_stock'] ? max(0, (int) $p['stock']) * (float) $p['cost'] : 0, $rows));
$query = http_build_query(array_filter(['q' => $f['q'], 'category' => $f['category'] ?: null, 'status' => $f['status'] === 'inactive' ? 'inactive' : null, 'low' => $f['low'] ? 1 : null]));
?>
<div class="page-header">
  <div><h1 class="page-title">Productos</h1>
    <p class="page-subtitle"><?= count($rows) ?> producto(s) · inventario al costo <?= e(money($value)) ?><?= $low ? ' · ' : '' ?>
      <?php if ($low): ?><a class="link text-amber-700" href="<?= e(url('/app/products?low=1')) ?>"><?= $low ?> en o bajo su mínimo</a><?php endif ?></p></div>
  <div class="flex flex-wrap gap-2">
    <?php if (can('inventory.export') && $rows): ?><a class="btn btn-secondary" href="<?= e(url('/app/products?' . $query . '&export=1')) ?>"><?= icon('download', 'h-4 w-4') ?> Excel</a><?php endif ?>
    <a class="btn btn-secondary" href="<?= e(url('/app/inventory')) ?>">Inventario</a>
    <?php if (can('inventory.create')): ?><a class="btn btn-secondary" href="<?= e(url('/app/products/import')) ?>"><?= icon('upload', 'h-4 w-4') ?> Importar</a><?php endif ?>
    <?php if (can('inventory.create')): ?><a class="btn btn-primary" href="<?= e(url('/app/products/create')) ?>"><?= icon('plus', 'h-4 w-4') ?> Nuevo producto</a><?php endif ?>
  </div>
</div>
<?php if (!$branch): ?><?= ui_empty('Elige una sucursal', 'Las existencias se muestran por sucursal: selecciónala en la parte superior.') ?><?php else: ?>
<div class="grid gap-6 lg:grid-cols-4">
  <div class="lg:col-span-3">
    <form method="get" class="card mb-4 flex flex-wrap items-end gap-3">
      <?= ui_field('q', 'Buscar', $f['q'], ['placeholder' => 'Nombre, SKU o código']) ?>
      <?= ui_select('category', 'Categoría', array_column($categories, 'name', 'id'), $f['category'] ?: null, ['placeholder' => 'Todas']) ?>
      <?= ui_select('status', 'Estado', ['active' => 'Activos', 'inactive' => 'Inactivos'], $f['status']) ?>
      <label class="flex items-center gap-2 pb-2 text-sm"><input type="checkbox" name="low" value="1" class="checkbox" <?= $f['low'] ? 'checked' : '' ?>> Solo bajo mínimo</label>
      <button class="btn btn-secondary">Filtrar</button>
    </form>
    <?php if (!$rows): ?>
      <?= ui_empty('Sin productos', $f['q'] || $f['low'] ? 'Prueba con otro filtro.' : 'Da de alta lo que vendes: suplementos, bebidas, accesorios…', can('inventory.create') ? '/app/products/create' : '', 'Nuevo producto') ?>
    <?php else: ?>
    <div class="table-wrap card p-0"><table class="table text-sm">
      <thead><tr><th>Producto</th><th>Categoría</th><th class="text-right">Costo</th><th class="text-right">Precio</th><th class="text-right">Existencia</th></tr></thead>
      <tbody>
      <?php foreach ($rows as $p): $isLow = $p['track_stock'] && (int) $p['branch_min'] > 0 && (int) $p['stock'] <= (int) $p['branch_min']; ?>
        <tr><td><a class="link font-medium" href="<?= e(url("/app/products/{$p['id']}")) ?>"><?= e($p['name']) ?></a>
            <p class="font-mono text-xs text-slate-500"><?= e($p['sku']) ?><?= $p['barcode'] ? ' · ' . e($p['barcode']) : '' ?></p></td>
          <td><?= e($p['category'] ?? '—') ?></td>
          <td class="text-right"><?= e(money($p['cost'])) ?></td><td class="text-right font-medium"><?= e(money($p['price'])) ?></td>
          <td class="text-right"><?php if (!$p['track_stock']): ?><span class="text-xs text-slate-500">Sin control</span><?php else: ?>
            <span class="<?= (int) $p['stock'] <= 0 ? 'text-red-600 font-semibold' : ($isLow ? 'text-amber-700 font-semibold' : '') ?>"><?= (int) $p['stock'] ?></span>
            <?php if ((int) $p['branch_min'] > 0): ?><p class="text-xs text-slate-500">mín. <?= (int) $p['branch_min'] ?></p><?php endif ?><?php endif ?></td></tr>
      <?php endforeach ?>
      </tbody>
    </table></div>
    <?php endif ?>
  </div>
  <aside class="space-y-6">
    <div class="card">
      <h2 class="card-title">Categorías</h2>
      <ul class="mt-2 divide-y divide-slate-100 text-sm">
        <?php foreach ($categories as $c): ?><li class="flex justify-between py-1.5"><a class="link" href="<?= e(url('/app/products?category=' . $c['id'])) ?>"><?= e($c['name']) ?></a><span class="text-slate-500"><?= (int) $c['products'] ?></span></li><?php endforeach ?>
        <?php if (!$categories): ?><li class="py-1.5 text-slate-500">Sin categorías.</li><?php endif ?>
      </ul>
      <?php if (can('inventory.update')): ?>
      <form method="post" action="<?= e(url('/app/products/categories')) ?>" class="mt-3 space-y-2"><?= csrf_field() ?>
        <input name="name" class="input" placeholder="Nueva categoría" maxlength="80" required aria-label="Nueva categoría"><button class="btn btn-secondary w-full">Agregar categoría</button></form>
      <a class="link mt-2 inline-flex items-center gap-1 text-sm" href="<?= e(url('/app/catalogs/import?kind=product_categories')) ?>"><?= icon('upload', 'h-4 w-4') ?> Importar categorías desde Excel</a>
      <?php endif ?>
    </div>
  </aside>
</div>
<?php endif ?>
