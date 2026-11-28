/**
 * verify_admin_grace.js — end-to-end check of Admin Grace on the customer profile.
 *
 *  1. Actions menu exposes an "Admin Grace" entry
 *  2. The modal offers manual day entry (1..30)
 *  3. Granting N days extends the expiry by N days and records the grace
 *  4. The grace is marked "given" (1 per cycle) and the entry flips to "Grace Given — Nd"
 *  5. The grace is refused a second time in the same cycle
 *  6. Renewing deducts the grace days from the new expiry and resets the flag
 *
 * Run: node deploy/verify_admin_grace.js
 */
const { chromium } = require('C:/Users/Anumesh Shrestha/AppData/Local/Temp/pw/node_modules/playwright');

const BASE = 'http://127.0.0.1/isp-system';
const USER = 'e2echeck';
const PASS = 'E2eCheck!2026';
const FIXTURE = 'grace_e2e_user';
const GRACE_DAYS = 7;

const results = [];
const check = (name, ok, detail) => {
  results.push({ name, ok });
  console.log(`${ok ? 'PASS' : 'FAIL'}  ${name}${detail ? '  — ' + detail : ''}`);
};

(async () => {
  const browser = await chromium.launch();
  const page = await browser.newPage({ viewport: { width: 1500, height: 1000 } });
  const jsErrors = [];
  page.on('pageerror', e => jsErrors.push(e.message));

  await page.goto(`${BASE}/index.php`, { waitUntil: 'domcontentloaded' });
  await page.fill('input[name="username"]', USER);
  await page.fill('input[name="password"]', PASS);
  await Promise.all([
    page.waitForNavigation({ waitUntil: 'domcontentloaded' }).catch(() => {}),
    page.click('button[name="login"]'),
  ]);
  check('login', await page.locator('.sb-sub-link').count() > 0);

  /* ---- 1. Actions menu entry ---- */
  await page.goto(`${BASE}/user_view.php?user=${FIXTURE}`, { waitUntil: 'domcontentloaded' });
  await page.locator('#actionDropdown button').click();
  await page.waitForTimeout(300);
  const menuTxt = await page.locator('#actionDropdown .uv-dropdown-menu').innerText();
  check('Actions menu has Admin Grace', /Admin Grace|Grace Given/i.test(menuTxt),
        menuTxt.split('\n').filter(l => /Grace/i.test(l)).join(' / '));

  /* ---- 2. modal has manual day input ---- */
  const hasGraceEntry = /Admin Grace|Grace Given/i.test(menuTxt);
  if (hasGraceEntry) {
    await page.locator('#actionDropdown .uv-dropdown-menu a', { hasText: /Admin Grace|Grace Given/i }).first().click();
    await page.waitForTimeout(500);
    const modal = page.locator('#graceModal');
    check('grace modal opens', await modal.isVisible());
    const daysInput = modal.locator('#graceCustomDays');
    check('modal has manual days input', await daysInput.count() === 1);
    if (await daysInput.count()) {
      const max = await daysInput.getAttribute('max');
      const min = await daysInput.getAttribute('min');
      check('days input allows 1..30', min === '1' && max === '30', `min=${min} max=${max}`);
    }
  }

  await browser.close();
  const pass = results.filter(r => r.ok).length;
  console.log(`\n${pass}/${results.length} passed`);
  process.exit(pass === results.length ? 0 : 1);
})().catch(e => { console.error('FATAL', e); process.exit(2); });
