<?php
App\Core\View::extend('layouts/app', ['title' => 'Revisar pre-registro', 'breadcrumbs' => [['Socios', '/app/members'], ['Pre-registros', '/app/signups'], [$s['first_name'] . ' ' . $s['last_name'], null]]]);
$howF = App\Domain\Members\SignupService::HOW_FOUND;
$pending = $s['status'] === 'pending';
?>
<div class="page-header"><div><h1 class="page-title"><?= e($s['first_name'] . ' ' . $s['last_name']) ?></h1>
  <p class="page-subtitle">Pre-registro recibido el <?= e(local_dt($s['created_at'])) ?> · <?= e($s['branch_name']) ?></p></div>
  <?= ui_badge(['pending' => 'Por revisar', 'approved' => 'Aprobado', 'rejected' => 'Rechazado'][$s['status']], ['pending' => 'yellow', 'approved' => 'green', 'rejected' => 'red'][$s['status']]) ?></div>

<?php if ($duplicates): ?>
  <div class="alert alert-warning mb-4 text-sm" role="alert"><p class="font-semibold">Puede que esta persona ya sea socia:</p>
    <ul class="mt-1 list-disc pl-5"><?php foreach ($duplicates as $d): ?><li><a class="link" href="<?= e(url("/app/members/{$d['id']}")) ?>">#<?= (int) $d['member_number'] ?> <?= e($d['first_name'] . ' ' . $d['last_name']) ?></a> · <?= e($d['phone'] ?? '') ?> <?= e($d['email'] ?? '') ?></li><?php endforeach ?></ul>
    <p class="mt-1">Si es la misma persona, rechaza la solicitud. Si es otra, marca «Es otra persona» antes de aprobar.</p></div>
<?php endif ?>

<div class="grid gap-6 lg:grid-cols-3">
  <form method="post" action="<?= e(url('/app/signups/' . $s['id'] . '/approve')) ?>" class="card space-y-4 lg:col-span-2" data-loading>
    <?= csrf_field() ?>
    <div><h2 class="card-title">Datos del socio</h2><p class="card-subtitle">Corrige lo que haga falta antes de aprobar.</p></div>
    <div class="grid gap-4 sm:grid-cols-2">
      <?= ui_field('first_name', 'Nombre(s)', $s['first_name'], ['required' => true]) ?>
      <?= ui_field('last_name', 'Apellidos', $s['last_name'], ['required' => true]) ?>
      <?= ui_field('phone', 'Teléfono', $s['phone'], ['type' => 'tel']) ?>
      <?= ui_field('whatsapp', 'WhatsApp', $s['whatsapp'], ['type' => 'tel']) ?>
      <?= ui_field('email', 'Correo', $s['email'], ['type' => 'email']) ?>
      <?= ui_field('birth_date', 'Fecha de nacimiento', $s['birth_date'], ['type' => 'date']) ?>
      <?= ui_field('address', 'Dirección', $s['address'], ['wrap' => 'sm:col-span-2']) ?>
      <?= ui_field('emergency_name', 'Contacto de emergencia', $s['emergency_name']) ?>
      <?= ui_field('emergency_phone', 'Teléfono de emergencia', $s['emergency_phone'], ['type' => 'tel']) ?>
      <?= ui_select('branch_id', 'Sucursal', array_column($branches, 'name', 'id'), $s['branch_id'], ['required' => true]) ?>
      <?= ui_field('notes', 'Observaciones', '', ['type' => 'textarea', 'rows' => 2, 'wrap' => 'sm:col-span-2',
          'help' => 'Se agregan solas: fecha del pre-registro, plan de interés, cómo nos conoció y lo que escribió sobre su salud.']) ?>
    </div>
    <?php if ($pending): ?>
      <?php if ($duplicates): ?><label class="flex items-center gap-2 text-sm"><input type="checkbox" name="allow_duplicate" value="1" class="checkbox"> Es otra persona: darla de alta de todas formas</label><?php endif ?>
      <button class="btn btn-primary"><?= icon('plus', 'h-4 w-4') ?> Aprobar y dar de alta</button>
    <?php endif ?>
  </form>

  <div class="space-y-6">
    <section class="card space-y-2 text-sm">
      <h2 class="card-title">Lo que nos dijo</h2>
      <p><span class="text-slate-500">Plan de interés:</span> <?= e($s['plan_name'] ?? 'Todavía no sabe') ?></p>
      <p><span class="text-slate-500">Nos conoció por:</span> <?= e($s['how_found'] ? ($howF[$s['how_found']] ?? $s['how_found']) : '—') ?></p>
      <p><span class="text-slate-500">Salud / lesiones:</span> <?= e($s['health_notes'] ?: 'Nada que reportar') ?></p>
      <p><span class="text-slate-500">Avisos por WhatsApp:</span> <?= (int) $s['whatsapp_opt_in'] ? 'Sí acepta' : 'No' ?></p>
      <p class="text-xs text-slate-500">Aceptó el aviso de privacidad el <?= e(local_dt($s['privacy_accepted_at'])) ?>.</p>
    </section>
    <?php if ($pending): ?>
    <form method="post" action="<?= e(url('/app/signups/' . $s['id'] . '/reject')) ?>" class="card space-y-3" data-loading data-confirm="¿Rechazar esta solicitud?">
      <?= csrf_field() ?><h2 class="card-title">Rechazar</h2>
      <?= ui_field('reason', 'Motivo', '', ['required' => true, 'placeholder' => 'Ej. ya es socio, registro de prueba…']) ?>
      <button class="btn btn-danger-soft w-full">Rechazar solicitud</button>
    </form>
    <?php elseif ($s['member_id']): ?>
      <a class="btn btn-secondary w-full" href="<?= e(url('/app/members/' . $s['member_id'])) ?>">Ver socio</a>
    <?php endif ?>
  </div>
</div>
