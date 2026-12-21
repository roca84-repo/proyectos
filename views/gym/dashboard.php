<?php
App\Core\View::extend('layouts/app', ['title' => 'Dashboard']);
$catalog = app()->config('saas.features');
?>
<div class="page-header">
  <div>
    <h1 class="page-title">Dashboard</h1>
    <p class="page-subtitle"><?= e(tenant()->organization()['name']) ?> · <?= e(local_date(today_local())) ?></p>
  </div>
</div>

<div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
  <div class="stat"><p class="stat-label">Plan</p><p class="stat-value"><?= e($sub['plan_name'] ?? '—') ?></p>
    <p class="stat-foot"><?= $sub ? ui_badge(label('sub_status', $sub['status']), status_tone($sub['status'])) . ' vence ' . e(local_date($sub['ends_on'])) : '' ?></p></div>
  <?php foreach (['max_members' => 'Socios activos del plan', 'max_branches' => 'Sucursales'] as $fk => $txt):
      $limit = (int) ($features[$fk] ?? 0); $used = $usage[$fk]; $pct = $limit > 0 ? min(100, (int) round($used / $limit * 100)) : 0; ?>
    <div class="stat"><p class="stat-label"><?= e($txt) ?></p>
      <p class="stat-value"><?= $used ?> <span class="text-base font-normal text-slate-400">/ <?= e(feature_value((string) $limit, 'limit')) ?></span></p>
      <?php if ($limit > 0): ?><div class="progress mt-3"><div class="progress-bar <?= $pct >= 90 ? 'bg-red-500' : 'bg-brand-600' ?>" style="width: <?= $pct ?>%"></div></div><?php endif ?>
    </div>
  <?php endforeach ?>
  <div class="stat"><p class="stat-label">Seguridad</p>
    <p class="stat-value"><?= $withoutMfa ?> <span class="text-base font-normal text-slate-400">sin verificación en dos pasos</span></p>
    <p class="stat-foot"><?= $locked ? ui_badge("$locked cuenta(s) bloqueada(s)", 'red') : ui_badge('Sin bloqueos', 'green') ?></p></div>
</div>

<?php if (can('payments.view') || can('members.view')): $k = $kpi; ?>
<div class="mt-6 flex items-center justify-between">
  <h2 class="text-lg font-semibold">Operación <?= $allBranches ? '· todas las sucursales' : '· sucursal activa' ?></h2>
  <?php if (tenant()->hasAllBranches()): ?><a class="link text-sm" href="<?= e(url($allBranches ? '/app' : '/app?all=1')) ?>"><?= $allBranches ? 'Ver sucursal activa' : 'Ver todas las sucursales' ?></a><?php endif ?>
</div>
<div class="mt-3 grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
  <a href="<?= e(url('/app/members?status=active')) ?>" class="stat"><p class="stat-label">Socios activos</p><p class="stat-value"><?= number_format($k['active']) ?></p><p class="stat-foot"><?= (int) $k['new_month'] ?> nuevos este mes</p></a>
  <a href="<?= e(url('/app/members?expiring=1')) ?>" class="stat"><p class="stat-label">Por vencer (7 días)</p><p class="stat-value"><?= number_format($k['expiring']) ?></p><p class="stat-foot"><?= (int) $k['expired'] ?> vencidos</p></a>
  <?php if (can('payments.view')): ?>
  <a href="<?= e(url('/app/payments')) ?>" class="stat"><p class="stat-label">Ingresos de hoy</p><p class="stat-value"><?= e(money($k['income_today'])) ?></p><p class="stat-foot"><?= (int) $k['payments_today'] ?> pagos · mes <?= e(money($k['income_month'])) ?></p></a>
  <a href="<?= e(url('/app/receivables')) ?>" class="stat"><p class="stat-label">Cartera vencida</p><p class="stat-value <?= $k['overdue'] > 0 ? 'text-red-600' : '' ?>"><?= e(money($k['overdue'])) ?></p><p class="stat-foot">Saldos con fecha vencida</p></a>
  <?php endif ?>
</div>
<?php if ($att): ?>
<div class="mt-4 grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
  <a href="<?= e(url('/app/attendance')) ?>" class="stat"><p class="stat-label">Asistencias de hoy</p><p class="stat-value"><?= number_format($att['today']) ?></p><p class="stat-foot"><?= (int) $att['today_members'] ?> socios distintos</p></a>
  <a href="<?= e(url('/app/attendance?result=rejected')) ?>" class="stat"><p class="stat-label">Accesos rechazados hoy</p><p class="stat-value <?= $att['today_rejected'] ? 'text-amber-600' : '' ?>"><?= number_format($att['today_rejected']) ?></p><p class="stat-foot">Incluye los que requieren revisión</p></a>
  <a href="<?= e(url('/app/reports/view?r=inactivity&from=' . (new DateTimeImmutable(today_local()))->modify('-14 days')->format('Y-m-d') . '&to=' . today_local())) ?>" class="stat"><p class="stat-label">Sin asistir 14 días</p><p class="stat-value"><?= number_format($att['inactive_14']) ?></p><p class="stat-foot">Socios vigentes en riesgo de abandono</p></a>
  <?php if ($cls !== null): ?>
  <a href="<?= e(url('/app/classes')) ?>" class="stat"><p class="stat-label">Clases de hoy</p><p class="stat-value"><?= (int) $cls['sessions'] ?></p><p class="stat-foot"><?= (int) $cls['booked'] ?> de <?= (int) $cls['seats'] ?> lugares reservados<?= $cls['seats'] ? ' (' . round($cls['booked'] / $cls['seats'] * 100) . '%)' : '' ?></p></a>
  <?php else: ?>
  <a href="<?= e(url('/app/reception')) ?>" class="stat"><p class="stat-label">Recepción</p><p class="stat-value text-base"><?= icon('qr', 'inline h-6 w-6') ?> Abrir lector</p><p class="stat-foot">Escanear QR o buscar socio</p></a>
  <?php endif ?>
