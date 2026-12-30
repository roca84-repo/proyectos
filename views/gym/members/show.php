<?php
$name = $member['first_name'] . ' ' . $member['last_name'];
App\Core\View::extend('layouts/app', ['title' => $name, 'breadcrumbs' => [['Socios', '/app/members'], ['#' . $member['member_number'] . ' ' . $name, null]]]);
$tabs = ['resumen' => 'Resumen', 'membresias' => 'Membresías', 'cuentas' => 'Cuentas y pagos', 'acceso' => 'Acceso y asistencias', 'clases' => 'Clases', 'notas' => 'Notas', 'documentos' => 'Documentos'];
if (can('loyalty.view')) { $tabs['puntos'] = 'Puntos'; }
if (can('audit.view')) { $tabs['historial'] = 'Historial'; }
$link = fn (string $t) => url("/app/members/{$member['id']}?tab=$t");
$colors = ['green' => 'bg-green-500', 'yellow' => 'bg-amber-400', 'red' => 'bg-red-500'];
$planOptions = [];
foreach ($plans as $p) { $planOptions[$p['id']] = $p['name'] . ' · ' . money($p['price']) . ' · ' . App\Domain\Memberships\MembershipService::TYPES[$p['duration_type']]; }
$canDiscount = can('discounts.authorize');
?>
<div class="page-header">
  <div class="flex items-center gap-4">
    <?php if ($member['photo_path']): ?>
      <img src="<?= e(url("/app/members/{$member['id']}/photo")) ?>" alt="Fotografía de <?= e($name) ?>" class="h-20 w-20 rounded-xl object-cover ring-1 ring-slate-200">
    <?php else: ?>
      <div class="grid h-20 w-20 place-items-center rounded-xl bg-brand-100 text-2xl font-semibold text-brand-800"><?= e(mb_strtoupper(mb_substr($member['first_name'], 0, 1) . mb_substr($member['last_name'], 0, 1))) ?></div>
    <?php endif ?>
    <div>
      <h1 class="page-title"><?= e($name) ?></h1>
      <p class="page-subtitle">Socio #<?= (int) $member['member_number'] ?> · <?= e($member['branch_name']) ?> · desde <?= e(local_date($member['registered_on'])) ?></p>
      <p class="mt-1"><?= ui_badge(label('member_status', $member['status']), status_tone($member['status'])) ?></p>
    </div>
  </div>
  <div class="flex flex-wrap gap-2">
    <?php if (can('payments.create')): ?><a class="btn btn-primary" href="<?= e(url('/app/payments/create?member_id=' . $member['id'])) ?>"><?= icon('card', 'h-4 w-4') ?> Cobrar</a><?php endif ?>
    <?php if (can('members.update')): ?><a class="btn btn-secondary" href="<?= e(url("/app/members/{$member['id']}/edit")) ?>">Editar</a><?php endif ?>
  </div>
</div>

<nav class="mb-6 flex gap-1 overflow-x-auto border-b border-slate-200" aria-label="Secciones del expediente">
  <?php foreach ($tabs as $k => $t): ?>
    <a href="<?= e($link($k)) ?>" class="whitespace-nowrap border-b-2 px-4 py-2 text-sm font-medium <?= $tab === $k ? 'border-brand-600 text-brand-700' : 'border-transparent text-slate-500 hover:text-slate-800' ?>"><?= e($t) ?></a>
  <?php endforeach ?>
</nav>

<?php if ($tab === 'resumen'): ?>
<div class="grid gap-6 lg:grid-cols-3">
  <section class="card">
    <h2 class="card-title">Derecho de acceso</h2>
    <p class="card-subtitle">Calculado por separado del estado de la membresía y del pago.</p>
    <div class="mt-4 flex items-center gap-3">
      <span class="h-10 w-10 shrink-0 rounded-full <?= $colors[$access['color']] ?>" aria-hidden="true"></span>
      <div><p class="font-semibold"><?= e($access['label']) ?></p>
        <?php foreach ($access['reasons'] as $why): ?><p class="text-sm text-slate-600"><?= e($why) ?></p><?php endforeach ?></div>
    </div>
    <p class="mt-3 text-xs text-slate-500">Validado para la sucursal activa. El registro de entradas llega en la Fase 3.</p>
  </section>
  <section class="card">
    <h2 class="card-title">Saldo</h2>
    <dl class="mt-3 space-y-2 text-sm">
      <div class="flex justify-between"><dt class="text-slate-500">Por pagar</dt><dd class="font-semibold <?= $balance['owed'] > 0 ? 'text-red-700' : '' ?>"><?= e(money($balance['owed'])) ?></dd></div>
      <div class="flex justify-between"><dt class="text-slate-500">Saldo a favor (anticipos)</dt><dd class="font-semibold"><?= e(money($balance['credit'])) ?></dd></div>
    </dl>
    <?php if ($balance['owed'] > 0 && $balance['credit'] > 0 && can('payments.create')): ?>
      <div class="mt-3"><?= ui_post_button("/app/members/{$member['id']}/apply-credit", 'Aplicar saldo a favor', '¿Usar el saldo a favor para pagar las cuentas pendientes?') ?></div>
    <?php endif ?>
  </section>
  <section class="card">
    <h2 class="card-title">Contacto</h2>
    <dl class="mt-3 space-y-1.5 text-sm">
      <div><dt class="inline text-slate-500">Teléfono:</dt> <dd class="inline"><?= e($member['phone'] ?: '—') ?></dd></div>
      <div><dt class="inline text-slate-500">WhatsApp:</dt> <dd class="inline"><?= e($member['whatsapp'] ?: '—') ?></dd></div>
      <div><dt class="inline text-slate-500">Correo:</dt> <dd class="inline"><?= e($member['email'] ?: '—') ?></dd></div>
      <div><dt class="inline text-slate-500">Nacimiento:</dt> <dd class="inline"><?= e(local_date($member['birth_date'])) ?></dd></div>
      <div><dt class="inline text-slate-500">Emergencia:</dt> <dd class="inline"><?= e(trim(($member['emergency_name'] ?? '') . ' ' . ($member['emergency_phone'] ?? '')) ?: '—') ?></dd></div>
    </dl>
    <?php if ($member['notes']): ?><p class="mt-3 rounded-lg bg-slate-50 p-3 text-sm"><?= e($member['notes']) ?></p><?php endif ?>
  </section>
