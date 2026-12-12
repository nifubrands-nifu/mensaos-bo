'use strict';
// MensaOS Staff: a person's own profile (as HR holds it), schedule, leave and performance, and where they stand against colleagues.
// It only ever shows the signed-in person's own records, plus names and one figure per colleague on the leaderboards.
(function () {
  const { $, esc, ls, num, money, delta, ago, dlabel, initials, toast, sheet, tabs, header, skeleton, area, bars, ring, Offline } = UI;
  const S = { token: ls.get('f.token', ''), user: ls.get('f.user', null), unread: 0, period: ls.get('f.period', 'month'), board: 0 };
  const api = UI.client('/api/v1/app', () => S.token, (m) => signedOut(m));
  const TABS = () => [['#/home', 'Home', 'home'], ['#/tasks', 'Tasks', 'tasks'], ['#/perf', 'Me', 'chart'], ['#/board', 'Ranks', 'trophy'], ['#/leave', 'Leave', 'leave'], ['#/me', 'Profile', 'user']];
  const NAMES = { week: 'This week', month: 'This month', quarter: '90 days' };
  document.addEventListener('click', (e) => { const g = e.target.closest('[data-go]'); if (g) { e.preventDefault(); location.hash = g.dataset.go; } if (e.target.closest('#out')) signOut(); });
  function signedOut(m) { ['f.token', 'f.user', 'f.home', 'f.tasks', 'f.sops'].forEach(ls.del); S.token = ''; S.user = null; location.hash = '#/login'; m && toast(m); }
  async function signOut() { try { await api('POST', '/auth/logout', {}); } catch (e) { /* the token expires by itself */ } signedOut(); }
  const bell = () => `<button data-go="#/alerts" aria-label="Alerts">🔔${S.unread ? `<span class="badge">${S.unread}</span>` : ''}</button>`;
  const fail = (r, el) => { el.innerHTML = `<div class="empty">${esc(r && r.j && r.j.error || 'Could not load. Pull down to try again.')}</div>`; };
  const greet = () => { const h = new Date().getHours(); return h < 12 ? 'Good morning' : h < 18 ? 'Good afternoon' : 'Good evening'; };
  const hm = (t) => t;
  const dur = (a, b, br) => { const m = (x) => +x.slice(0, 2) * 60 + +x.slice(3, 5); let d = m(b) - m(a); if (d <= 0) d += 1440; d -= br || 0; return num(d / 60, 1) + ' h'; };
  /** What the headline figure is for each kind of work. */
  function measure(p) {
    const k = p.kind;
    if (k === 'sales' && p.sales) return { label: 'Sales', value: money(p.sales.total_cents, p.currency, true), change: p.sales.before_cents ? (p.sales.total_cents - p.sales.before_cents) / p.sales.before_cents * 100 : null, series: p.sales.daily.map((d) => ({ x: dlabel(d.date, { day: 'numeric', month: 'short' }), y: d.cents })), fmt: (v) => UI.moneyT(v, '', true) };
    if (k === 'production' && p.production) return { label: 'Kitchen output', value: num(p.production.qty, 0) + ' <small>portions &amp; units</small>', change: p.production.qty_before ? (p.production.qty - p.production.qty_before) / p.production.qty_before * 100 : null, series: null };
    if (k === 'stock' && p.counts) return { label: 'Stock counts done', value: num(p.counts.done, 0), change: p.counts.before ? (p.counts.done - p.counts.before) / p.counts.before * 100 : null, series: null };
    const a = p.attendance; return { label: 'Hours worked', value: num(a.hours, 1) + ' <small>h</small>', change: a.hours_before ? (a.hours - a.hours_before) / a.hours_before * 100 : null, series: p.hours_daily.map((d) => ({ x: dlabel(d.date, { day: 'numeric', month: 'short' }), y: d.hours })), fmt: (v) => num(v, 1) + ' h' };
  }
  const hero = (p, title) => {
    const m = measure(p);
    return `<div class="card hero"><div class="lbl">${esc(title)} · ${esc(m.label)}</div><div style="display:flex;justify-content:space-between;align-items:flex-end;gap:10px;margin:8px 0 4px"><div class="big">${m.value}</div>${delta(m.change)}</div>` +
      (m.series && m.series.length > 1 ? area(m.series, { fmt: m.fmt, h: 140, label: m.label + ' per day' }) : '<div style="height:6px"></div>') +
      (p.rank ? `<div style="margin-top:12px"><span class="pill pink">#${p.rank.position} of ${p.rank.of} in your team</span></div>` : '') + '</div>';
  };

  // ---------------------------------------------------------------- sign in
  function loginView() {
    if (UI.device && !UI.device()) return UI.registerView(loginView);   // this phone has to be set up first
    $('#bar').innerHTML = ''; tabs([], '');
    $('#view').innerHTML = `<div class="login"><img src="mark.png" alt="MensaOS"><h1>MensaOS Staff</h1><p class="sub">Sign in with the email and password you use for the Back Office. HR must have linked your login to your staff record.</p>
      <label>Email</label><input id="em" type="email" autocomplete="username" autocapitalize="off"><label>Password</label><input id="pw" type="password" autocomplete="current-password"><button class="btn" id="go">Sign in</button><div id="le" class="err"></div></div>`;
    $('#go').onclick = async () => {
      $('#le').textContent = ''; let r;
      try { r = await api('POST', '/auth/login', { email: $('#em').value.trim(), password: $('#pw').value, app: 'staff', device_name: ls.get('f.device', 'Phone') }); } catch (e) { $('#le').textContent = 'No connection to the Back Office.'; return; }
      if (!r.ok) { $('#le').textContent = r.j.error || 'Could not sign in.'; return; }
      S.token = r.j.token; S.user = r.j.user; ls.set('f.token', S.token); ls.set('f.user', S.user); location.hash = '#/home';
    };
  }

  // ---------------------------------------------------------------- home
  async function homeView() {
    header('MensaOS', { right: bell() }); tabs(TABS(), '#/home'); const v = $('#view'); v.innerHTML = skeleton(3);
    let r, sc, stale = false; const cached = ls.get('f.home', null);
    try { [r, sc] = await Promise.all([api('GET', '/staff/home'), api('GET', '/staff/schedule')]); } catch (e) { r = null; }
    if (r && !r.ok) { fail(r, v); return; }
    let j, sched;
    if (r) { j = r.j; sched = sc && sc.ok ? sc.j : { shifts: [] }; ls.set('f.home', { j, sched }); } else if (cached) { j = cached.j; sched = cached.sched; stale = true; } else { v.innerHTML = '<div class="empty">No connection.</div>'; return; }
    S.unread = j.unread || 0; header('MensaOS', { right: bell() });
    const w = j.week, upcoming = (sched.shifts || []).slice(0, 4), today = new Date().toISOString().slice(0, 10), ns = j.next_shift;
    const shiftCard = ns ? `<div class="card"><h3>${ns.date === today ? 'Today\'s shift' : 'Next shift'}<a class="more" href="#/schedule" data-go="#/schedule">Schedule ›</a></h3><div style="display:flex;gap:14px;align-items:center"><div class="ava" style="border-radius:14px;width:56px;height:56px;flex-direction:column;line-height:1.05"><span style="font-size:11px;letter-spacing:.1em">${esc(dlabel(ns.date, { weekday: 'short' }).toUpperCase())}</span><span style="font-size:20px">${new Date(ns.date + 'T12:00').getDate()}</span></div>
      <div class="n" style="flex:1"><div class="head" style="font-size:22px">${hm(ns.start)} – ${hm(ns.end)}</div><div class="mut">${esc(ns.site || '')}${ns.role ? ' · ' + esc(ns.role) : ''} · ${dur(ns.start, ns.end, ns.break_minutes)}</div></div></div>` +
      (upcoming.length > 1 ? upcoming.slice(1).map((s) => `<div class="kv"><span>${esc(dlabel(s.date))}</span><b>${hm(s.start)} – ${hm(s.end)}</b></div>`).join('') : '') + '</div>'
      : '<div class="card"><h3>Schedule</h3><div class="empty" style="padding:10px">No shifts published for you yet.</div></div>';
    const bal = (j.balances || []).filter((b) => b.annual_days > 0 || b.balance !== 0).slice(0, 3);
    v.innerHTML = (stale ? '<div class="stale">No connection: showing what this phone last received.</div>' : '') +
      `<div class="hello">${greet()}, ${esc(j.me.first_name || j.me.name)}</div><p class="sub">${esc([j.me.title, j.me.department].filter(Boolean).join(' · '))}</p>` +
      (j.on_leave_today ? '<div class="stale" style="color:var(--seal);background:rgba(219,242,252,.08);border-color:var(--line)">You are on approved leave today. Enjoy the rest.</div>' : '') +
      hero(w, 'This week') +
      `<div class="grid2" style="margin-bottom:12px"><div class="kpi"><span class="lbl">Hours</span><span class="v">${num(w.attendance.hours, 1)} <small>h</small></span><span class="s">${w.attendance.days} day${w.attendance.days === 1 ? '' : 's'} worked</span></div>
      <div class="kpi"><span class="lbl">On time</span><span class="v">${w.attendance.on_time_pct == null ? '–' : w.attendance.on_time_pct + '<small>%</small>'}</span><span class="s">${w.attendance.late ? w.attendance.late + ' late' : 'no late arrivals'}</span></div></div>` +
      taskCard(j.tasks) +
      sopCard(j.sops) +
      shiftCard +
      (bal.length ? `<div class="card"><h3>Leave balance<a class="more" href="#/leave" data-go="#/leave">Request ›</a></h3>${bal.map((b) => `<div style="margin-bottom:12px"><div class="kv" style="border:0;padding:0 0 6px"><span>${esc(b.name)}</span><b>${num(b.balance, 1)} days</b></div><div class="pbar"><i style="width:${b.annual_days ? Math.max(0, Math.min(100, b.balance / b.annual_days * 100)) : 0}%"></i></div></div>`).join('')}${j.pending_leave ? `<span class="pill warn">${j.pending_leave} request${j.pending_leave === 1 ? '' : 's'} waiting</span>` : ''}</div>` : '');
  }

  // ---------------------------------------------------------------- performance
  const periodChips = (key, set) => `<div class="chips">${Object.keys(NAMES).map((k) => `<button data-p="${k}" class="${S.period === k ? 'on' : ''}">${NAMES[k]}</button>`).join('')}</div>`;
  function bindPeriod(reload) { $('#view').onclick = (e) => { const b = e.target.closest('[data-p]'); if (b) { S.period = b.dataset.p; ls.set('f.period', S.period); reload(); } }; }
  async function perfView() {
    header('My performance', { right: bell() }); tabs(TABS(), '#/perf'); const v = $('#view'); v.innerHTML = periodChips() + skeleton(3);
    let r; try { r = await api('GET', '/staff/performance?period=' + S.period); } catch (e) { v.innerHTML = '<div class="empty">No connection.</div>'; return; }
    if (!r.ok) { fail(r, v); return; }
    const p = r.j, a = p.attendance, judged = a.on_time_pct != null;
    let k = '';
    if (p.sales) k = [['Orders', num(p.sales.orders, 0)], ['Average check', money(p.sales.avg_check_cents, p.currency, true)], ['Guests served', num(p.sales.guests, 0)], ['Per hour', a.hours ? money(Math.round(p.sales.total_cents / a.hours), p.currency, true) : '–']].map((x) => `<div class="kpi"><span class="lbl">${x[0]}</span><span class="v">${x[1]}</span></div>`).join('');
    else if (p.production) k = [['Batches', num(p.production.orders, 0)], ['Output', num(p.production.qty, 0)]].map((x) => `<div class="kpi"><span class="lbl">${x[0]}</span><span class="v">${x[1]}</span></div>`).join('');
    $('#view').innerHTML = periodChips() + hero(p, NAMES[S.period]) + (k ? `<div class="grid2" style="margin-bottom:12px">${k}</div>` : '') +
      `<div class="card"><h3>Time keeping</h3><div class="ringwrap">${ring(judged ? a.on_time_pct : 0, { sub: 'on time', text: judged ? a.on_time_pct + '%' : '–', color: judged && a.on_time_pct < 80 ? 'var(--warn)' : 'var(--ok)' })}
      <div style="flex:1"><div class="kv" style="padding-top:0"><span>Days worked</span><b>${a.days}</b></div><div class="kv"><span>Hours</span><b>${num(a.hours, 1)} h</b></div><div class="kv"><span>Late arrivals</span><b>${a.late}</b></div></div></div></div>` +
      (p.hours_daily.length ? `<div class="card"><h3>Hours per day</h3>${bars(p.hours_daily.map((d) => ({ x: dlabel(d.date, { day: 'numeric' }), y: d.hours })), { peak: true, label: 'Hours per day' })}</div>` : '');
    bindPeriod(perfView);
  }

  // ---------------------------------------------------------------- leaderboard
  const unitVal = (u, x, cur) => u === 'money' ? money(x.value, cur, true) : u === 'qty' ? num(x.value, 0) + ' <small>units</small>' : u === 'hours' ? num(x.value, 1) + ' <small>h</small>' : u === 'pct' ? (x.value == null ? '–' : x.value + '<small>%</small>') : num(x.value, 0);
  async function boardView() {
    header('Leaderboard', { right: bell() }); tabs(TABS(), '#/board'); const v = $('#view'); v.innerHTML = periodChips() + skeleton(3);
    let r, home = ls.get('f.home', null); try { r = await api('GET', '/staff/leaderboard?period=' + S.period); } catch (e) { v.innerHTML = '<div class="empty">No connection.</div>'; return; }
    if (!r.ok) { fail(r, v); return; }
    const boards = r.j.boards, b = boards[Math.min(S.board, boards.length - 1)], cur = home && home.j.week.currency;
    const rows = b.rows, top = rows.filter((x) => x.rank <= 3).slice(0, 3), rest = rows.filter((x) => x.rank > 3);
    const pod = (x, cls) => x ? `<div class="pod ${cls}"><div class="rk">#${x.rank}</div><div class="ava">${esc(initials(x.name))}</div><b>${esc(x.name)}${x.me ? ' (you)' : ''}</b><div class="v">${unitVal(b.unit, x, cur)}</div></div>` : '<div></div>';
    const meRow = rows.find((x) => x.me);
    $('#view').innerHTML = periodChips() + `<div class="tabs" style="margin-bottom:12px">${boards.map((x, i) => `<button data-b="${i}" class="${i === S.board ? 'on' : ''}">${esc(x.title)}</button>`).join('')}</div>` +
      (rows.length ? (top.length >= 3 ? `<div class="podium">${pod(top[1], 'p2')}${pod(top[0], 'p1')}${pod(top[2], 'p3')}</div>` : '') +
        `<div class="card">${(top.length >= 3 ? rest : rows).map((x) => `<div class="row ${x.me ? 'me' : ''}"><span class="rk">${x.rank}</span><div class="ava">${esc(initials(x.name))}</div><div class="n"><b>${esc(x.name)}${x.me ? ' · you' : ''}</b><span class="mut">${esc(x.title || '')}${x.on_time_pct != null ? (x.title ? ' · ' : '') + x.on_time_pct + '% on time' : ''}</span></div><div class="p">${unitVal(b.unit, x, cur)}</div></div>`).join('') || '<div class="empty">That is everyone.</div>'}</div>` +
        (meRow ? `<p class="sub center">You are #${meRow.rank} of ${b.size}.</p>` : '') : '<div class="empty">No one has figures for this period yet.</div>');
    $('#view').onclick = (e) => { const p = e.target.closest('[data-p]'); if (p) { S.period = p.dataset.p; ls.set('f.period', S.period); boardView(); } const t = e.target.closest('[data-b]'); if (t) { S.board = +t.dataset.b; boardView(); } };
  }

  // ---------------------------------------------------------------- procedures (SOPs)
  const sopCard = (x) => `<div class="card"><h3>Procedures<a class="more" href="#/sops" data-go="#/sops">Open ›</a></h3><div class="kv" style="border:0"><span>${x && x.to_read ? 'Waiting for your acknowledgement' : 'Read the procedures for your work'}</span>${x && x.to_read ? `<b style="color:var(--warn)">${x.to_read}</b>` : ''}</div></div>`;
  /** The text is plain: # heading, "1." steps and "-" bullets. Escape first, then format, so nothing in it can run. */
  function sopBody(t) {
    return String(t).split(/\r?\n/).map((l) => { const e = esc(l); if (/^#\s+/.test(l)) return `<h4 style="margin:14px 0 4px">${esc(l.replace(/^#\s+/, ''))}</h4>`; if (/^\d+\.\s+/.test(l)) return `<p style="margin:4px 0 4px 4px"><b>${esc(l.match(/^\d+\./)[0])}</b> ${esc(l.replace(/^\d+\.\s+/, ''))}</p>`; if (/^-\s+/.test(l)) return `<p style="margin:2px 0 2px 10px">• ${esc(l.replace(/^-\s+/, ''))}</p>`; return e.trim() ? `<p style="margin:6px 0">${e}</p>` : ''; }).join('');
  }
  async function sopsView(arg) {
    header(arg ? 'Procedure' : 'Procedures', { back: arg ? '#/sops' : '#/home' }); const v = $('#view'); v.innerHTML = skeleton(3);
    if (arg) {
      let r; try { r = await api('GET', '/staff/sops/' + arg); } catch (e) { const c = ls.get('f.sop.' + arg, null); if (c) { draw(c, true); return; } v.innerHTML = '<div class="empty">No connection.</div>'; return; }
      if (!r.ok) { fail(r, v); return; } ls.set('f.sop.' + arg, r.j); draw(r.j, false);
      function draw(j, stale) {
        const s = j.sop;
        v.innerHTML = (stale ? '<div class="stale">Offline: showing the copy saved on this phone.</div>' : '') + `<div class="card"><h3 style="margin-top:0">${esc(s.title)}</h3><div class="mut">Version ${s.version} · ${esc(s.published || '')}</div>${s.change_note && s.version > 1 ? `<div class="stale" style="margin-top:8px">What changed: ${esc(s.change_note)}</div>` : ''}${sopBody(s.body)}</div>` +
          (s.required ? (s.acknowledged ? '<div class="card ok center">You have acknowledged this version.</div>' : '<button class="btn" id="ack">I have read and understood this</button>') : '');
        const b = $('#ack'); if (b) b.onclick = async () => { b.disabled = true; let x; try { x = await api('POST', `/staff/sops/${s.id}/ack`, {}); } catch (e) { toast('No connection. Try again when you are back online.'); b.disabled = false; return; } if (!x.ok) { toast(x.j.error || 'Could not save'); b.disabled = false; return; } toast('Thank you'); sopsView(arg); };
      }
      return;
    }
    let r; try { r = await api('GET', '/staff/sops'); } catch (e) { const c = ls.get('f.sops', null); if (c) { list(c, true); return; } v.innerHTML = '<div class="empty">No connection.</div>'; return; }
    if (!r.ok) { fail(r, v); return; } ls.set('f.sops', r.j); list(r.j, false);
    function list(j, stale) {
      v.innerHTML = (stale ? '<div class="stale">Offline: showing your last list.</div>' : '') + (j.sops.length ? j.sops.map((s) => `<a class="card" href="#/sop/${s.id}" style="display:block;text-decoration:none;color:inherit"><div style="display:flex;justify-content:space-between;gap:10px"><b>${esc(s.title)}</b>${s.required && !s.acknowledged ? '<span class="pill warn">' + (s.updated ? 'New version' : 'To read') + '</span>' : s.required ? '<span class="pill ok">Acknowledged</span>' : '<span class="pill">Library</span>'}</div><div class="mut">Version ${s.version}</div></a>`).join('') : '<div class="empty">No procedures yet.</div>');
    }
  }

  // ---------------------------------------------------------------- tasks
  const taskCard = (t) => !t || !t.total ? '' : `<div class="card"><h3>Today's tasks<a class="more" href="#/tasks" data-go="#/tasks">Open ›</a></h3><div class="kv" style="border:0"><span>${t.open ? t.open + ' to do' : 'All handed in'}</span><b${t.overdue ? ' style="color:var(--bad)"' : ''}>${t.overdue ? t.overdue + ' overdue' : t.total + ' today'}</b></div></div>`;
  const TPILL = { open: ['', 'To do'], in_progress: ['warn', 'Doing'], submitted: ['ok', 'Handed in'], verified: ['ok', 'Checked'], overdue: ['bad', 'Overdue'] };
  async function tasksView() {
    header('Tasks', { right: bell() }); tabs(TABS(), '#/tasks'); const v = $('#view'); v.innerHTML = skeleton(3);
    let r; try { r = await api('GET', '/staff/tasks'); } catch (e) { const c = ls.get('f.tasks', null); if (c) { draw(c, true); return; } v.innerHTML = '<div class="empty">No connection.</div>'; return; }
    if (!r.ok) { fail(r, v); return; }
    ls.set('f.tasks', r.j); draw(r.j, false);
    function draw(j, stale) {
      const m = j.month || {};
      v.innerHTML = (stale ? '<div class="stale">Offline: showing your last list. Ticking and handing in need a connection.</div>' : '') +
        `<div class="grid2" style="margin-bottom:12px"><div class="kpi"><span class="lbl">Handed in on time</span><span class="v">${m.on_time_pct == null ? '–' : m.on_time_pct + '<small>%</small>'}</span><span class="s">this month</span></div>
        <div class="kpi"><span class="lbl">Sent back</span><span class="v">${num(m.rework || 0, 0)}</span><span class="s">for fixing, this month</span></div></div>` +
        (m.inspection && m.inspection.count ? `<div class="kpi" style="margin-bottom:12px"><span class="lbl">Spot-check score</span><span class="v">${m.inspection.enough ? m.inspection.avg_pct + '<small>%</small>' : '–'}</span><span class="s">${m.inspection.enough ? m.inspection.count + ' checks this month' : (m.inspection.count) + ' check' + (m.inspection.count === 1 ? '' : 's') + ' so far. The score shows after 3.'}</span></div>` : '') +
        (j.tasks.length ? j.tasks.map((t) => {
          const p = TPILL[t.label] || TPILL[t.status] || ['', t.label];
          return `<div class="card" data-t="${t.id}"><div style="display:flex;justify-content:space-between;gap:10px;align-items:flex-start"><div><b>${esc(t.title)}</b><div class="mut">Due ${esc(t.due_local)}${t.minutes ? ' · ' + t.minutes + ' min' : ''}${t.priority === 2 ? ' · high priority' : ''}${t.pool ? ' · shared' : ''}</div></div><span class="pill ${p[0]}">${p[1]}</span></div>` +
            (t.reject_reason ? `<div class="stale" style="margin-top:8px">Sent back: ${esc(t.reject_reason)}</div>` : '') + (t.instructions ? `<p class="mut" style="margin:8px 0 0">${esc(t.instructions)}</p>` : '') +
            (t.steps.length ? `<div class="pbar" style="margin:10px 0"><i style="width:${Math.round(t.steps_done / t.steps.length * 100)}%"></i></div>` + t.steps.map((s, i) => `<label class="opt" style="display:flex;gap:8px;padding:6px 0"><input type="checkbox" data-step="${i}" ${s.done ? 'checked' : ''} ${t.status === 'open' || t.status === 'in_progress' ? '' : 'disabled'}> <span>${esc(s.text)}</span></label>`).join('') : '') +
            (t.photo_required || t.photos.length ? `<div class="photos" style="display:flex;flex-wrap:wrap;gap:8px;margin:10px 0 4px">${t.photos.map((pid) => `<span style="position:relative"><img data-ph="${t.id}/${pid}" alt="Photo" style="width:72px;height:72px;object-fit:cover;border-radius:10px;background:rgba(219,242,252,.08)">${t.status === 'open' || t.status === 'in_progress' ? `<button data-rm="${t.id}/${pid}" aria-label="Remove photo" style="position:absolute;top:-6px;right:-6px;width:22px;height:22px;border-radius:99px;border:0;background:var(--bad);color:#070D22;font-weight:700">×</button>` : ''}</span>`).join('')}${(t.status === 'open' || t.status === 'in_progress') && !t.pool ? `<label class="btn sec sm" style="margin:0;display:inline-flex;align-items:center;cursor:pointer">📷 ${t.photos.length ? 'Add photo' : 'Take photo'}${t.photo_required && !t.photos.length ? ' (needed)' : ''}<input type="file" accept="image/*" capture="environment" data-up="${t.id}" hidden></label>` : ''}</div>` : '') +
            (t.pool ? '<button class="btn" data-a="claim">Take this task</button>' : (t.status === 'open' || t.status === 'in_progress') ? '<button class="btn" data-a="submit">Hand in</button>' : t.verify_note ? `<p class="mut">${esc(t.verify_note)}</p>` : '') + '</div>';
        }).join('') : '<div class="empty">Nothing for you today.</div>');
    }
    /** Photos are private, so they are fetched with the token and shown from memory. */
    function loadPhotos() { v.querySelectorAll('img[data-ph]').forEach(async (im) => { try { const res = await fetch('/api/v1/app/staff/tasks/' + im.dataset.ph.replace('/', '/photos/'), { headers: { Authorization: 'Bearer ' + S.token } }); if (res.ok) im.src = URL.createObjectURL(await res.blob()); } catch (er) { /* offline: the box stays empty */ } }); }
    /** Shrink a phone photo before sending it: 1280 px on the long side, JPEG. Falls back to the original if the browser cannot. */
    function shrink(file) { return new Promise((ok) => { const img = new Image(), u = URL.createObjectURL(file); img.onload = () => { const k = Math.min(1, 1280 / Math.max(img.width, img.height)), c = document.createElement('canvas'); c.width = Math.round(img.width * k); c.height = Math.round(img.height * k); c.getContext('2d').drawImage(img, 0, 0, c.width, c.height); c.toBlob((b) => ok(b || file), 'image/jpeg', 0.75); URL.revokeObjectURL(u); }; img.onerror = () => ok(file); img.src = u; }); }
    loadPhotos();
    if (v.__up) v.removeEventListener('change', v.__up);
    v.__up = async (e) => {
      const up = e.target.closest('[data-up]'); if (!up || !up.files[0]) return; const id = up.dataset.up; toast('Sending photo…'); const fd = new FormData(); fd.append('photo', await shrink(up.files[0]), 'photo.jpg'); let res, j = null;
      try { res = await fetch('/api/v1/app/staff/tasks/' + id + '/photos', { method: 'POST', headers: { Authorization: 'Bearer ' + S.token, Accept: 'application/json' }, body: fd }); j = await res.json(); } catch (er) { toast('No connection. Try again when you are back online.'); return; }
      if (!j || !j.ok) { toast((j && j.error) || 'Could not send the photo'); return; } tasksView();
    };
    v.addEventListener('change', v.__up);
    v.onchange = async (e) => { const c = e.target.closest('[data-step]'); if (!c) return; const id = c.closest('[data-t]').dataset.t; c.disabled = true; let x; try { x = await api('POST', `/staff/tasks/${id}/tick`, { index: +c.dataset.step, done: c.checked }); } catch (er) { toast('No connection.'); c.checked = !c.checked; c.disabled = false; return; } if (!x.ok) { toast(x.j.error || 'Could not save'); } tasksView(); };
    v.onclick = async (e) => {
      const rm = e.target.closest('[data-rm]'); if (rm) { const [tid, pid] = rm.dataset.rm.split('/'); rm.disabled = true; let x; try { x = await api('DELETE', `/staff/tasks/${tid}/photos/${pid}`); } catch (er) { toast('No connection.'); rm.disabled = false; return; } if (!x.ok) toast(x.j.error || 'Could not remove'); tasksView(); return; }
      const b = e.target.closest('[data-a]'); if (!b) return; const id = b.closest('[data-t]').dataset.t, a = b.dataset.a; let note = null;
      if (a === 'submit') { note = prompt('Anything to tell your supervisor? (optional)') ; if (note === null) note = ''; }
      b.disabled = true; let x; try { x = await api('POST', `/staff/tasks/${id}/${a}`, { note }); } catch (er) { toast('No connection. Try again when you are back online.'); b.disabled = false; return; }
      toast(x.ok ? (a === 'claim' ? 'It is yours' : 'Handed in') : (x.j.error || 'Could not do that')); tasksView();
    };
  }

  // ---------------------------------------------------------------- leave
  const PILL = { requested: ['warn', 'Waiting'], approved: ['ok', 'Approved'], rejected: ['bad', 'Not approved'], cancelled: ['', 'Withdrawn'] };
  async function leaveView() {
    header('Leave', { right: bell() }); tabs(TABS(), '#/leave'); const v = $('#view'); v.innerHTML = skeleton(3);
    let r; try { r = await api('GET', '/staff/leave'); } catch (e) { v.innerHTML = '<div class="empty">No connection. Leave can only be requested online.</div>'; return; }
    if (!r.ok) { fail(r, v); return; }
    const j = r.j;
    v.innerHTML = `<div class="grid2" style="margin-bottom:12px">${j.balances.map((b) => `<div class="kpi"><span class="lbl">${esc(b.name)}</span><span class="v">${num(b.balance, 1)} <small>days</small></span><div class="pbar"><i style="width:${b.annual_days ? Math.max(0, Math.min(100, b.balance / b.annual_days * 100)) : 0}%"></i></div><span class="s">${b.pending ? num(b.pending, 1) + ' waiting · ' : ''}${b.annual_days ? 'of ' + num(b.annual_days, 0) + ' a year' : b.allow_negative ? 'no limit' : ''}</span></div>`).join('')}</div>
      <button class="btn" id="ask">Request leave</button><h2>Your requests</h2><div class="card">${j.requests.map((x) => `<div class="row"><div class="n"><b>${esc(x.type)} · ${num(x.days, 1)} day${x.days === 1 ? '' : 's'}</b><span class="mut">${esc(dlabel(x.from))}${x.to !== x.from ? ' to ' + esc(dlabel(x.to)) : ''}${x.half_day ? ' (half day)' : ''}${x.status === 'rejected' && x.reason ? ' · ' + esc(x.reason) : ''}</span></div>
      <span class="pill ${(PILL[x.status] || [''])[0]}">${(PILL[x.status] || ['', x.status])[1]}</span>${x.status === 'requested' ? `<button class="btn sec sm" data-cx="${x.id}">Withdraw</button>` : ''}</div>`).join('') || '<div class="empty">No leave requests yet.</div>'}</div>`;
    $('#ask').onclick = () => requestSheet(j.balances);
    v.onclick = async (e) => { const c = e.target.closest('[data-cx]'); if (!c) return; c.disabled = true; let x; try { x = await api('POST', `/staff/leave/${c.dataset.cx}/cancel`, {}); } catch (er) { toast('No connection.'); c.disabled = false; return; } toast(x.ok ? 'Request withdrawn' : (x.j.error || 'Could not withdraw')); leaveView(); };
  }
  function requestSheet(balances) {
    const t0 = new Date().toISOString().slice(0, 10);
    const s = sheet(`<h2>Request leave</h2><label>Type</label><select id="lt">${balances.map((b) => `<option value="${b.id}">${esc(b.name)} (${num(b.balance - b.pending, 1)} left)</option>`).join('')}</select>
      <div class="grid2"><div><label>From</label><input id="lf" type="date" value="${t0}"></div><div><label>To</label><input id="lto" type="date" value="${t0}"></div></div>
      <label class="opt" style="margin-top:10px"><input type="checkbox" id="hd"> Half day (one date only)</label><label>Note for your manager (optional)</label><input id="ln" maxlength="255">
      <button class="btn" id="send">Send request</button><button class="btn sec" id="no">Cancel</button><div id="le" class="err"></div>`);
    s.onclick = async (e) => {
      if (e.target === s || e.target.id === 'no') return sheet(null); if (e.target.id !== 'send') return;
      e.target.disabled = true; $('#le').textContent = ''; let r;
      try { r = await api('POST', '/staff/leave', { leave_type_id: +$('#lt').value, from: $('#lf').value, to: $('#lto').value || $('#lf').value, half_day: $('#hd').checked, note: $('#ln').value || null }); } catch (er) { $('#le').textContent = 'No connection. Try again when you are back online.'; e.target.disabled = false; return; }
      if (!r.ok) { $('#le').textContent = r.j.error || 'Could not send the request.'; e.target.disabled = false; return; }
      sheet(null); toast('Sent: ' + r.j.days + ' day' + (r.j.days === 1 ? '' : 's') + ' waiting for approval'); leaveView();
    };
  }

  // ---------------------------------------------------------------- schedule
  async function scheduleView() {
    header('Schedule', { back: '#/home' }); tabs(TABS(), '#/home'); const v = $('#view'); v.innerHTML = skeleton(3);
    let r; try { r = await api('GET', '/staff/schedule'); } catch (e) { const c = ls.get('f.home', null); if (!c) { v.innerHTML = '<div class="empty">No connection.</div>'; return; } r = { ok: true, j: c.sched }; }
    if (!r.ok) { fail(r, v); return; }
    const j = r.j;
    v.innerHTML = `<p class="sub">The next three weeks, as published by your manager.</p>` + (j.shifts.length ? `<div class="card">${j.shifts.map((s) => `<div class="row"><div class="ava" style="border-radius:12px;flex-direction:column;line-height:1.05"><span style="font-size:10px;letter-spacing:.08em">${esc(dlabel(s.date, { weekday: 'short' }).toUpperCase())}</span><span>${new Date(s.date + 'T12:00').getDate()}</span></div><div class="n"><b>${hm(s.start)} – ${hm(s.end)}</b><span class="mut">${esc(s.site || '')}${s.role ? ' · ' + esc(s.role) : ''}${s.notes ? ' · ' + esc(s.notes) : ''}</span></div><span class="mut">${dur(s.start, s.end, s.break_minutes)}</span></div>`).join('')}</div>` : '<div class="card"><div class="empty">No shifts published yet.</div></div>') +
      (j.leave.length ? '<h2>Approved leave</h2><div class="card">' + j.leave.map((l) => `<div class="kv"><span>${esc(l.type)}</span><b>${esc(dlabel(l.from))}${l.to !== l.from ? ' – ' + esc(dlabel(l.to)) : ''}</b></div>`).join('') + '</div>' : '') +
      (j.holidays.length ? '<h2>Public holidays</h2><div class="card">' + j.holidays.map((h) => `<div class="kv"><span>${esc(h.name)}</span><b>${esc(dlabel(h.date))}</b></div>`).join('') + '</div>' : '');
  }

  // ---------------------------------------------------------------- profile
  async function meView() {
    header('Profile', { right: bell() }); tabs(TABS(), '#/me'); const v = $('#view'); v.innerHTML = skeleton(3);
    let r; try { r = await api('GET', '/staff/profile'); } catch (e) { v.innerHTML = '<div class="empty">No connection.</div>'; return; }
    if (!r.ok) { fail(r, v); return; }
    const p = r.j.profile, kv = (a, b) => b ? `<div class="kv"><span>${a}</span><b>${esc(b)}</b></div>` : '';
    v.innerHTML = `<div class="card hero center"><div class="ava lg" style="margin:0 auto 10px">${esc(initials(p.name))}</div><div class="head" style="font-size:24px">${esc(p.name)}</div><div class="mut">${esc([p.title, p.department].filter(Boolean).join(' · '))}</div><div style="margin-top:10px"><span class="pill">${esc(p.number || '')}</span> <span class="pill ok">${esc(p.status)}</span></div></div>
      <div class="card"><h3>Your details</h3>${kv('Email', p.email)}${kv('Phone', p.phone)}${kv('Started', p.start_date ? dlabel(p.start_date, { day: 'numeric', month: 'short', year: 'numeric' }) : '')}${kv('With us', p.tenure)}${kv('Reports to', p.manager)}<p class="mut" style="margin:10px 0 0;font-size:13px">These details are kept by HR. Ask HR if something is wrong.</p></div>` +
      (p.sites.length ? `<div class="card"><h3>Where you work</h3>${p.sites.map((s) => `<div class="kv"><span>${esc(s.site)}</span><b>${s.primary ? 'Main site' : 'Also'}</b></div>`).join('')}</div>` : '') +
      (p.documents.length ? `<div class="card"><h3>Your documents</h3>${p.documents.map((d) => `<div class="kv"><span>${esc(d.title)}</span><b>${d.expires_on ? `<span class="pill ${d.expired ? 'bad' : d.expiring ? 'warn' : ''}">${d.expired ? 'Expired' : d.expiring ? 'Expires' : 'Valid to'} ${esc(dlabel(d.expires_on, { day: 'numeric', month: 'short', year: 'numeric' }))}</span>` : '<span class="pill">No expiry</span>'}</b></div>`).join('')}</div>` : '') +
      '<button class="btn sec" id="out">Sign out</button>';
  }

  // ---------------------------------------------------------------- alerts
  async function alertsView() {
    header('Alerts', { back: '#/home' }); tabs(TABS(), ''); const v = $('#view'); v.innerHTML = skeleton(2);
    let r; try { r = await api('GET', '/staff/notifications'); } catch (e) { v.innerHTML = '<div class="empty">No connection.</div>'; return; }
    if (!r.ok) { fail(r, v); return; }
    v.innerHTML = r.j.notifications.length ? `<div class="card">${r.j.notifications.map((n) => `<div class="row"><div class="n"><b>${esc(n.title)}</b><span class="mut">${esc(n.body || '')}</span></div><span class="mut" style="font-size:12px">${esc(ago(String(n.at).replace(' ', 'T') + 'Z'))}</span></div>`).join('')}</div>` : '<div class="empty">Nothing new. Leave decisions will appear here.</div>';
    api('POST', '/staff/notifications/read', {}).then(() => { S.unread = 0; }).catch(() => {});
  }

  function route() {
    const h = location.hash || '#/home'; sheet(null);
    if (!S.token && h !== '#/login') { location.hash = '#/login'; return; }
    window.scrollTo(0, 0);
    if (h.startsWith('#/sop/')) { sopsView(h.slice(6)); return; }
    ({ '#/login': loginView, '#/sops': () => sopsView(), '#/tasks': tasksView, '#/perf': perfView, '#/board': boardView, '#/leave': leaveView, '#/me': meView, '#/schedule': scheduleView, '#/alerts': alertsView }[h] || homeView)();
  }
  window.addEventListener('hashchange', route);
  if ('serviceWorker' in navigator) navigator.serviceWorker.register('/app/staff/sw.js', { scope: '/app/staff/' }).catch(() => {});
  route();
})();
