// ============================================================
// NuevaExpress — Interfaz del cliente (v2)
// Barra superior con saludo + campanita y barra inferior con íconos.
// ============================================================
(function () {
  var P = {
    orders: '<rect x="8" y="2" width="8" height="4" rx="1"/><path d="M16 4h2a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2H6a2 2 0 0 1-2-2V6a2 2 0 0 1 2-2h2"/><path d="M12 11h4"/><path d="M12 16h4"/><path d="M8 11h.01"/><path d="M8 16h.01"/>',
    tag: '<path d="M12.586 2.586A2 2 0 0 0 11.172 2H4a2 2 0 0 0-2 2v7.172a2 2 0 0 0 .586 1.414l8.704 8.704a2.426 2.426 0 0 0 3.42 0l6.58-6.58a2.426 2.426 0 0 0 0-3.42z"/><circle cx="7.5" cy="7.5" r="1.2" fill="currentColor"/>',
    home: '<path d="M3 10.5 12 3l9 7.5"/><path d="M5 9.5V20a1 1 0 0 0 1 1h4v-6h4v6h4a1 1 0 0 0 1-1V9.5"/>',
    chart: '<path d="M3 3v18h18"/><path d="M18 17V9"/><path d="M13 17V5"/><path d="M8 17v-3"/>',
    megaphone: '<path d="m3 11 18-5v12L3 14v-3z"/><path d="M11.6 16.8a3 3 0 1 1-5.8-1.6"/>',
    bell: '<path d="M6 8a6 6 0 0 1 12 0c0 7 3 9 3 9H3s3-2 3-9"/><path d="M10.3 21a1.94 1.94 0 0 0 3.4 0"/>'
  };
  function svg(k) { return '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' + (P[k] || '') + '</svg>'; }
  window.cxSvg = svg;

  var IS_REPARTIDOR = location.pathname.indexOf('/repartidor/') === 0;
  var IS_NEGOCIO = location.pathname.indexOf('/negocio/') === 0 || IS_REPARTIDOR;
  var TITLES = IS_REPARTIDOR ? {
    index: 'Mis entregas', reportes: 'Mis reportes', perfil: 'Mi perfil'
  } : IS_NEGOCIO ? {
    index: 'Pedidos', productos: 'Productos', promociones: 'Promociones', anuncios: 'Anuncios',
    reportes: 'Reportes', perfil: 'Perfil del negocio', 'pedido-detalle': 'Detalle del pedido',
    'zonas-entrega': 'Zonas de entrega', servicios: 'Mis servicios', 'crear-negocio': 'Crear negocio'
  } : {
    index: 'Tus pedidos', promociones: 'Promociones', reportes: 'Mis reportes',
    anuncios: 'Anuncios', perfil: 'Mi perfil', 'pedido-detalle': 'Detalle del pedido'
  };

  function init() {
    if (document.body.classList.contains('cx')) return;
    document.body.classList.add('cx');
    if (IS_NEGOCIO) document.body.classList.add('nb');
    if (IS_REPARTIDOR) document.body.classList.add('rp');
    var page = (location.pathname.split('/').pop() || 'index.html').replace('.html', '') || 'index';
    var user = {};
    try { user = JSON.parse(localStorage.getItem('nuevaexpress_user') || '{}'); } catch (e) {}
    var first = String(user.name || '').trim().split(/\s+/)[0] || '';

    // ── Barra superior ──
    var top = document.createElement('header');
    top.className = 'cx-top';
    var hello = '<div class="cx-hello"><small>' + (first ? 'Hola, ' + first.replace(/[<>&"]/g, '') : 'NuevaExpress') + '</small><strong>' + (TITLES[page] || document.title.split('—')[0].trim()) + '</strong></div>';
    top.innerHTML = hello + '<button type="button" class="cx-icon-btn" id="cxBell" aria-label="Notificaciones">' + svg('bell') + '<span class="sb-badge" id="cxBadge" style="display:none">0</span></button>';
    var mb = document.querySelector('.mobile-menu-btn');
    if (mb) top.insertBefore(mb, top.firstChild);
    document.body.insertBefore(top, document.body.firstChild);
    document.getElementById('cxBell').onclick = function () {
      if (window.nxOpenAvisos) window.nxOpenAvisos();
    };
    function onScroll() { top.classList.toggle('scrolled', window.scrollY > 6); }
    window.addEventListener('scroll', onScroll, { passive: true }); onScroll();

    // ── Barra inferior ──
    var ICON = { index: 'orders', promociones: 'tag', directorio: 'home', reportes: 'chart', anuncios: 'megaphone' };
    var firstItem = document.querySelector('.bnav-item');
    if (firstItem && firstItem.parentNode) firstItem.parentNode.classList.add('cx-bnav');
    document.querySelectorAll('.bnav-item').forEach(function (a) {
      var ic = a.querySelector('.bnav-icon');
      if (ic && ICON[a.dataset.page]) ic.innerHTML = svg(ICON[a.dataset.page]);
    });
  }

  // ── Panel del negocio: quitar emojis decorativos al inicio de títulos y botones ──
  var EMOJI_RE = /^[\s‍️←-⇿⌀-⏿①-➿⤀-⥿⬀-⯿〰〽㊗㊙™ℹ©®✔✖➕➖➗✅❌✖✕\ud83c-\ud83e][\udc00-\udfff]?/;
  var CLEAN_SEL = '.tab-btn, .period-btn, .report-tab, .cat-tab, .page-header h1, main h2, main h3, main h4, main button:not(.icon-btn):not(.pw-toggle), main a.btn-primary, main a.btn-ghost, main .badge, .stat-label, main label, .order-client, .modal-form-box h2, .modal-form-box h3, .modal-form-box button:not(.icon-btn)';
  function stripLead(el) {
    var walker = document.createTreeWalker(el, NodeFilter.SHOW_TEXT, null);
    var n = walker.nextNode();
    while (n && !n.nodeValue.trim()) n = walker.nextNode();
    if (!n) return;
    var v = n.nodeValue, out = v.replace(/^\s+/, ''), guard = 0;
    while (EMOJI_RE.test(out) && guard++ < 8) {
      var nx = out.replace(EMOJI_RE, '');
      if (nx === out) break;
      out = nx;
    }
    out = out.replace(/^\s+/, '');
    if (out !== v.replace(/^\s+/, '') && out.trim().length > 1) n.nodeValue = out;
  }
  function cleanAll(root) {
    if (!root || !root.querySelectorAll) return;
    if (root.matches && root.matches(CLEAN_SEL)) stripLead(root);
    root.querySelectorAll(CLEAN_SEL).forEach(stripLead);
    root.querySelectorAll('input[placeholder], textarea[placeholder]').forEach(function (i) {
      var ph = i.getAttribute('placeholder'), c = ph, k = 0;
      while (EMOJI_RE.test(c) && k++ < 4) c = c.replace(EMOJI_RE, '');
      c = c.replace(/^\s+/, '');
      if (c !== ph && c.length > 1) i.setAttribute('placeholder', c);
    });
  }
  function startCleaner() {
    if (!IS_NEGOCIO) return;
    cleanAll(document.body);
    var queue = [], pending = false;
    new MutationObserver(function (muts) {
      muts.forEach(function (m) { m.addedNodes.forEach(function (nd) { if (nd.nodeType === 1) queue.push(nd); }); });
      if (pending) return; pending = true;
      requestAnimationFrame(function () {
        pending = false;
        var q = queue; queue = [];
        q.forEach(function (nd) { if (nd.isConnected) cleanAll(nd); });
      });
    }).observe(document.body, { childList: true, subtree: true });
  }

  // ── Panel del negocio: barra inferior tipo app + menú "Más" ──
  var NB_IC = {
    orders: P.orders,
    box: '<path d="M21 8 12 3 3 8v8l9 5 9-5V8Z"/><path d="m3 8 9 5 9-5"/><path d="M12 13v8"/>',
    tag: P.tag,
    chart: P.chart,
    more: '<circle cx="5" cy="12" r="1.6" fill="currentColor"/><circle cx="12" cy="12" r="1.6" fill="currentColor"/><circle cx="19" cy="12" r="1.6" fill="currentColor"/>',
    megaphone: P.megaphone,
    store: '<path d="M3 9 4.5 4h15L21 9"/><path d="M4 9v11h16V9"/><path d="M3 9a3 3 0 0 0 6 0 3 3 0 0 0 6 0 3 3 0 0 0 6 0"/><path d="M10 20v-5h4v5"/>',
    map: '<path d="M12 21s-7-6.2-7-11.5a7 7 0 0 1 14 0C19 14.8 12 21 12 21Z"/><circle cx="12" cy="9.5" r="2.5"/>',
    tool: '<path d="M14.7 6.3a1 1 0 0 0 0 1.4l1.6 1.6a1 1 0 0 0 1.4 0l3.77-3.77a6 6 0 0 1-7.94 7.94l-6.91 6.91a2.12 2.12 0 0 1-3-3l6.91-6.91a6 6 0 0 1 7.94-7.94l-3.76 3.76z"/>',
    refresh: '<path d="M21 12a9 9 0 1 1-3-6.7L21 8"/><path d="M21 3v5h-5"/>',
    bell: P.bell,
    out: '<path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"/><path d="m16 17 5-5-5-5"/><path d="M21 12H9"/>',
    link: '<path d="M9 18l6-6-6-6"/>'
  };
  function nbSvg(k) { return '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' + (NB_IC[k] || NB_IC.link) + '</svg>'; }
  function nbIconFor(href, label) {
    var t = (href + ' ' + label).toLowerCase();
    if (t.indexOf('anuncio') > -1) return 'megaphone';
    if (t.indexOf('perfil') > -1) return 'store';
    if (t.indexOf('zona') > -1) return 'map';
    if (t.indexOf('servicio') > -1) return 'tool';
    if (t.indexOf('actualizar') > -1) return 'refresh';
    if (t.indexOf('salir') > -1 || t.indexOf('cerrar') > -1) return 'out';
    return 'link';
  }

  function buildNegocioTabs(page) {
    if (!IS_NEGOCIO || IS_REPARTIDOR || page === 'crear-negocio') return;
    if (document.getElementById('nbTabs')) return;
    var TABS = [
      { k: 'index', href: 'index.html', label: 'Pedidos', ic: 'orders', also: ['pedido-detalle'] },
      { k: 'productos', href: 'productos.html', label: 'Productos', ic: 'box' },
      { k: 'promociones', href: 'promociones.html', label: 'Promos', ic: 'tag' },
      { k: 'reportes', href: 'reportes.html', label: 'Reportes', ic: 'chart' }
    ];
    var inTabs = TABS.some(function (t) { return t.k === page || (t.also || []).indexOf(page) > -1; });
    var nav = document.createElement('nav');
    nav.id = 'nbTabs'; nav.className = 'nb-tabs'; nav.setAttribute('aria-label', 'Secciones');
    nav.innerHTML = TABS.map(function (t) {
      var on = t.k === page || (t.also || []).indexOf(page) > -1;
      return '<a href="' + t.href + '" data-k="' + t.k + '" class="' + (on ? 'on' : '') + '"' + (on ? ' aria-current="page"' : '') + '>' +
        '<span class="nb-tab-ic">' + nbSvg(t.ic) + (t.k === 'index' ? '<i class="nb-badge" id="nbPendBadge"></i>' : '') + '</span><span>' + t.label + '</span></a>';
    }).join('') +
      '<button type="button" data-k="more" class="' + (inTabs ? '' : 'on') + '"><span class="nb-tab-ic">' + nbSvg('more') + '</span><span>Más</span></button>';
    document.body.appendChild(nav);
    document.body.classList.add('nb-app');
    nav.querySelector('[data-k=more]').onclick = openNbMore;

    // Contador de pendientes (en la página de pedidos)
    var src = document.getElementById('pendingCount'), dst = document.getElementById('nbPendBadge');
    function syncPend() {
      if (!src || !dst) return;
      var n = parseInt(src.textContent, 10) || 0;
      dst.textContent = n > 99 ? '99+' : n; dst.style.display = n ? 'block' : 'none';
    }
    if (src) { syncPend(); try { new MutationObserver(syncPend).observe(src, { childList: true, characterData: true, subtree: true }); } catch (e) {} }

    function openNbMore() {
      var sheet = document.getElementById('nbMore');
      if (!sheet) {
        sheet = document.createElement('div');
        sheet.id = 'nbMore'; sheet.className = 'nb-more';
        sheet.addEventListener('click', function (e) { if (e.target === sheet) sheet.classList.remove('open'); });
        document.body.appendChild(sheet);
      }
      var u = {}; try { u = JSON.parse(localStorage.getItem('nuevaexpress_user') || '{}'); } catch (e) {}
      var bizName = (document.getElementById('sidebarUser') || {}).textContent || u.name || 'Mi negocio';
      bizName = String(bizName).trim() || 'Mi negocio';
      var tabHrefs = TABS.map(function (t) { return t.href; });
      var items = [], logout = null;
      document.querySelectorAll('.sidebar .sidebar-nav a').forEach(function (a) {
        var href = (a.getAttribute('href') || '').split('?')[0].split('/').pop();
        var lbEl = a.querySelector('.sb-label');
        var label = (lbEl ? lbEl.textContent : a.textContent).replace(/^[^A-Za-zÁÉÍÓÚÑáéíóúñ0-9]+/, '').trim();
        if (!label || tabHrefs.indexOf(href) > -1) return;
        var oc = a.getAttribute('onclick') || '';
        var entry = { a: a, href: href, label: label, ic: nbIconFor(href, label) };
        if (oc.indexOf('ogout') > -1 || entry.ic === 'out') logout = entry; else items.push(entry);
      });
      var html = '<div class="nb-more-sheet" role="dialog" aria-label="Más opciones"><div class="nb-more-grab"></div>' +
        '<div class="nb-more-user"><div class="av"></div><div><b></b><small>Panel del negocio</small></div></div>';
      items.forEach(function (it, i) {
        html += (it.href && it.href !== '#' && !(it.a.getAttribute('onclick')))
          ? '<a href="' + it.a.getAttribute('href') + '" data-i="' + i + '">' + nbSvg(it.ic) + '<span></span></a>'
          : '<button type="button" data-i="' + i + '">' + nbSvg(it.ic) + '<span></span></button>';
      });
      html += '<button type="button" data-push="1">' + nbSvg('bell') + '<span>Activar notificaciones</span></button>';
      html += '<button type="button" class="out" data-out="1">' + nbSvg('out') + '<span>Cerrar sesión</span></button></div>';
      sheet.innerHTML = html;
      sheet.querySelector('.nb-more-user b').textContent = bizName;
      sheet.querySelector('.nb-more-user .av').textContent = bizName.charAt(0).toUpperCase();
      items.forEach(function (it, i) {
        var el = sheet.querySelector('[data-i="' + i + '"]');
        el.querySelector('span').textContent = it.label;
        if (el.tagName === 'BUTTON') el.onclick = function () { sheet.classList.remove('open'); it.a.click(); };
      });
      sheet.querySelector('[data-push]').onclick = function () { sheet.classList.remove('open'); if (typeof window.requestNotificationPermission === 'function') window.requestNotificationPermission(); };
      sheet.querySelector('[data-out]').onclick = function () {
        if (logout) { logout.a.click(); return; }
        if (typeof window.doLogout === 'function') return window.doLogout();
        try { localStorage.clear(); } catch (e) {}
        location.href = '/cliente/login.html';
      };
      requestAnimationFrame(function () { sheet.classList.add('open'); });
    }
  }

  function boot() {
    init(); startCleaner();
    var page = (location.pathname.split('/').pop() || 'index.html').replace('.html', '') || 'index';
    buildNegocioTabs(page);
  }
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', boot);
  else boot();
})();
