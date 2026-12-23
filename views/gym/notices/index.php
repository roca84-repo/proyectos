<?php
App\Core\View::extend('layouts/app', ['title' => 'Avisos por WhatsApp', 'breadcrumbs' => [['Avisos por WhatsApp', null]]]);
use App\Domain\Messaging\NoticeService as N;

$today = new DateTimeImmutable(today_local());
$q = fn (array $p) => url('/app/notices?' . http_build_query(array_filter($p + ['tipo' => $kind, 'dias' => $kind === 'cumple' ? null : $days, 'todos' => $all ? '1' : null], fn ($v) => $v !== null && $v !== '')));
$ranges = ['por_vencer' => [3, 7, 15, 30], 'vencidos' => [7, 15, 30, 60, 90]];
$waIcon = '<svg class="h-4 w-4" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M12 2a10 10 0 0 0-8.6 15.1L2 22l5-1.3A10 10 0 1 0 12 2zm0 18.2a8.2 8.2 0 0 1-4.2-1.2l-.3-.2-3 .8.8-2.9-.2-.3A8.2 8.2 0 1 1 12 20.2zm4.5-6.1c-.2-.1-1.5-.7-1.7-.8-.2-.1-.4-.1-.6.1l-.8 1c-.1.2-.3.2-.5.1a6.7 6.7 0 0 1-3.3-2.9c-.3-.4.3-.4.7-1.3.1-.2 0-.3 0-.4l-.8-1.8c-.2-.5-.4-.4-.6-.4h-.5a1 1 0 0 0-.7.3 3 3 0 0 0-.9 2.2 5.2 5.2 0 0 0 1.1 2.7 11.8 11.8 0 0 0 4.5 4c1.7.7 2.3.8 3.2.6.5-.1 1.5-.6 1.7-1.2.2-.6.2-1.1.2-1.2-.1-.1-.2-.2-.5-.3z"/></svg>';
?>
<div class="page-header"><div><h1 class="page-title">Avisos por WhatsApp</h1>
  <p class="page-subtitle">Toca «Enviar» y se abre WhatsApp con el mensaje listo; solo presiona enviar. Sale del WhatsApp del gimnasio, sin costo.</p></div></div>

<nav class="mb-4 flex flex-wrap gap-2" aria-label="Tipo de aviso">
  <?php foreach (N::KINDS as $k => $label): $on = $kind === $k; ?>
    <a href="<?= e(url('/app/notices' . ($k === 'por_vencer' ? '' : '?tipo=' . $k))) ?>" <?= $on ? 'aria-current="page"' : '' ?>
       class="inline-flex items-center gap-1.5 rounded-full border px-4 py-1.5 text-sm font-semibold <?= $on ? 'border-slate-800 bg-slate-800 text-white' : 'border-slate-200 bg-white text-slate-700 hover:bg-slate-50' ?>">
      <?= e($label) ?> <span class="<?= $on ? '' : 'text-slate-500' ?>"><?= (int) $counts[$k] ?></span></a>
  <?php endforeach ?>
</nav>

