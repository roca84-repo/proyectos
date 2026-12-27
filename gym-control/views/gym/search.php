<?php App\Core\View::extend('layouts/app', ['title' => 'Búsqueda']); ?>
<div class="page-header"><h1 class="page-title">Resultados para «<?= e($q) ?>»</h1></div>
<?php if (mb_strlen($q) < 2 && !ctype_digit($q)): ?>
  <?= ui_empty('Escribe al menos 2 caracteres.') ?>
<?php elseif (!$results): ?>
  <?= ui_empty('Sin resultados', 'Prueba con otro nombre o correo.') ?>
<?php else: ?>
  <ul class="card divide-y divide-slate-100 p-0">
    <?php foreach ($results as $res): ?>
      <li><a href="<?= e(url($res['url'])) ?>" class="flex items-center justify-between px-5 py-3 hover:bg-slate-50">
        <span><span class="font-medium"><?= e($res['title']) ?></span> <span class="text-sm text-slate-500"><?= e($res['subtitle']) ?></span></span><?= ui_badge($res['type'], 'blue') ?></a></li>
    <?php endforeach ?>
  </ul>
<?php endif ?>
