<?php
App\Core\View::extend('layouts/app', ['title' => 'Vender', 'breadcrumbs' => [['Vender', null]]]);
$methodsJson = array_map(fn ($m) => ['id' => (int) $m['id'], 'name' => $m['name'], 'kind' => $m['kind'], 'ref' => (bool) $m['requires_reference']], $methods);
$cfg = ['products' => $products, 'methods' => $methodsJson, 'allowNegative' => $allowNegative];
?>
<div class="page-header">
  <div><h1 class="page-title">Vender</h1><p class="page-subtitle">Busca o escanea los productos, cobra y entrega el ticket.</p></div>
  <div class="flex gap-2">
    <?php if (can('pos.view')): ?><a class="btn btn-secondary" href="<?= e(url('/app/pos/sales')) ?>">Ventas de hoy</a><?php endif ?>
    <?php if (can('inventory.view')): ?><a class="btn btn-secondary" href="<?= e(url('/app/products')) ?>">Productos</a><?php endif ?>
  </div>
</div>
<?php if (!$branch): ?>
  <?= ui_empty('Elige una sucursal', 'Selecciona la sucursal en la parte superior para vender.') ?>
<?php elseif (!$session): ?>
  <?= ui_empty('No hay caja abierta', 'Abre la caja de esta sucursal antes de vender.', can('cash.view') ? '/app/cash' : '', 'Ir a Caja') ?>
<?php elseif (!$products): ?>
  <?= ui_empty('Aún no hay productos', 'Da de alta los productos que vendes para empezar.', can('inventory.create') ? '/app/products/create' : '', 'Nuevo producto') ?>
