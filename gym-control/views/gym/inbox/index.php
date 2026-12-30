<?php
App\Core\View::extend('layouts/app', ['title' => 'Bandeja WhatsApp', 'breadcrumbs' => [['Bandeja WhatsApp', null]]]);
use App\Domain\Messaging\InboxService as I;
$label = fn (array $c): string => trim((string) ($c['member_name'] ?: $c['contact_name'] ?: '')) ?: '+' . $c['wa_id'];
$ticks = ['sent' => 'Enviado', 'delivered' => 'Entregado', 'read' => 'Leído', 'failed' => 'No entregado'];
$open = $current ? I::windowOpen($current['last_inbound_at']) : false;
?>
<div x-data="{ s: '<?= e($stamp) ?>' }"
     x-init="setInterval(async () => { try { const r = await fetch('<?= e(url('/app/inbox/stamp')) ?>', { headers: { Accept: 'application/json' } }); const j = await r.json(); const t = document.getElementById('reply'); if (j.stamp !== s && !(t && t.value.trim())) location.reload(); } catch (e) {} }, 15000)">
<div class="page-header">
  <div><h1 class="page-title">Bandeja de WhatsApp</h1><p class="page-subtitle">Mensajes que los clientes escriben al número del gimnasio. Responde aquí mismo; se actualiza sola cada 15 segundos.</p></div>
</div>
<?php if (!$enabled): ?>
  <div class="alert alert-warning mb-4">WhatsApp no está activo: no llegarán mensajes nuevos ni podrás responder.</div>
