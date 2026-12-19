<?php
App\Core\View::extend('layouts/app', ['title' => 'Pantallas de registro', 'breadcrumbs' => [['Configuración', '/app/settings'], ['Pantallas de registro', null]]]);
$form = function (?array $k) {
    ob_start(); ?>
    <?= ui_field('name', 'Nombre', $k['name'] ?? 'Entrada principal', ['required' => true, 'maxlength' => 100]) ?>
    <?= ui_field('title', 'Título', $k['title'] ?? '', ['maxlength' => 80, 'placeholder' => 'Registra tu entrada']) ?>
    <?= ui_field('subtitle', 'Instrucción', $k['subtitle'] ?? '', ['maxlength' => 160, 'placeholder' => 'Abre la cámara de tu teléfono y apunta al código.']) ?>
    <div class="grid grid-cols-2 gap-3">
      <?= ui_field('qr_seconds', 'El código cambia cada (segundos)', $k['qr_seconds'] ?? 30, ['type' => 'number', 'min' => 15, 'max' => 120, 'required' => true]) ?>
      <?= ui_field('accent_color', 'Color', $k['accent_color'] ?? '#f97316', ['type' => 'color']) ?>
    </div>
    <label class="flex items-center gap-2 text-sm"><input type="checkbox" name="allow_phone" value="1" class="checkbox" <?= ($k['allow_phone'] ?? 1) ? 'checked' : '' ?>>
      Permitir registrar la entrada escribiendo el teléfono</label>
    <?php return ob_get_clean();
};
?>
<div class="page-header"><div><h1 class="page-title">Pantallas de registro</h1>
  <p class="page-subtitle">Una pantalla (tablet o televisión) en la entrada de cada sucursal muestra un QR que cambia solo. El socio lo escanea con su celular o escribe su teléfono.</p></div></div>

<?php if (!$org['logo_path']): ?>
  <div class="alert alert-info mb-6">Sube el logotipo del gimnasio en <a class="link" href="<?= e(url('/app/settings')) ?>">Configuración</a> para que aparezca en la pantalla.</div>
<?php endif ?>

<div class="grid gap-6 lg:grid-cols-3">
  <section class="card self-start">
    <h2 class="card-title">Nueva pantalla</h2>
    <form method="post" action="<?= e(url('/app/settings/kiosks')) ?>" class="mt-3 space-y-4"><?= csrf_field() ?>
      <?= ui_select('branch_id', 'Sucursal', array_column($branches, 'name', 'id'), tenant()->branchId(), ['required' => true]) ?>
      <?= $form(null) ?>
      <button class="btn btn-primary" type="submit">Crear pantalla</button>
    </form>
  </section>

  <div class="space-y-6 lg:col-span-2">
    <?php if (!$kiosks): ?><?= ui_empty('Aún no hay pantallas', 'Crea una por sucursal y ábrela en la tablet o televisión de la entrada.') ?><?php endif ?>
    <?php foreach ($kiosks as $k): ?>
    <section class="card <?= $k['revoked_at'] ? 'opacity-60' : '' ?>">
      <div class="flex flex-wrap items-start justify-between gap-3">
        <div><h2 class="card-title"><?= e($k['name']) ?></h2>
          <p class="text-sm text-slate-500"><?= e($k['branch_name']) ?> · <?= $k['last_seen_at'] ? 'Última conexión ' . e(local_dt($k['last_seen_at'])) : 'Aún no se ha abierto' ?></p></div>
        <?php if ($k['revoked_at']): ?><?= ui_badge('Desactivada', 'gray') ?><?php else: ?>
          <a class="btn btn-primary btn-sm" href="<?= e($k['url']) ?>" target="_blank" rel="noopener"><?= icon('qr', 'h-4 w-4') ?> Abrir pantalla</a><?php endif ?>
      </div>
      <?php if (!$k['revoked_at']): ?>
        <label class="label mt-4" for="kurl<?= (int) $k['id'] ?>">Dirección para la tablet o televisión (no la compartas: quien la tenga puede mostrar la pantalla)</label>
        <input id="kurl<?= (int) $k['id'] ?>" class="input font-mono text-xs" readonly value="<?= e($k['url']) ?>">
        <details class="mt-4">
          <summary class="cursor-pointer text-sm font-medium text-brand-700">Personalizar</summary>
          <div class="mt-4 grid gap-6 md:grid-cols-2">
            <form method="post" action="<?= e(url("/app/settings/kiosks/{$k['id']}")) ?>" class="space-y-4"><?= csrf_field() ?>
              <?= $form($k) ?>
              <button class="btn btn-secondary" type="submit">Guardar cambios</button>
            </form>
            <div>
              <p class="label">Imagen de fondo</p>
              <p class="mb-2 text-xs text-slate-500">Foto del gimnasio (PNG, JPG o WEBP, máx. 3 MB). Se oscurece para que el código se lea bien.</p>
              <?php if ($k['background_path']): ?>
                <img src="<?= e(url('/registro/media?k=' . rawurlencode(substr($k['url'], strpos($k['url'], 'k=') + 2)) . '&f=bg')) ?>" alt="Fondo actual" class="mb-2 aspect-video w-full rounded-xl object-cover">
              <?php endif ?>
              <form method="post" action="<?= e(url("/app/settings/kiosks/{$k['id']}/background")) ?>" enctype="multipart/form-data" class="space-y-2"><?= csrf_field() ?>
                <input type="file" name="background" accept="image/png,image/jpeg,image/webp" required class="block w-full text-sm">
                <button class="btn btn-secondary btn-sm" type="submit">Subir imagen</button>
              </form>
              <?php if ($k['background_path']): ?>
                <form method="post" action="<?= e(url("/app/settings/kiosks/{$k['id']}/background")) ?>" class="mt-2"><?= csrf_field() ?><input type="hidden" name="remove" value="1">
                  <button class="btn btn-secondary btn-sm" type="submit">Quitar imagen</button></form>
              <?php endif ?>
              <div class="mt-6 border-t border-slate-100 pt-4">
                <?= ui_post_button("/app/settings/kiosks/{$k['id']}/revoke", 'Desactivar pantalla', 'La pantalla dejará de funcionar de inmediato. ¿Desactivarla?', 'btn btn-danger-soft btn-sm') ?>
              </div>
            </div>
          </div>
        </details>
      <?php endif ?>
    </section>
    <?php endforeach ?>
  </div>
</div>