</div>
<?php if (can('members.update')): $prefs = App\Domain\Messaging\MessageService::prefs($member); ?>
<form method="post" action="<?= e(url("/app/members/{$member['id']}/consent")) ?>" class="card mt-6 space-y-3" data-loading x-data="{ on: <?= (int) $member['whatsapp_opt_in'] ? 'true' : 'false' ?> }">
  <?= csrf_field() ?>
  <div class="flex flex-wrap items-start justify-between gap-3"><div><h2 class="card-title">Avisos por WhatsApp</h2>
    <p class="card-subtitle">Solo se envían si el socio aceptó recibirlos. <?php if ($member['whatsapp_opt_in_at']): ?>Último cambio: <?= e(local_dt($member['whatsapp_opt_in_at'])) ?> (<?= e($member['whatsapp_opt_in_source'] ?? '') ?>).<?php endif ?></p></div>
    <?php if (can('communications.view')): ?><a class="btn btn-secondary btn-sm" href="<?= e(url('/app/messages?member=' . $member['id'])) ?>">Ver mensajes</a><?php endif ?></div>
  <label class="flex items-center gap-2 text-sm"><input type="checkbox" name="opt_in" value="1" class="checkbox" x-model="on"> El socio acepta recibir mensajes de WhatsApp de <?= e(tenant()->organization()['name']) ?></label>
  <div class="flex flex-wrap gap-x-5 gap-y-2 pl-6 text-sm" x-show="on">
    <?php foreach (App\Domain\Messaging\MessageService::CATEGORIES as $ck => $cl): ?>
      <label class="flex items-center gap-2"><input type="checkbox" name="prefs[<?= $ck ?>]" value="1" class="checkbox" <?= !empty($prefs[$ck]) ? 'checked' : '' ?>> <?= e($cl) ?></label>
    <?php endforeach ?>
  </div>
  <button class="btn btn-secondary btn-sm">Guardar preferencias</button>
</form>
<?php endif ?>
<?php if (can('communications.create') && app()->make(App\Domain\Integrations\IntegrationService::class)->enabled(tenant()->id(), 'whatsapp')):
  $waOpts = app()->make(App\Domain\Messaging\MessageService::class)->manualOptions(tenant()->id(), (int) $member['id']);
  $firstOk = array_key_first(array_filter($waOpts, fn ($o) => $o['ok'])) ?? 'expiry_reminder'; ?>
<form method="post" action="<?= e(url("/app/members/{$member['id']}/whatsapp-notice")) ?>" class="card mt-6 space-y-3" data-loading data-confirm="¿Enviar este aviso por WhatsApp a <?= e($member['first_name']) ?> ahora?"
      x-data="{ key: '<?= e($firstOk) ?>', opts: <?= e(json_encode(array_map(fn ($o) => ['ok' => $o['ok'], 'why' => $o['why'], 'preview' => $o['preview']], $waOpts), JSON_UNESCAPED_UNICODE)) ?> }">
  <?= csrf_field() ?>
  <div><h2 class="card-title">Enviar aviso por WhatsApp</h2>
    <p class="card-subtitle">Sale ahora mismo desde el número del gimnasio con la plantilla aprobada por Meta y queda registrado en Mensajes, igual que los automáticos.</p></div>
  <?php if (!(int) $member['whatsapp_opt_in']): ?>
    <p class="text-sm text-amber-700">Este socio no ha aceptado recibir mensajes de WhatsApp. Si ya te dio su permiso, márcalo arriba en «Avisos por WhatsApp».</p>
  <?php else: ?>
    <div class="flex flex-wrap items-end gap-3">
      <label class="block text-sm"><span class="label">Aviso</span>
        <select name="key" class="input" x-model="key">
          <?php foreach ($waOpts as $k => $o): ?><option value="<?= e($k) ?>"><?= e($o['name']) ?></option><?php endforeach ?>
        </select></label>
      <button class="btn btn-primary" :disabled="!opts[key].ok">Enviar ahora</button>
    </div>
    <div class="rounded-lg bg-green-50 p-3 text-sm text-slate-800" x-show="opts[key].ok"><span class="block text-xs font-medium text-green-800">Lo que recibirá</span><span x-text="opts[key].preview"></span></div>
    <p class="text-sm text-amber-700" x-show="!opts[key].ok" x-text="opts[key].why"></p>
  <?php endif ?>
