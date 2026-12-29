// ============================================================
// NuevaExpress PWA — OneSignal Push + Install Prompt
// ============================================================

// ── OneSignal Init ────────────────────────────────────────────
window.OneSignalDeferred = window.OneSignalDeferred || [];

function nxCurrentUser() {
  try { return JSON.parse(localStorage.getItem('nuevaexpress_user') || '{}') || {}; } catch (e) { return {}; }
}
function nxIsImpersonating() {
  try { return !!localStorage.getItem('nx_admin_backup'); } catch (e) { return false; }
}
// La persona apagó las notificaciones en este dispositivo desde la campanita
function nxPushOff() { try { return localStorage.getItem('nx_push_off') === '1'; } catch (e) { return false; } }
// Vincula este dispositivo con el usuario y repara la suscripción si se perdió
async function nxSyncPush(OneSignal) {
  var user = nxCurrentUser();
  var token = null; try { token = localStorage.getItem('nuevaexpress_token'); } catch (e) {}
  if (!user.id || !token) {
    // Sesión cerrada: desvincular el dispositivo para no recibir avisos de otra cuenta
    try { if (OneSignal.User.externalId) await OneSignal.logout(); } catch (e) {}
    return;
  }
  if (nxIsImpersonating() || nxPushOff()) return;
  try {
    if (OneSignal.User.externalId !== String(user.id)) await OneSignal.login(String(user.id));
  } catch (e) { console.warn('OneSignal login', e); }
  try { OneSignal.User.addTags({ role: user.role || 'cliente', name: user.name || '' }); } catch (e) {}
  // Permiso concedido pero suscripción caída (p.ej. tras limpiar caché): volver a suscribir
  try {
    if (OneSignal.Notifications.permission && !OneSignal.User.PushSubscription.optedIn) {
      await OneSignal.User.PushSubscription.optIn();
    }
  } catch (e) { console.warn('OneSignal optIn', e); }
}
window.nxSyncPush = nxSyncPush;

// ── Notificaciones propias (no dependen de OneSignal) ─────────
// Trabajador aparte en /push/, con su propia suscripción. Si OneSignal no carga o falla, estas siguen llegando.
function nxWait(p, ms) { return new Promise(function (ok, no) { var t = setTimeout(function () { var e = new Error('Sin respuesta'); e.nxTime = 1; no(e); }, ms); p.then(function (v) { clearTimeout(t); ok(v); }, function (e) { clearTimeout(t); no(e); }); }); }
// Pide el permiso. También se entera si la persona lo cambia desde el candado de la dirección, aunque el mensaje no haya aparecido
function nxAskPermission() {
  if (Notification.permission !== 'default') return Promise.resolve(Notification.permission);
  return new Promise(function (ok) {
    try { var r = Notification.requestPermission(ok); if (r && r.then) r.then(ok, function () { ok(Notification.permission); }); } catch (e) { ok(Notification.permission); }
    var t = setInterval(function () { if (Notification.permission !== 'default') { clearInterval(t); ok(Notification.permission); } }, 700); setTimeout(function () { clearInterval(t); }, 180000);
  });
}
var NXPush = {
  active: false, error: '', busy: '',
  supported: function () { return 'serviceWorker' in navigator && 'PushManager' in window && 'Notification' in window; },
  bytes: function (s) { var b = atob(s.replace(/-/g, '+').replace(/_/g, '/') + '==='.slice((s.length + 3) % 4)); return Uint8Array.from(b, function (c) { return c.charCodeAt(0); }); },
  reg: async function () {
    var r = await navigator.serviceWorker.register('/push/sw.js', { scope: '/push/' });
    if (r.active) return r;
    var w = r.installing || r.waiting;
    if (w) await new Promise(function (ok, no) { var t = setTimeout(function () { no(new Error('El servicio de notificaciones tardó demasiado')); }, 10000); w.addEventListener('statechange', function () { if (w.state === 'activated') { clearTimeout(t); ok(); } }); });
    return r;
  },
  // Registra este dispositivo para el usuario que tiene la sesión. No pide permiso: solo actúa si ya se concedió.
  sync: async function (force) {
    if (!this.supported() || nxIsImpersonating()) return false;
    var user = nxCurrentUser(), token = null; try { token = localStorage.getItem('nuevaexpress_token'); } catch (e) {}
    if (!user.id || !token) {
      // Sesión cerrada: este dispositivo deja de recibir avisos de esa cuenta
      var old = await navigator.serviceWorker.getRegistration('/push/'), s0 = old && await old.pushManager.getSubscription();
      if (s0) { await fetch('/api/push/unsubscribe', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ endpoint: s0.endpoint }) }); await s0.unsubscribe(); }
      return false;
    }
    if (Notification.permission !== 'granted' || nxPushOff()) return false;
    var r = await this.reg(), k = null, s = await r.pushManager.getSubscription(), saved = ''; try { saved = localStorage.getItem('nx_push_propio') || ''; } catch (e) {}
    if (s && !force && saved.split('|')[0] === String(user.id) && saved.split('|')[1] === s.endpoint.slice(-24) && Date.now() - (+saved.split('|')[2] || 0) < 12 * 3600 * 1000) return this.active = true;
    k = await fetch('/api/push/key').then(function (x) { return x.json(); }); k = k && k.data && k.data.key; if (!k) throw new Error('El servidor no tiene lista la llave de notificaciones');
    k = this.bytes(k);
    if (s && s.options && s.options.applicationServerKey && String(new Uint8Array(s.options.applicationServerKey)) !== String(k)) { await s.unsubscribe(); s = null; }
    if (!s) {
      var opt = { userVisibleOnly: true, applicationServerKey: k };
      try { s = await nxWait(r.pushManager.subscribe(opt), 12000); }
      catch (e) {
        // A veces el navegador se queda sin responder: se registra de nuevo y se intenta una vez más
        try { await r.unregister(); } catch (x0) {}
        r = await this.reg();
        try { s = await nxWait(r.pushManager.subscribe(opt), 12000); }
        catch (e2) { throw new Error(e2 && e2.nxTime ? 'El servicio de notificaciones del navegador no respondió. Revisa tu conexión y vuelve a intentar.' : 'El navegador no permitió registrar este dispositivo' + (e2 && e2.message ? ' (' + e2.message + ')' : '') + '.'); }
      }
    }
    var j = s.toJSON(), x = await fetch('/api/push/subscribe', { method: 'POST', headers: { 'Content-Type': 'application/json', Authorization: 'Bearer ' + token }, body: JSON.stringify({ endpoint: j.endpoint, p256dh: j.keys.p256dh, auth: j.keys.auth }) });
    if (!x.ok) throw new Error('No se pudo registrar el dispositivo (' + x.status + ')');
    try { localStorage.setItem('nx_push_propio', user.id + '|' + s.endpoint.slice(-24) + '|' + Date.now()); } catch (e) {}
    return this.active = true;
  },
  // Estado para la campanita: {on} o {no: motivo por el que no se pueden usar}
  status: async function () {
    var ios = /iPad|iPhone|iPod/.test(navigator.userAgent) || (navigator.platform === 'MacIntel' && navigator.maxTouchPoints > 1);
    var app = matchMedia('(display-mode: standalone)').matches || navigator.standalone;
    if (nxIsImpersonating()) return { no: 'Estás viendo la cuenta de otra persona. Entra con tu usuario para activarlas.' };
    if (ios && !app) return { no: 'En iPhone: toca Compartir, luego "Agregar a inicio", y abre NuevaExpress desde ese ícono.' };
    if (!this.supported()) return { no: 'Este navegador no permite notificaciones. Usa Chrome.' };
    if (Notification.permission === 'denied') return { no: 'Están bloqueadas. Actívalas en los permisos de NuevaExpress, en la configuración de tu navegador o teléfono.' };
    if (Notification.permission !== 'granted' || nxPushOff()) return { on: false };
    try { var r = await navigator.serviceWorker.getRegistration('/push/'); if (r && await r.pushManager.getSubscription()) return { on: true }; } catch (e) {}
    // Las propias no se pudieron registrar, pero este dispositivo sí recibe por OneSignal
    try { if (window.OneSignal && OneSignal.User.PushSubscription.optedIn) return { on: true, alt: true }; } catch (e) {}
    return { on: false };
  },
  // Solo termina bien cuando el dispositivo quedó registrado de verdad
  on: async function (step) {
    step = step || function () {}; this.error = '';
    if (Notification.permission === 'default') step('Toca "Permitir" en el mensaje de tu navegador. Si no aparece, toca el ícono junto a la dirección de la página y permite las notificaciones.');
    if (await nxAskPermission() !== 'granted') throw new Error('No diste permiso para las notificaciones');
    step('Registrando este dispositivo…');
    try { localStorage.removeItem('nx_push_off'); } catch (e) {}
    if (!await this.sync(true)) throw new Error('Tu sesión no está completa. Cierra sesión, entra de nuevo y actívalas.');
    window.OneSignalDeferred.push(function (OneSignal) { return nxSyncPush(OneSignal); });
    var b = document.getElementById('nxPushAsk'); if (b) b.remove();
  },
  off: async function () {
    try { localStorage.setItem('nx_push_off', '1'); localStorage.removeItem('nx_push_propio'); } catch (e) {}
    var r = await navigator.serviceWorker.getRegistration('/push/'), s = r && await r.pushManager.getSubscription(); this.active = false;
    if (s) { await fetch('/api/push/unsubscribe', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ endpoint: s.endpoint }) }); await s.unsubscribe(); }
    window.OneSignalDeferred.push(function (OneSignal) { return OneSignal.User.PushSubscription.optOut(); });
  }
};
window.NXPush = NXPush;
NXPush.ready = NXPush.sync().catch(function (e) { NXPush.error = (e && e.message) || ''; console.warn('Notificaciones propias', e); });
NXPush.ready.then(function () { nxMaybeAskPush(null); });

