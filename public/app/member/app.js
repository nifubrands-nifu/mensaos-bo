'use strict';
// Loyalty app for a business's customers: sign in with an emailed code, see points, history and vouchers, show the card at the till.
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
  function signedOut(m) { ls.del('m.token'); S.token = ''; S.me = null; location.hash = '#/login'; m && toast(m); }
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
    document.title = (b && b.name) || 'Loyalty card'; $('#tc').setAttribute('content', pri); $('#atl').setAttribute('content', ((b && b.name) || 'Loyalty').slice(0, 14));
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
        ls.del('m.pending'); S.token = r.j.token; ls.set('m.token', S.token); if (r.j.created) toast('Welcome! You are now a member.'); location.hash = '#/card';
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
    startQr();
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
    chrome('Offers', 'offers'); const v = $('#view'); v.innerHTML = '<p class="mut center">Loading…</p>';
    if (!S.store) { v.innerHTML = '<p class="mut center" style="margin-top:30px">Choose your place in the Me tab to see its offers.</p>'; return; }
    let r; try { r = await api('GET', '/offers?store=' + encodeURIComponent(S.store)); } catch (e) { v.innerHTML = '<p class="center err">No connection.</p>'; return; }
    if (!r.ok) { v.innerHTML = '<p class="err">' + esc(r.j.error || 'Could not load.') + '</p>'; return; }
    v.innerHTML = (r.j.offers.map((o) => '<div class="offer"><b>' + esc(o.name) + '</b>' + (o.description ? '<span>' + esc(o.description) + '</span>' : '') + (o.ends_on ? '<small class="mut">Until ' + esc(o.ends_on) + '</small>' : '') + '</div>').join('') || '<p class="mut center" style="margin-top:30px">No offers right now. Check back soon.</p>') +
      (r.j.birthday_set ? '' : '<p class="mut">Add your birthday in the Me tab to get birthday treats.</p>') + '<p class="mut">Offers apply by themselves when you show your code at the till.</p>';
  }

  // ---------------------------------------------------------------- history
  async function historyView(before) {
    chrome('History', 'history'); const v = $('#view'); if (!before) v.innerHTML = '<p class="mut center">Loading…</p>';
    let r; try { r = await api('GET', '/history' + (before ? '?before=' + before : '')); } catch (e) { v.innerHTML = '<p class="center err">No connection.</p>'; return; }
    if (!r.ok) { v.innerHTML = '<p class="err">' + esc(r.j.error || 'Could not load.') + '</p>'; return; }
    const rows = r.j.items.map((i) => '<div class="row"><div class="n">' + esc(i.label) + '<small>' + esc(new Date(i.at).toLocaleDateString(undefined, { day: 'numeric', month: 'short', year: 'numeric' })) + (i.place ? ' · ' + esc(i.place) : '') + (i.expires_on ? ' · expires ' + esc(i.expires_on) : '') + '</small></div><div class="' + (i.points >= 0 ? 'pos' : 'neg') + '">' + (i.points > 0 ? '+' : '') + num(i.points) + '</div></div>').join('');
    if (!before) v.innerHTML = '<div id="list">' + (rows || '<p class="mut center" style="margin-top:30px">No points yet. They appear after your next visit.</p>') + '</div><div id="more"></div>'; else $('#list').insertAdjacentHTML('beforeend', rows);
    $('#more').innerHTML = r.j.next ? '<button class="btn sec" id="mb">Show older</button>' : ''; if (r.j.next) $('#mb').onclick = () => historyView(r.j.next);
  }

  // ---------------------------------------------------------------- vouchers
  async function vouchersView() {
    chrome('Vouchers', 'vouchers'); const v = $('#view'); v.innerHTML = '<p class="mut center">Loading…</p>';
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
    chrome('Wallet', 'wallet'); const v = $('#view'); clearInterval(qrTimer); v.innerHTML = '<p class="mut center">Loading…</p>';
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
      '<button class="btn sec" id="cs">Change place</button><button class="btn" id="out" style="margin-top:24px">Sign out</button>';
    $('#cs').onclick = async () => { const r3 = await api('GET', '/brand'); const l = (r3.ok && r3.j.stores) || []; l.length > 1 ? storeView(l) : toast('Only one place is on the app.'); };
    const sb = $('#sb'); if (sb) sb.onclick = async () => { const r2 = await api('PATCH', '/me', { birthday: $('#bd').value }); r2.ok ? (S.me = r2.j.me, toast('Saved'), meView()) : toast((r2.j.errors && r2.j.errors.birthday && r2.j.errors.birthday[0]) || r2.j.error || 'Could not save.'); };
    $('#sn').onclick = async () => { const r2 = await api('PATCH', '/me', { name: $('#nm').value }); r2.ok ? (S.me = r2.j.me, toast('Saved')) : toast((r2.j.errors && r2.j.errors.name && r2.j.errors.name[0]) || r2.j.error || 'Could not save.'); };
    $('#mk').onchange = async () => { const r2 = await api('PATCH', '/me', { marketing_email: $('#mk').checked }); r2.ok ? (S.me = r2.j.me, toast(S.me.marketing_email ? 'You will get offers' : 'No more offers')) : toast('Could not save.'); };
    const ask = (id, kind, q) => { $(id).onclick = async () => { if (!confirm(q)) return; const r2 = await api('POST', '/requests', { kind }); if (r2.ok) { toast('Request sent'); meView(); } else toast(r2.j.error || 'Could not send.'); }; };
    ask('#rx', 'export', 'Ask the business for a copy of your data?'); ask('#re', 'erasure', 'Ask the business to delete your membership and data? Your points will be lost.');
    $('#out').onclick = async () => { try { await api('POST', '/auth/logout', {}); } catch (e) { /* expires by itself */ } signedOut(); };
  }

  // ---------------------------------------------------------------- routing
  function route() {
    const h = (location.hash || '').replace(/^#\/?/, '') || 'card';
    if (!S.token) { if (h !== 'login') { location.hash = '#/login'; return; } return loginView('email', (ls.get('m.pending', {}) || {}).email); }
    if (h === 'login') { location.hash = '#/card'; return; }
    ({ card: cardView, offers: offersView, history: () => historyView(), vouchers: vouchersView, wallet: walletView, me: meView }[h] || cardView)();
  }
  window.addEventListener('hashchange', route);
  resolveStore().then((x) => { Array.isArray(x) && !S.token ? storeView(x) : route(); });
  if ('serviceWorker' in navigator) navigator.serviceWorker.register('sw.js').catch(() => {});
})();
