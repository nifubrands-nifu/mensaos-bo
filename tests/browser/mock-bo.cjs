'use strict';
// A stand-in for the Back Office phone API, just enough to drive the stock app in a real browser. Shares no code with the app.
const http = require('http'), fs = require('fs'), path = require('path');
const PUBLIC = path.join(__dirname, '..', '..', 'public');
const mime = { '.html': 'text/html', '.js': 'text/javascript', '.css': 'text/css', '.png': 'image/png', '.webmanifest': 'application/manifest+json' };

function start(port = 0) {
  const st = { count: null, saves: [], submitted: null, seen: [] };
  const lines = () => [
    { id: 1, code: 'FL-01', name: 'Flour 25kg', unit: 'bag', barcodes: ['6001'], counted: null },
    { id: 2, code: 'OL-02', name: 'Olive oil 5L', unit: 'tin', barcodes: ['6002'], counted: null },
    { id: 3, code: 'SU-03', name: 'Sugar 2kg', unit: 'pack', barcodes: ['6003'], counted: null },
  ];
  const view = () => {
    const done = st.count.status !== 'open';
    return { id: 9, number: 'SC-0009', site_id: 1, status: st.count.status, notes: null, blind: !done, lines: st.count.lines.map((l) => ({ ...l, expected: done ? l.exp : undefined, variance: done && l.counted !== null ? +(l.counted - l.exp) : undefined })) };
  };
  const json = (res, code, o) => { res.writeHead(code, { 'content-type': 'application/json' }); res.end(JSON.stringify(o)); };
  const srv = http.createServer((req, res) => {
    const u = new URL(req.url, 'http://x'); let body = '';
    req.on('data', (c) => (body += c)); req.on('end', () => {
      const b = body ? JSON.parse(body) : {}, p = u.pathname;
      if (!p.startsWith('/api')) {
        const f = p === '/app/stock/' ? '/app/stock/index.html' : p, file = path.join(PUBLIC, f);
        if (!file.startsWith(PUBLIC) || !fs.existsSync(file) || fs.statSync(file).isDirectory()) { res.writeHead(404); return res.end(); }
        res.writeHead(200, { 'content-type': mime[path.extname(file)] || 'application/octet-stream' }); return res.end(fs.readFileSync(file));
      }
      st.seen.push(req.method + ' ' + p);
      if (p === '/api/v1/app/auth/login') return b.password === 'correct-horse-battery' && b.app === 'stock' ? json(res, 200, { ok: true, token: 'ut_test', user: { id: 1, name: 'Mary' } }) : json(res, 401, { ok: false, error: 'Wrong email or password.' });
      if (req.headers.authorization !== 'Bearer ut_test') return json(res, 401, { ok: false, code: 'TOKEN_INVALID', error: 'Please sign in again.' });
      if (p === '/api/v1/app/auth/logout') return json(res, 200, { ok: true });
      if (p === '/api/v1/app/stock/sites') return json(res, 200, { ok: true, sites: [{ id: 1, code: 'MAIN', name: 'Main kitchen', storages: [{ id: 5, name: 'Dry store' }] }] });
      if (p === '/api/v1/app/stock/counts' && req.method === 'GET') return json(res, 200, { ok: true, counts: st.count ? [{ id: 9, number: 'SC-0009', site: 'Main kitchen', status: st.count.status, counted: st.count.lines.filter((l) => l.counted !== null).length, total: 3 }] : [] });
      if (p === '/api/v1/app/stock/counts' && req.method === 'POST') { st.count = { status: 'open', lines: lines().map((l) => ({ ...l, exp: 10 })), started: b }; return json(res, 200, { ok: true, count: view() }); }
      if (p === '/api/v1/app/stock/counts/9' && req.method === 'GET') return json(res, 200, { ok: true, count: view() });
      if (p === '/api/v1/app/stock/counts/9/lines' && req.method === 'PUT') {
        if (st.count.status !== 'open') return json(res, 409, { ok: false, error: 'This count can no longer be changed.' });
        st.saves.push(b.counts); for (const [id, q] of Object.entries(b.counts)) { const l = st.count.lines.find((x) => x.id === +id); l.counted = q === '' ? null : +q; }
        return json(res, 200, { ok: true, counted: st.count.lines.filter((l) => l.counted !== null).length });
      }
      if (p === '/api/v1/app/stock/counts/9/submit') { for (const [id, q] of Object.entries(b.counts || {})) st.count.lines.find((x) => x.id === +id).counted = +q; st.count.status = 'submitted'; st.submitted = b.counts; return json(res, 200, { ok: true, count: view() }); }
      json(res, 404, { ok: false, error: 'no ' + p });
    });
  });
  return new Promise((resolve) => srv.listen(port, '127.0.0.1', () => resolve({ port: srv.address().port, st, close: () => new Promise((r) => srv.close(r)) })));
}
module.exports = { start };
