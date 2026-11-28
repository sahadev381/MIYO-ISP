/* verify_entity_modals.js — e2e check of NAS / OLT / Splitter popup conversion.
 *
 *   node verify_entity_modals.js
 *
 * Uses a temporary superadmin (zzmodal_sa / ModalTest#2026) created by
 * deploy/modal_fixture_body.php. All fixtures are named ZZ* and are deleted
 * by this script, so it is safe to re-run.
 */
const { chromium } = require('C:/Users/Anumesh Shrestha/AppData/Local/Temp/pw/node_modules/playwright');
const { execFileSync } = require('child_process');
const path = require('path');

const BASE = 'http://127.0.0.1/isp-system';
const RDIR = '/var/www/html/isp-system';
const HOST = 'ultranet@127.0.0.1';
const KEY  = path.join(process.env.USERPROFILE, '.ssh', 'isp_deploy');
const USER = 'zzmodal_sa';
const PASS = 'ModalTest#2026';

const results = [];
function check(name, ok, detail) {
  results.push({ name, ok });
  console.log((ok ? 'PASS  ' : 'FAIL  ') + name + (detail !== undefined ? '  [' + detail + ']' : ''));
}

/* ── Self-contained fixtures ──────────────────────────────────────────────
   Older runs relied on deploy/modal_fixture_body.php being executed by hand.
   Create/purge here instead, and always clean up — even when the suite aborts. */
function remotePhp(code) {
  const php = 'require "' + RDIR + '/config.php"; ' + code;
  const b64 = Buffer.from(php).toString('base64');
  const cmd = "cd " + RDIR + " && echo 'Enter!@#$' | sudo -S php -r "
            + '\'eval(base64_decode("' + b64 + '"));\' 2>/dev/null';
  return execFileSync('ssh', [
    '-i', KEY, '-o', 'StrictHostKeyChecking=no', '-o', 'ConnectTimeout=25', HOST, cmd
  ], { encoding: 'utf8', stdio: ['ignore', 'pipe', 'pipe'], maxBuffer: 8 * 1024 * 1024 });
}
function state() {
  return JSON.parse(remotePhp(`
$o=[];
foreach (['admins','nas','olts','splitters','customers','plans','branches'] as $t) {
  $o[$t]=(int)$conn->query("SELECT COUNT(*) c FROM \`$t\`")->fetch_assoc()['c'];
}
echo json_encode($o),PHP_EOL;
`).trim().split('\n').filter(Boolean).pop());
}
function purgeFixtures() {
  return remotePhp(`
$conn->query("DELETE FROM splitters WHERE name LIKE 'ZZ%'");
$conn->query("DELETE FROM olts WHERE name LIKE 'ZZ%'");
$conn->query("DELETE FROM nas WHERE shortname LIKE 'ZZ%' OR nasname LIKE '192.0.2.%'");
$conn->query("DELETE FROM admins WHERE username='${USER}'");
echo "purged",PHP_EOL;
`).trim();
}
function createFixtures() {
  purgeFixtures();
  return remotePhp(`
$hash=password_hash('${PASS}',PASSWORD_DEFAULT);
$h=$conn->real_escape_string($hash);
$conn->query("INSERT INTO admins (username,password,role,permissions,branch_id,balance,call_center_enabled)
  VALUES ('${USER}','$h','superadmin','{}',NULL,0,0)");
echo "fixture ready",PHP_EOL;
`).trim();
}
function cleanupFixtures() { try { purgeFixtures(); } catch (e) {} }

const baseline = state();
console.log('baseline: ' + JSON.stringify(baseline));
console.log(createFixtures());
process.on('exit', cleanupFixtures);

