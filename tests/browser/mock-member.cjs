'use strict';
// A stand-in for the Back Office member API, just enough to drive the loyalty app in a real browser. Shares no code with the app.
const http = require('http'), fs = require('fs'), path = require('path');
const PUBLIC = path.join(__dirname, '..', '..', 'public');
const mime = { '.html': 'text/html', '.js': 'text/javascript', '.css': 'text/css', '.png': 'image/png', '.webmanifest': 'application/manifest+json' };

function start(port = 0) {
  const st = { codes: [], marketing: false, requests: [], name: 'Amina Otieno', hist: [] };
  for (let i = 1; i <= 35; i++) st.hist.push({ id: i, label: i % 2 ? 'Purchase' : 'Points used', points: i % 2 ? 12 : -5, place: 'Main kitchen', at: '2027-10-0' + (1 + (i % 9)) + 'T10:00:00+00:00', expires_on: null });
  const json = (res, code, o) => { res.writeHead(code, { 'content-type': 'application/json' }); res.end(JSON.stringify(o)); };
  const me = () => ({ business: 'Cafe Test', name: st.name, number: 'CUS-000042', card: 'CUS-000042', status: 'active', member_since: '2027-01-05', points: 120, point_value_cents: 50, worth_cents: 6000, currency: 'KES', min_redeem_points: 5,
    tier: 'Silver', earned_12m: 120, next_tier: { name: 'Gold', points_needed: 380 }, marketing_email: st.marketing, open_requests: st.requests });
  const srv = http.createServer((req, res) => {
    const u = new URL(req.url, 'http://x'); let body = '';
    req.on('data', (c) => (body += c)); req.on('end', () => {
      const b = body ? JSON.parse(body) : {}, p = u.pathname;
      if (!p.startsWith('/api')) {
        const f = p === '/app/member/' ? '/app/member/index.html' : p, file = path.join(PUBLIC, f);
        if (!file.startsWith(PUBLIC) || !fs.existsSync(file) || fs.statSync(file).isDirectory()) { res.writeHead(404); return res.end(); }
        res.writeHead(200, { 'content-type': mime[path.extname(file)] || 'application/octet-stream' }); return res.end(fs.readFileSync(file));
      }
      const A = '/api/v1/app/member';
      if (p === A + '/auth/code') { st.codes.push(b); return json(res, 200, { ok: true }); }
      if (p === A + '/auth/verify') { if (b.code !== '123456') return json(res, 422, { ok: false, code: 'CODE_INVALID', error: 'That code is wrong or has expired. Ask for a new one.' }); st.verified = b; return json(res, 200, { ok: true, token: 'mt_ok', created: b.email === 'new@example.com' }); }
      if (req.headers.authorization !== 'Bearer mt_ok') return json(res, 401, { ok: false, code: 'TOKEN_INVALID', error: 'Please sign in again.' });
      if (p === A + '/auth/logout') { st.loggedOut = true; return json(res, 200, { ok: true }); }
      if (p === A + '/me' && req.method === 'GET') return json(res, 200, { ok: true, me: me() });
      if (p === A + '/me' && req.method === 'PATCH') { if (b.name !== undefined) st.name = b.name; if (b.marketing_email !== undefined) st.marketing = b.marketing_email; return json(res, 200, { ok: true, me: me() }); }
      if (p === A + '/history') { const before = +u.searchParams.get('before') || 99; const rows = st.hist.filter((h) => h.id < before).sort((a, c) => c.id - a.id); const items = rows.slice(0, 30); return json(res, 200, { ok: true, items, next: rows.length > 30 ? items[items.length - 1].id : null }); }
      if (p === A + '/vouchers') return json(res, 200, { ok: true, vouchers: [{ code: 'WELCOME50', kind: 'amount', value_cents: 5000, percent: null, min_spend_cents: 20000, valid_to: '2027-12-31', campaign: 'Welcome' }, { code: 'TENOFF', kind: 'percent', value_cents: null, percent: 10, min_spend_cents: 0, valid_to: null, campaign: null }] });
      if (p === A + '/requests') { st.requests.push(b.kind === 'erasure' ? 'erasure' : 'export'); return json(res, 200, { ok: true, request: { kind: b.kind, status: 'open' } }); }
      json(res, 404, { ok: false, error: 'no ' + p });
    });
  });
  return new Promise((resolve) => srv.listen(port, '127.0.0.1', () => resolve({ port: srv.address().port, st, close: () => new Promise((r) => srv.close(r)) })));
}
module.exports = { start };
