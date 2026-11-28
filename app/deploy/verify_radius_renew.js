/* verify_radius_renew.js — end-to-end check of the renewal/RADIUS alignment.
 *
 *   node verify_radius_renew.js
 *
 * First push the CLI fixture bodies (they live in the web-denied deploy/ dir):
 *   bash deploy/push_files.sh deploy/radius_fixture_body.php \
 *        deploy/radius_reset_body.php deploy/radius_state_body.php \
 *        deploy/radius_unit_body.php deploy/radius_cleanup_body.php
 * then: node deploy/verify_radius_renew.js
 * Remove them from the server afterwards.
 *
 * Creates a throwaway superadmin (zzrad_sa / RadTest#2026) and customer
 * (zzrad_probe). Every check runs against that fixture only, and the cleanup
 * body removes it plus every audit row it generated.
 *
 * DB probes run over the same SSH channel used for deployment, so no
 * diagnostic PHP endpoint is ever exposed in the web root.
 */
const { chromium } = require('C:/Users/Anumesh Shrestha/AppData/Local/Temp/pw/node_modules/playwright');
const { execFileSync } = require('child_process');
const fs   = require('fs');
const path = require('path');

const BASE = 'http://127.0.0.1/isp-system';
const HOST = 'ultranet@127.0.0.1';
const KEY  = path.join(process.env.USERPROFILE, '.ssh', 'isp_deploy');
const CUST = 'zzrad_probe';

const results = [];
let n = 0;
function check(name, ok, detail) {
  const label = String(++n).padStart(2, '0') + ' ' + name.replace(/^\d+(?:-\d+)?\s+/, '');
  results.push({ name: label, ok: !!ok, detail: detail === undefined ? '' : String(detail) });
  console.log((ok ? 'PASS  ' : 'FAIL  ') + label + (detail !== undefined ? '  [' + detail + ']' : ''));
}

/* Run a *_body.php file in the app's DB context.
   The fixture bodies are read LOCALLY and streamed as base64 over SSH, so
   production never has to hold a copy of them in the web root. */
const ROOT = 'E:/claude-test/isp-system';
function remotePhp(file) {
  let body = fs.readFileSync(path.join(ROOT, file), 'utf8');
  if (body.startsWith('<?php')) body = body.slice(5);
  const php = 'require "/var/www/html/isp-system/config.php"; ' + body;
  const b64 = Buffer.from(php).toString('base64');
  const cmd = "cd /var/www/html/isp-system && echo 'Enter!@#$' | sudo -S php -r "
            + '\'eval(base64_decode("' + b64 + '"));\' 2>/dev/null';
  return execFileSync('ssh', [
    '-i', KEY, '-o', 'StrictHostKeyChecking=no', '-o', 'ConnectTimeout=15', HOST, cmd
  ], { encoding: 'utf8', stdio: ['ignore', 'pipe', 'pipe'] });
}
function state() {
  const out = remotePhp('deploy/radius_state_body.php').trim();
  const line = out.split('\n').filter(Boolean).pop();
  return JSON.parse(line);
}
function reset() { remotePhp('deploy/radius_reset_body.php'); }

/* Assert the full healthy post-renewal RADIUS state. */
function assertRenewed(tag, s) {
  check(tag + ' customer expiry in future',
        s.customer && s.customer.expiry > new Date().toISOString().slice(0, 10),
        s.customer && s.customer.expiry);
  check(tag + ' blocked cleared', s.customer && String(s.customer.blocked) === '0',
        s.customer && s.customer.blocked);
  check(tag + ' status active', s.customer && s.customer.status === 'active',
        s.customer && s.customer.status);
  check(tag + ' exactly one Expiration row', s.expiration.length === 1, s.expiration.length);
  check(tag + ' Expiration moved into future',
        s.expiration.length === 1 && new Date(s.expiration[0]) > new Date(),
        s.expiration.join('|'));
  check(tag + ' Expiration canonical time',
        s.expiration.length === 1 && /(08:00:00|23:59:59)$/.test(s.expiration[0]),
        s.expiration.join('|'));
  check(tag + ' Auth-Type Reject removed', s.auth_type.length === 0, s.auth_type.join('|'));
}

