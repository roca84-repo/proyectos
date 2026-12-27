<?php
App\Core\View::extend('layouts/app', ['title' => 'Recuperación de socios', 'breadcrumbs' => [['Recuperación', null]]]);
use App\Domain\Recovery\RecoveryService as R;
$riskTone = ['high' => 'red', 'medium' => 'yellow', 'low' => 'gray'];
$tabs = ['candidates' => 'Por contactar', 'tasks' => 'Seguimiento', 'report' => 'Efectividad'];
?>
<div class="page-header"><div><h1 class="page-title">Recuperación de socios</h1>
  <p class="page-subtitle">Cruza asistencias, pagos y vigencias para detectar a quién llamar antes de perderlo.</p></div></div>
<nav class="mb-4 flex gap-1 border-b border-slate-200" aria-label="Secciones">
  <?php foreach ($tabs as $k => $t): ?><a href="<?= e(url('/app/recovery?v=' . $k)) ?>" class="border-b-2 px-4 py-2 text-sm font-medium <?= $view === $k ? 'border-brand-600 text-brand-700' : 'border-transparent text-slate-500 hover:text-slate-800' ?>"><?= $t ?></a><?php endforeach ?>
</nav>

<?php if ($view === 'candidates'): ?>
  <form method="get" class="card mb-4 flex flex-wrap items-end gap-3"><input type="hidden" name="v" value="candidates">
    <?= ui_select('risk', 'Riesgo', R::RISK, $f['risk'], ['placeholder' => 'Todos']) ?>
    <?= ui_select('reason', 'Motivo', R::REASONS, $f['reason'], ['placeholder' => 'Todos']) ?>
    <button class="btn btn-secondary">Filtrar</button>
    <?php if (can('recovery.export') && $rows): ?><a class="btn btn-secondary" href="<?= e(url('/app/recovery?' . http_build_query(array_filter(['v' => 'candidates', 'risk' => $f['risk'], 'reason' => $f['reason'], 'export' => 1])))) ?>"><?= icon('download', 'h-4 w-4') ?> Excel</a><?php endif ?>
  </form>
  <?php if (!$rows): ?><?= ui_empty('Nadie en riesgo con estos filtros', 'Los socios aparecen aquí cuando dejan de venir, su membresía vence o tienen saldo vencido.') ?><?php else: ?>
  <form method="post" action="<?= e(url('/app/recovery/tasks')) ?>" x-data="{ all: false }" data-loading>
    <?= csrf_field() ?>
    <div class="table-wrap card p-0"><table class="table text-sm">
      <thead><tr><th class="w-8"><input type="checkbox" class="checkbox" x-model="all" aria-label="Seleccionar todos" @change="$root.querySelectorAll('input[name=\'member_ids[]\']:not(:disabled)').forEach(i => i.checked = all)"></th>
        <th>Socio</th><th>Riesgo</th><th>Motivo</th><th>Vigencia</th><th class="text-right">Sin venir</th><th class="text-right">Visitas 30 d</th></tr></thead>
      <tbody>
      <?php foreach ($rows as $x): ?>
        <tr><td><input type="checkbox" class="checkbox" name="member_ids[]" value="<?= (int) $x['id'] ?>" <?= $x['open_task'] ? 'disabled title="Ya tiene una tarea abierta"' : '' ?> aria-label="Seleccionar <?= e($x['first_name']) ?>"></td>
          <td><a class="link" href="<?= e(url("/app/members/{$x['id']}")) ?>">#<?= (int) $x['member_number'] ?> <?= e($x['first_name'] . ' ' . $x['last_name']) ?></a>
            <p class="text-xs text-slate-500"><?= e($x['whatsapp'] ?: $x['phone'] ?: 'Sin teléfono') ?><?= $x['open_task'] ? ' · en seguimiento' : '' ?></p></td>
          <td><?= ui_badge(R::RISK[$x['risk']], $riskTone[$x['risk']]) ?></td><td><?= e(R::REASONS[$x['reason']]) ?><?= (float) $x['overdue'] > 0 ? '<p class="text-xs text-red-700">Debe ' . e(money($x['overdue'])) . '</p>' : '' ?></td>
          <td><?= $x['days_to_end'] < 0 ? 'Venció hace ' . -$x['days_to_end'] . ' d' : 'Vence en ' . $x['days_to_end'] . ' d' ?><p class="text-xs text-slate-500"><?= e(local_date($x['ends_on'])) ?></p></td>
          <td class="text-right"><?= $x['days_absent'] === null ? 'Nunca vino' : $x['days_absent'] . ' d' ?></td><td class="text-right"><?= (int) $x['visits30'] ?></td></tr>
      <?php endforeach ?>
      </tbody>
    </table></div>
    <?php if (can('recovery.create')): ?>
    <div class="card mt-4 flex flex-wrap items-end gap-3">
      <?= ui_select('assigned_to', 'Responsable', array_column($users, 'name', 'id'), auth()->id()) ?>
      <?= ui_field('due_days', 'Contactar en (días)', 2, ['type' => 'number', 'min' => 0, 'max' => 30]) ?>
      <button class="btn btn-primary">Crear tareas de seguimiento</button>
    </div>
    <?php endif ?>
  </form>
  <?php endif ?>

