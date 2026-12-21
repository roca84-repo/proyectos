<?php
$editing = $p !== null;
App\Core\View::extend('layouts/app', ['title' => $editing ? 'Editar producto' : 'Nuevo producto',
    'breadcrumbs' => [['Productos', '/app/products'], [$editing ? $p['name'] : 'Nuevo', null]]]);
$track = old('track_stock', $editing ? ((int) $p['track_stock'] ? '1' : '') : '1');
?>
<div class="page-header"><div><h1 class="page-title"><?= $editing ? 'Editar producto' : 'Nuevo producto' ?></h1></div></div>
<form method="post" action="<?= e(url($editing ? "/app/products/{$p['id']}" : '/app/products')) ?>" class="max-w-3xl space-y-6" data-loading
  x-data="{ track: <?= $track ? 'true' : 'false' ?>, cost: '<?= e(old('cost', $p['cost'] ?? '')) ?>', price: '<?= e(old('price', $p['price'] ?? '')) ?>' }">
  <?= csrf_field() ?>
  <section class="card grid gap-4 sm:grid-cols-2">
    <?= ui_field('name', 'Nombre', $p['name'] ?? '', ['required' => true, 'maxlength' => 150, 'wrap' => 'sm:col-span-2']) ?>
    <?= ui_field('sku', 'SKU (clave interna)', $p['sku'] ?? '', ['required' => true, 'maxlength' => 40, 'help' => 'Letras, números, punto o guion. Ejemplo: PROT-CHOC-2LB.']) ?>
    <?= ui_field('barcode', 'Código de barras', $p['barcode'] ?? '', ['maxlength' => 64, 'help' => 'Escanéalo aquí con el lector, si tiene.']) ?>
    <?= ui_select('category_id', 'Categoría', array_column($categories, 'name', 'id'), $p['category_id'] ?? null, ['placeholder' => 'Sin categoría']) ?>
    <?= ui_select('status', 'Estado', ['active' => 'Activo (se vende)', 'inactive' => 'Inactivo'], $p['status'] ?? 'active') ?>
    <?= ui_field('description', 'Descripción', $p['description'] ?? '', ['type' => 'textarea', 'rows' => 2, 'maxlength' => 500, 'wrap' => 'sm:col-span-2']) ?>
  </section>
  <section class="card grid gap-4 sm:grid-cols-2">
    <div><label class="label" for="f_cost">Costo</label><input id="f_cost" name="cost" type="number" step="0.01" min="0" class="input" x-model="cost">
      <p class="help">Se recalcula solo (promedio) con cada compra.</p><?php if ($err = error('cost')): ?><p class="error-text"><?= e($err) ?></p><?php endif ?></div>
    <div><label class="label" for="f_price">Precio de venta <span class="text-red-600">*</span></label><input id="f_price" name="price" type="number" step="0.01" min="0" class="input" x-model="price" required>
      <p class="help" x-show="Number(price) > 0 && Number(cost) > 0" x-cloak>Margen: <span x-text="Math.round((1 - Number(cost) / Number(price)) * 100) + '%'"></span></p>
      <?php if ($err = error('price')): ?><p class="error-text"><?= e($err) ?></p><?php endif ?></div>
    <label class="flex items-center gap-2 text-sm sm:col-span-2"><input type="checkbox" name="track_stock" value="1" class="checkbox" x-model="track"> Controlar existencias (desmárcalo para servicios, como renta de toalla)</label>
    <div x-show="track"><?= ui_field('min_stock', 'Stock mínimo', $p['min_stock'] ?? 0, ['type' => 'number', 'min' => 0, 'help' => 'Avisa cuando la existencia llega a este número. Cada sucursal puede tener el suyo.']) ?></div>
    <?php if (!$editing): ?>
      <div x-show="track"><?= ui_field('initial_stock', 'Existencia inicial en esta sucursal', 0, ['type' => 'number', 'min' => 0, 'help' => 'Lo que tienes hoy en anaquel. Las compras posteriores se registran en Inventario.']) ?></div>
    <?php endif ?>
  </section>
  <div class="flex gap-2"><button class="btn btn-primary"><?= $editing ? 'Guardar cambios' : 'Crear producto' ?></button>
    <a class="btn btn-secondary" href="<?= e(url($editing ? "/app/products/{$p['id']}" : '/app/products')) ?>">Cancelar</a></div>
</form>
