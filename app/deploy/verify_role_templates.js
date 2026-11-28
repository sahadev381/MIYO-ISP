/* verify_role_templates.js — end-to-end check of the role-template feature.
 *
 *   node verify_role_templates.js
 *
 * Fixtures (deploy/role_fixture_body.php): zzrole_sa (superadmin), zzperm_t (support).
 */
const { chromium } = require('C:/Users/Anumesh Shrestha/AppData/Local/Temp/pw/node_modules/playwright');
const { remotePhp, state, cleanupOnExit } = require('./verify_fixture_helper');

const BASE = 'http://127.0.0.1/isp-system';
const PASS = 'PermTest#2026';
const TPL  = 'ZZ Test Template';

/* Self-contained fixtures (previously required role_fixture_body.php). */
const TABLES = ['admins', 'admin_roles'];
const baseline = state(TABLES);
function purge() {
  return remotePhp(`
$conn->query("DELETE FROM admin_roles WHERE name='${TPL}'");
$conn->query("DELETE FROM admins WHERE username IN ('zzrole_sa','zzperm_t')");
echo "purged",PHP_EOL;
`).trim();
}
purge();
remotePhp(`
$br=(int)($conn->query("SELECT id FROM branches WHERE status='active' ORDER BY id LIMIT 1")->fetch_assoc()['id'] ?? 0);
$hash=password_hash('${PASS}',PASSWORD_DEFAULT);
$h=$conn->real_escape_string($hash);
$conn->query("INSERT INTO admins (username,password,role,permissions,branch_id,balance,call_center_enabled)
  VALUES ('zzperm_t','$h','support','{}',$br,0,0)");
$conn->query("INSERT INTO admins (username,password,role,permissions,branch_id,balance,call_center_enabled)
  VALUES ('zzrole_sa','$h','superadmin','{}',NULL,0,0)");
echo "fixture ready",PHP_EOL;
`);
cleanupOnExit(purge);

/* The old suite hardcoded admin id 77 from a long-gone production fixture.
   Derive the throwaway admin's id from the row we just inserted. */
