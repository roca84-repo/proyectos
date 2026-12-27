<?php
$editing = $user !== null;
App\Core\View::extend('layouts/app', ['title' => $editing ? 'Editar usuario' : 'Nuevo usuario',
    'breadcrumbs' => [['Usuarios', '/app/users'], [$editing ? $user['name'] : 'Nuevo', null]]]);
$roleOptions = [];
foreach ($roles as $r) {
    $roleOptions[$r['id']] = $r['name'] . ($r['requires_mfa'] ? ' · dos pasos si la empresa la exige' : '');
}
?>
<div class="page-header">
  <h1 class="page-title"><?= $editing ? e($user['name']) : 'Nuevo usuario' ?></h1>
  <?php if ($editing): ?><?= ui_badge(label('user_status', $user['status']), status_tone($user['status'])) ?><?php endif ?>
</div>
<form method="post" action="<?= e(url($editing ? "/app/users/{$user['id']}" : '/app/users')) ?>" class="space-y-6" data-loading>
  <?= csrf_field() ?>
  <section class="card grid gap-4 sm:grid-cols-2">
    <?= ui_field('name', 'Nombre completo', $user['name'] ?? '', ['required' => true, 'maxlength' => 150]) ?>
    <?= ui_field('email', 'Correo electrónico', $user['email'] ?? '', ['type' => 'email', 'required' => true, 'help' => 'Con este correo inicia sesión.']) ?>
    <?= ui_field('phone', 'Teléfono', $user['phone'] ?? '', ['type' => 'tel', 'inputmode' => 'numeric']) ?>
    <?php if (!$editing): ?>
      <div></div>
      <?= ui_field('password', 'Contraseña inicial', '', ['type' => 'password', 'required' => true, 'autocomplete' => 'new-password', 'help' => 'Mínimo 10 caracteres, con letras y números. Pide al usuario cambiarla al entrar.']) ?>
      <?= ui_field('password_confirmation', 'Confirmar contraseña', '', ['type' => 'password', 'required' => true, 'autocomplete' => 'new-password']) ?>
    <?php elseif ((int) $user['id'] !== auth()->id()): ?>
      <div class="sm:col-span-2 border-t border-slate-100 pt-4">
        <p class="text-sm font-medium text-slate-700">Cambiar contraseña</p>
        <p class="text-xs text-slate-500">Déjalo en blanco para conservar la actual. Al cambiarla se cierran todas las sesiones del usuario.</p>
      </div>
      <?= ui_field('password', 'Nueva contraseña', '', ['type' => 'password', 'autocomplete' => 'new-password', 'help' => 'Mínimo 10 caracteres, con letras y números.']) ?>
      <?= ui_field('password_confirmation', 'Confirmar nueva contraseña', '', ['type' => 'password', 'autocomplete' => 'new-password']) ?>
    <?php else: ?>
      <p class="sm:col-span-2 text-xs text-slate-500">Para cambiar tu propia contraseña entra a <a class="underline" href="<?= e(url('/account')) ?>">Mi cuenta</a>.</p>
    <?php endif ?>
  </section>
  <section class="card space-y-6">
    <?= ui_checks('role_ids', 'Roles', $roleOptions, $selectedRoles, ['required' => true]) ?>
    <?= ui_checks('branch_ids', 'Sucursales donde opera', array_column($branches, 'name', 'id'), $selectedBranches, ['required' => true]) ?>
  </section>
  <div class="flex gap-3"><button class="btn btn-primary" type="submit">Guardar</button><a href="<?= e(url('/app/users')) ?>" class="btn btn-secondary">Cancelar</a></div>
</form>

<?php if ($editing): ?>
<section class="card mt-8">
  <h2 class="card-title">Seguridad de la cuenta</h2>
  <dl class="mt-4 grid gap-4 text-sm sm:grid-cols-3">
    <div><dt class="text-slate-500">Último acceso</dt><dd><?= e(local_dt($user['last_login_at'])) ?> <?= e($user['last_login_ip'] ?? '') ?></dd></div>
    <div><dt class="text-slate-500">Verificación en dos pasos</dt><dd><?= $user['mfa_enabled_at'] ? 'Activa' : 'No configurada' ?></dd></div>
    <div><dt class="text-slate-500">Sesiones abiertas</dt><dd><?= count($sessions) ?></dd></div>
  </dl>
  <?php if ((int) $user['id'] !== auth()->id()): ?>
  <div class="mt-6 flex flex-wrap gap-2">
    <?php if ($sessions): ?><?= ui_post_button("/app/users/{$user['id']}/revoke-sessions", 'Cerrar todas sus sesiones', '¿Cerrar todas las sesiones de este usuario?') ?><?php endif ?>
    <?php if ($user['mfa_enabled_at']): ?><?= ui_post_button("/app/users/{$user['id']}/reset-mfa", 'Restablecer dos pasos', 'El usuario tendrá que volver a configurar su aplicación autenticadora. ¿Continuar?') ?><?php endif ?>
    <?php if ($user['status'] === 'active'): ?>
      <?= ui_post_button("/app/users/{$user['id']}/status", 'Desactivar usuario', 'El usuario no podrá iniciar sesión y se cerrarán sus sesiones. ¿Continuar?', 'btn btn-danger', ['status' => 'disabled']) ?>
    <?php else: ?>
      <?= ui_post_button("/app/users/{$user['id']}/status", 'Reactivar usuario', '', 'btn btn-secondary', ['status' => 'active']) ?>
    <?php endif ?>
  </div>
  <?php endif ?>
</section>
<?php endif ?>
