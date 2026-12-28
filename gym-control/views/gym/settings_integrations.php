<?php
App\Core\View::extend('layouts/app', ['title' => 'WhatsApp y Mercado Pago', 'breadcrumbs' => [['Configuración', '/app/settings'], ['WhatsApp y Mercado Pago', null]]]);
use App\Domain\Integrations\IntegrationService as I;
$base = rtrim(url('/'), '/');
$badge = function (array $c): string {
    if (!$c['configured']) return ui_badge('Sin configurar', 'gray');
    if (!$c['enabled']) return ui_badge('Desactivado', 'gray');
    return $c['verified_at'] ? ui_badge('Conectado', 'green') : ui_badge('Sin verificar', 'yellow');
};
$cats = App\Domain\Messaging\MessageService::CATEGORIES;
?>
<div class="page-header"><div><h1 class="page-title">WhatsApp y Mercado Pago</h1>
  <p class="page-subtitle">Recordatorios automáticos por WhatsApp con liga de pago: el socio elige su plan, paga en Mercado Pago y su membresía se renueva sola.</p></div></div>

<div class="grid gap-6 xl:grid-cols-2">
  <form method="post" action="<?= e(url('/app/settings/integrations/mercadopago')) ?>" class="card space-y-4" data-loading>
    <?= csrf_field() ?>
    <div class="flex items-start justify-between gap-3"><div><h2 class="card-title">Mercado Pago</h2>
      <p class="card-subtitle">El dinero cae directo en tu cuenta de Mercado Pago. Credenciales en <a class="link" href="https://www.mercadopago.com.mx/developers/panel/app" target="_blank" rel="noopener">Tus integraciones</a> → tu aplicación → Credenciales de producción.</p></div>
      <?= $badge($mp) ?></div>
    <?php if ($mp['last_error']): ?><div class="alert alert-error text-sm"><?= e($mp['last_error']) ?></div><?php endif ?>
    <label class="flex items-center gap-2 text-sm"><input type="checkbox" name="enabled" value="1" class="checkbox" <?= $mp['enabled'] ? 'checked' : '' ?>> Recibir pagos en línea</label>
    <label class="flex items-start gap-2 text-sm"><input type="checkbox" name="test_mode" value="1" class="checkbox mt-0.5" <?= ($mp['settings']['mode'] ?? '') === 'test' ? 'checked' : '' ?>>
      <span>Modo de prueba <span class="block text-xs text-slate-500">Usa las credenciales de prueba de tu aplicación; se paga con una cuenta compradora de prueba y no se mueve dinero real.</span></span></label>
    <?= ui_field('access_token', 'Access Token', '', ['placeholder' => I::mask($mp['secrets']['access_token'] ?? null) ?: 'APP_USR-…', 'autocomplete' => 'off',
        'help' => $mp['configured'] ? 'Déjalo en blanco para conservar el guardado.' : 'Empieza con APP_USR-. Se guarda cifrado.']) ?>
    <?= ui_field('webhook_secret', 'Clave secreta del webhook', '', ['placeholder' => I::mask($mp['secrets']['webhook_secret'] ?? null) ?: 'Opcional, recomendada', 'autocomplete' => 'off',
        'help' => 'En tu aplicación → Webhooks → Configurar notificaciones: pega la URL de abajo, marca el evento «Pagos» y copia aquí la clave secreta.']) ?>
    <?php if ($mp['webhook_key']): ?>
      <div><span class="label">URL de notificaciones (webhook)</span>
        <div class="flex gap-2"><input id="mp-hook" class="input font-mono text-xs" readonly value="<?= e($base . '/webhooks/mercadopago/' . $mp['webhook_key']) ?>"><button type="button" class="btn btn-secondary" data-copy="#mp-hook">Copiar</button></div></div>
    <?php endif ?>
    <div class="rounded-lg bg-slate-50 p-3 text-sm">
      <p class="font-medium">Planes que se ofrecen en la liga de pago</p>
      <?php if ($onlinePlans): ?><p class="text-slate-600"><?= e(implode(' · ', array_map(fn ($p) => $p['name'] . ' ' . money($p['price']), $onlinePlans))) ?></p>
      <?php else: ?><p class="text-amber-700">Ninguno todavía: en <a class="link" href="<?= e(url('/app/membership-plans')) ?>">Planes de membresía</a> edita cada plan y marca «Ofrecer en la liga de pago».</p><?php endif ?>
    </div>
    <div class="flex flex-wrap gap-2"><button class="btn btn-primary">Guardar y probar</button>
      <?php if ($mp['configured']): ?><button class="btn btn-secondary" formaction="<?= e(url('/app/settings/integrations/test?provider=mercadopago')) ?>">Probar conexión</button><?php endif ?></div>
  </form>

  <form method="post" action="<?= e(url('/app/settings/integrations/whatsapp')) ?>" class="card space-y-4" data-loading>
    <?= csrf_field() ?>
    <div class="flex items-start justify-between gap-3"><div><h2 class="card-title">WhatsApp Business (API oficial de Meta)</h2>
      <p class="card-subtitle">Necesitas una cuenta de WhatsApp Business verificada en <a class="link" href="https://business.facebook.com/" target="_blank" rel="noopener">Meta Business</a>, con un número dedicado y un token de acceso permanente (usuario del sistema).</p></div>
      <?= $badge($wa) ?></div>
    <?php if ($wa['last_error']): ?><div class="alert alert-error text-sm"><?= e($wa['last_error']) ?></div><?php endif ?>
    <label class="flex items-center gap-2 text-sm"><input type="checkbox" name="enabled" value="1" class="checkbox" <?= $wa['enabled'] ? 'checked' : '' ?>> Enviar mensajes automáticos</label>
    <div class="grid gap-3 sm:grid-cols-2">
      <?= ui_field('phone_number_id', 'Identificador del número', $wa['settings']['phone_number_id'] ?? '', ['inputmode' => 'numeric', 'help' => 'WhatsApp Manager → API → «Phone number ID».']) ?>
      <?= ui_field('waba_id', 'Identificador de la cuenta (WABA)', $wa['settings']['waba_id'] ?? '', ['inputmode' => 'numeric']) ?>
    </div>
    <?= ui_field('access_token', 'Token de acceso permanente', '', ['placeholder' => I::mask($wa['secrets']['access_token'] ?? null) ?: 'EAAG…', 'autocomplete' => 'off', 'help' => 'Se guarda cifrado. En blanco conserva el guardado.']) ?>
    <?= ui_field('app_secret', 'Clave secreta de la app de Meta', '', ['placeholder' => I::mask($wa['secrets']['app_secret'] ?? null) ?: 'Para validar los avisos de entrega', 'autocomplete' => 'off']) ?>
    <?php if ($wa['webhook_key']): ?>
      <div class="rounded-lg bg-slate-50 p-3 text-sm space-y-2">
        <p class="font-medium">Webhook de estados (entregado, leído, falló)</p>
        <div><span class="text-xs text-slate-500">URL de devolución de llamada</span>
          <div class="flex gap-2"><input id="wa-hook" class="input font-mono text-xs" readonly value="<?= e($base . '/webhooks/whatsapp/' . $wa['webhook_key']) ?>"><button type="button" class="btn btn-secondary" data-copy="#wa-hook">Copiar</button></div></div>
        <div><span class="text-xs text-slate-500">Token de verificación</span>
          <div class="flex gap-2"><input id="wa-verify" class="input font-mono text-xs" readonly value="<?= e($wa['settings']['verify_token'] ?? '') ?>"><button type="button" class="btn btn-secondary" data-copy="#wa-verify">Copiar</button></div></div>
        <p class="text-xs text-slate-500">En Meta suscribe el campo «messages».</p>
      </div>
    <?php endif ?>
    <div class="flex flex-wrap gap-2"><button class="btn btn-primary">Guardar y probar</button>
      <?php if ($wa['configured']): ?><button class="btn btn-secondary" formaction="<?= e(url('/app/settings/integrations/test?provider=whatsapp')) ?>">Probar conexión</button><?php endif ?></div>
  </form>
