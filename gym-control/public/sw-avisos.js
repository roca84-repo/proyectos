/* GYM CONTROL · avisos del navegador. El servidor solo despierta al navegador; aquí se piden los avisos pendientes. */
self.addEventListener('install', () => self.skipWaiting());
self.addEventListener('activate', (e) => e.waitUntil(self.clients.claim()));

self.addEventListener('push', (e) => {
  e.waitUntil((async () => {
    let items = [];
    try {
      const sub = await self.registration.pushManager.getSubscription();
      if (sub) {
        const res = await fetch('/push/pending', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ endpoint: sub.endpoint }) });
        items = ((await res.json()) || {}).items || [];
      }
    } catch (err) { /* sin conexión: aviso genérico */ }
    if (!items.length) items = [{ title: 'GYM CONTROL', body: 'Tienes avisos nuevos. Abre GYM CONTROL para verlos.', url: '/app', tag: 'gym' }];
    await Promise.all(items.map((it) => self.registration.showNotification(it.title, {
      body: it.body, tag: it.tag, renotify: true, requireInteraction: true, icon: '/portal-icon-192.png', data: { url: it.url },
    })));
  })());
});

self.addEventListener('notificationclick', (e) => {
  e.notification.close();
  const url = new URL((e.notification.data && e.notification.data.url) || '/app', self.location.origin).href;
  e.waitUntil((async () => {
    const wins = await self.clients.matchAll({ type: 'window', includeUncontrolled: true });
    for (const w of wins) {
      if (new URL(w.url).origin === self.location.origin && 'focus' in w) {
        try { await w.navigate(url); return w.focus(); } catch (err) { break; }
      }
    }
    return self.clients.openWindow(url);
  })());
});
