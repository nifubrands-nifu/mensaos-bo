'use strict';
// Collapsible tree tables: open/close, expand/collapse all, search keeps ancestors.
const { chromium } = require('playwright');
const http = require('http'), fs = require('fs'), path = require('path'), assert = require('assert');
const ROOT = path.join(__dirname, '..', '..');
const row = (n, p, cls, txt, caret) => `<tr class="${cls}" data-n="${n}" data-p="${p || ''}"><td>${caret ? '<button type="button" class="tcaret">▾</button>' : ''}${txt}</td></tr>`;
const html = `<html><head><link rel="stylesheet" href="/css/bo-tree.css"></head><body><main>
<div class="treebar"><input type="search" data-tree-search><button data-tree-expand>E</button><button data-tree-collapse>C</button></div>
<table class="tree nodt"><tbody>${row('g1', '', 'tr-group', 'Food', 1)}${row('g2', 'g1', 'tr-group', 'Meat', 1)}${row('g2-0', 'g2', 'tr-leaf', 'steak')}${row('g1-0', 'g1', 'tr-leaf', 'bread')}${row('g4', '', 'tr-group', 'Drinks', 1)}${row('g4-0', 'g4', 'tr-leaf', 'cola')}</tbody></table></main><script src="/js/bo-tree.js"></script></body></html>`;
const srv = http.createServer((q, r) => {
  if (q.url === '/') { r.writeHead(200, { 'content-type': 'text/html' }); return r.end(html); }
  const f = path.join(ROOT, 'public', q.url);
  if (fs.existsSync(f)) { r.writeHead(200, { 'content-type': f.endsWith('.js') ? 'text/javascript' : 'text/css' }); return r.end(fs.readFileSync(f)); }
  r.writeHead(404); r.end();
}).listen(0, async () => {
  const b = await chromium.launch(); const page = await b.newPage();
  const vis = (n) => page.evaluate((k) => !document.querySelector(`[data-n="${k}"]`).classList.contains('t-hide'), n);
  try {
    await page.goto('http://localhost:' + srv.address().port + '/');
    assert.ok(await vis('g2-0'));
    await page.click('[data-n="g2"] .tcaret');                      // close Meat: steak hides, bread stays
    assert.ok(!(await vis('g2-0'))); assert.ok(await vis('g1-0'));
    await page.click('[data-n="g1"] .tcaret');                      // close Food: everything beneath hides
    assert.ok(!(await vis('g2'))); assert.ok(!(await vis('g1-0'))); assert.ok(await vis('g4-0'));
    await page.click('[data-tree-expand]');
    assert.ok(await vis('g2-0'));
    await page.click('[data-tree-collapse]');
    assert.ok(!(await vis('g4-0'))); assert.ok(await vis('g1')); assert.ok(!(await vis('g2')));
    await page.fill('[data-tree-search]', 'steak');                 // match opens its ancestors, hides the rest
    assert.ok(await vis('g2-0')); assert.ok(await vis('g1')); assert.ok(!(await vis('g4'))); assert.ok(!(await vis('g1-0')));
    await page.fill('[data-tree-search]', '');
    assert.ok(await vis('g4'));
    console.log('tree tables: all checks passed');
  } catch (e) { console.error(e); process.exitCode = 1; } finally { await b.close(); srv.close(); }
});
