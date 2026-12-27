<?php
App\Core\View::extend('layouts/app', ['title' => 'Traspaso', 'breadcrumbs' => [['Inventario', '/app/inventory'], ['Traspaso', null]]]);
?>
<div class="page-header"><div><h1 class="page-title">Traspaso entre sucursales</h1><p class="page-subtitle">La mercancía sale de esta sucursal y entra de inmediato a la sucursal destino.</p></div></div>
<?php if (!$branches): ?>
  <?= ui_empty('No hay otra sucursal', 'Los traspasos necesitan al menos dos sucursales activas.') ?>
<?php elseif (!$products): ?>
  <?= ui_empty('No hay productos con inventario', 'Da de alta los productos primero.') ?>
<?php else: ?>
<form method="post" action="<?= e(url('/app/inventory/transfers')) ?>" class="grid gap-6 lg:grid-cols-3" data-loading
  x-data="itemPicker(<?= e(json_encode(['products' => $products], JSON_UNESCAPED_UNICODE)) ?>)" data-confirm="¿Registrar el traspaso?">
  <?= csrf_field() ?>
  <section class="card space-y-3 lg:col-span-2">
    <h2 class="card-title">Productos</h2>
    <div class="relative">
      <input type="search" class="input" placeholder="Escanea o busca un producto" x-model="q" @keydown.enter.prevent="scan()" aria-label="Buscar producto" autocomplete="off">
      <ul class="absolute z-10 mt-1 w-full divide-y divide-slate-100 rounded-lg border border-slate-200 bg-white shadow" x-show="q && results.length" x-cloak>
        <template x-for="p in results" :key="p.id"><li><button type="button" class="w-full px-3 py-2 text-left text-sm hover:bg-slate-50" @click="add(p)">
          <span x-text="p.name"></span> <span class="text-xs text-slate-500">(<span x-text="p.stock"></span> disp.)</span></button></li></template>
      </ul>
    </div>
    <div class="table-wrap -mx-5" x-show="lines.length" x-cloak><table class="table text-sm">
      <thead><tr><th>Producto</th><th class="text-right">Disponible</th><th class="w-28 text-right">Enviar</th><th></th></tr></thead>
      <tbody><template x-for="(l, i) in lines" :key="l.id"><tr>
        <td x-text="l.name"></td><td class="text-right" x-text="l.stock"></td>
        <td><input type="hidden" :name="'items[' + i + '][product_id]'" :value="l.id">
          <input type="number" min="1" :max="l.stock" class="input text-right" :name="'items[' + i + '][quantity]'" x-model.number="l.qty" required aria-label="Cantidad"></td>
        <td><button type="button" class="btn btn-secondary btn-sm" @click="remove(l)" aria-label="Quitar">✕</button></td></tr></template></tbody>
    </table></div>
  </section>
  <section class="card h-fit space-y-3">
    <?= ui_select('to_branch_id', 'Sucursal destino', array_column($branches, 'name', 'id'), null, ['required' => true]) ?>
    <?= ui_field('notes', 'Notas', '', ['type' => 'textarea', 'rows' => 2, 'maxlength' => 500]) ?>
    <button class="btn btn-primary w-full" :disabled="!lines.length">Registrar traspaso</button>
  </section>
</form>
<?php endif ?>