OneSignalDeferred.push(async function(OneSignal) {
  await OneSignal.init({
    appId: "36b01031-83d9-4f66-bad8-3c32478f9fb2",
    notifyButton: { enable: false },
    welcomeNotification: { disable: true },
    autoResubscribe: true,
  });

  await nxSyncPush(OneSignal);

  OneSignal.Notifications.addEventListener('permissionChange', function(permission) {
    if (permission) nxSyncPush(OneSignal);
    var b = document.getElementById('nxPushAsk'); if (b && permission) b.remove();
  });
  OneSignal.User.PushSubscription.addEventListener('change', function(ev) {
    if (ev && ev.current && ev.current.optedIn) { var b = document.getElementById('nxPushAsk'); if (b) b.remove(); }
  });

  OneSignal.Notifications.addEventListener('click', function(event) {
    var url = event.notification.launchURL || '/';
    if (url && url !== window.location.href) {
      window.location.href = url;
    }
  });

  nxMaybeAskPush(OneSignal);
});

// Aviso para activar notificaciones en paneles de negocio / repartidor / admin
function nxMaybeAskPush(OneSignal) {
  var path = location.pathname;
  if (!/^\/(negocio|repartidor|admin)\//.test(path) && !/^\/cliente\/(index|pedido-detalle)\.html/.test(path) && path !== '/cliente/') return;
  var user = nxCurrentUser();
  if (!user.id || nxIsImpersonating()) return;
  if (!('Notification' in window)) return;
  if (NXPush.active || nxPushOff()) return;
  if (!OneSignal && Notification.permission === 'granted') return;
  var subscribed = false;
  try { subscribed = !!(OneSignal.Notifications.permission && OneSignal.User.PushSubscription.optedIn); } catch (e) {}
  if (subscribed) return;
  var denied = Notification.permission === 'denied';
  var snooze = 0; try { snooze = +localStorage.getItem('nx_push_ask_snooze') || 0; } catch (e) {}
  if (Date.now() < snooze) return;
  function show() {
    if (document.getElementById('nxPushAsk')) return;
    var box = document.createElement('div');
    box.id = 'nxPushAsk';
    box.style.cssText = 'position:fixed;left:12px;right:12px;bottom:calc(84px + env(safe-area-inset-bottom));z-index:2900;max-width:460px;margin:0 auto;display:flex;align-items:center;gap:12px;padding:12px 12px 12px 14px;border-radius:18px;background:#0f172a;color:#fff;box-shadow:0 18px 40px -16px rgba(15,23,42,.75);font-family:"Plus Jakarta Sans",system-ui,sans-serif';
    box.innerHTML =
      '<div style="width:38px;height:38px;border-radius:12px;background:#f59e0b;display:flex;align-items:center;justify-content:center;flex-shrink:0"><svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="#0f172a" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><path d="M6 8a6 6 0 0 1 12 0c0 7 3 9 3 9H3s3-2 3-9"/><path d="M10.3 21a1.94 1.94 0 0 0 3.4 0"/></svg></div>' +
      '<div style="flex:1;min-width:0"><div style="font-weight:800;font-size:.86rem">' + (denied ? 'Notificaciones bloqueadas' : 'Activa las notificaciones') + '</div>' +
      '<div style="font-size:.74rem;opacity:.75;margin-top:2px;line-height:1.3">' + (denied ? 'Permítelas en la configuración del navegador para no perder pedidos.' : (/^\/cliente\//.test(path) ? 'Para saber cuándo tu pedido es aceptado, sale y llega.' : 'Para enterarte de cada pedido aunque la app esté cerrada.')) + '</div></div>' +
      (denied ? '' : '<button type="button" data-a="on" style="flex-shrink:0;height:36px;padding:0 14px;border:0;border-radius:999px;background:#fff;color:#0f172a;font:800 .78rem inherit;font-family:inherit;cursor:pointer">Activar</button>') +
      '<button type="button" data-a="x" aria-label="Cerrar" style="flex-shrink:0;width:30px;height:30px;border:0;border-radius:50%;background:rgba(255,255,255,.12);color:#fff;cursor:pointer;font-size:.9rem">✕</button>';
    box.addEventListener('click', function (e) {
      var a = e.target.closest && e.target.closest('button'); if (!a) return;
      if (a.dataset.a === 'x') {
        try { localStorage.setItem('nx_push_ask_snooze', String(Date.now() + 12 * 3600 * 1000)); } catch (e2) {}
        box.remove();
      } else {
        requestNotificationPermission();
      }
    });
    document.body.appendChild(box);
  }
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', show); else show();
}

// ── Navbar auth state ─────────────────────────────────────────
(function updateNavbar() {
  var token = localStorage.getItem('nuevaexpress_token');
  var user  = JSON.parse(localStorage.getItem('nuevaexpress_user') || '{}');
  if (!token || !user.name) return;

  var role  = user.role || 'cliente';
  var panel = {
    admin:      '/admin/index.html',
    negocio:    '/negocio/index.html',
    repartidor: '/repartidor/index.html',
    cliente:    '/cliente/index.html'
  }[role] || '/cliente/index.html';

  var perfil = {
    admin:      '/admin/index.html',
    negocio:    '/negocio/perfil.html',
    repartidor: '/repartidor/index.html',
    cliente:    '/cliente/perfil.html'
  }[role] || '/cliente/perfil.html';

  var nav = document.getElementById('navRight') || document.querySelector('.nav-right');
  if (nav) {
    nav.innerHTML =
      '<a href="' + perfil + '" class="btn-ghost" style="padding:7px 14px;font-size:.82rem">👤 ' + user.name.split(' ')[0] + '</a>' +
      '<a href="' + panel + '" class="btn-primary" style="padding:7px 14px;font-size:.82rem">Mi panel</a>';
  }
})();

// ── Manual notification subscribe ────────────────────────────
function requestNotificationPermission() {
  if (!('Notification' in window)) {
    alert('Tu navegador no soporta notificaciones push.\n\nEn iPhone primero agrega la app a la pantalla de inicio (Compartir → Agregar a inicio) y ábrela desde ahí.');
    return;
  }
  if (Notification.permission === 'denied') {
    var isAndroid = /Android/.test(navigator.userAgent);
    var isIOS = /iPad|iPhone|iPod/.test(navigator.userAgent);
    var msg = 'Las notificaciones están bloqueadas.\n\nPara activarlas:\n\n';
    if (isAndroid) msg += '1. Mantén presionado el ícono de la app → Información de la app\n   (o en Chrome: ⋮ → Configuración → Configuración de sitios)\n2. Notificaciones → Permitir';
    else if (isIOS) msg += '1. Abre Configuración del iPhone → Notificaciones\n2. Busca NuevaExpress → Permitir notificaciones';
    else msg += '1. Clic en el candado de la barra de dirección\n2. Notificaciones → Permitir\n3. Recarga la página';
    alert(msg);
    return;
  }

  // Primero las propias: piden el permiso directo al navegador y no dependen de que cargue OneSignal
  if (NXPush.supported()) {
    nxAskPermission().then(async function (p) {
      if (p !== 'granted') { alert('No se concedió el permiso. Puedes activarlas luego desde la configuración del navegador.'); return; }
      var ok = false, err = null;
      try { localStorage.removeItem('nx_push_off'); ok = await NXPush.sync(true); } catch (e) { err = e; console.warn('Notificaciones propias', e); }
      if (ok) {
        window.OneSignalDeferred.push(function (OneSignal) { return nxSyncPush(OneSignal); });
        var b = document.getElementById('nxPushAsk'); if (b) b.remove();
        nxToast('Notificaciones activadas. Recibirás avisos aunque la app esté cerrada.');
      } else nxActivateOneSignal(err);
    });
    return;
  }
  nxActivateOneSignal();
}

// Activación solo con OneSignal, por si las propias no se pudieron registrar
function nxActivateOneSignal() {
  var done = false;
  var timer = setTimeout(function () {
    if (done) return;
    done = true;
    alert('No se pudo cargar el servicio de notificaciones.\n\nRevisa tu conexión, desactiva bloqueadores de anuncios para nuevaexpress.com y vuelve a intentar.');
  }, 15000);

  window.OneSignalDeferred = window.OneSignalDeferred || [];
  window.OneSignalDeferred.push(async function (OneSignal) {
    try {
      if (!OneSignal.Notifications.permission) {
        await OneSignal.Notifications.requestPermission();
      }
      if (!OneSignal.Notifications.permission) {
        if (done) return; done = true; clearTimeout(timer);
        alert('No se concedió el permiso. Puedes activarlas luego desde la configuración del navegador.');
        return;
      }
      await nxSyncPush(OneSignal);
      if (!OneSignal.User.PushSubscription.optedIn) await OneSignal.User.PushSubscription.optIn();
      if (done) return; done = true; clearTimeout(timer);
      var b = document.getElementById('nxPushAsk'); if (b) b.remove();
      alert('¡Notificaciones activadas! ✅ Recibirás avisos aunque la app esté cerrada.');
    } catch (e) {
      if (done) return; done = true; clearTimeout(timer);
      alert('No se pudieron activar: ' + (e && e.message ? e.message : e));
    }
  });
}

// ── PWA Install Prompt ────────────────────────────────────────
var deferredPrompt = null;

window.addEventListener('beforeinstallprompt', function(e) {
  e.preventDefault();
  deferredPrompt = e;
  showInstallBanner();
});

function showInstallBanner() {
  if (window.matchMedia('(display-mode: standalone)').matches) return;
  if (localStorage.getItem('pwa_dismissed')) return;

  var banner = document.createElement('div');
  banner.id = 'pwa-banner';
  banner.style.cssText = [
    'position:fixed','bottom:0','left:0','right:0','z-index:9999',
    'background:linear-gradient(135deg,#1a1a2e,#16213e)',
    'color:white','padding:16px 20px',
    'display:flex','align-items:center','gap:14px',
    'box-shadow:0 -4px 20px rgba(0,0,0,.3)',
    'font-family:Plus Jakarta Sans,system-ui,Segoe UI,Roboto,sans-serif',
    'animation:slideUp .3s ease'
  ].join(';');

  banner.innerHTML =
    '<img src="/assets/img/logo.jpg" style="width:44px;height:44px;border-radius:10px;flex-shrink:0">' +
    '<div style="flex:1"><div style="font-weight:700;font-size:.95rem">Instalar NuevaExpress</div>' +
    '<div style="font-size:.78rem;opacity:.7;margin-top:2px">Acceso rápido desde tu pantalla de inicio</div></div>' +
    '<button onclick="installPWA()" style="background:#4A90D9;color:white;border:none;border-radius:8px;padding:9px 18px;font-weight:600;font-size:.85rem;cursor:pointer;white-space:nowrap">Instalar</button>' +
    '<button onclick="dismissInstall()" style="background:rgba(255,255,255,.1);color:white;border:none;border-radius:8px;padding:9px 12px;cursor:pointer;font-size:1rem">✕</button>';

  var style = document.createElement('style');
  style.textContent = '@keyframes slideUp{from{transform:translateY(100%)}to{transform:none}}';
  document.head.appendChild(style);
  document.body.appendChild(banner);
}

function installPWA() {
  if (!deferredPrompt) return;
  deferredPrompt.prompt();
  deferredPrompt.userChoice.then(function(result) {
    if (result.outcome === 'accepted') document.getElementById('pwa-banner')?.remove();
    deferredPrompt = null;
  });
}

function dismissInstall() {
  document.getElementById('pwa-banner')?.remove();
  localStorage.setItem('pwa_dismissed', '1');
}

// ── Menú lateral moderno (todos los paneles) ──────────────────
(function() {
  var I = {
    dashboard:'<rect width="7" height="9" x="3" y="3" rx="1.5"/><rect width="7" height="5" x="14" y="3" rx="1.5"/><rect width="7" height="9" x="14" y="12" rx="1.5"/><rect width="7" height="5" x="3" y="16" rx="1.5"/>',
    orders:'<rect x="8" y="2" width="8" height="4" rx="1"/><path d="M16 4h2a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2H6a2 2 0 0 1-2-2V6a2 2 0 0 1 2-2h2"/><path d="M12 11h4"/><path d="M12 16h4"/><path d="M8 11h.01"/><path d="M8 16h.01"/>',
    bag:'<path d="M6 2 3 6v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2V6l-3-4Z"/><path d="M3 6h18"/><path d="M16 10a4 4 0 0 1-8 0"/>',
    tag:'<path d="M12.586 2.586A2 2 0 0 0 11.172 2H4a2 2 0 0 0-2 2v7.172a2 2 0 0 0 .586 1.414l8.704 8.704a2.426 2.426 0 0 0 3.42 0l6.58-6.58a2.426 2.426 0 0 0 0-3.42z"/><circle cx="7.5" cy="7.5" r="1.2" fill="currentColor"/>',
    megaphone:'<path d="m3 11 18-5v12L3 14v-3z"/><path d="M11.6 16.8a3 3 0 1 1-5.8-1.6"/>',
    chart:'<path d="M3 3v18h18"/><path d="M18 17V9"/><path d="M13 17V5"/><path d="M8 17v-3"/>',
    user:'<path d="M19 21v-2a4 4 0 0 0-4-4H9a4 4 0 0 0-4 4v2"/><circle cx="12" cy="7" r="4"/>',
    users:'<path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M22 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/>',
    settings:'<path d="M12.22 2h-.44a2 2 0 0 0-2 2v.18a2 2 0 0 1-1 1.73l-.43.25a2 2 0 0 1-2 0l-.15-.08a2 2 0 0 0-2.73.73l-.22.38a2 2 0 0 0 .73 2.73l.15.1a2 2 0 0 1 1 1.72v.51a2 2 0 0 1-1 1.74l-.15.09a2 2 0 0 0-.73 2.73l.22.38a2 2 0 0 0 2.73.73l.15-.08a2 2 0 0 1 2 0l.43.25a2 2 0 0 1 1 1.73V20a2 2 0 0 0 2 2h.44a2 2 0 0 0 2-2v-.18a2 2 0 0 1 1-1.73l.43-.25a2 2 0 0 1 2 0l.15.08a2 2 0 0 0 2.73-.73l.22-.39a2 2 0 0 0-.73-2.73l-.15-.08a2 2 0 0 1-1-1.74v-.5a2 2 0 0 1 1-1.74l.15-.09a2 2 0 0 0 .73-2.73l-.22-.38a2 2 0 0 0-2.73-.73l-.15.08a2 2 0 0 1-2 0l-.43-.25a2 2 0 0 1-1-1.73V4a2 2 0 0 0-2-2z"/><circle cx="12" cy="12" r="3"/>',
    store:'<path d="M3 9.5 4.5 4h15L21 9.5"/><path d="M3 9.5a3 3 0 0 0 6 0 3 3 0 0 0 6 0 3 3 0 0 0 6 0"/><path d="M5 12v8a1 1 0 0 0 1 1h12a1 1 0 0 0 1-1v-8"/><path d="M10 21v-5h4v5"/>',
    grid:'<rect width="7" height="7" x="3" y="3" rx="1.5"/><rect width="7" height="7" x="14" y="3" rx="1.5"/><rect width="7" height="7" x="14" y="14" rx="1.5"/><rect width="7" height="7" x="3" y="14" rx="1.5"/>',
    map:'<path d="M14.106 5.553a2 2 0 0 0 1.788 0l3.659-1.83A1 1 0 0 1 21 4.619v12.764a1 1 0 0 1-.553.894l-4.553 2.277a2 2 0 0 1-1.788 0l-4.212-2.106a2 2 0 0 0-1.788 0l-3.659 1.83A1 1 0 0 1 3 19.381V6.618a1 1 0 0 1 .553-.894l4.553-2.277a2 2 0 0 1 1.788 0z"/><path d="M15 5.764v15"/><path d="M9 3.236v15"/>',
    search:'<circle cx="11" cy="11" r="8"/><path d="m21 21-4.3-4.3"/>',
    wallet:'<path d="M19 7V4a1 1 0 0 0-1-1H5a2 2 0 0 0 0 4h15a1 1 0 0 1 1 1v4h-3a2 2 0 0 0 0 4h3a1 1 0 0 0 1-1v-2a1 1 0 0 0-1-1"/><path d="M3 5v14a2 2 0 0 0 2 2h15a1 1 0 0 0 1-1v-4"/>',
    bike:'<circle cx="18.5" cy="17.5" r="3.5"/><circle cx="5.5" cy="17.5" r="3.5"/><circle cx="15" cy="5" r="1"/><path d="M12 17.5V14l-3-3 4-3 2 3h2"/>',
    wrench:'<path d="M14.7 6.3a1 1 0 0 0 0 1.4l1.6 1.6a1 1 0 0 0 1.4 0l3.77-3.77a6 6 0 0 1-7.94 7.94l-6.91 6.91a2.12 2.12 0 0 1-3-3l6.91-6.91a6 6 0 0 1 7.94-7.94l-3.76 3.76z"/>',
    box:'<path d="m7.5 4.27 9 5.15"/><path d="M21 8a2 2 0 0 0-1-1.73l-7-4a2 2 0 0 0-2 0l-7 4A2 2 0 0 0 3 8v8a2 2 0 0 0 1 1.73l7 4a2 2 0 0 0 2 0l7-4A2 2 0 0 0 21 16Z"/><path d="m3.3 7 8.7 5 8.7-5"/><path d="M12 22V12"/>',
    plus:'<circle cx="12" cy="12" r="10"/><path d="M8 12h8"/><path d="M12 8v8"/>',
    facebook:'<path d="M18 2h-3a5 5 0 0 0-5 5v3H7v4h3v8h4v-8h3l1-4h-4V7a1 1 0 0 1 1-1h3z"/>',
    tiktok:'<path d="M9 12a4 4 0 1 0 4 4V3c0 2.5 2.5 5 6 5"/>',
    refresh:'<path d="M3 12a9 9 0 0 1 9-9 9.75 9.75 0 0 1 6.74 2.74L21 8"/><path d="M21 3v5h-5"/><path d="M21 12a9 9 0 0 1-9 9 9.75 9.75 0 0 1-6.74-2.74L3 16"/><path d="M8 16H3v5"/>',
    logout:'<path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"/><path d="m16 17 5-5-5-5"/><path d="M21 12H9"/>',
    trash:'<path d="M3 6h18"/><path d="M19 6v14c0 1-1 2-2 2H7c-1 0-2-1-2-2V6"/><path d="M8 6V4c0-1 1-2 2-2h4c1 0 2 1 2 2v2"/>',
    bell:'<path d="M6 8a6 6 0 0 1 12 0c0 7 3 9 3 9H3s3-2 3-9"/><path d="M10.3 21a1.94 1.94 0 0 0 3.4 0"/>',
    chat:'<path d="M21 11.5a8.4 8.4 0 0 1-12 7.6L3 21l1.900-5.700A8.400 8.400 0 1 1 21 11.500z"/>',
    check:'<path d="m5 12.500 4.500 4.500L19 7.500"/>',
    ban:'<circle cx="12" cy="12" r="9"/><path d="m5.700 5.700 12.600 12.600"/>',
    clock:'<circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/>',
    sound:'<path d="M11 5 6 9H3v6h3l5 4z"/><path d="M15.500 8.500a5 5 0 0 1 0 7"/><path d="M18.500 5.500a9 9 0 0 1 0 13"/>',
    menu:'<path d="M4 7h16"/><path d="M4 12h16"/><path d="M4 17h10"/>',
    close:'<path d="M18 6 6 18"/><path d="m6 6 12 12"/>',
    chevron:'<path d="m9 18 6-6-6-6"/>'
  };
  window.NX_ICONS = I;
  function svg(k){ return '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">'+(I[k]||I.chevron)+'</svg>'; }

  function pickIcon(label, raw) {
    var t = label.toLowerCase();
    if (t.indexOf('dashboard') > -1) return 'dashboard';
    if (t.indexOf('pedidos') > -1) return 'orders';
    if (t.indexOf('promoci') > -1) return 'tag';
    if (t.indexOf('notificacion') > -1) return 'bell';
    if (t.indexOf('anuncio') > -1 || t.indexOf('aviso') > -1) return 'megaphone';
    if (t.indexOf('reporte') > -1) return 'chart';
    if (t.indexOf('crear negocio') > -1) return 'plus';
    if (t.indexOf('negocio') > -1 && t.indexOf('pago') > -1) return 'wallet';
    if (t.indexOf('pago') > -1) return 'wallet';
    if (t.indexOf('negocio') > -1) return 'store';
    if (t.indexOf('usuario') > -1) return 'users';
    if (t.indexOf('categor') > -1) return 'grid';
    if (t.indexOf('zona') > -1) return 'map';
    if (t.indexOf('busca') > -1) return 'search';
    if (t.indexOf('entrega') > -1) return 'bike';
    if (t.indexOf('servicio') > -1) return 'wrench';
    if (t.indexOf('producto') > -1) return raw.indexOf('📦') > -1 ? 'box' : 'bag';
    if (t.indexOf('facebook') > -1) return 'facebook';
    if (t.indexOf('actualiz') > -1) return 'refresh';
    if (t.indexOf('reset') > -1) return 'trash';
    if (t.indexOf('salir') > -1 || t.indexOf('cerrar') > -1) return 'logout';
    if (t.indexOf('perfil') > -1) {
      if (raw.indexOf('⚙') > -1) return 'settings';
      if (raw.indexOf('🏪') > -1) return 'store';
      return 'user';
    }
    return 'chevron';
  }

  function cleanLabel(raw) {
    return raw.replace(/^[^A-Za-zÁÉÍÓÚÑáéíóúñ0-9]+/, '').trim();
  }

  var ROLE = { cliente:'Cliente', negocio:'Negocio', repartidor:'Repartidor', admin:'Administrador' };

  function enhance() {
    var sb = document.querySelector('.sidebar');
    if (!sb || sb.classList.contains('sb-v2')) return;
    sb.classList.add('sb-v2');
    var user = {};
    try { user = JSON.parse(localStorage.getItem('nuevaexpress_user') || '{}'); } catch(e) {}

    // ── Encabezado ──
    var head = sb.querySelector('.sidebar-logo');
    if (head) {
      var logo = head.querySelector('.logo');
      var nameEl = null;
      Array.prototype.forEach.call(head.children, function(c){ if (!nameEl && c !== logo && c.tagName === 'DIV') nameEl = c; });
      if (logo) {
        var close = document.createElement('button');
        close.type = 'button'; close.className = 'sb-close'; close.setAttribute('aria-label','Cerrar menú');
        close.innerHTML = svg('close');
        close.onclick = function(){ if (typeof window.toggleSidebar === 'function') window.toggleSidebar(); else sb.classList.remove('open'); };
        var brand = document.createElement('div');
        brand.className = 'sb-brand';
        head.insertBefore(brand, logo);
        brand.appendChild(logo);
        brand.appendChild(close);
      }
      var roleTxt = ROLE[user.role] || '';
      var card = document.createElement('div');
      card.className = 'sb-user';
      var av = document.createElement('div'); av.className = 'sb-avatar';
      var meta = document.createElement('div'); meta.className = 'sb-meta';
      if (!nameEl) { nameEl = document.createElement('div'); }
      nameEl.removeAttribute('style');
      nameEl.classList.add('sb-name');
      if (!nameEl.id && user.name && nameEl.textContent.trim() === roleTxt) nameEl.textContent = user.name;
      var role = document.createElement('div'); role.className = 'sb-role'; role.textContent = roleTxt || 'NuevaExpress';
      meta.appendChild(nameEl); meta.appendChild(role);
      card.appendChild(av); card.appendChild(meta);
      var quick = document.createElement('div'); quick.className = 'sb-quick';
      card.appendChild(quick);
      head.appendChild(card);
      function syncAvatar(){
        var n = (nameEl.textContent || user.name || 'N').trim();
        av.textContent = (n.charAt(0) || 'N').toUpperCase();
      }
      syncAvatar();
      try { new MutationObserver(syncAvatar).observe(nameEl, { childList:true, characterData:true, subtree:true }); } catch(e) {}
    }

    // ── Navegación ──
    var nav = sb.querySelector('.sidebar-nav');
    if (nav) {
      var here = (location.pathname.split('/').pop() || 'index.html').toLowerCase();
      var foot = document.createElement('ul');
      foot.className = 'sidebar-nav sb-foot';
      Array.prototype.slice.call(nav.querySelectorAll(':scope > li')).forEach(function(li){
        var a = li.querySelector('a');
        if (!a) return;
        ['marginTop','paddingTop','borderTop'].forEach(function(p){ li.style[p] = ''; });
        var raw = a.textContent;
        var label = cleanLabel(raw);
        var key = pickIcon(label, raw);
        a.removeAttribute('style');
        a.innerHTML = '<span class="sb-ic">'+svg(key)+'</span><span class="sb-label"></span>';
        a.querySelector('.sb-label').textContent = label;
        var href = (a.getAttribute('href') || '').split('?')[0].split('/').pop().toLowerCase();
        if (href && href !== '#' && href === here) a.classList.add('active');
        var oc = a.getAttribute('onclick') || '';
        if (key === 'logout' || oc.indexOf('doLogout') > -1) { a.classList.add('sb-danger'); foot.appendChild(li); }
        else if (key === 'trash' || oc.indexOf('openReset') > -1) { a.classList.add('sb-danger','sb-muted'); foot.appendChild(li); }
        else if (a.id === 'updateAppBtn') { foot.insertBefore(li, foot.firstChild); }
      });
      if (foot.children.length) nav.parentNode.insertBefore(foot, nav.nextSibling);
      if (!nav.querySelector('li')) nav.style.display = 'none';
    }

    // ── Botón hamburguesa ──
    var mb = document.querySelector('.mobile-menu-btn');
    if (mb) { mb.innerHTML = svg('menu'); mb.setAttribute('aria-label','Abrir menú'); }
    function syncOpen(){ document.body.classList.toggle('sb-open', sb.classList.contains('open')); }
    try { new MutationObserver(syncOpen).observe(sb, { attributes:true, attributeFilter:['class'] }); } catch(e) {}
    sb.addEventListener('click', function(e){
      var a = e.target.closest && e.target.closest('.sidebar-nav a');
      if (a && sb.classList.contains('open') && a.getAttribute('href') && a.getAttribute('href') !== '#' && a.target !== '_blank') {
        sb.classList.remove('open');
        var o = document.querySelector('.sidebar-overlay'); if (o) o.classList.remove('open');
      }
    });
  }
  window.nxEnhanceSidebar = enhance;
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', enhance);
  else enhance();
})();

function _nxEsc(s){ return String(s==null?'':s).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;'); }
// ── Avisos (campanita): lista, permisos de este dispositivo y sonido ──────────
(function() {
  var _open = null, _data = { notifications: [], unread: 0 }, _ctx = null, _busy = false;

  function getToken() { try { return localStorage.getItem('nuevaexpress_token'); } catch (e) { return null; } }
  function store(k, v) { try { if (v === undefined) return localStorage.getItem(k); localStorage.setItem(k, v); } catch (e) { return null; } }
  function api(path, method, body) {
    return fetch('/api/' + path, { method: method || 'GET', headers: Object.assign({ Authorization: 'Bearer ' + getToken() }, body ? { 'Content-Type': 'application/json' } : {}), body: body ? JSON.stringify(body) : undefined }).then(function (r) { return r.json(); });
  }
  function svg(k) { var I = window.NX_ICONS || {}; return '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' + (I[k] || I.bell || '') + '</svg>'; }
  // Los títulos traen un emoji al inicio; aquí lo reemplaza el ícono
  function clean(t) { var s = String(t || '').replace(/^[^A-Za-zÁÉÍÓÚÑáéíóúñ0-9¡¿#"]+/, ''); return s || String(t || ''); }
  function timeAgo(d) {
    var s = Math.floor((Date.now() - new Date(String(d).replace(' ', 'T'))) / 1000);
    if (s < 60) return 'Ahora'; if (s < 3600) return 'Hace ' + Math.floor(s / 60) + ' min'; if (s < 86400) return 'Hace ' + Math.floor(s / 3600) + ' h';
    var n = Math.floor(s / 86400); return n === 1 ? 'Ayer' : 'Hace ' + n + ' días';
  }
  function getUrl(n) { try { var d = n.data ? (typeof n.data === 'string' ? JSON.parse(n.data) : n.data) : {}; return typeof d.url === 'string' && /^\/(?!\/)/.test(d.url) ? d.url : null; } catch (e) { return null; } }
  var KIND = { new_order: ['bag', 'am'], new_delivery: ['bike', 'am'], order_ready: ['box', 'gr'], order_update: ['box', 'bl'], new_message: ['chat', 'bl'], promotion: ['tag', 'vi'], total_updated: ['wallet', 'gr'], admin_aviso: ['megaphone', 'vi'], anuncio: ['megaphone', 'vi'], order_cancelled: ['ban', 'rd'], reminder_accept: ['clock', 'am'], new_rider: ['bike', 'vi'], admin_order: ['bag', 'am'], new_business: ['bag', 'vi'] };
  function kind(n) { return KIND[n.type] || ['bell', 'bl']; }

  // ── Sonido ──
  // El navegador solo deja sonar después de que la persona toca la página al menos una vez
  function soundOn() { return store('nx_sonido') !== '0'; }
  function unlock() { try { _ctx = _ctx || new (window.AudioContext || window.webkitAudioContext)(); if (_ctx.state === 'suspended') _ctx.resume(); } catch (e) {} }
  ['pointerdown', 'keydown'].forEach(function (k) { document.addEventListener(k, unlock, { passive: true }); });
  function ring(times) {
    unlock(); if (!_ctx) return;
    var play = function () {
      var t0 = _ctx.currentTime + 0.02;
      for (var r = 0; r < (times || 1); r++) [[0, 784], [0.16, 988], [0.32, 1319], [0.62, 1319]].forEach(function (x) {
        var o = _ctx.createOscillator(), g = _ctx.createGain(), t = t0 + r * 1.35 + x[0];
        o.type = 'triangle'; o.frequency.value = x[1]; g.gain.setValueAtTime(0, t); g.gain.linearRampToValueAtTime(0.4, t + 0.015); g.gain.exponentialRampToValueAtTime(0.001, t + 0.42);
        o.connect(g).connect(_ctx.destination); o.start(t); o.stop(t + 0.45);
      });
      window._nxRings = (window._nxRings || 0) + 1;
    };
    if (_ctx.state === 'suspended') _ctx.resume().then(play).catch(function () {}); else play();
  }

  // ── Aviso en pantalla cuando la app está abierta ──
  function banner(n) {
    var w = document.getElementById('nxBanners'); if (!w) { w = document.createElement('div'); w.id = 'nxBanners'; w.setAttribute('role', 'alert'); document.body.appendChild(w); }
    var k = kind(n), b = document.createElement('button'); b.type = 'button'; b.className = 'nxa-ban';
    b.innerHTML = '<span class="nxa-ic ' + k[1] + '">' + svg(k[0]) + '</span><span class="nxa-tx"><b>' + _nxEsc(clean(n.title)) + '</b><small>' + _nxEsc(n.message) + '</small></span>';
    b.onclick = function () { b.remove(); openItem(n); };
    w.appendChild(b); while (w.children.length > 3) w.firstChild.remove(); setTimeout(function () { b.remove(); }, 9000);
  }

  // Contador en el ícono de la app instalada
  function appBadge(n) {
    try { if ('setAppBadge' in navigator) (n > 0 ? navigator.setAppBadge(n) : navigator.clearAppBadge()).catch(function () {}); } catch (e) {}
    if (n === _badge || !('caches' in window)) return; _badge = n;
    try { caches.open('nx-badge').then(function (c) { return n > 0 ? c.put('/nx-badge', new Response(String(n))) : c.delete('/nx-badge'); }).catch(function () {}); } catch (e) {}
    if (!n) tray().then(function (L) { L.forEach(function (x) { x.close(); }); }); // todo atendido: se limpia la barra y el punto del ícono
  }
  var _badge = null;
  // Notificaciones de NuevaExpress que siguen en la barra del teléfono
  async function tray() {
    try { var R = await navigator.serviceWorker.getRegistrations(), L = []; for (var i = 0; i < R.length; i++) L = L.concat(await R[i].getNotifications()); return L; } catch (e) { return []; }
  }
  // En Android el ícono se marca solo mientras haya una notificación en la barra. Si la persona sale de la app instalada
  // y dejó algo urgente sin atender, queda un recordatorio en silencio para que el ícono siga marcado.
  function urgentList() {
    return (_data.notifications || []).filter(function (n) { return !+n.is_read && ['new_order', 'reminder_accept', 'new_delivery', 'order_ready', 'admin_order', 'new_rider', 'new_business'].indexOf(n.type) >= 0 && Date.now() - new Date(String(n.created_at).replace(' ', 'T')) < 86400000; });
  }
  async function remind() {
    if (!document.hidden || !/Android/i.test(navigator.userAgent) || !matchMedia('(display-mode: standalone)').matches || !NXPush.active) return;
    var U = urgentList(); if (!U.length || (await tray()).length) return;
    var r = await navigator.serviceWorker.getRegistration('/push/'); if (!r) return;
    r.showNotification(U.length === 1 ? 'Tienes 1 pendiente' : 'Tienes ' + U.length + ' pendientes', { body: clean(U[0].title) + (U.length > 1 ? ' y ' + (U.length - 1) + ' más' : ''), icon: '/assets/img/icon-192.png', tag: 'nx-pendientes', silent: true, data: { url: getUrl(U[0]) || '/' } }).catch(function () {});
  }

  function paint() {
    var u = _data.unread || 0, t = u > 99 ? '99+' : String(u);
    ['nx-badge', 'cxBadge', 'nxTopBadge'].forEach(function (id) { var b = document.getElementById(id); if (b) { b.textContent = t; b.style.display = u > 0 ? 'flex' : 'none'; } });
    appBadge(u);
  }
  async function load() {
    if (!getToken() || _busy) return; _busy = true;
    try {
      var r = await api('notifications'); if (!r.success) return;
      _data = r.data; paint(); if (_badge && !urgentList().length) tray().then(function (L) { L.forEach(function (x) { if (x.tag === 'nx-pendientes') x.close(); }); }); if (_open) lists();
      var uid = nxCurrentUser().id, last = 0, L = _data.notifications || []; L.forEach(function (n) { last = Math.max(last, +n.id); });
      var prev = null; try { prev = sessionStorage.getItem('nx_ultimo_' + uid); sessionStorage.setItem('nx_ultimo_' + uid, String(Math.max(last, +prev || 0))); } catch (e) {}
      if (prev === null) return;
      var nw = L.filter(function (n) { return +n.id > +prev && !+n.is_read; }); if (!nw.length) return;
      var urgent = nw.some(function (n) { return n.type === 'new_order' || n.type === 'admin_order' || n.type === 'new_delivery' || n.type === 'reminder_accept'; });
      if (soundOn()) { ring(urgent ? 3 : 1); if (navigator.vibrate) try { navigator.vibrate(urgent ? [300, 150, 300, 150, 300] : [200]); } catch (e) {} }
      nw.slice(0, 3).reverse().forEach(banner);
      ['nx-bell', 'cxBell', 'nxTopBell'].forEach(function (id) { var b = document.getElementById(id); if (b) { b.classList.remove('nxa-ring'); void b.offsetWidth; b.classList.add('nxa-ring'); } });
      window.dispatchEvent(new CustomEvent('nx:aviso', { detail: nw }));
    } catch (e) {} finally { _busy = false; }
  }
  window.nxLoadAvisos = load;

  async function openItem(n) {
    var url = getUrl(n);
    if (!+n.is_read) { try { await api('notifications/' + n.id, 'PUT'); } catch (e) {} }
    close(); if (url) location.href = url; else load();
  }

  // ── Panel ──
  function item(n, pend) {
    var k = kind(n);
    return '<div class="nxa-row"><button type="button" class="nxa-go" data-id="' + n.id + '"><span class="nxa-ic ' + (pend ? k[1] : 'off') + '">' + svg(k[0]) + '</span><span class="nxa-tx"><b>' + _nxEsc(clean(n.title)) + '</b><small>' + _nxEsc(n.message) + '</small><small class="h">' + timeAgo(n.created_at) + '</small></span></button>' + (pend ? '<button type="button" class="nxa-ok" data-ok="' + n.id + '" aria-label="Marcar como atendido" title="Atendido">' + svg('check') + '</button>' : '') + '</div>';
  }
  function lists() {
    var L = _data.notifications || [], p = L.filter(function (n) { return !+n.is_read; }), o = L.filter(function (n) { return +n.is_read; }).slice(0, 15);
    _open.querySelector('#nxaP').innerHTML = p.length ? '<h3>Por atender' + (p.length > 1 ? '<button type="button" class="nxa-lk" data-ok="0">Marcar todo</button>' : '') + '</h3>' + p.map(function (n) { return item(n, 1); }).join('') : '<p class="nxa-no">No tienes avisos por atender.</p>';
    _open.querySelector('#nxaO').innerHTML = o.length ? '<h3>Atendidos<button type="button" class="nxa-lk red" data-del>Borrar todo</button></h3>' + o.map(function (n) { return item(n, 0); }).join('') : '';
  }
  function sw(id, on, t, s, dis) { return '<label class="nxa-sw"><input type="checkbox" role="switch" id="' + id + '"' + (on ? ' checked' : '') + (dis ? ' disabled' : '') + '><i></i><span><b>' + t + '</b><small>' + s + '</small></span></label>'; }
  async function options() {
    var st = await NXPush.status(); if (!_open) return; var bz = NXPush.busy;
    _open.querySelector('#nxaD').innerHTML = '<h3>En este dispositivo</h3>' + sw('nxaS', soundOn(), 'Sonido', 'Suena mientras tengas la app abierta') +
      (st.no ? '<div class="nxa-note">' + svg('bell') + '<span>' + _nxEsc(st.no) + '</span></div>' : sw('nxaN', st.on && !bz, 'Notificaciones', bz ? 'Activando…' : 'Llegan aunque tengas la app cerrada', !!bz)) +
      (!st.no && (bz || (!st.on && NXPush.error)) ? '<div class="nxa-note' + (bz ? '' : ' bad') + '" role="status">' + svg('bell') + '<span>' + _nxEsc(bz || NXPush.error) + '</span></div>' : !st.no && !st.on ? '<div class="nxa-note">' + svg('bell') + '<span>' + (nxCurrentUser().role === 'repartidor' ? 'Actívalas para enterarte de cada pedido aunque tengas la app cerrada.' : 'Actívalas para no perderte ningún aviso con la app cerrada.') + '</span></div>' : '');
    _open.querySelector('#nxaT2').hidden = !st.on || !!st.alt || !!bz;
  }
  function close() { if (!_open) return; var d = _open; _open = null; d.classList.remove('in'); document.body.style.overflow = ''; setTimeout(function () { d.remove(); }, 180); if (d._back && d._back.focus) d._back.focus(); }
  function open() {
    if (_open || !getToken()) return;
    var d = document.createElement('div'); d.id = 'nxAvisos'; d._back = document.activeElement;
    d.innerHTML = '<div class="nxa-box" role="dialog" aria-modal="true" aria-label="Avisos" tabindex="-1"><header><h2>Avisos</h2><button type="button" class="nxa-x" data-x aria-label="Cerrar">' + svg('close') + '</button></header><div class="nxa-body"><section id="nxaP"></section><section id="nxaD"></section><section id="nxaO"></section></div><footer><button type="button" data-t>' + svg('sound') + 'Probar sonido</button><button type="button" id="nxaT2" data-t2 hidden>' + svg('bell') + 'Probar notificación</button></footer></div>';
    document.body.appendChild(d); document.body.style.overflow = 'hidden'; _open = d; lists(); options(); if (NXPush.ready) NXPush.ready.then(function () { if (_open === d && !NXPush.busy) options(); }); load(); void d.offsetWidth; d.classList.add('in'); d.firstChild.focus();
    var sb = document.querySelector('.sidebar.open'); if (sb && typeof window.toggleSidebar === 'function') window.toggleSidebar();
    d.addEventListener('keydown', function (e) { if (e.key === 'Escape') close(); });
    d.addEventListener('click', async function (e) {
      if (e.target === d) return close();
      var b = e.target.closest('button'); if (!b) return;
      if ('x' in b.dataset) return close();
      if ('t' in b.dataset) return ring(1);
      if ('t2' in b.dataset) {
        b.disabled = true;
        try { var r = await api('push/test', 'POST', {}); nxToast(r.success ? 'Enviada. Debe aparecer en unos segundos.' : (r.message || 'No se pudo enviar'), !r.success); } catch (x) { nxToast('Sin conexión. Intenta de nuevo.', 1); }
        b.disabled = false; return;
      }
      if (b.dataset.id) { var n = (_data.notifications || []).find(function (x) { return String(x.id) === b.dataset.id; }); if (n) openItem(n); return; }
      if (b.dataset.ok != null) { b.disabled = true; try { await api('notifications' + (b.dataset.ok === '0' ? '' : '/' + b.dataset.ok), 'PUT'); } catch (x) {} return load(); }
      if ('del' in b.dataset) { if (b.dataset.sure) { try { await api('notifications/leidas', 'DELETE'); } catch (x) {} return load(); } b.dataset.sure = '1'; b.textContent = '¿Seguro? Borrar'; }
    });
    d.addEventListener('change', async function (e) {
      if (e.target.id === 'nxaS') { store('nx_sonido', e.target.checked ? '1' : '0'); if (e.target.checked) ring(1); }
      if (e.target.id === 'nxaN') {
        var want = e.target.checked; e.target.disabled = true;
        // El interruptor se enciende hasta que el dispositivo queda registrado, no antes
        try { if (want) { NXPush.busy = 'Un momento…'; await NXPush.on(function (m) { NXPush.busy = m; options(); }); NXPush.busy = ''; nxToast('Notificaciones activadas en este dispositivo'); } else { await NXPush.off(); nxToast('Notificaciones desactivadas en este dispositivo'); } }
        catch (x) { NXPush.error = x && x.message ? x.message : 'No se pudo cambiar'; nxToast(NXPush.error, 1); }
        NXPush.busy = ''; options();
      }
    });
  }
  window.nxOpenAvisos = open;

  // ── Botones de campana ──
  function initBell() {
    if (!getToken()) return;
    var head = document.querySelector('.sidebar-logo');
    if (head && !document.getElementById('nx-bell')) {
      if (window.nxEnhanceSidebar) window.nxEnhanceSidebar();
      var row = head.querySelector('.sb-quick'); if (!row) { row = document.createElement('div'); row.className = 'sb-quick'; head.appendChild(row); }
      var bell = document.createElement('button'); bell.id = 'nx-bell'; bell.className = 'sb-qbtn'; bell.type = 'button'; bell.title = 'Avisos'; bell.setAttribute('aria-label', 'Avisos'); bell.onclick = open;
      bell.innerHTML = svg('bell') + '<span id="nx-badge" class="sb-badge" style="display:none">0</span>'; row.appendChild(bell);
      if (nxCurrentUser().role === 'cliente') [
        { href: '/cliente/perfil.html', title: 'Mi Perfil', icon: 'user', cls: '' },
        { href: 'https://www.facebook.com/share/18Fbqca6CW/', title: 'Facebook', icon: 'facebook', cls: ' sb-qbtn--fb', ext: true },
        { href: 'https://www.tiktok.com/@nuevaexpress', title: 'TikTok', icon: 'tiktok', cls: ' sb-qbtn--tt', ext: true }
      ].forEach(function (q) { var a = document.createElement('a'); a.href = q.href; a.title = q.title; a.className = 'sb-qbtn' + q.cls; if (q.ext) { a.target = '_blank'; a.rel = 'noopener'; } a.innerHTML = svg(q.icon); row.appendChild(a); });
      // Paneles sin barra superior en el celular (administrador): campana fija arriba
      if (!document.querySelector('.cx-top')) { var t = document.createElement('button'); t.id = 'nxTopBell'; t.type = 'button'; t.className = 'no-print'; t.setAttribute('aria-label', 'Avisos'); t.innerHTML = svg('bell') + '<span id="nxTopBadge" class="sb-badge" style="display:none">0</span>'; t.onclick = open; document.body.appendChild(t); }
      paint();
    }
  }
  function start() {
    initBell(); if (!getToken()) { appBadge(0); return; }
    load(); setInterval(function () { if (!document.hidden) load(); }, 10000);
    // La espera evita el recordatorio al pasar de una página a otra dentro de la app
    document.addEventListener('visibilitychange', function () { if (!document.hidden) load(); else setTimeout(function () { remind().catch(function () {}); }, 1500); });
    // La notificación llegó a este dispositivo: se consulta de inmediato, sin esperar los 10 segundos
    if ('serviceWorker' in navigator) navigator.serviceWorker.addEventListener('message', function (e) { if (e.data && e.data.type === 'NX_PUSH') load(); });
  }

  var css = document.createElement('style');
  css.textContent = '#nxAvisos{position:fixed;inset:0;z-index:3200;display:flex;align-items:center;justify-content:center;padding:14px;background:rgba(15,23,42,.5);opacity:0;transition:opacity .18s;font-family:"Plus Jakarta Sans",system-ui,"Segoe UI",Roboto,sans-serif;color:#0f172a}#nxAvisos.in{opacity:1}#nxAvisos *{box-sizing:border-box}' +
    '.nxa-box{width:100%;max-width:460px;max-height:min(88vh,760px);max-height:min(88dvh,760px);display:flex;flex-direction:column;background:#fff;border-radius:24px;overflow:hidden;box-shadow:0 30px 70px -20px rgba(15,23,42,.55);outline:0;transform:translateY(10px);transition:transform .18s}#nxAvisos.in .nxa-box{transform:none}' +
    '.nxa-box header{display:flex;align-items:center;justify-content:space-between;padding:18px 14px 10px 22px}.nxa-box h2{margin:0;font-size:1.3rem;font-weight:800;letter-spacing:-.02em}.nxa-x{width:44px;height:44px;border:0;border-radius:14px;background:none;color:#475569;cursor:pointer;display:grid;place-items:center}.nxa-x:hover{background:#f1f5f9}.nxa-x svg{width:22px;height:22px}' +
    '.nxa-body{overflow-y:auto;overscroll-behavior:contain;padding:0 22px 12px;flex:1}.nxa-body h3{display:flex;align-items:center;justify-content:space-between;margin:16px 0 4px;font-size:.92rem;font-weight:800;min-height:32px}.nxa-lk{border:0;background:none;color:#2563b8;font:700 .84rem inherit;font-family:inherit;padding:8px 0 8px 12px;cursor:pointer}.nxa-lk.red{color:#b91c1c}.nxa-no{text-align:center;color:#64748b;padding:22px 0 10px;margin:0}' +
    '.nxa-row{display:flex;align-items:center;border-bottom:1px solid #eef1f6}.nxa-row:last-child{border:0}.nxa-go{flex:1;min-width:0;display:flex;gap:13px;align-items:flex-start;padding:12px 0;border:0;background:none;text-align:left;font:inherit;color:inherit;cursor:pointer}.nxa-tx{min-width:0;flex:1}.nxa-tx b{display:block;font-weight:700;font-size:.95rem;line-height:1.3;overflow-wrap:anywhere}.nxa-tx small{display:block;font-size:.84rem;color:#526077;line-height:1.4;margin-top:2px;overflow-wrap:anywhere}.nxa-tx small.h{font-size:.78rem}.nxa-tx small:not(.h){white-space:pre-line}' +
    '.nxa-ic{width:42px;height:42px;border-radius:50%;display:grid;place-items:center;flex:none}.nxa-ic svg{width:21px;height:21px}.nxa-ic.bl{background:#e3effc;color:#2563b8}.nxa-ic.am{background:#fdebc8;color:#8a4b00}.nxa-ic.gr{background:#d9f5e5;color:#0f6b3d}.nxa-ic.vi{background:#ece7fd;color:#5b3cc4}.nxa-ic.rd{background:#fde4e4;color:#b91c1c}.nxa-ic.off{background:#eef2f7;color:#64748b}' +
    '.nxa-ok{width:46px;height:46px;border:0;border-radius:14px;background:none;color:#475569;cursor:pointer;display:grid;place-items:center;flex:none}.nxa-ok:hover{background:#d9f5e5;color:#0f6b3d}.nxa-ok svg{width:22px;height:22px}' +
    '.nxa-sw{display:flex;gap:14px;align-items:flex-start;padding:9px 0;cursor:pointer;position:relative}.nxa-sw input{position:absolute;opacity:0;width:50px;height:30px;margin:0}.nxa-sw i{width:50px;height:30px;border-radius:15px;background:#c5cfdb;flex:none;position:relative;transition:background .15s}.nxa-sw i::after{content:"";position:absolute;top:3px;left:3px;width:24px;height:24px;border-radius:50%;background:#fff;box-shadow:0 1px 3px rgba(15,23,42,.3);transition:transform .15s}.nxa-sw input:checked+i{background:#17864f}.nxa-sw input:checked+i::after{transform:translateX(20px)}.nxa-sw input:disabled+i{opacity:.55}.nxa-sw input:focus-visible+i{outline:3px solid #2563b8;outline-offset:2px}.nxa-sw b{display:block;font-weight:700;font-size:.95rem}.nxa-sw small{display:block;font-size:.84rem;color:#526077;margin-top:1px}' +
    '.nxa-note{display:flex;gap:10px;margin:6px 0 4px;padding:12px 14px;border-radius:14px;background:#e3effc;color:#1c4a86;font-size:.86rem;line-height:1.4}.nxa-note.bad{background:#fde4e4;color:#8f1717}.nxa-note svg{width:20px;height:20px;flex:none}' +
    '.nxa-box footer{display:flex;gap:10px;padding:14px 22px calc(16px + env(safe-area-inset-bottom));border-top:1px solid #e6ebf2}.nxa-box footer button{flex:1;min-width:0;min-height:48px;display:flex;align-items:center;justify-content:center;gap:8px;border:1px solid #d5dde8;border-radius:14px;background:#fff;color:#0f172a;font:700 .86rem inherit;font-family:inherit;cursor:pointer}.nxa-box footer button[hidden]{display:none}.nxa-box footer button:disabled{opacity:.5}.nxa-box footer svg{width:20px;height:20px;flex:none}@media(max-width:380px){.nxa-box footer svg{display:none}.nxa-body,.nxa-box footer{padding-left:16px;padding-right:16px}}' +
    '#nxBanners{position:fixed;left:12px;right:12px;top:calc(12px + env(safe-area-inset-top));z-index:3300;display:grid;gap:8px;max-width:460px;margin:0 auto;font-family:"Plus Jakarta Sans",system-ui,sans-serif;pointer-events:none}.nxa-ban{pointer-events:auto;display:flex;gap:13px;align-items:flex-start;width:100%;padding:13px 15px;border:0;border-radius:18px;background:#fff;color:#0f172a;text-align:left;font:inherit;box-shadow:0 18px 40px -14px rgba(15,23,42,.55),0 0 0 1px rgba(15,23,42,.06);cursor:pointer}' +
    '#nxTopBell{display:none;position:fixed;top:12px;right:12px;z-index:190;width:42px;height:42px;border-radius:12px;background:#fff;border:1px solid #e8ebf0;color:#1e293b;align-items:center;justify-content:center;cursor:pointer;box-shadow:0 6px 18px -8px rgba(15,23,42,.35)}#nxTopBell svg{width:21px;height:21px}@media(max-width:768px){#nxTopBell{display:inline-flex}}@media print{#nxTopBell,#nxAvisos,#nxBanners{display:none!important}}' +
    '@keyframes nxaRing{0%,100%{transform:none}15%,45%{transform:rotate(14deg)}30%,60%{transform:rotate(-14deg)}75%{transform:rotate(6deg)}}@media(prefers-reduced-motion:no-preference){.nxa-ring svg{animation:nxaRing .9s ease}}';
  document.head.appendChild(css);

  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', start); else setTimeout(start, 300);
})();
// Mensaje corto en pantalla
function nxToast(m, bad) {
  var d = document.createElement('div'); d.setAttribute('role', 'status'); d.textContent = m;
  d.style.cssText = 'position:fixed;left:50%;transform:translateX(-50%);bottom:calc(92px + env(safe-area-inset-bottom));z-index:3400;max-width:calc(100vw - 32px);width:max-content;padding:12px 18px;border-radius:14px;color:#fff;font:600 .9rem "Plus Jakarta Sans",system-ui,sans-serif;box-shadow:0 14px 30px -12px rgba(15,23,42,.6);background:' + (bad ? '#b91c1c' : '#0f172a');
  document.body.appendChild(d); setTimeout(function () { d.remove(); }, bad ? 5000 : 3200);
}
// ── Sistema de actualización de app ─────────────────────────
(function() {
  var APP_VERSION = '1.0.24'; // Incrementar en cada deploy importante
  var stored = localStorage.getItem('nx_app_version');

  function forceUpdateFn() {
    // No desregistrar el service worker: es el de OneSignal y borrarlo
    // elimina la suscripción push del dispositivo. Solo pedir actualización.
    if ('serviceWorker' in navigator) {
      navigator.serviceWorker.getRegistrations().then(function(regs) {
        regs.forEach(function(r){ try { r.update(); } catch (e) {} });
      });
    }
    // Limpiar cache del navegador
    if ('caches' in window) {
      caches.keys().then(function(names) {
        names.forEach(function(n){ caches.delete(n); });
      });
    }
    localStorage.setItem('nx_app_version', APP_VERSION);
    window.location.reload(true);
  }
  window.forceUpdate = forceUpdateFn;

  // Marcar botón en rojo si hay versión nueva
  function setUpdateState(btn, pending) {
    if (!btn) return;
    btn.classList.toggle('sb-has-update', !!pending);
    btn.removeAttribute('style');
    var label = btn.querySelector('.sb-label');
    var txt = pending ? 'Nueva versión' : 'Actualizar app';
    if (label) label.textContent = txt; else btn.textContent = txt;
  }
  function checkVersion() {
    var btn = document.getElementById('updateAppBtn');
    if (!btn) return;
    setUpdateState(btn, !stored || stored !== APP_VERSION);
  }

  // Escuchar mensaje del SW cuando hay nueva versión
  if ('serviceWorker' in navigator) {
    navigator.serviceWorker.addEventListener('message', function(e) {
      if (e.data && e.data.type === 'SW_UPDATED') {
        localStorage.removeItem('nx_app_version');
        setUpdateState(document.getElementById('updateAppBtn'), true);
      }
    });
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', checkVersion);
  } else {
    setTimeout(checkVersion, 600);
  }
})();

// ── Admin viendo como otro usuario: barra para volver ─────────
(function () {
  var raw = null;
  try { raw = localStorage.getItem('nx_admin_backup'); } catch (e) {}
  if (!raw) return;
  var bk; try { bk = JSON.parse(raw); } catch (e) { return; }
  var cur = {}; try { cur = JSON.parse(localStorage.getItem('nuevaexpress_user') || '{}'); } catch (e) {}
  if (!bk || !bk.token || !cur.role || !localStorage.getItem('nuevaexpress_token') || cur.role === 'admin') { if (cur.role === 'admin') try { localStorage.removeItem('nx_admin_backup'); } catch (e) {} return; }

  function goBack() {
    var tok = localStorage.getItem('nuevaexpress_token');
    // Cerrar la sesión temporal del negocio
    try { fetch('/api/auth/logout', { method: 'POST', headers: { Authorization: 'Bearer ' + tok } }); } catch (e) {}
    localStorage.setItem('nuevaexpress_token', bk.token);
    if (bk.user) localStorage.setItem('nuevaexpress_user', bk.user);
    localStorage.removeItem('nx_admin_backup');
    window.location.href = bk.back || '/admin/negocios.html';
  }
  window.nxBackToAdmin = goBack;

  function show() {
    if (document.getElementById('nxImpBar')) return;
    var bar = document.createElement('div');
    bar.id = 'nxImpBar';
    bar.style.cssText = 'position:fixed;left:0;right:0;margin:0 auto;width:max-content;bottom:calc(76px + env(safe-area-inset-bottom));z-index:3000;display:flex;align-items:center;gap:10px;padding:8px 8px 8px 14px;border-radius:999px;background:#0f172a;color:#fff;box-shadow:0 14px 30px -12px rgba(15,23,42,.7);font:600 .8rem "Plus Jakarta Sans",system-ui,sans-serif;max-width:calc(100vw - 24px)';
    var name = String(cur.name || 'usuario').replace(/[<>&"]/g, '');
    bar.innerHTML = '<span style="white-space:nowrap;overflow:hidden;text-overflow:ellipsis">Viendo como <b>' + name + '</b></span>' +
      '<button type="button" style="flex-shrink:0;height:32px;padding:0 14px;border:0;border-radius:999px;background:#fff;color:#0f172a;font:800 .78rem inherit;font-family:inherit;cursor:pointer">Volver al admin</button>';
    bar.querySelector('button').onclick = goBack;
    document.body.appendChild(bar);
  }
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', show); else show();
})();
