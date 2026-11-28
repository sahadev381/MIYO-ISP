/* verify_security_alignment.js
 *
 *   node deploy/verify_security_alignment.js
 *
 * End-to-end verification of this session's work:
 *   A. CashDesk CSRF (login + renew JSON endpoint)
 *   B. Legacy expire_users.php no longer reachable over HTTP
 *   C. Every remaining expiry writer aligned with includes/radius_renew.php
 *      (grace, inline change expiry, unhold, bulk expiry)
 *
 * DB probes are inline PHP executed over the deployment SSH channel, so no
 * diagnostic PHP file is ever written into the web root. Everything runs
 * against a throwaway superadmin (zzrad_sa) and customer (zzrad_probe), and
 * the final cleanup sweeps every table that can reference them.
 */
const { chromium } = require('C:/Users/Anumesh Shrestha/AppData/Local/Temp/pw/node_modules/playwright');
const { execFileSync } = require('child_process');
const fs   = require('fs');
const path = require('path');

const ROOT = 'E:/claude-test/isp-system';
const BASE = 'http://127.0.0.1/isp-system';
const HOST = 'ultranet@127.0.0.1';
const KEY  = path.join(process.env.USERPROFILE, '.ssh', 'isp_deploy');
const CUST = 'zzrad_probe';
const ADMU = 'zzrad_sa';
const ADMP = 'RadTest#2026';

const results = [];
let n = 0;
function check(name, ok, detail) {
  const label = String(++n).padStart(2, '0') + ' ' + name.replace(/^\d+(?:-\d+)?\s+/, '');
  results.push({ name: label, ok: !!ok, detail: detail === undefined ? '' : String(detail) });
  console.log((ok ? 'PASS  ' : 'FAIL  ') + label + (detail !== undefined ? '  [' + detail + ']' : ''));
}

/* Run arbitrary PHP in the app's DB context, over SSH, as sudo. */
function remotePhp(code) {
  const php = 'require "/var/www/html/isp-system/config.php"; ' + code;
  const b64 = Buffer.from(php).toString('base64');
  const cmd = "cd /var/www/html/isp-system && echo 'Enter!@#$' | sudo -S php -r "
            + '\'eval(base64_decode("' + b64 + '"));\' 2>/dev/null';
  return execFileSync('ssh', [
    '-i', KEY, '-o', 'StrictHostKeyChecking=no', '-o', 'ConnectTimeout=20', HOST, cmd
  ], { encoding: 'utf8', stdio: ['ignore', 'pipe', 'pipe'], maxBuffer: 8 * 1024 * 1024 });
}
function state() {
  const out = remotePhp(PHP.state).trim();
  return JSON.parse(out.split('\n').filter(Boolean).pop());
}
function reset()     { return remotePhp(PHP.reset).trim(); }
function holdSetup() { return remotePhp(PHP.holdSetup).trim(); }
function fixture()   { return remotePhp(PHP.fixture).trim(); }

const OPTIONAL_RESET = `
$cols=[]; $r=$conn->query("SHOW COLUMNS FROM customers");
while($x=$r->fetch_assoc()) $cols[]=$x['Field'];
$optional=['on_hold'=>'0','hold_date'=>'NULL','hold_expiry_snapshot'=>'NULL',
           'grace_used'=>'0','grace_days_given'=>'0','grace_given_at'=>'NULL',
           'grace_expiry_before'=>'NULL'];
$set=[];
foreach($optional as $k=>$v) if(in_array($k,$cols,true)) $set[]="$k=$v";
$extra = $set ? ',' . implode(',', $set) : '';
`;