const MODULES = [
  {
    key: 'NAS', page: 'nas.php', table: 'nasTable', modal: 'nasModal',
    title: 'nasModalTitle', save: 'nasSaveBtn', form: 'nasForm',
    addBtn: 'Add Device', addTitle: 'Add New Device', editLabel: 'Update Device',
    legacy: 'nas_edit.php',
    name: 'ZZ Modal NAS', renamed: 'ZZ Modal NAS Renamed', dupName: 'ZZ Dup NAS',
    dupKey: '192.0.2.101',
    fields: { name: 'f_shortname', key: 'f_nasname', extra1: 'f_secret', extra2: 'f_api_port' },
    addValues:  { f_shortname: 'ZZ Modal NAS', f_nasname: '192.0.2.101', f_secret: 'TestSecret#1', f_api_port: '8729', f_wan_interface: 'ether1' },
    editValues: { f_shortname: 'ZZ Modal NAS Renamed' },
    dupValues:  { f_shortname: 'ZZ Dup NAS', f_nasname: '192.0.2.101', f_secret: 'TestSecret#2', f_wan_interface: 'sfp1' },
    dupPreserve: 'f_shortname', dupPreserveVal: 'ZZ Dup NAS', dupMsg: 'already exists',
  },
  {
    key: 'OLT', page: 'olt.php', table: 'oltTable', modal: 'oltModal',
    title: 'oltModalTitle', save: 'oltSaveBtn', form: 'oltForm',
    addBtn: 'Add New OLT', addTitle: 'Add New OLT', editLabel: 'Update OLT',
    legacy: 'olt_edit.php', legacyAdd: 'olt_add.php',
    name: 'ZZ Modal OLT', renamed: 'ZZ Modal OLT Renamed',
    fields: { name: 'f_name', key: 'f_ip' },
    addValues:  { f_name: 'ZZ Modal OLT', f_ip: '192.0.2.102', f_latitude: '27.7172', f_longitude: '85.3240', f_snmp_community: 'zzpublic' },
    editValues: { f_name: 'ZZ Modal OLT Renamed', f_brand: 'VSOL' },
    dupValues:  { f_name: 'ZZ Modal OLT Renamed', f_ip: '192.0.2.199', f_snmp_community: 'zzdup' },
    dupPreserve: 'f_snmp_community', dupPreserveVal: 'zzdup', dupMsg: 'already exists',
  },
  {
    key: 'SPL', page: 'splitters.php', table: 'splitterTable', modal: 'splitterModal',
    title: 'splitterModalTitle', save: 'splitterSaveBtn', form: 'splitterForm',
    addBtn: 'Add New Splitter', addTitle: 'Add New Splitter', editLabel: 'Update Splitter',
    legacy: 'splitter_edit.php', legacyAdd: 'splitter_add.php',
    name: 'ZZ Modal SPL', renamed: 'ZZ Modal SPL Renamed',
    fields: { name: 'f_name', key: 'f_ratio' },
    addValues:  { f_name: 'ZZ Modal SPL', f_ratio: '1:8', f_latitude: '27.7000', f_longitude: '85.3000' },
    editValues: { f_name: 'ZZ Modal SPL Renamed', f_ratio: '1:16' },
    dupValues:  { f_name: 'ZZ Modal SPL Renamed', f_ratio: '1:32' },
    dupPreserve: 'f_ratio', dupPreserveVal: '1:32', dupMsg: 'already exists',
  },
];