</form>
<?php endif ?>
<?php if (can('members.update')): ?>
<div class="mt-6 grid gap-6 lg:grid-cols-2">
  <form method="post" action="<?= e(url("/app/members/{$member['id']}/photo")) ?>" enctype="multipart/form-data" class="card space-y-3" data-loading>
    <?= csrf_field() ?><h2 class="card-title">Fotografía</h2>
    <input type="file" name="photo" accept="image/jpeg,image/png,image/webp" capture="user" required class="block w-full text-sm file:mr-3 file:rounded-lg file:border-0 file:bg-brand-50 file:px-3 file:py-2 file:text-brand-800">
    <p class="help">JPG, PNG o WEBP, máximo 3 MB. En el celular puedes tomarla con la cámara.</p>
    <button class="btn btn-secondary" type="submit">Subir fotografía</button>
  </form>
  <form method="post" action="<?= e(url("/app/members/{$member['id']}/status")) ?>" class="card space-y-3" data-confirm="¿Cambiar el estado del socio?">
    <?= csrf_field() ?><h2 class="card-title">Estado del socio</h2>
    <?php $opts = ['suspended' => 'Suspender', 'inactive' => 'Marcar inactivo'] + (can('members.delete') ? ['dropped' => 'Dar de baja'] : []);
      if (in_array($member['status'], App\Domain\Members\MemberService::MANUAL_STATUSES, true)) { $opts = ['reactivate' => 'Reactivar (estado según su membresía)'] + $opts; } ?>
    <div class="grid gap-3 sm:grid-cols-2">
      <?= ui_select('status', 'Acción', $opts, null, ['required' => true]) ?>
      <?= ui_field('reason', 'Motivo', '', ['required' => true, 'maxlength' => 255]) ?>
    </div>
    <button class="btn btn-secondary" type="submit">Aplicar</button>
  </form>
</div>
<?php endif ?>

<?php elseif ($tab === 'membresias'): ?>
<?php if (can('memberships.create')): ?>
<form method="post" action="<?= e(url("/app/members/{$member['id']}/memberships")) ?>" class="card mb-6 space-y-4" data-loading x-data="{ discount: <?= old('discount') ? 'true' : 'false' ?> }">
  <?= csrf_field() ?>
  <h2 class="card-title">Vender membresía</h2>
  <?php if (!$plans): ?><p class="text-sm text-slate-600">No hay planes activos. <a class="link" href="<?= e(url('/app/membership-plans/create')) ?>">Crea un plan</a>.</p><?php else: ?>
  <div class="grid gap-4 sm:grid-cols-3">
    <?= ui_select('membership_plan_id', 'Plan', $planOptions, null, ['required' => true, 'wrap' => 'sm:col-span-2']) ?>
    <?= ui_field('starts_on', 'Inicia', today_local(), ['type' => 'date', 'required' => true]) ?>
  </div>
  <?php if ($canDiscount): ?>
    <label class="flex items-center gap-2 text-sm"><input type="checkbox" class="checkbox" x-model="discount"> Aplicar descuento</label>
    <div class="grid gap-4 sm:grid-cols-3" x-show="discount" x-cloak>
      <?= ui_field('discount', 'Descuento ($)', '', ['type' => 'number', 'step' => '0.01', 'min' => 0]) ?>
      <?= ui_field('discount_reason', 'Motivo del descuento', '', ['wrap' => 'sm:col-span-2']) ?>
    </div>
  <?php endif ?>
  <div class="flex flex-wrap gap-2">
    <?php if (can('payments.create')): ?><button class="btn btn-primary" type="submit" name="charge_now" value="1">Vender y cobrar</button><?php endif ?>
    <button class="btn btn-secondary" type="submit">Vender y cobrar después</button>
  </div>
  <?php endif ?>
</form>
<?php endif ?>

<?php if (!$memberships): ?>
  <?= ui_empty('Sin membresías', 'Vende la primera membresía con el formulario de arriba.') ?>
