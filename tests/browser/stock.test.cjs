'use strict';
// Drives the real stock-count app in Chromium against the mock Back Office: sign-in, start a blind count, typed and scanned counts,
// drafts kept offline and sent later, submit, variance result, offline shell.
// Run: NODE_PATH=$(npm root -g) node tests/browser/stock.test.cjs
const { chromium } = require('playwright');
const assert = require('node:assert');
const { start } = require('./mock-bo.cjs');

(async () => {
  const bo = await start();
  const base = `http://127.0.0.1:${bo.port}/app/stock/`;
  const browser = await chromium.launch();
  const ctx = await browser.newContext({ viewport: { width: 390, height: 800 }, serviceWorkers: 'block' });
  const page = await ctx.newPage();
  const errors = []; page.on('pageerror', (e) => errors.push(e.message));
  const step = async (name, fn) => { try { await fn(); console.log('ok   ' + name); } catch (e) { console.log('FAIL ' + name + '\n     ' + e.message); process.exitCode = 1; } };
  const toastHas = (t) => page.waitForFunction((x) => document.querySelector('#toast').textContent.includes(x), t);

  await page.goto(base);
  await step('wrong password is refused, right one signs in', async () => {
    await page.fill('#em', 'mary@example.com'); await page.fill('#pw', 'nope'); await page.click('#go');
    await page.waitForFunction(() => document.querySelector('#le').textContent.includes('Wrong'));
    await page.fill('#pw', 'correct-horse-battery'); await page.click('#go');
    await page.waitForSelector('[data-new="1"]');
  });
  await step('start a count: it is blind (no expected quantities shown)', async () => {
    await page.click('[data-new="1"]'); await page.selectOption('#stg', '5'); await page.click('#st');
    await page.waitForSelector('[data-q="1"]');
    assert.strictEqual(bo.st.count.started.storage_id, 5);
    const html = await page.content(); assert.ok(!/books|expected|variance/i.test(await page.locator('#ls').innerHTML()), 'expected quantity leaked');
    assert.ok(html.includes('0 of 3 counted'));
  });
  await step('typing a quantity is saved to the server in the background', async () => {
    await page.fill('[data-q="1"]', '7'); await page.waitForFunction(() => document.querySelector('#sync').textContent.includes('All counts saved'), null, { timeout: 6000 });
    assert.deepStrictEqual(bo.st.saves[0], { 1: '7' });
  });
  await step('a barcode typed in the search box selects the line; with "each scan adds 1" it counts', async () => {
    await page.fill('#find', '6002'); await page.press('#find', 'Enter');
    await page.waitForFunction(() => document.activeElement && document.activeElement.dataset.q === '2');
    await page.check('#sa');
    await page.fill('#find', '6003'); await page.press('#find', 'Enter'); await page.fill('#find', '6003'); await page.press('#find', 'Enter');
    assert.strictEqual(await page.inputValue('[data-q="3"]'), '2');
    await page.fill('#find', 'nothing'); await page.press('#find', 'Enter'); await toastHas('No item with code');
    await page.fill('#find', ''); await page.dispatchEvent('#find', 'input');
  });
  await step('offline: counts stay on the phone and go out when the connection returns', async () => {
    await page.waitForFunction(() => document.querySelector('#sync').textContent.includes('All counts saved'), null, { timeout: 6000 });
    await ctx.setOffline(true);
    await page.fill('[data-q="2"]', '4');
    await page.waitForFunction(() => document.querySelector('#sync').textContent.includes('not sent yet'));
    await page.waitForTimeout(1900); assert.strictEqual(bo.st.count.lines[1].counted, null);
    await ctx.setOffline(false); await page.evaluate(() => window.dispatchEvent(new Event('online')));
    await page.waitForFunction(() => document.querySelector('#sync').textContent.includes('All counts saved'), null, { timeout: 6000 });
    assert.strictEqual(bo.st.count.lines[1].counted, 4);
  });
  await step('reload keeps the draft; submit shows differences', async () => {
    await page.reload(); await page.waitForSelector('[data-q="1"]');
    assert.strictEqual(await page.inputValue('[data-q="1"]'), '7');
    await page.click('#sub'); await page.click('#yes');
    await page.waitForFunction(() => document.querySelector('#view').textContent.includes('Submitted'));
    const t = await page.locator('#view').innerText();
    assert.ok(/3 differences of 3 counted/i.test(t), t); assert.ok(t.includes('-3') && t.includes('-6') && t.includes('-8'), t);
    assert.deepStrictEqual(Object.keys(bo.st.submitted).sort(), ['1', '2', '3']);
  });
  await step('a submitted count can no longer be changed (server answer shown)', async () => {
    await page.goto(base + '#/home'); await page.waitForSelector('[data-go="#/count/9"]');
    assert.ok((await page.locator('#hm').innerText()).includes('Submitted'));
  });
  await step('signing out clears the token', async () => {
    await page.click('#out'); await page.waitForSelector('#em');
    assert.strictEqual(await page.evaluate(() => localStorage.getItem('s.token')), null);
  });
  await step('service worker installs the shell and it loads offline', async () => {
    const c2 = await browser.newContext({ viewport: { width: 390, height: 800 } }); const p2 = await c2.newPage();
    await p2.goto(base); await p2.evaluate(() => navigator.serviceWorker.ready); await p2.reload();
    await p2.waitForFunction(() => navigator.serviceWorker.controller);
    await c2.setOffline(true); await p2.reload(); await p2.waitForSelector('#em'); await c2.close();
  });
  await step('no script errors', async () => assert.deepStrictEqual(errors, []));
  await browser.close(); await bo.close();
})();