<?php elseif ($view === 'tasks'): ?>
  <div class="mb-4 flex flex-wrap gap-2 text-sm">
    <?php foreach (['open' => 'Abiertas', 'done' => 'Cerradas', 'discarded' => 'Descartadas'] as $k => $t): ?>
      <a class="btn btn-sm <?= $status === $k ? 'btn-primary' : 'btn-secondary' ?>" href="<?= e(url('/app/recovery?v=tasks&status=' . $k . ($mine ? '&mine=1' : ''))) ?>"><?= $t ?></a><?php endforeach ?>
    <a class="btn btn-sm <?= $mine ? 'btn-primary' : 'btn-secondary' ?>" href="<?= e(url('/app/recovery?v=tasks&status=' . $status . ($mine ? '' : '&mine=1'))) ?>">Solo mías</a>
  </div>
  <?php if (!$rows): ?><?= ui_empty('Sin tareas', 'Crea tareas desde «Por contactar».') ?><?php endif ?>
  <div class="space-y-3">
  <?php foreach ($rows as $t): $overdue = $t['status'] === 'open' && ($t['next_action_on'] ?: $t['due_on']) < today_local(); ?>
    <div class="card" x-data="{ open: false }">
      <div class="flex flex-wrap items-start justify-between gap-3">
        <div><a class="link font-medium" href="<?= e(url("/app/members/{$t['member_id']}")) ?>">#<?= (int) $t['member_number'] ?> <?= e($t['first_name'] . ' ' . $t['last_name']) ?></a>
          <?= ui_badge(R::RISK[$t['risk']], $riskTone[$t['risk']]) ?>
          <p class="text-sm text-slate-600"><?= e(R::REASONS[$t['reason']] ?? $t['reason']) ?> · <?= e($t['assigned_name'] ?? 'Sin responsable') ?> ·
            <span class="<?= $overdue ? 'font-medium text-red-700' : '' ?>"><?= $t['next_action_on'] ? 'Próxima acción ' . e(local_date($t['next_action_on'])) : 'Contactar antes del ' . e(local_date($t['due_on'])) ?></span></p>
          <?php if ($t['contacts']): ?><p class="text-xs text-slate-500"><?= (int) $t['contacts'] ?> contacto(s) · último: <?= e(R::RESULTS[$t['last_result']] ?? '') ?><?= $t['next_action'] ? ' · ' . e($t['next_action']) : '' ?></p><?php endif ?>
          <?php if ($t['status'] !== 'open'): ?><p class="text-xs text-slate-500">Cerrada: <?= e(R::RESULTS[$t['outcome']] ?? $t['outcome']) ?></p><?php endif ?>
        </div>
        <?php if ($t['status'] === 'open' && can('recovery.update')): ?>
        <div class="flex flex-wrap gap-2">
          <?php if ($waEnabled && $t['whatsapp_opt_in']): ?><?= ui_post_button("/app/recovery/tasks/{$t['id']}/whatsapp", 'WhatsApp con liga de pago', '¿Enviar el mensaje de recuperación por WhatsApp?', 'btn btn-secondary btn-sm') ?><?php endif ?>
          <button type="button" class="btn btn-primary btn-sm" @click="open = !open">Registrar contacto</button>
          <?= ui_post_button("/app/recovery/tasks/{$t['id']}/close", 'Descartar', '¿Descartar esta tarea?', 'btn btn-danger-soft btn-sm', ['status' => 'discarded', 'outcome' => 'descartada']) ?>
        </div>
        <?php endif ?>
      </div>
      <?php if ($t['status'] === 'open' && can('recovery.update')): ?>
      <form method="post" action="<?= e(url("/app/recovery/tasks/{$t['id']}/contact")) ?>" class="mt-4 grid gap-3 border-t border-slate-100 pt-4 sm:grid-cols-4" x-show="open" x-cloak data-loading>
        <?= csrf_field() ?>
        <?= ui_select('channel', 'Medio', R::CHANNELS, 'llamada', ['required' => true]) ?>
        <?= ui_select('result', 'Resultado', R::RESULTS, 'contactado', ['required' => true]) ?>
        <?= ui_field('next_action', 'Próxima acción', '', ['maxlength' => 255, 'placeholder' => 'Volver a llamar, ofrecer promoción…']) ?>
        <?= ui_field('next_action_on', 'Fecha', '', ['type' => 'date']) ?>
        <?= ui_field('notes', 'Notas', '', ['maxlength' => 500, 'wrap' => 'sm:col-span-3']) ?>
        <button class="btn btn-primary self-end">Guardar contacto</button>
      </form>
      <?php endif ?>
    </div>
  <?php endforeach ?>
  </div>

