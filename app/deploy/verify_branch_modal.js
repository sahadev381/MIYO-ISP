/* verify_branch_modal.js — end-to-end check of the Branches popup conversion.
 *
 *   node verify_branch_modal.js
 *
 * Uses a temporary superadmin (zzbr_sa / PermTest#2026) created by
 * deploy/branch_fixture_body.php.
 * Creates and cleans up its own branches (codes ZZMB*), so it is safe to re-run.
 */
const { chromium } = require('C:/Users/Anumesh Shrestha/AppData/Local/Temp/pw/node_modules/playwright');
const { remotePhp, state, cleanupOnExit } = require('./verify_fixture_helper');

const BASE = 'http://127.0.0.1/isp-system';
const USER = 'zzbr_sa';
const PASS = 'PermTest#2026';

/* Self-contained fixtures (previously required branch_fixture_body.php). */
const TABLES = ['admins', 'branches', 'customers'];
const baseline = state(TABLES);
function purge() {
  return remotePhp(`
$conn->query("DELETE FROM branches WHERE code LIKE 'ZZMB%'");
$conn->query("DELETE FROM admins WHERE username='${USER}'");
echo "purged",PHP_EOL;
`).trim();
}
purge();
remotePhp(`
$hash=password_hash('${PASS}',PASSWORD_DEFAULT);
$h=$conn->real_escape_string($hash);
$conn->query("INSERT INTO admins (username,password,role,permissions,branch_id,balance,call_center_enabled)
  VALUES ('${USER}','$h','superadmin','{}',NULL,0,0)");
echo "fixture ready",PHP_EOL;
`);
cleanupOnExit(purge);

const results = [];
function check(name, ok, detail) {
  results.push({ name, ok, detail: detail === undefined ? '' : String(detail) });
  console.log((ok ? 'PASS  ' : 'FAIL  ') + name + (detail !== undefined ? '  [' + detail + ']' : ''));
}

