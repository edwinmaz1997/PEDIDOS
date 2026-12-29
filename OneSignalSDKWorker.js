importScripts("https://cdn.onesignal.com/sdks/web/v16/OneSignalSDK.sw.js");

// Punto/contador en el ícono de la app al recibir una notificación
self.addEventListener('push', function (e) {
  if (!self.navigator || !self.navigator.setAppBadge) return;
  e.waitUntil(caches.match('/nx-badge').then(function (r) { return r ? r.text() : ''; }).catch(function () { return ''; }).then(function (n) {
    return +n > 0 ? self.navigator.setAppBadge(+n) : self.navigator.setAppBadge();
  }).catch(function () {}));
});