const TARGET_ID = parseInt(remotePhp(`
echo (int)$conn->query("SELECT id FROM admins WHERE username='zzperm_t'")->fetch_assoc()['id'],PHP_EOL;
`).trim().split('\n').filter(Boolean).pop(), 10);
console.log('fixture admin id: ' + TARGET_ID);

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
  page.on('pageerror', e => errs.push(e.message));

  /* login */
  await page.goto(BASE + '/index.php', { waitUntil: 'domcontentloaded' });
  await page.fill('input[name="username"]', 'zzrole_sa');
  await page.fill('input[name="password"]', PASS);
  await Promise.all([
    page.waitForNavigation({ waitUntil: 'domcontentloaded' }),
    page.click('button[type="submit"], input[type="submit"]'),
  ]);
  check('1 login', !/index\.php/.test(page.url()), page.url());

  /* ── roles.php ── */
  const r = await page.goto(BASE + '/roles.php', { waitUntil: 'domcontentloaded' });
  check('2 roles.php 200', r.status() === 200, r.status());

  const cards = await page.locator('.role-card').count();
  check('3 six seeded templates', cards >= 6, cards);

  /* base-role badges: Super Admin card must show "Super Admin", Branch Manager "Manager" */
  const superBadge = await page.locator('.role-card', { hasText: 'Super Admin' }).first()
      .locator('.role-base-badge[data-role="superadmin"]').count();
  check('4 Super Admin template carries Super Admin role', superBadge > 0, superBadge);

  /* form has the Admin Role select with all three options */
  const brOpts = await page.locator('#fBaseRole option').count();
  check('5 Admin Role select has 3 options', brOpts === 3, brOpts);

  /* create a template with base role = manager */
  await page.click('#btnNewRole');
  await page.fill('#fName', TPL);
  await page.fill('#fDesc', 'Created by automated verification');
  await page.selectOption('#fBaseRole', 'manager');
  await page.check('#r_view_customers');
  await page.check('#r_edit_customers');
  await page.check('#r_view_nas');
  await Promise.all([
    page.waitForNavigation({ waitUntil: 'domcontentloaded' }),
    page.click('button[name="save_role"]'),
  ]);
  const body1 = await page.locator('body').innerText();
  check('6 template created', body1.includes(TPL), /created successfully/i.test(body1));

  const newCard = page.locator('.role-card', { hasText: TPL }).first();
  const newCardCount = await newCard.count();
  check('7 new card rendered', newCardCount === 1, newCardCount);
  const mgrBadge = await newCard.locator('.role-base-badge[data-role="manager"]').count();
  check('8 card shows Manager badge', mgrBadge > 0, mgrBadge);

  /* ── apply the template to zzperm_t via the row select ── */
  page.on('dialog', d => d.accept());
  const rowSel = page.locator('#roleSelect' + TARGET_ID);
  const rowExists = await rowSel.count();
  check('9 target admin row present', rowExists === 1, rowExists);

  const tplValue = await newCard.evaluate(el => {
    const id = el.querySelector('button[onclick^="openApplyModal"]').getAttribute('onclick');
    return id.match(/openApplyModal\((\d+)/)[1];
  });
  check('10 template id captured', !!tplValue, tplValue);

  await rowSel.selectOption(tplValue);
  await page.click('button[onclick*="applyRole(' + TARGET_ID + '"]');
  await page.waitForTimeout(2500);

  const body2 = await page.locator('body').innerText();
  check('11 apply reported success (not "Network error")', /Applied!|Manager/i.test(body2), body2.slice(0, 60).replace(/\s+/g, ' '));

  /* ── admin.php: template picker ── */
  await page.goto(BASE + '/admin.php', { waitUntil: 'domcontentloaded' });
  const addOpts = await page.locator('#addTemplate option').count();
  check('12 add form lists templates', addOpts >= 7, addOpts);

  await page.evaluate(() => { document.getElementById('addAdminBox').style.display = 'block'; });
  await page.selectOption('#addTemplate', tplValue);
  await page.waitForTimeout(400);
  const addRoleVal = await page.locator('#addRole').inputValue();
  const custEdit   = await page.locator('#add_edit_customers').isChecked();
  const nasView    = await page.locator('#add_view_nas').isChecked();
  const hiddenRid  = await page.locator('#addRoleId').inputValue();
  check('13 template prefills base role', addRoleVal === 'manager', addRoleVal);
  check('14 template prefills customers.edit', custEdit === true, custEdit);
  check('15 template prefills nas.view', nasView === true, nasView);
  check('16 template id stored for save', hiddenRid === String(tplValue), hiddenRid);

  /* edit modal for the applied admin shows the template selected */
  await page.evaluate(id => openEditModal(id), TARGET_ID);
  await page.waitForTimeout(600);
  const editTplVal = await page.locator('#editTemplate').inputValue();
  const editRole   = await page.locator('#editRole').inputValue();
  check('17 edit modal shows applied template', editTplVal === String(tplValue), editTplVal);
  check('18 admin role changed to manager', editRole === 'manager', editRole);

  check('19 no JS errors', errs.length === 0, errs.join(' | '));

  await browser.close();
  purge();
  const final = state(TABLES);
  Object.keys(baseline).forEach(k => {
    check('production count restored: ' + k, final[k] === baseline[k], baseline[k] + ' -> ' + final[k]);
  });

  const failed = results.filter(x => !x.ok);
  console.log('\n──────────────────────────────');
  console.log('TOTAL ' + results.length + '  PASS ' + (results.length - failed.length) + '  FAIL ' + failed.length);
  failed.forEach(f => console.log(' - ' + f.name + '  [' + f.detail + ']'));
  console.log(failed.length ? 'RESULT FAIL' : 'RESULT PASS');
  process.exit(failed.length ? 1 : 0);
})();
