<?php
App\Core\View::extend('layouts/app', ['title' => 'Asistencias', 'breadcrumbs' => [['Asistencias', null]]]);
$pages = max(1, (int) ceil($total / $per));
$q = array_filter(['from' => $filters['from'], 'to' => $filters['to'], 'branch_id' => $filters['branch_id'], 'result' => $filters['result'], 'q' => $filters['q'], 'member_id' => $filters['member_id']]);
$qs = fn (int $p) => url('/app/attendance?' . http_build_query($q + ['page' => $p]));
$tones = ['granted' => 'green', 'authorized' => 'blue', 'duplicate' => 'gray', 'review' => 'yellow', 'denied' => 'red'];
?>
<div class="page-header">
  <div><h1 class="page-title">Asistencias</h1><p class="page-subtitle"><?= e(local_date($filters['from'])) ?> – <?= e(local_date($filters['to'])) ?> · <?= number_format($total) ?> registro(s)</p></div>
  <div class="flex gap-2">
    <?php if (can('access.view')): ?><a class="btn btn-primary" href="<?= e(url('/app/reception')) ?>"><?= icon('qr', 'h-4 w-4') ?> Recepción</a><?php endif ?>
    <?php if (can('reports.export')): ?><a class="btn btn-secondary" href="<?= e(url('/app/attendance/export?' . http_build_query($q))) ?>"><?= icon('download', 'h-4 w-4') ?> Excel</a><?php endif ?>
  </div>
</div>
<form method="get" class="card mb-4 flex flex-wrap items-end gap-3">
  <?= ui_field('from', 'Desde', $filters['from'], ['type' => 'date']) ?><?= ui_field('to', 'Hasta', $filters['to'], ['type' => 'date']) ?>
  <?php if (count($branches) > 1): ?><?= ui_select('branch_id', 'Sucursal', ['' => 'Todas'] + array_column($branches, 'name', 'id'), $filters['branch_id']) ?><?php endif ?>
  <?= ui_select('result', 'Mostrar', ['entries' => 'Entradas', 'rejected' => 'Rechazos y revisiones', 'all' => 'Todos los intentos'], $filters['result']) ?>
  <?= ui_field('q', 'Socio', $filters['q'], ['placeholder' => 'Nombre o número']) ?>
  <?php if ($filters['member_id']): ?><input type="hidden" name="member_id" value="<?= (int) $filters['member_id'] ?>"><?php endif ?>
  <button class="btn btn-secondary">Filtrar</button>
</form>
<?php if (!$rows): ?><?= ui_empty('Sin registros en el periodo', 'Las entradas aparecen aquí cuando recepción escanea el QR del socio o registra su acceso.') ?><?php else: ?>
<div class="table-wrap card p-0"><table class="table text-sm">
  <thead><tr><th>Fecha y hora</th><th>Socio</th><th>Sucursal</th><th>Resultado</th><th>Medio</th><th>Registró</th></tr></thead>
  <tbody>
  <?php foreach ($rows as $ev): ?>
    <tr><td class="whitespace-nowrap"><?= e(local_dt($ev['created_at'])) ?></td>
      <td><?php if ($ev['member_id']): ?><a class="font-medium hover:underline" href="<?= e(url("/app/members/{$ev['member_id']}?tab=acceso")) ?>">#<?= (int) $ev['member_number'] ?> <?= e($ev['first_name'] . ' ' . $ev['last_name']) ?></a><?php else: ?><span class="text-slate-500">Código no reconocido</span><?php endif ?>
        <?php if ($ev['reasons']): ?><p class="text-xs text-slate-500"><?= e($ev['reasons']) ?></p><?php endif ?></td>
      <td><?= e($ev['branch_name']) ?></td>
      <td><?= ui_badge(label('access_result', $ev['result']), $tones[$ev['result']]) ?></td>
      <td><?= e(label('access_method', $ev['method'])) ?></td>
      <td><?= e($ev['user_name'] ?? $ev['device'] ?? '—') ?></td></tr>
  <?php endforeach ?>
  </tbody></table></div>
<?php if ($pages > 1): ?>
  <nav class="mt-4 flex items-center justify-between text-sm" aria-label="Paginación"><span class="text-slate-500">Página <?= $page ?> de <?= $pages ?></span>
    <span class="flex gap-2"><?php if ($page > 1): ?><a class="btn btn-secondary btn-sm" href="<?= e($qs($page - 1)) ?>">Anterior</a><?php endif ?>
      <?php if ($page < $pages): ?><a class="btn btn-secondary btn-sm" href="<?= e($qs($page + 1)) ?>">Siguiente</a><?php endif ?></span></nav>
<?php endif ?>
<?php endif ?>
