'use strict';
// MensaOS phone apps: shared helpers and small SVG charts (no libraries, so they work offline). Copied into each app's folder.
window.UI = (function () {
  const $ = (s, r) => (r || document).querySelector(s);
  const esc = (s) => String(s == null ? '' : s).replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
  const ls = { get(k, d) { try { const v = localStorage.getItem(k); return v === null ? d : JSON.parse(v); } catch (e) { return d; } }, set(k, v) { try { localStorage.setItem(k, JSON.stringify(v)); } catch (e) { /* full */ } }, del(k) { try { localStorage.removeItem(k); } catch (e) { /* ignore */ } } };
  const nf = (o) => new Intl.NumberFormat(undefined, o);
  const num = (v, d) => nf({ maximumFractionDigits: d == null ? 1 : d }).format(Number(v) || 0);
  const compact = (v) => { v = Number(v) || 0; const a = Math.abs(v); return a >= 1e9 ? num(v / 1e9, 1) + 'B' : a >= 1e6 ? num(v / 1e6, 1) + 'M' : a >= 1e4 ? num(v / 1e3, 0) + 'K' : a >= 1e3 ? num(v / 1e3, 1) + 'K' : num(v, 0); };
  /** Money arrives in cents. cur is shown small; compact keeps big figures readable on a phone. */
  const money = (c, cur, short) => { const v = (Number(c) || 0) / 100; return (short ? compact(v) : nf({ minimumFractionDigits: 0, maximumFractionDigits: v % 1 && Math.abs(v) < 1000 ? 2 : 0 }).format(v)) + (cur ? ' <small>' + esc(cur) + '</small>' : ''); };
  const moneyT = (c, cur, short) => money(c, cur, short).replace(/<[^>]+>/g, '');
  const ago = (iso) => { if (!iso) return 'never'; const m = Math.round((Date.now() - new Date(iso).getTime()) / 60000); return m < 1 ? 'just now' : m < 60 ? m + ' min ago' : m < 1440 ? Math.round(m / 60) + ' h ago' : Math.round(m / 1440) + ' d ago'; };
  const dlabel = (d, o) => new Date(String(d).slice(0, 10) + 'T12:00').toLocaleDateString(undefined, o || { weekday: 'short', day: 'numeric', month: 'short' });
  const initials = (n) => String(n || '?').trim().split(/\s+/).slice(0, 2).map((x) => x[0]).join('').toUpperCase();
  const delta = (p, invert) => { if (p === null || p === undefined) return '<span class="delta flat">new</span>'; const up = p > 0.05, dn = p < -0.05; const good = invert ? dn : up, bad = invert ? up : dn; return `<span class="delta ${good ? 'up' : bad ? 'down' : 'flat'}">${up ? '▲' : dn ? '▼' : '•'} ${num(Math.abs(p), 1)}%</span>`; };
  const COLORS = ['var(--c1)', 'var(--c2)', 'var(--c3)', 'var(--c4)', 'var(--c5)', 'var(--c6)'];

  // ---- app shell
  let toastT;
  function toast(m) { const t = $('#toast'); if (!t) return; t.textContent = m; t.classList.add('on'); clearTimeout(toastT); toastT = setTimeout(() => t.classList.remove('on'), 3500); }
  function sheet(html) { const s = $('#sheet'); if (html === null) { s.hidden = true; s.innerHTML = ''; return; } s.innerHTML = '<div>' + html + '</div>'; s.hidden = false; s.onclick = (e) => { if (e.target === s) sheet(null); }; return s; }
  /** The server client: JSON in and out, bearer token, 401 handler, offline as a thrown Offline. */
  class Offline extends Error {}
  function client(prefix, getToken, onExpired) {
    return async function api(method, path, body) {
      const h = { Accept: 'application/json' }; const dv = device(); if (dv) h['X-App-Device'] = dv; const t = getToken(); if (t) h.Authorization = 'Bearer ' + t; if (body !== undefined) h['Content-Type'] = 'application/json';
      let res; try { res = await fetch(prefix + path, { method, headers: h, body: body === undefined ? undefined : JSON.stringify(body) }); } catch (e) { throw new Offline('offline'); }
      let j = null; try { j = await res.json(); } catch (e) { /* not json */ }
      if (res.status === 401 && t && j && j.code === 'TOKEN_INVALID') onExpired('Please sign in again.');
      if (j && (j.code === 'DEVICE_REVOKED' || j.code === 'DEVICE_NOT_REGISTERED')) { forgetDevice(); if (t) onExpired('This device has been removed. Set it up again.'); }
      return { status: res.status, ok: !!(j && j.ok), j: j || { ok: false, error: 'The server answered with something unexpected.' } };
    };
  }
  // ---- device set-up: a phone must be registered (a manager adds it in the Back Office and gives a code) before anyone can sign in on it
  const APP = ((location.pathname.match(/\/app\/([a-z]+)/) || [])[1]) || 'app';
  const device = () => ls.get('device.' + APP, '');
  const forgetDevice = () => ls.del('device.' + APP);
  /** Shown instead of the sign-in page until this phone has been set up. done() runs when it has. */
  function registerView(done) {
    $('#bar').innerHTML = ''; $('#tabs').innerHTML = '';
    $('#view').innerHTML = `<div class="login"><img src="mark.png" alt=""><h1>Set up this device</h1><p class="sub">A manager must add this phone in the Back Office (Phone apps) first. Type the setup code they give you. It works once.</p>
      <label>Setup code</label><input id="dc" autocomplete="off" autocapitalize="characters" spellcheck="false"><label>Name for this phone</label><input id="dn" maxlength="80" placeholder="Optional"><button class="btn" id="dgo">Set up this device</button><div id="de" class="err"></div></div>`;
    $('#dgo').onclick = async () => {
      $('#de').textContent = ''; let res, j;
      try { res = await fetch('/api/v1/app/device/register', { method: 'POST', headers: { Accept: 'application/json', 'Content-Type': 'application/json' }, body: JSON.stringify({ app: APP, code: $('#dc').value.trim(), name: $('#dn').value.trim() || undefined }) }); j = await res.json(); } catch (e) { $('#de').textContent = 'No connection to the Back Office.'; return; }
      if (!j || !j.ok) { $('#de').textContent = (j && (j.error || (j.errors && Object.values(j.errors)[0][0]))) || 'That code did not work.'; return; }
      ls.set('device.' + APP, j.device_token); toast('This device is set up.'); done();
    };
  }
  const ICON = {
    tasks: '<rect x="5" y="4" width="14" height="17" rx="2"/><path d="M9 4h6v3H9z"/><path d="m8.5 13 2 2 4-4"/>',
    pulse: '<path d="M3 12h4l3-8 4 16 3-8h4"/>', home: '<path d="M3 11.5 12 4l9 7.5"/><path d="M5 10v10h14V10"/>', chart: '<path d="M4 20V10"/><path d="M10 20V4"/><path d="M16 20v-7"/><path d="M22 20H2"/>', trophy: '<path d="M8 21h8"/><path d="M12 17v4"/><path d="M7 4h10v5a5 5 0 0 1-10 0z"/><path d="M17 5h3v2a3 3 0 0 1-3 3"/><path d="M7 5H4v2a3 3 0 0 0 3 3"/>',
    leave: '<rect x="3" y="5" width="18" height="16" rx="2"/><path d="M3 10h18"/><path d="M8 3v4"/><path d="M16 3v4"/>', user: '<circle cx="12" cy="8" r="4"/><path d="M4 21a8 8 0 0 1 16 0"/>', wallet: '<path d="M3 7h16a2 2 0 0 1 2 2v9a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2z"/><path d="M3 7l12-3v3"/><circle cx="16.5" cy="13.5" r="1.2"/>',
    cost: '<path d="M4 4h16v6H4z"/><path d="M6 10v10h12V10"/><path d="M10 14h4"/>', people: '<circle cx="9" cy="8" r="3.5"/><path d="M2.5 20a6.5 6.5 0 0 1 13 0"/><circle cx="17" cy="9" r="2.5"/><path d="M17 14a5 5 0 0 1 5 5"/>', inbox: '<path d="M3 13l3-8h12l3 8"/><path d="M3 13v6h18v-6h-5l-1 2h-6l-1-2z"/>', box: '<path d="M21 8 12 3 3 8v8l9 5 9-5z"/><path d="M3 8l9 5 9-5"/><path d="M12 13v8"/>', list: '<path d="M8 6h13"/><path d="M8 12h13"/><path d="M8 18h13"/><path d="M3 6h.01"/><path d="M3 12h.01"/><path d="M3 18h.01"/>',
  };
  const icon = (n) => `<svg viewBox="0 0 24 24" aria-hidden="true">${ICON[n] || ''}</svg>`;
  /** Bottom navigation: items are [hash, label, iconName, badge?]. */
  function tabs(items, current) { $('#tabs').innerHTML = items.map(([h, l, i, b]) => `<a href="${h}" class="${current === h ? 'on' : ''}">${icon(i)}<span>${esc(l)}</span>${b ? `<span class="badge">${b}</span>` : ''}</a>`).join(''); }
  function header(title, o) { o = o || {}; $('#bar').innerHTML = (o.back ? `<button data-go="${o.back}" aria-label="Back">‹</button>` : '<img class="mk" src="mark.png" alt="">') + `<h1>${o.eyebrow ? `<small>${esc(o.eyebrow)}</small>` : ''}${esc(title)}</h1>` + (o.right || ''); }
  function skeleton(n) { return Array.from({ length: n || 3 }, () => '<div class="skel"></div>').join(''); }

  // ---- charts
  const uid = (() => { let i = 0; return () => 'g' + (++i); })();
  /** Area/line chart. pts: [{x: label, y: number}] */
  /** Entrance animation plays the first time a chart is drawn, not on every refresh of the same figures. */
  const seenCharts = new Set();
  const fresh = (label, pts) => { const k = (label || '') + '|' + pts.length + '|' + (pts[0] && pts[0].x) + '|' + (pts.length && pts[pts.length - 1].x); if (seenCharts.has(k)) return ''; seenCharts.add(k); return ' an'; };
  function area(pts, o) {
    o = o || {}; const W = 320, H = o.h || 150, pl = 4, pr = 4, pt = 14, pb = 22; if (!pts.length) return '<div class="empty">No data yet.</div>';
    const ys = pts.map((p) => p.y), max = Math.max(1, ...ys) * 1.08, n = pts.length, gx = (i) => pl + (n === 1 ? (W - pl - pr) / 2 : i * (W - pl - pr) / (n - 1)), gy = (v) => pt + (H - pt - pb) * (1 - v / max);
    const d = pts.map((p, i) => (i ? 'L' : 'M') + gx(i).toFixed(1) + ' ' + gy(p.y).toFixed(1)).join(' '), id = uid(), col = o.color || 'var(--c1)', fmt = o.fmt || ((v) => compact(v));
    const lastI = n - 1, hi = ys.indexOf(Math.max(...ys)), idx = [0, Math.floor((n - 1) / 2), n - 1].filter((v, i, a) => a.indexOf(v) === i);
    return `<svg class="ch${fresh(o.label, pts)}" viewBox="0 0 ${W} ${H}" role="img" aria-label="${esc(o.label || 'Trend')}"><defs><linearGradient id="${id}" x1="0" y1="0" x2="0" y2="1"><stop offset="0" stop-color="${col}" stop-opacity=".38"/><stop offset="1" stop-color="${col}" stop-opacity="0"/></linearGradient></defs>
      <line class="ax" x1="${pl}" x2="${W - pr}" y1="${H - pb}" y2="${H - pb}"/><path d="${d} L${gx(lastI).toFixed(1)} ${H - pb} L${gx(0).toFixed(1)} ${H - pb} Z" fill="url(#${id})" class="fa"/><path d="${d}" pathLength="1" class="ln" fill="none" stroke="${col}" stroke-width="2.4" stroke-linejoin="round" stroke-linecap="round"/>
      <circle cx="${gx(lastI).toFixed(1)}" cy="${gy(ys[lastI]).toFixed(1)}" r="4.5" fill="var(--pink)" stroke="var(--ground)" stroke-width="2"/>
      <text x="${gx(hi).toFixed(1)}" y="${(gy(ys[hi]) - 7).toFixed(1)}" text-anchor="${hi === 0 ? 'start' : hi === lastI ? 'end' : 'middle'}" style="fill:var(--ink)">${esc(fmt(ys[hi]))}</text>
      ${idx.map((i) => `<text x="${gx(i).toFixed(1)}" y="${H - 6}" text-anchor="${i === 0 ? 'start' : i === lastI ? 'end' : 'middle'}">${esc(pts[i].x)}</text>`).join('')}</svg>`;
  }
  /** Vertical bars. pts: [{x, y}], the tallest is in pink when o.peak. */
  function bars(pts, o) {
    o = o || {}; const W = 320, H = o.h || 130, pb = 20, pt = 12; if (!pts.length) return '<div class="empty">No data yet.</div>';
    const max = Math.max(1, ...pts.map((p) => p.y)), n = pts.length, bw = (W / n) * 0.66, top = pts.map((p) => p.y).indexOf(max), step = Math.ceil(n / (o.labels || 7));
    return `<svg class="ch${fresh(o.label, pts)}" viewBox="0 0 ${W} ${H}" role="img" aria-label="${esc(o.label || 'Bars')}"><line class="ax" x1="0" x2="${W}" y1="${H - pb}" y2="${H - pb}"/>` + pts.map((p, i) => {
      const h = Math.max(p.y > 0 ? 2 : 0, (H - pb - pt) * p.y / max), x = (W / n) * i + (W / n - bw) / 2; return `<rect x="${x.toFixed(1)}" y="${(H - pb - h).toFixed(1)}" width="${bw.toFixed(1)}" height="${h.toFixed(1)}" rx="${Math.min(5, bw / 2).toFixed(1)}" class="bar" style="--i:${i}" fill="${o.peak && i === top ? 'var(--pink)' : (o.color || 'var(--c1)')}"${o.peak && i === top ? '' : ' opacity=".85"'}/>` + (i % step === 0 ? `<text x="${(x + bw / 2).toFixed(1)}" y="${H - 5}" text-anchor="middle">${esc(p.x)}</text>` : '');
    }).join('') + '</svg>';
  }
  /** Horizontal bars as HTML so long names wrap/ellipsis. rows: [{name, value, label?}] */
  function hbars(rows, o) {
    o = o || {}; if (!rows.length) return '<div class="empty">Nothing to show.</div>'; const max = Math.max(1, ...rows.map((r) => Math.abs(r.value))), fmt = o.fmt || compact;
    return rows.map((r, i) => `<div class="hb"><span class="t">${esc(r.name)}</span><span class="tr"><i style="width:${Math.max(2, Math.abs(r.value) / max * 100).toFixed(1)}%;background:${o.mono ? 'var(--c1)' : COLORS[i % COLORS.length]}"></i></span><span class="v">${r.label != null ? r.label : esc(fmt(r.value))}</span></div>`).join('');
  }
  /** Donut with a legend. rows: [{name, value}] */
  function donut(rows, o) {
    o = o || {}; const tot = rows.reduce((a, r) => a + r.value, 0); if (!tot) return '<div class="empty">Nothing to show.</div>'; const R = 46, C = 2 * Math.PI * R; let off = 0, fmt = o.fmt || compact;
    const arcs = rows.map((r, i) => { const len = r.value / tot * C, s = `<circle r="${R}" cx="60" cy="60" fill="none" stroke="${COLORS[i % COLORS.length]}" stroke-width="16" stroke-dasharray="${Math.max(0, len - 1.5).toFixed(2)} ${(C - len + 1.5).toFixed(2)}" stroke-dashoffset="${(-off).toFixed(2)}" transform="rotate(-90 60 60)" class="arc" style="--i:${i}"/>`; off += len; return s; }).join('');
    return `<div class="ringwrap"><div class="ring" style="width:120px;height:120px"><svg viewBox="0 0 120 120" width="120" height="120" role="img" aria-label="${esc(o.label || 'Split')}">${arcs}</svg><div class="c"><div>${esc(o.center != null ? o.center : fmt(tot))}${o.centerSub ? `<small>${esc(o.centerSub)}</small>` : ''}</div></div></div>
      <div class="legend" style="flex-direction:column;margin:0;gap:7px">${rows.map((r, i) => `<span><i style="background:${COLORS[i % COLORS.length]}"></i>${esc(r.name)} <b style="color:var(--ink)">${Math.round(r.value / tot * 100)}%</b></span>`).join('')}</div></div>`;
  }
  /** A ring gauge: pct 0-100 in the middle. */
  function ring(pct, o) {
    o = o || {}; const p = Math.max(0, Math.min(100, Number(pct) || 0)), S = o.size || 104, R = S / 2 - 9, C = 2 * Math.PI * R;
    return `<div class="ring" style="width:${S}px;height:${S}px"><svg viewBox="0 0 ${S} ${S}" width="${S}" height="${S}" role="img" aria-label="${esc(o.label || 'Progress')}"><circle cx="${S / 2}" cy="${S / 2}" r="${R}" fill="none" stroke="rgba(219,242,252,.13)" stroke-width="10"/>
      <circle cx="${S / 2}" cy="${S / 2}" r="${R}" fill="none" stroke="${o.color || 'var(--pink)'}" stroke-width="10" stroke-linecap="round" stroke-dasharray="${(C * p / 100).toFixed(1)} ${C.toFixed(1)}" transform="rotate(-90 ${S / 2} ${S / 2})"/></svg>
      <div class="c"><div>${o.text != null ? o.text : Math.round(p) + '%'}${o.sub ? `<small>${esc(o.sub)}</small>` : ''}</div></div></div>`;
  }
  /** A bar showing a value against a target (food cost %). */
  function bullet(value, target, max) {
    const m = max || Math.max(50, target * 1.6, value * 1.1), v = Math.min(100, value / m * 100), t = Math.min(100, target / m * 100), bad = value > target;
    return `<div style="position:relative;height:14px;border-radius:99px;background:rgba(219,242,252,.12);margin:10px 0 4px"><i style="position:absolute;left:0;top:0;bottom:0;width:${v.toFixed(1)}%;border-radius:99px;background:${bad ? 'var(--bad)' : 'var(--ok)'}"></i><i style="position:absolute;left:${t.toFixed(1)}%;top:-4px;bottom:-4px;width:3px;background:var(--seal);border-radius:2px"></i></div>
      <div class="mut" style="font-size:12.5px;display:flex;justify-content:space-between"><span>0%</span><span>target ${num(target, 0)}%</span></div>`;
  }
  function spark(vals, o) {
    o = o || {}; if (vals.length < 2) return ''; const W = 90, H = 28, max = Math.max(...vals), min = Math.min(...vals), r = max - min || 1;
    return `<svg viewBox="0 0 ${W} ${H}" width="${W}" height="${H}" aria-hidden="true"><path d="${vals.map((v, i) => (i ? 'L' : 'M') + (i * W / (vals.length - 1)).toFixed(1) + ' ' + (H - 3 - (v - min) / r * (H - 6)).toFixed(1)).join(' ')}" fill="none" stroke="${o.color || 'var(--c1)'}" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg>`;
  }
  return { device, forgetDevice, registerView, $, esc, ls, num, compact, money, moneyT, ago, dlabel, initials, delta, toast, sheet, client, Offline, tabs, header, skeleton, area, bars, hbars, donut, ring, bullet, spark, icon };
})();
