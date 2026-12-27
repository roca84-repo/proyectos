<?php
App\Core\View::extend('layouts/app', ['title' => 'Configuración', 'breadcrumbs' => [['Configuración', null]]]);
$tz = DateTimeZone::listIdentifiers(DateTimeZone::PER_COUNTRY, 'MX');
$edit = can('settings.update');
?>
<div class="page-header"><h1 class="page-title">Configuración de la empresa</h1>
  <div class="flex gap-2"><a class="btn btn-secondary" href="<?= e(url('/app/settings/payment-methods')) ?>">Métodos de pago</a>
  <?php if (can('settings.update')): ?><a class="btn btn-secondary" href="<?= e(url('/app/settings/kiosks')) ?>"><?= icon('qr', 'h-4 w-4') ?> Pantallas de registro</a>
  <a class="btn btn-secondary" href="<?= e(url('/app/settings/integrations')) ?>"><?= icon('chat', 'h-4 w-4') ?> WhatsApp y Mercado Pago</a>
  <a class="btn btn-secondary" href="<?= e(url('/app/settings/api')) ?>"><?= icon('key', 'h-4 w-4') ?> API y dispositivos</a><?php endif ?></div></div>
<div class="grid gap-6 lg:grid-cols-3">
  <form method="post" action="<?= e(url('/app/settings')) ?>" class="card space-y-4 lg:col-span-2" data-loading>
    <?= csrf_field() ?>
    <fieldset class="grid gap-4 sm:grid-cols-2" <?= $edit ? '' : 'disabled' ?>>
      <?= ui_field('name', 'Nombre comercial', $org['name'], ['required' => true]) ?>
      <?= ui_select('business_type', 'Tipo de negocio', app()->config('labels.business_type'), $org['business_type'], ['required' => true]) ?>
      <?= ui_field('legal_name', 'Razón social', $org['legal_name'], ['help' => 'Opcional']) ?>
      <?= ui_field('rfc', 'RFC', $org['rfc'], ['maxlength' => 13, 'help' => 'Opcional']) ?>
      <?= ui_field('email', 'Correo de contacto', $org['email'], ['type' => 'email']) ?>
      <?= ui_field('phone', 'Teléfono', $org['phone'], ['type' => 'tel', 'inputmode' => 'numeric']) ?>
      <?= ui_field('street', 'Calle y número', $org['street'], ['wrap' => 'sm:col-span-2']) ?>
      <?= ui_field('city', 'Ciudad', $org['city']) ?>
      <?= ui_field('state', 'Estado', $org['state']) ?>
      <?= ui_field('postal_code', 'Código postal', $org['postal_code'], ['inputmode' => 'numeric', 'maxlength' => 5]) ?>
      <?= ui_select('timezone', 'Zona horaria', array_combine($tz, $tz), $org['timezone'], ['required' => true]) ?>
      <?php $dr = (json_decode((string) $org['settings'], true) ?: [])['duplicate_rules'] ?? ['phone', 'email', 'name_birth']; ?>
      <?= ui_checks('duplicate_rules', 'Avisar de posibles socios duplicados por', ['phone' => 'Teléfono o WhatsApp', 'email' => 'Correo', 'name_birth' => 'Nombre + fecha de nacimiento'], $dr, ['wrap' => 'sm:col-span-2']) ?>
      <?= ui_field('duplicate_entry_minutes', 'Minutos para considerar una entrada repetida', (json_decode((string) $org['settings'], true) ?: [])['duplicate_entry_minutes'] ?? 10,
          ['type' => 'number', 'min' => 0, 'max' => 240, 'help' => 'Si el socio vuelve a pasar dentro de este tiempo no se descuenta otra visita.']) ?>
      <label class="flex items-start gap-2 text-sm"><input type="checkbox" name="member_qr" value="1" class="checkbox mt-0.5" <?= App\Domain\Access\AccessService::qrEnabled($org) ? 'checked' : '' ?>>
        <span>Mostrar el QR de acceso en el portal del socio<span class="help block">Desactivado: los socios registran su entrada escaneando la pantalla de registro o en recepción, y el portal no muestra el QR.</span></span></label>
      <label class="flex items-start gap-2 text-sm"><input type="checkbox" name="require_mfa" value="1" class="checkbox mt-0.5" <?= !empty((json_decode((string) $org['settings'], true) ?: [])['require_mfa']) ? 'checked' : '' ?>>
        <span>Exigir verificación en dos pasos a los roles marcados (propietario y gerentes por defecto)<span class="help block">Si está desactivada, cada usuario decide si la activa en «Mi cuenta». Recomendada para quien maneja caja y pagos.</span></span></label>
      <label class="flex items-start gap-2 text-sm"><input type="checkbox" name="allow_negative_stock" value="1" class="checkbox mt-0.5" <?= App\Domain\Inventory\InventoryService::allowNegative($org) ? 'checked' : '' ?>>
        <span>Permitir vender productos sin existencia<span class="help block">Desactivado (recomendado): el punto de venta no deja vender más piezas de las que hay. Activado: la existencia puede quedar en negativo hasta registrar la compra.</span></span></label>
      <div><span class="label">Moneda</span><p class="py-2 text-sm"><?= e($org['currency']) ?> <span class="text-slate-500">(la define el administrador del servicio)</span></p></div>
    </fieldset>
    <?php if ($edit): ?><button class="btn btn-primary" type="submit">Guardar cambios</button><?php endif ?>
  </form>
  <section class="card">
    <h2 class="card-title">Logotipo</h2>
    <div class="mt-4 grid h-32 place-items-center rounded-lg bg-slate-50 ring-1 ring-slate-200">
      <?php if ($org['logo_path']): ?><img src="<?= e(url('/app/settings/logo')) ?>" alt="Logotipo actual" class="max-h-28 max-w-full object-contain">
      <?php else: ?><span class="text-sm text-slate-400">Sin logotipo</span><?php endif ?>
    </div>
    <?php if ($edit): ?>
    <form method="post" action="<?= e(url('/app/settings/logo')) ?>" enctype="multipart/form-data" class="mt-4 space-y-3" data-loading>
      <?= csrf_field() ?>
      <input type="file" name="logo" accept="image/png,image/jpeg,image/webp" required class="block w-full text-sm file:mr-3 file:rounded-lg file:border-0 file:bg-brand-50 file:px-3 file:py-2 file:text-brand-800">
      <p class="help">PNG, JPG o WEBP, máximo <?= (int) app()->config('uploads.logo_max_kb') ?> KB.</p>
      <button class="btn btn-secondary w-full" type="submit">Subir logotipo</button>
    </form>
    <?php endif ?>
  </section>
</div>
