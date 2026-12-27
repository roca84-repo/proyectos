<?php App\Core\View::extend('portal/layout', ['title' => 'Mi perfil']); $m = $l['member']; $token = App\Http\Controllers\Portal\PortalController::csrf($l); ?>
<section class="card">
  <p class="text-lg font-semibold"><?= e($m['first_name'] . ' ' . $m['last_name']) ?></p>
  <p class="text-sm text-slate-500">Socio #<?= (int) $m['member_number'] ?><?= $m['birth_date'] ? ' · Nacimiento ' . e(local_date($m['birth_date'])) : '' ?></p>
  <p class="mt-1 text-xs text-slate-500">Para corregir tu nombre o fecha de nacimiento, acude a recepción.</p>
</section>
<form method="post" action="<?= e(url('/portal/perfil')) ?>" class="card space-y-4"><input type="hidden" name="_pt" value="<?= e($token) ?>">
  <h2 class="font-semibold">Mis datos de contacto</h2>
  <?= ui_field('phone', 'Teléfono', $m['phone'], ['type' => 'tel', 'maxlength' => 30, 'autocomplete' => 'tel']) ?>
  <?= ui_field('whatsapp', 'WhatsApp', $m['whatsapp'], ['type' => 'tel', 'maxlength' => 30]) ?>
  <?= ui_field('email', 'Correo', $m['email'], ['type' => 'email', 'maxlength' => 190, 'autocomplete' => 'email']) ?>
  <?= ui_field('address', 'Dirección', $m['address'], ['maxlength' => 255]) ?>
  <?= ui_field('emergency_name', 'Contacto de emergencia', $m['emergency_name'], ['maxlength' => 120]) ?>
  <?= ui_field('emergency_phone', 'Teléfono de emergencia', $m['emergency_phone'], ['type' => 'tel', 'maxlength' => 30]) ?>
  <?php $prefs = App\Domain\Messaging\MessageService::prefs($m); ?>
  <fieldset class="space-y-2 border-t border-slate-100 pt-4" x-data="{ on: <?= (int) $m['whatsapp_opt_in'] ? 'true' : 'false' ?> }">
    <input type="hidden" name="comm" value="1">
    <legend class="font-semibold">Avisos por WhatsApp</legend>
    <label class="flex items-center gap-2 text-sm"><input type="checkbox" name="opt_in" value="1" class="checkbox" x-model="on"> Quiero recibir avisos de <?= e($l['org']['name']) ?> por WhatsApp</label>
    <div class="space-y-1.5 pl-6 text-sm" x-show="on">
      <?php foreach (App\Domain\Messaging\MessageService::CATEGORIES as $ck => $cl): ?>
        <label class="flex items-center gap-2"><input type="checkbox" name="prefs[<?= $ck ?>]" value="1" class="checkbox" <?= !empty($prefs[$ck]) ? 'checked' : '' ?>> <?= e($cl) ?></label>
      <?php endforeach ?>
    </div>
  </fieldset>
  <button class="btn btn-primary w-full">Guardar</button>
</form>
<section class="card flex items-center justify-between gap-3 text-sm" x-show="canOffer" x-cloak>
  <span><span class="block font-semibold text-slate-900">Instalar la app</span><span class="text-slate-500">Acceso directo en tu pantalla de inicio</span></span>
  <button type="button" class="btn btn-secondary btn-sm" x-on:click="start()">Instalar</button>
</section>
<form method="post" action="<?= e(url('/portal/salir')) ?>" class="text-center" data-confirm="Se cerrará el portal en este teléfono. Para volver a entrar necesitarás tu enlace. ¿Continuar?">
  <input type="hidden" name="_pt" value="<?= e($token) ?>"><button class="text-sm font-medium text-red-700 underline">Cerrar sesión en este teléfono</button></form>
