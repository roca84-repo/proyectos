<?php
$editing = $plan !== null;
App\Core\View::extend('layouts/app', ['title' => $editing ? 'Editar plan' : 'Nuevo plan', 'breadcrumbs' => [['Planes', '/saas/plans'], [$editing ? $plan['name'] : 'Nuevo', null]]]);
$oldF = old('features', null);
?>
<div class="page-header"><h1 class="page-title"><?= $editing ? 'Editar ' . e($plan['name']) : 'Nuevo plan' ?></h1></div>
<?php if ($editing): ?><div class="alert alert-info mb-6">Un cambio de precio aplica a nuevas contrataciones y renovaciones. Las suscripciones vigentes conservan el precio pactado. Los cambios de límites aplican de inmediato.</div><?php endif ?>
<form method="post" action="<?= e(url($editing ? "/saas/plans/{$plan['id']}" : '/saas/plans')) ?>" class="space-y-6" data-loading>
  <?= csrf_field() ?>
  <section class="card grid gap-4 sm:grid-cols-3">
    <?= ui_field('name', 'Nombre', $plan['name'] ?? '', ['required' => true]) ?>
    <?= ui_field('key', 'Clave interna', $plan['key'] ?? '', ['required' => true, 'help' => 'Minúsculas, números y guion bajo.', 'pattern' => '[a-z0-9_]{2,50}']) ?>
    <?= ui_field('sort_order', 'Orden', $plan['sort_order'] ?? 50, ['type' => 'number', 'required' => true]) ?>
    <?= ui_field('description', 'Descripción', $plan['description'] ?? '', ['wrap' => 'sm:col-span-3', 'maxlength' => 500]) ?>
    <?= ui_field('price_monthly', 'Precio mensual (MXN)', $plan['price_monthly'] ?? '0.00', ['type' => 'number', 'step' => '0.01', 'min' => 0, 'required' => true]) ?>
    <?= ui_field('price_yearly', 'Precio anual (MXN)', $plan['price_yearly'] ?? '0.00', ['type' => 'number', 'step' => '0.01', 'min' => 0, 'required' => true]) ?>
    <?= ui_field('trial_days', 'Días de prueba', $plan['trial_days'] ?? 14, ['type' => 'number', 'min' => 0, 'max' => 90, 'required' => true]) ?>
    <label class="flex items-center gap-2 text-sm"><input type="checkbox" name="is_active" value="1" class="checkbox" <?= old('is_active', $plan['is_active'] ?? 1) ? 'checked' : '' ?>> Activo (se puede contratar)</label>
    <label class="flex items-center gap-2 text-sm"><input type="checkbox" name="is_public" value="1" class="checkbox" <?= old('is_public', $plan['is_public'] ?? 1) ? 'checked' : '' ?>> Público</label>
  </section>
  <section class="card">
    <h2 class="card-title">Límites y módulos</h2>
    <div class="mt-4 grid gap-4 sm:grid-cols-3">
      <?php foreach ($catalog as $k => [$label, $type]): $v = $oldF[$k] ?? ($values[$k] ?? ($type === 'limit' ? '0' : '0')); ?>
        <?php if ($type === 'limit'): ?>
          <?= ui_field("features[$k]", $label, $v, ['type' => 'number', 'min' => -1, 'required' => true, 'help' => '-1 = ilimitado', 'error_key' => "features.$k"]) ?>
        <?php else: ?>
          <label class="check-card"><input type="checkbox" name="features[<?= e($k) ?>]" value="1" class="checkbox" <?= $v === '1' ? 'checked' : '' ?>> <span><?= e($label) ?></span></label>
        <?php endif ?>
      <?php endforeach ?>
    </div>
  </section>
  <div class="flex gap-3"><button class="btn btn-primary" type="submit">Guardar</button><a class="btn btn-secondary" href="<?= e(url('/saas/plans')) ?>">Cancelar</a></div>
</form>
