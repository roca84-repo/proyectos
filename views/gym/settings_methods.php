<?php App\Core\View::extend('layouts/app', ['title' => 'Métodos de pago', 'breadcrumbs' => [['Configuración', '/app/settings'], ['Métodos de pago', null]]]); ?>
<div class="page-header"><h1 class="page-title">Métodos de pago</h1></div>
<div class="grid gap-6 lg:grid-cols-3">
  <div class="table-wrap card p-0 lg:col-span-2"><table class="table">
    <thead><tr><th>Método</th><th>Tipo</th><th>Referencia</th><th>Estado</th><th></th></tr></thead>
    <tbody>
    <?php foreach ($methods as $m): if ($m['kind'] === 'online') continue; /* Mercado Pago: lo maneja la liga de pago, no recepción */ ?>
      <tr><td class="font-medium"><?= e($m['name']) ?></td><td><?= e(App\Domain\Cash\CashService::KINDS[$m['kind']] ?? $m['kind']) ?></td><td><?= $m['requires_reference'] ? 'Obligatoria' : '—' ?></td>
        <td><?= ui_badge($m['is_active'] ? 'Activo' : 'Inactivo', $m['is_active'] ? 'green' : 'gray') ?></td>
        <td class="text-right"><?php if (can('settings.update')): ?><?= ui_post_button('/app/settings/payment-methods', $m['is_active'] ? 'Desactivar' : 'Activar', '', 'btn btn-secondary btn-sm', ['toggle_id' => $m['id']]) ?><?php endif ?></td></tr>
    <?php endforeach ?>
    </tbody>
  </table></div>
  <?php if (can('settings.update')): ?>
  <form method="post" action="<?= e(url('/app/settings/payment-methods')) ?>" class="card h-fit space-y-3" data-loading>
    <?= csrf_field() ?><h2 class="card-title">Agregar método</h2>
    <?= ui_field('name', 'Nombre', '', ['required' => true, 'placeholder' => 'Ej. Vales, Mercado Pago']) ?>
    <?= ui_select('kind', 'Se reporta como', App\Domain\Cash\CashService::KINDS, 'other', ['required' => true]) ?>
    <label class="flex items-center gap-2 text-sm"><input type="checkbox" name="requires_reference" value="1" class="checkbox"> Pedir referencia al cobrar</label>
    <button class="btn btn-primary w-full">Agregar</button>
  </form>
  <?php endif ?>
</div>
