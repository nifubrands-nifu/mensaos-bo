/* Back Office charts: small SVG charts with no libraries, so they work offline. Any element <div class="bo-chart" data-spec='{...}'> is drawn.
   spec: { type: 'bar' | 'hbar' | 'line' | 'donut', labels: [], sets: [{name, values, color, dash}], fmt: 'money' | 'num' | 'pct', cur: 'KES',
           band: {lo: [], hi: [], name}      (line: a shaded likely range)
           signColors: [above, below]        (bar: colour a bar by whether it is above or below zero) }
   Effects: bars grow, lines draw in and area fades up when the chart scrolls into view; a hover guide, highlighted points and a tooltip show every series for the day;
   click a legend entry to hide or show that series; a donut slice lifts on hover and the centre shows its share. Animations are off when the person prefers reduced motion. */
(function () {
  var COLORS = ['#072D59', '#FD6E88', '#2A8FC4', '#8CC8E8', '#B04A64', '#5B6778', '#1A4B8C', '#F9A8B8'];
  var NS = 'http://www.w3.org/2000/svg';
  var uid = 0;
  var still = !!(window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches);

  function el(n, a, t) { var e = document.createElementNS(NS, n); for (var k in a) if (a[k] != null) e.setAttribute(k, a[k]); if (t != null) e.textContent = t; return e; }
  function fmtFor(spec) {
    var cur = spec.cur ? spec.cur + ' ' : '';
    return {
      money: function (n) { return cur + Number(n).toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 }); },
      pct: function (n) { return Number(n).toLocaleString(undefined, { maximumFractionDigits: 1 }) + '%'; },
      num: function (n) { return Number(n).toLocaleString(undefined, { maximumFractionDigits: 2 }); }
    }[spec.fmt || 'num'];
  }
  function short(n) { var a = Math.abs(n); if (a >= 1e9) return +(n / 1e9).toFixed(1) + 'B'; if (a >= 1e6) return +(n / 1e6).toFixed(1) + 'M'; if (a >= 1e4) return +(n / 1e3).toFixed(1) + 'k'; return +Number(n).toFixed(2) + ''; }
  function nice(max) { if (max <= 0) return 1; var p = Math.pow(10, Math.floor(Math.log10(max))), f = max / p; return (f <= 1 ? 1 : f <= 2 ? 2 : f <= 5 ? 5 : 10) * p; }
  function clip(s, n) { s = String(s == null ? '' : s); return s.length > n ? s.slice(0, n - 1) + '…' : s; }
  function num(v) { v = Number(v); return isFinite(v) ? v : 0; }

  /* tooltip: one shared element, built with text nodes only */
  var tip = null;
  function tipEl() { if (!tip) { tip = document.createElement('div'); tip.className = 'bo-tip'; tip.setAttribute('role', 'tooltip'); document.body.appendChild(tip); } return tip; }
  function showTip(title, rows, ev) {
    var t = tipEl(); t.textContent = '';
    if (title) { var b = document.createElement('b'); b.textContent = title; t.appendChild(b); }
    rows.forEach(function (r) {
      var d = document.createElement('div'), i = document.createElement('i'), s = document.createElement('span');
      if (r[2]) { i.style.background = r[2]; d.appendChild(i); }
      d.appendChild(document.createTextNode(r[0] ? r[0] + ' ' : '')); s.textContent = r[1]; d.appendChild(s); t.appendChild(d);
    });
    t.classList.add('on'); moveTip(ev);
  }
  function moveTip(ev) {
    if (!tip) return; var pad = 14, w = tip.offsetWidth, h = tip.offsetHeight, x = ev.clientX + pad, y = ev.clientY + pad;
    if (x + w > window.innerWidth - 8) x = ev.clientX - w - pad; if (y + h > window.innerHeight - 8) y = ev.clientY - h - pad;
    tip.style.transform = 'translate(' + Math.max(4, x) + 'px,' + Math.max(4, y) + 'px)';
  }
  function hideTip() { if (tip) tip.classList.remove('on'); }
  window.addEventListener('scroll', hideTip, { passive: true });

  /* a smooth line that never overshoots the data (monotone cubic) */
  function curve(p) {
    var n = p.length, d = 'M' + p[0][0] + ' ' + p[0][1], i;
    if (n < 3) { for (i = 1; i < n; i++) d += 'L' + p[i][0] + ' ' + p[i][1]; return d; }
    var dx = [], m = [], t = [];
    for (i = 0; i < n - 1; i++) { dx[i] = (p[i + 1][0] - p[i][0]) || 1; m[i] = (p[i + 1][1] - p[i][1]) / dx[i]; }
    t[0] = m[0]; t[n - 1] = m[n - 2];
    for (i = 1; i < n - 1; i++) t[i] = m[i - 1] * m[i] <= 0 ? 0 : (m[i - 1] + m[i]) / 2;
    for (i = 0; i < n - 1; i++) {
      if (m[i] === 0) { t[i] = 0; t[i + 1] = 0; continue; }
      var a = t[i] / m[i], b = t[i + 1] / m[i], s = a * a + b * b;
      if (s > 9) { var k = 3 / Math.sqrt(s); t[i] = k * a * m[i]; t[i + 1] = k * b * m[i]; }
    }
    for (i = 0; i < n - 1; i++) d += 'C' + (p[i][0] + dx[i] / 3) + ' ' + (p[i][1] + t[i] * dx[i] / 3) + ' ' + (p[i + 1][0] - dx[i] / 3) + ' ' + (p[i + 1][1] - t[i + 1] * dx[i] / 3) + ' ' + p[i + 1][0] + ' ' + p[i + 1][1];
    return d;
  }
  function straight(p) { return p.map(function (q, i) { return (i ? 'L' : 'M') + q[0] + ' ' + q[1]; }).join(''); }

  function legend(box, spec, sets, hidden, redraw) {
    if (sets.length < 2 && spec.type !== 'donut' && !spec.band) return;
    if (spec.type === 'donut') return;
    var d = document.createElement('div'); d.className = 'legend';
    sets.forEach(function (s, i) {
      var b = document.createElement('button'); b.type = 'button'; b.className = hidden[i] ? 'off' : ''; b.title = 'Click to hide or show';
      var sw = document.createElement('i'); sw.style.background = s.color || COLORS[i % COLORS.length]; if (s.dash) sw.className = 'dash';
      b.appendChild(sw); b.appendChild(document.createTextNode(s.name || '')); b.onclick = function () { hidden[i] = !hidden[i]; if (hidden.every(Boolean)) hidden[i] = false; redraw(); }; d.appendChild(b);
    });
    if (spec.band) { var sp = document.createElement('span'); sp.innerHTML = '<i class="band"></i>'; sp.appendChild(document.createTextNode(spec.band.name || 'Likely range')); d.appendChild(sp); }
    box.appendChild(d);
  }

  function gradient(defs, id, color, top, bottom, horizontal) {
    var g = el('linearGradient', horizontal ? { id: id, x1: 0, x2: 1, y1: 0, y2: 0 } : { id: id, x1: 0, x2: 0, y1: 0, y2: 1 });
    g.appendChild(el('stop', { offset: '0%', 'stop-color': color, 'stop-opacity': top })); g.appendChild(el('stop', { offset: '100%', 'stop-color': color, 'stop-opacity': bottom })); defs.appendChild(g);
  }

  function draw(box, keep) {
    var spec; try { spec = JSON.parse(box.getAttribute('data-spec')); } catch (e) { return; }
    var labels = spec.labels || [], all = spec.sets || [{ name: '', values: spec.values || [] }], f = fmtFor(spec), id = 'bc' + (++uid);
    var hidden = (keep && box.__hidden && box.__hidden.length === all.length) ? box.__hidden : all.map(function () { return false; }); box.__hidden = hidden;
    var sets = all.map(function (s, i) { return Object.assign({}, s, { _i: i }); }).filter(function (s, i) { return !hidden[i]; });
    var any = all.some(function (s) { return (s.values || []).some(function (v) { return num(v) !== 0; }); });
    box.innerHTML = ''; box.classList.remove('go', 'nomo'); hideTip();
    if (!any) { var e = document.createElement('div'); e.className = 'empty'; e.textContent = 'No data yet'; box.appendChild(e); return; }
    var W = 640, H = 260, svg = el('svg', { viewBox: '0 0 ' + W + ' ' + H, role: 'img', 'aria-label': (spec.title || 'chart') + (labels.length ? ': ' + labels.length + ' points' : '') }), defs = el('defs', {}); svg.appendChild(defs);

    if (spec.type === 'donut') {
      var vals = all[0].values.map(num), tot = vals.reduce(function (a, b) { return a + b; }, 0), cx = 130, cy = 130, R = 110, r = 66, ang = -Math.PI / 2, g = el('g', { 'class': 'donut' }), k = 0;
      var big = el('text', { x: cx, y: cy - 2, 'text-anchor': 'middle', 'font-size': 20, 'font-weight': 700, fill: '#0B1633' }, short(tot)), small = el('text', { x: cx, y: cy + 16, 'text-anchor': 'middle', 'font-size': 11, fill: '#64748b' }, 'total');
      var live = vals.filter(function (x) { return x > 0; }).length;
      vals.forEach(function (v, i) {
        if (v <= 0) return; var a2 = ang + 2 * Math.PI * v / tot, mid = (ang + a2) / 2, c = COLORS[i % COLORS.length], seg;
        if (live === 1) seg = el('circle', { cx: cx, cy: cy, r: (R + r) / 2, fill: 'none', stroke: c, 'stroke-width': R - r, 'class': 'seg' });
        else {
          var large = a2 - ang > Math.PI ? 1 : 0;
          seg = el('path', { d: 'M' + (cx + R * Math.cos(ang)) + ' ' + (cy + R * Math.sin(ang)) + 'A' + R + ' ' + R + ' 0 ' + large + ' 1 ' + (cx + R * Math.cos(a2)) + ' ' + (cy + R * Math.sin(a2)) +
            'L' + (cx + r * Math.cos(a2)) + ' ' + (cy + r * Math.sin(a2)) + 'A' + r + ' ' + r + ' 0 ' + large + ' 0 ' + (cx + r * Math.cos(ang)) + ' ' + (cy + r * Math.sin(ang)) + 'Z', fill: c, stroke: '#fff', 'stroke-width': 2, 'class': 'seg' });
        }
        seg.style.setProperty('--i', k++); seg.style.transformOrigin = cx + 'px ' + cy + 'px'; seg.style.setProperty('--dx', (Math.cos(mid) * 7) + 'px'); seg.style.setProperty('--dy', (Math.sin(mid) * 7) + 'px');
        var pc = Math.round(100 * v / tot);
        seg.addEventListener('pointerenter', function (ev) { big.textContent = pc + '%'; small.textContent = clip(labels[i], 14); showTip(labels[i], [['', f(v) + ' (' + pc + '%)', c]], ev); });
        seg.addEventListener('pointermove', moveTip);
        seg.addEventListener('pointerleave', function () { big.textContent = short(tot); small.textContent = 'total'; hideTip(); });
        g.appendChild(seg); ang = a2;
      });
      svg.appendChild(g); svg.appendChild(big); svg.appendChild(small);
      vals.forEach(function (v, i) { var y = 30 + i * 24; if (y > H - 10) return; var row = el('g', { 'class': 'fa' }); row.appendChild(el('rect', { x: 290, y: y - 10, width: 12, height: 12, rx: 3, fill: COLORS[i % COLORS.length] }));
        row.appendChild(el('text', { x: 310, y: y, 'font-size': 13, fill: '#0B1633' }, clip(labels[i], 24) + '  ' + Math.round(100 * v / tot) + '%')); svg.appendChild(row); });
      box.appendChild(svg); start(box, keep); return;
    }

    var vmax = 0, vmin = 0; sets.forEach(function (s) { s.values.forEach(function (v) { v = num(v); vmax = Math.max(vmax, v); vmin = Math.min(vmin, v); }); });
    if (spec.band) { (spec.band.hi || []).forEach(function (v) { vmax = Math.max(vmax, num(v)); }); (spec.band.lo || []).forEach(function (v) { vmin = Math.min(vmin, num(v)); }); }
    var top = nice(vmax), bottom = vmin < 0 ? -nice(-vmin) : 0, span = (top - bottom) || 1;

    if (spec.type === 'hbar') {
      var n = labels.length, rowH = Math.min(34, Math.max(20, 230 / n)), padL = 130, padR = 70, h = n * rowH + 20, base = sets[0], c0 = base.color || COLORS[base._i % COLORS.length]; svg.setAttribute('viewBox', '0 0 ' + W + ' ' + h);
      gradient(defs, id + 'h', c0, 0.78, 1, true);
      for (var t = 0; t <= 4; t++) { var x = padL + (W - padL - padR) * t / 4; svg.appendChild(el('line', { x1: x, x2: x, y1: 4, y2: h - 14, 'class': 'gl' })); svg.appendChild(el('text', { x: x, y: h - 2, 'text-anchor': 'middle', 'font-size': 10.5, fill: '#64748b' }, short(top * t / 4))); }
      labels.forEach(function (l, i) {
        var v = num(base.values[i]), w = (W - padL - padR) * v / top, y = 8 + i * rowH;
        svg.appendChild(el('text', { x: padL - 8, y: y + rowH / 2 + 3, 'text-anchor': 'end', 'font-size': 12, fill: '#0B1633' }, clip(l, 20)));
        var rect = el('rect', { x: padL, y: y + 3, width: Math.max(w, 1), height: rowH - 8, rx: 5, fill: 'url(#' + id + 'h)', 'class': 'hb' }); rect.style.setProperty('--i', i); svg.appendChild(rect);
        var vt = el('text', { x: padL + w + 6, y: y + rowH / 2 + 3, 'font-size': 11.5, fill: '#475569', 'class': 'fa' }, short(v)); svg.appendChild(vt);
        var hit = el('rect', { x: 0, y: y, width: W, height: rowH, fill: 'transparent' });
        hit.addEventListener('pointerenter', function (ev) { rect.classList.add('on'); showTip(l, [['', f(v), c0]], ev); }); hit.addEventListener('pointermove', moveTip); hit.addEventListener('pointerleave', function () { rect.classList.remove('on'); hideTip(); }); svg.appendChild(hit);
      });
      box.appendChild(svg); start(box, keep); return;
    }

    var L = 54, R2 = 14, T = 16, B = 44, pw = W - L - R2, ph = H - T - B, n2 = labels.length, line = spec.type === 'line';
    var Y = function (v) { return T + ph * (top - v) / span; }, X = function (i) { return line ? L + (n2 > 1 ? pw * i / (n2 - 1) : pw / 2) : L + pw * (i + .5) / n2; };
    for (var gi = 0; gi <= 4; gi++) { var gv = bottom + span * gi / 4, yy = Y(gv); svg.appendChild(el('line', { x1: L, x2: W - R2, y1: yy, y2: yy, 'class': 'gl' })); svg.appendChild(el('text', { x: L - 7, y: yy + 4, 'text-anchor': 'end', 'font-size': 10.5, fill: '#64748b' }, short(gv))); }
    if (bottom < 0) svg.appendChild(el('line', { x1: L, x2: W - R2, y1: Y(0), y2: Y(0), 'class': 'zl' }));
    var step = Math.ceil(n2 / 12);
    labels.forEach(function (l, i) { if (i % step) return; svg.appendChild(el('text', { x: X(i), y: H - B + 17, 'text-anchor': 'middle', 'font-size': 10.5, fill: '#64748b' }, clip(l, 12))); });
    var hits = el('g', {}), cols = [];

    if (line) {
      if (spec.band && spec.band.lo && spec.band.hi) {
        var bc = spec.band.color || COLORS[0], hi = spec.band.hi.map(function (v, i) { return [X(i), Y(num(v))]; }), lo = spec.band.lo.map(function (v, i) { return [X(i), Y(num(v))]; }).reverse();
        if (hi.length > 1) svg.appendChild(el('path', { d: curve(hi) + 'L' + lo[0][0] + ' ' + lo[0][1] + curve(lo).replace(/^M[-\d.e]+ [-\d.e]+/, '') + 'Z', fill: bc, 'fill-opacity': 0.12, stroke: 'none', 'class': 'fa' }));
      }
      sets.forEach(function (s) {
        var c = s.color || COLORS[s._i % COLORS.length], pts = s.values.map(function (v, i) { return [X(i), Y(num(v))]; }), d = pts.length > 1 ? (s.stepped ? straight(pts) : curve(pts)) : '';
        if ((sets.length === 1 || s.area) && pts.length > 1) { gradient(defs, id + 'a' + s._i, c, 0.28, 0, false); svg.appendChild(el('path', { d: d + 'L' + pts[pts.length - 1][0] + ' ' + Y(Math.max(0, bottom)) + 'L' + pts[0][0] + ' ' + Y(Math.max(0, bottom)) + 'Z', fill: 'url(#' + id + 'a' + s._i + ')', 'class': 'fa' })); }
        if (d) svg.appendChild(el('path', { d: d, fill: 'none', stroke: c, 'stroke-width': 2.6, 'stroke-linejoin': 'round', 'stroke-linecap': 'round', 'stroke-dasharray': s.dash ? '7 5' : null, pathLength: s.dash ? null : 1, 'class': s.dash ? 'fa' : 'ln' }));
        if (pts.length <= 40) pts.forEach(function (p) { svg.appendChild(el('circle', { cx: p[0], cy: p[1], r: 3.2, fill: '#fff', stroke: c, 'stroke-width': 2, 'class': 'fa' })); });
        s._pts = pts; s._c = c;
      });
      var guide = el('line', { y1: T, y2: T + ph, 'class': 'guide', opacity: 0 }); svg.appendChild(guide);
      sets.forEach(function (s) { s._hc = el('circle', { r: 5.5, fill: s._c, stroke: '#fff', 'stroke-width': 2, opacity: 0, 'pointer-events': 'none' }); svg.appendChild(s._hc); });
      var colW = n2 > 1 ? pw / (n2 - 1) : pw;
      labels.forEach(function (l, i) {
        var hit = el('rect', { x: X(i) - colW / 2, y: T, width: colW, height: ph, fill: 'transparent' });
        hit.addEventListener('pointerenter', function (ev) { guide.setAttribute('x1', X(i)); guide.setAttribute('x2', X(i)); guide.setAttribute('opacity', 1); sets.forEach(function (s) { if (s._pts[i]) { s._hc.setAttribute('cx', s._pts[i][0]); s._hc.setAttribute('cy', s._pts[i][1]); s._hc.setAttribute('opacity', 1); } });
          var rows = sets.map(function (s) { return [s.name, f(num(s.values[i])), s._c]; }); if (spec.band && spec.band.lo && spec.band.hi) rows.push([spec.band.name || 'Likely range', f(num(spec.band.lo[i])) + ' to ' + f(num(spec.band.hi[i])), null]); showTip(l, rows, ev); });
        hit.addEventListener('pointermove', moveTip);
        hit.addEventListener('pointerleave', function () { guide.setAttribute('opacity', 0); sets.forEach(function (s) { s._hc.setAttribute('opacity', 0); }); hideTip(); }); hits.appendChild(hit);
      });
    } else {
      var k2 = sets.length, gw = pw / n2, bw = Math.min(40, gw * .7 / k2), zeroY = Y(0), showVal = k2 === 1 && n2 <= 10;
      sets.forEach(function (s) { var c = s.color || COLORS[s._i % COLORS.length]; gradient(defs, id + 'b' + s._i, c, 1, 0.72, false); if (spec.signColors && sets.length === 1) { gradient(defs, id + 'p', spec.signColors[0], 1, 0.72, false); gradient(defs, id + 'q', spec.signColors[1], 0.72, 1, false); } });
      labels.forEach(function (l, i) {
        var group = [];
        sets.forEach(function (s, si) {
          var v = num(s.values[i]), yv = Y(v), x = L + gw * i + (gw - bw * k2) / 2 + bw * si, neg = v < 0, fill = 'url(#' + id + 'b' + s._i + ')';
          if (spec.signColors && sets.length === 1) fill = 'url(#' + id + (neg ? 'q' : 'p') + ')';
          var rect = el('rect', { x: x, y: Math.min(yv, zeroY), width: Math.max(bw - 2, 1), height: Math.max(Math.abs(zeroY - yv), v === 0 ? 0 : 1), rx: 4, fill: fill, 'class': 'bar' + (neg ? ' neg' : '') });
          rect.style.setProperty('--i', i); svg.appendChild(rect); group.push(rect);
          if (showVal && v !== 0) svg.appendChild(el('text', { x: x + (bw - 2) / 2, y: neg ? yv + 13 : yv - 5, 'text-anchor': 'middle', 'font-size': 10.5, 'font-weight': 600, fill: '#475569', 'class': 'fa' }, short(v)));
        });
        var hit = el('rect', { x: L + gw * i, y: T, width: gw, height: ph, fill: 'transparent' });
        hit.addEventListener('pointerenter', function (ev) { group.forEach(function (g2) { g2.classList.add('on'); }); showTip(l, sets.map(function (s) { return [s.name, f(num(s.values[i])), s.color || COLORS[s._i % COLORS.length]]; }), ev); });
        hit.addEventListener('pointermove', moveTip); hit.addEventListener('pointerleave', function () { group.forEach(function (g2) { g2.classList.remove('on'); }); hideTip(); }); hits.appendChild(hit);
      });
    }
    svg.appendChild(hits); box.appendChild(svg); legend(box, spec, all, hidden, function () { draw(box, true); box.classList.add('go', 'nomo'); }); start(box, keep);
  }

  /* start the entrance animation once the chart is on screen */
  var io = ('IntersectionObserver' in window) ? new IntersectionObserver(function (es) { es.forEach(function (x) { if (x.isIntersecting) { x.target.classList.add('go'); io.unobserve(x.target); } }); }, { threshold: 0.15 }) : null;
  function start(box, keep) { if (still || keep) { box.classList.add('go', 'nomo'); return; } if (io) io.observe(box); else box.classList.add('go'); }
  function all() { document.querySelectorAll('.bo-chart[data-spec]').forEach(function (b) { draw(b, false); }); }
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', all); else all();
  window.BoCharts = { draw: draw, all: all, palette: COLORS };
})();
