/* verify_ticket_nav.js — current Tickets sidebar group verification.
 *
 *   node deploy/verify_ticket_nav.js
 *
 * Replaces the old hardcoded `tk_check` / 9-ZZTEST-ticket fixture test. It now
 * creates one temporary superadmin, checks the live sidebar structure and
 * active states, then removes the fixture and restores the baseline row counts.
 */
const { chromium } = require('C:/Users/Anumesh Shrestha/AppData/Local/Temp/pw/node_modules/playwright');
const { execFileSync } = require('child_process');
const path = require('path');

const ROOT  = 'E:/claude-test/isp-system';
const BASE  = 'http://127.0.0.1/isp-system';
const RDIR  = '/var/www/html/isp-system';
const HOST  = 'ultranet@127.0.0.1';
const KEY   = path.join(process.env.USERPROFILE, '.ssh', 'isp_deploy');
const SHOTS = path.join(ROOT, 'deploy', 'shots');

const ADMU = 'zznav_sa';
const ADMP = 'NavCheck#2026';

const results = [];
function check(name, ok, detail) {
  results.push({ name, ok: !!ok });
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
function probe(code) { return lastJson(remotePhp('echo json_encode(' + code + '),PHP_EOL;')); }
function state() {
  return lastJson(remotePhp(`
$o=[];
foreach (['admins','tickets','ticket_replies','customers','plans','nas','olts','splitters','branches'] as $t) {
  $o[$t]=(int)$conn->query("SELECT COUNT(*) c FROM $t")->fetch_assoc()['c'];
}
$o['nav_admin']=(int)$conn->query("SELECT COUNT(*) c FROM admins WHERE username='${ADMU}'")->fetch_assoc()['c'];
echo json_encode($o),PHP_EOL;
`));
}
function cleanup() {
  return remotePhp(`
$conn->query("DELETE FROM admins WHERE username='${ADMU}'");
echo "cleaned",PHP_EOL;
`).trim();
}

(async () => {
  const baseline = state();
  const ticketId = probe(`(int)$conn->query("SELECT id FROM tickets ORDER BY id LIMIT 1")->fetch_row()[0]`);
  check('baseline has no stale nav fixture', baseline.nav_admin === 0);
  check('live ticket available for detail navigation', ticketId > 0, 'id=' + ticketId);

  remotePhp(`
$conn->query("DELETE FROM admins WHERE username='${ADMU}'");
$hash=password_hash('${ADMP}',PASSWORD_DEFAULT);
$h=$conn->real_escape_string($hash);
$conn->query("INSERT INTO admins (username,password,role,permissions,branch_id,balance,call_center_enabled)
  VALUES ('${ADMU}','$h','superadmin','{}',NULL,0,0)");
echo "fixture ready",PHP_EOL;
`);
  const fixtureCount = probe(`(int)$conn->query("SELECT COUNT(*) c FROM admins WHERE username='${ADMU}'")->fetch_assoc()['c']`);
  check('fixture superadmin created', fixtureCount === 1);

  let browser = null;
  try {
    browser = await chromium.launch();
    const ctx = await browser.newContext({ viewport: { width: 1500, height: 1300 } });
    const page = await ctx.newPage();
    const pageErrors = [];
    page.on('pageerror', e => pageErrors.push(e.message));
    page.on('dialog', d => d.accept());

    await page.goto(BASE + '/index.php', { waitUntil: 'load' });
    await page.fill('input[name="username"]', ADMU);
    await page.fill('input[name="password"]', ADMP);
    await Promise.all([
      page.waitForNavigation({ waitUntil: 'load' }),
      page.click('button[type="submit"], input[type="submit"]')
    ]);
    check('login succeeds', !page.url().includes('index.php'), page.url());

    const group = page.locator('li.sb-item[data-sb-group="tickets"]');
    check('Tickets is a collapsible group', (await group.count()) === 1);

    const labels = (await group.locator('a.sb-sub-link').allTextContents())
      .map(t => t.replace(/\s+/g, ' ').trim());
    check('ticket sub-links present', labels.length >= 4 && labels.length <= 6, labels.join(' | '));
    check('Ticket Dashboard link', labels.some(t => /Ticket Dashboard/i.test(t)));
    check('Ticket List link', labels.some(t => /Ticket List/i.test(t)));
    check('My Tickets link', labels.some(t => /My Tickets/i.test(t)));
    check('Unassigned link', labels.some(t => /Unassigned/i.test(t)));
    check('Ticket Subjects link', labels.some(t => /Ticket Subjects/i.test(t)));
    check('Add Ticket link', labels.some(t => /Add Ticket/i.test(t)));

    const hrefs = await group.locator('a.sb-sub-link').evaluateAll(a => a.map(x => x.getAttribute('href')));
    check('dashboard href', hrefs.some(h => h.endsWith('/ticket_dashboard.php')));
    check('list href', hrefs.some(h => h.endsWith('/tickets.php')));
    check('my tickets href', hrefs.some(h => h.includes('assignee=me')));
    check('unassigned href', hrefs.some(h => h.includes('assignee=unassigned')));
    check('subjects href', hrefs.some(h => h === '/isp-system/ticket_subjects.php'));
    check('add href', hrefs.some(h => h.endsWith('/ticket_new.php')));

    await page.goto(BASE + '/welcome.php', { waitUntil: 'load' });
    check('collapsed away from tickets',
      !(await page.locator('li.sb-item[data-sb-group="tickets"]')
        .evaluate(e => e.classList.contains('open'))));

    await page.goto(BASE + '/ticket_dashboard.php', { waitUntil: 'load' });
    await page.waitForTimeout(150);
    check('opens on the dashboard',
      await page.locator('li.sb-item[data-sb-group="tickets"]')
        .evaluate(e => e.classList.contains('open')));
    check('dashboard sub-link is active',
      await page.locator('a.sb-sub-link[href="/isp-system/ticket_dashboard.php"]')
        .evaluate(e => e.classList.contains('active')));
    check('dashboard chart canvas rendered', await page.locator('#tkDaily').isVisible());
    await page.screenshot({ path: path.join(SHOTS, 'ticket_nav_dashboard.png'), fullPage: true });

    await page.goto(BASE + '/ticket_view.php?id=' + ticketId, { waitUntil: 'load' });
    check('group stays open on ticket detail',
      await page.locator('li.sb-item[data-sb-group="tickets"]')
        .evaluate(e => e.classList.contains('open')));

    await page.click('a.sb-sub-link[href="/isp-system/tickets.php"]');
    await page.waitForLoadState('load');
    check('ticket list loads', /tickets\.php/.test(page.url()), page.url());
    check('list sub-link active',
      await page.locator('a.sb-sub-link[href="/isp-system/tickets.php"]')
        .evaluate(e => e.classList.contains('active')));
    check('group still open on list',
      await page.locator('li.sb-item[data-sb-group="tickets"]')
        .evaluate(e => e.classList.contains('open')));

    await page.click('a.sb-sub-link[href="/isp-system/ticket_subjects.php"]');
    await page.waitForLoadState('load');
    check('ticket subjects page loads', /ticket_subjects\.php/.test(page.url()), page.url());
    check('subjects sub-link active',
      await page.locator('a.sb-sub-link[href="/isp-system/ticket_subjects.php"]')
        .evaluate(e => e.classList.contains('active')));
    check('group still open on subjects page',
      await page.locator('li.sb-item[data-sb-group="tickets"]')
        .evaluate(e => e.classList.contains('open')));
    check('catalogue table renders', await page.locator('#tsubTable').isVisible());
    await page.screenshot({ path: path.join(SHOTS, 'ticket_nav_subjects.png'), fullPage: true });

    await page.click('a.sb-sub-link[href="/isp-system/ticket_new.php"]');
    await page.waitForLoadState('load');
    check('add ticket page loads', /ticket_new\.php/.test(page.url()), page.url());
    check('add sub-link active',
      await page.locator('a.sb-sub-link[href="/isp-system/ticket_new.php"]')
        .evaluate(e => e.classList.contains('active')));

    check('no uncaught browser errors', pageErrors.length === 0, pageErrors.join(' | ') || 'clean');
  } finally {
    if (browser) await browser.close();
    cleanup();
    const final = state();
    check('fixture admin removed', final.nav_admin === 0);
    check('production row counts unchanged',
      JSON.stringify(final) === JSON.stringify(baseline), JSON.stringify(final));
  }

  const failed = results.filter(r => !r.ok);
  console.log('\n' + (results.length - failed.length) + '/' + results.length + ' PASS');
  if (failed.length) {
    console.log('FAILURES:\n' + failed.map(f => '  ' + f.name).join('\n'));
    process.exitCode = 3;
  }
})().catch(e => { console.error('FATAL', e); process.exit(2); });
