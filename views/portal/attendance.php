<?php App\Core\View::extend('portal/layout', ['title' => 'Mis asistencias']);
$labels = ['attended' => ['Asististe', 'green'], 'no_show' => ['No asististe', 'red'], 'late_cancel' => ['Cancelación tardía', 'yellow']]; ?>
<section class="card p-0"><h2 class="px-4 pt-4 font-semibold">Entradas al gimnasio</h2>
  <ul class="mt-2 divide-y divide-slate-100 text-sm"><?php foreach ($visits as $v): ?>
    <li class="flex justify-between px-4 py-2"><span><?= e(local_dt($v['created_at'])) ?></span><span class="text-slate-500"><?= e($v['branch']) ?></span></li>
  <?php endforeach ?><?php if (!$visits): ?><li class="px-4 py-4 text-slate-500">Sin registros.</li><?php endif ?></ul></section>
<section class="card p-0"><h2 class="px-4 pt-4 font-semibold">Clases</h2>
  <ul class="mt-2 divide-y divide-slate-100 text-sm"><?php foreach ($classes as $c): ?>
    <li class="flex items-center justify-between px-4 py-2"><span><?= e($c['activity']) ?><span class="block text-xs text-slate-500"><?= e(local_dt($c['starts_at'])) ?></span></span><?= ui_badge(...$labels[$c['status']]) ?></li>
  <?php endforeach ?><?php if (!$classes): ?><li class="px-4 py-4 text-slate-500">Sin registros.</li><?php endif ?></ul></section>
