'use strict';
// Customer Experience app for a business's customers: book, order, events and tickets, waiting list, feedback, rewards, activity, message choices and privacy.
(function () {
  const API = '/api/v1/app/member';
  const $ = (s, r) => (r || document).querySelector(s);
  const esc = (s) => String(s == null ? '' : s).replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
  const ls = { get(k, d) { try { const v = localStorage.getItem(k); return v === null ? d : JSON.parse(v); } catch (e) { return d; } }, set(k, v) { try { localStorage.setItem(k, JSON.stringify(v)); } catch (e) { /* full */ } }, del(k) { try { localStorage.removeItem(k); } catch (e) { /* ignore */ } } };
  const S = { token: ls.get('m.token', ''), me: null, store: ls.get('m.store', ''), brand: ls.get('m.brand', null) };
  let qrTimer = null;
  const money = (c, cur) => (Number(c) / 100).toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 }) + (cur ? ' ' + cur : '');
  const num = (n) => Number(n).toLocaleString();

  // ---- Code 128 (set B), drawn as SVG so a till scanner can read the card from the screen
  const P = ['212222','222122','222221','121223','121322','131222','122213','122312','132212','221213','221312','231212','112232','122132','122231','113222','123122','123221','223211','221132','221231','213212','223112','312131','311222','321122','321221','312212','322112','322211','212123','212321','232121','111323','131123','131321','112313','132113','132311','211313','231113','231311','112133','112331','132131','113123','113321','133121','313121','211331','231131','213113','213311','213131','311123','311321','331121','312113','312311','332111','314111','221411','431111','111224','111422','121124','121421','141122','141221','112214','112412','122114','122411','142112','142211','241211','221114','413111','241112','134111','111242','121142','121241','114212','124112','124211','411212','421112','421211','212141','214121','412121','111143','111341','131141','114113','114311','411113','411311','113141','114131','311141','411131','211412','211214','211232','2331112'];
  function code128(text) {
    const vals = [104]; let sum = 104;
    for (let i = 0; i < text.length; i++) { const v = text.charCodeAt(i) - 32; if (v < 0 || v > 94) continue; vals.push(v); sum += v * (vals.length - 1); }
    vals.push(sum % 103, 106);
    const pat = vals.map((v) => P[v]).join(''); let x = 10, out = '';
    for (let i = 0; i < pat.length; i++) { const w = Number(pat[i]); if (i % 2 === 0) out += '<rect x="' + x + '" y="0" width="' + w + '" height="60" fill="#000"/>'; x += w; }
    return '<svg viewBox="0 0 ' + (x + 10) + ' 60" preserveAspectRatio="none" role="img" aria-label="Membership barcode ' + esc(text) + '"><rect width="100%" height="60" fill="#fff"/>' + out + '</svg>';
  }

  class Net extends Error {}
  async function api(method, path, body) {
    const h = { Accept: 'application/json' }; if (S.token) h.Authorization = 'Bearer ' + S.token; if (body !== undefined) h['Content-Type'] = 'application/json';
    let res; try { res = await fetch(API + path, { method, headers: h, body: body === undefined ? undefined : JSON.stringify(body) }); } catch (e) { throw new Net('offline'); }
    let j = null; try { j = await res.json(); } catch (e) { /* not json */ }
    if (res.status === 401 && S.token) signedOut('Please sign in again.');
    return { status: res.status, ok: !!(j && j.ok), j: j || { ok: false, error: 'The server answered with something unexpected.' } };
  }
  let toastT; function toast(m) { const t = $('#toast'); t.textContent = m; t.classList.add('on'); clearTimeout(toastT); toastT = setTimeout(() => t.classList.remove('on'), 3500); }
  function shareToken() { try { S.token ? localStorage.setItem('mensa-member-app', S.token) : localStorage.removeItem('mensa-member-app'); } catch (e) { /* storage blocked */ } }
  function signedOut(m) { ls.del('m.token'); S.token = ''; shareToken(); S.me = null; location.hash = '#/login'; m && toast(m); }
  function chrome(title, tab) {
    clearInterval(qrTimer);
    $('#bar').innerHTML = title ? ((S.brand && S.brand.logo) ? '<img class="logo" alt="" src="' + esc(S.brand.logo) + '">' : '') + '<h1>' + esc(title) + '</h1>' : '';
    $('#tabs').hidden = !tab; document.querySelectorAll('#tabs a').forEach((a) => a.classList.toggle('on', a.dataset.t === tab));
  }
  async function loadMe() { const r = await api('GET', '/me'); if (r.ok) S.me = r.j.me; return r; }

  // ---------------------------------------------------------------- the store's face
  const HEX = /^#[0-9A-Fa-f]{6}$/;
  function applyBrand(b) {
    S.brand = b || null; b ? ls.set('m.brand', b) : ls.del('m.brand');
    const root = document.documentElement.style, pri = b && HEX.test(b.primary) ? b.primary : '#072D59', acc = b && HEX.test(b.accent) ? b.accent : '#FD6E88';
    root.setProperty('--acc', pri); root.setProperty('--acc2', acc);
    document.title = (b && b.name) || 'Customer Experience'; $('#tc').setAttribute('content', pri); $('#atl').setAttribute('content', ((b && b.name) || 'Experience').slice(0, 14));
    $('#mf').setAttribute('href', b ? API + '/manifest/' + encodeURIComponent(b.code) : 'manifest.webmanifest');
    $('#ati').setAttribute('href', b && b.logo ? b.logo : 'apple-touch-icon.png');
  }
  function heroHtml() {
    const b = S.brand; if (!b) return '';
    return ((b.hero) ? '<div class="hero" style="background-image:url(&quot;' + esc(b.hero) + '&quot;)"><b>' + esc(b.tagline || '') + '</b></div>' : (b.tagline ? '<p class="welcome"><b>' + esc(b.tagline) + '</b></p>' : '')) + (b.welcome ? '<p class="welcome">' + esc(b.welcome) + '</p>' : '');
  }
  function pickStore(code) { S.store = code; ls.set('m.store', code); S.me && (S.me = null); }
  // Settles which store this phone belongs to: the link (?store=), then the last one used, then the only one, else the guest picks.
  async function resolveStore() {
    const q = new URLSearchParams(location.search).get('store');
    if (q) { pickStore(q); history.replaceState(null, '', location.pathname + location.hash); }
    try {
      if (S.store) { const r = await api('GET', '/brand?store=' + encodeURIComponent(S.store)); if (r.ok && r.j.brand) { applyBrand(r.j.brand); return true; } if (r.status === 404) { S.store = ''; ls.del('m.store'); } }
      if (!S.store) {
        const r = await api('GET', '/brand'); const list = (r.ok && r.j.stores) || [];
        if (list.length === 1) { pickStore(list[0].code); applyBrand(list[0]); return true; }
        if (list.length > 1) { applyBrand(null); return list; }
        applyBrand(null);
      }
    } catch (e) { S.brand && applyBrand(S.brand); }   // offline: keep the last look
    return true;
  }
  function storeView(list) {
    chrome(''); $('#view').innerHTML = '<h2 style="margin-top:28px">Choose your place</h2><div class="stores">' + list.map((b) => '<button data-c="' + esc(b.code) + '">' + (b.logo ? '<img alt="" src="' + esc(b.logo) + '">' : '') + '<span><b>' + esc(b.name) + '</b>' + (b.tagline ? '<br><span class="mut">' + esc(b.tagline) + '</span>' : '') + '</span></button>').join('') + '</div>';
    document.querySelectorAll('.stores button').forEach((b) => { b.onclick = () => { const x = list.find((y) => y.code === b.dataset.c); pickStore(x.code); applyBrand(x); route(); }; });
  }

  // ---------------------------------------------------------------- sign in
  function loginView(step, email, isNew) {
    chrome('');
    const v = $('#view');
    if (step !== 'code') {
      v.innerHTML = heroHtml() + '<h2 style="margin-top:36px">Sign in or join</h2><p class="mut">Enter your email and we will send you a code. No password to remember.</p>' +
        '<label for="em">Email</label><input id="em" type="email" autocomplete="email" autocapitalize="off" value="' + esc(email || '') + '">' +
        '<label for="nm">Your name <span class="mut">(only if you are new)</span></label><input id="nm" type="text" autocomplete="name">' +
        '<label class="chk"><input id="mk" type="checkbox"><span>Send me offers by email. <span class="mut">(You can change this any time.)</span></span></label>' +
        '<button class="btn" id="send">Send me a code</button><div id="le" class="err"></div>';
      $('#send').onclick = async () => {
        $('#le').textContent = ''; const em = $('#em').value.trim(), nm = $('#nm').value.trim(), mk = $('#mk').checked; if (!em) { $('#le').textContent = 'Enter your email address.'; return; }
        $('#send').disabled = true;
        try { const r = await api('POST', '/auth/code', { email: em, name: nm || null }); if (!r.ok) { $('#le').textContent = (r.j.errors && r.j.errors.email && r.j.errors.email[0]) || r.j.error || 'Could not send a code.'; $('#send').disabled = false; return; } ls.set('m.pending', { email: em, marketing: mk }); loginView('code', em); }
        catch (e) { $('#le').textContent = 'No connection. Try again when you have signal.'; $('#send').disabled = false; }
      };
    } else {
      v.innerHTML = '<h2 style="margin-top:36px">Check your email</h2><p>We sent a 6-digit code to <b>' + esc(email) + '</b>. It works for a few minutes.</p>' +
        '<label for="code">Code</label><input id="code" type="text" inputmode="numeric" autocomplete="one-time-code" maxlength="6"><button class="btn" id="ok">Continue</button><button class="btn sec" id="back">Use another email</button><div id="le" class="err"></div>';
      $('#back').onclick = () => loginView('email');
      $('#ok').onclick = async () => {
        $('#le').textContent = ''; const pend = ls.get('m.pending', {});
        let r; try { r = await api('POST', '/auth/verify', { email, code: $('#code').value.trim(), marketing: !!pend.marketing, device_name: 'Phone' }); } catch (e) { $('#le').textContent = 'No connection. Try again when you have signal.'; return; }
        if (!r.ok) { $('#le').textContent = r.j.error || 'That code did not work.'; return; }
        ls.del('m.pending'); S.token = r.j.token; ls.set('m.token', S.token); shareToken(); if (r.j.created) toast('Welcome! You are now a member.'); location.hash = '#/card';
      };
    }
  }

  // ---------------------------------------------------------------- card
  async function cardView() {
    chrome('', 'card'); $('#view').innerHTML = '<p class="mut center" style="margin-top:40px">Loading…</p>';
    let r; try { r = await loadMe(); } catch (e) { $('#view').innerHTML = '<p class="center err" style="margin-top:40px">No connection. Your card needs signal to show your points.</p>'; return; }
    if (!r.ok) { $('#view').innerHTML = '<p class="center err" style="margin-top:40px">' + esc(r.j.error || 'Could not load.') + '</p>'; return; }
    const m = S.me; chrome((S.brand && S.brand.name) || m.business, 'card');
    const worth = m.worth_cents != null ? '<small>worth ' + money(m.worth_cents, m.currency) + '</small>' : '';
    let prog = ''; if (m.next_tier) { const total = m.earned_12m + m.next_tier.points_needed; prog = '<div class="bar"><i style="width:' + Math.min(100, Math.round(m.earned_12m * 100 / total)) + '%"></i></div><small id="next">' + num(m.next_tier.points_needed) + ' more points to ' + esc(m.next_tier.name) + '</small>'; }
    $('#view').innerHTML = '<div class="card"><small>' + esc(m.name) + '</small><div class="pts" id="pts">' + num(m.points) + '</div><small>points</small> ' + worth + (m.tier ? '<br><span class="tier" id="tier">' + esc(m.tier) + '</span>' : '') + prog + '</div>' +
      (m.status === 'suspended' ? '<p class="err">This membership is paused. Please ask at the till.</p>' : '') +
      '<h2>Show this at the till</h2><div class="qr" id="qr"><p class="mut">Making your code…</p></div><p class="mut center">The code changes every minute and works once. Turn your screen brightness up.</p>' +
      '<details style="margin-top:14px"><summary class="mut">Cashier cannot scan? Show the card number</summary><div class="code" id="bc">' + code128(m.card) + '<b>' + esc(m.card) + '</b></div></details>';
    startQr(); privacyBanner();
  }
  // A short-lived, one-time code: only a random token is in the picture, never your name or points. It renews itself before it runs out.
  function startQr() {
    const box = $('#qr'); if (!box || m0()) return; let left = 0, total = 60, busy = false;
    async function renew() {
      if (busy) return; busy = true;
      try {
        const r = await api('POST', '/identity', { store: S.store || undefined });
        if (!r.ok) { box.innerHTML = '<p class="err">' + esc(r.j.error || 'Could not make a code.') + '</p>'; left = 8; return; }
        total = left = r.j.expires_in; box.innerHTML = (window.mentorQR ? mentorQR(r.j.token, 260) : '') + '<div class="tick"><i></i></div><small class="mut" id="cd"></small>';
      } catch (e) { box.innerHTML = '<p class="mut">No connection. Use the card number below.</p>'; left = 10; } finally { busy = false; }
    }
    function tick() {
      if (!document.body.contains(box)) { clearInterval(qrTimer); return; }
      if (document.hidden) return;
      left -= 1; const i = box.querySelector('.tick i'), cd = $('#cd');
      if (i) i.style.width = Math.max(0, Math.round(left * 100 / total)) + '%'; if (cd) cd.textContent = left > 0 ? 'Renews in ' + left + 's' : 'Renewing…';
      if (left <= 5) renew();
    }
    renew(); qrTimer = setInterval(tick, 1000);
    document.addEventListener('visibilitychange', () => { if (!document.hidden && left <= 5) renew(); });
  }
  function m0() { return S.me && S.me.status !== 'active'; }

  // ---------------------------------------------------------------- offers
  async function offersView() {
    chrome('Offers', 'rewards'); const v = $('#view'); v.innerHTML = '<p class="mut center">Loading…</p>';
    if (!S.store) { v.innerHTML = '<p class="mut center" style="margin-top:30px">Choose your place in the Me tab to see its offers.</p>'; return; }
    let r; try { r = await api('GET', '/offers?store=' + encodeURIComponent(S.store)); } catch (e) { v.innerHTML = '<p class="center err">No connection.</p>'; return; }
    if (!r.ok) { v.innerHTML = '<p class="err">' + esc(r.j.error || 'Could not load.') + '</p>'; return; }
    v.innerHTML = (r.j.offers.map((o) => '<div class="offer"><b>' + esc(o.name) + '</b>' + (o.description ? '<span>' + esc(o.description) + '</span>' : '') + (o.ends_on ? '<small class="mut">Until ' + esc(o.ends_on) + '</small>' : '') + '</div>').join('') || '<p class="mut center" style="margin-top:30px">No offers right now. Check back soon.</p>') +
      (r.j.birthday_set ? '' : '<p class="mut">Add your birthday in the Me tab to get birthday treats.</p>') + '<p class="mut">Offers apply by themselves when you show your code at the till.</p>';
  }

  // ---------------------------------------------------------------- history
  async function historyView(before) {
    chrome('Points history', 'activity'); const v = $('#view'); if (!before) v.innerHTML = '<p class="mut center">Loading…</p>';
    let r; try { r = await api('GET', '/history' + (before ? '?before=' + before : '')); } catch (e) { v.innerHTML = '<p class="center err">No connection.</p>'; return; }
    if (!r.ok) { v.innerHTML = '<p class="err">' + esc(r.j.error || 'Could not load.') + '</p>'; return; }
    const rows = r.j.items.map((i) => '<div class="row"><div class="n">' + esc(i.label) + '<small>' + esc(new Date(i.at).toLocaleDateString(undefined, { day: 'numeric', month: 'short', year: 'numeric' })) + (i.place ? ' · ' + esc(i.place) : '') + (i.expires_on ? ' · expires ' + esc(i.expires_on) : '') + '</small></div><div class="' + (i.points >= 0 ? 'pos' : 'neg') + '">' + (i.points > 0 ? '+' : '') + num(i.points) + '</div></div>').join('');
    if (!before) v.innerHTML = '<div id="list">' + (rows || '<p class="mut center" style="margin-top:30px">No points yet. They appear after your next visit.</p>') + '</div><div id="more"></div>'; else $('#list').insertAdjacentHTML('beforeend', rows);
    $('#more').innerHTML = r.j.next ? '<button class="btn sec" id="mb">Show older</button>' : ''; if (r.j.next) $('#mb').onclick = () => historyView(r.j.next);
  }

  // ---------------------------------------------------------------- vouchers
  async function vouchersView() {
    chrome('Vouchers', 'rewards'); const v = $('#view'); v.innerHTML = '<p class="mut center">Loading…</p>';
    let r, m; try { r = await api('GET', '/vouchers'); if (!S.me) await loadMe(); } catch (e) { v.innerHTML = '<p class="center err">No connection.</p>'; return; }
    if (!r.ok) { v.innerHTML = '<p class="err">' + esc(r.j.error || 'Could not load.') + '</p>'; return; }
    const cur = S.me && S.me.currency;
    v.innerHTML = r.j.vouchers.map((x) => '<div class="voucher"><b>' + (x.kind === 'percent' ? esc(x.percent) + '% off' : esc(money(x.value_cents, cur)) + ' off') + '</b>' + (x.min_spend_cents ? '<div class="mut">when you spend ' + esc(money(x.min_spend_cents, cur)) + ' or more</div>' : '') +
      '<div class="c">' + esc(x.code) + '</div>' + (x.valid_to ? '<small class="mut">Use by ' + esc(x.valid_to) + '</small>' : '') + '</div>').join('') || '<p class="mut center" style="margin-top:30px">No vouchers right now.</p>';
  }


  // ---------------------------------------------------------------- wallet
  // The 8-digit offline code: HMAC-SHA256 of the 5-minute window number (8 bytes, big-endian) with dynamic truncation. Must match App\Services\OfflinePass.
  const b64u = (s) => { s = s.replace(/-/g, '+').replace(/_/g, '/'); while (s.length % 4) s += '='; const bin = atob(s), a = new Uint8Array(bin.length); for (let i = 0; i < bin.length; i++) a[i] = bin.charCodeAt(i); return a; };
  async function offlineCode(secret, at) {
    const win = Math.floor((at || Date.now() / 1000) / 300), buf = new ArrayBuffer(8), dv = new DataView(buf);
    dv.setUint32(0, Math.floor(win / 4294967296)); dv.setUint32(4, win >>> 0);
    const key = await crypto.subtle.importKey('raw', b64u(secret), { name: 'HMAC', hash: 'SHA-256' }, false, ['sign']);
    const h = new Uint8Array(await crypto.subtle.sign('HMAC', key, buf)), o = h[31] & 0x0f;
    const n = (((h[o] & 0x7f) << 24) | (h[o + 1] << 16) | (h[o + 2] << 8) | h[o + 3]) >>> 0;
    return String(n % 100000000).padStart(8, '0');
  }
  async function walletView() {
    chrome('Wallet', 'rewards'); const v = $('#view'); clearInterval(qrTimer); v.innerHTML = '<p class="mut center">Loading…</p>';
    let r, live = true; try { r = await api('GET', '/wallet'); } catch (e) { live = false; }
    let list;
    if (live && r.ok) { list = r.j.wallets; ls.set('m.wallets', list); S.vapid = r.j.vapid; }
    else { list = ls.get('m.wallets', null); if (!list) { v.innerHTML = '<p class="center err" style="margin-top:30px">No connection.</p>'; return; } }
    if (!list.length) { v.innerHTML = '<p class="mut center" style="margin-top:30px">You have no wallet here yet. Ask at the till.</p>'; return; }
    v.innerHTML = (live ? '' : '<p class="mut">You are offline. Balances may be out of date.</p>') + list.map((w, i) => '<div class="card"><small>' + esc(w.name) + '</small><div class="pts">' + money(w.available_cents, w.currency) + '</div>' +
      (w.available_cents !== w.balance_cents ? '<small>' + money(w.balance_cents, w.currency) + ' in total, the rest is set aside for an open order</small>' : '') + '</div>' +
      (w.secret ? '<div class="offer"><b>Paying with no signal?</b><span>Show this code to the cashier.</span><div class="c" id="oc' + i + '" style="font-size:28px;letter-spacing:4px">…</div><small class="mut" id="ot' + i + '"></small></div>' : '') +
      (w.recent && w.recent.length ? '<h2>Recent</h2>' + w.recent.map((x) => '<div class="row"><div class="n">' + esc(x.reason || x.type) + '<small>' + esc(new Date(x.at).toLocaleDateString(undefined, { day: 'numeric', month: 'short' })) + '</small></div><div class="' + (x.cents >= 0 ? 'pos' : 'neg') + '">' + (x.cents > 0 ? '+' : '') + money(x.cents) + '</div></div>').join('') : '')).join('') +
      '<div id="pushbox"></div>';
    const paint = async () => { for (let i = 0; i < list.length; i++) { if (!list[i].secret || !$('#oc' + i)) continue; $('#oc' + i).textContent = await offlineCode(list[i].secret); $('#ot' + i).textContent = 'Changes in ' + (300 - Math.floor(Date.now() / 1000) % 300) + 's'; } };
    paint(); qrTimer = setInterval(() => { if (!$('#oc0') && !document.querySelector('[id^=oc]')) { clearInterval(qrTimer); return; } paint(); }, 1000);
    pushBox();
  }
  function pushBox() {
    const b = $('#pushbox'); if (!b || !('serviceWorker' in navigator) || !('PushManager' in window) || !S.vapid) return;
    if (Notification.permission === 'granted') { b.innerHTML = ''; subscribePush(true); return; }
    if (Notification.permission === 'denied') return;
    b.innerHTML = '<button class="btn sec" id="pn">Tell me about my wallet and offers</button>'; $('#pn').onclick = () => subscribePush(false);
  }
  async function subscribePush(quiet) {
    try {
      if (!quiet && (await Notification.requestPermission()) !== 'granted') return;
      const reg = await navigator.serviceWorker.ready; let sub = await reg.pushManager.getSubscription();
      if (!sub) sub = await reg.pushManager.subscribe({ userVisibleOnly: true, applicationServerKey: b64u(S.vapid) });
      const r = await api('POST', '/push/subscribe', { subscription: sub.toJSON() }); if (!quiet) { toast(r.ok ? 'Notifications are on' : 'Could not turn them on'); const b = $('#pushbox'); b && (b.innerHTML = ''); }
    } catch (e) { quiet || toast('Notifications are not available on this phone.'); }
  }

  // ---------------------------------------------------------------- me
  async function meView() {
    chrome('Me', 'me'); const v = $('#view'); v.innerHTML = '<p class="mut center">Loading…</p>';
    let r; try { r = await loadMe(); } catch (e) { v.innerHTML = '<p class="center err">No connection.</p>'; return; }
    if (!r.ok) { v.innerHTML = '<p class="err">' + esc(r.j.error || 'Could not load.') + '</p>'; return; }
    const m = S.me, has = (k) => m.open_requests.indexOf(k) >= 0;
    v.innerHTML = '<label for="nm">Name</label><input id="nm" type="text" maxlength="120" value="' + esc(m.name) + '"><button class="btn sec" id="sn">Save name</button>' +
      '<label for="bd">Birthday <span class="mut">(for birthday treats; set once)</span></label><input id="bd" type="date"' + (m.birthday ? ' value="' + esc(m.birthday) + '" disabled' : ' max="' + new Date().toISOString().slice(0, 10) + '"') + '>' + (m.birthday ? '' : '<button class="btn sec" id="sb">Save birthday</button>') +
      '<label class="chk"><input id="mk" type="checkbox"' + (m.marketing_email ? ' checked' : '') + '><span>Send me offers by email</span></label>' +
      '<p class="mut">Member ' + esc(m.number) + (m.member_since ? ' since ' + esc(m.member_since) : '') + '</p>' +
      '<h2>Your data</h2><button class="btn sec" id="rx"' + (has('export') ? ' disabled' : '') + '>' + (has('export') ? 'Copy of my data requested' : 'Ask for a copy of my data') + '</button>' +
      '<button class="btn sec" id="re"' + (has('erasure') ? ' disabled' : '') + '>' + (has('erasure') ? 'Deletion requested' : 'Ask to delete my membership and data') + '</button><p class="mut">The business will handle these requests and contact you.</p>' +
      '<a class="btn sec" href="#/messages" style="text-align:center;text-decoration:none">Message choices</a><a class="btn sec" href="#/privacy" style="text-align:center;text-decoration:none">Privacy and my data</a><button class="btn sec" id="cs">Change place</button><button class="btn" id="out" style="margin-top:24px">Sign out</button>';
    $('#cs').onclick = async () => { const r3 = await api('GET', '/brand'); const l = (r3.ok && r3.j.stores) || []; l.length > 1 ? storeView(l) : toast('Only one place is on the app.'); };
    const sb = $('#sb'); if (sb) sb.onclick = async () => { const r2 = await api('PATCH', '/me', { birthday: $('#bd').value }); r2.ok ? (S.me = r2.j.me, toast('Saved'), meView()) : toast((r2.j.errors && r2.j.errors.birthday && r2.j.errors.birthday[0]) || r2.j.error || 'Could not save.'); };
    $('#sn').onclick = async () => { const r2 = await api('PATCH', '/me', { name: $('#nm').value }); r2.ok ? (S.me = r2.j.me, toast('Saved')) : toast((r2.j.errors && r2.j.errors.name && r2.j.errors.name[0]) || r2.j.error || 'Could not save.'); };
    $('#mk').onchange = async () => { const r2 = await api('PATCH', '/me', { marketing_email: $('#mk').checked }); r2.ok ? (S.me = r2.j.me, toast(S.me.marketing_email ? 'You will get offers' : 'No more offers')) : toast('Could not save.'); };
    const ask = (id, kind, q) => { $(id).onclick = async () => { if (!confirm(q)) return; const r2 = await api('POST', '/requests', { kind }); if (r2.ok) { toast('Request sent'); meView(); } else toast(r2.j.error || 'Could not send.'); }; };
    ask('#rx', 'export', 'Ask the business for a copy of your data?'); ask('#re', 'erasure', 'Ask the business to delete your membership and data? Your points will be lost.');
    $('#out').onclick = async () => { try { await api('POST', '/auth/logout', {}); } catch (e) { /* expires by itself */ } signedOut(); };
  }


  // ---------------------------------------------------------------- the places: eat (book, order, events, waiting list, feedback)
  const dt = (iso) => new Date(iso).toLocaleDateString(undefined, { day: 'numeric', month: 'short', year: 'numeric' });
  const back = (h, t) => '<a class="backl" href="#/' + h + '">‹ ' + esc(t) + '</a>';
  async function placeInfo() {
    if (!S.store) return null;
    try { const r = await api('GET', '/place?store=' + encodeURIComponent(S.store)); if (r.ok) { S.place = r.j.place; return S.place; } } catch (e) { return S.place || null; }
    return null;
  }
  async function eatView() {
    chrome((S.brand && S.brand.name) || 'Eat', 'eat'); const v = $('#view'); v.innerHTML = '<p class="mut center">Loading…</p>';
    if (!S.store) { v.innerHTML = '<p class="mut center" style="margin-top:30px">Choose your place in the Me tab first.</p>'; return; }
    const p = await placeInfo(); if (!p) { v.innerHTML = '<p class="center err">Could not load this place. Check your connection.</p>'; return; }
    const tiles = [['book', 'Book a table', p.book_url], ['order', 'Order online', p.order_url], ['events', 'Events and tickets', p.events_url], ['feedback', 'Tell us how we did', p.feedback_url]].filter((t) => t[2]);
    v.innerHTML = heroHtml() + '<div class="tiles">' + tiles.map((t) => '<a class="tile" href="#/go/' + t[0] + '"><b>' + esc(t[1]) + '</b></a>').join('') + '</div>' +
      (tiles.length ? '' : '<p class="mut center">Nothing is switched on for this place yet.</p>') + (p.waitlist ? '<div id="wl"></div>' : '');
    p.waitlist && waitlistBox(p);
  }
  async function waitlistBox(p) {
    const box = $('#wl'); if (!box) return;
    const r = await api('GET', '/waitlist'); const list = (r.ok && r.j.entries) || [];
    box.innerHTML = '<h2>Join the waiting list</h2>' + (list.map((w) => '<div class="offer"><b>' + esc(w.place) + ': party of ' + num(w.party_size) + '</b><span>' + (w.status === 'notified' ? 'Your table is ready. Please come to the host.' : (w.ahead ? num(w.ahead) + ' ahead of you' : 'You are next')) + (w.quoted_minutes ? ' · about ' + num(w.quoted_minutes) + ' min' : '') + '</span><button class="btn sec lv" data-i="' + w.id + '">Leave the list</button></div>').join('') ||
      '<p class="mut">Walking in and there is a wait? Join from your phone and we will let you know.</p><label for="ps">Party size</label><select id="ps">' + [1,2,3,4,5,6,7,8,9,10,12,15,20].map((n) => '<option>' + n + '</option>').join('') + '</select><button class="btn" id="jw">Join the waiting list</button>');
    const j = $('#jw'); if (j) j.onclick = async () => { j.disabled = true; const x = await api('POST', '/waitlist', { store: p.code, party_size: Number($('#ps').value) }); x.ok ? (toast('You are on the list'), waitlistBox(p)) : (toast(x.j.error || 'Could not join.'), j.disabled = false); };
    box.querySelectorAll('.lv').forEach((b) => { b.onclick = async () => { const x = await api('POST', '/waitlist/' + b.dataset.i + '/leave', {}); x.ok ? (toast('You left the list'), waitlistBox(p)) : toast(x.j.error || 'Could not leave.'); }; });
  }
  async function frameView(kind) {
    chrome('', 'eat'); const v = $('#view'); const p = S.place || await placeInfo();
    const url = p && { book: p.book_url, order: p.order_url, events: p.events_url, feedback: p.feedback_url }[kind];
    if (!url) { v.innerHTML = back('eat', 'Back') + '<p class="mut center">That is not available right now.</p>'; return; }
    const title = { book: 'Book a table', order: 'Order online', events: 'Events and tickets', feedback: 'Feedback' }[kind];
    v.innerHTML = '<div class="fbar">' + back('eat', title) + '<a class="ext" href="' + esc(url) + '" target="_blank" rel="noopener">Open in browser</a></div><iframe class="frame" title="' + esc(title) + '" src="' + esc(url) + '" loading="lazy"></iframe>';
  }

  // ---------------------------------------------------------------- rewards: points, tiers, offers, vouchers, wallet
  async function rewardsView() {
    chrome('Rewards', 'rewards'); const v = $('#view'); v.innerHTML = '<p class="mut center">Loading…</p>';
    let r; try { r = await api('GET', '/loyalty'); if (!S.me) await loadMe(); } catch (e) { v.innerHTML = '<p class="center err">No connection.</p>'; return; }
    if (!r.ok) { v.innerHTML = '<p class="err">' + esc(r.j.error || 'Could not load.') + '</p>'; return; }
    const L = r.j.loyalty, cur = L.currency;
    const earn = L.earn ? '<div class="offer"><b>How you earn</b><span>' + num(L.earn.points_per_unit) + ' point' + (L.earn.points_per_unit === 1 ? '' : 's') + ' for every ' + esc(money(L.earn.unit_cents, cur)) + ' you spend' + (L.earn.multiplier_pct !== 100 ? ' (your tier earns ' + num(L.earn.multiplier_pct) + '%)' : '') + '. You earn on everything you spend: at the table or counter, orders online and event tickets. Points go to the account that owns your phone number, or to your card when you show it.</span></div>' : '';
    const red = L.redeem ? '<div class="offer"><b>How you use points</b><span>Each point is worth ' + esc(money(L.redeem.point_value_cents, cur)) + '. ' + (L.redeem.can_redeem ? 'Your ' + num(L.points) + ' points are worth ' + esc(money(L.redeem.worth_cents, cur)) + '. Use them at the till (show your code), when you order online and when you buy tickets, while you are signed in to this app.' : 'You can use points from ' + num(L.redeem.min_points) + '.') + '</span></div>' : '';
    const tiers = L.tiers.length ? '<h2>Tiers</h2>' + L.tiers.map((t) => '<div class="row"><div class="n"><b>' + esc(t.name) + '</b>' + (t.current ? ' <span class="tier">You are here</span>' : '') + '<small>from ' + num(t.from_points) + ' points in a year' + (t.multiplier_pct !== 100 ? ' · earns ' + num(t.multiplier_pct) + '%' : '') + '</small></div><div>' + (t.reached ? '✓' : '') + '</div></div>').join('') : '';
    v.innerHTML = '<div class="card"><small>Your points</small><div class="pts">' + num(L.points) + '</div>' + (L.tier ? '<span class="tier">' + esc(L.tier) + '</span>' : '') + (L.categories.length ? '<br><small>' + L.categories.map(esc).join(' · ') + '</small>' : '') + '</div>' +
      (L.expiring_points ? '<p class="err">' + num(L.expiring_points) + ' points expire within 60 days. Use them soon.</p>' : '') + earn + red + tiers +
      '<div class="tiles" style="margin-top:14px"><a class="tile" href="#/offers"><b>Offers</b></a><a class="tile" href="#/vouchers"><b>Vouchers</b></a><a class="tile" href="#/wallet"><b>Wallet</b></a><a class="tile" href="#/history"><b>Points history</b></a></div>';
  }

  // ---------------------------------------------------------------- activity: bookings, waiting list, orders
  async function activityView() {
    chrome('Activity', 'activity'); const v = $('#view'); v.innerHTML = '<p class="mut center">Loading…</p>';
    let r; try { r = await api('GET', '/reservations'); } catch (e) { v.innerHTML = '<p class="center err">No connection.</p>'; return; }
    if (!r.ok) { v.innerHTML = '<p class="err">' + esc(r.j.error || 'Could not load.') + '</p>'; return; }
    const card = (x) => '<div class="offer"><b>' + esc(x.place) + '</b><span>' + esc(x.date) + ' at ' + esc(x.time) + ' · party of ' + num(x.party_size) + (x.area ? ' · ' + esc(x.area) : '') + (x.table ? ' · table ' + esc(x.table) : '') + '</span><small class="mut">' + esc(x.number) + ' · ' + esc(x.status.replace('_', ' ')) + '</small>' + (x.notes ? '<small class="mut">' + esc(x.notes) + '</small>' : '') +
      (x.can_cancel ? '<button class="btn sec cx" data-i="' + x.id + '">Cancel this booking</button>' : '') + '</div>';
    v.innerHTML = '<h2>Upcoming bookings</h2>' + (r.j.upcoming.map(card).join('') || '<p class="mut">No upcoming bookings. <a href="#/go/book">Book a table</a>.</p>') +
      (r.j.past.length ? '<h2>Earlier bookings</h2>' + r.j.past.map(card).join('') : '') + '<div id="wl2"></div><h2>Your orders</h2><p><a class="btn sec" href="#/orders" style="text-align:center;text-decoration:none">See your order history</a></p><a class="btn sec" href="#/history" style="text-align:center;text-decoration:none">Points history</a>';
    v.querySelectorAll('.cx').forEach((b) => { b.onclick = async () => { if (!confirm('Cancel this booking?')) return; const x = await api('POST', '/reservations/' + b.dataset.i + '/cancel', {}); x.ok ? (toast('Booking cancelled'), activityView()) : toast(x.j.error || 'Could not cancel.'); }; });
    const w = await api('GET', '/waitlist'); const box = $('#wl2');
    if (box && w.ok && w.j.entries.length) box.innerHTML = '<h2>Waiting list</h2>' + w.j.entries.map((e) => '<div class="offer"><b>' + esc(e.place) + ': party of ' + num(e.party_size) + '</b><span>' + (e.status === 'notified' ? 'Your table is ready.' : (e.ahead ? num(e.ahead) + ' ahead of you' : 'You are next')) + '</span></div>').join('');
  }
  async function ordersView(before) {
    chrome('Your orders', 'activity'); const v = $('#view'); if (!before) v.innerHTML = '<p class="mut center">Loading…</p>';
    let r; try { r = await api('GET', '/orders' + (before ? '?before=' + before : '')); } catch (e) { v.innerHTML = '<p class="center err">No connection.</p>'; return; }
    if (!r.ok) { v.innerHTML = '<p class="err">' + esc(r.j.error || 'Could not load.') + '</p>'; return; }
    const rows = r.j.items.map((o) => '<div class="offer"><b>' + esc(o.place) + ' · ' + esc(money(o.total_cents, o.currency)) + '</b><span>' + esc(o.date) + (o.type ? ' · ' + esc(String(o.type).replace('_', ' ')) : '') + (o.points ? ' · +' + num(o.points) + ' points' : '') + '</span>' + (o.lines.length ? '<small class="mut">' + o.lines.map(esc).join(', ') + '</small>' : '') + '</div>').join('');
    const tk = (!before && r.j.tickets && r.j.tickets.length) ? '<h2>Your tickets</h2>' + r.j.tickets.map((t) => '<div class="offer"><b>' + esc(t.event) + '</b><span>' + esc(t.when) + ' · ' + esc(money(t.total_cents)) + (t.points_used ? ' + ' + num(t.points_used) + ' points' : '') + (t.status === 'refunded' ? ' · refunded' : '') + '</span><small class="mut">' + esc(t.number) + '</small></div>').join('') + '<h2>Orders at the table, counter and online</h2>' : '';
    if (!before) v.innerHTML = back('activity', 'Activity') + tk + '<div id="list">' + (rows || '<p class="mut center" style="margin-top:30px">No orders yet. They appear when you show your card or code at the till.</p>') + '</div><div id="more"></div>'; else $('#list').insertAdjacentHTML('beforeend', rows);
    $('#more').innerHTML = r.j.next ? '<button class="btn sec" id="mb">Show older</button>' : ''; if (r.j.next) $('#mb').onclick = () => ordersView(r.j.next);
  }

  // ---------------------------------------------------------------- messages and privacy
  async function messagesView() {
    chrome('Messages', 'me'); const v = $('#view'); v.innerHTML = '<p class="mut center">Loading…</p>';
    let r; try { r = await api('GET', '/preferences'); } catch (e) { v.innerHTML = '<p class="center err">No connection.</p>'; return; }
    if (!r.ok) { v.innerHTML = '<p class="err">' + esc(r.j.error || 'Could not load.') + '</p>'; return; }
    const NAMES = { email: 'Email', sms: 'SMS', whatsapp: 'WhatsApp', push: 'App notifications' };
    v.innerHTML = back('me', 'Me') + '<p class="mut">Choose how we may contact you with offers. Your bookings, receipts and security messages are not affected. You can change this at any time.</p>' +
      Object.keys(r.j.channels).map((k) => '<label class="chk"><input class="ch" data-k="' + k + '" type="checkbox"' + (r.j.channels[k] ? ' checked' : '') + '><span>' + esc(NAMES[k] || k) + '</span></label>').join('') +
      '<h2>What you want to hear about</h2>' + r.j.topics.map((t) => '<label class="chk"><input class="it" type="checkbox" value="' + esc(t) + '"' + (r.j.interests.indexOf(t) >= 0 ? ' checked' : '') + '><span>' + esc(t) + '</span></label>').join('') + '<button class="btn" id="sv">Save my choices</button>';
    $('#sv').onclick = async () => {
      const channels = {}; v.querySelectorAll('.ch').forEach((c) => { channels[c.dataset.k] = c.checked; });
      const interests = Array.from(v.querySelectorAll('.it:checked')).map((c) => c.value);
      const x = await api('PUT', '/preferences', { channels, interests }); toast(x.ok ? 'Saved' : (x.j.error || 'Could not save.'));
    };
  }
  async function privacyView() {
    chrome('Privacy', 'me'); const v = $('#view'); v.innerHTML = '<p class="mut center">Loading…</p>';
    let r; try { r = await api('GET', '/privacy'); } catch (e) { v.innerHTML = '<p class="center err">No connection.</p>'; return; }
    if (!r.ok) { v.innerHTML = '<p class="err">' + esc(r.j.error || 'Could not load.') + '</p>'; return; }
    const P = r.j, ok = P.accepted_version === P.version;
    v.innerHTML = back('me', 'Me') + '<div class="offer"><b>How we use your data</b><span style="white-space:pre-line">' + esc(P.notice) + '</span></div>' +
      (ok ? '<p class="mut">You accepted this notice on ' + esc(dt(P.accepted_at)) + '.</p>' : '<button class="btn" id="ac">I have read and accept</button>') +
      '<h2>Your rights</h2><button class="btn sec" id="dl">Download a copy of my data</button><a class="btn sec" href="#/me" style="text-align:center;text-decoration:none">Ask to delete my membership</a>' +
      (P.log.length ? '<h2>Your consent history</h2>' + P.log.map((l) => '<div class="row"><div class="n">' + esc(l.what) + '<small>' + esc(dt(l.at)) + '</small></div><div>' + (l.granted ? 'Yes' : 'No') + '</div></div>').join('') : '');
    const ac = $('#ac'); if (ac) ac.onclick = async () => { const x = await api('POST', '/privacy/accept', {}); x.ok ? (toast('Thank you'), privacyView()) : toast(x.j.error || 'Could not save.'); };
    $('#dl').onclick = async () => {
      const x = await api('GET', '/export'); if (!x.ok) { toast(x.j.error || 'Could not prepare your data.'); return; }
      const a = document.createElement('a'); a.href = URL.createObjectURL(new Blob([JSON.stringify(x.j.data, null, 2)], { type: 'application/json' })); a.download = 'my-data.json'; document.body.appendChild(a); a.click(); a.remove(); setTimeout(() => URL.revokeObjectURL(a.href), 4000);
    };
  }
  async function privacyBanner() {
    try { const r = await api('GET', '/privacy'); const b = $('#view'); if (r.ok && r.j.accepted_version !== r.j.version && b && location.hash.replace('#/', '') === 'card') b.insertAdjacentHTML('afterbegin', '<a class="offer" href="#/privacy" style="display:block;text-decoration:none;color:inherit"><b>Please read our privacy notice</b><span>Tap to read and accept it.</span></a>'); } catch (e) { /* later */ }
  }

  // ---------------------------------------------------------------- routing
  function route() {
    shareToken();
    const h = (location.hash || '').replace(/^#\/?/, '') || 'card';
    if (!S.token) { if (h !== 'login') { location.hash = '#/login'; return; } return loginView('email', (ls.get('m.pending', {}) || {}).email); }
    if (h === 'login') { location.hash = '#/card'; return; }
    const go = h.match(/^go\/(book|order|events|feedback)$/);
    if (go) return frameView(go[1]);
    ({ card: cardView, eat: eatView, rewards: rewardsView, activity: activityView, orders: () => ordersView(), messages: messagesView, privacy: privacyView, offers: offersView, history: () => historyView(), vouchers: vouchersView, wallet: walletView, me: meView }[h] || cardView)();
  }
  window.addEventListener('hashchange', route);
  resolveStore().then((x) => { Array.isArray(x) && !S.token ? storeView(x) : route(); });
  if ('serviceWorker' in navigator) navigator.serviceWorker.register('sw.js').catch(() => {});
})();
