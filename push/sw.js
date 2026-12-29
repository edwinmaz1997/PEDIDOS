// Notificaciones propias de NuevaExpress. Vive en /push/ para no chocar con el trabajador de OneSignal, que usa la raíz.
self.addEventListener('install', function () { self.skipWaiting(); });
self.addEventListener('activate', function (e) { e.waitUntil(self.clients.claim()); });

self.addEventListener('push', function (e) {
  var d = {};
  try { d = e.data ? e.data.json() : {}; } catch (x) { d = { body: e.data ? e.data.text() : '' }; }
  // Número rojo en el ícono. Se guarda para que el trabajador de OneSignal muestre el mismo
  var n = +d.n || 0;
  try { if (self.navigator && self.navigator.setAppBadge) (n ? self.navigator.setAppBadge(n) : self.navigator.setAppBadge()).catch(function () {}); } catch (x) {}
  var keep = n ? caches.open('nx-badge').then(function (c) { return c.put('/nx-badge', new Response(String(n))); }).catch(function () {}) : null;
  // Si la app está abierta, que suene y se actualice de inmediato
  var tell = self.clients.matchAll({ type: 'window', includeUncontrolled: true }).then(function (l) { l.forEach(function (c) { c.postMessage({ type: 'NX_PUSH' }); }); });
  e.waitUntil(Promise.all([tell, keep, self.registration.showNotification(d.title || 'NuevaExpress', {
    body: d.body || '', icon: '/assets/img/icon-192.png', tag: 'nx-' + (d.id || Date.now()), vibrate: [200, 100, 200, 100, 200], data: { url: d.url || '/' }
  })]));
});

self.addEventListener('notificationclick', function (e) {
  e.notification.close();
  var u; try { u = new URL((e.notification.data && e.notification.data.url) || '/', self.location.origin); } catch (x) { u = new URL('/', self.location.origin); }
  e.waitUntil(self.clients.matchAll({ type: 'window', includeUncontrolled: true }).then(function (l) {
    for (var i = 0; i < l.length; i++) if (l[i].url === u.href && 'focus' in l[i]) return l[i].focus();
    return self.clients.openWindow(u.href);
  }));
});

// El navegador renovó la suscripción por su cuenta: se avisa al servidor para no perder el dispositivo
self.addEventListener('pushsubscriptionchange', function (e) {
  var old = e.oldSubscription, key = old && old.options && old.options.applicationServerKey;
  if (!old) return;
  e.waitUntil((e.newSubscription ? Promise.resolve(e.newSubscription) : self.registration.pushManager.subscribe({ userVisibleOnly: true, applicationServerKey: key })).then(function (s) {
    var j = s.toJSON();
    return fetch('/api/push/renew', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ old: old.endpoint, endpoint: j.endpoint, p256dh: j.keys.p256dh, auth: j.keys.auth }) });
  }));
});
