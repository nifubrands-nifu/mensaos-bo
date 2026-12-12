'use strict';
// MensaOS Stock Count: blind counting against the Back Office. Counts are written to the phone first and sent in the background,
// so a dead zone in the cold room loses nothing; the server only ever receives set-this-quantity updates, which are safe to repeat.
(function () {
  const API = '/api/v1/app';
  const $ = (s, r) => (r || document).querySelector(s);
  const esc = (s) => String(s == null ? '' : s).replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
  const ls = { get(k, d) { try { const v = localStorage.getItem(k); return v === null ? d : JSON.parse(v); } catch (e) { return d; } }, set(k, v) { try { localStorage.setItem(k, JSON.stringify(v)); } catch (e) { /* full */ } }, del(k) { try { localStorage.removeItem(k); } catch (e) { /* ignore */ } } };
  const S = { token: ls.get('s.token', ''), user: ls.get('s.user', null), count: null, draft: {}, dirty: new Set(), filter: 'all', scanAdds: ls.get('s.scanAdds', false), sync: null, syncing: false };
  const num = (v) => (Number(v) || 0).toLocaleString(undefined, { maximumFractionDigits: 3 });

  class Net extends Error {}
  async function api(method, path, body) {
    const h = { Accept: 'application/json' }; if (S.token) h.Authorization = 'Bearer ' + S.token; if (body !== undefined) h['Content-Type'] = 'application/json';
    let res; try { res = await fetch(API + path, { method, headers: h, body: body === undefined ? undefined : JSON.stringify(body) }); } catch (e) { throw new Net('offline'); }
    let j = null; try { j = await res.json(); } catch (e) { /* not json */ }
    if (res.status === 401 && S.token && j && j.code === 'TOKEN_INVALID') signedOut('Please sign in again.');
    return { status: res.status, ok: !!(j && j.ok), j: j || { ok: false, error: 'The server answered with something unexpected.' } };
  }

  let toastT; function toast(m) { const t = $('#toast'); t.textContent = m; t.classList.add('on'); clearTimeout(toastT); toastT = setTimeout(() => t.classList.remove('on'), 3000); }
  function sheet(html) { const s = $('#sheet'); if (html === null) { s.hidden = true; s.innerHTML = ''; return; } s.innerHTML = '<div>' + html + '</div>'; s.hidden = false; s.onclick = (e) => { if (e.target === s) sheet(null); }; return s; }
  function bar(title, back) { UI.header(title, { back: back, right: S.token ? '<button id="out" aria-label="Sign out">⎋</button>' : '' }); }
  document.addEventListener('click', (e) => { const g = e.target.closest('[data-go]'); if (g) location.hash = g.dataset.go; if (e.target.closest('#out')) signOut(); });
  function signedOut(m) { ['s.token', 's.user'].forEach(ls.del); S.token = ''; S.user = null; location.hash = '#/login'; m && toast(m); }
  async function signOut() { try { await api('POST', '/auth/logout', {}); } catch (e) { /* token expires by itself */ } signedOut(); }

  // ---------------------------------------------------------------- drafts on the phone
  const dKey = (id) => 's.draft.' + id;
  function loadDraft(id) { const d = ls.get(dKey(id), { v: {}, dirty: [] }); S.draft = d.v || {}; S.dirty = new Set(d.dirty || []); }
  function saveDraft(id) { ls.set(dKey(id), { v: S.draft, dirty: [...S.dirty] }); }
  let flushT;
  function setQty(line, value) {
    const id = S.count.id; if (value === '' || value === null) delete S.draft[line]; else S.draft[line] = value;
    S.dirty.add(line); saveDraft(id); paintSync(); clearTimeout(flushT); flushT = setTimeout(flush, 1500);
  }
  function paintSync() { const e = $('#sync'); if (e) e.innerHTML = S.dirty.size ? `<span class="err">${S.dirty.size} not sent yet</span>` : '<span class="ok">All counts saved</span>'; }
  async function flush() {
    if (S.syncing || !S.count || !S.dirty.size || S.count.status !== 'open') return; S.syncing = true;
    const ids = [...S.dirty]; const sent = {}; ids.forEach((i) => { sent[i] = S.draft[i] === undefined ? '' : S.draft[i]; });
    try {
      const r = await api('PUT', `/stock/counts/${S.count.id}/lines`, { counts: sent });
      if (r.ok) { ids.forEach((i) => { if ((S.draft[i] === undefined ? '' : S.draft[i]) === sent[i]) S.dirty.delete(i); }); saveDraft(S.count.id); }
      else if (r.status === 409) { toast(r.j.error || 'This count can no longer be changed.'); }
      else if (r.status !== 401) toast(r.j.error || 'Could not save');
    } catch (e) { /* offline: stays marked, tried again */ } finally { S.syncing = false; paintSync(); }
  }
  setInterval(() => { if (S.dirty.size) flush(); }, 10000);
  window.addEventListener('online', () => { flush(); });

  // ---------------------------------------------------------------- login
  function loginView() {
    if (UI.device && !UI.device()) return UI.registerView(loginView);   // this phone has to be set up first
    $('#bar').innerHTML = ''; $('#view').innerHTML = `<div class="login"><img src="mark.png" alt="MensaOS"><h1>MensaOS Stock</h1><p class="sub">Count stock with your phone. Sign in with your Back Office login.</p><label>Email</label><input id="em" type="email" autocomplete="username" autocapitalize="off"><label>Password</label><input id="pw" type="password" autocomplete="current-password">
      <button class="btn" id="go">Sign in</button><div id="le" class="err"></div></div>`;
    $('#go').onclick = async () => {
      $('#le').textContent = '';
      let r; try { r = await api('POST', '/auth/login', { email: $('#em').value.trim(), password: $('#pw').value, app: 'stock', device_name: ls.get('s.device', 'Phone') }); } catch (e) { $('#le').textContent = 'No connection to the Back Office.'; return; }
      if (!r.ok) { $('#le').textContent = r.j.error || 'Could not sign in.'; return; }
      S.token = r.j.token; S.user = r.j.user; ls.set('s.token', S.token); ls.set('s.user', S.user); location.hash = '#/home';
    };
  }

  // ---------------------------------------------------------------- home
  async function homeView() {
    bar('Stock count'); const v = $('#view'); v.innerHTML = UI.skeleton(2);
    let p, c; try { [p, c] = await Promise.all([api('GET', '/stock/plan'), api('GET', '/stock/counts?status=open,submitted')]); } catch (e) { v.innerHTML = '<div class="empty">No connection. Counts already started on this phone are kept.</div>'; return; }
    if (!p.ok || !c.ok) { v.innerHTML = `<div class="empty">${esc((p.ok ? c : p).j.error || 'Could not load.')}</div>`; return; }
    const shifts = p.j.shifts, open = c.j.counts.filter((x) => x.status === 'open'), waiting = c.j.counts.filter((x) => x.status === 'submitted');
    const card = (x) => {
      const pctDone = x.takes ? Math.min(100, x.done / x.takes * 100) : 0, state = x.done >= x.takes && x.running ? '<span class="pill ok">All done</span>' : x.running ? '<span class="pill warn">Running now</span>' : '<span class="pill">Not now</span>';
      return `<div class="card"><div style="display:flex;gap:14px;align-items:center">${UI.ring(pctDone, { size: 84, text: x.done + '/' + x.takes, sub: 'done', color: x.done >= x.takes ? 'var(--ok)' : 'var(--pink)' })}
        <div class="n" style="flex:1;min-width:0"><div class="head" style="font-size:20px">${esc(x.name)}</div><div class="mut">${esc(x.site)} · ${esc(x.starts_at)}–${esc(x.ends_at)}</div><div class="mut" style="font-size:13px">${x.storage ? esc(x.storage) : 'Whole site'}</div><div style="margin-top:6px">${state}</div></div></div>` +
        (x.open_count_id ? `<button class="btn" data-go="#/count/${x.open_count_id}">Continue counting</button>` : x.can_start ? `<button class="btn" data-start="${x.id}" data-site="${x.site_id}">Start count ${x.done + 1} of ${x.takes}</button>` : `<p class="mut" style="margin:12px 0 0">${x.running ? 'All the counts for this shift are done.' : 'You can start this count from ' + esc(x.starts_at) + '.'}</p>`) + '</div>';
    };
    v.innerHTML = (open.length ? '<h2>In progress</h2>' + open.map((x) => `<button class="tile" data-go="#/count/${x.id}"><b>${esc(x.number)} · ${esc(x.site)}</b><small>${x.counted} of ${x.total} counted</small></button>`).join('') : '') +
      (waiting.length ? '<h2>Waiting for approval</h2>' + waiting.map((x) => `<button class="tile" data-go="#/count/${x.id}"><b>${esc(x.number)} · ${esc(x.site)}</b><small>Submitted. A manager will review the differences.</small></button>`).join('') : '') +
      '<h2>Your counts today</h2>' + (shifts.length ? shifts.map(card).join('') : p.j.configured ? '<div class="card"><div class="empty">You are not responsible for any stock count. A manager can add you in the Back Office under Stock take plan.</div></div>' : '<div class="card"><div class="empty">Stock taking is not set up yet.<br>A manager must first set the shifts, how many counts to do and who is responsible, in the Back Office under <b>Stock take plan</b>.</div></div>');
    v.onclick = async (e) => {
      const b = e.target.closest('[data-start]'); if (!b) return; b.disabled = true;
      let r; try { r = await api('POST', '/stock/counts', { site: +b.dataset.site, rule_id: +b.dataset.start }); } catch (er) { toast('No connection.'); b.disabled = false; return; }
      if (!r.ok) { toast(r.j.error || 'Could not start the count.'); b.disabled = false; homeView(); return; }
      S.count = r.j.count; ls.set('s.count.' + r.j.count.id, r.j.count); location.hash = '#/count/' + r.j.count.id;
    };
  }

  // ---------------------------------------------------------------- count
  async function countView(id) {
    bar('Count', '#/home'); const v = $('#view'); v.innerHTML = '<div id="cv" class="mut center">Loading…</div>';
    let r; try { r = await api('GET', '/stock/counts/' + id); if (r.ok) ls.set('s.count.' + id, r.j.count); } catch (e) { r = { ok: true, j: { count: ls.get('s.count.' + id, null) } }; if (!r.j.count) { $('#cv').textContent = 'No connection and this count is not on the phone yet.'; return; } toast('Offline: working from the copy on this phone'); }
    if (!r.ok) { $('#cv').textContent = r.j.error || 'Could not load.'; return; }
    S.count = r.j.count; loadDraft(id);
    if (S.count.status === 'open') { // server values fill in what this phone has not counted itself (e.g. another phone)
      S.count.lines.forEach((l) => { if (l.counted !== null && l.counted !== undefined && S.draft[l.id] === undefined && !S.dirty.has(l.id)) S.draft[l.id] = l.counted; });
    }
    bar(S.count.number + (S.count.status === 'open' ? '' : ' · ' + S.count.status), '#/home'); paint();
    if (S.count.status === 'open') flush();
  }
  function paint() {
    const c = S.count, v = $('#view'), open = c.status === 'open';
    if (!open) return resultView();
    v.innerHTML = `<div id="sync" class="mut" style="margin-bottom:6px"></div>
      <div style="display:flex;gap:8px"><input id="find" placeholder="Search or type / scan a barcode" inputmode="search" autocomplete="off" style="flex:1"><button class="btn" id="cam" style="width:auto;margin:0;padding:0 16px">📷</button></div>
      <label class="opt" style="border:0"><input type="checkbox" id="sa" ${S.scanAdds ? 'checked' : ''}> Each scan adds 1</label>
      <div class="tabs"><button data-f="all" class="${S.filter === 'all' ? 'on' : ''}">All</button><button data-f="todo" class="${S.filter === 'todo' ? 'on' : ''}">Not counted</button><button data-f="done" class="${S.filter === 'done' ? 'on' : ''}">Counted</button></div>
      <div id="ls"></div><button class="btn" id="sub">Finish and submit</button>`;
    list(); paintSync();
    $('#find').oninput = list; $('#sa').onchange = (e) => { S.scanAdds = e.target.checked; ls.set('s.scanAdds', S.scanAdds); };
    $('#find').onkeydown = (e) => { if (e.key === 'Enter') { const code = e.target.value.trim(); if (code) scanned(code); } };
    v.onclick = (e) => { const t = e.target.closest('[data-f]'); if (t) { S.filter = t.dataset.f; paint(); } if (e.target.id === 'cam') camera(); if (e.target.id === 'sub') submit(); };
    v.oninput = (e) => { const i = e.target.closest('[data-q]'); if (i) { const val = i.value.replace(',', '.'); setQty(+i.dataset.q, val === '' ? '' : (isNaN(+val) || +val < 0 ? S.draft[+i.dataset.q] : val)); i.closest('.row').dataset.done = val === '' ? '' : '1'; } };
  }
  function list() {
    const q = ($('#find') ? $('#find').value : '').trim().toLowerCase();
    let ls_ = S.count.lines.filter((l) => !q || l.name.toLowerCase().includes(q) || l.code.toLowerCase().includes(q) || l.barcodes.some((b) => b.includes(q)));
    if (S.filter === 'todo') ls_ = ls_.filter((l) => S.draft[l.id] === undefined); if (S.filter === 'done') ls_ = ls_.filter((l) => S.draft[l.id] !== undefined);
    const done = S.count.lines.filter((l) => S.draft[l.id] !== undefined).length;
    $('#ls').innerHTML = `<div class="mut" style="margin:4px 0">${done} of ${S.count.lines.length} counted</div>` + (ls_.slice(0, 150).map((l) => `<div class="row" data-line="${l.id}" data-done="${S.draft[l.id] === undefined ? '' : '1'}"><div class="n"><b>${esc(l.name)}</b><div class="mut">${esc(l.code)} · ${esc(l.unit)}</div></div><input data-q="${l.id}" inputmode="decimal" style="width:96px;text-align:right" value="${esc(S.draft[l.id] === undefined ? '' : S.draft[l.id])}" placeholder="—"></div>`).join('') || '<p class="mut center">Nothing matches.</p>');
  }
  /** A scan: find the line with that barcode (or code). Select it, or add 1 when "each scan adds 1" is on. */
  function scanned(code) {
    const l = S.count.lines.find((x) => x.barcodes.includes(code) || x.code.toLowerCase() === code.toLowerCase());
    if (!l) { toast('No item with code ' + code + ' in this count'); return false; }
    if (S.scanAdds) { setQty(l.id, String((+S.draft[l.id] || 0) + 1)); toast(l.name + ': ' + S.draft[l.id]); $('#find').value = ''; list(); return true; }
    $('#find').value = ''; list(); const inp = document.querySelector(`[data-q="${l.id}"]`); if (inp) { inp.scrollIntoView({ block: 'center' }); inp.focus(); inp.select(); } toast(l.name); return true;
  }
  // The camera needs BarcodeDetector (Chrome on Android). Without it, a Bluetooth/USB scanner or typing in the search box works the same way.
  async function camera() {
    if (!('BarcodeDetector' in window)) { toast('This phone cannot scan with the camera. Type the code or use a Bluetooth scanner.'); $('#find').focus(); return; }
    let stream; try { stream = await navigator.mediaDevices.getUserMedia({ video: { facingMode: 'environment' } }); } catch (e) { toast('The camera is not allowed.'); return; }
    const s = sheet('<video id="vid" playsinline muted style="width:100%;border-radius:12px;background:#000"></video><button class="btn sec" id="cx">Close</button>');
    const vid = $('#vid'); vid.srcObject = stream; await vid.play();
    const det = new BarcodeDetector({ formats: ['ean_13', 'ean_8', 'upc_a', 'upc_e', 'code_128', 'code_39', 'qr_code'] }); let live = true, last = '', lastAt = 0;
    const stop = () => { live = false; stream.getTracks().forEach((t) => t.stop()); sheet(null); }; s.onclick = (e) => { if (e.target.id === 'cx' || e.target === s) stop(); };
    (async function loop() { while (live) { try { const f = await det.detect(vid); if (f[0]) { const c = f[0].rawValue; if (c !== last || Date.now() - lastAt > 1500) { last = c; lastAt = Date.now(); if (scanned(c) && !S.scanAdds) { stop(); return; } } } } catch (e) { /* frame not ready */ } await new Promise((r) => setTimeout(r, 250)); } })();
  }
  async function submit() {
    const n = S.count.lines.filter((l) => S.draft[l.id] !== undefined).length; if (!n) { toast('Count at least one item first.'); return; }
    const left = S.count.lines.length - n;
    const s = sheet(`<h2 style="margin-top:0">Submit this count?</h2><p>${n} item${n === 1 ? '' : 's'} counted${left ? `, <b>${left}</b> not counted (they will be left alone)` : ''}. You cannot change it after submitting.</p><button class="btn" id="yes">Submit</button><button class="btn sec" id="no">Keep counting</button><div id="ee" class="err"></div>`);
    s.onclick = async (e) => {
      if (e.target.id === 'no' || e.target === s) return sheet(null); if (e.target.id !== 'yes') return; e.target.disabled = true;
      const all = {}; S.count.lines.forEach((l) => { if (S.draft[l.id] !== undefined) all[l.id] = S.draft[l.id]; });
      let r; try { r = await api('POST', `/stock/counts/${S.count.id}/submit`, { counts: all }); } catch (er) { $('#ee').textContent = 'No connection. Your counts are safe on this phone; submit when you are back online.'; e.target.disabled = false; return; }
      if (!r.ok) { $('#ee').textContent = r.j.error || 'Could not submit.'; e.target.disabled = false; return; }
      S.dirty.clear(); ls.del(dKey(S.count.id)); S.count = r.j.count; ls.set('s.count.' + S.count.id, S.count); sheet(null); bar(S.count.number + ' · submitted', '#/home'); resultView(); toast('Submitted for approval');
    };
  }
  function resultView() {
    const c = S.count, lines = c.lines.filter((l) => l.counted !== null && l.counted !== undefined);
    const bad = lines.filter((l) => Math.abs(l.variance) > 0.0005).sort((a, b) => Math.abs(b.variance) - Math.abs(a.variance));
    $('#view').innerHTML = `<p class="${c.status === 'approved' ? 'ok' : 'mut'}"><b>${c.status === 'submitted' ? 'Submitted. A manager will review the differences.' : 'This count is ' + esc(c.status) + '.'}</b></p>
      <h2>${bad.length} difference${bad.length === 1 ? '' : 's'} of ${lines.length} counted</h2>` +
      (bad.map((l) => `<div class="row"><div class="n"><b>${esc(l.name)}</b><div class="mut">counted ${num(l.counted)} · books ${num(l.expected)} ${esc(l.unit)}</div></div><b class="${l.variance < 0 ? 'err' : 'ok'}">${l.variance > 0 ? '+' : ''}${num(l.variance)}</b></div>`).join('') || '<p class="ok center">Everything matched.</p>') +
      '<button class="btn sec" data-go="#/home">Back</button>';
  }

  function route() {
    const h = location.hash || '#/home'; sheet(null);
    if (!S.token && h !== '#/login') { location.hash = '#/login'; return; }
    const m = h.match(/^#\/([a-z]+)(?:\/(\d+))?$/) || [];
    if (m[1] === 'login') return loginView(); if (m[1] === 'count') return countView(+m[2]); return homeView();
  }
  window.addEventListener('hashchange', route);
  if ('serviceWorker' in navigator) navigator.serviceWorker.register('/app/stock/sw.js', { scope: '/app/stock/' }).catch(() => {});
  route();
})();
