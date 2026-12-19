<?php App\Core\View::extend('layouts/app', ['title' => 'Nuevo ticket', 'breadcrumbs' => [['Soporte', '/app/support'], ['Nuevo ticket', null]]]); ?>
<div class="page-header"><h1 class="page-title">Nuevo ticket</h1></div>
<form method="post" action="<?= e(url('/app/support')) ?>" class="card max-w-2xl space-y-4" data-loading>
  <?= csrf_field() ?>
  <div class="grid gap-4 sm:grid-cols-2">
    <?= ui_select('type', 'Tipo', app()->config('labels.ticket_type'), 'ticket', ['required' => true]) ?>
    <?= ui_select('priority', 'Prioridad', app()->config('labels.ticket_priority'), 'media', ['required' => true]) ?>
  </div>
  <?= ui_field('subject', 'Asunto', '', ['required' => true, 'maxlength' => 200]) ?>
  <?= ui_field('body', 'Descripción', '', ['type' => 'textarea', 'rows' => 6, 'required' => true, 'help' => 'Describe qué pasó, en qué pantalla y desde cuándo.']) ?>
  <button class="btn btn-primary" type="submit">Enviar</button>
</form>