<?php else: ?>
<form method="post" action="<?= e(url('/app/pos')) ?>" class="grid gap-6 lg:grid-cols-5" x-data="posCart(<?= e(json_encode($cfg, JSON_UNESCAPED_UNICODE)) ?>)" data-loading>
  <?= csrf_field() ?><input type="hidden" name="idempotency_key" value="<?= e($idempotency) ?>">
  <section class="space-y-3 lg:col-span-3">
    <div class="card p-3">
      <label for="pos_q" class="sr-only">Buscar producto</label>
      <div class="relative">
        <span class="pointer-events-none absolute left-3 top-1/2 -translate-y-1/2 text-slate-400"><?= icon('barcode', 'h-5 w-5') ?></span>
        <input id="pos_q" type="search" class="input pl-10" placeholder="Escanea el código o escribe el nombre" autocomplete="off" autofocus
          x-model="q" @keydown.enter.prevent="scan()">
      </div>
      <p class="mt-2 text-sm text-amber-700" x-show="notice" x-text="notice" x-cloak></p>
    </div>
    <div class="grid grid-cols-2 gap-2 sm:grid-cols-3">
      <template x-for="p in results" :key="p.id">
        <button type="button" class="card p-3 text-left transition hover:border-brand-300 hover:bg-brand-50 disabled:opacity-50" @click="add(p)" :disabled="short(p)">
          <p class="line-clamp-2 text-sm font-medium" x-text="p.name"></p>
          <p class="mt-1 text-xs text-slate-500"><span x-text="p.sku"></span><span x-show="p.category"> · <span x-text="p.category"></span></span></p>
          <div class="mt-2 flex items-end justify-between">
            <span class="font-semibold" x-text="fmt(p.price)"></span>
            <span class="text-xs" :class="p.track && p.stock <= 0 ? 'text-red-600' : 'text-slate-500'" x-text="p.track ? p.stock + ' disp.' : ''"></span>
          </div>
        </button>
      </template>
    </div>
    <p class="text-sm text-slate-500" x-show="results.length === 0" x-cloak>Sin coincidencias.</p>
  </section>

  <section class="card h-fit space-y-4 lg:col-span-2 lg:sticky lg:top-4">
    <h2 class="card-title">Venta</h2>
    <p class="text-sm text-slate-500" x-show="lines.length === 0">Agrega productos tocándolos o escaneándolos.</p>
    <ul class="divide-y divide-slate-100" x-show="lines.length" x-cloak>
      <template x-for="(l, i) in lines" :key="l.id">
        <li class="flex items-center gap-2 py-2 text-sm">
          <input type="hidden" :name="'items[' + i + '][product_id]'" :value="l.id">
          <input type="hidden" :name="'items[' + i + '][quantity]'" :value="l.qty">
          <div class="min-w-0 flex-1"><p class="truncate font-medium" x-text="l.name"></p><p class="text-xs text-slate-500" x-text="fmt(l.price)"></p></div>
          <button type="button" class="btn btn-secondary btn-sm px-2" @click="setQty(l, l.qty - 1)" aria-label="Quitar uno">−</button>
          <input type="number" min="0" class="input w-14 px-1 text-center" :value="l.qty" @change="setQty(l, $event.target.value)" aria-label="Cantidad">
          <button type="button" class="btn btn-secondary btn-sm px-2" @click="add(products.find(p => p.id === l.id))" aria-label="Agregar uno">+</button>
          <span class="w-20 text-right font-medium" x-text="fmt(l.qty * l.price)"></span>
        </li>
      </template>
    </ul>
    <dl class="space-y-1 border-t border-slate-100 pt-3 text-sm">
      <div class="flex justify-between"><dt class="text-slate-500">Subtotal</dt><dd x-text="fmt(subtotal)"></dd></div>
      <?php if (can('discounts.authorize')): ?>
      <div class="flex items-center justify-between gap-3"><dt class="text-slate-500"><label for="pos_discount">Descuento</label></dt>
        <dd><input id="pos_discount" name="discount" type="number" step="0.01" min="0" class="input w-28 text-right" x-model="discount" placeholder="0.00"></dd></div>
      <div x-show="Number(discount) > 0" x-cloak><?= ui_field('discount_reason', 'Motivo del descuento', '', ['maxlength' => 255]) ?></div>
      <?php endif ?>
      <div class="flex items-center justify-between gap-3"><dt class="text-slate-500"><label for="pos_coupon">Cupón</label></dt>
        <dd><input id="pos_coupon" name="coupon" class="input w-28 text-right uppercase" maxlength="30" placeholder="Código" autocomplete="off"></dd></div>
      <div class="flex justify-between pt-1 text-lg font-semibold"><dt>Total</dt><dd x-text="fmt(total)"></dd></div>
      <p class="text-xs text-slate-500">El descuento del cupón se calcula al cobrar.</p>
    </dl>
    <div class="grid gap-3 sm:grid-cols-2">
      <div><label class="label" for="pos_method">Método de pago</label>
        <select id="pos_method" name="payment_method_id" class="input" x-model.number="method">
          <?php foreach ($methods as $m): ?><option value="<?= (int) $m['id'] ?>"><?= e($m['name']) ?></option><?php endforeach ?>
        </select></div>
      <div x-show="kind === 'cash'"><label class="label" for="pos_received">Recibido</label>
        <input id="pos_received" name="received" type="number" step="0.01" min="0" class="input" x-model="received" placeholder="Opcional"></div>
      <div x-show="needsRef()" x-cloak class="sm:col-span-2"><?= ui_field('reference', 'Referencia', '', ['maxlength' => 100]) ?></div>
    </div>
    <p class="rounded-lg bg-emerald-50 px-3 py-2 text-sm text-emerald-800" x-show="kind === 'cash' && change > 0" x-cloak>Cambio: <b x-text="fmt(change)"></b></p>
    <p class="text-sm text-red-600" x-show="kind === 'cash' && Number(received) > 0 && change < 0" x-cloak>El efectivo recibido no alcanza.</p>
    <details class="text-sm">
      <summary class="cursor-pointer text-slate-600">Cliente (opcional)</summary>
      <div class="mt-2 grid gap-3 sm:grid-cols-2">
        <?= ui_field('member_number', 'Número de socio', '', ['type' => 'number', 'min' => 1]) ?>
        <?= ui_field('customer_name', 'Nombre (si no es socio)', '', ['maxlength' => 150]) ?>
      </div>
    </details>
    <button class="btn btn-primary w-full py-3 text-base" :disabled="lines.length === 0 || (kind === 'cash' && Number(received) > 0 && change < 0)">
      Cobrar <span x-text="fmt(total)"></span></button>
  </section>
</form>
<?php endif ?>