<?php endif ?>
<?php foreach ($memberships as $mm): $live = in_array($mm['status'], ['active', 'frozen', 'expired'], true); ?>
  <section class="card mb-4">
    <div class="flex flex-wrap items-start justify-between gap-3">
      <div>
        <h3 class="font-semibold"><?= e($mm['snapshot']['name'] ?? $mm['plan_name']) ?> <?= ui_badge(label('membership_status', $mm['status']), status_tone($mm['status'])) ?></h3>
        <p class="text-sm text-slate-600">Vigencia <?= e(local_date($mm['starts_on'])) ?> – <?= e($mm['ends_on'] ? local_date($mm['ends_on']) : 'sin vencimiento') ?>
          <?php if ($mm['access_limit'] !== null): ?> · Visitas <?= (int) $mm['accesses_used'] ?>/<?= (int) $mm['access_limit'] ?><?php endif ?>
          <?php if ($mm['session_limit'] !== null): ?> · Sesiones <?= (int) $mm['sessions_used'] ?>/<?= (int) $mm['session_limit'] ?><?php endif ?></p>
        <?php if ($mm['cancel_reason']): ?><p class="text-xs text-red-700">Cancelada: <?= e($mm['cancel_reason']) ?></p><?php endif ?>
      </div>
      <?php if ($live): ?>
      <div class="flex flex-wrap gap-2" x-data="{ act: '' }">
        <?php if (can('memberships.create') && $mm['status'] !== 'frozen'): ?><button type="button" class="btn btn-secondary btn-sm" @click="act = act === 'renew' ? '' : 'renew'">Renovar</button><?php endif ?>
        <?php if (can('memberships.update')): ?>
          <?php if ($mm['status'] === 'frozen'): ?><?= ui_post_button("/app/memberships/{$mm['id']}/unfreeze", 'Reactivar', '¿Reactivar? La vigencia se extiende por los días congelados.', 'btn btn-secondary btn-sm') ?>
          <?php elseif ($mm['status'] === 'active' && !empty($mm['snapshot']['freeze_policy']['allowed'])): ?><button type="button" class="btn btn-secondary btn-sm" @click="act = act === 'freeze' ? '' : 'freeze'">Congelar</button><?php endif ?>
          <button type="button" class="btn btn-secondary btn-sm" @click="act = act === 'plan' ? '' : 'plan'">Cambiar plan</button>
        <?php endif ?>
        <?php if (can('memberships.cancel')): ?><button type="button" class="btn btn-danger-soft btn-sm" @click="act = act === 'cancel' ? '' : 'cancel'">Cancelar</button><?php endif ?>
        <div class="w-full"></div>
        <form x-show="act === 'renew'" x-cloak method="post" action="<?= e(url("/app/memberships/{$mm['id']}/renew")) ?>" class="subpanel w-full space-y-3" data-loading>
          <?= csrf_field() ?>
          <p class="text-sm">Se agrega un periodo nuevo con el precio vigente del plan. Si aún está vigente, inicia al día siguiente del vencimiento.</p>
          <?php if ($canDiscount): ?><div class="grid gap-3 sm:grid-cols-2"><?= ui_field('discount', 'Descuento ($)', '', ['type' => 'number', 'step' => '0.01', 'min' => 0]) ?><?= ui_field('discount_reason', 'Motivo', '') ?></div><?php endif ?>
          <div class="flex gap-2"><?php if (can('payments.create')): ?><button class="btn btn-primary btn-sm" name="charge_now" value="1">Renovar y cobrar</button><?php endif ?><button class="btn btn-secondary btn-sm">Renovar</button></div>
        </form>
        <form x-show="act === 'freeze'" x-cloak method="post" action="<?= e(url("/app/memberships/{$mm['id']}/freeze")) ?>" class="subpanel grid w-full gap-3 sm:grid-cols-3" data-loading>
          <?= csrf_field() ?>
          <?= ui_field('days', 'Días' . (!empty($mm['snapshot']['freeze_policy']['max_days']) ? ' (máx. ' . (int) $mm['snapshot']['freeze_policy']['max_days'] . ')' : ''), '', ['type' => 'number', 'min' => 1, 'required' => true]) ?>
          <?= ui_field('reason', 'Motivo', '', ['required' => true, 'wrap' => 'sm:col-span-2']) ?>
          <div><button class="btn btn-primary btn-sm">Congelar</button></div>
        </form>
        <form x-show="act === 'plan'" x-cloak method="post" action="<?= e(url("/app/memberships/{$mm['id']}/change-plan")) ?>" class="subpanel grid w-full gap-3 sm:grid-cols-3" data-confirm="La membresía actual quedará como histórica y se venderá el nuevo plan desde hoy. ¿Continuar?">
          <?= csrf_field() ?>
          <?= ui_select('membership_plan_id', 'Nuevo plan', $planOptions, null, ['required' => true, 'wrap' => 'sm:col-span-3']) ?>
          <?php if ($canDiscount): ?><?= ui_field('discount', 'Descuento ($)', '', ['type' => 'number', 'step' => '0.01', 'min' => 0]) ?><?= ui_field('discount_reason', 'Motivo', '', ['wrap' => 'sm:col-span-2']) ?><?php endif ?>
          <div><button class="btn btn-primary btn-sm">Cambiar</button></div>
        </form>
        <form x-show="act === 'cancel'" x-cloak method="post" action="<?= e(url("/app/memberships/{$mm['id']}/cancel")) ?>" class="subpanel w-full space-y-3" data-confirm="¿Cancelar esta membresía? El socio perderá el acceso.">
          <?= csrf_field() ?>
          <?= ui_field('reason', 'Motivo', '', ['required' => true]) ?>
          <label class="flex items-center gap-2 text-sm"><input type="checkbox" name="cancel_charges" value="1" class="checkbox"> Cancelar también los cargos sin pagar de esta membresía</label>
          <button class="btn btn-danger btn-sm">Cancelar membresía</button>
        </form>
      </div>
      <?php endif ?>
    </div>
    <div class="table-wrap mt-4"><table class="table text-xs">
      <thead><tr><th>Movimiento</th><th>Vigencia</th><th>Precio</th><th>Cargo</th><th>Pago</th><th>Registrado</th></tr></thead>
      <tbody>
      <?php foreach ($mm['periods'] as $pr): ?>
        <tr><td><?= e(label('period_type', $pr['type'])) ?><?= $pr['notes'] ? '<p class="text-slate-500">' . e($pr['notes']) . '</p>' : '' ?></td>
          <td><?= e(local_date($pr['starts_on'])) ?> – <?= e($pr['ends_on'] ? local_date($pr['ends_on']) : '—') ?></td>
          <td><?= e(money($pr['price'])) ?></td><td class="font-mono"><?= e($pr['folio'] ?? '—') ?></td>
          <td><?= $pr['receivable_status'] ? ui_badge(label('receivable_status', $pr['receivable_status']), status_tone($pr['receivable_status'])) : '—' ?></td>
          <td><?= e(local_dt($pr['created_at'])) ?></td></tr>
      <?php endforeach ?>
      </tbody>
    </table></div>
  </section>
<?php endforeach ?>

