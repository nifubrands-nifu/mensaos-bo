'use strict';
// MensaOS Owner: the whole business at a glance (sales, money, costs, people) and the decisions waiting for you.
// It reads, and it decides; nothing else. The last figures are kept on the phone, so the screens still open with no signal.
(function () {
  const { $, esc, ls, num, compact, money, moneyT, delta, ago, dlabel, initials, toast, sheet, tabs, header, skeleton, area, bars, hbars, donut, ring, bullet, Offline } = UI;
  const S = { token: ls.get('o.token', ''), user: ls.get('o.user', null), unread: 0, approvals: 0, period: ls.get('o.period', '7d'), site: ls.get('o.site', ''), sites: ls.get('o.sites', []), plugins: ls.get('o.plugins', []), opsTab: 'live', opsSev: '' };
  const api = UI.client('/api/v1/app', () => S.token, (m) => signedOut(m));
  const KIND = { count: 'Stock count', po: 'Purchase order', leave: 'Leave request', exp: 'Expense claim' }, DECIDABLE = Object.keys(KIND);
  const PERIODS = { today: 'Today', '7d': '7 days', '30d': '30 days', '90d': '90 days' };
  const TABS = () => [['#/home', 'Overview', 'chart']].concat(S.plugins.includes('smart_ops') ? [['#/ops', 'Smart Ops', 'pulse']] : [], [['#/money', 'Money', 'wallet'], ['#/costs', 'Costs', 'cost'], ['#/people', 'People', 'people'], ['#/inbox', 'Inbox', 'inbox', S.approvals || 0]]);
  document.addEventListener('click', (e) => { const g = e.target.closest('[data-go]'); if (g) { e.preventDefault(); location.hash = g.dataset.go; } if (e.target.closest('#out')) signOut(); });
  function signedOut(m) { Object.keys(localStorage).filter((k) => k.startsWith('o.')).forEach((k) => ls.del(k)); S.token = ''; S.user = null; location.hash = '#/login'; m && toast(m); }
  async function signOut() { try { await api('POST', '/auth/logout', {}); } catch (e) { /* expires by itself */ } signedOut(); }
  const bell = () => `<button data-go="#/alerts" aria-label="Alerts">🔔${S.unread ? `<span class="badge">${S.unread}</span>` : ''}</button>`;
  const top = (title, eyebrow) => header(title, { eyebrow: eyebrow, right: bell() });

  /** Fetch a business view, keep the answer for offline, and say when it is old. */
  async function load(path) {
    const q = `${path}?period=${S.period}${S.site ? '&site=' + S.site : ''}`, key = 'o.c.' + q;
    try {
      const r = await api('GET', q);
      if (r.ok) { ls.set(key, r.j); if (r.j.sites_all) { S.sites = r.j.sites_all; ls.set('o.sites', S.sites); } return { j: r.j }; }
      return { err: r.status === 403 ? 'Your role cannot see this section.' : (r.j.error || 'Could not load.') };
    } catch (e) { const c = ls.get(key, null); return c ? { j: c, stale: true } : { err: 'No connection.' }; }
  }
  const controls = (withSite) => `<div class="chips">${Object.keys(PERIODS).map((k) => `<button data-p="${k}" class="${S.period === k ? 'on' : ''}">${PERIODS[k]}</button>`).join('')}` +
    (withSite !== false && S.sites.length > 1 ? `<select id="siteSel" aria-label="Site"><option value="">All sites</option>${S.sites.map((s) => `<option value="${s.id}" ${String(s.id) === String(S.site) ? 'selected' : ''}>${esc(s.name)}</option>`).join('')}</select>` : '') + '</div>';
  function bindControls(reload) {
    const v = $('#view');
    v.onclick = (e) => { const b = e.target.closest('[data-p]'); if (b) { S.period = b.dataset.p; ls.set('o.period', S.period); reload(); } };
    v.onchange = (e) => { if (e.target.id === 'siteSel') { S.site = e.target.value; ls.set('o.site', S.site); reload(); } };
  }
  const stale = (x) => x.stale ? '<div class="stale">No connection: showing the last figures this phone received.</div>' : '';
  const sec = (t, body, more) => `<div class="card"><h3>${t}${more || ''}</h3>${body}</div>`;
  const kpi = (l, v, s) => `<div class="kpi"><span class="lbl">${l}</span><span class="v">${v}</span>${s ? `<span class="s">${s}</span>` : ''}</div>`;
  const pct = (v) => v == null ? '–' : num(v, 1) + '<small>%</small>';
  const rangeText = (j) => j.from === j.to ? dlabel(j.from, { weekday: 'long', day: 'numeric', month: 'long' }) : dlabel(j.from, { day: 'numeric', month: 'short' }) + ' – ' + dlabel(j.to, { day: 'numeric', month: 'short' });

  // ---------------------------------------------------------------- sign in
  function loginView() {
    if (UI.device && !UI.device()) return UI.registerView(loginView);   // this phone has to be set up first
    $('#bar').innerHTML = ''; tabs([], '');
    $('#view').innerHTML = `<div class="login"><img src="mark.png" alt="MensaOS"><h1>MensaOS Owner</h1><p class="sub">How the business is doing, and what needs your decision.</p>
      <label>Email</label><input id="em" type="email" autocomplete="username" autocapitalize="off"><label>Password</label><input id="pw" type="password" autocomplete="current-password"><button class="btn" id="go">Sign in</button><div id="le" class="err"></div></div>`;
    $('#go').onclick = async () => {
      $('#le').textContent = ''; let r;
      try { r = await api('POST', '/auth/login', { email: $('#em').value.trim(), password: $('#pw').value, app: 'owner', device_name: ls.get('o.device', 'Phone') }); } catch (e) { $('#le').textContent = 'No connection to the Back Office.'; return; }
      if (!r.ok) { $('#le').textContent = r.j.error || 'Could not sign in.'; return; }
      S.token = r.j.token; S.user = r.j.user; ls.set('o.token', S.token); ls.set('o.user', S.user); location.hash = '#/home';
    };
  }
  async function pulse() { try { const r = await api('GET', '/owner/summary'); if (r.ok) { S.unread = r.j.unread || 0; S.approvals = r.j.approvals || 0; S.plugins = r.j.plugins || []; ls.set('o.plugins', S.plugins); return r.j; } } catch (e) { /* offline */ } return null; }

  // ---------------------------------------------------------------- overview (sales)
  async function homeView() {
    top('Business', dlabel(new Date().toISOString(), { weekday: 'long', day: 'numeric', month: 'long' })); tabs(TABS(), '#/home'); const v = $('#view'); v.innerHTML = controls() + skeleton(3);
    const [x, pl] = await Promise.all([load('/owner/sales'), pulse()]); top('Business', dlabel(new Date().toISOString(), { weekday: 'long', day: 'numeric', month: 'long' })); tabs(TABS(), '#/home');
    if (x.err) { v.innerHTML = controls() + `<div class="empty">${esc(x.err)}</div>`; bindControls(homeView); return; }
    const j = x.j, k = j.kpi, cur = j.currency, one = j.period === 'today';
    const hourly = j.by_hour.slice(5).concat(j.by_hour.slice(0, 5)).filter((h, i, a) => true);
    const peak = j.by_hour.reduce((a, h) => h.cents > a.cents ? h : a, { cents: 0, hour: 0 });
    v.innerHTML = stale(x) + controls() +
      (S.approvals ? `<button class="tile" data-go="#/inbox" style="border-color:rgba(253,110,136,.5)"><b>${S.approvals} waiting for your decision</b><small>Stock counts, purchase orders, leave and expenses</small></button>` : '') +
      `<div class="card hero"><div class="lbl">Sales · ${esc(rangeText(j))}</div><div style="display:flex;justify-content:space-between;align-items:flex-end;gap:10px;margin:8px 0 6px"><div class="big">${money(k.total_cents, cur, true)}</div>${delta(k.change_pct)}</div>` +
      (one ? bars(hourly.map((h) => ({ x: String(h.hour), y: h.cents })), { peak: true, labels: 8, label: 'Sales by hour' }) : area(j.daily.map((d) => ({ x: dlabel(d.date, { day: 'numeric', month: 'short' }), y: d.cents })), { fmt: (c) => moneyT(c, '', true), label: 'Sales per day' })) + '</div>' +
      `<div class="grid2" style="margin-bottom:12px">${kpi('Orders', num(k.orders, 0), delta(k.orders_change_pct))}${kpi('Average check', money(k.avg_check_cents, cur, true), k.per_guest_cents ? moneyT(k.per_guest_cents, cur, true) + ' per guest' : '')}${kpi('Discounts', money(k.discount_cents, cur, true), k.refunded_cents ? moneyT(k.refunded_cents, cur, true) + ' refunded' : 'no refunds')}${kpi('Voided orders', num(k.voids, 0), k.voids ? moneyT(k.void_cents, cur, true) + ' lost' : 'none')}</div>` +
      (!one && peak.cents ? sec('Busiest hours', bars(hourly.map((h) => ({ x: String(h.hour), y: h.cents })), { peak: true, labels: 8, label: 'Sales by hour of day' }) + `<p class="mut" style="margin:8px 0 0">Peak trading is around <b style="color:var(--ink)">${String(peak.hour).padStart(2, '0')}:00</b>.</p>`) : '') +
      `<div class="cols">${sec('Sites', j.by_site.map((s) => `<div class="row"><div class="n"><b>${esc(s.name)}</b><span class="${s.online ? 'ok' : 'err'}">${s.online ? '● till online' : '● not heard from ' + ago(s.last_seen_at)}</span></div><div style="text-align:right"><div class="p">${money(s.cents, '', true)}</div><span class="mut">${s.orders} orders</span></div></div>`).join('') || '<div class="empty">No sites.</div>')}
      ${sec('Top sellers', hbars(j.top_items.map((x) => ({ name: x.name, value: x.cents, label: moneyT(x.cents, '', true) })), { mono: true }))}</div>` +
      `<div class="cols" style="margin-top:12px">${sec('Categories', donut(j.categories.map((c) => ({ name: c.name, value: c.cents })), { center: moneyT(k.total_cents, '', true), centerSub: cur, label: 'Sales by category' }))}${sec('How guests paid', donut(j.payments.map((c) => ({ name: c.name, value: c.cents })), { center: String(j.payments.length), centerSub: 'methods', label: 'Payment methods' }))}</div>` +
      (j.order_types.length > 1 ? sec('Order types', hbars(j.order_types.map((o) => ({ name: o.name, value: o.cents, label: moneyT(o.cents, '', true) + ' · ' + o.orders })))) : '') +
      (j.other_currency_sales ? `<p class="mut center">${j.other_currency_sales} sale(s) in another currency are not in these figures.</p>` : '');
    bindControls(homeView);
  }


  // ---------------------------------------------------------------- Smart Ops (plugin): the live floor and the sensitive operations
  let opsTimer = null;
  const SEV = { high: 'bad', medium: 'warn', low: '' };
  async function opsView() {
    clearInterval(opsTimer); top('Smart Ops', 'Live from the tills'); tabs(TABS(), '#/ops'); const v = $('#view'); v.innerHTML = skeleton(3);
    const draw = async (quiet) => {
      if (location.hash !== '#/ops') { clearInterval(opsTimer); return; }
      const live = S.opsTab === 'live', q = live ? '/owner/smartops/live' : `/owner/smartops/events?days=7${S.opsSev ? '&severity=' + S.opsSev : ''}`, url = q + (S.site ? (q.includes('?') ? '&' : '?') + 'site=' + S.site : ''), key = 'o.c.' + url;
      let r, st = false; try { r = await api('GET', url); if (r.ok) ls.set(key, r.j); } catch (e) { const c = ls.get(key, null); if (c) { r = { ok: true, j: c }; st = true; } else { v.innerHTML = '<div class="empty">No connection.</div>'; return; } }
      if (!r.ok) { v.innerHTML = tabsBar() + `<div class="empty">${esc(r.j.error || 'Could not load.')}</div>`; bindOps(); return; }
      if (r.j.sites_all) { S.sites = r.j.sites_all; ls.set('o.sites', S.sites); }
      v.innerHTML = (st ? '<div class="stale">No connection: showing the last figures this phone received.</div>' : '') + tabsBar() + (live ? liveHtml(r.j) : activityHtml(r.j)); bindOps();
    };
    const tabsBar = () => `<div class="chips"><button data-ot="live" class="${S.opsTab === 'live' ? 'on' : ''}">Live floor</button><button data-ot="events" class="${S.opsTab === 'events' ? 'on' : ''}">Sensitive operations</button>` +
      (S.sites.length > 1 ? `<select id="siteSel" aria-label="Site"><option value="">All sites</option>${S.sites.map((s) => `<option value="${s.id}" ${String(s.id) === String(S.site) ? 'selected' : ''}>${esc(s.name)}</option>`).join('')}</select>` : '') + '</div>';
    const bindOps = () => {
      v.onclick = (e) => { const b = e.target.closest('[data-ot]'); if (b) { S.opsTab = b.dataset.ot; opsView(); } const f = e.target.closest('[data-sev]'); if (f) { S.opsSev = f.dataset.sev; opsView(); } };
      v.onchange = (e) => { if (e.target.id === 'siteSel') { S.site = e.target.value; ls.set('o.site', S.site); opsView(); } };
    };
    const liveHtml = (j) => j.sites.map((s) => {
      const k = s.kpis, st = s.stale;
      if (!s.available) return sec(esc(s.site.name), '<div class="empty">This site has not sent its floor yet. It appears within a minute of the till syncing.</div>');
      const colour = { free: 'rgba(255,255,255,.08)', occupied: 'rgba(63,179,127,.35)', bill: 'rgba(253,110,136,.4)' };
      return `<div class="card hero"><div class="lbl">${esc(s.site.name)} · ${st ? `<span class="err">not reporting (${ago(s.captured_at)})</span>` : '<span class="ok">● live</span>'}</div>
        <div style="display:flex;align-items:center;gap:16px;margin-top:10px">${ring(k.occupancy_pct, { sub: 'occupied', text: k.tables_occupied + '/' + k.tables_total })}<div><div class="big">${money(k.open_value_cents, j.currency, true)}</div><p class="mut" style="margin:4px 0 0">on ${k.open_bills} open bill${k.open_bills === 1 ? '' : 's'} · ${k.guests} guests</p></div></div></div>
        <div class="grid2" style="margin-bottom:12px">${kpi('Waiters serving', num(k.waiters_active, 0), k.staff_clocked_in + ' clocked in')}${kpi('Waiting to pay', num(k.bills_waiting_payment, 0), 'bill printed')}${kpi('Voids today', num(k.voids_today, 0), '')}${kpi('Sensitive today', num(k.sensitive_today, 0), 'see the other tab')}</div>` +
        s.sections.map((x) => sec(esc(x.name), `<p class="mut" style="margin:0 0 8px">${x.occupied} of ${x.total} tables in use</p><div style="display:grid;grid-template-columns:repeat(auto-fill,minmax(74px,1fr));gap:6px">${x.tables.map((t) => `<div title="${esc(t.waiter || '')}" style="border-radius:10px;padding:7px 6px;text-align:center;background:${colour[t.status]};font-size:12px"><b>${esc(t.label)}</b><br><span class="mut">${t.status === 'free' ? t.seats + ' seats' : t.guests + ' guests'}</span>${t.status !== 'free' ? '<br>' + moneyT(t.total_cents, '', true) : ''}</div>`).join('')}</div>`)).join('') +
        sec('Waiters', s.waiters.length ? s.waiters.map((w) => `<div class="row"><div class="ava">${esc(initials(w.name))}</div><div class="n"><b>${esc(w.name)}</b><span class="mut">${w.open_orders} bill${w.open_orders === 1 ? '' : 's'} · ${w.guests} guests · oldest ${w.oldest_minutes} min</span></div><div class="p">${money(w.open_value_cents, j.currency, true)}</div></div>`).join('') : '<div class="empty">No open bills.</div>') +
        sec('Open bills', s.orders.length ? s.orders.slice(0, 40).map((o) => `<div class="row"><div class="n"><b>${esc(o.place)}${o.bill_printed ? ' · bill printed' : ''}${o.held ? ' · held' : ''}</b><span class="${o.minutes_open >= 120 ? 'err' : 'mut'}">${esc(o.waiter)} · ${o.guests} guests · ${o.items} items · ${o.minutes_open} min</span></div><div class="p">${money(o.total_cents, j.currency, true)}</div></div>`).join('') : '<div class="empty">Nothing open right now.</div>') +
        (s.long_open.length ? sec('Open for a long time', s.long_open.map((o) => `<div class="row"><div class="n"><b>${esc(o.place)}</b><span class="err">${esc(o.waiter)} · ${o.minutes_open} min</span></div><div class="p">${money(o.total_cents, j.currency, true)}</div></div>`).join('')) : '');
    }).join('') + '<p class="mut center">Refreshes every 15 seconds.</p>';
    const activityHtml = (j) => `<div class="chips">${['', 'high', 'medium', 'low'].map((x) => `<button data-sev="${x}" class="${S.opsSev === x ? 'on' : ''}">${x ? x[0].toUpperCase() + x.slice(1) : 'All'}</button>`).join('')}</div>` +
      `<div class="card hero"><div class="lbl">Last 7 days</div><div class="big">${j.high_today} <small>serious today</small></div></div>` +
      (j.summary.length ? sec('What happened', hbars(j.summary.map((x) => ({ name: x.label, value: x.count, label: x.count + (x.cents ? ' · ' + moneyT(x.cents, '', true) : '') })))) : '') +
      (j.by_person.length ? sec('Most involved', hbars(j.by_person.map((x) => ({ name: x.name, value: x.count, label: String(x.count) })), { mono: true })) : '') +
      sec('Latest', j.events.length ? j.events.map((e) => `<div class="row"><div class="n"><b><span class="${SEV[e.severity]}">${esc(e.title)}</span></b><span class="mut">${[e.place, e.actor, e.authorised_by ? 'approved by ' + e.authorised_by : '', e.reason].filter(Boolean).map(esc).join(' · ')}</span><span class="mut">${esc(ago(e.at))}</span></div><div class="p">${e.amount_cents != null ? money(e.amount_cents, j.currency, true) : ''}</div></div>`).join('') : '<div class="empty">Nothing in this period.</div>');
    await draw(); opsTimer = setInterval(() => draw(true), 15000);
  }

  // ---------------------------------------------------------------- money
  async function moneyView() {
    top('Money'); tabs(TABS(), '#/money'); const v = $('#view'); v.innerHTML = controls() + skeleton(3);
    const x = await load('/owner/money'); tabs(TABS(), '#/money');
    if (x.err) { v.innerHTML = controls() + `<div class="empty">${esc(x.err)}</div>`; bindControls(moneyView); return; }
    const j = x.j, e = j.expenses, c = j.cash, cur = j.currency, src = e.by_source;
    v.innerHTML = stale(x) + controls() +
      (c ? `<div class="card hero"><div class="lbl">Cash and bank balances</div><div class="big" style="margin:8px 0 12px">${money(c.total_cents, cur, true)}</div>${hbars(c.accounts.map((a) => ({ name: a.name, value: Math.max(0, a.cents), label: moneyT(a.cents, '', true) })), { mono: true })}</div>
        <div class="grid3" style="margin-bottom:12px"><div class="kpi"><span class="lbl">Owed</span><span class="v" style="font-size:18px">${money(c.owed_cents, '', true)}</span><span class="s">suppliers</span></div><div class="kpi" style="${c.overdue_cents ? 'border-color:var(--bad)' : ''}"><span class="lbl">Overdue</span><span class="v" style="font-size:18px">${money(c.overdue_cents, '', true)}</span><span class="s">${c.overdue_cents ? 'pay soon' : 'all current'}</span></div><div class="kpi"><span class="lbl">Due 7 days</span><span class="v" style="font-size:18px">${money(c.due_week_cents, '', true)}</span><span class="s">to suppliers</span></div></div>` : '') +
      `<div class="card ${c ? '' : 'hero'}"><div class="lbl">Expenses · ${esc(rangeText(j))}</div><div style="display:flex;justify-content:space-between;align-items:flex-end;gap:10px;margin:8px 0 4px"><div class="big">${money(e.total_cents, cur, true)}</div>${delta(e.change_pct, true)}</div>
        <p class="mut" style="margin:0 0 10px">${e.pct_of_sales != null ? num(e.pct_of_sales, 1) + '% of sales' : 'No sales in this period'} · claims, petty cash and monthly bills</p>${bars(e.weekly.map((w) => ({ x: w.label, y: w.cents })), { peak: true, labels: 4, label: 'Expenses per week' })}<p class="mut" style="margin:6px 0 0;font-size:12.5px">Per week, last 8 weeks</p></div>` +
      `<div class="cols">${sec('Where it went', donut(e.by_category.map((x) => ({ name: x.name, value: x.cents })), { center: moneyT(e.total_cents, '', true), centerSub: cur, label: 'Expenses by category' }))}${sec('How it was paid', hbars([{ name: 'Expense claims', value: src.claims, label: moneyT(src.claims, '', true) }, { name: 'Petty cash', value: src.petty, label: moneyT(src.petty, '', true) }, { name: 'Monthly bills', value: src.bills, label: moneyT(src.bills, '', true) }], { mono: true }) + (e.pending_claims ? `<p style="margin:10px 0 0"><span class="pill warn">${e.pending_claims} claim${e.pending_claims === 1 ? '' : 's'} waiting for approval</span></p>` : ''))}</div>` +
      (j.bills_due.length ? sec('Bills to pay', j.bills_due.map((b) => `<div class="row"><div class="n"><b>${esc(b.name)}</b><span class="${b.overdue ? 'err' : 'mut'}">${b.overdue ? 'Overdue · ' : 'Due '}${esc(dlabel(b.due))}</span></div><div class="p">${money(b.cents, cur, true)}</div></div>`).join('')) : '') +
      (j.petty.length ? sec('Petty cash boxes', j.petty.map((p) => `<div style="margin-bottom:12px"><div class="kv" style="border:0;padding:0 0 6px"><span>${esc(p.name)}</span><b>${moneyT(p.balance_cents, cur, true)} <span class="mut" style="font-weight:400">of ${moneyT(p.float_cents, '', true)}</span></b></div><div class="pbar ${p.float_cents && p.balance_cents / p.float_cents < 0.25 ? 'pk' : ''}"><i style="width:${p.float_cents ? Math.max(2, Math.min(100, p.balance_cents / p.float_cents * 100)) : 0}%"></i></div></div>`).join('')) : '') +
      (j.payroll_cost_cents ? sec('Payroll cost', `<div class="big">${money(j.payroll_cost_cents, cur, true)}</div><p class="mut" style="margin:6px 0 0">Employer cost of payroll runs ending in this period.</p>`) : '');
    bindControls(moneyView);
  }

  // ---------------------------------------------------------------- costs
  async function costsView() {
    top('Costs'); tabs(TABS(), '#/costs'); const v = $('#view'); v.innerHTML = controls() + skeleton(3);
    const x = await load('/owner/costs'); tabs(TABS(), '#/costs');
    if (x.err) { v.innerHTML = controls() + `<div class="empty">${esc(x.err)}</div>`; bindControls(costsView); return; }
    const j = x.j, f = j.food_cost, w = j.wastage, cur = j.currency, st = j.stock_takes, ST = { complete: ['ok', 'Done'], running: ['warn', 'Running'], missed: ['bad', 'Missed'], upcoming: ['', 'Later'] };
    const fchg = f && f.pct != null && f.before_pct != null ? (f.pct - f.before_pct) / (f.before_pct || 1) * 100 : null;
    v.innerHTML = stale(x) + controls() +
      (f && f.pct != null ? `<div class="card hero"><div class="lbl">Food cost · ${esc(rangeText(j))}</div><div style="display:flex;justify-content:space-between;align-items:flex-end;margin:8px 0 2px"><div class="big">${num(f.pct, 1)}<small>%</small></div>${delta(fchg, true)}</div>${bullet(f.pct, f.target_pct)}
        <div class="grid2" style="margin-top:12px"><div><div class="lbl">Sales costed</div><b class="head" style="font-size:18px">${money(f.revenue_cents, cur, true)}</b></div><div><div class="lbl">Margin</div><b class="head" style="font-size:18px">${money(f.margin_cents, cur, true)}</b></div></div></div>
        <div class="cols">${sec('By category', hbars(f.by_category.filter((c) => c.pct != null).map((c) => ({ name: c.name, value: c.pct, label: num(c.pct, 1) + '%' })), { mono: true }))}${sec('Highest food cost', f.worst.map((i) => `<div class="row"><div class="n"><b>${esc(i.name)}</b><span class="mut">${moneyT(i.revenue_cents, '', true)} sold</span></div><span class="pill ${i.pct > f.target_pct ? 'bad' : ''}">${num(i.pct, 1)}%</span></div>`).join('') || '<div class="empty">Nothing to flag.</div>')}</div>` +
        sec('Best margins', f.best.map((i) => `<div class="row"><div class="n"><b>${esc(i.name)}</b><span class="mut">food cost ${num(i.pct, 1)}%</span></div><div class="p">${money(i.margin_cents, cur, true)}</div></div>`).join(''))
        : sec('Food cost', '<div class="empty">No recipes are costed for what was sold in this period. Add recipes in the Back Office to see food cost here.</div>')) +
      `<div class="card ${f && f.pct != null ? '' : 'hero'}"><div class="lbl">Wastage · ${esc(rangeText(j))}</div><div style="display:flex;justify-content:space-between;align-items:flex-end;gap:10px;margin:8px 0 4px"><div class="big">${money(w.total_cents, cur, true)}</div>${delta(w.change_pct, true)}</div>
        <p class="mut" style="margin:0 0 10px">${w.pct_of_sales != null ? num(w.pct_of_sales, 2) + '% of sales · ' : ''}${w.entries} write-off${w.entries === 1 ? '' : 's'}</p>${bars(w.daily.map((d) => ({ x: dlabel(d.date, { day: 'numeric' }), y: d.cents })), { peak: true, labels: 6, label: 'Wastage per day' })}</div>` +
      `<div class="cols">${sec('Why stock was written off', donut(w.by_reason.map((r) => ({ name: r.name, value: r.cents })), { center: moneyT(w.total_cents, '', true), centerSub: cur, label: 'Wastage by reason' }))}${sec('Most wasted', hbars(w.by_item.map((i) => ({ name: i.name, value: i.cents, label: moneyT(i.cents, '', true) })), { mono: true }))}</div>` +
      (st.total ? sec('Stock taking today', `<div class="ringwrap" style="margin-bottom:10px">${ring(st.total ? st.complete / st.total * 100 : 0, { sub: 'shifts done', text: st.complete + '/' + st.total, color: st.missed ? 'var(--warn)' : 'var(--ok)' })}<div style="flex:1;color:var(--mut)">${st.missed ? `<span class="pill bad">${st.missed} missed</span> ` : ''}${st.running ? `<span class="pill warn">${st.running} running</span>` : ''}</div></div>` +
        st.shifts.map((s) => `<div class="row"><div class="n"><b>${esc(s.name)} · ${esc(s.site)}</b><span class="mut">${esc(s.starts_at)}–${esc(s.ends_at)} · ${esc(s.team.join(', '))}</span></div><div style="text-align:right"><b>${s.done}/${s.takes}</b><div><span class="pill ${ST[s.state][0]}">${ST[s.state][1]}</span></div></div></div>`).join('')) : '') +
      (j.stock ? sec('Stock to reorder', (j.stock.low_list.length ? j.stock.low_list.map((i) => `<div class="row"><div class="n"><b>${esc(i.name)}</b><span class="mut">reorder at ${num(i.level, 1)} ${esc(i.unit)}</span></div><span class="pill ${i.on_hand <= 0 ? 'bad' : 'warn'}">${num(i.on_hand, 1)} ${esc(i.unit)}</span></div>`).join('') : '<div class="empty">Everything is above its reorder level.</div>') + (j.stock.low > j.stock.low_list.length ? `<p class="mut" style="margin:8px 0 0">+ ${j.stock.low - j.stock.low_list.length} more at or below reorder level</p>` : '')) : '');
    bindControls(costsView);
  }

  // ---------------------------------------------------------------- people
  async function peopleView() {
    top('People'); tabs(TABS(), '#/people'); const v = $('#view'); v.innerHTML = controls() + skeleton(3);
    const x = await load('/owner/people'); tabs(TABS(), '#/people');
    if (x.err) { v.innerHTML = controls() + `<div class="empty">${esc(x.err)}</div>`; bindControls(peopleView); return; }
    const j = x.j, cur = j.currency;
    v.innerHTML = stale(x) + controls() +
      `<div class="card hero"><div class="lbl">Your team · ${esc(rangeText(j))}</div><div style="display:flex;align-items:center;gap:16px;margin-top:10px">${ring(j.on_time_pct == null ? 0 : j.on_time_pct, { sub: 'on time', text: j.on_time_pct == null ? '–' : j.on_time_pct + '%', color: j.on_time_pct != null && j.on_time_pct < 80 ? 'var(--warn)' : 'var(--ok)' })}<div style="flex:1"><div class="kv" style="padding-top:0"><span>Active staff</span><b>${j.headcount}</b></div><div class="kv"><span>On shift now</span><b>${j.on_shift_now}</b></div><div class="kv"><span>Hours worked</span><b>${num(j.hours, 0)} h</b></div></div></div></div>` +
      `<div class="grid2" style="margin-bottom:12px">${kpi('Sales per labour hour', j.sales_per_labour_hour_cents == null ? '–' : money(j.sales_per_labour_hour_cents, cur, true), num(j.labour_hours, 0) + ' h clocked')}${kpi('Overtime', num(j.overtime_hours, 1) + ' <small>h</small>', j.overtime_hours ? 'above the weekly limit' : 'none')}${kpi('No-shows', num(j.no_shows, 0), 'rostered, never clocked in')}${kpi('Late most', j.late_most.length ? esc(j.late_most[0].name) : 'No one', j.late_most.length ? j.late_most[0].on_time_pct + '% on time' : 'everyone on time')}</div>` +
      (j.labour_daily.length > 1 ? sec('Hours worked per day', area(j.labour_daily.map((d) => ({ x: dlabel(d.date, { day: 'numeric', month: 'short' }), y: d.hours })), { fmt: (h) => num(h, 0) + ' h', label: 'Hours per day' })) : '') +
      `<div class="cols">${sec('Top sellers (service)', j.top_sales.map((p, i) => `<div class="row"><span class="rk">${i + 1}</span><div class="ava">${esc(initials(p.name))}</div><div class="n"><b>${esc(p.name)}</b><span class="mut">${p.orders} orders${p.on_time_pct != null ? ' · ' + p.on_time_pct + '% on time' : ''}</span></div><div class="p">${money(p.sales_cents, '', true)}</div></div>`).join('') || '<div class="empty">No attributed sales yet.</div>')}
      ${sec('Best time keepers', j.best_time_keepers.map((p, i) => `<div class="row"><span class="rk">${i + 1}</span><div class="ava">${esc(initials(p.name))}</div><div class="n"><b>${esc(p.name)}</b><span class="mut">${esc(p.department || '')} · ${num(p.hours, 0)} h</span></div><span class="pill ok">${p.on_time_pct}%</span></div>`).join('') || '<div class="empty">No rostered shifts to judge yet.</div>')}</div>` +
      (j.production.length ? sec('Kitchen output', hbars(j.production.map((p) => ({ name: p.name, value: p.qty, label: num(p.qty, 0) + ' · ' + p.orders + ' batches' })), { mono: true })) : '') +
      (j.by_department.length ? sec('Hours by department', hbars(j.by_department.map((d) => ({ name: d.name + ' (' + d.people + ')', value: d.hours, label: num(d.hours, 0) + ' h' })))) : '');
    bindControls(peopleView);
  }

  // ---------------------------------------------------------------- inbox: decisions waiting
  async function inboxView() {
    top('Inbox'); tabs(TABS(), '#/inbox'); const v = $('#view'); v.innerHTML = skeleton(2);
    let r; try { r = await api('GET', '/owner/approvals'); } catch (e) { v.innerHTML = '<div class="empty">No connection.</div>'; return; }
    if (!r.ok) { v.innerHTML = `<div class="empty">${esc(r.j.error || 'Could not load.')}</div>`; return; }
    S.approvals = r.j.items.length; tabs(TABS(), '#/inbox');
    v.innerHTML = r.j.items.length ? '<p class="sub">Waiting for your decision.</p>' + r.j.items.map((i) => `<button class="tile" data-go="#/item/${i.type}/${i.id}"><b>${KIND[i.type] || 'Item'} ${esc(i.number)}${i.site ? ' · ' + esc(i.site) : ''}</b><small>${esc(i.summary)}</small><small>${i.by ? 'from ' + esc(i.by) + ' · ' : ''}${ago(i.at)}</small></button>`).join('') : '<div class="empty" style="padding:50px 10px"><div class="head" style="font-size:22px;color:var(--ink)">All clear</div><p>Nothing is waiting for you.</p></div>';
  }
  async function itemView(type, id) {
    header(KIND[type] || 'Item', { back: '#/inbox' }); tabs(TABS(), '#/inbox'); const v = $('#view'); v.innerHTML = skeleton(2);
    let r, list; try { [r, list] = await Promise.all([api('GET', `/owner/approvals/${type}/${id}`), api('GET', '/owner/approvals')]); } catch (e) { v.innerHTML = '<div class="empty">No connection.</div>'; return; }
    if (!r.ok) { v.innerHTML = `<div class="empty">${esc(r.j.error || 'Could not load.')}</div>`; return; }
    const d = r.j, me = (list.j.items || []).find((x) => x.type === type && x.id === +id), pending = !!me, can = me && me.can_decide, m = (c) => moneyT(c, '', false);
    header(d.number || 'Item', { back: '#/inbox' });
    const body = type === 'leave' ? `<div class="card hero"><div class="lbl">${esc(d.leave_type)}</div><div class="big">${num(d.days, 1)} <small>day${d.days == 1 ? '' : 's'}</small></div><p class="mut" style="margin:6px 0 0">${esc(dlabel(d.starts_on))}${d.ends_on !== d.starts_on ? ' to ' + esc(dlabel(d.ends_on)) : ''}${d.half_day ? ' (half day)' : ''}</p></div><div class="card"><div class="kv"><span>Balance now</span><b>${num(d.balance, 1)} days</b></div>${d.note ? `<div class="kv"><span>Note</span><b>${esc(d.note)}</b></div>` : ''}</div>`
      : type === 'exp' ? `<div class="card hero"><div class="lbl">${esc(d.category || 'Expense')}</div><div class="big">${money(d.amount_cents, d.currency)}</div><p class="mut" style="margin:6px 0 0">${esc(d.description)}</p></div><div class="card"><div class="kv"><span>Date</span><b>${esc(dlabel(d.date))}</b></div>${d.receipt_ref ? `<div class="kv"><span>Receipt</span><b>${esc(d.receipt_ref)}</b></div>` : ''}</div>`
      : type === 'count' ? `<div class="card hero"><div class="lbl">Stock count</div><div class="big">${d.lines.filter((l) => Math.abs(l.variance) > 0.0005).length} <small>differences</small></div></div><div class="card">${d.lines.map((l) => `<div class="row"><div class="n"><b>${esc(l.name)}</b><span class="mut">counted ${num(l.counted, 3)} · books ${num(l.expected, 3)} ${esc(l.unit)}</span></div><b class="${l.variance < 0 ? 'err' : l.variance > 0 ? 'ok' : 'mut'}">${l.variance > 0 ? '+' : ''}${num(l.variance, 3)}</b></div>`).join('')}</div>`
        : `<div class="card hero"><div class="lbl">Purchase order · ${esc(d.supplier || '')}</div><div class="big">${m(d.total_cents)}</div></div><div class="card">${d.lines.map((l) => `<div class="row"><div class="n"><b>${esc(l.name)}</b><span class="mut">${num(l.qty, 3)} ${esc(l.unit)} × ${m(l.unit_cost_cents)}</span></div><b class="p">${m(Math.round(l.qty * l.unit_cost_cents))}</b></div>`).join('')}</div>`;
    v.innerHTML = `<p class="mut">${[d.site, d.supplier, d.claimant, d.employee].filter(Boolean).map(esc).join(' · ')} · ${esc(d.status)}</p>` + (d.notes ? `<p>${esc(d.notes)}</p>` : '') + body +
      (pending ? (can ? '<button class="btn" id="ap">Approve</button><button class="btn sec" id="rj">Send back…</button>' : '<p class="mut">You started this one, so someone else has to approve it.</p>') : '<p class="mut">This is no longer waiting for a decision.</p>') + '<div id="ie" class="err"></div>';
    const decide = async (action, reason) => {
      let x; try { x = await api('POST', `/owner/approvals/${type}/${id}/${action}`, reason ? { reason } : {}); } catch (e) { $('#ie').textContent = 'No connection. Nothing was changed; try again.'; return; }
      if (!x.ok) { $('#ie').textContent = x.j.error || 'Could not do that.'; sheet(null); return; }
      sheet(null); toast(action === 'approve' ? 'Approved' : 'Sent back'); location.hash = '#/inbox';
    };
    if ($('#ap')) $('#ap').onclick = () => {
      const s = sheet(`<h2>Approve ${esc(d.number)}?</h2><p class="mut">${{ count: 'The differences will be posted to stock.', po: 'The order is approved for receiving.', leave: 'The days are taken from the balance.', exp: 'The claim goes to finance to be paid.' }[type] || ''}</p><button class="btn" id="y">Approve</button><button class="btn sec" id="n">Not yet</button>`);
      s.onclick = (e) => { if (e.target.id === 'n' || e.target === s) sheet(null); if (e.target.id === 'y') { e.target.disabled = true; decide('approve'); } };
    };
    if ($('#rj')) $('#rj').onclick = () => {
      const s = sheet('<h2>Send back</h2><label>Reason</label><input id="rs"><button class="btn" id="y">Send back</button><button class="btn sec" id="n">Cancel</button><div id="re" class="err"></div>');
      s.onclick = (e) => { if (e.target.id === 'n' || e.target === s) sheet(null); if (e.target.id === 'y') { const t = $('#rs').value.trim(); if (!t) { $('#re').textContent = 'Give a reason.'; return; } e.target.disabled = true; decide('reject', t); } };
    };
  }

  // ---------------------------------------------------------------- alerts
  async function alertsView() {
    header('Alerts', { back: '#/home' }); tabs(TABS(), ''); const v = $('#view'); v.innerHTML = skeleton(2);
    let r; try { r = await api('GET', '/owner/notifications'); } catch (e) { v.innerHTML = '<div class="empty">No connection.</div>'; return; }
    if (!r.ok) { v.innerHTML = `<div class="empty">${esc(r.j.error || 'Could not load.')}</div>`; return; }
    const pushOk = 'serviceWorker' in navigator && 'PushManager' in window, perm = pushOk ? Notification.permission : 'unsupported';
    v.innerHTML = (perm === 'default' ? '<button class="btn sec" id="pushon">Get an alert when something needs approval, even when the app is closed</button>' : perm === 'denied' ? '<p class="mut">Alerts are blocked in this phone\'s settings.</p>' : perm === 'unsupported' ? '<p class="mut">This phone cannot show alerts when the app is closed. On an iPhone, add the app to the Home Screen first.</p>' : '<p class="ok">Alerts are on for this phone.</p>') +
      (r.j.notifications.length ? '<div class="card">' + r.j.notifications.map((n) => `<div class="row" ${n.data && DECIDABLE.includes(n.data.type) ? `data-go="#/item/${n.data.type}/${n.data.id}"` : ''}><div class="n"><b>${esc(n.title)}</b><span class="mut">${esc(n.body || '')}</span></div><span class="mut" style="font-size:12px">${ago(String(n.at).replace(' ', 'T') + 'Z')}</span></div>`).join('') + '</div>' : '<div class="empty">No alerts.</div>') + '<button class="btn sec" id="out">Sign out</button>';
    api('POST', '/owner/notifications/read', {}).then(() => { S.unread = 0; top('Alerts'); }).catch(() => {});
    const on = $('#pushon'); if (on) on.onclick = enablePush;
  }
  async function enablePush() {
    try {
      if ((await Notification.requestPermission()) !== 'granted') return alertsView();
      const reg = await navigator.serviceWorker.ready, k = await api('GET', '/owner/push/key'); if (!k.ok) throw new Error(k.j.error);
      const raw = atob(k.j.public_key.replace(/-/g, '+').replace(/_/g, '/') + '='.repeat((4 - k.j.public_key.length % 4) % 4)), key = Uint8Array.from(raw, (c) => c.charCodeAt(0));
      const sub = await reg.pushManager.subscribe({ userVisibleOnly: true, applicationServerKey: key }), j = sub.toJSON();
      const r = await api('POST', '/owner/push/subscribe', { endpoint: j.endpoint, keys: j.keys }); if (!r.ok) throw new Error(r.j.error);
      toast('Alerts are on'); alertsView();
    } catch (e) { toast('Could not turn alerts on: ' + (e.message || e)); }
  }
  // new alerts while the app is open: a quiet check, shown as a toast and on the bell
  async function poll() {
    if (!S.token) return;
    try {
      const r = await api('GET', '/owner/notifications'); if (!r.ok) return; const first = r.j.notifications.find((n) => !n.read);
      if (r.j.unread !== S.unread) { const grew = r.j.unread > S.unread; S.unread = r.j.unread; const b = $('#bar [aria-label="Alerts"]'); if (b) b.innerHTML = '🔔' + (S.unread ? `<span class="badge">${S.unread}</span>` : ''); if (grew && first) toast(first.title + (first.body ? ' · ' + first.body : '')); }
    } catch (e) { /* offline */ }
  }
  setInterval(poll, 15000);

  function route() {
    const h = location.hash || '#/home'; sheet(null); clearInterval(opsTimer);
    if (!S.token && h !== '#/login') { location.hash = '#/login'; return; }
    window.scrollTo(0, 0);
    const m = h.match(/^#\/([a-z]+)(?:\/([a-z]+))?(?:\/(\d+))?$/) || [];
    if (m[1] === 'login') return loginView(); if (m[1] === 'ops') return opsView(); if (m[1] === 'money') return moneyView(); if (m[1] === 'costs') return costsView(); if (m[1] === 'people') return peopleView();
    if (m[1] === 'inbox' || m[1] === 'approvals') return inboxView(); if (m[1] === 'item') return itemView(m[2], +m[3]); if (m[1] === 'alerts') return alertsView(); return homeView();
  }
  window.addEventListener('hashchange', route);
  if ('serviceWorker' in navigator) navigator.serviceWorker.register('/app/owner/sw.js', { scope: '/app/owner/' }).catch(() => {});
  route();
})();