</div>
<?php endif ?>
<?php if ($shop): ?>
<div class="mt-4 grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
  <?php if (can('pos.view')): ?><a href="<?= e(url('/app/pos/sales')) ?>" class="stat"><p class="stat-label">Ventas de mostrador hoy</p><p class="stat-value"><?= e(money($shop['amount'])) ?></p><p class="stat-foot"><?= $shop['sales'] ?> venta(s)</p></a><?php endif ?>
  <?php if (can('inventory.view')): ?><a href="<?= e(url('/app/products?low=1')) ?>" class="stat"><p class="stat-label">Productos bajo su mínimo</p><p class="stat-value <?= $shop['low'] ? 'text-amber-600' : '' ?>"><?= $shop['low'] ?></p><p class="stat-foot"><?= $shop['low'] ? 'Conviene resurtir' : 'Existencias en orden' ?></p></a><?php endif ?>
</div>
<?php endif ?>
<div class="mt-6 grid gap-6 lg:grid-cols-3">
  <?php if ($att): ?>
  <section class="card lg:col-span-3"><h2 class="card-title">Asistencias de los últimos 14 días</h2>
    <div class="mt-4 h-52"><canvas data-chart="bar" data-source="chart-attendance" aria-label="Gráfica de asistencias por día"></canvas></div>
    <script type="application/json" id="chart-attendance"><?= json_encode(['labels' => array_column($att['by_day'], 'label'),
        'datasets' => [['label' => 'Entradas', 'data' => array_column($att['by_day'], 'value'), 'color' => '#16a34a']]], JSON_HEX_TAG) ?></script>
  </section>
  <?php endif ?>
  <?php if (can('payments.view')): ?>
  <section class="card lg:col-span-2"><h2 class="card-title">Ingresos cobrados por mes</h2>
    <div class="mt-4 h-60"><canvas data-chart="bar" data-source="chart-income" aria-label="Gráfica de ingresos por mes"></canvas></div>
    <script type="application/json" id="chart-income"><?= json_encode(['labels' => array_column($k['income_by_month'], 'label'),
        'datasets' => [['label' => 'Ingresos netos', 'data' => array_column($k['income_by_month'], 'value'), 'color' => '#1f57d0']]], JSON_HEX_TAG) ?></script>
  </section>
  <section class="card"><h2 class="card-title">Métodos de pago (mes)</h2>
    <?php if ($k['by_method']): ?><div class="mt-4 h-60"><canvas data-chart="doughnut" data-source="chart-methods" aria-label="Gráfica de métodos de pago"></canvas></div>
    <script type="application/json" id="chart-methods"><?= json_encode(['labels' => array_column($k['by_method'], 'name'), 'datasets' => [['label' => 'Importe', 'data' => array_map('floatval', array_column($k['by_method'], 'total'))]]], JSON_HEX_TAG) ?></script>
    <?php else: ?><p class="mt-3 text-sm text-slate-500">Sin pagos este mes.</p><?php endif ?>
  </section>
  <?php endif ?>
  <section class="card"><h2 class="card-title">Membresías vigentes por plan</h2>
    <?php if ($k['by_plan']): ?><ul class="mt-3 space-y-2 text-sm"><?php $max = max(array_column($k['by_plan'], 'total')); foreach ($k['by_plan'] as $p): ?>
      <li><div class="flex justify-between"><span><?= e($p['name']) ?></span><span class="font-medium"><?= (int) $p['total'] ?></span></div>
        <div class="progress mt-1"><div class="progress-bar bg-brand-600" style="width: <?= (int) round($p['total'] / max(1, $max) * 100) ?>%"></div></div></li>
    <?php endforeach ?></ul><?php else: ?><p class="mt-3 text-sm text-slate-500">Aún no hay membresías vendidas.</p><?php endif ?>
  </section>
  <section class="card"><h2 class="card-title">Sucursales</h2>
    <ul class="mt-3 divide-y divide-slate-100"><?php foreach ($branches as $b): ?><li class="flex items-center justify-between py-2 text-sm"><span><?= e($b['name']) ?></span><?= ui_badge(label('branch_status', $b['status']), status_tone($b['status'])) ?></li><?php endforeach ?></ul>
  </section>
  <section class="card"><h2 class="card-title">Próximos módulos</h2>
    <ul class="mt-3 space-y-2 text-sm">
      <li class="roadmap"><span>Clases, reservaciones y portal del socio</span><?= ui_badge('Fase 4', 'gray') ?></li>
      <li class="roadmap"><span>Punto de venta, inventario y WhatsApp</span><?= ui_badge('Fase 5', 'gray') ?></li>
    </ul>
  </section>
</div>
<?php endif ?>

<?php if ($recent): ?>
<section class="card mt-6">
  <div class="flex items-center justify-between"><h2 class="card-title">Actividad reciente</h2><a href="<?= e(url('/app/audit')) ?>" class="link text-sm">Ver bitácora</a></div>
  <ul class="mt-3 divide-y divide-slate-100 text-sm">
    <?php foreach ($recent as $a): ?>
      <li class="flex justify-between gap-4 py-2"><span><span class="font-mono text-xs text-slate-500"><?= e($a['action']) ?></span> · <?= e($a['user_name'] ?? 'Sistema') ?></span><span class="text-slate-500"><?= e(local_dt($a['created_at'])) ?></span></li>
    <?php endforeach ?>
  </ul>
</section>
<?php endif ?>