<?php elseif ($tab === 'cuentas'): ?>
<div class="grid gap-6 lg:grid-cols-3">
  <section class="card lg:col-span-2 p-0">
    <div class="flex items-center justify-between px-5 py-4"><h2 class="card-title">Cuentas por cobrar</h2>
      <?php if (can('payments.create') && $balance['owed'] > 0): ?><a class="btn btn-primary btn-sm" href="<?= e(url('/app/payments/create?member_id=' . $member['id'])) ?>">Cobrar <?= e(money($balance['owed'])) ?></a><?php endif ?></div>
    <div class="table-wrap"><table class="table">
      <thead><tr><th>Folio</th><th>Concepto</th><th>Total</th><th>Pagado</th><th>Saldo</th><th>Estado</th><th></th></tr></thead>
      <tbody>
      <?php foreach ($receivables as $r): ?>
        <tr><td class="font-mono text-xs"><?= e($r['folio']) ?></td><td><?= e($r['description']) ?><?= (float) $r['discount'] > 0 ? '<p class="text-xs text-slate-500">Descuento ' . e(money($r['discount'])) . ': ' . e($r['discount_reason']) . '</p>' : '' ?></td>
          <td><?= e(money($r['total'])) ?></td><td><?= e(money($r['paid'])) ?></td><td class="font-medium"><?= e(money($r['balance'])) ?></td>
          <td><?= ui_badge(label('receivable_status', $r['status']), status_tone($r['status'])) ?></td>
          <td class="text-right"><?php if ($r['status'] === 'pending' && can('payments.cancel')): ?>
            <form method="post" action="<?= e(url("/app/receivables/{$r['id']}/cancel")) ?>" data-confirm="¿Cancelar este cargo? No se elimina; queda como cancelado." class="inline">
              <?= csrf_field() ?><input type="hidden" name="reason" value="Cancelado desde el expediente"><button class="btn btn-danger-soft btn-sm">Cancelar</button></form>
          <?php endif ?></td></tr>
      <?php endforeach ?>
      <?php if (!$receivables): ?><tr><td colspan="7" class="text-center text-slate-500">Sin cargos.</td></tr><?php endif ?>
      </tbody>
    </table></div>
  </section>
  <?php if (can('payments.create')): ?>
  <form method="post" action="<?= e(url("/app/members/{$member['id']}/charges")) ?>" class="card h-fit space-y-3" data-loading>
    <?= csrf_field() ?><h2 class="card-title">Agregar cargo</h2><p class="card-subtitle">Inscripción, reposición de credencial u otro concepto.</p>
    <?= ui_field('description', 'Concepto', '', ['required' => true]) ?>
    <?= ui_field('amount', 'Importe', '', ['type' => 'number', 'step' => '0.01', 'min' => '0.01', 'required' => true]) ?>
    <?php if ($canDiscount): ?><?= ui_field('discount', 'Descuento', '', ['type' => 'number', 'step' => '0.01', 'min' => 0]) ?><?= ui_field('discount_reason', 'Motivo del descuento', '') ?><?php endif ?>
    <button class="btn btn-secondary w-full">Agregar cargo</button>
  </form>
  <?php endif ?>
</div>
<?php if (can('payments.create')):
  $payLink = session()->getFlash('pay_link');
  if (!$payLink && ($tk = db()->value("SELECT token FROM payment_links WHERE organization_id = ? AND member_id = ? AND status = 'active' AND expires_at > UTC_TIMESTAMP() ORDER BY id DESC LIMIT 1", [tenant()->id(), $member['id']]))) {
      $payLink = App\Domain\Payments\OnlinePaymentService::url($tk);
  }
  $waPhone = App\Domain\Messaging\WhatsApp::normalize($member['whatsapp'] ?: $member['phone']); ?>
<section class="card mt-6">
  <div class="flex flex-wrap items-start justify-between gap-3">
    <div><h2 class="card-title">Liga de pago en línea</h2>
      <p class="card-subtitle">El socio elige su plan y paga con Mercado Pago; la membresía se renueva sola al confirmarse el pago. Vale <?= App\Domain\Payments\OnlinePaymentService::LINK_DAYS ?> días.</p></div>
    <?= ui_post_button("/app/members/{$member['id']}/pay-link", $payLink ? 'Generar de nuevo' : 'Generar liga de pago', '', 'btn btn-secondary btn-sm') ?>
  </div>
  <?php if ($payLink): ?>
    <div class="mt-3 flex flex-wrap gap-2">
      <label class="sr-only" for="pay-link">Liga de pago</label>
      <input id="pay-link" class="input min-w-0 flex-1 font-mono text-xs" readonly value="<?= e($payLink) ?>">
      <button type="button" class="btn btn-secondary" data-copy="#pay-link">Copiar</button>
      <?php if ($waPhone): ?><a class="btn btn-primary" target="_blank" rel="noopener" href="<?= e('https://wa.me/' . $waPhone . '?text=' . rawurlencode('Hola ' . $member['first_name'] . ', aquí está tu liga para renovar tu membresía en ' . tenant()->organization()['name'] . ': ' . $payLink)) ?>">Enviar por WhatsApp</a><?php endif ?>
    </div>
    <p class="help mt-2">«Enviar por WhatsApp» abre tu WhatsApp con el mensaje listo; los recordatorios automáticos la incluyen solos cuando WhatsApp Business está configurado.</p>
  <?php endif ?>
</section>
<?php endif ?>
<section class="card mt-6 p-0">
  <h2 class="card-title px-5 py-4">Pagos</h2>
  <div class="table-wrap"><table class="table">
    <thead><tr><th>Folio</th><th>Fecha</th><th>Método</th><th>Importe</th><th>Aplicado</th><th>Estado</th><th></th></tr></thead>
    <tbody>
    <?php foreach ($payments as $p): ?>
      <tr><td class="font-mono text-xs"><a class="link" href="<?= e(url("/app/payments/{$p['id']}")) ?>"><?= e($p['folio']) ?></a></td><td><?= e(local_dt($p['paid_at'])) ?></td>
        <td><?= e($p['method_name']) ?></td><td><?= e(money($p['amount'])) ?></td><td><?= e(money($p['applied_amount'])) ?></td>
        <td><?= ui_badge(label('payment_status', $p['status']), status_tone($p['status'])) ?></td>
        <td class="text-right"><a class="btn btn-secondary btn-sm" href="<?= e(url("/app/payments/{$p['id']}/receipt")) ?>" target="_blank" rel="noopener">Recibo</a></td></tr>
    <?php endforeach ?>
    <?php if (!$payments): ?><tr><td colspan="7" class="text-center text-slate-500">Sin pagos.</td></tr><?php endif ?>
    </tbody>
  </table></div>
</section>

<?php elseif ($tab === 'notas'): ?>
<?php if (can('members.update')): ?>
<form method="post" action="<?= e(url("/app/members/{$member['id']}/notes")) ?>" class="card mb-6 space-y-3" data-loading>
  <?= csrf_field() ?><?= ui_field('body', 'Nota interna', '', ['type' => 'textarea', 'rows' => 3, 'required' => true, 'help' => 'Solo la ve el personal.']) ?>
  <button class="btn btn-primary">Agregar nota</button>
