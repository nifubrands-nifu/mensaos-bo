'use strict';
// Drives the real loyalty app in Chromium against a mock Back Office: code sign-in, card, history paging, vouchers, settings, sign-out.
// Also renders the card's barcode to a PNG (BARCODE_PNG=path) so it can be decoded by a real scanner library.
// Run: NODE_PATH=$(npm root -g) node tests/browser/member.test.cjs
const { chromium } = require('playwright');
const assert = require('node:assert');
const { start } = require('./mock-member.cjs');

(async () => {
  const bo = await start();
  const base = `http://127.0.0.1:${bo.port}/app/member/`;
  const browser = await chromium.launch();
  const ctx = await browser.newContext({ viewport: { width: 390, height: 800 }, serviceWorkers: 'block' });
  const page = await ctx.newPage();
  page.on('dialog', (d) => d.accept());
  const errors = []; page.on('pageerror', (e) => errors.push(e.message));
  const step = async (name, fn) => { try { await fn(); console.log('ok   ' + name); } catch (e) { console.log('FAIL ' + name + '\n     ' + e.message); process.exitCode = 1; } };
  const view = () => page.locator('#view').innerText();

  await page.goto(base);
  await step('a signed-out visitor is sent to sign-in, without the tab bar', async () => {
    await page.waitForSelector('#send'); assert.ok(page.url().endsWith('#/login')); assert.ok(await page.locator('#tabs').isHidden());
  });
  await step('asking for a code needs an email, then goes to the code step', async () => {
    await page.click('#send'); assert.ok(/Enter your email/.test(await page.locator('#le').innerText()));
    await page.fill('#em', 'amina@example.com'); await page.fill('#nm', 'Amina'); await page.check('#mk'); await page.click('#send'); await page.waitForSelector('#code');
    assert.deepStrictEqual(bo.st.codes[0], { email: 'amina@example.com', name: 'Amina' });
  });
  await step('a wrong code is explained, the right one signs in and sends the marketing choice', async () => {
    await page.fill('#code', '000000'); await page.click('#ok'); await page.waitForFunction(() => /wrong/.test(document.querySelector('#le').textContent));
    await page.fill('#code', '123456'); await page.click('#ok'); await page.waitForSelector('#pts');
    assert.strictEqual(bo.st.verified.marketing, true); assert.strictEqual(bo.st.verified.email, 'amina@example.com');
  });
  await step('the card shows points, worth, tier and the way to the next tier', async () => {
    assert.strictEqual(await page.locator('#pts').innerText(), '120'); assert.strictEqual(await page.locator('#tier').innerText(), 'Silver');
    assert.ok(/380 more points to Gold/.test(await page.locator('#next').innerText())); assert.ok(/60\.00 KES/.test(await view()));
    assert.ok(await page.locator('#tabs').isVisible()); assert.ok(/CUS-000042/.test(await page.locator('#bc').innerText()));
    assert.strictEqual(await page.locator('#bar h1').innerText(), 'Cafe Test');
  });
  await step('the barcode is drawn and can be saved for decoding', async () => {
    assert.ok((await page.locator('#bc svg rect').count()) > 40);
    if (process.env.BARCODE_PNG) { await page.addStyleTag({ content: '#bc svg{height:140px!important}' }); await page.locator('#bc').screenshot({ path: process.env.BARCODE_PNG }); }
  });
  await step('history pages 30 at a time and signs earn and use differently', async () => {
    await page.click('[data-t="history"]'); await page.waitForSelector('#list .row');
    assert.strictEqual(await page.locator('#list .row').count(), 30); assert.ok((await page.locator('#list .pos').count()) > 0 && (await page.locator('#list .neg').count()) > 0);
    await page.click('#mb'); await page.waitForFunction(() => document.querySelectorAll('#list .row').length === 35);
    assert.strictEqual(await page.locator('#mb').count(), 0);
  });
  await step('vouchers show amount and percent offers with codes and conditions', async () => {
    await page.click('[data-t="vouchers"]'); await page.waitForSelector('.voucher');
    const t = await view(); assert.ok(/50\.00 KES off/.test(t) && /10% off/.test(t) && /WELCOME50/.test(t) && /200\.00 KES or more/.test(t) && /Use by 2027-12-31/.test(t), t);
  });
  await step('settings: rename, marketing switch, data requests, sign out', async () => {
    await page.click('[data-t="me"]'); await page.waitForSelector('#sn');
    await page.fill('#nm', 'Amina O.'); await page.click('#sn'); await page.waitForFunction(() => document.querySelector('#toast').textContent === 'Saved'); assert.strictEqual(bo.st.name, 'Amina O.');
    assert.ok(await page.locator('#mk').isChecked() === false); await page.check('#mk'); await page.waitForFunction(() => /offers/.test(document.querySelector('#toast').textContent)); assert.strictEqual(bo.st.marketing, true);
    await page.click('#re'); await page.waitForSelector('#re:disabled'); assert.deepStrictEqual(bo.st.requests, ['erasure']);
    assert.ok(/Deletion requested/.test(await page.locator('#re').innerText()));
    await page.click('#out'); await page.waitForSelector('#send'); assert.ok(bo.st.loggedOut);
    assert.strictEqual(await page.evaluate(() => localStorage.getItem('m.token')), null);
  });
  await step('a token the server rejects sends the person back to sign in', async () => {
    await page.evaluate(() => localStorage.setItem('m.token', '"mt_stale"')); await page.goto(base + '?again=1#/history'); await page.waitForSelector('#send');
  });
  await step('no script errors', async () => { assert.deepStrictEqual(errors, []); });
  await browser.close(); await bo.close();
})();
