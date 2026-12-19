<?php App\Core\View::extend('layouts/app', ['title' => 'Reportes', 'breadcrumbs' => [['Reportes', null]]]); ?>
<div class="page-header"><div><h1 class="page-title">Reportes</h1><p class="page-subtitle">Filtra por periodo, sucursal, método y usuario; exporta a Excel (CSV).</p></div></div>
<div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
  <?php foreach ($reports as $k => [$t, $d]): ?>
    <a href="<?= e(url('/app/reports/view?r=' . $k)) ?>" class="card block transition hover:ring-brand-300"><h2 class="card-title"><?= e($t) ?></h2><p class="card-subtitle"><?= e($d) ?></p></a>
  <?php endforeach ?>
  <div class="card border-dashed bg-slate-50"><h2 class="card-title text-slate-500">Asistencias, ocupación, ventas e inventario</h2><p class="card-subtitle">Se agregan con los módulos de las fases 3 a 5.</p></div>
</div>