</form>
<?php endif ?>
<?php foreach ($notes as $n): ?>
  <div class="card mb-3"><p class="text-xs text-slate-500"><?= e($n['user_name']) ?> · <?= e(local_dt($n['created_at'])) ?></p><p class="mt-1 whitespace-pre-line text-sm"><?= e($n['body']) ?></p></div>
<?php endforeach ?>
<?php if (!$notes): ?><?= ui_empty('Sin notas') ?><?php endif ?>

<?php elseif ($tab === 'documentos'): ?>
<?php if (can('members.update')): ?>
<form method="post" action="<?= e(url("/app/members/{$member['id']}/documents")) ?>" enctype="multipart/form-data" class="card mb-6 flex flex-wrap items-end gap-3" data-loading>
  <?= csrf_field() ?>
  <div class="flex-1"><label class="label" for="doc">Documento (PDF, JPG o PNG, máx. 5 MB)</label>
    <input id="doc" type="file" name="document" accept="application/pdf,image/jpeg,image/png" required class="block w-full text-sm file:mr-3 file:rounded-lg file:border-0 file:bg-brand-50 file:px-3 file:py-2 file:text-brand-800"></div>
  <button class="btn btn-primary">Subir</button>
</form>
<?php endif ?>
<ul class="card divide-y divide-slate-100 p-0">
  <?php foreach ($documents as $d): ?>
    <li class="flex items-center justify-between px-5 py-3 text-sm"><a class="link" href="<?= e(url("/app/members/{$member['id']}/documents/{$d['id']}")) ?>" target="_blank" rel="noopener"><?= e($d['original_name']) ?></a>
      <span class="text-slate-500"><?= number_format($d['size'] / 1024) ?> KB · <?= e(local_dt($d['created_at'])) ?></span></li>
  <?php endforeach ?>
  <?php if (!$documents): ?><li class="px-5 py-6 text-center text-sm text-slate-500">Sin documentos.</li><?php endif ?>
</ul>

<?php elseif ($tab === 'clases'): ?>
<?php $bkTones = ['booked' => 'blue', 'waitlist' => 'yellow', 'attended' => 'green', 'no_show' => 'red', 'late_cancel' => 'red', 'cancelled' => 'gray', 'session_cancelled' => 'gray']; ?>
<?php if ($member['booking_blocked_until'] && $member['booking_blocked_until'] >= today_local()): ?>
  <div class="alert alert-error mb-4 flex flex-wrap items-center justify-between gap-2"><span>Reservas desde el portal suspendidas hasta el <?= e(local_date($member['booking_blocked_until'])) ?> por inasistencias.</span>
    <?php if (can('classes.manage')): ?><?= ui_post_button("/app/classes/members/{$member['id']}/unblock", 'Quitar suspensión', '¿Permitir que vuelva a reservar desde hoy?', 'btn btn-secondary btn-sm') ?><?php endif ?></div>
<?php endif ?>
<section class="card p-0">
  <div class="table-wrap"><table class="table text-sm">
    <thead><tr><th>Clase</th><th>Fecha</th><th>Estado</th><th>Sesión del paquete</th></tr></thead>
    <tbody>
    <?php foreach ($classBookings as $b): ?>
      <tr><td><a class="font-medium hover:underline" href="<?= e(url("/app/classes/sessions/{$b['session_id']}")) ?>"><?= e($b['activity']) ?></a><p class="text-xs text-slate-500"><?= e($b['branch']) ?></p></td>
        <td class="whitespace-nowrap"><?= e(local_dt($b['starts_at'])) ?></td>
        <td><?= ui_badge(App\Domain\Classes\ClassService::STATUS[$b['status']], $bkTones[$b['status']]) ?></td>
        <td><?= $b['consumed'] ? e(['attended' => 'Consumida (asistió)', 'late_cancel' => 'Consumida (cancelación tardía)', 'no_show' => 'Consumida (no asistió)'][$b['consumed']]) : '—' ?></td></tr>
    <?php endforeach ?>
    <?php if (!$classBookings): ?><tr><td colspan="4" class="py-6 text-center text-slate-500">Sin reservaciones.</td></tr><?php endif ?>
    </tbody></table></div>
</section>

