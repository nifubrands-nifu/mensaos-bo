'use strict';
// A stand-in for the Back Office owner API, just enough to drive the owner app in a real browser. Shares no code with the app.
const http = require('http'), fs = require('fs'), path = require('path');
const PUBLIC = path.join(__dirname, '..', '..', 'public');
const mime = { '.html': 'text/html', '.js': 'text/javascript', '.css': 'text/css', '.png': 'image/png', '.webmanifest': 'application/manifest+json' };

function start(port = 0) {
  const st = { decided: [], pending: [{ type: 'count', id: 4, number: 'CNT-00004', site: 'Main kitchen', by: 'Joy', at: new Date().toISOString(), summary: '3 counted, 2 differences', can_decide: true },
    { type: 'leave', id: 2, number: 'LV-00002', site: null, by: 'Amina', at: new Date().toISOString(), summary: 'Amina · Annual leave · 3 day(s) from 2027-11-02', can_decide: true },
    { type: 'po', id: 7, number: 'PO-0007', site: 'Main kitchen', by: 'Joy', at: new Date().toISOString(), summary: 'Fresh Foods · 2 lines · 30.00', can_decide: false }],
  notes: [{ id: 1, kind: 'count.submitted', title: 'Stock count to approve', body: 'CNT-00004 was submitted.', data: { type: 'count', id: 4 }, read: false, at: '2027-10-28 09:00:00' }], subs: [] };
  const json = (res, code, o) => { res.writeHead(code, { 'content-type': 'application/json' }); res.end(JSON.stringify(o)); };
  const srv = http.createServer((req, res) => {
    const u = new URL(req.url, 'http://x'); let body = '';
    req.on('data', (c) => (body += c)); req.on('end', () => {
      const b = body ? JSON.parse(body) : {}, p = u.pathname;
      if (!p.startsWith('/api')) {
        const f = p === '/app/owner/' ? '/app/owner/index.html' : p, file = path.join(PUBLIC, f);
        if (!file.startsWith(PUBLIC) || !fs.existsSync(file) || fs.statSync(file).isDirectory()) { res.writeHead(404); return res.end(); }
        res.writeHead(200, { 'content-type': mime[path.extname(file)] || 'application/octet-stream' }); return res.end(fs.readFileSync(file));
      }
      if (p === '/api/v1/app/auth/login') return b.password === 'correct-horse-battery' && b.app === 'owner' ? json(res, 200, { ok: true, token: 'ut_owner', user: { id: 1, name: 'Boss' } }) : json(res, 401, { ok: false, error: 'Wrong email or password.' });
      if (req.headers.authorization !== 'Bearer ut_owner') return json(res, 401, { ok: false, code: 'TOKEN_INVALID', error: 'Please sign in again.' });
      if (p === '/api/v1/app/auth/logout') return json(res, 200, { ok: true });
      if (p === '/api/v1/app/owner/summary') return json(res, 200, { ok: true, currency: 'KES', today: '2027-10-28', unread: st.notes.filter((n) => !n.read).length, approvals: st.pending.length, week_other_currency_sales: 0,
        sites: [{ id: 1, name: 'Main kitchen', currency: 'KES', total_cents: 1160000, count: 42, online: true, last_seen_at: new Date().toISOString() }, { id: 2, name: 'Airport', currency: 'KES', total_cents: 500000, count: 9, online: false, last_seen_at: new Date(Date.now() - 3 * 3600e3).toISOString() }],
        week: [1, 2, 3, 4, 5, 6, 7].map((i) => ({ date: '2027-10-' + String(21 + i).padStart(2, '0'), total_cents: i * 100000, count: i })), stock: { low: 2, open_counts: 1, low_list: [{ name: 'Flour', unit: 'kg', on_hand: 3 }] } });
      if (p === '/api/v1/app/owner/approvals') return json(res, 200, { ok: true, items: st.pending });
      let m = p.match(/^\/api\/v1\/app\/owner\/approvals\/(count|po|leave|exp)\/(\d+)$/);
      if (m && m[1] === 'leave') return json(res, 200, { ok: true, type: 'leave', id: 2, number: 'LV-00002', status: 'requested', site: null, employee: 'Amina', leave_type: 'Annual leave', starts_on: '2027-11-02', ends_on: '2027-11-04', days: 3, half_day: false, note: 'Family wedding', balance: 12 });
      if (m) return json(res, 200, m[1] === 'count' ? { ok: true, type: 'count', id: 4, number: 'CNT-00004', status: 'submitted', site: 'Main kitchen', lines: [{ name: 'Flour', unit: 'kg', counted: 8, expected: 10, variance: -2 }, { name: 'Milk', unit: 'l', counted: 4, expected: 4, variance: 0 }] }
        : { ok: true, type: 'po', id: 7, number: 'PO-0007', status: 'submitted', site: 'Main kitchen', supplier: 'Fresh Foods', total_cents: 3000, lines: [{ name: 'Flour', unit: 'kg', qty: 20, unit_cost_cents: 150 }] });
      m = p.match(/^\/api\/v1\/app\/owner\/approvals\/(count|po|leave|exp)\/(\d+)\/(approve|reject)$/);
      if (m) { if (m[3] === 'reject' && !b.reason) return json(res, 422, { ok: false, error: 'Give a reason.' }); st.decided.push({ type: m[1], id: +m[2], action: m[3], reason: b.reason }); st.pending = st.pending.filter((x) => !(x.type === m[1] && x.id === +m[2])); return json(res, 200, { ok: true, status: m[3] === 'approve' ? 'approved' : 'open' }); }
      if (p === '/api/v1/app/owner/notifications') return json(res, 200, { ok: true, unread: st.notes.filter((n) => !n.read).length, notifications: st.notes });
      if (p === '/api/v1/app/owner/notifications/read') { st.notes.forEach((n) => (n.read = true)); return json(res, 200, { ok: true }); }
      if (p === '/api/v1/app/owner/push/key') return json(res, 200, { ok: true, public_key: 'BEl62iUYgUivxIkv69yViEuiBIa-Ib9-SkvMeAtA3LFgDzkrxZJjSgSnfckjBJuBkr3qBUYIHBQFLXYp5Nksh8U' });
      json(res, 404, { ok: false, error: 'no ' + p });
    });
  });
  return new Promise((resolve) => srv.listen(port, '127.0.0.1', () => resolve({ port: srv.address().port, st, close: () => new Promise((r) => srv.close(r)) })));
}
module.exports = { start };
