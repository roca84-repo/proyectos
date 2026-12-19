<?php App\Core\View::extend('layouts/guest', ['title' => 'Verificación en dos pasos']); ?>
<h1 class="text-xl font-semibold text-slate-900">Verificación en dos pasos</h1>
<p class="mt-1 text-sm text-slate-500">Escribe el código de 6 dígitos de tu aplicación autenticadora, o uno de tus códigos de recuperación.</p>
<form method="post" action="<?= e(url('/mfa/challenge')) ?>" class="mt-6 space-y-4" data-loading>
  <?= csrf_field() ?>
  <?= ui_field('code', 'Código', '', ['required' => true, 'autofocus' => true, 'autocomplete' => 'one-time-code', 'inputmode' => 'numeric', 'maxlength' => 11]) ?>
  <button type="submit" class="btn btn-primary w-full">Verificar</button>
</form>
<p class="mt-5 text-center text-sm"><a href="<?= e(url('/login')) ?>" class="link">Volver</a></p>
