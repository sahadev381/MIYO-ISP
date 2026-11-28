/* verify_permissions.js — self-contained end-to-end check of the 5-verb
 * permission model.
 *
 *   node deploy/verify_permissions.js
 *
 * Creates and removes its own three fixture admins:
 *   zzperm_sa  superadmin, permissions = {}
 *   zzperm_ro  support, legacy shape: customers/nas view-only, dashboard view
 *   zzperm_ed  same shape, edited by the permission-save round trip
 */
const { chromium } = require('C:/Users/Anumesh Shrestha/AppData/Local/Temp/pw/node_modules/playwright');
const { execFileSync } = require('child_process');
const path = require('path');

const BASE = 'http://127.0.0.1/isp-system';
const RDIR = '/var/www/html/isp-system';
const HOST = 'ultranet@127.0.0.1';
const KEY  = path.join(process.env.USERPROFILE, '.ssh', 'isp_deploy');
const PASS = 'PermTest#2026';
const CUST = 'ncs';

const results = [];
function check(name, ok, detail) {
  results.push({ name, ok, detail: detail === undefined ? '' : String(detail) });
  console.log((ok ? 'PASS  ' : 'FAIL  ') + name + (detail !== undefined ? '  [' + detail + ']' : ''));
}

function sshCmd(cmd) {
  return execFileSync('ssh', [
    '-i', KEY, '-o', 'StrictHostKeyChecking=no', '-o', 'ConnectTimeout=25', HOST, cmd
  ], { encoding: 'utf8', stdio: ['ignore', 'pipe', 'pipe'], maxBuffer: 8 * 1024 * 1024 });
}
function remotePhp(code) {
  const php = 'require "' + RDIR + '/config.php"; ' + code;
  const b64 = Buffer.from(php).toString('base64');
  const cmd = "cd " + RDIR + " && echo 'Enter!@#$' | sudo -S php -r "
            + '\'eval(base64_decode("' + b64 + '"));\' 2>/dev/null';
  return sshCmd(cmd);
}
function lastJson(out) { return JSON.parse(out.trim().split('\n').filter(Boolean).pop()); }
function state() {
  return lastJson(remotePhp(`
$o=[];
foreach (['admins','customers','plans','nas','olts','splitters','branches','tickets','ticket_replies','ticket_subjects'] as $t)
  $o[$t]=(int)$conn->query("SELECT COUNT(*) c FROM $t")->fetch_assoc()['c'];
$o['zz_admins']=(int)$conn->query("SELECT COUNT(*) c FROM admins WHERE username IN ('zzperm_sa','zzperm_ro','zzperm_ed')")->fetch_assoc()['c'];
echo json_encode($o),PHP_EOL;
`));
}
function cleanup() {
  return remotePhp(`
$conn->query("DELETE FROM admins WHERE username IN ('zzperm_sa','zzperm_ro','zzperm_ed')");
echo "fixture admins removed",PHP_EOL;
`).trim();
}
function createFixtures() {
  cleanup();
  return lastJson(remotePhp(`
$branch=(int)($conn->query("SELECT branch_id FROM customers WHERE username='${CUST}' LIMIT 1")->fetch_assoc()['branch_id'] ?? 0);
if(!$branch) $branch=(int)($conn->query("SELECT id FROM branches WHERE status='active' ORDER BY id LIMIT 1")->fetch_assoc()['id'] ?? 0);
$hash=$conn->real_escape_string(password_hash('${PASS}',PASSWORD_DEFAULT));
$restricted=$conn->real_escape_string(json_encode(['cashdesk'=>0,'modules'=>[
  'customers'=>['view'=>1,'edit'=>0],
  'nas'=>['view'=>1,'edit'=>0],
  'dashboard'=>['view'=>1],
]]));
$mk=function($user,$role,$perms,$branch) use ($conn,$hash) {
  $b=$branch===null?'NULL':(int)$branch;
  $ok=$conn->query("INSERT INTO admins (username,password,role,branch_id,permissions,balance,call_center_enabled)
    VALUES ('$user','$hash','$role',$b,'$perms',0,0)");
  return $ok?(int)$conn->insert_id:0;
};
$sa=$mk('zzperm_sa','superadmin','{}',null);
$ro=$mk('zzperm_ro','support',$restricted,$branch);
$ed=$mk('zzperm_ed','support',$restricted,$branch);
echo json_encode(['sa'=>$sa,'ro'=>$ro,'ed'=>$ed,'branch'=>$branch]),PHP_EOL;
`));
}

async function login(page, user) {
  await page.goto(BASE + '/index.php', { waitUntil: 'domcontentloaded' });
  await page.fill('input[name="username"]', user);
  await page.fill('input[name="password"]', PASS);
  await Promise.all([
    page.waitForNavigation({ waitUntil: 'domcontentloaded' }),
    page.click('button[type="submit"], input[type="submit"]'),
  ]);
  if (/index\.php/.test(page.url())) {
    throw new Error('login failed for ' + user + ' -> ' + page.url());
  }
  return page.url();
}

