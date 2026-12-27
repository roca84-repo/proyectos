<?php App\Core\View::extend('layouts/app', ['title' => 'Verificación en dos pasos', 'breadcrumbs' => [['Mi cuenta', '/account'], ['Verificación en dos pasos', null]]]); ?>
<div class="page-header"><h1 class="page-title">Verificación en dos pasos</h1></div>

<?php if ($codes): ?>
  <section class="card mb-6 border-amber-300 bg-amber-50">
    <h2 class="card-title">Tus códigos de recuperación</h2>
    <p class="card-subtitle">Guárdalos en un lugar seguro. Cada uno sirve una sola vez si pierdes tu teléfono. No se volverán a mostrar.</p>
    <ul class="mt-4 grid grid-cols-2 gap-2 font-mono text-sm sm:grid-cols-4">
      <?php foreach ($codes as $c): ?><li class="rounded bg-white px-3 py-2 text-center ring-1 ring-amber-200"><?= e($c) ?></li><?php endforeach ?>
    </ul>
  </section>
<?php endif ?>

<?php if ($enabled): ?>
  <section class="card max-w-xl">
    <p><?= ui_badge('Activa', 'green') ?> desde <?= e(local_dt($user['mfa_enabled_at'])) ?></p>
    <?php if ($required): ?>
      <p class="mt-4 text-sm text-slate-600">Tu rol exige la verificación en dos pasos, por eso no se puede desactivar. Si cambias de teléfono, pide a un administrador que la restablezca.</p>
    <?php else: ?>
      <form method="post" action="<?= e(url('/account/mfa/disable')) ?>" class="mt-6 space-y-4" data-confirm="¿Desactivar la verificación en dos pasos? Tu cuenta quedará menos protegida.">
        <?= csrf_field() ?>
        <?= ui_field('current_password', 'Confirma con tu contraseña', '', ['type' => 'password', 'required' => true]) ?>
        <button class="btn btn-danger" type="submit">Desactivar</button>
      </form>
    <?php endif ?>
  </section>
<?php else: ?>
  <section class="card max-w-2xl">
    <?php if ($required): ?><div class="alert alert-warning mb-5">Tu rol requiere este paso para poder usar el sistema.</div><?php endif ?>
    <ol class="space-y-6">
      <li>
        <p class="font-medium">1. Instala una aplicación autenticadora</p>
        <p class="text-sm text-slate-600">Google Authenticator, Microsoft Authenticator o Authy.</p>
      </li>
      <li>
        <p class="font-medium">2. Escanea este código</p>
        <div class="mt-3 flex flex-col gap-4 sm:flex-row sm:items-center">
          <div class="h-48 w-48 shrink-0 rounded-lg bg-white p-2 ring-1 ring-slate-200" data-qr="<?= e($uri) ?>" aria-label="Código QR para la aplicación autenticadora"></div>
          <div class="text-sm text-slate-600">¿No puedes escanear? Escribe esta clave manualmente:
            <code class="mt-2 block break-all rounded bg-slate-100 px-3 py-2 font-mono text-slate-800"><?= e(trim(chunk_split($secret, 4, ' '))) ?></code>
          </div>
        </div>
      </li>
      <li>
        <p class="font-medium">3. Escribe el código que muestra la aplicación</p>
        <form method="post" action="<?= e(url('/account/mfa/confirm')) ?>" class="mt-3 flex max-w-sm items-start gap-3" data-loading>
          <?= csrf_field() ?>
          <?= ui_field('code', 'Código de 6 dígitos', '', ['required' => true, 'inputmode' => 'numeric', 'maxlength' => 6, 'autocomplete' => 'one-time-code', 'wrap' => 'flex-1']) ?>
          <button class="btn btn-primary mt-6" type="submit">Activar</button>
        </form>
      </li>
    </ol>
  </section>
<?php endif ?>
