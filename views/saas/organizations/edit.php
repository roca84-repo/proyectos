<?php App\Core\View::extend('layouts/app', ['title' => 'Editar empresa', 'breadcrumbs' => [['Empresas', '/saas/organizations'], [$org['name'], "/saas/organizations/{$org['id']}"], ['Editar', null]]]); ?>
<div class="page-header"><h1 class="page-title">Editar <?= e($org['name']) ?></h1></div>
<form method="post" action="<?= e(url("/saas/organizations/{$org['id']}")) ?>" class="card space-y-4" data-loading>
  <?= csrf_field() ?>
  <div class="grid gap-4 sm:grid-cols-2"><?= App\Core\View::partial('saas/organizations/_fields', ['org' => $org]) ?></div>
  <div class="flex gap-3"><button class="btn btn-primary" type="submit">Guardar</button><a class="btn btn-secondary" href="<?= e(url("/saas/organizations/{$org['id']}")) ?>">Cancelar</a></div>
</form>