(async () => {
  const browser = await chromium.launch();
  const ctx = await browser.newContext({ viewport: { width: 1500, height: 1000 } });
  const page = await ctx.newPage();
  const errs = [];
  page.on('pageerror', e => { errs.push(e.message); console.log('  PAGEERROR on ' + page.url() + ' :: ' + e.message); });
  page.on('dialog', d => d.accept());

  const go = async (path) => { await page.goto(BASE + '/' + path, { waitUntil: 'load' }); await page.waitForTimeout(120); };
  const clickNav = async (loc) => {
    await Promise.all([page.waitForNavigation({ waitUntil: 'load' }), loc.click()]);
  };
  const urlHas = (s) => page.url().includes(s);

  /* ── login ── */
  await go('index.php');
  await page.fill('input[name="username"]', USER);
  await page.fill('input[name="password"]', PASS);
  await Promise.all([page.waitForNavigation({ waitUntil: 'load' }), page.click('button[type="submit"], input[type="submit"]')]);
  check('00 login', !/index\.php/.test(page.url()), page.url());

  for (const m of MODULES) {
    page.__m = m;
    const T = (n) => m.key + ' ' + n;

    /* 1. page + add button + modal */
    await go(m.page);
    check(T('01 page loads'), (await page.locator('#' + m.table).count()) === 1);
    check(T('02 stats cards'), (await page.locator('.em-stat').count()) === 3,
          await page.locator('.em-stat').count());
    check(T('03 Add button present'), (await page.locator('.em-page-head button:has-text("' + m.addBtn + '")').count()) >= 1);

    await page.click('.em-page-head button:has-text("' + m.addBtn + '")');
    await page.waitForTimeout(200);
    check(T('04 Add opens modal'), (await page.locator('#' + m.modal + '.open').count()) === 1);
    check(T('05 Add title'), (await page.locator('#' + m.title).textContent()).trim() === m.addTitle,
          (await page.locator('#' + m.title).textContent()).trim());
    check(T('06 no navigation'), urlHas(m.page) && !urlHas('?'), page.url());

    /* 2. create */
    for (const [k, v] of Object.entries(m.addValues)) await page.fill('#' + k, v);
    await Promise.all([page.waitForNavigation({ waitUntil: 'load' }), page.click('#' + m.save)]);
    check(T('07 create redirects'), urlHas('ok=added'), page.url());
    const row = page.locator('#' + m.table + ' tbody tr').filter({ hasText: m.name });
    check(T('08 row appears'), (await row.count()) >= 1, await row.count());
    const id = (await row.first().locator('td').first().textContent()).trim();

    /* 3. edit prefilled */
    await row.first().locator('.em-ib.edit').click();
    await page.waitForTimeout(200);
    check(T('09 Edit opens modal'), (await page.locator('#' + m.modal + '.open').count()) === 1);
    check(T('10 Edit title'), (await page.locator('#' + m.title).textContent()).trim() === 'Edit ' + (m.key === 'NAS' ? 'Device' : m.key === 'OLT' ? 'OLT' : 'Splitter') + ': ' + m.name,
          (await page.locator('#' + m.title).textContent()).trim());
    check(T('11 name prefilled'), (await page.inputValue('#' + m.fields.name)) === m.name,
          await page.inputValue('#' + m.fields.name));
    check(T('12 secondary prefilled'),
          (await page.inputValue('#' + m.fields.key)) === m.addValues[m.fields.key],
          await page.inputValue('#' + m.fields.key));
    check(T('13 hidden id'), (await page.inputValue('#f_id')) === id,
          (await page.inputValue('#f_id')) + ' vs ' + id);
    check(T('14 button relabelled'), (await page.locator('#' + m.save).textContent()).includes(m.editLabel));

    /* 4. update */
    for (const [k, v] of Object.entries(m.editValues)) {
      const el = page.locator('#' + k);
      if (await el.count()) { const tag = await el.evaluate(e => e.tagName); if (tag === 'SELECT') await el.selectOption(v); else await el.fill(v); }
    }
    await Promise.all([page.waitForNavigation({ waitUntil: 'load' }), page.click('#' + m.save)]);
    check(T('15 update redirects'), urlHas('ok=updated'), page.url());
    const row2 = page.locator('#' + m.table + ' tbody tr').filter({ hasText: m.renamed });
    check(T('16 renamed row'), (await row2.count()) >= 1);

    /* 5. duplicate → inline error, modal reopens with typing */
    await page.click('.em-page-head button:has-text("' + m.addBtn + '")');
    await page.waitForTimeout(180);
    for (const [k, v] of Object.entries(m.dupValues)) await page.fill('#' + k, v);
    await Promise.all([page.waitForNavigation({ waitUntil: 'load' }), page.click('#' + m.save)]);
    check(T('17 duplicate no ok= in URL'), !urlHas('ok='), page.url());
    check(T('18 duplicate banner'), (await page.locator('.em-wrap').textContent()).includes(m.dupMsg));
    await page.waitForTimeout(300);
    check(T('19 modal reopened'), (await page.locator('#' + m.modal + '.open').count()) === 1);
    check(T('20 typed value preserved'),
          (await page.inputValue('#' + m.dupPreserve)) === m.dupPreserveVal,
          await page.inputValue('#' + m.dupPreserve));

    /* 6. Esc + backdrop */
    await page.keyboard.press('Escape');
    await page.waitForTimeout(150);
    check(T('21 Esc closes'), (await page.locator('#' + m.modal + '.open').count()) === 0);
    await page.click('.em-page-head button:has-text("' + m.addBtn + '")');
    await page.waitForTimeout(150);
    await page.mouse.click(8, 8);
    await page.waitForTimeout(150);
    check(T('22 backdrop closes'), (await page.locator('#' + m.modal + '.open').count()) === 0);

    /* 7. deep link */
    await go(m.page + '?edit=' + id);
    await page.waitForTimeout(300);
    check(T('23 ?edit=N opens modal'), (await page.locator('#' + m.modal + '.open').count()) === 1);
    check(T('24 ?edit=N prefilled'), (await page.inputValue('#' + m.fields.name)) === m.renamed,
          await page.inputValue('#' + m.fields.name));

    /* 8. legacy redirects */
    await go(m.legacy + '?id=' + id);
    check(T('25 legacy edit redirect'), urlHas(m.page + '?edit=' + id), page.url());
    if (m.legacyAdd) {
      await go(m.legacyAdd);
      check(T('26 legacy add redirect'), urlHas(m.page) && !urlHas('?'), page.url());
    } else {
      check(T('26 legacy add redirect'), true, 'n/a');
    }
  }

  /* ══ NAS extras ══ */
  await go('nas.php');
  let nasRow = page.locator('#nasTable tbody tr').filter({ hasText: 'ZZ Modal NAS Renamed' });
  check('NAS X1 secret not exposed in row HTML',
        !(await nasRow.first().innerHTML()).includes('TestSecret#1'));
  await clickNav(nasRow.first().locator('.em-ib.power'));
  check('NAS X2 toggle status POST', urlHas('ok=toggled'), page.url());
  await go('nas.php');
  nasRow = page.locator('#nasTable tbody tr').filter({ hasText: 'ZZ Modal NAS Renamed' });
  await clickNav(nasRow.first().locator('.em-ib.del'));
  check('NAS X3 delete', urlHas('ok=deleted'), page.url());
  check('NAS X4 row gone', (await page.locator('#nasTable tbody tr').filter({ hasText: 'ZZ Modal NAS' }).count()) === 0);

  /* ══ OLT extras: delete guard when splitters are attached ══ */
  await go('splitters.php');
  await page.click('.em-page-head button:has-text("Add New Splitter")');
  await page.waitForTimeout(180);
  await page.fill('#f_name', 'ZZ Link SPL');
  const oltOpts = await page.locator('#f_olt_id option').allTextContents();
  check('OLT X1 OLT appears in splitter dropdown', oltOpts.some(t => t.includes('ZZ Modal OLT Renamed')), oltOpts.join('|'));
  const optVal = await page.locator('#f_olt_id option').filter({ hasText: 'ZZ Modal OLT Renamed' }).getAttribute('value');
  await page.selectOption('#f_olt_id', optVal);
  await Promise.all([page.waitForNavigation({ waitUntil: 'load' }), page.click('#splitterSaveBtn')]);
  check('OLT X2 linked splitter created', urlHas('ok=added'), page.url());

  await go('olt.php');
  const oltRow = page.locator('#oltTable tbody tr').filter({ hasText: 'ZZ Modal OLT Renamed' });
  await clickNav(oltRow.first().locator('.em-ib.del'));
  check('OLT X3 delete refused while splitters attached', urlHas('err=inuse'), page.url());
  check('OLT X4 in-use banner', (await page.locator('.em-wrap').textContent()).includes('splitter(s) attached'));

  await go('splitters.php');
  await clickNav(page.locator('#splitterTable tbody tr').filter({ hasText: 'ZZ Link SPL' }).locator('.em-ib.del'));
  check('OLT X5 linked splitter removed', urlHas('ok=deleted'), page.url());

  await go('olt.php');
  await clickNav(page.locator('#oltTable tbody tr').filter({ hasText: 'ZZ Modal OLT Renamed' }).locator('.em-ib.del'));
  check('OLT X6 delete', urlHas('ok=deleted'), page.url());
  check('OLT X7 row gone', (await page.locator('#oltTable tbody tr').filter({ hasText: 'ZZ Modal OLT' }).count()) === 0);

  /* ══ Splitter extras ══ */
  await go('splitters.php');
  const splRow = page.locator('#splitterTable tbody tr').filter({ hasText: 'ZZ Modal SPL Renamed' });
  check('SPL X1 ratio saved', (await splRow.first().textContent()).includes('1:16'));
  await clickNav(splRow.first().locator('.em-ib.del'));
  check('SPL X2 delete', urlHas('ok=deleted'), page.url());
  check('SPL X3 row gone', (await page.locator('#splitterTable tbody tr').filter({ hasText: 'ZZ Modal SPL' }).count()) === 0);

  /* ══ no JS errors ══ */
  check('99 no JS page errors', errs.length === 0, errs.join(' | ') || 'clean');

  await browser.close();
  cleanupFixtures();
  const final = state();
  Object.keys(baseline).forEach(k => {
    check('production count restored: ' + k, final[k] === baseline[k], baseline[k] + ' -> ' + final[k]);
  });
  const pass = results.filter(x => x.ok).length;
  console.log('\n' + pass + '/' + results.length + ' PASS');
  process.exit(pass === results.length ? 0 : 1);
})().catch(e => { console.error('FATAL', e); process.exit(2); });
