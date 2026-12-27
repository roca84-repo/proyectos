<?php App\Core\View::extend('layouts/guest', ['title' => 'Iniciar sesión']); ?>
<h1 class="text-xl font-semibold text-slate-900">Iniciar sesión</h1>
<p class="mt-1 text-sm text-slate-500">Entra con el correo que te asignó tu administrador.</p>
<form method="post" action="<?= e(url('/login')) ?>" class="mt-6 space-y-4" data-loading>
  <?= csrf_field() ?>
  <?= ui_field('email', 'Correo electrónico', '', ['type' => 'email', 'required' => true, 'autofocus' => true, 'autocomplete' => 'username']) ?>
  <?= ui_field('password', 'Contraseña', '', ['type' => 'password', 'required' => true, 'autocomplete' => 'current-password']) ?>
  <button type="submit" class="btn btn-primary w-full">Entrar</button>
</form>
<p class="mt-5 text-center text-sm"><a href="<?= e(url('/forgot-password')) ?>" class="link">¿Olvidaste tu contraseña?</a></p>
