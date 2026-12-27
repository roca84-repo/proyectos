<ol class="space-y-4">
<?php foreach ($ticket['messages'] as $m): ?>
  <li class="rounded-xl p-4 <?= $m['is_internal'] ? 'bg-amber-50 ring-1 ring-amber-200' : ($m['is_superadmin'] ? 'bg-brand-50 ring-1 ring-brand-100' : 'bg-white ring-1 ring-slate-200') ?>">
    <p class="text-xs text-slate-500"><span class="font-medium text-slate-700"><?= e($m['user_name']) ?></span>
      <?= $m['is_superadmin'] ? '· Soporte GYM CONTROL' : '' ?> · <?= e(local_dt($m['created_at'])) ?> <?= $m['is_internal'] ? ui_badge('Nota interna', 'yellow') : '' ?></p>
    <p class="mt-2 whitespace-pre-line text-sm"><?= e($m['body']) ?></p>
  </li>
<?php endforeach ?>
</ol>