const PHP = {
  fixture: `
$u='${ADMU}'; $c='${CUST}';
foreach (['radcheck','radreply','invoices','customers'] as $t) {
  $conn->query("DELETE FROM $t WHERE username='$c'");
}
$conn->query("DELETE FROM admins WHERE username='$u'");
$hash = password_hash('${ADMP}', PASSWORD_DEFAULT);
$perms = $conn->real_escape_string(json_encode(['cashdesk'=>1]));
$conn->query("INSERT INTO admins (username,password,role,permissions,branch_id,balance,call_center_enabled)
              VALUES ('$u','" . $conn->real_escape_string($hash) . "','superadmin','$perms',5,100000,0)");
$conn->query("INSERT INTO customers
              (username,password,plan_id,expiry,status,branch_id,blocked,connection_type,portal_enabled)
              VALUES ('$c','probe',7,'2020-01-01','active',5,1,'pppoe',1)");
$conn->query("INSERT INTO radcheck (username,attribute,op,value) VALUES
              ('$c','Cleartext-Password',':=','probe'),
              ('$c','Expiration',':=','01 Jan 2020 08:00:00'),
              ('$c','Auth-Type',':=','Reject')");
$conn->query("INSERT INTO radreply (username,attribute,op,value) VALUES
              ('$c','Mikrotik-Rate-Limit',':=','1M/1M')");
echo 'FIXTURE_OK';
`,

  state: `
$c='${CUST}';
$out=['customer'=>null,'expiration'=>[],'auth_type'=>[],'invoices'=>0,
      'open_sessions'=>0,'user_status'=>0];
$r=$conn->query("SELECT username,expiry,status,blocked,on_hold,grace_used FROM customers WHERE username='$c' LIMIT 1");
if($r) $out['customer']=$r->fetch_assoc();
$r=$conn->query("SELECT value FROM radcheck WHERE username='$c' AND attribute='Expiration'");
if($r) while($x=$r->fetch_assoc()) $out['expiration'][]=$x['value'];
$r=$conn->query("SELECT value FROM radcheck WHERE username='$c' AND attribute='Auth-Type'");
if($r) while($x=$r->fetch_assoc()) $out['auth_type'][]=$x['value'];
$r=$conn->query("SELECT COUNT(*) c FROM invoices WHERE username='$c'");
if($r) $out['invoices']=(int)$r->fetch_assoc()['c'];
$r=$conn->query("SELECT COUNT(*) c FROM radacct WHERE acctstoptime IS NULL");
if($r) $out['open_sessions']=(int)$r->fetch_assoc()['c'];
$r=$conn->query("SELECT COUNT(*) c FROM radcheck WHERE attribute='User-Status'");
if($r) $out['user_status']=(int)$r->fetch_assoc()['c'];
echo json_encode($out);
`,

  reset: `
$c='${CUST}';
` + OPTIONAL_RESET + `
$conn->query("DELETE FROM radcheck WHERE username='$c'");
$conn->query("DELETE FROM radreply WHERE username='$c'");
$conn->query("UPDATE customers SET expiry='2020-01-01',status='active',blocked=1$extra WHERE username='$c'");
$conn->query("INSERT INTO radcheck (username,attribute,op,value) VALUES
              ('$c','Cleartext-Password',':=','probe'),
              ('$c','Expiration',':=','01 Jan 2020 08:00:00'),
              ('$c','Auth-Type',':=','Reject')");
echo 'RESET_OK';
`,

  /* A genuine hold: on_hold=1, far-future expiry, frozen snapshot, and TWO
     Auth-Type rows (one mixed-case) so the old value='Reject' filter can be
     proven insufficient. Snapshot is future so UNHOLD yields a future expiry. */
  holdSetup: `
$c='${CUST}';
$future=date('Y-m-d',strtotime('+30 days'));
$conn->query("DELETE FROM radcheck WHERE username='$c'");
$conn->query("UPDATE customers SET expiry=DATE_ADD(CURDATE(), INTERVAL 10 YEAR),
              status='active', blocked=0, on_hold=1, hold_date=CURDATE(),
              hold_expiry_snapshot='$future', grace_used=0 WHERE username='$c'");
$conn->query("INSERT INTO radcheck (username,attribute,op,value) VALUES
              ('$c','Cleartext-Password',':=','probe'),
              ('$c','Expiration',':=','01 Jan 2020 08:00:00'),
              ('$c','Auth-Type',':=','Reject'),
              ('$c','Auth-Type',':=','reject')");
echo 'HOLD_OK';
`,

  cleanup: `
$c='${CUST}'; $u='${ADMU}';
$tables=$conn->query("SHOW TABLES");
while($tr=$tables->fetch_row()){
  $t=$tr[0];
  $cols=$conn->query("SHOW COLUMNS FROM $t");
  $names=[];
  while($cr=$cols->fetch_assoc()) $names[]=$cr['Field'];
  foreach(['username','admin'] as $col){
    if(!in_array($col,$names,true)) continue;
    $conn->query("DELETE FROM $t WHERE $col IN ('$c','$u')");
  }
}
echo 'leftover customer rows : ' . (int)$conn->query("SELECT COUNT(*) c FROM customers WHERE username='$c'")->fetch_assoc()['c'] . PHP_EOL;
echo 'leftover radcheck rows : ' . (int)$conn->query("SELECT COUNT(*) c FROM radcheck  WHERE username='$c'")->fetch_assoc()['c'] . PHP_EOL;
echo 'leftover invoice rows  : ' . (int)$conn->query("SELECT COUNT(*) c FROM invoices  WHERE username='$c'")->fetch_assoc()['c'] . PHP_EOL;
echo 'leftover admin rows    : ' . (int)$conn->query("SELECT COUNT(*) c FROM admins   WHERE username='$u'")->fetch_assoc()['c'] . PHP_EOL;
echo '--- final production state ---' . PHP_EOL;
$q=$conn->query("SELECT (SELECT COUNT(*) FROM admins) admins,
                        (SELECT COUNT(*) FROM customers) customers,
                        (SELECT COUNT(*) FROM nas) nas,
                        (SELECT COUNT(*) FROM olts) olts,
                        (SELECT COUNT(*) FROM splitters) splitters,
                        (SELECT COUNT(*) FROM branches) branches");
echo json_encode($q->fetch_assoc()) . PHP_EOL;
$a=$conn->query("SELECT id,username,role FROM admins ORDER BY id");
while($x=$a->fetch_assoc()) echo 'admin: ' . $x['id'] . '|' . $x['username'] . '|' . $x['role'] . PHP_EOL;
`
};