(async () => {
  const baseline = state();
  const fixture  = createFixtures();
  check('F1 fixture admins created', fixture.sa > 0 && fixture.ro > 0 && fixture.ed > 0,
    'sa=' + fixture.sa + ' ro=' + fixture.ro + ' ed=' + fixture.ed);
  check('F2 fixture branch resolved', fixture.branch > 0, fixture.branch);

  let browser = null;
  try {
  browser = await chromium.launch();

  /* ══════════ A. SUPERADMIN ══════════ */
  {
    const ctx = await browser.newContext({ viewport: { width: 1500, height: 950 } });
    const page = await ctx.newPage();
    const errs = [];
    page.on('pageerror', e => errs.push(e.message));

    const url = await login(page, 'zzperm_sa');
    check('A1 superadmin login', !/index\.php/.test(url), url);

    // admin.php loads with the full catalogue
    const r = await page.goto(BASE + '/admin.php', { waitUntil: 'domcontentloaded' });
    check('A2 admin.php 200', r.status() === 200, r.status());
    const addRows = await page.locator('#addAdminBox .pm-item').count();
    const addTabs = await page.locator('#addAdminBox .pm-toggle-card').count();
    check('A3 add form: 35 modules', addRows === 35, addRows);
    check('A4 add form: 24 toggles (11 tabs + 13 actions)', addTabs === 24, addTabs);

    // open the edit modal for the read-only admin and confirm prefill + save
    const roId = fixture.ed;   /* zzperm_ed — the throwaway one */
    await page.evaluate(id => openEditModal(id), roId);
    await page.waitForTimeout(600);
    const modalOpen = await page.locator('#editAdminModal').isVisible();
    check('A5 edit modal opens', modalOpen);

    const custView = await page.locator('#e_view_customers').isChecked();
    const custEdit = await page.locator('#e_edit_customers').isChecked();
    const nasView  = await page.locator('#e_view_nas').isChecked();
    check('A6 prefill customers.view=1', custView === true, custView);
    check('A7 prefill customers.edit=0', custEdit === false, custEdit);
    check('A8 prefill nas.view=1', nasView === true, nasView);

    // grant Add on customers, then save
    await page.check('#e_add_customers');
    const viewAfterAdd = await page.locator('#e_view_customers').isChecked();
    check('A9 add implies view (auto-check)', viewAfterAdd === true, viewAfterAdd);

    await Promise.all([
      page.waitForNavigation({ waitUntil: 'domcontentloaded' }),
      page.click('button[name="update_permissions"]'),
    ]);
    const saved = await page.locator('body').innerText();
    check('A10 save reports success', /updated successfully/i.test(saved), saved.slice(0, 80).replace(/\s+/g, ' '));

    // user_view.php — superadmin sees every tab and the actions menu
    await page.goto(BASE + '/user_view.php?user=' + CUST, { waitUntil: 'domcontentloaded' });
    const saTabs = await page.locator('.uv-tabs a.uv-tab').count();
    check('A11 superadmin sees 11 profile tabs', saTabs === 11, saTabs);
    const saActions = await page.locator('#actionDropdown').count();
    check('A12 superadmin sees Actions menu', saActions > 0, saActions);

    // nas.php — add button + row controls
    await page.goto(BASE + '/nas.php', { waitUntil: 'domcontentloaded' });
    const nasAdd = await page.locator('.em-head-acts button:has-text("Add Device")').count();
    const nasDel = await page.locator('button[name="delete_nas"]').count();
    check('A13 superadmin: Add Device visible', nasAdd > 0, nasAdd);
    check('A14 superadmin: POST delete control visible', nasDel > 0, nasDel);

    // roles.php — catalogue-driven editor
    const rr = await page.goto(BASE + '/roles.php', { waitUntil: 'domcontentloaded' });
    const roleRows = await page.locator('.pm-item').count();
    check('A15 roles.php 200', rr.status() === 200, rr.status());
    check('A16 roles.php renders 35 modules', roleRows >= 35, roleRows);

    check('A17 no JS errors (superadmin)', errs.length === 0, errs.join(' | '));
    await ctx.close();
  }

  /* ══════════ B. RESTRICTED (view-only) ══════════ */
  {
    const ctx = await browser.newContext({ viewport: { width: 1500, height: 950 } });
    const page = await ctx.newPage();
    const errs = [];
    page.on('pageerror', e => errs.push(e.message));

    await login(page, 'zzperm_ro');

    // tabs: 'tabs' key absent → all visible (no regression for legacy accounts)
    await page.goto(BASE + '/user_view.php?user=' + CUST, { waitUntil: 'domcontentloaded' });
    const roTabs = await page.locator('.uv-tabs a.uv-tab').count();
    check('B1 legacy account: all 11 tabs still visible', roTabs === 11, roTabs);

    // actions: canEdit('customers') = 0 → no action buttons
    const roActMenu = await page.locator('#actionDropdown').count();
    check('B2 view-only: Actions menu hidden', roActMenu === 0, roActMenu);

    // users.php: no Add, no delete, no bulk-edit column
    await page.goto(BASE + '/users.php', { waitUntil: 'domcontentloaded' });
    const addCust = await page.locator('a[href*="user_add.php"]').count();
    const delBtn  = await page.locator('a[href*="?del="]').count();
    const bulkCb  = await page.locator('.bulk-cb, input[name="ids[]"]').count();
    check('B3 view-only: Add Customer hidden', addCust === 0, addCust);
    check('B4 view-only: delete links hidden', delBtn === 0, delBtn);
    check('B5 view-only: bulk-edit checkboxes hidden', bulkCb === 0, bulkCb);

    // nas.php: view allowed, no controls
    const nr = await page.goto(BASE + '/nas.php', { waitUntil: 'domcontentloaded' });
    check('B6 view-only: nas.php 200', nr.status() === 200, nr.status());
    const nasAddRo = await page.locator('.em-head-acts button:has-text("Add Device")').count();
    const nasDelRo = await page.locator('button[name="delete_nas"]').count();
    check('B7 view-only: Add Device hidden', nasAddRo === 0, nasAddRo);
    check('B8 view-only: POST delete control hidden', nasDelRo === 0, nasDelRo);

    // The old GET delete URL is now inert; deletion is POST + CSRF + permission.
    const nasBefore = state().nas;
    const delr = await page.goto(BASE + '/nas.php?del=999999', { waitUntil: 'domcontentloaded' });
    const afterLegacy = state().nas;
    check('B9 legacy ?del= is inert', delr.status() === 200 && afterLegacy === nasBefore,
      delr.status() + ', ' + nasBefore + ' -> ' + afterLegacy);
    const noCsrf = await page.request.post(BASE + '/nas.php', {
      form: { delete_nas: '1', id: '999999' }
    });
    check('B9a POST delete without CSRF is rejected',
      noCsrf.status() === 403 && state().nas === nasBefore, noCsrf.status());
    const csrfToken = await page.locator('#nasForm input[name="csrf_token"]').inputValue();
    const permPost = await page.request.post(BASE + '/nas.php', {
      form: { csrf_token: csrfToken, delete_nas: '1', id: '999999' }
    });
    const permBody = await permPost.text();
    check('B9b view-only POST delete is denied by permission',
      permPost.status() === 403 && /Access Denied|permission to delete/i.test(permBody)
        && state().nas === nasBefore, permPost.status());

    // pages requiring a module the account lacks
    const adminPage = await page.goto(BASE + '/admin.php', { waitUntil: 'domcontentloaded' });
    const adminBody = await page.locator('body').innerText();
    check('B10 admin.php denied', adminPage.status() === 403 || /Access Denied/i.test(adminBody), adminPage.status());

    const editPage = await page.goto(BASE + '/user_edit.php?user=' + CUST, { waitUntil: 'domcontentloaded' });
    check('B11 user_edit.php → 403', editPage.status() === 403, editPage.status());

    const addPage = await page.goto(BASE + '/user_add.php', { waitUntil: 'domcontentloaded' });
    check('B12 user_add.php → 403', addPage.status() === 403, addPage.status());

    const repPage = await page.goto(BASE + '/report.php', { waitUntil: 'domcontentloaded' });
    check('B13 report.php → 403', repPage.status() === 403, repPage.status());

    const impPage = await page.goto(BASE + '/import_customers.php', { waitUntil: 'domcontentloaded' });
    check('B14 import_customers.php → 403', impPage.status() === 403, impPage.status());

    const oltPage = await page.goto(BASE + '/olt.php', { waitUntil: 'domcontentloaded' });
    check('B15 olt.php → 403', oltPage.status() === 403, oltPage.status());

    check('B16 no JS errors (restricted)', errs.length === 0, errs.join(' | '));
    await ctx.close();
  }

  } finally {
    if (browser) await browser.close();
    console.log('\nCLEANUP ' + cleanup());
    const final = state();
    const keys = ['admins','customers','plans','nas','olts','splitters','branches','tickets','ticket_replies','ticket_subjects'];
    for (const k of keys) check('baseline restored: ' + k, final[k] === baseline[k], baseline[k] + ' -> ' + final[k]);
    check('no fixture admins remain', final.zz_admins === 0, final.zz_admins);
  }

  const failed = results.filter(r => !r.ok);
  console.log('\n──────────────────────────────');
  console.log('TOTAL ' + results.length + '  PASS ' + (results.length - failed.length) + '  FAIL ' + failed.length);
  if (failed.length) {
    console.log('\nFAILURES:');
    failed.forEach(f => console.log(' - ' + f.name + '  [' + f.detail + ']'));
  }
  console.log(failed.length ? 'RESULT FAIL' : 'RESULT PASS');
  process.exit(failed.length ? 1 : 0);
})().catch(e => {
  console.error('FATAL', e);
  try { console.error('CLEANUP ' + cleanup()); } catch (_) {}
  process.exit(2);
});
