<?php
App\Core\View::extend('signup/frame', ['title' => 'Registro', 'org' => $org, 'key' => $key]);
$how = App\Domain\Members\SignupService::HOW_FOUND;
$contact = trim(implode(' · ', array_filter([$org['phone'] ?? null, $org['email'] ?? null])));
?>
<form method="post" action="<?= e(url('/alta/' . $key)) ?>" enctype="multipart/form-data" class="space-y-4" data-loading
      x-data="signupForm({ ocr: '<?= e(url('/assets/vendor/tesseract')) ?>' })">
  <input type="hidden" name="ts" value="<?= (int) $ts ?>"><input type="hidden" name="k" value="<?= e($sig) ?>">
  <input type="hidden" name="ocr_fields" value="">
  <div class="hidden" aria-hidden="true"><label>No llenes este campo <input type="text" name="website" tabindex="-1" autocomplete="off"></label></div>

  <section class="card space-y-4">
    <div><h1 class="text-lg font-semibold">¡Bienvenido!</h1>
      <p class="mt-1 text-sm text-slate-600">Llena tus datos para registrarte. En recepción revisamos tu solicitud y te confirmamos tu alta.</p></div>
    <?php if (session()->getFlash('errors', [])): ?><div class="alert alert-error text-sm" role="alert">Revisa los datos marcados en rojo.</div><?php endif ?>
  </section>

  <section class="card space-y-4">
    <div><h2 class="card-title">Tu identificación</h2>
      <p class="card-subtitle">Toma una foto del frente de tu credencial y llenamos tus datos por ti. Solo la ve el personal del gimnasio.</p></div>
    <div class="grid grid-cols-3 gap-2 text-sm" role="radiogroup" aria-label="Tipo de identificación">
      <?php foreach (['ine' => 'INE', 'estudiante' => 'De estudiante', 'otra' => 'Otra'] as $k => $v): ?>
        <label class="flex cursor-pointer items-center justify-center rounded-lg border px-2 py-2 text-center font-medium" :class="docType === '<?= $k ?>' ? 'border-brand-600 bg-brand-50 text-brand-800' : 'border-slate-200'">
          <input type="radio" name="id_doc_type" value="<?= $k ?>" class="sr-only" x-model="docType" <?= $k === 'ine' ? 'checked' : '' ?>> <?= $v ?></label>
      <?php endforeach ?>
    </div>
    <label class="block cursor-pointer rounded-xl border-2 border-dashed border-slate-300 p-4 text-center hover:border-brand-400">
      <template x-if="idPreview"><img :src="idPreview" alt="Vista previa de tu identificación" class="mx-auto mb-3 max-h-48 rounded-lg"></template>
      <span class="btn btn-secondary pointer-events-none"><?= icon('upload', 'h-4 w-4') ?> <span x-text="idPreview ? 'Cambiar foto de la credencial' : 'Tomar o subir foto de la credencial'"></span></span>
      <input type="file" name="id_doc" accept="image/*" capture="environment" class="sr-only" @change="onId($event)">
      <span class="mt-2 block text-xs text-slate-500">De frente, con buena luz, sin reflejos y con la credencial completa en la foto.</span>
    </label>
    <?php if ($e = error('id_doc')): ?><p class="error-text"><?= e($e) ?></p><?php endif ?>
    <div x-show="scanning" x-cloak class="rounded-lg bg-brand-50 p-3 text-sm text-brand-900" role="status">
      Leyendo tu credencial… <span x-text="progress + '%'"></span>
      <div class="mt-2 h-1.5 overflow-hidden rounded bg-brand-100"><div class="h-full bg-brand-600 transition-all" :style="'width:' + progress + '%'"></div></div>
      <p class="mt-1 text-xs">La primera vez tarda un poco más mientras se descarga el lector.</p></div>
    <div x-show="read && read.length" x-cloak class="rounded-lg bg-amber-50 p-3 text-sm text-amber-900" role="status">
      <p class="font-semibold">Llenamos esto con tu credencial. Revísalo y corrige lo que haga falta:</p>
      <ul class="mt-1 list-disc pl-5"><template x-for="r in read" :key="r"><li x-text="r"></li></template></ul></div>
    <p x-show="readError" x-cloak class="rounded-lg bg-slate-50 p-3 text-sm text-slate-700" x-text="readError" role="status"></p>
  </section>

  <section class="card space-y-4">
    <h2 class="card-title">Tus datos</h2>
    <div class="grid gap-4 sm:grid-cols-2">
      <?= ui_field('first_name', 'Nombre(s)', '', ['required' => true, 'autocomplete' => 'given-name', 'maxlength' => 100]) ?>
      <?= ui_field('last_name', 'Apellidos', '', ['required' => true, 'autocomplete' => 'family-name', 'maxlength' => 150]) ?>
      <?= ui_field('phone', 'Celular', '', ['type' => 'tel', 'required' => true, 'inputmode' => 'tel', 'autocomplete' => 'tel-national', 'placeholder' => '10 dígitos']) ?>
      <?= ui_field('birth_date', 'Fecha de nacimiento', '', ['type' => 'date', 'max' => today_local(), 'autocomplete' => 'bday']) ?>
      <div class="sm:col-span-2" @input="tick++">
        <?= ui_field('email', 'Correo', '', ['type' => 'text', 'inputmode' => 'email', 'autocomplete' => 'email', 'autocapitalize' => 'none', 'spellcheck' => 'false',
            'placeholder' => 'tu.nombre', 'help' => 'Opcional. Con tu correo podrás entrar a la app del socio y apartar clases.']) ?>
        <div class="mt-2 flex flex-wrap gap-2" role="group" aria-label="Terminación del correo">
          <?php foreach (['gmail.com' => 'Gmail', 'outlook.com' => 'Outlook', 'hotmail.com' => 'Hotmail', 'yahoo.com' => 'Yahoo'] as $dom => $lbl): ?>
            <button type="button" class="rounded-full border px-3 py-1.5 text-sm font-medium transition"
              :class="emailDomain() === '<?= $dom ?>' ? 'border-brand-600 bg-brand-600 text-white' : 'border-slate-200 bg-white text-slate-700 hover:bg-slate-50'"
              @click="setDomain('<?= $dom ?>')">@<?= $lbl ?></button>
          <?php endforeach ?>
          <button type="button" class="rounded-full border border-slate-200 bg-white px-3 py-1.5 text-sm font-medium text-slate-700 hover:bg-slate-50" @click="setDomain('')">Otro</button>
        </div>
      </div>
      <?= ui_field('whatsapp', 'WhatsApp (si es otro número)', '', ['type' => 'tel', 'inputmode' => 'tel', 'placeholder' => 'Igual que tu celular', 'wrap' => 'sm:col-span-2']) ?>
      <?= ui_field('address', 'Dirección', '', ['autocomplete' => 'street-address', 'maxlength' => 255, 'wrap' => 'sm:col-span-2']) ?>
      <?= ui_field('curp', 'CURP', '', ['maxlength' => 18, 'autocapitalize' => 'characters', 'wrap' => 'sm:col-span-2', 'help' => 'Opcional.']) ?>
    </div>
  </section>

  <section class="card space-y-3">
    <div><h2 class="card-title">Tu foto</h2><p class="card-subtitle">Para tu credencial del gimnasio y para que en recepción te reconozcan. Opcional.</p></div>
    <label class="flex cursor-pointer items-center gap-4">
      <span class="grid h-20 w-20 shrink-0 place-items-center overflow-hidden rounded-full bg-slate-100 text-slate-400">
        <template x-if="photoPreview"><img :src="photoPreview" alt="Tu foto" class="h-full w-full object-cover"></template>
        <span x-show="!photoPreview"><?= icon('user', 'h-8 w-8') ?></span></span>
      <span class="btn btn-secondary pointer-events-none" x-text="photoPreview ? 'Cambiar foto' : 'Tomar o subir foto'"></span>
      <input type="file" name="photo" accept="image/*" capture="user" class="sr-only" @change="onPhoto($event)">
    </label>
    <?php if ($e = error('photo')): ?><p class="error-text"><?= e($e) ?></p><?php endif ?>
  </section>

  <section class="card space-y-4">
    <h2 class="card-title">En caso de emergencia</h2>
    <div class="grid gap-4 sm:grid-cols-2">
      <?= ui_field('emergency_name', 'Contacto de emergencia', '', ['maxlength' => 150]) ?>
      <?= ui_field('emergency_phone', 'Teléfono del contacto', '', ['type' => 'tel', 'inputmode' => 'tel', 'placeholder' => '10 dígitos']) ?>
      <?= ui_field('health_notes', '¿Alguna lesión, enfermedad o indicación médica que debamos saber?', '', ['type' => 'textarea', 'rows' => 3, 'maxlength' => 1000, 'wrap' => 'sm:col-span-2',
          'help' => 'Opcional. Solo lo ven el personal y tus entrenadores.']) ?>
    </div>
  </section>

  <section class="card space-y-4">
    <h2 class="card-title">Tu membresía</h2>
    <div class="grid gap-4 sm:grid-cols-2">
      <?php if (count($branches) > 1): ?>
        <?= ui_select('branch_id', 'Sucursal', array_column($branches, 'name', 'id'), null, ['required' => true, 'wrap' => 'sm:col-span-2']) ?>
      <?php else: ?><input type="hidden" name="branch_id" value="<?= (int) ($branches[0]['id'] ?? 0) ?>"><?php endif ?>
      <?php if ($plans): ?>
        <?= ui_select('membership_plan_id', '¿Qué plan te interesa?', array_combine(array_column($plans, 'id'), array_map(fn ($p) => $p['name'] . ' · ' . money($p['price']), $plans)),
            null, ['placeholder' => 'Todavía no sé', 'wrap' => 'sm:col-span-2']) ?>
      <?php endif ?>
      <?= ui_select('how_found', '¿Cómo nos conociste?', $how, null, ['placeholder' => 'Elige una opción', 'wrap' => 'sm:col-span-2']) ?>
    </div>
    <p class="text-xs text-slate-500">El pago se hace en recepción o con la liga que te enviemos al confirmar tu alta.</p>
  </section>

  <section class="card space-y-3 text-sm">
    <label class="flex items-start gap-2"><input type="checkbox" name="whatsapp_opt_in" value="1" class="checkbox mt-0.5" <?= old('whatsapp_opt_in') ? 'checked' : '' ?>>
      <span>Acepto recibir por WhatsApp avisos de <?= e($org['name']) ?> (vencimiento de mi membresía, clases y promociones). Puedo darme de baja cuando quiera.</span></label>
    <label class="flex items-start gap-2"><input type="checkbox" name="privacy" value="1" class="checkbox mt-0.5" required <?= old('privacy') ? 'checked' : '' ?>>
      <span>He leído y acepto el <a href="#aviso" class="link">aviso de privacidad</a>. <span class="text-red-600">*</span></span></label>
    <?php if ($e = error('privacy')): ?><p class="error-text">Debes aceptar el aviso de privacidad para registrarte.</p><?php endif ?>
    <details id="aviso" class="rounded-lg bg-slate-50 p-3 text-xs text-slate-600">
      <summary class="cursor-pointer font-medium text-slate-700">Aviso de privacidad</summary>
      <p class="mt-2"><?= e($org['legal_name'] ?: $org['name']) ?> es responsable de tus datos personales. Los usamos, junto con la foto de tu identificación si la compartes, para registrarte como socio, verificar tu identidad, controlar tu acceso,
        cobrar tu membresía, contactarte sobre tu servicio y atenderte en una emergencia. Tus datos de salud solo los consulta el personal autorizado para cuidar tu seguridad.
        No vendemos ni compartimos tus datos con terceros, salvo los proveedores que nos ayudan a operar (sistema de gestión, mensajería y pagos) y cuando la ley lo exija.
        Puedes pedir acceso, corrección, cancelación u oposición (derechos ARCO), o retirar tu consentimiento, en recepción<?= $contact ? ' o en ' . e($contact) : '' ?>.</p>
    </details>
    <button class="btn btn-primary w-full py-3 text-base" type="submit">Enviar mi registro</button>
  </section>
</form>
