<?php App\Core\View::extend('layouts/app', ['title' => 'Planes', 'breadcrumbs' => [['Planes', null]]]); ?>
<div class="page-header"><div><h1 class="page-title">Planes SaaS</h1><p class="page-subtitle">Precios, límites y módulos configurables. Nada está fijo en el código.</p></div>
  <a href="<?= e(url('/saas/plans/create')) ?>" class="btn btn-primary"><?= icon('plus', 'h-4 w-4') ?> Nuevo plan</a></div>
<?php if (array_filter($plans, fn ($p) => $p['is_active'] && (float) $p['price_monthly'] == 0.0)): ?>
  <div class="alert alert-warning mb-6">Hay planes activos con precio $0.00. Define sus precios antes de contratar clientes.</div>
<?php endif ?>
<div class="grid gap-6 md:grid-cols-2 xl:grid-cols-4">
  <?php foreach ($plans as $p): $f = $features[$p['id']] ?? []; ?>
    <section class="card flex flex-col">
      <div class="flex items-start justify-between"><h2 class="text-lg font-semibold"><?= e($p['name']) ?></h2>
        <?= $p['is_active'] ? ($p['is_public'] ? ui_badge('Activo', 'green') : ui_badge('Privado', 'blue')) : ui_badge('Inactivo', 'gray') ?></div>
      <p class="mt-1 text-sm text-slate-600"><?= e($p['description']) ?></p>
      <p class="mt-4"><span class="text-2xl font-bold"><?= e(money($p['price_monthly'])) ?></span><span class="text-sm text-slate-500"> / mes</span></p>
      <p class="text-sm text-slate-500"><?= e(money($p['price_yearly'])) ?> / año · <?= (int) $p['trial_days'] ?> días de prueba</p>
      <ul class="mt-4 flex-1 space-y-1 text-sm">
        <?php foreach ($catalog as $k => [$label, $type]): if ($type === 'bool' && ($f[$k] ?? '0') !== '1') continue; ?>
          <li><?= $type === 'limit' ? '<span class="font-medium">' . e(feature_value($f[$k] ?? null, 'limit')) . '</span> ' . e(mb_strtolower($label)) : '✓ ' . e($label) ?></li>
        <?php endforeach ?>
      </ul>
      <div class="mt-4 flex items-center justify-between border-t border-slate-100 pt-4 text-sm">
        <span class="text-slate-500"><?= (int) $p['orgs_count'] ?> empresa(s)</span>
        <a class="btn btn-secondary btn-sm" href="<?= e(url("/saas/plans/{$p['id']}/edit")) ?>">Editar</a></div>
    </section>
  <?php endforeach ?>
</div>