<div class="grid gap-6 xl:grid-cols-3">
  <section class="xl:col-span-2 space-y-3">
    <div class="flex flex-wrap items-center justify-between gap-2 text-sm">
      <?php if ($kind !== 'cumple'): ?>
        <div class="flex flex-wrap items-center gap-1.5"><span class="text-slate-500"><?= $kind === 'por_vencer' ? 'Vencen en los próximos' : 'Vencieron en los últimos' ?></span>
          <?php foreach ($ranges[$kind] as $n): ?>
            <a href="<?= e($q(['dias' => $n])) ?>" class="rounded-full border px-2.5 py-0.5 font-medium <?= $n === $days ? 'border-brand-600 bg-brand-50 text-brand-800' : 'border-slate-200 text-slate-600 hover:bg-slate-50' ?>"><?= $n ?> días</a>
          <?php endforeach ?></div>
      <?php else: ?><span class="text-slate-500">Cumplen años hoy, <?= e(N::longDate($today->format('Y-m-d'))) ?>.</span><?php endif ?>
      <?php if ($all): ?><a class="link" href="<?= e($q(['todos' => null])) ?>">Ocultar los ya avisados</a>
      <?php elseif ($hidden): ?><a class="link" href="<?= e($q(['todos' => '1'])) ?>">Mostrar <?= $hidden ?> ya avisado<?= $hidden === 1 ? '' : 's' ?></a><?php endif ?>
    </div>

    <?php if (!$rows): ?>
      <?= ui_empty($hidden ? '¡Listo! Ya avisaste a todos' : 'Nadie en esta lista', $hidden ? 'Los que ya recibieron aviso se ocultan ' . ($kind === 'cumple' ? 'por hoy.' : 'por ' . N::QUIET_DAYS[$kind] . ' días.') : '') ?>
    <?php else: ?>
    <ul class="card divide-y divide-slate-100 p-0">
      <?php foreach ($rows as $m):
        $phone = App\Domain\Messaging\WhatsApp::normalize($m['whatsapp'] ?: $m['phone']);
        if ($kind === 'cumple') {
            $age = $m['birth_date'] ? (int) (new DateTimeImmutable($m['birth_date']))->diff($today)->y : null;
            $when = $age ? "Cumple $age años" : 'Cumpleaños';
            $tone = 'text-brand-700';
        } else {
            $diff = (int) $today->diff(new DateTimeImmutable($m['ends_on']))->format('%r%a');
            $when = $diff === 0 ? 'Vence hoy' : ($diff === 1 ? 'Vence mañana' : ($diff > 1 ? "Vence en $diff días · " . N::longDate($m['ends_on']) : 'Venció hace ' . abs($diff) . ' día' . (abs($diff) === 1 ? '' : 's') . ' · ' . N::longDate($m['ends_on'])));
            $tone = $diff < 0 ? 'text-red-700' : ($diff <= 2 ? 'text-amber-700' : 'text-slate-600');
        } ?>
        <li class="flex flex-wrap items-center justify-between gap-3 px-4 py-3 sm:px-5" x-data="{ sent: false }" :class="sent ? 'bg-emerald-50/60' : ''">
          <div class="min-w-0">
            <a class="font-semibold hover:underline" href="<?= e(url('/app/members/' . $m['id'])) ?>"><?= e($m['first_name'] . ' ' . $m['last_name']) ?></a>
            <span class="font-mono text-xs text-slate-400">#<?= (int) $m['member_number'] ?></span>
            <p class="text-sm font-medium <?= $tone ?>"><?= e($when) ?></p>
            <p class="text-xs text-slate-500"><?= e($m['whatsapp'] ?: $m['phone'] ?: 'Sin celular') ?>
              <?php if ($m['last_notice']): ?> · Avisado el <?= e(local_dt($m['last_notice'])) ?><?php endif ?></p>
          </div>
          <?php if ($phone): ?>
            <form method="post" action="<?= e(url('/app/notices/send')) ?>" target="_blank" @submit="sent = true">
              <?= csrf_field() ?><input type="hidden" name="member_id" value="<?= (int) $m['id'] ?>"><input type="hidden" name="kind" value="<?= e($kind) ?>">
              <button class="btn btn-sm text-white" :class="sent ? 'bg-slate-400 hover:bg-slate-500' : 'bg-emerald-600 hover:bg-emerald-700'">
                <?= $waIcon ?> <span x-text="sent ? 'Enviado · reenviar' : 'Enviar'">Enviar</span></button>
            </form>
          <?php else: ?>
            <a class="btn btn-secondary btn-sm" href="<?= e(url('/app/members/' . $m['id'] . '/edit')) ?>">Agregar celular</a>
          <?php endif ?>
        </li>
      <?php endforeach ?>
    </ul>
    <?php endif ?>
  </section>

  <aside class="space-y-4">
    <section class="card space-y-2 text-sm">
      <h2 class="card-title">Cómo funciona</h2>
      <ol class="list-decimal space-y-1 pl-5 text-slate-600">
        <li>Toca <b>Enviar</b> junto al socio.</li>
        <li>Se abre WhatsApp (o WhatsApp Web) con su chat y el mensaje escrito.</li>
        <li>Presiona enviar en WhatsApp y regresa aquí para el siguiente.</li>
      </ol>
      <p class="text-slate-600">Usa el WhatsApp del gimnasio en este celular o computadora. Quien ya recibió aviso se quita de la lista<?= $kind === 'cumple' ? ' por hoy' : ' por ' . N::QUIET_DAYS[$kind] . ' días' ?>.</p>
      <?php if ($kind !== 'cumple'): ?>
        <p class="<?= $payLinks ? 'text-emerald-700' : 'text-slate-500' ?>"><?= $payLinks ? 'El mensaje incluye la liga para pagar en línea con Mercado Pago.' : 'El mensaje no incluye liga de pago porque Mercado Pago no está activo o está en modo de prueba.' ?></p>
      <?php endif ?>
    </section>

    <?php if (can('settings.update')): ?>
    <details class="card" <?= session()->getFlash('errors') ? 'open' : '' ?>>
      <summary class="cursor-pointer card-title">Editar mensajes</summary>
      <form method="post" action="<?= e(url('/app/notices/templates')) ?>" class="mt-3 space-y-3" data-loading>
        <?= csrf_field() ?><input type="hidden" name="tipo" value="<?= e($kind) ?>">
        <?php foreach (N::KINDS as $k => $label): ?>
          <?= ui_field($k, $label, $templates[$k], ['type' => 'textarea', 'rows' => 4, 'maxlength' => 1000]) ?>
        <?php endforeach ?>
        <p class="text-xs text-slate-500">Puedes usar: <code>{nombre}</code> <code>{gimnasio}</code> <code>{fecha}</code> (vencimiento) y <code>{liga}</code> (liga de pago, si Mercado Pago está activo). Si dejas uno vacío, vuelve al mensaje sugerido.</p>
        <button class="btn btn-primary w-full">Guardar mensajes</button>
      </form>
    </details>
    <?php endif ?>
  </aside>
</div>
