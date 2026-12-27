<?php
$editing = $plan !== null;
App\Core\View::extend('layouts/app', ['title' => $editing ? 'Editar plan' : 'Nuevo plan', 'breadcrumbs' => [['Planes de membresía', '/app/membership-plans'], [$editing ? $plan['name'] : 'Nuevo', null]]]);
$sr = $editing ? (json_decode((string) $plan['schedule_rules'], true) ?: []) : [];
$fp = $editing ? (json_decode((string) $plan['freeze_policy'], true) ?: []) : [];
$rp = $editing ? (json_decode((string) $plan['renewal_policy'], true) ?: []) : [];
$type = old('duration_type', $plan['duration_type'] ?? 'monthly');
?>
<div class="page-header"><h1 class="page-title"><?= $editing ? 'Editar ' . e($plan['name']) : 'Nuevo plan de membresía' ?></h1></div>
<?php if ($editing): ?><div class="alert alert-info mb-6">Los cambios aplican a ventas y renovaciones nuevas. Las membresías ya vendidas conservan su precio y condiciones.</div><?php endif ?>
<form method="post" action="<?= e(url($editing ? "/app/membership-plans/{$plan['id']}" : '/app/membership-plans')) ?>" class="space-y-6" data-loading x-data="{ type: '<?= e($type) ?>' }">
  <?= csrf_field() ?>
  <section class="card grid gap-4 sm:grid-cols-3">
    <?= ui_field('name', 'Nombre', $plan['name'] ?? '', ['required' => true, 'maxlength' => 120]) ?>
    <?= ui_field('price', 'Precio (MXN)', $plan['price'] ?? '', ['type' => 'number', 'step' => '0.01', 'min' => 0, 'required' => true]) ?>
    <?= ui_select('status', 'Estado', ['active' => 'Activo (se puede vender)', 'inactive' => 'Inactivo'], $plan['status'] ?? 'active', ['required' => true]) ?>
    <?= ui_field('description', 'Descripción', $plan['description'] ?? '', ['wrap' => 'sm:col-span-3', 'maxlength' => 500]) ?>
    <label class="flex items-start gap-2 text-sm sm:col-span-3"><input type="checkbox" name="online_sale" value="1" class="checkbox mt-0.5" <?= old('online_sale', $plan['online_sale'] ?? '') ? 'checked' : '' ?>>
      <span>Ofrecer en la liga de pago en línea<span class="help block">Aparece como opción cuando el socio abre su liga de pago (recordatorios de WhatsApp o liga enviada desde recepción).</span></span></label>
  </section>
  <section class="card grid gap-4 sm:grid-cols-4">
    <h2 class="card-title sm:col-span-4">Vigencia y uso</h2>
    <div><label class="label" for="f_duration_type">Tipo de vigencia <span class="text-red-600">*</span></label>
      <select id="f_duration_type" name="duration_type" class="input" x-model="type" required>
        <?php foreach (App\Domain\Memberships\MembershipService::TYPES as $k => $v): ?><option value="<?= $k ?>" <?= $type === $k ? 'selected' : '' ?>><?= e($v) ?></option><?php endforeach ?>
      </select></div>
    <?= ui_field('duration_days', 'Duración en días', $plan['duration_days'] ?? '', ['type' => 'number', 'min' => 1, 'help' => 'Para personalizada, y caducidad de paquetes (vacío = no caduca).']) ?>
    <?= ui_field('access_limit', 'Número de accesos', $plan['access_limit'] ?? '', ['type' => 'number', 'min' => 1, 'help' => 'Vacío = ilimitados.']) ?>
    <?= ui_field('session_limit', 'Número de sesiones/clases', $plan['session_limit'] ?? '', ['type' => 'number', 'min' => 1, 'help' => 'Para paquetes de clases: cada asistencia (o penalización) descuenta una.']) ?>
    <?php if ($activities): ?>
      <?= ui_checks('activity_ids', 'Clases que puede reservar (sin marcar ninguna = todas)', array_column($activities, 'name', 'id'), $planActivities, ['wrap' => 'sm:col-span-4']) ?>
    <?php else: ?>
      <p class="text-sm text-slate-500 sm:col-span-4">Cuando crees actividades en <a class="link" href="<?= e(url('/app/classes/setup')) ?>">Clases</a> podrás elegir aquí cuáles incluye el plan. Por ahora incluye todas.</p>
    <?php endif ?>
    <input type="hidden" name="included_classes" value="<?= e($plan['included_classes'] ?? '') ?>">
  </section>
  <section class="card space-y-4">
    <h2 class="card-title">Restricciones</h2>
    <?= ui_checks('days', 'Días permitidos (vacío = todos)', app()->config('labels.weekday'), old('days', $sr['days'] ?? [])) ?>
    <div class="grid gap-4 sm:grid-cols-4">
      <?= ui_field('from', 'Horario desde', $sr['from'] ?? '', ['type' => 'time']) ?>
      <?= ui_field('to', 'Horario hasta', $sr['to'] ?? '', ['type' => 'time']) ?>
    </div>
    <?= ui_checks('branch_ids', 'Sucursales permitidas (vacío = todas)', array_column($branches, 'name', 'id'), $plan['branch_ids'] ?? []) ?>
  </section>
  <section class="card grid gap-4 sm:grid-cols-4">
    <h2 class="card-title sm:col-span-4">Congelamiento y renovación</h2>
    <label class="flex items-center gap-2 text-sm sm:col-span-4"><input type="checkbox" name="freeze_allowed" value="1" class="checkbox" <?= old('freeze_allowed', !empty($fp['allowed']) ? '1' : '') ? 'checked' : '' ?>> Permite congelar la membresía</label>
    <?= ui_field('freeze_max_days', 'Máximo de días por congelamiento', $fp['max_days'] ?? '', ['type' => 'number', 'min' => 1]) ?>
    <?= ui_field('freeze_max_times', 'Máximo de congelamientos', $fp['max_times'] ?? '', ['type' => 'number', 'min' => 1]) ?>
    <?= ui_field('early_days', 'Renovación anticipada: hasta cuántos días antes', $rp['early_days'] ?? '', ['type' => 'number', 'min' => 0, 'help' => 'Vacío = sin límite.']) ?>
  </section>
  <div class="flex gap-3"><button class="btn btn-primary" type="submit">Guardar</button><a class="btn btn-secondary" href="<?= e(url('/app/membership-plans')) ?>">Cancelar</a></div>
</form>
