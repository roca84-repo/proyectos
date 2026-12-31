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
      <div class="flex flex-wrap items-center gap-2">
      <?php if ($current['member_id']): ?>
        <a class="btn btn-secondary btn-sm" href="<?= e(url('/app/members/' . (int) $current['member_id'])) ?>">Ver socio #<?= (int) $current['member_number'] ?></a>
      <?php else: ?>
        <span class="text-xs text-slate-500">No coincide con ningún socio registrado</span>
      <?php endif ?>
      <?php if (can('communications.update')): ?>
        <form method="post" action="<?= e(url('/app/inbox/' . (int) $current['id'] . '/delete')) ?>" data-confirm="¿Eliminar esta conversación con todos sus mensajes y archivos? No se puede deshacer. (En el WhatsApp de la persona no se borra nada.)">
          <?= csrf_field() ?><button class="btn btn-secondary btn-sm text-red-700">Eliminar</button>
        </form>
      <?php endif ?>
      </div>
    </header>
    <div class="flex-1 space-y-2 overflow-y-auto bg-slate-50 px-4 py-4" style="max-height:60vh">
      <?php foreach ($messages as $m): $in = $m['direction'] === 'in'; ?>
        <div class="flex <?= $in ? 'justify-start' : 'justify-end' ?>">
          <div class="max-w-[80%] rounded-2xl px-3 py-2 text-sm shadow-sm <?= $in ? 'rounded-bl-sm bg-white text-slate-800' : 'rounded-br-sm bg-green-100 text-slate-900' ?>">
            <?php if (!empty($m['media_id'])):
              $src = url('/app/inbox/media/' . (int) $m['id']);
              $caption = trim((string) preg_replace('/^\[[^\]]+\]\s?/u', '', (string) $m['body'])); ?>
              <?php if (in_array($m['type'], ['image', 'sticker'], true)): ?>
                <div x-data="{ bad: false }" class="mb-1">
                  <a x-show="!bad" href="<?= e($src) ?>" target="_blank" rel="noopener" title="Abrir foto en tamaño completo">
                    <img src="<?= e($src) ?>" alt="Foto enviada por WhatsApp" loading="lazy" @error="bad = true" class="max-h-72 max-w-full rounded-lg bg-slate-100 object-contain <?= $m['type'] === 'sticker' ? 'h-28' : '' ?>"></a>
                  <a x-show="bad" x-cloak href="<?= e($src) ?>" target="_blank" rel="noopener" class="link text-sm">No se pudo mostrar la foto · ver detalle</a>
                </div>
              <?php elseif (in_array($m['type'], ['audio', 'voice'], true)): ?>
                <audio controls preload="none" src="<?= e($src) ?>" class="mb-1 w-64 max-w-full"></audio>
              <?php elseif ($m['type'] === 'video'): ?>
                <video controls preload="none" src="<?= e($src) ?>" class="mb-1 max-h-72 max-w-full rounded-lg bg-black"></video>
              <?php else: ?>
                <span class="mb-1 flex items-center gap-2 rounded-lg border border-slate-200 bg-slate-50 px-3 py-2">
                  <?= icon('file', 'h-5 w-5 shrink-0 text-slate-500') ?>
                  <span class="min-w-0 flex-1 truncate font-medium"><?= e($m['media_name'] ?: 'Documento') ?></span>
                  <a class="link shrink-0 text-xs" href="<?= e($src) ?>" target="_blank" rel="noopener">Abrir</a>
                  <a class="link shrink-0 text-xs" href="<?= e($src . '?descargar=1') ?>">Descargar</a>
                </span>
              <?php endif ?>
              <?php if ($caption !== '' && !in_array($m['type'], ['document'], true) || ($m['type'] === 'document' && $caption !== '' && $caption !== ($m['media_name'] ?? ''))): ?>
                <p class="whitespace-pre-line break-words"><?= e($caption) ?></p>
              <?php endif ?>
            <?php else: ?>
            <p class="whitespace-pre-line break-words"><?= e($m['body']) ?></p>
            <?php endif ?>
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