</div>

<?php if ($wa['configured']): ?>
<form id="prueba-wa" method="post" action="<?= e(url('/app/settings/integrations/whatsapp/send-test')) ?>" class="card mt-6 space-y-3" data-loading>
  <?= csrf_field() ?>
  <div><h2 class="card-title">Enviar mensaje de prueba</h2>
    <p class="card-subtitle">Manda un WhatsApp real desde el número del gimnasio para comprobar que todo funciona. «hello_world» es la plantilla de prueba que Meta crea en todas las cuentas (llega en inglés); las tuyas aparecen aquí cuando escribes su nombre en Meta. Cada envío cuenta como un mensaje en tu facturación de Meta.</p></div>
  <div class="grid gap-3 sm:grid-cols-3 sm:items-end">
    <?= ui_field('test_phone', 'Celular que recibe la prueba', (string) old('test_phone', ''), ['inputmode' => 'tel', 'placeholder' => '10 dígitos', 'required' => true]) ?>
    <div><label class="label" for="test_template">Plantilla</label>
      <select id="test_template" name="test_template" class="input">
        <option value="hello_world">hello_world (prueba de Meta)</option>
        <?php foreach ($templates as $k => $t): if (empty($t['meta_name'])) continue; ?>
          <option value="<?= e($k) ?>" <?= old('test_template') === $k ? 'selected' : '' ?>><?= e($t['name']) ?> · <?= e($t['meta_name']) ?></option>
        <?php endforeach ?>
      </select></div>
    <button class="btn btn-primary">Enviar prueba</button>
  </div>
  <?php if (!empty($tests)): $stLabel = ['sent' => ['Enviado a Meta', 'badge-gray'], 'delivered' => ['Entregado', 'badge-green'], 'read' => ['Leído', 'badge-green'], 'failed' => ['No entregado', 'badge-red']]; ?>
  <div class="border-t border-slate-100 pt-3">
    <h3 class="text-sm font-semibold">Últimas pruebas</h3>
    <p class="text-xs text-slate-500">«Enviado a Meta» significa que Meta lo aceptó; cambia a «Entregado» o «No entregado» cuando Meta avisa por el webhook (en Meta debe estar suscrito el campo «messages»).</p>
    <ul class="mt-2 divide-y divide-slate-100 text-sm">
      <?php foreach ($tests as $t): [$lbl, $cls] = $stLabel[$t['status']] ?? [$t['status'], 'badge-gray']; ?>
        <li class="flex flex-wrap items-center gap-x-3 gap-y-1 py-2">
          <span class="font-mono text-xs text-slate-500"><?= e(local_dt($t['created_at'], 'd/m H:i')) ?></span>
          <span><?= e($t['phone_masked']) ?></span>
          <span class="font-mono text-xs"><?= e($t['template']) ?></span>
          <span class="badge <?= $cls ?>"><?= e($lbl) ?></span>
          <?php if ($t['error']): ?><span class="w-full text-xs text-red-700"><?= e($t['error']) ?></span><?php endif ?>
        </li>
      <?php endforeach ?>
    </ul>
  </div>
  <?php endif ?>