/* Assert the canonical healthy post-change RADIUS state. */
function assertAligned(tag, s, timeRe) {
  const today = new Date().toISOString().slice(0, 10);
  check(tag + ' customer expiry in future', s.customer && s.customer.expiry > today,
        s.customer && s.customer.expiry);
  check(tag + ' blocked cleared', s.customer && String(s.customer.blocked) === '0',
        s.customer && s.customer.blocked);
  check(tag + ' status active', s.customer && s.customer.status === 'active',
        s.customer && s.customer.status);
  check(tag + ' exactly one Expiration row', s.expiration.length === 1, s.expiration.length);
  check(tag + ' Expiration moved into future',
        s.expiration.length === 1 && new Date(s.expiration[0]) > new Date(), s.expiration.join('|'));
  check(tag + ' Expiration canonical time',
        s.expiration.length === 1 && timeRe.test(s.expiration[0]), s.expiration.join('|'));
  check(tag + ' every Auth-Type row removed', s.auth_type.length === 0, s.auth_type.join('|'));
}

function src(rel) { return fs.readFileSync(path.join(ROOT, rel), 'utf8'); }

(async () => {
  const browser = await chromium.launch();
  const ctx  = await browser.newContext({ viewport: { width: 1440, height: 950 } });
  const page = await ctx.newPage();
  const errs = [];
  page.on('pageerror', e => { errs.push(e.message); console.log('  PAGEERROR :: ' + page.url() + ' :: ' + e.message); });
  page.on('dialog', d => d.accept());
  const future = new Date(Date.now() + 400 * 86400000).toISOString().slice(0, 10);

  /* ── 0. Static source assertions ────────────────────────────────────── */
  const cdCfg  = src('cashdesk/config.php');
  const cdRen  = src('cashdesk/renew.php');
  const cdIdx  = src('cashdesk/index.php');
  const cdLog  = src('cashdesk/login.php');
  const expU   = src('expire_users.php');
  const uview  = src('user_view.php');
  const bulk   = src('bulk_update.php');

  check('cashdesk/config.php loads shared CSRF helpers', /includes\/csrf\.php/.test(cdCfg));
  check('cashdesk/renew.php verifies token with hash_equals',
        /hash_equals\(\(string\)\$_SESSION\['csrf_token'\]/.test(cdRen));
  check('cashdesk/renew.php answers 403 in JSON', /http_response_code\(403\)/.test(cdRen) && /json_encode/.test(cdRen));
  check('cashdesk/renew.php requires POST', /REQUEST_METHOD'\] !== 'POST'/.test(cdRen));
  check('cashdesk/index.php sends csrf_token', /csrf_token:CD_CSRF/.test(cdIdx));
  check('cashdesk/login.php has token field + soft failure',
        /csrf_field\(\)/.test(cdLog) && /\$csrf_ok/.test(cdLog));
  check('expire_users.php is CLI-only', /PHP_SAPI !== 'cli'/.test(expU));
  check('user_view.php uses the shared RADIUS helper',
        (uview.match(/radius_apply_renewal\(/g) || []).length >= 3,
        (uview.match(/radius_apply_renewal\(/g) || []).length);
  check('user_view.php no longer filters Reject by value',
        !/attribute='Auth-Type' AND value='Reject'/.test(uview));
  check('bulk_update.php clears stale rejects on expiry change',
        /DELETE rc FROM radcheck rc/.test(bulk));
  check('bulk_update.php resets blocked/status on expiry change',
        /UPDATE customers SET status = 'active', blocked = 0/.test(bulk));

  /* ── 1. Fixture ─────────────────────────────────────────────────────── */
  check('fixture created', /FIXTURE_OK/.test(fixture()));
  let s = state();
  check('fixture customer present', !!s.customer);
  check('fixture starts expired', s.customer && s.customer.expiry === '2020-01-01', s.customer && s.customer.expiry);
  check('fixture starts blocked', s.customer && String(s.customer.blocked) === '1');
  check('stale past Expiration seeded',
        s.expiration.length === 1 && /2020/.test(s.expiration[0]), s.expiration.join('|'));
  check('Auth-Type Reject seeded', s.auth_type.length === 1, s.auth_type.join('|'));

  /* ── 2. CashDesk login CSRF ─────────────────────────────────────────── */
  const cdCtx  = await browser.newContext({ viewport: { width: 1200, height: 900 } });
  const cdPage = await cdCtx.newPage();
  cdPage.on('pageerror', e => { errs.push(e.message); });
  let r = await cdPage.goto(BASE + '/cashdesk/login.php', { waitUntil: 'load' });
  check('CashDesk login 200', r.status() === 200, r.status());
  const loginTok = await cdPage.locator('input[name="csrf_token"]').getAttribute('value');
  check('login form carries a 64-hex CSRF token', /^[a-f0-9]{64}$/.test(loginTok || ''), (loginTok || '').slice(0, 12));

  const noLoginTok = await cdPage.evaluate(async (base) => {
    const fd = new FormData();
    fd.append('username', 'zzrad_sa'); fd.append('password', 'RadTest#2026');
    const rs = await fetch(base + '/cashdesk/login.php', { method: 'POST', body: fd });
    return { status: rs.status, body: await rs.text() };
  }, BASE);
  check('login without token is refused', /session expired/i.test(noLoginTok.body), noLoginTok.status);
  check('login without token does not authenticate',
        !/Location: index/i.test(noLoginTok.body) && /csrf_token/.test(noLoginTok.body));

  await cdPage.fill('input[name="username"]', ADMU);
  await cdPage.fill('input[name="password"]', ADMP);
  await Promise.all([
    cdPage.waitForNavigation({ waitUntil: 'load' }),
    cdPage.click('button[type="submit"], input[type="submit"]'),
  ]);
  check('normal CashDesk login still works', /cashdesk\/index\.php/.test(cdPage.url()), cdPage.url());

  /* ── 3. CashDesk renew CSRF ─────────────────────────────────────────── */
  const CD_CSRF = await cdPage.evaluate(() => {
    try { if (typeof CD_CSRF !== 'undefined' && CD_CSRF) return CD_CSRF; } catch (e) {}
    const m = document.documentElement.outerHTML.match(/const CD_CSRF\s*=\s*"([a-f0-9]{64})"/);
    return m ? m[1] : '';
  });
  check('CashDesk index exposes the token to JS', /^[a-f0-9]{64}$/.test(CD_CSRF), CD_CSRF.slice(0, 12));

  const renewPayload = (tok) => ({ tok, base: BASE });
  async function cdPost(tok) {
    return cdPage.evaluate(async ({ tok, base }) => {
      const fd = new FormData();
      if (tok !== null) fd.append('csrf_token', tok);
      fd.append('username', 'zzrad_probe'); fd.append('plan_id', '7');
      fd.append('months', '1'); fd.append('amount', '1500');
      fd.append('final_amount', '1500'); fd.append('method', 'cash');
      fd.append('inv_status', 'paid');
      const rs = await fetch(base + '/cashdesk/renew.php', { method: 'POST', body: fd });
      return { status: rs.status, body: await rs.text() };
    }, { tok, base: BASE });
  }

  const noTok = await cdPost(null);
  check('renew without token -> 403', noTok.status === 403, noTok.status);
  check('renew 403 body is JSON with a token message',
        /"status":"error"/.test(noTok.body) && /token/i.test(noTok.body), noTok.body.slice(0, 120));
  check('renew without token wrote nothing',
        state().customer.expiry === '2020-01-01' && state().invoices === 0);

  const badTok = await cdPost('deadbeef');
  check('renew with wrong token -> 403', badTok.status === 403, badTok.status);
  check('renew with wrong token wrote nothing', state().invoices === 0);

  const getRenew = await cdPage.evaluate(async (base) => {
    const rs = await fetch(base + '/cashdesk/renew.php', { method: 'GET' });
    return { status: rs.status, body: await rs.text() };
  }, BASE);
  check('GET renew.php -> 405', getRenew.status === 405, getRenew.status);

  const goodRenew = await cdPost(CD_CSRF);
  let cj = {}; try { cj = JSON.parse(goodRenew.body); } catch (e) {}
  check('renew with valid token succeeds',
        goodRenew.status === 200 && cj.status === 'success',
        goodRenew.status + ' ' + goodRenew.body.slice(0, 160));
  s = state();
  assertAligned('cashdesk renew', s, /(08:00:00|23:59:59)$/);
  check('cashdesk renew created an invoice', s.invoices >= 1, s.invoices);
  await cdCtx.close();

  /* ── 4. expire_users.php is no longer a drive-by DoS ────────────────── */
  const beforeSessions = state().open_sessions;
  const beforeStatus   = state().user_status;
  /* An empty 404 response makes Chromium reject a top-level navigation with
     net::ERR_HTTP_RESPONSE_CODE_FAILURE, so use the request context instead. */
  const expireResp = await ctx.request.get(BASE + '/expire_users.php');
  r = { status: () => expireResp.status() };
  check('expire_users.php over HTTP -> 404', r.status() === 404, r.status());
  s = state();
  check('expire_users.php left radacct untouched', s.open_sessions === beforeSessions,
        beforeSessions + ' -> ' + s.open_sessions);
  check('expire_users.php left User-Status untouched', s.user_status === beforeStatus,
        beforeStatus + ' -> ' + s.user_status);

  /* ── 5. Main app login + CSRF token ─────────────────────────────────── */
  await page.goto(BASE + '/index.php', { waitUntil: 'load' });
  await page.fill('input[name="username"]', ADMU);
  await page.fill('input[name="password"]', ADMP);
  await Promise.all([
    page.waitForNavigation({ waitUntil: 'load' }),
    page.click('button[type="submit"], input[type="submit"]'),
  ]);
  check('main app login', !/index\.php/.test(page.url()), page.url());

  r = await page.goto(BASE + '/user_view.php?user=' + CUST, { waitUntil: 'load' });
  check('user_view.php 200', r.status() === 200, r.status());
  const MAIN_CSRF = await page.evaluate(() => {
    const el = document.querySelector('input[name="csrf_token"]');
    return el ? el.value : '';
  });
  check('user_view.php exposes a CSRF token', /^[a-f0-9]{64}$/.test(MAIN_CSRF), MAIN_CSRF.slice(0, 12));

  async function postUserView(fields) {
    return page.evaluate(async ({ base, user, fields }) => {
      const fd = new FormData();
      Object.keys(fields).forEach(k => fd.append(k, fields[k]));
      const rs = await fetch(base + '/user_view.php?user=' + user, { method: 'POST', body: fd });
      return { status: rs.status, body: await rs.text() };
    }, { base: BASE, user: CUST, fields });
  }

  /* ── 6. Grace (applyGraceDays) ──────────────────────────────────────── */
  reset();
  let resp = await postUserView({ csrf_token: MAIN_CSRF, grace3: '1' });
  check('grace POST returns 200', resp.status === 200, resp.status);
  s = state();
  assertAligned('grace', s, /23:59:59$/);
  check('grace 3 days from today', s.customer && s.customer.expiry <=
        new Date(Date.now() + 4 * 86400000).toISOString().slice(0, 10), s.customer && s.customer.expiry);

  /* ── 7. Inline change expiry ────────────────────────────────────────── */
  reset();
  resp = await postUserView({ csrf_token: MAIN_CSRF, inline_change_expiry: '1', expiry: future });
  check('inline expiry POST returns 200', resp.status === 200, resp.status);
  s = state();
  assertAligned('inline expiry', s, /23:59:59$/);

  /* ── 8. Grace must refuse a held account ────────────────────────────── */
  check('hold fixture seeded', /HOLD_OK/.test(holdSetup()));
  s = state();
  check('hold has two Auth-Type rows incl. mixed case', s.auth_type.length === 2, s.auth_type.join('|'));
  resp = await postUserView({ csrf_token: MAIN_CSRF, grace3: '1' });
  check('grace on held account is refused', /on hold/i.test(resp.body));
  s = state();
  check('refused grace left the hold intact',
        String(s.customer.on_hold) === '1' && s.auth_type.length === 2, s.auth_type.join('|'));

  /* ── 9. Unhold clears EVERY Auth-Type row ───────────────────────────── */
  holdSetup();
  resp = await postUserView({ csrf_token: MAIN_CSRF, toggle_hold: '1' });
  check('unhold POST returns 200', resp.status === 200, resp.status);
  s = state();
  assertAligned('unhold', s, /08:00:00$/);
  check('unhold clears on_hold flag', s.customer && String(s.customer.on_hold) === '0',
        s.customer && s.customer.on_hold);

  /* ── 10. Bulk expiry change behaves like a bulk renewal ─────────────── */
  reset();
  const bulkPost = (extra) => page.evaluate(async ({ base, user, tok, extra, future }) => {
    const fd = new FormData();
    fd.append('csrf_token', tok);
    fd.append('scope', 'selected');
    fd.append('usernames[]', user);
    fd.append('set_expiry', '1');
    fd.append('expiry_mode', 'set');
    fd.append('expiry_date', future);
    Object.keys(extra).forEach(k => fd.append(k, extra[k]));
    const rs = await fetch(base + '/bulk_update.php', { method: 'POST', body: fd });
    return { status: rs.status, body: await rs.text() };
  }, { base: BASE, user: CUST, tok: MAIN_CSRF, extra, future });

  let b = await bulkPost({});
  let bj = {}; try { bj = JSON.parse(b.body); } catch (e) {}
  check('bulk expiry returns JSON ok', b.status === 200 && bj.status === 'ok',
        b.status + ' ' + b.body.slice(0, 160));
  s = state();
  assertAligned('bulk expiry', s, /08:00:00$/);

  /* Explicit status in the same request must still win (block ordering). */
  reset();
  b = await bulkPost({ set_status: '1', status: 'inactive' });
  bj = {}; try { bj = JSON.parse(b.body); } catch (e) {}
  check('bulk expiry + inactive still returns ok', b.status === 200 && bj.status === 'ok', b.body.slice(0, 120));
  s = state();
  check('explicit inactive wins over the renewal reset',
        s.customer.status === 'inactive' && String(s.customer.blocked) === '1',
        s.customer.status + '/' + s.customer.blocked);
  check('explicit inactive re-adds exactly one Reject',
        s.auth_type.length === 1 && s.auth_type[0] === 'Reject', s.auth_type.join('|'));

  /* Held customers are deliberately excluded from the renewal reset. */
  holdSetup();
  b = await bulkPost({});
  s = state();
  check('bulk expiry leaves a held account rejected',
        String(s.customer.on_hold) === '1' && s.auth_type.length === 2, s.auth_type.join('|'));

  check('zero uncaught JS errors', errs.length === 0, errs.join(' | '));

  /* ── 11. Cleanup + final production state ──────────────────────────── */
  const clean = remotePhp(PHP.cleanup);
  check('fixture customer removed', /leftover customer rows : 0/.test(clean));
  check('fixture radcheck removed', /leftover radcheck rows : 0/.test(clean));
  check('fixture invoices removed', /leftover invoice rows  : 0/.test(clean));
  check('fixture admin removed', /leftover admin rows    : 0/.test(clean));
  check('production counts unchanged',
        /"admins":"2"/.test(clean) && /"customers":"7466"/.test(clean) &&
        /"nas":"1"/.test(clean) && /"branches":"28"/.test(clean),
        (clean.match(/"customers":"\d+"/) || [''])[0]);
  check('only the two real admins remain',
        /admin: 5\|superadmin\|superadmin/.test(clean) &&
        /admin: 48\|admin\|manager/.test(clean) && !/zzrad_sa/.test(clean));
  console.log('\n' + clean.trim());

  await browser.close();
  const pass = results.filter(x => x.ok).length;
  console.log('\n' + pass + '/' + results.length + ' PASS');
  if (pass !== results.length) {
    console.log('FAILURES:\n' + results.filter(x => !x.ok)
      .map(x => ' - ' + x.name + ' [' + x.detail + ']').join('\n'));
    process.exit(1);
  }
})().catch(e => { console.error('VERIFIER CRASH: ' + (e.stack || e)); process.exit(2); });
