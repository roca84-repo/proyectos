<?php App\Core\View::extend('layouts/guest', ['title' => 'Nueva contraseña']); ?>
<h1 class="text-xl font-semibold text-slate-900">Nueva contraseña</h1>
<form method="post" action="<?= e(url('/reset-password')) ?>" class="mt-6 space-y-4" data-loading>
  <?= csrf_field() ?>
  <input type="hidden" name="token" value="<?= e($token) ?>">
  <?= ui_field('email', 'Correo electrónico', $email, ['type' => 'email', 'required' => true]) ?>
  <?= ui_field('password', 'Nueva contraseña', '', ['type' => 'password', 'required' => true, 'autocomplete' => 'new-password', 'help' => 'Mínimo 10 caracteres, con letras y números.']) ?>
  <?= ui_field('password_confirmation', 'Confirmar contraseña', '', ['type' => 'password', 'required' => true, 'autocomplete' => 'new-password']) ?>
  <?php if (error('token')): ?><p class="error-text">El enlace no es válido.</p><?php endif ?>
  <button type="submit" class="btn btn-primary w-full">Guardar contraseña</button>
</form>
