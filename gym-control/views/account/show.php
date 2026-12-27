<?php App\Core\View::extend('layouts/app', ['title' => 'Mi cuenta', 'breadcrumbs' => [['Mi cuenta', null]]]); ?>
<div class="page-header"><h1 class="page-title">Mi cuenta</h1></div>

<div class="grid gap-6 lg:grid-cols-2">
  <section class="card">
    <h2 class="card-title">Cambiar contraseña</h2>
    <p class="card-subtitle">Al cambiarla se cierran tus sesiones en otros dispositivos.</p>
    <form method="post" action="<?= e(url('/account/password')) ?>" class="mt-4 space-y-4" data-loading>
      <?= csrf_field() ?>
      <?= ui_field('current_password', 'Contraseña actual', '', ['type' => 'password', 'required' => true, 'autocomplete' => 'current-password']) ?>
      <?= ui_field('password', 'Nueva contraseña', '', ['type' => 'password', 'required' => true, 'autocomplete' => 'new-password', 'help' => 'Mínimo 10 caracteres, con letras y números.']) ?>
      <?= ui_field('password_confirmation', 'Confirmar nueva contraseña', '', ['type' => 'password', 'required' => true, 'autocomplete' => 'new-password']) ?>
      <button class="btn btn-primary" type="submit">Actualizar contraseña</button>
    </form>
  </section>

  <section class="card">
    <h2 class="card-title">Verificación en dos pasos</h2>
    <p class="card-subtitle">Protege tu cuenta con un código de tu teléfono además de la contraseña.</p>
    <div class="mt-4 flex items-center justify-between">
      <?= $user['mfa_enabled_at'] ? ui_badge('Activa desde ' . local_dt($user['mfa_enabled_at'], 'd/m/Y'), 'green') : ui_badge($mfaRequired ? 'Obligatoria · pendiente' : 'Inactiva', $mfaRequired ? 'red' : 'yellow') ?>
      <a href="<?= e(url('/account/mfa')) ?>" class="btn btn-secondary">Administrar</a>
    </div>
  </section>
</div>

<section class="card mt-6">
  <div class="flex flex-wrap items-center justify-between gap-3">
    <div><h2 class="card-title">Sesiones activas</h2><p class="card-subtitle">Dispositivos donde has iniciado sesión.</p></div>
    <?php if (count($sessions) > 1): ?>
      <?= ui_post_button('/account/sessions/revoke-others', 'Cerrar las demás sesiones', '¿Cerrar la sesión en todos los demás dispositivos?') ?>
    <?php endif ?>
  </div>
  <div class="table-wrap mt-4">
    <table class="table">
      <thead><tr><th>Dispositivo</th><th>IP</th><th>Inicio</th><th>Última actividad</th><th></th></tr></thead>
      <tbody>
      <?php foreach ($sessions as $s): ?>
        <tr>
          <td class="max-w-xs truncate" title="<?= e($s['user_agent']) ?>"><?= e($s['user_agent'] ?: 'Desconocido') ?></td>
          <td><?= e($s['ip']) ?></td>
          <td><?= e(local_dt(gmdate('Y-m-d H:i:s', (int) $s['created_at']))) ?></td>
          <td><?= e(local_dt(gmdate('Y-m-d H:i:s', (int) $s['last_activity']))) ?></td>
          <td class="text-right">
            <?php if ($s['id'] === $currentSession): ?><?= ui_badge('Este dispositivo', 'blue') ?>
            <?php else: ?><?= ui_post_button('/account/sessions/revoke', 'Cerrar', '¿Cerrar la sesión en este dispositivo?', 'btn btn-secondary btn-sm', ['session' => $s['id']]) ?><?php endif ?>
          </td>
        </tr>
      <?php endforeach ?>
      </tbody>
    </table>
  </div>
</section>