</form>
<?php endif ?>

<form id="plantillas" method="post" action="<?= e(url('/app/settings/integrations/templates')) ?>" class="card mt-6 space-y-4" data-loading>
  <?= csrf_field() ?>
  <div><h2 class="card-title">Plantillas de mensajes</h2>
    <p class="card-subtitle">Meta solo permite mensajes automáticos con plantillas aprobadas. Crea cada una en WhatsApp Manager → Plantillas (categoría «Utilidad», o «Marketing» para cumpleaños y recuperación) con el texto sugerido, y escribe aquí su nombre exacto.
      Las que llevan botón de pago necesitan un botón «Visitar sitio web» con URL dinámica: <code class="rounded bg-slate-100 px-1 text-xs"><?= e($base) ?>/pagar/{{1}}</code>.</p></div>
  <div class="table-wrap -mx-5"><table class="table text-sm">
    <thead><tr><th>Mensaje</th><th>Texto sugerido para Meta</th><th class="w-56">Nombre en Meta</th><th class="w-24">Idioma</th><th>Activa</th></tr></thead>
    <tbody>
    <?php foreach ($templates as $k => $t): ?>
      <tr class="align-top"><td class="font-medium"><?= e($t['name']) ?><p class="text-xs font-normal text-slate-500"><?= e($cats[$t['category']]) ?></p></td>
        <td class="max-w-md text-slate-600"><?= e($t['body']) ?><?php if ($t['button']): ?><p class="mt-1 text-xs text-brand-700">+ botón «Pagar» con la liga de pago</p><?php endif ?>
          <p class="mt-1 text-xs text-slate-500">Variables: <?= e(implode(', ', array_map(fn ($i, $v) => '{{' . ($i + 1) . '}} ' . $v, array_keys($t['vars']), $t['vars']))) ?></p></td>
        <td><input class="input font-mono text-xs" name="t[<?= $k ?>][meta_name]" value="<?= e($t['meta_name'] ?? '') ?>" placeholder="<?= e($k) ?>" aria-label="Nombre en Meta de <?= e($t['name']) ?>"></td>
        <td><input class="input text-xs" name="t[<?= $k ?>][language]" value="<?= e($t['language'] ?? 'es_MX') ?>" aria-label="Idioma"></td>
        <td><input type="checkbox" class="checkbox" name="t[<?= $k ?>][enabled]" value="1" <?= $t['enabled'] ? 'checked' : '' ?> aria-label="Activar <?= e($t['name']) ?>"></td></tr>
    <?php endforeach ?>
    </tbody>
  </table></div>
  <h3 class="font-semibold">Cuándo se envían</h3>
  <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
    <?= ui_field('rules[expiry_days]', 'Días antes del vencimiento', implode(', ', $rules['expiry_days']), ['help' => 'Separados por coma. 0 = el día que vence. Ejemplo: 3, 0']) ?>
    <?= ui_field('rules[expired_days]', 'Días después de vencida', $rules['expired_days'], ['type' => 'number', 'min' => 0, 'max' => 30, 'help' => '0 = no avisar.']) ?>
    <?= ui_field('rules[class_hours]', 'Horas antes de cada clase', $rules['class_hours'], ['type' => 'number', 'min' => 0, 'max' => 24, 'help' => '0 = sin recordatorio de clase.']) ?>
    <div class="grid grid-cols-2 gap-2">
      <?= ui_field('rules[window_from]', 'Enviar desde', $rules['window_from'], ['type' => 'number', 'min' => 0, 'max' => 23]) ?>
      <?= ui_field('rules[window_to]', 'hasta (h)', $rules['window_to'], ['type' => 'number', 'min' => 1, 'max' => 24]) ?>
    </div>
  </div>
  <label class="flex items-start gap-2 text-sm"><input type="checkbox" name="rules[pay_link]" value="1" class="checkbox mt-0.5" <?= $rules['pay_link'] ? 'checked' : '' ?>>
    <span>Incluir botón «Pagar» con liga de pago en los avisos de vencimiento y recuperación<span class="block text-xs text-slate-500">Si lo desactivas, el texto sugerido pide al socio pasar a Administración y GYM CONTROL ya no manda el botón (la plantilla en Meta no debe llevarlo).</span></span></label>
  <label class="flex items-center gap-2 text-sm"><input type="checkbox" name="rules[birthday]" value="1" class="checkbox" <?= $rules['birthday'] ? 'checked' : '' ?>> Felicitar a los socios en su cumpleaños</label>
  <p class="text-sm text-slate-600">Si un socio paga antes de que salga su recordatorio, el recordatorio se cancela solo y recibe la confirmación de pago.</p>
  <button class="btn btn-primary">Guardar plantillas y reglas</button>
</form>
