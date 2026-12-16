// Usage: node tests/e2e/page.mjs <url> <outdir>. Checks the explainer at desktop and mobile, plus keyboard.
import { chromium } from 'playwright';
const [url, out = '.'] = process.argv.slice(2);
// CHROMIUM_PATH lets a shared browser cache be reused instead of downloading one.
const browser = await chromium.launch(process.env.CHROMIUM_PATH ? { executablePath: process.env.CHROMIUM_PATH } : {});
const errors = [];
for (const [name, w, h] of [['desktop', 1440, 900], ['mobile', 390, 844]]) {
  const page = await browser.newPage({ viewport: { width: w, height: h } });
  page.on('pageerror', (e) => errors.push(`${name}: ${e.message}`));
  page.on('console', (m) => m.type() === 'error' && errors.push(`${name}: ${m.text()}`));
  await page.goto(url, { waitUntil: 'networkidle' });
  await page.screenshot({ path: `${out}/${name}-first.png` });
  for (const id of ['pair', 'flaky', 'theme', 'two', 'core']) {
    await page.check(`input[value="${id}"]`);
    await page.click('#run');
    await page.waitForFunction(() => document.querySelector('#run').disabled, null, { timeout: 30000 });
    console.log(name, id, (await page.textContent('#verdict')).trim().slice(0, 110));
  }
  await page.check('input[value="pair"]');
  await page.click('#run');
  await page.waitForFunction(() => document.querySelector('#run').disabled, null, { timeout: 30000 });
  await page.screenshot({ path: `${out}/${name}-pair.png`, fullPage: true });
  await page.click('#replay');
  await page.waitForFunction(() => /match|Could not/.test(document.querySelector('#replay-out').textContent), null, { timeout: 30000 });
  console.log(name, 'replay:', await page.textContent('#replay-out'));
  const overflow = await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth);
  console.log(name, 'horizontal overflow px:', overflow);
  if (overflow > 0) errors.push(`${name}: page scrolls horizontally by ${overflow}px`);
  await page.close();
}
// Keyboard: skip link first, then controls are reachable and Step works with Enter.
const page = await browser.newPage({ viewport: { width: 1440, height: 900 } });
await page.goto(url, { waitUntil: 'networkidle' });
await page.keyboard.press('Tab');
const first = await page.evaluate(() => document.activeElement.textContent.trim());
console.log('keyboard first stop:', first);
if (!/Skip/.test(first)) errors.push('first tab stop is not the skip link');
await page.keyboard.press('Enter');
const seen = [];
for (let i = 0; i < 25; i++) {
  await page.keyboard.press('Tab');
  seen.push(await page.evaluate(() => document.activeElement.id || document.activeElement.getAttribute('value') || document.activeElement.tagName));
  if (seen.at(-1) === 'step') break;
}
console.log('keyboard path:', seen.join(' > '));
if (seen.at(-1) !== 'step') errors.push('Step button not reached by keyboard');
await page.keyboard.press('Enter');
const steps = await page.textContent('#stat-steps');
const ring = await page.evaluate(() => getComputedStyle(document.activeElement).outlineStyle);
console.log('after Enter on Step, steps =', steps, 'outline =', ring);
if (steps !== '1') errors.push('Enter on Step did not run a step');
await browser.close();
if (errors.length) { console.error(errors.join('\n')); process.exit(1); }
console.log('OK');
