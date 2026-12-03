'use strict';
// Drives the real owner app in Chromium against a mock Back Office: sign-in, today's figures, approvals, approve / send back, alerts, offline shell.
// Run: NODE_PATH=$(npm root -g) node tests/browser/owner.test.cjs
const { chromium } = require('playwright');
const assert = require('node:assert');
const { start } = require('./mock-owner.cjs');

(async () => {
  const bo = await start();
  const base = `http://127.0.0.1:${bo.port}/app/owner/`;
  const browser = await chromium.launch();
  const ctx = await browser.newContext({ viewport: { width: 390, height: 800 }, serviceWorkers: 'block' });
  const page = await ctx.newPage();
  const errors = []; page.on('pageerror', (e) => errors.push(e.message));
  const step = async (name, fn) => { try { await fn(); console.log('ok   ' + name); } catch (e) { console.log('FAIL ' + name + '\n     ' + e.message); process.exitCode = 1; } };
  const view = () => page.locator('#view').innerText();

  await page.goto(base);
  await step('wrong password is refused, right one signs in', async () => {
    await page.fill('#em', 'boss@example.com'); await page.fill('#pw', 'nope'); await page.click('#go');
    await page.waitForFunction(() => document.querySelector('#le').textContent.includes('Wrong'));
    await page.fill('#pw', 'correct-horse-battery'); await page.click('#go'); await page.waitForSelector('#tot');
  });
  await step("today's total adds the sites, the week and the offline site show", async () => {
    assert.ok((await page.locator('#tot').innerText()).includes('16,600.00 KES'), await page.locator('#tot').innerText());
    const t = await view(); assert.ok(/Airport/.test(t) && /not heard from 3 h ago/.test(t) && /Main kitchen/.test(t) && /2 items at or below reorder level/.test(t), t);
    assert.strictEqual(await page.locator('.bcol').count(), 7); assert.ok(/3 waiting for you/i.test(await page.locator('#appr').innerText()));
    assert.strictEqual(await page.locator('#bar .badge').innerText(), '1');
  });
  await step('approvals inbox lists both and says who cannot decide', async () => {
    await page.click('#appr'); await page.waitForSelector('[data-go="#/item/count/4"]');
    const t = await view(); assert.ok(/CNT-00004/.test(t) && /PO-0007/.test(t) && /needs someone else to approve/.test(t), t);
  });
  await step('a purchase order I started cannot be approved by me', async () => {
    await page.click('[data-go="#/item/po/7"]'); await page.waitForSelector('#it .row');
    assert.strictEqual(await page.locator('#ap').count(), 0); assert.ok(/someone else has to approve/.test(await view()));
    await page.goBack(); await page.waitForSelector('[data-go="#/item/count/4"]');
  });
  await step('a count shows variances; sending back needs a reason', async () => {
    await page.click('[data-go="#/item/count/4"]'); await page.waitForSelector('#rj');
    const t = await view(); assert.ok(/1 differences/i.test(t) && /counted 8/.test(t) && /-2/.test(t), t);
    await page.click('#rj'); await page.click('#sheet #y'); assert.ok((await page.locator('#re').innerText()).includes('reason'));
    assert.strictEqual(bo.st.decided.length, 0);
    await page.click('#sheet #n');
  });
  await step('approve asks first, then approves and returns to the inbox', async () => {
    await page.click('#ap'); await page.click('#sheet #y');
    await page.waitForSelector('[data-go="#/item/po/7"]');
    assert.deepStrictEqual(bo.st.decided, [{ type: 'count', id: 4, action: 'approve', reason: undefined }]);
    assert.ok(!/CNT-00004/.test(await view()));
  });
  await step('a leave request shows dates, note and balance, and can be approved', async () => {
    await page.click('[data-go="#/item/leave/2"]'); await page.waitForSelector('#ap');
    const t = await view(); assert.ok(/Annual leave: 3 days/i.test(t) && /2027-11-02 to 2027-11-04/.test(t) && /Family wedding/.test(t) && /Balance now: 12/.test(t), t);
    await page.click('#ap'); assert.ok(/taken from the balance/.test(await page.locator('#sheet').innerText())); await page.click('#sheet #y');
    await page.waitForSelector('[data-go="#/item/po/7"]');
    assert.deepStrictEqual(bo.st.decided[1], { type: 'leave', id: 2, action: 'approve', reason: undefined });
  });
  await step('alerts list opens the item and marks all read', async () => {
    await page.click('[data-go="#/alerts"]'); await page.waitForSelector('#nl .row');
    assert.ok(/Stock count to approve/.test(await view()));
    await page.waitForFunction(() => !document.querySelector('#bar .badge'));
    assert.ok(bo.st.notes.every((n) => n.read));
  });
  await step('offline: home shows the last figures with a warning', async () => {
    await page.evaluate(() => { location.hash = '#/home'; }); await page.waitForSelector('#tot'); await ctx.setOffline(true);
    await page.evaluate(() => { location.hash = '#/approvals'; }); await page.waitForSelector('#al');
    await page.evaluate(() => { location.hash = '#/home'; }); await page.waitForSelector('#tot'); assert.ok(/showing the last figures/.test(await view())); await ctx.setOffline(false);
  });
  await step('signing out clears the token', async () => { await page.click('#out'); await page.waitForSelector('#em'); assert.strictEqual(await page.evaluate(() => localStorage.getItem('o.token')), null); });
  await step('service worker installs the shell and it loads offline', async () => {
    const c2 = await browser.newContext({ viewport: { width: 390, height: 800 } }); const p2 = await c2.newPage();
    await p2.goto(base); await p2.evaluate(() => navigator.serviceWorker.ready); await p2.reload(); await p2.waitForFunction(() => navigator.serviceWorker.controller);
    await c2.setOffline(true); await p2.reload(); await p2.waitForSelector('#em'); await c2.close();
  });
  await step('no script errors', async () => assert.deepStrictEqual(errors, []));
  await browser.close(); await bo.close();
})();
