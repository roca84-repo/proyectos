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
  <?php foreach (['max_branches' => 'Sucursales', 'max_users' => 'Usuarios activos'] as $k => $txt):
      $limit = (int) ($features[$k] ?? 0); $used = $usage[$k]; $pct = $limit > 0 ? min(100, (int) round($used / $limit * 100)) : 0; ?>
    <div class="stat"><p class="stat-label"><?= e($txt) ?></p>
      <p class="stat-value"><?= $used ?> <span class="text-base font-normal text-slate-400">/ <?= e(feature_value((string) $limit, 'limit')) ?></span></p>
      <?php if ($limit > 0): ?><div class="progress mt-3"><div class="progress-bar <?= $pct >= 90 ? 'bg-red-500' : 'bg-brand-600' ?>" style="width: <?= $pct ?>%"></div></div><?php endif ?>
    </div>
  <?php endforeach ?>
  <div class="stat"><p class="stat-label">Seguridad</p>
    <p class="stat-value"><?= $withoutMfa ?> <span class="text-base font-normal text-slate-400">sin verificación en dos pasos</span></p>
    <p class="stat-foot"><?= $locked ? ui_badge("$locked cuenta(s) bloqueada(s)", 'red') : ui_badge('Sin bloqueos', 'green') ?></p></div>
</div>

<div class="mt-6 grid gap-6 lg:grid-cols-3">
  <section class="card lg:col-span-2">
    <h2 class="card-title">Indicadores operativos</h2>
    <p class="card-subtitle">Socios, cobranza, asistencias, clases y ventas se activan conforme se liberan los módulos.</p>
    <ul class="mt-4 grid gap-3 sm:grid-cols-2 text-sm">
      <li class="roadmap"><span>Socios, membresías, cobranza y caja</span><?= ui_badge('Fase 2', 'gray') ?></li>
      <li class="roadmap"><span>Acceso QR, recepción y asistencias</span><?= ui_badge('Fase 3', 'gray') ?></li>
      <li class="roadmap"><span>Clases, reservaciones y portal del socio</span><?= ui_badge('Fase 4', 'gray') ?></li>
      <li class="roadmap"><span>Punto de venta, inventario y WhatsApp</span><?= ui_badge('Fase 5', 'gray') ?></li>
    </ul>
  </section>
  <section class="card">
    <h2 class="card-title">Sucursales</h2>
    <ul class="mt-3 divide-y divide-slate-100">
      <?php foreach ($branches as $b): ?>
        <li class="flex items-center justify-between py-2 text-sm"><span><?= e($b['name']) ?></span><?= ui_badge(label('branch_status', $b['status']), status_tone($b['status'])) ?></li>
      <?php endforeach ?>
    </ul>
  </section>
</div>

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
