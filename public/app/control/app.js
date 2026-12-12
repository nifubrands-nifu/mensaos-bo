'use strict';
// MensaOS Smart Control: live operations on a phone. The till sends its picture a few seconds apart; this app reads it, never changes anything.
(function () {
  const { $, esc, ls, num, money, moneyT, toast, sheet, tabs, header, skeleton, ring, hbars, Offline } = UI;
  const S = { token: ls.get('c.token', ''), user: ls.get('c.user', null), site: ls.get('c.site', ''), live: ls.get('c.live', null), ev: null, group: '', danger: false, timer: null };
  const api = UI.client('/api/v1/app', () => S.token, (m) => signedOut(m));
  const TABS = [['#/home', 'Monitoring', 'chart'], ['#/revenue', 'Revenue', 'wallet'], ['#/waiters', 'Waiters', 'people'], ['#/events', 'Events', 'pulse'], ['#/orders', 'Orders', 'tasks']];
  const cur = () => (S.live && S.live.symbol) || '';
  const m = (c) => money(c, '');
  const mt = (c) => moneyT(c, '');
  const pctColor = (p) => (p >= 85 ? 'var(--bad)' : p >= 60 ? 'var(--warn)' : 'var(--ok)');

  document.addEventListener('click', (e) => {
    const g = e.target.closest('[data-go]'); if (g) { e.preventDefault(); location.hash = g.dataset.go; }
    if (e.target.closest('#out')) signOut();
    const st = e.target.closest('[data-site]'); if (st) { S.site = st.dataset.site; ls.set('c.site', S.site); sheet(null); S.ev = null; load(true); }
    if (e.target.closest('#menu')) siteSheet();
  });
  function signedOut(msg) { Object.keys(localStorage).filter((k) => k.startsWith('c.')).forEach((k) => ls.del(k)); S.token = ''; S.user = null; S.live = null; clearInterval(S.timer); S.timer = null; location.hash = '#/login'; msg && toast(msg); }
  async function signOut() { try { await api('POST', '/auth/logout', {}); } catch (e) { /* expires by itself */ } signedOut(); }

  const state = () => {
    const j = S.live; if (!j) return '';
    const sites = j.sites.filter((s) => !S.site || String(s.id) === String(S.site)); const ages = sites.map((s) => s.age).filter((a) => a != null);
    if (S.offline) return '<div class="stale">No connection: showing the last picture this phone received.</div>';
    if (!ages.length) return '<div class="stale">The till has not sent anything yet. It sends once it is connected and an order is taken.</div>';
    const a = Math.max(...ages); return a > 300 ? `<div class="stale">The till has been silent for ${Math.round(a / 60)} min. Figures are from before that.</div>` : a > 30 ? `<div class="stale">Delayed: last update ${a} s ago.</div>` : '';
  };
  const bar = (title) => header(title || (S.site ? ((S.live && S.live.sites_all.find((x) => String(x.id) === String(S.site))) || {}).name || 'Site' : 'All sites'), { right: '<button id="menu" aria-label="Sites">☰</button>' });
  const scope = () => (S.live ? S.live.sites.filter((s) => s.revenue && (!S.site || String(s.id) === String(S.site))) : []);
  const sum = (arr, f) => arr.reduce((a, x) => a + (f(x) || 0), 0);

  // ------------------------------------------------------------ data
  async function load(first) {
    let changed = !!first;
    try {
      const r = await api('GET', '/control/live' + (S.site ? '?site=' + S.site : ''));
      if (S.offline) { S.offline = false; changed = true; }
      if (r.ok) {
        const key = JSON.stringify([r.j.totals, r.j.sites.map((x) => Object.assign({}, x, { age: x.age > 30 ? 'old' : 'ok' }))]);
        if (key !== S.key) { S.key = key; changed = true; }
        S.live = r.j; ls.set('c.live', r.j);
      } else if (r.status === 403) { $('#view').innerHTML = `<div class="empty">${esc(r.j.error || 'Not available.')}</div>`; return; }
    } catch (e) { if (!(e instanceof Offline)) throw e; if (!S.offline) { S.offline = true; changed = true; } }
    if (changed && $('#sheet').hidden) draw();
  }
  async function loadEvents() {
    if (!S.site && S.live && S.live.sites_all.length) { const one = S.live.sites.find((s) => s.revenue) || S.live.sites[0]; S.evSite = one ? one.id : null; } else S.evSite = S.site || null;
    if (!S.evSite) { S.ev = { err: 'Choose a site.' }; return; }
    try {
      const r = await api('GET', `/control/events?site=${S.evSite}${S.group ? '&group=' + S.group : ''}${S.danger ? '&danger=1' : ''}`);
      S.ev = r.ok ? r.j : { err: r.j.error || 'Could not load events.' };
    } catch (e) { S.ev = S.ev || { err: 'No connection.' }; }
  }
  function tick() { if (document.hidden || !S.token) return; load().then(() => { if (location.hash === '#/events') loadEvents().then(draw); }); }

  // ------------------------------------------------------------ views
  function siteSheet() {
    const j = S.live; if (!j) return;
    const row = (id, name, rev, open, closed, p) => `<button class="srow" data-site="${id}" style="display:flex;width:100%;justify-content:space-between;align-items:center;gap:10px;background:${String(S.site) === String(id) ? 'rgba(219,242,252,.14)' : 'transparent'};border:0;border-bottom:1px solid var(--line);color:var(--ink);padding:14px 8px;min-height:56px;font:inherit;text-align:left"><span><b>${esc(name)}</b><br><span class="mut" style="font-size:13px">Open ${mt(open)} · Closed ${mt(closed)}</span></span><span class="num" style="font:700 18px var(--head)">${mt(rev)}</span></button>`;
    const t = j.totals;
    sheet(`<h3 style="margin:0 0 6px">Sites</h3>${row('', 'All sites', t.expected_cents, t.open_cents, t.closed_cents)}` + j.sites_all.map((s) => { const x = j.sites.find((y) => y.id === s.id); return row(s.id, s.name, x && x.revenue ? x.revenue.expected_cents : 0, x && x.revenue ? x.revenue.open_cents : 0, x && x.revenue ? x.revenue.closed_cents : 0); }).join('') + '<p style="margin-top:14px"><button class="btn ghost" id="out">Sign out</button></p>');
  }

  function homeView() {
    const j = S.live, v = $('#view'); if (!j) return (v.innerHTML = skeleton(4));
    const sc = scope(), t = S.site && sc[0] ? null : j.totals;
    const open = S.site ? sum(sc, (s) => s.revenue.open_cents) : t.open_cents, closed = S.site ? sum(sc, (s) => s.revenue.closed_cents) : t.closed_cents;
    const staff = S.site ? sum(sc, (s) => s.people.on_shift) : t.on_shift, dan = S.site ? sum(sc, (s) => s.danger.count) : t.danger, bk = S.site ? sum(sc, (s) => s.bookings.expected) : t.bookings;
    const del = sum(sc, (s) => s.channels.delivery.open + s.channels.delivery.closed);
    const circ = (n, label, go) => `<a class="circ" data-go="${go}" href="${go}" style="display:flex;flex-direction:column;align-items:center;gap:8px;text-decoration:none;color:var(--ink)"><span style="width:104px;height:104px;border-radius:50%;border:1.5px solid var(--line);display:flex;align-items:center;justify-content:center;font:700 34px var(--head)">${n}</span><span class="lbl" style="text-align:center">${label}</span></a>`;
    v.innerHTML = state() + `<div class="center" style="margin:18px 0 22px"><div class="num" style="font:700 52px/1.05 var(--head)">${m(open + closed)}</div><div class="lbl">Expected revenue ${esc(cur())}</div></div>
      <div style="display:flex;justify-content:space-around;margin-bottom:26px"><div class="center"><div class="num" style="font:600 30px var(--head)">${m(open)}</div><div class="lbl">Open orders</div></div><div class="center"><div class="num" style="font:600 30px var(--head)">${m(closed)}</div><div class="lbl">Closed orders</div></div></div>
      <div style="display:grid;grid-template-columns:1fr 1fr;gap:22px 10px;justify-items:center">${circ(staff, 'Employees', '#/waiters')}${circ(`<span style="color:${dan ? 'var(--pink)' : 'inherit'}">${dan}</span>`, 'Dangerous operations', '#/events')}${circ(bk, 'Reservations', '#/monitor')}${circ(del, 'Deliveries', '#/orders')}</div>
      ${S.site ? '' : `<h2>By site</h2>` + j.sites.map((s) => `<button class="card" data-site="${s.id}" style="display:block;width:100%;text-align:left;color:var(--ink);font:inherit"><div style="display:flex;justify-content:space-between;align-items:center"><b>${esc(s.name)}</b><span class="mut" style="font-size:13px">${s.state === 'live' ? 'live' : s.state === 'never' ? 'no data' : esc(s.state)}</span></div>${s.revenue ? `<div style="display:flex;justify-content:space-between;margin-top:8px"><span class="mut">Open ${mt(s.revenue.open_cents)} · Closed ${mt(s.revenue.closed_cents)}</span><span class="num" style="font:700 18px var(--head)">${mt(s.revenue.expected_cents)}</span></div>` : ''}</button>`).join('')}
      <p class="mut center" style="margin-top:18px"><a data-go="#/monitor" href="#/monitor">Detailed monitoring</a></p>`;
  }

  function monitorView() {
    const j = S.live, v = $('#view'); if (!j) return (v.innerHTML = skeleton(4));
    const sc = scope(); if (!sc.length) return (v.innerHTML = state() + '<div class="empty">No live data yet.</div>');
    const blk = (a, b) => `<div style="display:grid;grid-template-columns:1fr 1fr;gap:1px;background:var(--line);border-radius:12px;overflow:hidden;margin-bottom:10px">${[a, b].map((x) => `<div style="background:var(--card);padding:12px;text-align:center"><div class="lbl">${x[0]}</div><div class="num" style="font:700 26px var(--head)">${x[1]}</div>${x[2] != null ? `<div class="num mut">${x[2]}</div>` : ''}</div>`).join('')}</div>`;
    v.innerHTML = state() + sc.map((s) => {
      const h = s.hall, c = s.channels;
      return `<div class="card"><div style="display:flex;align-items:center;gap:14px">${ring(h.occupancy_pct, { size: 70, color: pctColor(h.occupancy_pct), label: 'Hall workload' })}<div style="flex:1"><h3 style="margin:0 0 4px;display:block"><span style="font:700 20px var(--head);letter-spacing:0;text-transform:none;color:var(--ink)">${esc(s.name)}</span></h3><div class="mut">${h.guests} guests · ${s.people.on_shift} on shift</div></div><div class="num" style="font:700 20px var(--head)">${mt(s.revenue.expected_cents)}</div></div>
        <h2 style="margin-top:16px">Hall workload ${h.occupancy_pct}%</h2>${blk(['Busy tables', h.busy], ['Free tables', h.free])}
        ${h.sections.length > 1 ? hbars(h.sections.map((x) => ({ name: x.name + ' · ' + x.busy + '/' + x.tables, value: x.open_cents + x.closed_cents, label: mt(x.open_cents + x.closed_cents) })), { fmt: (x) => x }) : ''}
        <h2>Orders</h2>${blk(['Open', c.hall.open, mt(c.hall.open_cents)], ['Closed', c.hall.closed, mt(c.hall.closed_cents)])}
        <h2>Delivery</h2>${blk(['Open', c.delivery.open, mt(c.delivery.open_cents)], ['Closed', c.delivery.closed, mt(c.delivery.closed_cents)])}
        <h2>Pickup</h2>${blk(['Open', c.pickup.open, mt(c.pickup.open_cents)], ['Closed', c.pickup.closed, mt(c.pickup.closed_cents)])}
        <h2>Banquets and reservations <span class="mut" style="text-transform:none;letter-spacing:0">expected ${s.bookings.expected}</span></h2>${blk(['Seated', s.bookings.seated, null], ['Banquets', s.bookings.banquets, s.bookings.guests + ' guests'])}</div>`;
    }).join('');
  }

  function revenueView() {
    const j = S.live, v = $('#view'); if (!j) return (v.innerHTML = skeleton(4));
    const sc = scope(); if (!sc.length) return (v.innerHTML = state() + '<div class="empty">No live data yet.</div>');
    const open = sum(sc, (s) => s.revenue.open_cents), closed = sum(sc, (s) => s.revenue.closed_cents), tot = open + closed || 1;
    const ch = ['hall', 'delivery', 'pickup'].map((k) => ({ name: { hall: 'Hall', delivery: 'Delivery', pickup: 'Pickup' }[k], value: sum(sc, (s) => s.channels[k].open_cents + s.channels[k].closed_cents) })).map((r) => ({ ...r, label: mt(r.value) }));
    v.innerHTML = state() + `<div class="card hero center"><div class="lbl">Expected revenue</div><div class="num" style="font:700 44px var(--head)">${m(open + closed)}</div><div class="mut">${esc(cur())} · open ${mt(open)} + closed ${mt(closed)}</div>
      <div style="height:10px;border-radius:99px;background:rgba(219,242,252,.12);margin-top:14px;overflow:hidden;display:flex"><i style="width:${(closed / tot * 100).toFixed(1)}%;background:var(--ok)"></i><i style="width:${(open / tot * 100).toFixed(1)}%;background:var(--warn)"></i></div><div class="mut" style="display:flex;justify-content:space-between;font-size:12.5px;margin-top:4px"><span>Closed (paid)</span><span>Open</span></div></div>
      <div class="card"><h3>By channel</h3>${hbars(ch, { fmt: (x) => x })}</div>` +
      sc.map((s) => `<div class="card"><h3>${esc(s.name)} · revenue by staff</h3>${hbars(s.staff.map((x) => ({ name: x.name, value: x.open_cents + x.closed_cents, label: mt(x.open_cents + x.closed_cents) })).filter((x) => x.value > 0), { fmt: (x) => x })}</div>`).join('');
  }

  function waitersView() {
    const j = S.live, v = $('#view'); if (!j) return (v.innerHTML = skeleton(4));
    const sc = scope(); if (!sc.length) return (v.innerHTML = state() + '<div class="empty">No live data yet.</div>');
    v.innerHTML = state() + sc.map((s) => `<div class="card"><h3>${esc(s.name)} <span class="mut" style="text-transform:none;letter-spacing:0">${s.people.on_shift} on shift</span></h3>` + (s.staff.length ? s.staff.map((x, i) => `<div style="padding:10px 0;border-top:${i ? '1px solid var(--line)' : '0'}"><div style="display:flex;justify-content:space-between;align-items:baseline"><b style="font:600 17px var(--head)">${i === 0 && x.closed_cents > 0 ? '🏆 ' : ''}${esc(x.name)}</b><span class="mut" style="font-size:13px">guests ${x.guests} · events <b style="color:${x.events ? 'var(--pink)' : 'inherit'}">${x.events}</b></span></div>
        <div style="display:grid;grid-template-columns:1fr 1fr;gap:10px;margin-top:8px"><div><div class="lbl">Open orders</div><div class="num"><b style="font-size:20px">${x.open}</b> · ${mt(x.open_cents)}</div></div><div><div class="lbl">Closed orders</div><div class="num"><b style="font-size:20px">${x.closed}</b> · ${mt(x.closed_cents)}</div></div></div></div>`).join('') : '<div class="empty">Nobody has sold anything yet.</div>') + '</div>').join('');
  }

  function eventsView() {
    const v = $('#view'), e = S.ev;
    if (!e) { v.innerHTML = skeleton(4); return loadEvents().then(draw); }
    if (e.err) return (v.innerHTML = `<div class="empty">${esc(e.err)}</div>`);
    const chip = (g, l, n, bad) => `<button data-g="${g}" class="${S.group === g ? 'on' : ''}" style="${bad ? 'border-color:var(--pink)' : ''}">${esc(l)} ${n != null ? `<b>${n}</b>` : ''}</button>`;
    v.innerHTML = state() + `<p class="sub" style="margin:0 2px 10px">${esc(e.site.name)} · this shift${S.site ? '' : ' (choose a site in the menu for another)'}</p>
      <div class="chips" id="gchips">${chip('', 'All', Object.values(e.counts).reduce((a, b) => a + b, 0))}${Object.keys(e.groups).filter((g) => e.counts[g]).map((g) => chip(g, e.groups[g], e.counts[g], e.danger_by_group[g])).join('')}<button data-d="1" class="${S.danger ? 'on' : ''}" style="border-color:var(--pink)">Dangerous only</button></div>` +
      (e.events.length ? e.events.map((x) => `<div class="card" style="padding:12px;${x.danger ? 'border-color:var(--pink);background:rgba(253,110,136,.12)' : ''}"><div style="display:flex;justify-content:space-between;gap:10px"><span class="mut num">${new Date(x.at).toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' })}</span><span class="num"><b>${x.cents != null ? mt(x.cents) : ''}</b></span></div><div style="margin-top:4px"><b>${x.order_id ? '#' + x.order_id + ' · ' : ''}${esc(x.label)}</b>${x.detail ? ` <span class="mut">(${esc(x.detail)})</span>` : ''}</div><div class="mut" style="font-size:13px">${esc(x.who || '')}</div></div>`).join('') : '<div class="empty">No events of this kind in the current shift.</div>');
    $('#gchips').onclick = (ev) => { const b = ev.target.closest('button'); if (!b) return; if (b.dataset.d) S.danger = !S.danger; else S.group = b.dataset.g; S.ev = null; draw(); };
  }

  function ordersView() {
    const j = S.live, v = $('#view'); if (!j) return (v.innerHTML = skeleton(4));
    const sc = scope(); if (!sc.length) return (v.innerHTML = state() + '<div class="empty">No live data yet.</div>');
    const all = sc.flatMap((s) => (s.orders || []).map((o) => ({ ...o, site: s.name })));
    const secs = [['delivery', 'Deliveries'], ['pickup', 'Pickup'], ['hall', 'Hall']];
    v.innerHTML = state() + secs.map(([k, label]) => {
      const rows = all.filter((o) => o.kind === k), cl = sum(sc, (s) => s.channels[k].closed);
      return `<h2 style="display:flex;justify-content:space-between"><span>${label}</span><span class="num">${rows.length} open / ${cl} closed</span></h2>` + (rows.length ? rows.map((o) => { const min = o.since ? Math.max(0, Math.round((Date.now() - new Date(o.since).getTime()) / 60000)) : null; return `<div class="card" style="padding:12px;display:flex;justify-content:space-between;align-items:center;gap:10px"><div><b class="num" style="font:700 20px var(--head)">${o.id}</b> <span class="mut">${esc(o.where || '')}</span><div class="mut" style="font-size:13px">${esc(o.who)}${S.site ? '' : ' · ' + esc(o.site)}${min != null ? ' · ' + (min >= 60 ? Math.floor(min / 60) + ' h ' + (min % 60) + ' min' : min + ' min') : ''}${o.status === 'guest_bill_printed' ? ' · bill printed' : ''}</div></div><div class="num" style="font:700 19px var(--head);color:${min > 120 ? 'var(--warn)' : 'inherit'}">${mt(o.cents)}</div></div>`; }).join('') : '<div class="empty" style="padding:10px">None open.</div>');
    }).join('');
  }

  const VIEWS = { '#/home': homeView, '#/monitor': monitorView, '#/revenue': revenueView, '#/waiters': waitersView, '#/events': eventsView, '#/orders': ordersView };
  function loginView() {
    if (UI.device && !UI.device()) return UI.registerView(loginView);   // this phone has to be set up first
    $('#bar').innerHTML = ''; tabs([], '');
    $('#view').innerHTML = `<div class="login"><img src="mark.png" alt="MensaOS"><h1>Smart Control</h1><p class="sub">Revenue, tables, staff and events, live.</p>
      <label>Email</label><input id="em" type="email" autocomplete="username" autocapitalize="off"><label>Password</label><input id="pw" type="password" autocomplete="current-password"><button class="btn" id="go">Sign in</button><p class="err" id="le"></p></div>`;
    $('#go').onclick = async () => {
      $('#le').textContent = ''; let r;
      try { r = await api('POST', '/auth/login', { email: $('#em').value.trim(), password: $('#pw').value, app: 'control', device_name: ls.get('c.device', 'Phone') }); } catch (e) { $('#le').textContent = 'No connection to the server.'; return; }
      if (!r.ok) { $('#le').textContent = r.j.error || 'Could not sign in.'; return; }
      S.token = r.j.token; S.user = r.j.user; ls.set('c.token', S.token); ls.set('c.user', S.user); start(); load(true); location.hash = '#/home';
    };
  }
  function draw() {
    const h = location.hash || '#/home';
    if (!S.token) return loginView();
    if (h === '#/login') { location.hash = '#/home'; return; }
    bar(); tabs(TABS, h === '#/monitor' ? '#/home' : h);
    (VIEWS[h] || homeView)();
  }
  window.addEventListener('hashchange', () => { S.ev = null; draw(); if (S.token) load(); });
  document.addEventListener('visibilitychange', () => { if (!document.hidden) tick(); });
  function start() { if (!S.timer) S.timer = setInterval(tick, 3000); }
  draw(); if (S.token) { load(true); start(); }
  if ('serviceWorker' in navigator) navigator.serviceWorker.register('/app/control/sw.js', { scope: '/app/control/' }).catch(() => {});
})();
