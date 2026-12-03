{{-- Till status lights: green = reporting in, red = silent for 90 seconds or more. Click a till for the details. Refreshes by itself. --}}
<style>
.lights{display:flex;flex-wrap:wrap;gap:8px;margin:0 0 14px}
.lt{border:1px solid var(--line,#d8dee8);border-radius:10px;padding:6px 10px;background:var(--card,#fff);cursor:pointer;font:inherit;text-align:left;display:flex;gap:8px;align-items:center}
.lt .dot{width:12px;height:12px;border-radius:50%;flex:none}.lt .dot.green{background:#16a34a;box-shadow:0 0 0 3px #16a34a33}.lt .dot.red{background:#dc2626;box-shadow:0 0 0 3px #dc262633}
.lt small{display:block;color:var(--muted,#64748b)}
.ltd{border:1px solid var(--line,#d8dee8);border-radius:10px;padding:10px 14px;margin:0 0 14px;background:var(--card,#fff)}
.ltd dl{display:grid;grid-template-columns:max-content 1fr;gap:3px 14px;margin:6px 0 0}.ltd dt{color:var(--muted,#64748b)}.ltd dd{margin:0}
</style>
<div id="lights" class="lights" aria-live="polite"><span class="muted">Checking tills…</span></div>
<div id="lightInfo" class="ltd" hidden></div>
<script>
(function () {
  const box = document.getElementById('lights'), info = document.getElementById('lightInfo');
  let tills = [], open = null;
  const esc = s => String(s == null ? '' : s).replace(/[&<>"]/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]));
  function draw() {
    if (!tills.length) { box.innerHTML = '<span class="muted">No till has connected yet.</span>'; info.hidden = true; return; }
    box.innerHTML = tills.map((t, i) => '<button type="button" class="lt" data-i="' + i + '"><span class="dot ' + t.light + '"></span><span><b>' + esc(t.code) + '</b> <span class="muted">' + esc(t.site) + '</span><small>' + (t.online ? 'Online' : 'Offline') + '</small></span></button>').join('');
    const t = tills.find(x => x.site + '|' + x.code === open);
    if (!t) { info.hidden = true; return; }
    info.hidden = false;
    info.innerHTML = '<b><span class="dot ' + t.light + '" style="display:inline-block;width:10px;height:10px;border-radius:50%;background:' + (t.online ? '#16a34a' : '#dc2626') + '"></span> ' + esc(t.code) + ' · ' + esc(t.site) + '</b><br>' + esc(t.headline) + '<dl>' + Object.entries(t.details).map(([k, v]) => '<dt>' + esc(k) + '</dt><dd>' + esc(v) + '</dd>').join('') + '</dl>';
  }
  box.addEventListener('click', e => { const b = e.target.closest('.lt'); if (!b) return; const t = tills[+b.dataset.i]; const k = t.site + '|' + t.code; open = open === k ? null : k; draw(); });
  async function load() { try { const d = await (await fetch(@json(route('tools.status')), { headers: { Accept: 'application/json' } })).json(); if (d.ok) { tills = d.tills; draw(); } } catch (e) { /* keep the last picture */ } }
  load(); setInterval(load, 10000);
})();
</script>
