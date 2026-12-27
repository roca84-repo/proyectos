<?php App\Core\View::extend('layouts/guest', ['title' => 'Recuperar contraseña']); ?>
<h1 class="text-xl font-semibold text-slate-900">Recuperar contraseña</h1>
<p class="mt-1 text-sm text-slate-500">Te enviaremos un enlace para crear una nueva contraseña. Vence en <?= (int) app()->config('security.password_reset_minutes') ?> minutos.</p>
<form method="post" action="<?= e(url('/forgot-password')) ?>" class="mt-6 space-y-4" data-loading>
  <?= csrf_field() ?>
  <?= ui_field('email', 'Correo electrónico', '', ['type' => 'email', 'required' => true, 'autofocus' => true]) ?>
  <button type="submit" class="btn btn-primary w-full">Enviar enlace</button>
</form>
<p class="mt-5 text-center text-sm"><a href="<?= e(url('/login')) ?>" class="link">Volver a iniciar sesión</a></p>