(async () => {
  const browser = await chromium.launch();
  const ctx = await browser.newContext({ viewport: { width: 1440, height: 950 } });
  const page = await ctx.newPage();
  const errs = [];
  page.on('pageerror', e => { errs.push(e.message); console.log('  PAGEERROR :: ' + page.url() + ' :: ' + e.message); });
  page.on('dialog', d => d.accept());

  /* ── 0. fixture ─────────────────────────────────────────────────────── */
  const fx = remotePhp('deploy/radius_fixture_body.php');
  check('01 fixture created', /fixture customer:/.test(fx) && /fixture admin:/.test(fx));
  let s = state();
  check('02 fixture customer present', !!s.customer);
  check('03 fixture starts expired', s.customer && s.customer.expiry === '2020-01-01', s.customer && s.customer.expiry);
  check('04 fixture starts blocked', s.customer && String(s.customer.blocked) === '1');
  check('05 stale past Expiration seeded',
        s.expiration.length === 1 && /2020/.test(s.expiration[0]), s.expiration.join('|'));
  check('06 Auth-Type Reject seeded', s.auth_type.length === 1 && s.auth_type[0] === 'Reject', s.auth_type.join('|'));

  /* ── login ──────────────────────────────────────────────────────────── */
  await page.goto(BASE + '/index.php', { waitUntil: 'load' });
  await page.fill('input[name="username"]', 'zzrad_sa');
  await page.fill('input[name="password"]', 'RadTest#2026');
  await Promise.all([
    page.waitForNavigation({ waitUntil: 'load' }),
    page.click('button[type="submit"], input[type="submit"]'),
  ]);
  check('07 login', !/index\.php/.test(page.url()), page.url());

  /* ── 1. quick_renew.php ─────────────────────────────────────────────── */
  let r = await page.goto(BASE + '/quick_renew.php', { waitUntil: 'load' });
  check('08 quick_renew.php 200', r.status() === 200, r.status());
  await page.selectOption('select[name="username"]', CUST);
  await page.selectOption('select[name="months"]', '1');
  await page.click('button[name="renew"]');
  await page.waitForLoadState('load');
  check('09 quick_renew shows success',
        (await page.locator('text=Renewal successful!').count()) >= 1);
  s = state();
  assertRenewed('10-17 quick_renew', s);
  check('18 quick_renew created invoice', s.invoices >= 1, s.invoices);

  /* SQL-injection regression: this payload would have matched the fixture
     row under the old unescaped query, and cannot touch any real customer. */
  const inj = await page.evaluate(async (base) => {
    const fd = new FormData();
    fd.append('username', "zzrad_probe' OR username='zzrad_probe");
    fd.append('months', '1');
    fd.append('renew', '');
    fd.append('csrf_token', document.querySelector('input[name="csrf_token"]').value);
    const rs = await fetch(base + '/quick_renew.php', { method: 'POST', body: fd });
    return await rs.text();
  }, BASE);
  check('19 injection payload rejected as unknown user',
        /User not found!/.test(inj) && !/Renewal successful!/.test(inj));
  check('20 injection payload produced no SQL error',
        !/You have an error in your SQL syntax|Fatal error|Warning:/i.test(inj));

  /* ── 2. renew.php ───────────────────────────────────────────────────── */
  reset();
  check('21 reset reproduces stale state',
        state().auth_type.length === 1 && /2020/.test(state().expiration[0]));
  r = await page.goto(BASE + '/renew.php?user=' + CUST, { waitUntil: 'load' });
  check('22 renew.php 200', r.status() === 200, r.status());
  /* The renew form is collapsed behind #btnOpenRenew by default. */
  await page.evaluate(() => { toggleRenewForm(true); document.getElementById('rfMonths').value = '1'; });
  await page.click('button[name="renew"]');
  await page.waitForLoadState('load');
  s = state();
  assertRenewed('23-30 renew.php', s);
  check('31 renew.php rate limit refreshed',
        s.rate_limit.length === 1 && !/^1M\/1M$/.test(s.rate_limit[0]), s.rate_limit.join('|'));

  /* ── 3. cashdesk/renew.php ────────────────────────────────────────────
   * CashDesk has its OWN login (cashdesk/login.php) and uses $_SESSION['admin']
   * rather than the main app's $_SESSION['username']. Keep it in an isolated
   * context so it cannot disturb the main session used by later checks. */
  reset();
  const cdCtx  = await browser.newContext({ viewport: { width: 1200, height: 900 } });
  const cdPage = await cdCtx.newPage();
  await cdPage.goto(BASE + '/cashdesk/login.php', { waitUntil: 'load' });
  await cdPage.fill('input[name="username"]', 'zzrad_sa');
  await cdPage.fill('input[name="password"]', 'RadTest#2026');
  await Promise.all([
    cdPage.waitForNavigation({ waitUntil: 'load' }),
    cdPage.click('button[type="submit"], input[type="submit"]'),
  ]);
  check('cashdesk login', /cashdesk\/index\.php/.test(cdPage.url()), cdPage.url());

  /* cashdesk/renew.php is CSRF-protected now. First prove a tokenless POST is
     refused and writes nothing; then replay with the page's own token. */
  const cdNoCsrf = await cdPage.evaluate(async (base) => {
    const fd = new FormData();
    fd.append('username', 'zzrad_probe');
    fd.append('plan_id', '7');
    fd.append('months', '1');
    fd.append('amount', '1500');
    fd.append('final_amount', '1500');
    fd.append('method', 'cash');
    fd.append('inv_status', 'paid');
    const rs = await fetch(base + '/cashdesk/renew.php', { method: 'POST', body: fd });
    return { status: rs.status, body: await rs.text() };
  }, BASE);
  check('cashdesk renew rejects POST without CSRF token', cdNoCsrf.status === 403, cdNoCsrf.status);
  check('tokenless cashdesk renew answered in JSON',
        /"status":"error"/.test(cdNoCsrf.body) && /token/i.test(cdNoCsrf.body),
        cdNoCsrf.body.slice(0, 120));
  check('tokenless cashdesk renew wrote nothing',
        state().customer.expiry === '2020-01-01', state().customer.expiry);

  const CD_CSRF = await cdPage.evaluate(() => {
    const m = document.documentElement.outerHTML.match(/const CD_CSRF="([a-f0-9]{64})"/);
    return m ? m[1] : '';
  });
  check('CashDesk page exposes the CSRF token', /^[a-f0-9]{64}$/.test(CD_CSRF), CD_CSRF.slice(0, 12));

  const cd = await cdPage.evaluate(async ({ base, tok }) => {
    const fd = new FormData();
    fd.append('csrf_token', tok);
    fd.append('username', 'zzrad_probe');
    fd.append('plan_id', '7');
    fd.append('months', '1');
    fd.append('amount', '1500');
    fd.append('final_amount', '1500');
    fd.append('method', 'cash');
    fd.append('inv_status', 'paid');
    const rs = await fetch(base + '/cashdesk/renew.php', { method: 'POST', body: fd });
    return { status: rs.status, body: await rs.text() };
  }, { base: BASE, tok: CD_CSRF });
  await cdCtx.close();
  let cj = {};
  try { cj = JSON.parse(cd.body); } catch (e) { cj = {}; }
  check('32 cashdesk renew returns success', cd.status === 200 && cj.status === 'success',
        cd.status + ' ' + cd.body.slice(0, 160));
  s = state();
  assertRenewed('33-40 cashdesk', s);

  /* ── 4. user_expiry.php (end-date tab) ──────────────────────────────── */
  reset();
  r = await page.goto(BASE + '/user_expiry.php?user=' + CUST, { waitUntil: 'load' });
  check('user_expiry.php 200', r.status() === 200, r.status());
  const noCsrf = await page.evaluate(async (base) => {
    const fd = new FormData();
    fd.append('save_expiry', '1');
    fd.append('expiry', '2030-01-01');
    const rs = await fetch(base + '/user_expiry.php?user=zzrad_probe', { method: 'POST', body: fd });
    return rs.status;
  }, BASE);
  check('user_expiry rejects POST without CSRF token', noCsrf === 403, noCsrf);
  check('rejected POST wrote nothing to the DB',
        state().customer.expiry === '2020-01-01', state().customer.expiry);
  const future = new Date(Date.now() + 400 * 86400000).toISOString().slice(0, 10);
  await page.fill('input[name="expiry"]', future);
  await page.click('button[type="submit"]');
  await page.waitForLoadState('load');
  s = state();
  assertRenewed('42-49 user_expiry', s);
  check('50 user_expiry keeps 23:59:59 cut-off',
        s.expiration.length === 1 && /23:59:59$/.test(s.expiration[0]), s.expiration.join('|'));

  /* ── 5. helper unit: idempotency ────────────────────────────────────── */
  reset();
  const unitRaw = remotePhp('deploy/radius_unit_body.php').trim();
  let unit = {};
  try { unit = JSON.parse(unitRaw.split('\n').filter(Boolean).pop()); } catch (e) {}
  check('51 helper first call clears the reject', unit.first && unit.first.cleared_reject === 1,
        JSON.stringify(unit.first));
  check('52 helper second call clears nothing', unit.second && unit.second.cleared_reject === 0,
        JSON.stringify(unit.second));
  check('53 helper never duplicates Expiration', unit.expiration_rows === 1, unit.expiration_rows);
  check('54 helper rejects an invalid date', unit.bad && unit.bad.ok === false, JSON.stringify(unit.bad));

  check('55 zero uncaught JS errors', errs.length === 0, errs.join(' | '));

  /* ── 6. cleanup ─────────────────────────────────────────────────────── */
  const clean = remotePhp('deploy/radius_cleanup_body.php');
  check('56 fixture customer removed', /leftover customer rows : 0/.test(clean));
  check('57 fixture radcheck removed', /leftover radcheck rows : 0/.test(clean));
  check('58 fixture invoices removed', /leftover invoice rows  : 0/.test(clean));
  check('59 fixture admin removed', /leftover admin rows    : 0/.test(clean));
  check('60 production customer count back to 7466', /"customers":"7466"/.test(clean),
        (clean.match(/"customers":"\d+"/) || [''])[0]);
  check('61 only the two real admins remain',
        /admin: 5\|superadmin\|superadmin/.test(clean) && /admin: 48\|admin\|manager/.test(clean)
        && !/zzrad_sa/.test(clean));
  console.log('\n' + clean.trim());

  await browser.close();
  const pass = results.filter(x => x.ok).length;
  console.log('\n' + pass + '/' + results.length + ' PASS');
  if (pass !== results.length) {
    console.log('FAILURES:\n' + results.filter(x => !x.ok).map(x => ' - ' + x.name + ' [' + x.detail + ']').join('\n'));
    process.exit(1);
  }
})().catch(e => { console.error('VERIFIER CRASH: ' + (e.stack || e)); process.exit(2); });
