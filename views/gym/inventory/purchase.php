<?php
App\Core\View::extend('layouts/app', ['title' => 'Registrar compra', 'breadcrumbs' => [['Inventario', '/app/inventory'], ['Compra', null]]]);
$kinds = App\Domain\Cash\CashService::KINDS;
?>
<div class="page-header"><div><h1 class="page-title">Registrar compra</h1><p class="page-subtitle">La mercancía entra a esta sucursal y el costo promedio se actualiza.</p></div></div>
<?php if (!$products): ?>
  <?= ui_empty('No hay productos con inventario', 'Da de alta los productos primero.', can('inventory.create') ? '/app/products/create' : '', 'Nuevo producto') ?>
<?php else: ?>
<form method="post" action="<?= e(url('/app/inventory/purchases')) ?>" class="grid gap-6 lg:grid-cols-3" data-loading
  x-data="itemPicker(<?= e(json_encode(['products' => $products, 'withCost' => true], JSON_UNESCAPED_UNICODE)) ?>)" data-confirm="¿Registrar la compra? Las existencias se actualizan de inmediato.">
  <?= csrf_field() ?>
  <section class="card space-y-3 lg:col-span-2">
    <h2 class="card-title">Productos</h2>
    <div class="relative">
      <input type="search" class="input" placeholder="Escanea o busca un producto" x-model="q" @keydown.enter.prevent="scan()" aria-label="Buscar producto" autocomplete="off">
      <ul class="absolute z-10 mt-1 w-full divide-y divide-slate-100 rounded-lg border border-slate-200 bg-white shadow" x-show="q && results.length" x-cloak>
        <template x-for="p in results" :key="p.id"><li><button type="button" class="w-full px-3 py-2 text-left text-sm hover:bg-slate-50" @click="add(p)">
          <span x-text="p.name"></span> <span class="font-mono text-xs text-slate-500" x-text="p.sku"></span></button></li></template>
      </ul>
    </div>
    <p class="text-sm text-slate-500" x-show="!lines.length">Agrega los productos de la factura o nota.</p>
    <div class="table-wrap -mx-5" x-show="lines.length" x-cloak><table class="table text-sm">
      <thead><tr><th>Producto</th><th class="w-24 text-right">Cantidad</th><th class="w-32 text-right">Costo unitario</th><th class="text-right">Importe</th><th></th></tr></thead>
      <tbody><template x-for="(l, i) in lines" :key="l.id"><tr>
        <td><span x-text="l.name"></span><p class="text-xs text-slate-500">Existencia: <span x-text="l.stock"></span></p>
          <input type="hidden" :name="'items[' + i + '][product_id]'" :value="l.id"></td>
        <td><input type="number" min="1" class="input text-right" :name="'items[' + i + '][quantity]'" x-model.number="l.qty" required aria-label="Cantidad"></td>
        <td><input type="number" min="0" step="0.01" class="input text-right" :name="'items[' + i + '][unit_cost]'" x-model="l.cost" required aria-label="Costo unitario"></td>
        <td class="text-right" x-text="fmt(l.qty * l.cost)"></td>
        <td><button type="button" class="btn btn-secondary btn-sm" @click="remove(l)" aria-label="Quitar">✕</button></td></tr></template></tbody>
    </table></div>
    <p class="text-right text-lg font-semibold" x-show="lines.length">Total <span x-text="fmt(total)"></span></p>
  </section>
  <section class="card h-fit space-y-3" x-data="{ exp: false, kind: 'cash' }">
    <?= ui_select('supplier_id', 'Proveedor', array_column($suppliers, 'name', 'id'), null, ['placeholder' => 'Sin proveedor']) ?>
    <?= ui_field('supplier_invoice', 'Factura o nota', '', ['maxlength' => 60]) ?>
    <?= ui_field('notes', 'Notas', '', ['type' => 'textarea', 'rows' => 2, 'maxlength' => 500]) ?>
    <?php if (can('expenses.create')): ?>
    <label class="flex items-center gap-2 text-sm"><input type="checkbox" name="expense" value="1" class="checkbox" x-model="exp"> Registrar el pago como egreso</label>
    <div x-show="exp" x-cloak class="space-y-3">
      <div><label class="label" for="pk">Pagado con</label><select id="pk" name="method_kind" class="input" x-model="kind">
        <?php foreach ($kinds as $k => $v): ?><option value="<?= $k ?>"><?= e($v) ?></option><?php endforeach ?></select></div>
      <label class="flex items-center gap-2 text-sm" x-show="kind === 'cash'"><input type="checkbox" name="from_cash" value="1" class="checkbox" <?= $session ? 'checked' : 'disabled' ?>>
        Con efectivo de la caja <?= $session ? '' : '(no hay caja abierta)' ?></label>
    </div>
    <?php endif ?>
    <button class="btn btn-primary w-full" :disabled="!lines.length">Registrar compra</button>
  </section>
</form>
<?php endif ?>