(async () => {
  const browser = await chromium.launch();
  const ctx = await browser.newContext({ viewport: { width: 1500, height: 1000 } });
  const page = await ctx.newPage();
  const errs = [];
  page.on('pageerror', e => {
    errs.push(e.message);
    console.log('  PAGEERROR on ' + page.url() + ' :: ' + e.message + '\n' + (e.stack || ''));
  });
  page.on('dialog', d => d.accept());          /* confirm() on delete */
  page.on('requestfailed', rq => console.log('  REQFAILED :: ' + rq.url().slice(0, 100) + ' :: ' + (rq.failure() && rq.failure().errorText)));
  page.on('response', rs => { if (/\.js(\?|$)/.test(rs.url()) && rs.status() >= 400) console.log('  JS ' + rs.status() + ' :: ' + rs.url().slice(0, 100)); });

  /* ── login ── */
  await page.goto(BASE + '/index.php', { waitUntil: 'load' });
  await page.fill('input[name="username"]', USER);
  await page.fill('input[name="password"]', PASS);
  await Promise.all([
    page.waitForNavigation({ waitUntil: 'load' }),
    page.click('button[type="submit"], input[type="submit"]'),
  ]);
  check('01 login', !/index\.php/.test(page.url()), page.url());

  /* ── 1. page loads ── */
  let r = await page.goto(BASE + '/branches.php', { waitUntil: 'load' });
  check('02 branches.php 200', r.status() === 200, r.status());
  check('03 branch table present', await page.locator('#brTable').count() === 1);
  check('04 Add Branch button present', await page.locator('button:has-text("Add Branch")').count() >= 1);
  check('05 stats cards rendered', await page.locator('.br-stat').count() === 4,
        await page.locator('.br-stat').count());

  /* ── 2. Add opens the modal ── */
  await page.click('.br-wrap button:has-text("Add Branch")');
  await page.waitForTimeout(250);
  check('06 Add opens modal', await page.locator('#branchModal.open').count() === 1);
  check('07 modal title = Add New Branch',
        (await page.locator('#brModalTitle').textContent()).trim() === 'Add New Branch',
        (await page.locator('#brModalTitle').textContent()).trim());
  check('08 modal has no page navigation',
        /branches\.php/.test(page.url()), page.url());

  /* ── 3. create a branch ── */
  await page.fill('#brName', 'ZZ Modal Branch');
  await page.fill('#brCode', 'zzmb');           /* typed lowercase -> uppercased */
  await page.fill('#brAddress', '12 Test Street');
  await page.fill('#brPhone', '01-9999111');
  check('09 code auto-uppercased',
        (await page.inputValue('#brCode')) === 'ZZMB',
        await page.inputValue('#brCode'));

  await Promise.all([
    page.waitForNavigation({ waitUntil: 'load' }),
    page.click('#brSaveBtn'),
  ]);
  check('10 save redirects with ok=added', /ok=added/.test(page.url()), page.url());
  check('11 success banner shown',
        (await page.locator('.br-wrap').textContent()).includes('Branch created successfully'));

  const rowSel = '#brTable tbody tr:has(.br-code:text-is("ZZMB"))';
  check('12 new branch in table', await page.locator(rowSel).count() === 1);
  check('13 customers cell = 0',
        (await page.locator(rowSel + ' td').nth(5).textContent()).trim() === '0',
        (await page.locator(rowSel + ' td').nth(5).textContent()).trim());

  const branchId = (await page.locator(rowSel + ' td').first().textContent()).trim();

  /* ── 4. Edit opens prefilled ── */
  await page.click(rowSel + ' .br-ib.edit');
  await page.waitForTimeout(250);
  const title = (await page.locator('#brModalTitle').textContent()).trim();
  check('14 Edit opens modal', await page.locator('#branchModal.open').count() === 1);
  check('15 Edit title names the branch', title === 'Edit Branch: ZZ Modal Branch', title);
  check('16 name prefilled', (await page.inputValue('#brName')) === 'ZZ Modal Branch');
  check('17 code prefilled', (await page.inputValue('#brCode')) === 'ZZMB');
  check('18 address prefilled', (await page.inputValue('#brAddress')) === '12 Test Street');
  check('19 phone prefilled', (await page.inputValue('#brPhone')) === '01-9999111');
  check('20 hidden id set', (await page.inputValue('#brId')) === branchId,
        (await page.inputValue('#brId')) + ' vs ' + branchId);
  check('21 save button relabelled',
        (await page.locator('#brSaveBtn').textContent()).includes('Update Branch'));

  /* ── 5. update ── */
  await page.fill('#brName', 'ZZ Modal Branch Renamed');
  await Promise.all([
    page.waitForNavigation({ waitUntil: 'load' }),
    page.click('#brSaveBtn'),
  ]);
  check('22 update redirects with ok=updated', /ok=updated/.test(page.url()), page.url());
  check('23 renamed row present',
        (await page.locator('#brTable tbody tr:has(.br-code:text-is("ZZMB"))').textContent())
          .includes('ZZ Modal Branch Renamed'));

  /* ── 6. duplicate code keeps the modal open with typed values ── */
  await page.click('.br-wrap button:has-text("Add Branch")');
  await page.waitForTimeout(200);
  await page.fill('#brName', 'ZZ Duplicate Attempt');
  await page.fill('#brCode', 'ZZMB');
  await Promise.all([
    page.waitForNavigation({ waitUntil: 'load' }),
    page.click('#brSaveBtn'),
  ]);
  check('24 duplicate does NOT redirect', !/ok=/.test(page.url()), page.url());
  check('25 duplicate banner shown',
        (await page.locator('.br-wrap').textContent()).includes('already in use'));
  await page.waitForTimeout(300);
  check('26 modal reopened after error', await page.locator('#branchModal.open').count() === 1);
  check('27 typed name preserved', (await page.inputValue('#brName')) === 'ZZ Duplicate Attempt',
        await page.inputValue('#brName'));
  check('28 typed code preserved', (await page.inputValue('#brCode')) === 'ZZMB',
        await page.inputValue('#brCode'));

  /* ── 7. Esc + backdrop close ── */
  await page.keyboard.press('Escape');
  await page.waitForTimeout(200);
  check('29 Esc closes modal', await page.locator('#branchModal.open').count() === 0);

  await page.click('.br-wrap button:has-text("Add Branch")');
  await page.waitForTimeout(200);
  await page.mouse.click(8, 8);                 /* backdrop */
  await page.waitForTimeout(200);
  check('30 backdrop click closes modal', await page.locator('#branchModal.open').count() === 0);

  /* ── 8. ?edit=N deep link ── */
  await page.goto(BASE + '/branches.php?edit=' + branchId, { waitUntil: 'load' });
  await page.waitForTimeout(400);
  check('31 ?edit=N opens modal', await page.locator('#branchModal.open').count() === 1);
  check('32 ?edit=N prefilled',
        (await page.inputValue('#brName')) === 'ZZ Modal Branch Renamed',
        await page.inputValue('#brName'));

  /* ── 9. legacy branch_edit.php redirects into the modal ── */
  r = await page.goto(BASE + '/branch_edit.php?id=' + branchId, { waitUntil: 'load' });
  check('33 branch_edit.php redirects to modal deep link',
        /branches\.php\?edit=/.test(page.url()), page.url());

  /* ── 10. delete guard: a branch that still has customers ── */
  await page.goto(BASE + '/branches.php', { waitUntil: 'load' });
  const usedRow = page.locator('#brTable tbody tr').filter({ hasNot: page.locator('.br-code:text-is("ZZMB")') })
                       .filter({ has: page.locator('td:nth-child(6)') });
  let usedId = null, usedCnt = 0;
  const rows = await page.locator('#brTable tbody tr').all();
  for (const tr of rows) {
    const cells = await tr.locator('td').allTextContents();
    if (cells.length < 7) continue;
    const cnt = parseInt((cells[5] || '0').replace(/[^0-9]/g, ''), 10) || 0;
    if (cnt > 0) { usedId = cells[0].trim(); usedCnt = cnt; break; }
  }
  if (usedId) {
    await Promise.all([
      page.waitForNavigation({ waitUntil: 'load' }),
      page.locator('#brTable tbody tr').filter({ hasText: usedId })
          .locator('.br-ib.del').first().click(),
    ]);
    check('34 delete refused when in use', /err=inuse/.test(page.url()), page.url());
    check('35 in-use message shown',
          (await page.locator('.br-wrap').textContent()).includes('still has'));
  } else {
    check('34 delete refused when in use', true, 'skipped - no branch has customers');
    check('35 in-use message shown', true, 'skipped');
  }

  /* ── 11. delete the fixture branch ── */
  await Promise.all([
    page.waitForNavigation({ waitUntil: 'load' }),
    page.locator(rowSel + ' .br-ib.del').click(),
  ]);
  check('36 delete redirects with ok=deleted', /ok=deleted/.test(page.url()), page.url());
  check('37 fixture row gone', await page.locator(rowSel).count() === 0);

  /* ── 12. no JS errors ── */
  check('38 no JS page errors', errs.length === 0, errs.join(' | ') || 'clean');

  await browser.close();
  purge();
  const final = state(TABLES);
  Object.keys(baseline).forEach(k => {
    check('production count restored: ' + k, final[k] === baseline[k], baseline[k] + ' -> ' + final[k]);
  });

  const pass = results.filter(x => x.ok).length;
  console.log('\n' + pass + '/' + results.length + ' PASS');
  process.exit(pass === results.length ? 0 : 1);
})().catch(e => { console.error('FATAL', e); process.exit(2); });