<?php elseif ($tab === 'acceso'): ?>
<?php $credLink = session()->getFlash('credential_link'); $credWa = session()->getFlash('credential_wa'); ?>
<div class="grid gap-6 lg:grid-cols-3">
  <section class="card">
    <h2 class="card-title">App del socio</h2>
    <?php if ($credLink): ?>
      <div class="alert alert-success mb-3 text-sm">Copia o envía este enlace ahora; por seguridad no se vuelve a mostrar.</div>
      <label class="label" for="cred-link">Enlace de la credencial</label>
      <input id="cred-link" class="input mb-3 font-mono text-xs" readonly value="<?= e($credLink) ?>">
      <?php if ($credWa): ?><a class="btn btn-primary mb-3 w-full justify-center" href="<?= e($credWa) ?>" target="_blank" rel="noopener">Enviar por WhatsApp</a><?php endif ?>
    <?php endif ?>
    <?php if ($credential): ?>
      <p class="text-sm text-slate-600">Activa desde el <?= e(local_dt($credential['created_at'])) ?>.<?= $credential['last_seen_at'] ? ' Último uso: ' . e(local_dt($credential['last_seen_at'])) . '.' : ' Aún no se ha abierto.' ?></p>
    <?php else: ?>
      <p class="text-sm text-slate-600">El socio no tiene portal. Al generarlo recibe un enlace personal que se instala como app en su celular: <?= App\Domain\Access\AccessService::qrEnabled(tenant()->organization()) ? 'QR de acceso, ' : '' ?>reservas de clases, pagos y recibos.</p>
    <?php endif ?>
    <?php if (can('members.update')): ?>
      <div class="mt-4 flex flex-wrap gap-2">
        <form method="post" action="<?= e(url("/app/members/{$member['id']}/credential")) ?>" <?= $credential ? 'data-confirm="Se generará un enlace nuevo y el anterior dejará de funcionar. ¿Continuar?"' : '' ?>><?= csrf_field() ?>
          <button class="btn btn-secondary btn-sm" type="submit"><?= icon('qr', 'h-4 w-4') ?> <?= $credential ? 'Generar enlace nuevo' : 'Generar enlace al portal' ?></button></form>
        <?php if ($credential): ?>
        <form method="post" action="<?= e(url("/app/members/{$member['id']}/credential/revoke")) ?>" data-confirm="El socio ya no podrá mostrar su QR. ¿Revocar la credencial?"><?= csrf_field() ?>
          <button class="btn btn-danger btn-sm" type="submit">Revocar</button></form>
        <?php endif ?>
      </div>
    <?php endif ?>
  </section>
  <section class="card">
    <h2 class="card-title">Teléfonos asociados</h2>
    <p class="mt-1 text-sm text-slate-600">Con un teléfono asociado, el socio solo escanea la pantalla de registro para entrar. Se asocia la primera vez que escribe su número.</p>
    <ul class="mt-3 divide-y divide-slate-100 text-sm">
      <?php foreach ($devices as $dv): ?>
        <li class="flex items-center justify-between gap-2 py-2"><span><?= e($dv['label'] ?: 'Teléfono') ?><span class="block text-xs text-slate-500">Desde <?= e(local_dt($dv['created_at'], 'd/m/Y')) ?> · último uso <?= e(local_dt($dv['last_used_at'])) ?></span></span>
          <?php if (can('members.update')): ?><?= ui_post_button("/app/members/{$member['id']}/devices/{$dv['id']}/revoke", 'Desvincular', '¿Desvincular este teléfono? El socio deberá escribir su número la próxima vez.', 'btn btn-danger-soft btn-sm') ?><?php endif ?></li>
      <?php endforeach ?>
      <?php if (!$devices): ?><li class="py-2 text-slate-500">Ninguno todavía.</li><?php endif ?>
    </ul>
  </section>
  <section class="card p-0 lg:col-span-3">
    <div class="flex items-center justify-between px-5 pt-5"><h2 class="card-title">Últimos accesos</h2>
      <?php if (can('access.view')): ?><a class="text-sm font-medium text-brand-700 hover:underline" href="<?= e(url('/app/attendance?result=all&member_id=' . $member['id'] . '&from=' . (new DateTimeImmutable(today_local()))->modify('-1 year')->format('Y-m-d'))) ?>">Ver todo</a><?php endif ?></div>
    <div class="table-wrap"><table class="table text-sm">
      <thead><tr><th>Fecha</th><th>Sucursal</th><th>Resultado</th><th>Detalle</th></tr></thead>
      <tbody>
      <?php foreach ($accessEvents as $ev): ?>
        <tr><td class="whitespace-nowrap"><?= e(local_dt($ev['created_at'])) ?></td><td><?= e($ev['branch_name']) ?></td>
          <td><?= ui_badge(label('access_result', $ev['result']), ['granted' => 'green', 'authorized' => 'blue', 'duplicate' => 'gray', 'review' => 'yellow', 'denied' => 'red'][$ev['result']]) ?></td>
          <td class="text-xs text-slate-600"><?= e(label('access_method', $ev['method'])) ?><?= $ev['reasons'] ? ' · ' . e($ev['reasons']) : '' ?></td></tr>
      <?php endforeach ?>
      <?php if (!$accessEvents): ?><tr><td colspan="4" class="py-6 text-center text-slate-500">Sin accesos registrados.</td></tr><?php endif ?>
      </tbody></table></div>
  </section>
</div>

<?php elseif ($tab === 'puntos' && can('loyalty.view')):
  $loy = app()->make(App\Domain\Loyalty\LoyaltyService::class);
  $orgId = tenant()->id();
  $pts = $loy->balance($orgId, (int) $member['id']);
  $lrules = $loy->rules($orgId);
  $referrer = $member['referred_by_member_id'] ? db()->one('SELECT member_number, first_name, last_name FROM members WHERE id = ?', [$member['referred_by_member_id']]) : null;
  $referred = db()->all('SELECT id, member_number, first_name, last_name FROM members WHERE organization_id = ? AND referred_by_member_id = ?', [$orgId, $member['id']]);
  $rst = ['issued' => ['Por entregar', 'blue'], 'used' => ['Entregada', 'green'], 'cancelled' => ['Cancelada', 'gray'], 'expired' => ['Vencida', 'gray']];
