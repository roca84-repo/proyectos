<?php App\Core\View::extend('layouts/app', ['title' => 'Dashboard SaaS']); ?>
<div class="page-header"><div><h1 class="page-title">Dashboard SaaS</h1><p class="page-subtitle">Datos en vivo de la plataforma.</p></div>
  <a href="<?= e(url('/saas/organizations/create')) ?>" class="btn btn-primary"><?= icon('plus', 'h-4 w-4') ?> Registrar empresa</a></div>

<div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
  <a href="<?= e(url('/saas/organizations')) ?>" class="stat hover:ring-brand-300"><p class="stat-label">Empresas registradas</p><p class="stat-value"><?= $m['total'] ?></p>
    <p class="stat-foot"><?= ui_badge($m['active'] . ' activas', 'green') ?> <?= ui_badge($m['suspended'] . ' suspendidas', 'yellow') ?></p></a>
  <div class="stat"><p class="stat-label">Ingreso recurrente mensual (MRR)</p><p class="stat-value"><?= e(money($m['mrr'])) ?></p><p class="stat-foot">Anual (ARR): <?= e(money($m['arr'])) ?></p></div>
  <a href="<?= e(url('/saas/subscriptions?status=past_due')) ?>" class="stat"><p class="stat-label">Suscripciones vencidas</p><p class="stat-value <?= $m['overdue'] ? 'text-red-600' : '' ?>"><?= $m['overdue'] ?></p><p class="stat-foot"><?= $m['trial'] ?> en periodo de prueba</p></a>
  <a href="<?= e(url('/saas/tickets')) ?>" class="stat"><p class="stat-label">Tickets abiertos</p><p class="stat-value"><?= $m['open_tickets'] ?></p><p class="stat-foot"><?= $m['cancelled'] ?> empresa(s) dada(s) de baja</p></a>
</div>

<div class="mt-6 grid gap-6 lg:grid-cols-3">
  <section class="card lg:col-span-2">
    <h2 class="card-title">Altas y bajas de clientes (6 meses)</h2>
    <div class="mt-4 h-64"><canvas data-chart="bar" data-source="chart-movements" aria-label="Gráfica de altas y bajas"></canvas></div>
    <script type="application/json" id="chart-movements"><?= json_encode([
        'labels' => array_column($m['movements'], 'label'),
        'datasets' => [['label' => 'Altas', 'data' => array_column($m['movements'], 'new'), 'color' => '#2563eb'],
                       ['label' => 'Bajas', 'data' => array_column($m['movements'], 'lost'), 'color' => '#dc2626']],
    ], JSON_HEX_TAG) ?></script>
  </section>
  <section class="card">
    <h2 class="card-title">Distribución por plan</h2>
    <div class="mt-4 h-64"><canvas data-chart="doughnut" data-source="chart-plans" aria-label="Gráfica de empresas por plan"></canvas></div>
    <script type="application/json" id="chart-plans"><?= json_encode(['labels' => array_column($m['by_plan'], 'name'),
        'datasets' => [['label' => 'Empresas', 'data' => array_map('intval', array_column($m['by_plan'], 'total'))]]], JSON_HEX_TAG) ?></script>
  </section>
</div>

<div class="mt-6 grid gap-6 lg:grid-cols-2">
  <section class="card">
    <div class="flex items-center justify-between"><h2 class="card-title">Próximas a vencer (<?= (int) app()->config('saas.expiring_soon_days') ?> días)</h2>
      <a class="link text-sm" href="<?= e(url('/saas/subscriptions?expiring=1')) ?>">Ver todas</a></div>
    <?php if (!$m['expiring']): ?><p class="mt-3 text-sm text-slate-500">Ninguna suscripción vence pronto.</p><?php else: ?>
    <ul class="mt-3 divide-y divide-slate-100 text-sm">
      <?php foreach ($m['expiring'] as $x): ?>
        <li class="flex justify-between py-2"><a class="link" href="<?= e(url("/saas/organizations/{$x['id']}")) ?>"><?= e($x['name']) ?></a>
          <span><?= e($x['plan']) ?> · <?= e(local_date($x['ends_on'])) ?></span></li>
      <?php endforeach ?>
    </ul><?php endif ?>
  </section>
  <section class="card">
    <h2 class="card-title">Utilización</h2>
    <dl class="mt-3 grid grid-cols-2 gap-4 text-sm">
      <div><dt class="text-slate-500">Usuarios activos del personal</dt><dd class="text-xl font-semibold"><?= $m['usage']['users'] ?></dd></div>
      <div><dt class="text-slate-500">Sucursales</dt><dd class="text-xl font-semibold"><?= $m['usage']['branches'] ?></dd></div>
      <div><dt class="text-slate-500">Inicios de sesión (30 días)</dt><dd class="text-xl font-semibold"><?= $m['usage']['logins_30d'] ?></dd></div>
      <div><dt class="text-slate-500">Empresas con actividad (30 días)</dt><dd class="text-xl font-semibold"><?= $m['usage']['active_orgs_30d'] ?></dd></div>
    </dl>
  </section>
</div>
