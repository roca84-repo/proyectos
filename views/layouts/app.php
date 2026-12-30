<?php
/** @var string $title */
$user = auth()->user();
$isSaas = (bool) $user['is_superadmin'];
$path = app()->request->path;
$status = session()->getFlash('status');
$org = !$isSaas && tenant()->has() ? tenant()->organization() : null;
if (!$isSaas && !$org) {
    // Páginas personales (Mi cuenta): se muestra la empresa del usuario autenticado.
    $org = db()->one('SELECT o.*, s.status AS subscription_status, s.ends_on AS subscription_ends_on FROM organizations o
        LEFT JOIN saas_subscriptions s ON s.id = o.current_subscription_id WHERE o.id = ?', [$user['organization_id']]);
}

$inboxUnread = 0;
if ($org && can('communications.view')) {
    try {
        $inboxUnread = (int) db()->value('SELECT COUNT(*) FROM whatsapp_chats WHERE organization_id = ? AND unread > 0', [(int) $org['id']]);
    } catch (\Throwable) {
        $inboxUnread = 0; // antes de correr la migración
    }
}
$nav = $isSaas ? [
    ['/saas', 'Dashboard', 'chart', true],
    ['/saas/organizations', 'Empresas', 'building', true],
    ['/saas/subscriptions', 'Suscripciones', 'card', true],
    ['/saas/plans', 'Planes', 'layers', true],
    ['/saas/tickets', 'Soporte', 'life', true],
    ['/saas/audit', 'Auditoría', 'list', true],
    ['/saas/settings', 'Ajustes', 'settings', true],
] : [
    ['/app', 'Dashboard', 'home', can('dashboard.view')],
    ['—', 'Operación', '', true],
    ['/app/reception', 'Recepción', 'qr', can('access.view')],
    ['/app/members', 'Socios', 'users', can('members.view')],
    ['/app/attendance', 'Asistencias', 'door', can('access.view')],
    ['/app/classes', 'Clases', 'calendar', can('classes.view')],
    ['/app/payments/create', 'Cobrar', 'card', can('payments.create')],
    ['/app/payments', 'Pagos', 'list', can('payments.view')],
    ['/app/receivables', 'Cartera', 'chart', can('payments.view')],
    ['/app/pos', 'Vender', 'cart', can('pos.create')],
    ['/app/pos/sales', 'Ventas', 'receipt', can('pos.view')],
    ['/app/cash', 'Caja', 'cash', can('cash.view')],
    ['/app/expenses', 'Egresos', 'receipt', can('expenses.view')],
    ['/app/notices', 'Avisos WhatsApp', 'chat', can('members.view')],
    ['/app/recovery', 'Recuperación', 'users', can('recovery.view')],
    ['/app/push', 'Avisos en Windows', 'bell', can('members.view')],
    ['/app/inbox', 'Bandeja WhatsApp', 'chat', can('communications.view'), $inboxUnread],
    ['/app/messages', 'Mensajes', 'chat', can('communications.view')],
    ['/app/reports', 'Reportes', 'chart', can('reports.view')],
    ['—', 'Administración', '', true],
    ['/app/membership-plans', 'Planes de membresía', 'layers', can('memberships.view')],
    ['/app/products', 'Productos', 'box', can('inventory.view')],
    ['/app/inventory', 'Inventario', 'boxes', can('inventory.view')],
    ['/app/loyalty', 'Fidelización', 'star', can('loyalty.view')],
    ['/app/branches', 'Sucursales', 'building', can('branches.view')],
    ['/app/users', 'Usuarios', 'shield', can('users.view')],
    ['/app/roles', 'Roles y permisos', 'shield', can('roles.view')],
    ['/app/subscription', 'Suscripción', 'card', can('subscription.view')],
    ['/app/audit', 'Auditoría', 'list', can('audit.view')],
    ['/app/support', 'Soporte', 'life', can('support.view')],
    ['/app/settings', 'Configuración', 'settings', can('settings.view')],
];
// Se marca solo la opción más específica que coincide con la ruta actual.
$best = '';
foreach ($nav as [$href]) {
    if ($href !== '—' && ($href === $path || ($href !== '/app' && $href !== '/saas' && str_starts_with($path, $href . '/'))) && strlen($href) > strlen($best)) {
        $best = $href;
    }
}
$active = fn (string $href): bool => $href === $best;

// Notificaciones calculadas (sin datos inventados).
$alerts = [];
if ($org) {
    if ($org['status'] === 'suspended') {
        $alerts[] = ['El servicio de tu empresa está suspendido.', '/app/subscription', 'red'];
    } elseif (in_array($org['subscription_status'], ['past_due', 'expired'], true)) {
        $alerts[] = ['Tu suscripción venció el ' . local_date($org['subscription_ends_on']) . '.', '/app/subscription', 'yellow'];
    } elseif ($org['subscription_ends_on'] && $org['subscription_ends_on'] <= (new DateTimeImmutable(today_local()))->modify('+7 days')->format('Y-m-d')) {
        $alerts[] = ['Tu suscripción vence el ' . local_date($org['subscription_ends_on']) . '.', '/app/subscription', 'yellow'];
    }
} elseif ($isSaas) {
    $open = (int) db()->value("SELECT COUNT(*) FROM support_tickets WHERE status = 'abierto'");
    if ($open) {
        $alerts[] = ["$open ticket(s) de soporte sin atender.", '/saas/tickets?status=abierto', 'blue'];
    }
}
if ($org && can('members.create')) {
    $pendingSignups = (int) db()->value("SELECT COUNT(*) FROM member_signups WHERE organization_id = ? AND status = 'pending'", [$org['id']]);
    if ($pendingSignups) {
        $alerts[] = ["$pendingSignups pre-registro(s) de socios por revisar.", '/app/signups', 'blue'];
    }
}
if (!$user['mfa_enabled_at']) {
    $alerts[] = ['Activa la verificación en dos pasos para proteger tu cuenta.', '/account/mfa', 'yellow'];
}
$branches = $org ? db()->all('SELECT id, name FROM branches WHERE organization_id = ? AND id IN (' . (implode(',', array_map('intval', tenant()->allowedBranchIds())) ?: '0') . ') ORDER BY name', [$org['id']]) : [];
?>
<!DOCTYPE html>
<html lang="es-MX" class="h-full bg-slate-50">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="csrf-token" content="<?= e(csrf_token()) ?>">
<title><?= e(($title ?? '') ? $title . ' · ' : '') ?><?= e(app()->config('name')) ?></title>
<link rel="icon" href="<?= e(url("favicon.svg")) ?>" type="image/svg+xml">
<link rel="stylesheet" href="<?= asset('app.css') ?>">
<script defer src="<?= asset('app.js') ?>"></script>
<script defer src="<?= asset('vendor/alpine.min.js') ?>"></script>
</head>
<body class="h-full text-slate-800" x-data="layout">
<div class="flex min-h-full">
  <!-- Sidebar -->
  <div x-show="mobileOpen" x-cloak class="fixed inset-0 z-30 bg-slate-900/50 lg:hidden" @click="mobileOpen = false"></div>
  <aside class="sidebar" :class="{ 'sidebar-collapsed': collapsed, 'sidebar-open': mobileOpen }">
    <div class="flex h-16 items-center gap-3 px-4 border-b border-white/10">
      <?php if ($org && $org['logo_path']): ?>
        <img src="<?= e(url('/app/settings/logo')) ?>" alt="" class="h-9 w-9 rounded-lg bg-white object-contain p-0.5">
      <?php else: ?>
        <div class="grid h-9 w-9 shrink-0 place-items-center rounded-lg bg-brand-500 text-sm font-bold text-white">GC</div>
      <?php endif ?>
      <div class="sidebar-label min-w-0">
        <p class="truncate text-sm font-semibold text-white"><?= e($org['name'] ?? 'GYM CONTROL') ?></p>
        <p class="truncate text-xs text-blue-200"><?= $isSaas ? 'Administración SaaS' : e(label('business_type', $org['business_type'] ?? null)) ?></p>
      </div>
    </div>
    <nav class="flex-1 space-y-1 overflow-y-auto p-3" aria-label="Principal">
      <?php foreach ($nav as $item): [$href, $text, $ic, $show] = $item; $badge = (int) ($item[4] ?? 0); if (!$show) continue; ?>
        <?php if ($href === '—'): ?><p class="sidebar-label px-3 pt-4 pb-1 text-[11px] font-semibold uppercase tracking-wider text-blue-300/70"><?= e($text) ?></p><?php continue; endif ?>
        <a href="<?= e(url($href)) ?>" class="nav-link <?= $active($href) ? 'nav-active' : '' ?>" title="<?= e($text) ?>">
          <?= icon($ic) ?><span class="sidebar-label"><?= e($text) ?></span><?php if ($badge): ?><span class="sidebar-label ml-auto rounded-full bg-green-500 px-1.5 text-[11px] font-semibold text-white" aria-label="<?= $badge ?> sin leer"><?= $badge ?></span><?php endif ?>
        </a>
      <?php endforeach ?>
    </nav>
    <button type="button" class="m-3 hidden items-center gap-2 rounded-lg px-3 py-2 text-xs text-blue-200 hover:bg-white/5 lg:flex" @click="toggleCollapse()">
      <span :class="{ 'rotate-180': collapsed }" class="transition"><?= icon('chevron', 'h-4 w-4') ?></span><span class="sidebar-label">Contraer menú</span>
    </button>
  </aside>

  <div class="flex min-w-0 flex-1 flex-col">
    <!-- Barra superior -->
    <header class="sticky top-0 z-20 flex h-16 items-center gap-3 border-b border-slate-200 bg-white/95 px-4 backdrop-blur">
      <button type="button" class="btn-icon lg:hidden" @click="mobileOpen = true" aria-label="Abrir menú"><?= icon('menu') ?></button>
      <form action="<?= e(url($isSaas ? '/saas/organizations' : '/app/search')) ?>" method="get" class="relative hidden max-w-md flex-1 sm:block" role="search">
        <span class="pointer-events-none absolute inset-y-0 left-3 flex items-center text-slate-400"><?= icon('search', 'h-4 w-4') ?></span>
        <input type="search" name="q" value="<?= e(app()->request->query['q'] ?? '') ?>" class="input pl-9" placeholder="<?= $isSaas ? 'Buscar empresa, RFC o correo…' : 'Buscar socio, número, teléfono…' ?>">
      </form>
      <div class="ml-auto flex items-center gap-2">
        <?php if ($org && count($branches) > 0): ?>
          <form method="post" action="<?= e(url('/app/branch-switch')) ?>" class="hidden md:block" data-autosubmit>
            <?= csrf_field() ?>
            <label class="sr-only" for="branch_switch">Sucursal</label>
            <select id="branch_switch" name="branch_id" class="input py-1.5 text-sm">
              <?php foreach ($branches as $b): ?>
                <option value="<?= (int) $b['id'] ?>" <?= (int) $b['id'] === tenant()->branchId() ? 'selected' : '' ?>><?= e($b['name']) ?></option>
              <?php endforeach ?>
            </select>
          </form>
        <?php endif ?>
        <div class="relative" x-data="{ open: false }" @click.outside="open = false">
          <button type="button" class="btn-icon relative" @click="open = !open" aria-label="Notificaciones">
            <?= icon('bell') ?>
            <?php if ($alerts): ?><span class="absolute right-1.5 top-1.5 h-2 w-2 rounded-full bg-red-500"></span><?php endif ?>
          </button>
          <div x-show="open" x-cloak class="dropdown w-80">
            <p class="px-4 py-2 text-xs font-semibold uppercase text-slate-500">Notificaciones</p>
            <?php foreach ($alerts as [$msg, $href, $tone]): ?>
              <a href="<?= e(url($href)) ?>" class="block border-t border-slate-100 px-4 py-3 text-sm hover:bg-slate-50"><?= ui_badge('!', $tone) ?> <?= e($msg) ?></a>
            <?php endforeach ?>
            <?php if (!$alerts): ?><p class="border-t border-slate-100 px-4 py-3 text-sm text-slate-500">No hay notificaciones.</p><?php endif ?>
          </div>
        </div>
        <div class="relative" x-data="{ open: false }" @click.outside="open = false">
          <button type="button" class="flex items-center gap-2 rounded-lg px-2 py-1.5 hover:bg-slate-100" @click="open = !open">
            <span class="grid h-8 w-8 place-items-center rounded-full bg-brand-100 text-sm font-semibold text-brand-800"><?= e(mb_strtoupper(mb_substr($user['name'], 0, 1))) ?></span>
            <span class="hidden text-left text-sm leading-tight md:block"><span class="block font-medium"><?= e($user['name']) ?></span><span class="block text-xs text-slate-500"><?= e($user['email']) ?></span></span>
          </button>
          <div x-show="open" x-cloak class="dropdown w-56">
            <a href="<?= e(url('/account')) ?>" class="dropdown-item">Mi cuenta</a>
            <a href="<?= e(url('/account/mfa')) ?>" class="dropdown-item">Verificación en dos pasos</a>
            <form method="post" action="<?= e(url('/logout')) ?>"><?= csrf_field() ?>
              <button type="submit" class="dropdown-item w-full text-left text-red-700">Cerrar sesión</button>
            </form>
          </div>
        </div>
      </div>
    </header>

    <main class="mx-auto w-full max-w-7xl flex-1 p-4 sm:p-6 lg:p-8">
      <?php if (!empty($breadcrumbs)): ?>
        <nav class="mb-2 text-sm text-slate-500" aria-label="Ruta">
          <?php foreach ($breadcrumbs as $i => [$text, $href]): ?>
            <?= $i ? ' / ' : '' ?><?= $href ? '<a class="hover:text-brand-700" href="' . e(url($href)) . '">' . e($text) . '</a>' : e($text) ?>
          <?php endforeach ?>
        </nav>
      <?php endif ?>
      <?php if ($status): ?>
        <div class="alert alert-<?= e($status['type']) ?> mb-6" role="status"><?= e($status['message']) ?></div>
      <?php endif ?>
      <?= App\Core\View::section('content') ?>
    </main>
  </div>
</div>

<!-- Ventana de confirmación compartida -->
<div x-show="confirm.open" x-cloak class="fixed inset-0 z-50 grid place-items-center bg-slate-900/50 p-4" @keydown.escape.window="confirm.open = false">
  <div class="w-full max-w-md rounded-xl bg-white p-6 shadow-xl" role="dialog" aria-modal="true" @click.outside="confirm.open = false">
    <h2 class="text-lg font-semibold">Confirmar acción</h2>
    <p class="mt-2 text-sm text-slate-600" x-text="confirm.message"></p>
    <div class="mt-6 flex justify-end gap-2">
      <button type="button" class="btn btn-secondary" @click="confirm.open = false">Cancelar</button>
      <button type="button" class="btn btn-danger" @click="accept()">Confirmar</button>
    </div>
  </div>
</div>
</body>
</html>