<?php endif ?>
<div class="grid gap-4 lg:grid-cols-[22rem_1fr]">
  <section class="card p-0 <?= $current ? 'hidden lg:block' : '' ?>">
    <form method="get" class="border-b border-slate-200 p-3">
      <input class="input" type="search" name="q" value="<?= e($q) ?>" placeholder="Buscar por nombre o número" aria-label="Buscar conversación">
    </form>
    <?php if (!$chats): ?>
      <div class="p-6 text-sm text-slate-600"><?= $q ? 'Ninguna conversación coincide con la búsqueda.' : 'Todavía no hay mensajes. Cuando alguien escriba al WhatsApp del gimnasio, aparecerá aquí.' ?></div>
    <?php else: ?>
      <ul class="max-h-[70vh] divide-y divide-slate-100 overflow-y-auto">
      <?php foreach ($chats as $c): $sel = $current && (int) $current['id'] === (int) $c['id']; ?>
        <li><a href="<?= e(url('/app/inbox?chat=' . (int) $c['id'] . ($q ? '&q=' . urlencode($q) : ''))) ?>#fin"
               class="flex items-start gap-3 px-4 py-3 hover:bg-slate-50 <?= $sel ? 'bg-blue-50' : '' ?>">
          <span class="min-w-0 flex-1">
            <span class="flex items-baseline justify-between gap-2">
              <span class="truncate text-sm <?= (int) $c['unread'] ? 'font-semibold text-slate-900' : 'font-medium text-slate-800' ?>"><?= e($label($c)) ?></span>
              <span class="shrink-0 text-xs text-slate-500"><?= e(local_dt($c['last_message_at'], 'd/m H:i')) ?></span>
            </span>
            <span class="mt-0.5 flex items-center justify-between gap-2">
              <span class="truncate text-xs text-slate-500"><?= e($c['last_preview'] ?? '') ?></span>
              <?php if ((int) $c['unread']): ?><span class="shrink-0 rounded-full bg-green-600 px-2 py-0.5 text-xs font-semibold text-white"><?= (int) $c['unread'] ?></span><?php endif ?>
            </span>
          </span>
        </a></li>
      <?php endforeach ?>
      </ul>
    <?php endif ?>
  </section>

  <section class="card flex min-h-[60vh] flex-col p-0 <?= $current ? '' : 'hidden lg:flex' ?>">
  <?php if (!$current): ?>
    <div class="m-auto max-w-sm p-6 text-center text-sm text-slate-600">Elige una conversación para leerla y responder.</div>
  <?php else: ?>
    <header class="flex flex-wrap items-center justify-between gap-2 border-b border-slate-200 px-4 py-3">
      <div class="min-w-0">
        <a class="link text-xs lg:hidden" href="<?= e(url('/app/inbox' . ($q ? '?q=' . urlencode($q) : ''))) ?>">‹ Conversaciones</a>
        <p class="truncate font-semibold text-slate-900"><?= e($label($current)) ?></p>
        <p class="font-mono text-xs text-slate-500">+<?= e($current['wa_id']) ?><?php if ($current['contact_name'] && $current['member_name']): ?> · en WhatsApp: <?= e($current['contact_name']) ?><?php endif ?></p>
      </div>
      <?php if ($current['member_id']): ?>
        <a class="btn btn-secondary btn-sm" href="<?= e(url('/app/members/' . (int) $current['member_id'])) ?>">Ver socio #<?= (int) $current['member_number'] ?></a>
      <?php else: ?>
        <span class="text-xs text-slate-500">No coincide con ningún socio registrado</span>
      <?php endif ?>
    </header>
    <div class="flex-1 space-y-2 overflow-y-auto bg-slate-50 px-4 py-4" style="max-height:60vh">
      <?php foreach ($messages as $m): $in = $m['direction'] === 'in'; ?>
        <div class="flex <?= $in ? 'justify-start' : 'justify-end' ?>">
          <div class="max-w-[80%] rounded-2xl px-3 py-2 text-sm shadow-sm <?= $in ? 'rounded-bl-sm bg-white text-slate-800' : 'rounded-br-sm bg-green-100 text-slate-900' ?>">
            <p class="whitespace-pre-line break-words"><?= e($m['body']) ?></p>
            <p class="mt-1 text-right text-[11px] text-slate-500"><?= e(local_dt($m['created_at'], 'd/m H:i')) ?>
              <?php if (!$in): ?> · <?= e($m['user_name'] ?? '') ?> · <span class="<?= $m['status'] === 'failed' ? 'text-red-700' : '' ?>"><?= e($ticks[$m['status']] ?? $m['status']) ?></span><?php endif ?></p>
            <?php if ($m['error']): ?><p class="text-[11px] text-red-700"><?= e($m['error']) ?></p><?php endif ?>
          </div>
        </div>
      <?php endforeach ?>
      <span id="fin"></span>
    </div>
    <footer class="border-t border-slate-200 p-3">
      <?php if (!can('communications.create')): ?>
        <p class="text-sm text-slate-600">Tu usuario puede leer la bandeja, pero no responder.</p>
      <?php elseif (!$open): ?>
        <p class="text-sm text-slate-600">Pasaron más de 24 horas desde el último mensaje de esta persona. WhatsApp no permite responderle con texto libre hasta que vuelva a escribir; si necesitas avisarle algo, usa <a class="link" href="<?= e(url('/app/notices')) ?>">Avisos WhatsApp</a>.</p>
      <?php else: ?>
        <form method="post" action="<?= e(url('/app/inbox/' . (int) $current['id'] . '/reply')) ?>" class="flex items-end gap-2" data-loading>
          <?= csrf_field() ?>
          <label for="reply" class="sr-only">Respuesta</label>
          <textarea id="reply" name="body" rows="2" maxlength="4096" required class="input min-h-[2.75rem] flex-1 resize-y" placeholder="Escribe tu respuesta…"></textarea>
          <button class="btn btn-primary">Enviar</button>
        </form>
        <p class="mt-1 text-xs text-slate-500">Puedes responder con texto libre hasta <?= e(local_dt(gmdate('Y-m-d H:i:s', strtotime($current['last_inbound_at'] . ' UTC') + I::WINDOW_HOURS * 3600), 'd/m H:i')) ?>.</p>
      <?php endif ?>
    </footer>
  <?php endif ?>
  </section>
</div>
</div>
