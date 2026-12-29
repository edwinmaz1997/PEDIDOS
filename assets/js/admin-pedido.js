// ============================================================
// Admin: detalle de un pedido y aviso al negocio.
// Lo usan Inicio, Pedidos y Buscador.
// ============================================================
(function () {
  var S = { pendiente: 'Pendiente', aceptado: 'Aceptado', en_preparacion: 'En preparación', listo: 'Listo', en_camino: 'En camino', entregado: 'Entregado', cancelado: 'Cancelado' };
  var T = { delivery: 'Delivery', dine_in: 'Consumo en el negocio', pickup: 'Para recoger' };
  function esc(s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; }); }
  function q(n) { return 'Q' + (parseFloat(n) || 0).toFixed(2); }
  function num(o) { return String(o.order_number || '').replace(/^PED-/, ''); }
  function mins(o) { var t = new Date(String(o.created_at || '').replace(' ', 'T')).getTime(); return isNaN(t) ? 0 : Math.max(0, Math.floor((Date.now() - t) / 60000)); }
  function wait(m) { return m < 1 ? 'recién llegó' : m < 60 ? m + ' min esperando' : m < 1440 ? Math.floor(m / 60) + ' h ' + (m % 60) + ' min esperando' : 'hace ' + Math.floor(m / 1440) + (m < 2880 ? ' día' : ' días'); }
  function say(m, bad) { if (typeof APP !== 'undefined' && APP.toast) APP.toast(m, bad ? 'error' : 'success'); else alert(m); }
  async function api(url, method) {
    var r = await fetch('/api/' + url, { method: method || 'GET', headers: { 'Content-Type': 'application/json', Authorization: 'Bearer ' + localStorage.getItem('nuevaexpress_token') }, body: method === 'POST' ? '{}' : undefined });
    return r.json();
  }
  function phone(p) { return String(p || '').replace(/[^\d+]/g, ''); }
  function wa(p) { var d = String(p || '').replace(/\D/g, ''); return d.length === 8 ? '502' + d : d; }
  function contact(p, w) {
    var h = '';
    if (phone(p)) h += '<a href="tel:' + esc(phone(p)) + '">Llamar</a>';
    if (wa(w || p).length > 8) h += '<a href="https://wa.me/' + esc(wa(w || p)) + '" target="_blank" rel="noopener">WhatsApp</a>';
    return h ? '<div class="ap-links">' + h + '</div>' : '';
  }

  // Aviso al negocio para que responda
  async function avisar(id, btn) {
    var t = btn ? btn.textContent : ''; if (btn) { btn.disabled = true; btn.textContent = 'Avisando…'; }
    try { var d = await api('admin/orders/' + id + '/avisar', 'POST'); say(d.message || (d.success ? 'Aviso enviado' : 'No se pudo avisar'), !d.success); if (btn) btn.textContent = d.success ? 'Avisado' : t; if (btn) setTimeout(function () { btn.disabled = false; btn.textContent = t; }, d.success ? 45000 : 1500); }
    catch (e) { say('Sin conexión. Intenta de nuevo.', true); if (btn) { btn.disabled = false; btn.textContent = t; } }
  }
  async function liberar(id, btn) {
    if (!confirm('¿Quitar al repartidor? La entrega quedará disponible para los demás.')) return;
    btn.disabled = true;
    try { var d = await api('admin/orders/' + id + '/liberar', 'POST'); say(d.message, !d.success); if (d.success) { open(id); changed(); } } catch (e) { say('Sin conexión. Intenta de nuevo.', true); }
    btn.disabled = false;
  }
  function changed() { if (typeof window.nxPedidoCambio === 'function') window.nxPedidoCambio(); }

  var box, last;
  function close() { if (!box) return; box.classList.remove('on'); document.body.style.overflow = ''; if (last && last.focus) last.focus(); }
  function ensure() {
    if (box) return; box = document.createElement('div'); box.className = 'ap-bg';
    box.innerHTML = '<div class="ap" role="dialog" aria-modal="true" aria-labelledby="apT"><div class="ap-h"><h2 id="apT">Pedido</h2><button type="button" class="ap-x" aria-label="Cerrar"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><path d="M18 6 6 18M6 6l12 12"/></svg></button></div><div class="ap-b" id="apB"></div></div>';
    document.body.appendChild(box);
    box.addEventListener('click', function (e) { if (e.target === box || e.target.closest('.ap-x')) close(); });
    document.addEventListener('keydown', function (e) { if (e.key === 'Escape' && box.classList.contains('on')) close(); });
  }
  async function open(id) {
    ensure(); if (!box.classList.contains('on')) last = document.activeElement;
    var b = document.getElementById('apB'); document.getElementById('apT').textContent = 'Pedido'; b.innerHTML = '<div class="ad-empty">Cargando…</div>';
    box.classList.add('on'); document.body.style.overflow = 'hidden'; box.querySelector('.ap-x').focus();
    var d; try { d = await api('orders/' + id); } catch (e) { d = { message: 'Sin conexión. Intenta de nuevo.' }; }
    if (!d.success) { b.innerHTML = '<div class="ad-empty">' + esc(d.message || 'No se pudo abrir el pedido') + '</div>'; return; }
    var o = d.data, h = ''; document.getElementById('apT').textContent = 'Pedido #' + num(o);
    h += '<div class="ap-top"><span class="ad-st s-' + esc(o.status) + '">' + esc(S[o.status] || o.status) + '</span><span>' + esc(T[o.delivery_type] || '') + '</span><span>' + esc(fecha(o.created_at)) + '</span></div>';
    if (o.status === 'pendiente') h += '<div class="ap-wait"><div><b>' + esc(o.business_name) + ' no ha respondido</b><small>' + esc(wait(mins(o))) + '</small></div><button type="button" data-avisar>Avisar al negocio</button></div>';
    h += '<section><h3>Negocio</h3><p>' + esc(o.business_name) + '</p>' + (o.owner_name ? '<small>Dueño: ' + esc(o.owner_name) + '</small>' : '') + contact(o.business_phone || o.owner_phone, o.business_whatsapp) + '</section>';
    h += '<section><h3>Cliente</h3><p>' + esc(o.client_name) + '</p>' + (o.client_phone ? '<small>' + esc(o.client_phone) + '</small>' : '') + contact(o.client_phone);
    if (o.delivery_address) { var ad = String(o.delivery_address), link = /^https?:\/\//i.test(ad); h += (link ? '' : '<small>' + esc(ad) + '</small>') + '<div class="ap-links"><a href="' + esc(link ? ad : 'https://www.google.com/maps/search/' + encodeURIComponent(ad)) + '" target="_blank" rel="noopener">Ver en mapa</a></div>'; }
    if (o.dine_in_persons) h += '<small>' + esc(o.dine_in_persons) + ' personas, llegan a las ' + esc(o.dine_in_time) + '</small>';
    var m = o.client_month_deliveries;
    if (m) { var left = 15 - m.delivered; h += '<small>' + m.delivered + ' entregas este mes. ' + (m.reward_used ? 'Ya usó su envío gratis.' : left <= 0 ? 'Tiene un envío gratis.' : 'Le faltan ' + left + ' para envío gratis.') + '</small>'; }
    h += '</section>';
    if (o.repartidor_name) h += '<section><h3>Repartidor</h3><p>' + esc(o.repartidor_name) + '</p>' + contact(o.repartidor_phone) + (o.delivery_status === 'asignado' || o.delivery_status === 'recogido' ? '<button type="button" class="ap-sec" data-liberar>Quitar repartidor</button>' : '') + '</section>';
    else if (o.delivery_status === 'disponible' && ['cancelado', 'entregado'].indexOf(o.status) < 0) h += '<section><h3>Repartidor</h3><p>Nadie lo ha tomado</p></section>';
    if (o.notes) h += '<section><h3>Nota</h3><p class="ap-pre">' + esc(o.notes) + '</p></section>';
    if (o.boleta_url) h += '<section><h3>Boleta</h3><div class="ap-links"><a href="' + esc(o.boleta_url) + '" target="_blank" rel="noopener">Ver foto</a></div></section>';
    h += '<section><h3>Productos</h3>' + ((o.items || []).map(function (i) { var none = i.unit_price === null || i.unit_price === ''; return '<div class="ap-it"><div><p>' + esc(i.quantity) + ' × ' + esc(i.product_name) + '</p>' + (i.notes ? '<small>' + esc(i.notes) + '</small>' : '') + '</div><b>' + (none ? 'Por cotizar' : q(i.unit_price * i.quantity)) + '</b></div>'; }).join('') || '<p>Sin productos</p>') + '</section>';
    var why = o.cancel_reason || (o.status === 'cancelado' ? o.business_response : ''); if (why) h += '<section class="ap-bad"><h3>Motivo de la cancelación</h3><p>' + esc(why) + '</p></section>';
    h += '<section class="ap-sum"><div><span>Productos</span><span>' + q(o.subtotal) + '</span></div><div><span>Envío</span><span>' + q(o.delivery_fee) + '</span></div><div class="t"><span>Total del cliente</span><span>' + q((+o.subtotal || 0) + (+o.delivery_fee || 0)) + '</span></div><div><span>Tarifa NuevaExpress, la paga el negocio</span><span>' + q(o.service_fee) + '</span></div></section>';
    b.innerHTML = h; b.scrollTop = 0;
    var a = b.querySelector('[data-avisar]'); if (a) a.onclick = function () { avisar(id, a); };
    var l = b.querySelector('[data-liberar]'); if (l) l.onclick = function () { liberar(id, l); };
  }
  function fecha(s) { try { return new Date(String(s).replace(' ', 'T')).toLocaleString('es-GT', { day: 'numeric', month: 'short', hour: 'numeric', minute: '2-digit' }); } catch (e) { return ''; } }

  // Pedidos sin respuesta del último día, el más antiguo primero
  function pendientes(el, list) {
    var L = (list || []).filter(function (o) { return o.status === 'pendiente' && mins(o) < 1440; }).sort(function (a, b) { return mins(b) - mins(a); });
    var key = L.map(function (o) { return o.id + ':' + mins(o); }).join(); if (el._k === key) return; el._k = key;
    el.style.display = L.length ? '' : 'none';
    el.innerHTML = L.length ? '<h3>' + (L.length === 1 ? '1 pedido sin respuesta' : L.length + ' pedidos sin respuesta') + '</h3>' + L.slice(0, 4).map(function (o) {
      return '<div class="ap-p' + (mins(o) >= 5 ? ' late' : '') + '" data-id="' + o.id + '"><button type="button" class="ap-pi"><b>' + esc(o.business_name) + '</b><small>' + esc(o.client_name) + ', #' + esc(num(o)) + '</small><em>' + esc(wait(mins(o))) + '</em></button><button type="button" class="ap-pa">Avisar</button></div>';
    }).join('') + (L.length > 4 ? '<a class="ap-all" href="pedidos.html?estado=pendiente">Ver los ' + L.length + '</a>' : '') : '';
    el.onclick = function (e) { var r = e.target.closest('.ap-p'); if (!r) return; var a = e.target.closest('.ap-pa'); if (a) avisar(r.dataset.id, a); else open(r.dataset.id); };
  }
  window.NXPedido = { open: open, avisar: avisar, pendientes: pendientes, wait: wait, mins: mins };
})();