?>
<?php if (!$lrules['enabled']): ?><div class="alert alert-warning mb-4">El programa de puntos está desactivado<?= can('loyalty.view') ? ' (<a class="link" href="' . e(url('/app/loyalty')) . '">Fidelización</a>)' : '' ?>.</div><?php endif ?>
<div class="grid gap-6 lg:grid-cols-3">
  <div class="space-y-6">
    <section class="card"><p class="stat-label">Puntos disponibles</p><p class="text-4xl font-semibold"><?= number_format($pts) ?></p></section>
    <?php if (can('loyalty.create')): ?>
    <section class="card"><h2 class="card-title">Canjear recompensa</h2>
      <?php $avail = $loy->rewards($orgId, true); if (!$avail): ?><p class="mt-2 text-sm text-slate-500">No hay recompensas activas.</p><?php endif ?>
      <ul class="mt-2 space-y-2"><?php foreach ($avail as $rw): ?>
        <li class="flex items-center justify-between gap-2 text-sm"><span><?= e($rw['name']) ?> <span class="text-slate-500">· <?= number_format((int) $rw['points_cost']) ?> pts</span></span>
          <?= $pts >= (int) $rw['points_cost'] ? ui_post_button("/app/members/{$member['id']}/redeem", 'Canjear', '¿Canjear «' . $rw['name'] . '» por ' . (int) $rw['points_cost'] . ' puntos?', 'btn btn-primary btn-sm', ['reward_id' => $rw['id']]) : '<span class="text-xs text-slate-400">Faltan ' . number_format((int) $rw['points_cost'] - $pts) . '</span>' ?></li>
      <?php endforeach ?></ul>
    </section>
    <?php endif ?>
    <section class="card"><h2 class="card-title">Referidos</h2>
      <p class="mt-2 text-sm"><?= $referrer ? 'Lo recomendó #' . (int) $referrer['member_number'] . ' ' . e($referrer['first_name'] . ' ' . $referrer['last_name']) . '.' : 'Sin registro de quién lo recomendó.' ?></p>
      <?php if ($referred): ?><p class="mt-1 text-sm">Ha recomendado a: <?= e(implode(', ', array_map(fn ($x) => $x['first_name'] . ' ' . $x['last_name'], $referred))) ?>.</p><?php endif ?>
      <?php if (!$referrer && can('members.update')): ?>
      <form method="post" action="<?= e(url("/app/members/{$member['id']}/referral")) ?>" class="mt-3 flex items-end gap-2"><?= csrf_field() ?>
        <?= ui_field('referrer_number', 'Número del socio que lo recomendó', '', ['type' => 'number', 'min' => 1]) ?><button class="btn btn-secondary">Registrar</button></form>
      <?php endif ?>
    </section>
    <?php if (can('loyalty.authorize')): ?>
    <form method="post" action="<?= e(url("/app/members/{$member['id']}/points")) ?>" class="card space-y-3" data-loading><?= csrf_field() ?>
      <h2 class="card-title">Ajustar puntos</h2>
      <div class="grid grid-cols-2 gap-3"><?= ui_field('points', 'Puntos (+ o −)', '', ['type' => 'number', 'required' => true]) ?><?= ui_field('note', 'Motivo', '', ['required' => true, 'maxlength' => 255]) ?></div>
      <button class="btn btn-secondary w-full">Aplicar</button></form>
    <?php endif ?>
  </div>
  <div class="space-y-6 lg:col-span-2">
    <?php $mine = $loy->redemptions($orgId, (int) $member['id']); if ($mine): ?>
    <section class="card"><h2 class="card-title">Canjes</h2>
      <ul class="mt-2 divide-y divide-slate-100 text-sm"><?php foreach ($mine as $x): ?>
        <li class="flex flex-wrap items-center justify-between gap-2 py-2"><span><?= e($x['reward']) ?> · <span class="font-mono"><?= e($x['code']) ?></span>
          <span class="text-xs text-slate-500">· <?= e(local_dt($x['created_at'])) ?><?= $x['status'] === 'issued' ? ' · entregar antes del ' . e(local_date($x['expires_on'])) : '' ?></span></span>
          <span class="flex items-center gap-2"><?= ui_badge(...$rst[$x['status']]) ?>
          <?php if ($x['status'] === 'issued' && can('loyalty.create')): ?>
            <?= ui_post_button("/app/loyalty/redemptions/{$x['id']}", 'Entregar', '', 'btn btn-secondary btn-sm', ['action' => 'use']) ?>
            <?= ui_post_button("/app/loyalty/redemptions/{$x['id']}", 'Cancelar', '¿Cancelar el canje? Los puntos regresan al socio.', 'btn btn-danger-soft btn-sm', ['action' => 'cancel']) ?>
          <?php endif ?></span></li>
      <?php endforeach ?></ul></section>
    <?php endif ?>
    <section class="card p-0"><h2 class="card-title px-5 py-4">Movimientos de puntos</h2>
      <div class="table-wrap"><table class="table text-sm"><thead><tr><th>Fecha</th><th>Concepto</th><th class="text-right">Puntos</th></tr></thead><tbody>
        <?php foreach ($loy->history($orgId, (int) $member['id']) as $h): ?>
          <tr><td class="whitespace-nowrap"><?= e(local_dt($h['created_at'])) ?></td><td><?= e(App\Domain\Loyalty\LoyaltyService::TYPES[$h['type']] ?? $h['type']) ?><p class="text-xs text-slate-500"><?= e($h['note'] ?? '') ?><?= $h['user_name'] ? ' · ' . e($h['user_name']) : '' ?></p></td>
            <td class="text-right font-medium <?= (int) $h['points'] < 0 ? 'text-red-700' : 'text-emerald-700' ?>"><?= (int) $h['points'] > 0 ? '+' : '' ?><?= number_format((int) $h['points']) ?></td></tr>
        <?php endforeach ?>
      </tbody></table></div></section>
  </div>
</div>

<?php elseif ($tab === 'historial'): ?>
<ul class="card divide-y divide-slate-100 p-0 text-sm">
  <?php foreach ($history as $h): ?>
    <li class="flex justify-between gap-4 px-5 py-3"><span><span class="font-mono text-xs text-slate-500"><?= e($h['action']) ?></span> · <?= e($h['user_name'] ?? 'Sistema') ?>
      <?php if ($h['new_values']): ?><span class="block truncate text-xs text-slate-500" title="<?= e($h['new_values']) ?>"><?= e(mb_substr($h['new_values'], 0, 140)) ?></span><?php endif ?></span>
      <span class="whitespace-nowrap text-slate-500"><?= e(local_dt($h['created_at'])) ?></span></li>
  <?php endforeach ?>
  <?php if (!$history): ?><li class="px-5 py-6 text-center text-slate-500">Sin movimientos.</li><?php endif ?>
</ul>
<?php endif ?>