<?php else: ?>
  <form method="get" class="card mb-4 flex flex-wrap items-end gap-3"><input type="hidden" name="v" value="report">
    <?= ui_field('from', 'Desde', $from, ['type' => 'date']) ?><?= ui_field('to', 'Hasta', $to, ['type' => 'date']) ?><button class="btn btn-secondary">Ver</button></form>
  <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
    <div class="stat"><p class="stat-label">Tareas creadas</p><p class="stat-value"><?= $rep['tasks'] ?></p></div>
    <div class="stat"><p class="stat-label">Contactadas</p><p class="stat-value"><?= $rep['contacted'] ?></p><p class="stat-foot"><?= $rep['tasks'] ? round($rep['contacted'] / $rep['tasks'] * 100) : 0 ?>% de las tareas</p></div>
    <div class="stat"><p class="stat-label">Recuperados</p><p class="stat-value text-emerald-700"><?= $rep['recovered'] ?></p><p class="stat-foot"><?= $rep['rate'] ?>% pagó después del seguimiento</p></div>
    <div class="stat"><p class="stat-label">Ingreso recuperado</p><p class="stat-value"><?= e(money($rep['amount'])) ?></p><p class="stat-foot">Pagos en los 30 días siguientes</p></div>
  </div>
  <div class="mt-6 grid gap-6 lg:grid-cols-2">
    <section class="card"><h2 class="card-title">Por responsable</h2>
      <?php if (!$rep['by_user']): ?><p class="mt-2 text-sm text-slate-500">Sin datos en el periodo.</p><?php else: ?>
      <div class="table-wrap -mx-5 mt-2"><table class="table text-sm"><thead><tr><th>Responsable</th><th class="text-right">Tareas</th><th class="text-right">Contactos</th><th class="text-right">Recuperados</th></tr></thead>
        <tbody><?php foreach ($rep['by_user'] as $u): ?><tr><td><?= e($u['name'] ?? 'Sin responsable') ?></td><td class="text-right"><?= (int) $u['tasks'] ?></td><td class="text-right"><?= (int) $u['contacts'] ?></td><td class="text-right font-medium"><?= (int) $u['recovered'] ?></td></tr><?php endforeach ?></tbody></table></div>
      <?php endif ?></section>
    <section class="card"><h2 class="card-title">Por medio de contacto</h2>
      <?php if (!$rep['by_channel']): ?><p class="mt-2 text-sm text-slate-500">Sin contactos en el periodo.</p><?php else: ?>
      <ul class="mt-2 divide-y divide-slate-100 text-sm"><?php foreach ($rep['by_channel'] as $c): ?><li class="flex justify-between py-1.5"><span><?= e(R::CHANNELS[$c['channel']] ?? $c['channel']) ?></span><span class="font-medium"><?= (int) $c['n'] ?></span></li><?php endforeach ?></ul>
      <?php endif ?></section>
  </div>
<?php endif ?>
