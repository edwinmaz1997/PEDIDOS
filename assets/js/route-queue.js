// ============================================================
// Cola de entregas del repartidor — aviso discreto para cliente y negocio
// No muestra quién es el repartidor, solo cuántos pedidos lleva en ruta.
// ============================================================
(function () {
  var ACTIVE = ['aceptado', 'en_preparacion', 'listo', 'en_camino'];

  function tok() { try { return localStorage.getItem('nuevaexpress_token'); } catch (e) { return null; } }

  async function fetchQueue(ids) {
    ids = (ids || []).filter(Boolean);
    if (!ids.length) return {};
    try {
      var r = await fetch('/api/orders/route-queue?ids=' + ids.join(','), { headers: { Authorization: 'Bearer ' + tok() } });
      var d = await r.json();
      return (d && d.success && d.data) ? d.data : {};
    } catch (e) { return {}; }
  }

  function plural(n, a, b) { return n + ' ' + (n === 1 ? a : b); }

  function kmEta(q, kmKey) {
    var parts = [];
    var km = q[kmKey];
    if (km != null && km > 0) parts.push('~' + (km < 10 ? km.toFixed(1) : Math.round(km)) + ' km de recorrido');
    if (q.eta_min != null && kmKey === 'km_to_this') parts.push('llegada estimada ' + q.eta_min + '–' + q.eta_max + ' min');
    return parts.join(' · ');
  }

  var ICON = '<svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="6" cy="17" r="3"/><circle cx="18" cy="17" r="3"/><path d="M9 17h6l-3-7H8"/><path d="M15 6h2l3 6"/></svg>';
  var ROUTE = '<svg viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="6" cy="19" r="2"/><circle cx="18" cy="5" r="2"/><path d="M8 19h8.5a3.5 3.5 0 0 0 0-7h-9a3.5 3.5 0 0 1 0-7H16"/></svg>';

  // Tarjeta para el cliente (detalle del pedido)
  function clientCard(q) {
    if (!q) return '';
    var busy, title, sub, steps = '';
    if (!q.assigned) {
      if (!q.in_route_total) return '';
      busy = q.in_route_total >= 4;
      title = 'Hay ' + plural(q.in_route_total, 'pedido', 'pedidos') + ' en ruta en este momento';
      sub = 'La asignación del repartidor puede tardar un poco más de lo normal.';
    } else {
      busy = q.ahead >= 3;
      if (q.ahead > 0) {
        title = q.ahead === 1 ? 'Hay 1 entrega antes que la tuya' : 'Hay ' + q.ahead + ' entregas antes que la tuya';
        sub = kmEta(q, 'km_to_this') || 'Tu pedido es el #' + q.position + ' en la ruta del repartidor.';
      } else {
        title = 'Tu pedido va primero en la ruta';
        sub = kmEta(q, 'km_to_this') || 'El repartidor va directo con tu pedido.';
      }
      if (q.queue_total > 1) {
        var n = Math.min(q.queue_total, 8);
        for (var i = 1; i <= n; i++) {
          var cls = i < q.position ? 'done' : (i === q.position ? 'me' : '');
          steps += '<span class="rq-dot ' + cls + '"></span>';
        }
        if (q.queue_total > 8) steps += '<span class="rq-more">+' + (q.queue_total - 8) + '</span>';
        steps = '<div class="rq-steps" aria-label="Posición ' + q.position + ' de ' + q.queue_total + '">' + steps + '<span class="rq-pos">' + q.position + ' de ' + q.queue_total + '</span></div>';
      }
    }
    return '<div class="rq-card' + (busy ? ' busy' : '') + '" role="status">' +
      '<div class="rq-ic">' + ICON + '</div>' +
      '<div class="rq-body"><div class="rq-t">' + title + '</div>' + steps +
      '<div class="rq-s">' + sub + '</div></div></div>';
  }

  // Renglón para el negocio (tarjeta / detalle de pedido)
  function bizLine(q) {
    if (!q) return '';
    var txt;
    if (!q.assigned) {
      if (!q.in_route_total) return '';
      txt = plural(q.in_route_total, 'pedido', 'pedidos') + ' en ruta ahora · aún sin repartidor';
    } else {
      if (q.queue_total <= 1) txt = 'Repartidor con este pedido únicamente';
      else txt = 'El repartidor lleva ' + q.queue_total + ' pedidos en cola · este es el #' + q.position;
      if (q.km_total != null && q.km_total > 0) txt += ' · ~' + (q.km_total < 10 ? q.km_total.toFixed(1) : Math.round(q.km_total)) + ' km de ruta';
    }
    var busy = q.assigned ? q.queue_total >= 4 : q.in_route_total >= 4;
    return '<div class="rq-line' + (busy ? ' busy' : '') + '">' + ROUTE + '<span>' + txt + '</span></div>';
  }

  // Aviso antes de crear un pedido: carga actual de repartidores
  async function fetchLoad() {
    try {
      var r = await fetch('/api/orders/route-load', { headers: { Authorization: 'Bearer ' + tok() } });
      var d = await r.json();
      return (d && d.success) ? d.data : null;
    } catch (e) { return null; }
  }

  function loadCard(L, mode) {
    if (!L) return '';
    var ahead = (L.in_route || 0) + (L.waiting || 0);
    if (!ahead) return '';
    var hasWait = L.wait_min != null && L.wait_min >= 5;
    var busy = hasWait && L.wait_min >= 20;
    var title, sub;
    if (mode === 'biz') {
      title = 'Hay ' + plural(ahead, 'pedido', 'pedidos') + ' en ruta ahora';
      sub = hasWait
        ? 'Un repartidor podría tomar este pedido en aprox. ' + L.wait_min + '–' + L.wait_max + ' min.'
        : 'Hay repartidores disponibles, debería tomarse pronto.';
    } else {
      title = ahead === 1 ? 'Hay 1 pedido en ruta antes del tuyo' : 'Hay ' + ahead + ' pedidos en ruta antes del tuyo';
      sub = hasWait
        ? 'Tiempo estimado para que un repartidor tome tu pedido: ' + L.wait_min + '–' + L.wait_max + ' min.'
        : 'Hay repartidores disponibles, tu pedido se tomará pronto.';
    }
    return '<div class="rq-card' + (busy ? ' busy' : '') + '" role="status" style="margin:0 0 12px">' +
      '<div class="rq-ic">' + ICON + '</div>' +
      '<div class="rq-body"><div class="rq-t">' + title + '</div><div class="rq-s">' + sub + '</div></div></div>';
  }

  var loadCache = { t: 0, d: null };
  async function fillLoad(el, mode) {
    if (!el) return;
    if (Date.now() - loadCache.t > 30000) { loadCache.d = await fetchLoad(); loadCache.t = Date.now(); }
    el.innerHTML = loadCard(loadCache.d, mode);
  }

  // Rellena los <div data-rq="ID" data-rq-mode="biz|client"> que existan en la página
  async function fill(root) {
    root = root || document;
    var slots = Array.prototype.slice.call(root.querySelectorAll('[data-rq]'));
    if (!slots.length) return;
    var ids = slots.map(function (s) { return s.getAttribute('data-rq'); });
    var data = await fetchQueue(ids);
    slots.forEach(function (s) {
      var q = data[s.getAttribute('data-rq')];
      s.innerHTML = s.getAttribute('data-rq-mode') === 'client' ? clientCard(q) : bizLine(q);
    });
  }

  function injectCss() {
    if (document.getElementById('rqCss')) return;
    var st = document.createElement('style');
    st.id = 'rqCss';
    st.textContent =
      '.rq-card{display:flex;gap:12px;align-items:flex-start;margin-top:14px;padding:12px 14px;border-radius:14px;background:#f8fafc;border:1px solid #e2e8f0;color:#334155}' +
      '.rq-card.busy{background:#fffbeb;border-color:#fde68a;color:#78350f}' +
      '.rq-ic{width:34px;height:34px;border-radius:10px;background:#e2e8f0;color:#475569;display:flex;align-items:center;justify-content:center;flex-shrink:0}' +
      '.rq-card.busy .rq-ic{background:#fef3c7;color:#b45309}' +
      '.rq-body{flex:1;min-width:0}' +
      '.rq-t{font-weight:700;font-size:.86rem;line-height:1.3}' +
      '.rq-s{font-size:.76rem;opacity:.8;margin-top:3px;line-height:1.35}' +
      '.rq-steps{display:flex;align-items:center;gap:5px;margin-top:7px}' +
      '.rq-dot{width:16px;height:6px;border-radius:6px;background:#cbd5e1}' +
      '.rq-dot.done{background:#94a3b8}' +
      '.rq-dot.me{width:22px;background:#2563eb}' +
      '.rq-card.busy .rq-dot.me{background:#d97706}' +
      '.rq-more{font-size:.68rem;font-weight:700;opacity:.7}' +
      '.rq-pos{margin-left:4px;font-size:.7rem;font-weight:700;opacity:.7}' +
      '.rq-line{display:flex;align-items:center;gap:6px;margin-top:6px;font-size:.74rem;font-weight:600;color:#64748b}' +
      '.rq-line svg{flex-shrink:0}' +
      '.rq-line.busy{color:#b45309}';
    document.head.appendChild(st);
  }
  injectCss();

  window.NxRoute = { fill: fill, fillLoad: fillLoad, ACTIVE: ACTIVE, clientCard: clientCard, bizLine: bizLine };
})();
