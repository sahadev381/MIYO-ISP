/* verify_ticket_picker.js — regression checks for the New Ticket customer picker.
 *
 *   node deploy/verify_ticket_picker.js
 *
 * Verifies the body-portal fix that stops .ts-card / .table-box from clipping
 * the customer search dropdown, plus the status-pill layout fix. Covers static
 * source guarantees, remote lint/checksums, live geometry, mouse/keyboard
 * selection, shell-scroll anchoring, dark mode, cleanup, and screenshots.
 */
const { chromium } = require('C:/Users/Anumesh Shrestha/AppData/Local/Temp/pw/node_modules/playwright');
const { execFileSync } = require('child_process');
const crypto = require('crypto');
const fs   = require('fs');
const path = require('path');

const ROOT  = 'E:/claude-test/isp-system';
const BASE  = 'http://127.0.0.1/isp-system';
const RDIR  = '/var/www/html/isp-system';
const HOST  = 'ultranet@127.0.0.1';
const KEY   = path.join(process.env.USERPROFILE, '.ssh', 'isp_deploy');
const SHOTS = path.join(ROOT, 'deploy', 'shots');

const ADMU = 'zzpicker_sa';
const ADMP = 'PickerFix#2026';

const results = [];
let n = 0;
function check(name, ok, detail) {
  const label = String(++n).padStart(3, '0') + ' ' + name;
  results.push({ name: label, ok: !!ok });
  console.log((ok ? 'PASS  ' : 'FAIL  ') + label + (detail !== undefined ? '  [' + detail + ']' : ''));
}
const src = f => fs.readFileSync(path.join(ROOT, f), 'utf8');
const strip = s => s.replace(/\/\*[\s\S]*?\*\//g, '').replace(/^\s*\/\/[^\n]*/gm, '');
const has = (s, re) => re.test(s);
const md5 = f => crypto.createHash('md5').update(fs.readFileSync(path.join(ROOT, f))).digest('hex');

/* ── remote helpers ───────────────────────────────────────────────────── */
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
$o['picker_admin']=(int)$conn->query("SELECT COUNT(*) c FROM admins WHERE username='${ADMU}'")->fetch_assoc()['c'];
echo json_encode($o),PHP_EOL;
`));
}
function cleanup() {
  return remotePhp(`
$conn->query("DELETE FROM admins WHERE username='${ADMU}'");
echo "cleaned",PHP_EOL;
`).trim();
}

/* ── A. Static source guarantees ──────────────────────────────────────── */
const add = strip(src('ticket_new.php'));
const ui  = strip(src('includes/ticket_ui.php'));
const resultsRule = (ui.match(/\.ts-results \{([\s\S]*?)\}/) || [])[1] || '';
const resultRule  = (ui.match(/\.ts-result \{([\s\S]*?)\}/) || [])[1] || '';

check('picker portals results to <body>', /document\.body\.appendChild\(results\)/.test(add));
check('portal class is applied', /results\.classList\.add\('tn-portal'\)/.test(add));
check('portal uses fixed positioning', /#tnResults\.tn-portal \{[^}]*position:fixed/s.test(add));
check('portal has high z-index', /z-index:9999/.test(add));
check('portal clears conflicting right offset', /right:auto/.test(add));
check('dropdown is measured from the search field', /anchor\.getBoundingClientRect\(\)/.test(add));
check('open handler positions the dropdown', /function openResults\(\)[\s\S]*?positionResults\(\)/.test(add));
check('resize listener repositions', /window\.addEventListener\('resize', queuePosition\)/.test(add));
check('captured scroll listener repositions', /document\.addEventListener\('scroll', queuePosition/.test(add));
check('app-shell scrollers reposition too', /querySelectorAll\('\.main, \.table-box'\)/.test(add));
check('ResizeObserver watches the anchor', /ResizeObserver\(queuePosition\)/.test(add) && /observe\(anchor\)/.test(add));
check('outside-click logic includes portalled list', /!results\.contains\(e\.target\)/.test(add));
check('focusin closes list when focus leaves picker', /document\.addEventListener\('focusin'/.test(add));
check('result click stops document propagation', /e\.stopPropagation\(\)/.test(add));
check('keyboard handler is bound to the portalled list', /results\.addEventListener\('keydown', pickerKeydown\)/.test(add));
check('aria-expanded is managed', /aria-expanded="false"/.test(add) && /setAttribute\('aria-expanded'/.test(add));
check('results list uses border-box sizing', /box-sizing:border-box/.test(resultsRule));
check('results list hides horizontal overflow', /overflow-x:hidden/.test(resultsRule));
check('result rows use border-box sizing', /box-sizing:border-box/.test(resultRule));
check('secondary text is scoped to the left block', /\.ts-result > div > span \{/.test(ui));
check('status pill is scoped to a direct child', /\.ts-result > \.ts-pill \{/.test(ui));
check('no broad .ts-result span rule remains', !/\.ts-result\s+span\s*\{/.test(ui));

/* ── B. Remote lint + checksums ───────────────────────────────────────── */
const lint = sshCmd(
  'php -l ' + RDIR + '/ticket_new.php && php -l ' + RDIR + '/includes/ticket_ui.php'
);
check('remote PHP lint is clean', (lint.match(/No syntax errors/g) || []).length === 2);

const remoteHashes = {};
sshCmd('md5sum ' + RDIR + '/ticket_new.php ' + RDIR + '/includes/ticket_ui.php')
  .trim().split('\n').forEach(line => {
    const parts = line.trim().split(/\s+/);
    if (parts.length >= 2) remoteHashes[parts[1].replace(RDIR + '/', '')] = parts[0];
  });
check('ticket_new.php matches live MD5', remoteHashes['ticket_new.php'] === md5('ticket_new.php'));
check('includes/ticket_ui.php matches live MD5', remoteHashes['includes/ticket_ui.php'] === md5('includes/ticket_ui.php'));

/* Pick a live search term that returns at least two customers. Prefer the
   term visible in the reported screenshot, then fall back to a common prefix. */
const termInfo = probe(`(function() use ($conn) {
  $terms = ['pnt_', '000960', 'lama'];
  foreach ($terms as $t) {
    $e = $conn->real_escape_string($t);
    $sql = "SELECT COUNT(*) c, SUM(status='blocked') b FROM customers
            WHERE username LIKE '%$e%' OR full_name LIKE '%$e%'
               OR phone LIKE '%$e%' OR email LIKE '%$e%'
               OR address LIKE '%$e%' OR user_code LIKE '%$e%'";
    $r = $conn->query($sql);
    $x = $r ? $r->fetch_assoc() : null;
    if ($x && (int)$x['c'] >= 2) {
      return ['term'=>$t, 'count'=>(int)$x['c'], 'blocked'=>(int)$x['b'], 'source'=>'named'];
    }
  }
  $r = $conn->query("SELECT LEFT(username,3) p, COUNT(*) c, SUM(status='blocked') b
                     FROM customers
                     WHERE username IS NOT NULL AND CHAR_LENGTH(username)>=3
                     GROUP BY LEFT(username,3) HAVING c>=2
                     ORDER BY b DESC, c DESC LIMIT 1");
  $x = $r ? $r->fetch_assoc() : null;
  return $x ? ['term'=>$x['p'], 'count'=>(int)$x['c'], 'blocked'=>(int)$x['b'], 'source'=>'prefix']
            : ['term'=>null, 'count'=>0, 'blocked'=>0, 'source'=>'none'];
})()`);
check('live search term yields multiple customers', !!termInfo.term && termInfo.count >= 2,
  'term=' + termInfo.term + ' count=' + termInfo.count + ' source=' + termInfo.source);
const TERM = termInfo.term || 'pnt_';

/* ── C. Browser geometry + interaction ────────────────────────────────── */
async function snap(page, name) {
  await page.evaluate(() => {
    document.querySelectorAll('*').forEach(el => { if (el.scrollTop > 0) el.scrollTop = 0; });
    window.scrollTo(0, 0);
  });
  await page.waitForTimeout(200);
  await page.screenshot({ path: path.join(SHOTS, name) });
}

async function geometry(page) {
  return page.evaluate(() => {
    const rEl   = document.getElementById('tnResults');
    const iEl   = document.getElementById('tnSearch');
    const card  = document.querySelector('.ts-card');
    const cards = document.querySelectorAll('.ts-card');
    const next  = cards[1] || card;
    const r = rEl.getBoundingClientRect();
    const i = iEl.getBoundingClientRect();
    const c = card.getBoundingClientRect();
    const d = next.getBoundingClientRect();
    const rect = x => ({ x:x.x, y:x.y, w:x.width, h:x.height,
                         top:x.top, right:x.right, bottom:x.bottom, left:x.left });
    const cs = getComputedStyle(rEl);
    const pills = Array.from(rEl.querySelectorAll('.ts-result > .ts-pill'));
    const rows  = Array.from(rEl.querySelectorAll('.ts-result'));
    const hitEl = document.elementFromPoint(r.left + Math.min(20, r.width / 2),
                                            r.top  + Math.min(20, r.height / 2));
    return {
      viewport: { w: window.innerWidth, h: window.innerHeight },
      results: Object.assign(rect(r), {
        parent: rEl.parentElement ? rEl.parentElement.tagName.toLowerCase() : '',
        portal: rEl.classList.contains('tn-portal'),
        display: cs.display, position: cs.position, zIndex: cs.zIndex,
        overflowY: cs.overflowY, overflowX: cs.overflowX,
        visibility: cs.visibility, background: cs.backgroundColor
      }),
      input: rect(i),
      card: rect(c),
      nextCard: rect(d),
      cardBg: getComputedStyle(card).backgroundColor,
      aria: iEl.getAttribute('aria-expanded'),
      bodyDark: document.body.classList.contains('dark'),
      hitInside: !!hitEl && !!hitEl.closest('#tnResults'),
      pills: pills.map(p => {
        const pr = p.getBoundingClientRect();
        const pcs = getComputedStyle(p);
        return Object.assign(rect(pr), {
          text: p.textContent.trim(), display: pcs.display, color: pcs.color
        });
      }),
      rows: rows.map(row => {
        const rr = row.getBoundingClientRect();
        const left = row.children[0] ? row.children[0].getBoundingClientRect() : null;
        const pill = row.children[1] ? row.children[1].getBoundingClientRect() : null;
        return Object.assign(rect(rr), {
          boxSizing: getComputedStyle(row).boxSizing,
          scrollWidth: row.scrollWidth, clientWidth: row.clientWidth,
          leftRight: left ? left.right : null,
          pillLeft: pill ? pill.left : null,
          pillRight: pill ? pill.right : null
        });
      })
    };
  });
}

function login(page, user, pass) {
  return (async () => {
    await page.goto(BASE + '/index.php', { waitUntil: 'load' });
    await page.fill('input[name="username"]', user);
    await page.fill('input[name="password"]', pass);
    await Promise.all([
      page.waitForNavigation({ waitUntil: 'load' }),
      page.click('button[type="submit"], input[type="submit"]')
    ]);
  })();
}

(async () => {
  const baseline = state();
  check('baseline has no stale picker fixture', baseline.picker_admin === 0);

  const denied = await fetch(BASE + '/deploy/verify_tickets.js');
  check('deploy/ remains HTTP 403', denied.status === 403, 'status=' + denied.status);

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
    const ctx = await browser.newContext({ viewport: { width: 1440, height: 1000 } });
    const page = await ctx.newPage();
    const pageErrors = [];
    page.on('pageerror', e => pageErrors.push(e.message));
    page.on('dialog', d => d.accept());

    await login(page, ADMU, ADMP);
    check('superadmin login succeeds', !page.url().includes('index.php'), page.url());

    let resp = await page.goto(BASE + '/ticket_new.php', { waitUntil: 'load' });
    check('New Ticket page returns HTTP 200', resp.status() === 200);
    check('results start closed', (await page.locator('#tnResults.open').count()) === 0);
    check('search starts with aria-expanded=false',
      (await page.locator('#tnSearch').getAttribute('aria-expanded')) === 'false');

    const initialParent = await page.evaluate(() => document.getElementById('tnResults').parentElement.tagName.toLowerCase());
    check('results are portalled to body before search', initialParent === 'body', initialParent);

    await page.fill('#tnSearch', TERM);
    await page.waitForSelector('.ts-result', { timeout: 12000 });
    await page.waitForTimeout(150);
    const g = await geometry(page);

    check('dropdown is visible', g.results.display === 'block' && g.results.visibility === 'visible');
    check('dropdown is fixed and portalled', g.results.position === 'fixed' && g.results.portal && g.results.parent === 'body');
    check('dropdown z-index is 9999', parseInt(g.results.zIndex, 10) === 9999, g.results.zIndex);
    check('dropdown has real height, not a clipped strip', g.results.h >= 80, 'h=' + Math.round(g.results.h));
    check('dropdown fits inside the viewport',
      g.results.top >= -1 && g.results.bottom <= g.viewport.h + 1 && g.results.right <= g.viewport.w + 1);
    check('dropdown is horizontally aligned to the field',
      Math.abs(g.results.left - g.input.left) <= 2 && Math.abs(g.results.w - g.input.w) <= 2,
      'left=' + Math.round(g.results.left) + ' width=' + Math.round(g.results.w));
    const below = Math.abs(g.results.top - (g.input.bottom + 6)) <= 3;
    const above = Math.abs(g.results.bottom - (g.input.top - 6)) <= 3;
    check('dropdown is vertically anchored to the field', below || above,
      'below=' + below + ' above=' + above);
    if (below) {
      check('dropdown extends beyond the clipping card', g.results.bottom > g.card.bottom + 5,
        'results.bottom=' + Math.round(g.results.bottom) + ' card.bottom=' + Math.round(g.card.bottom));
      check('dropdown overlays the next card instead of being cut',
        g.results.bottom > g.nextCard.top + 5,
        'results.bottom=' + Math.round(g.results.bottom) + ' next.top=' + Math.round(g.nextCard.top));
    }
    check('dropdown is the topmost element at its own center', g.hitInside);
    check('dropdown uses the card surface token', g.results.background === g.cardBg,
      g.results.background + ' / ' + g.cardBg);
    check('dropdown scrolls vertically and clips horizontal overflow',
      g.results.overflowY === 'auto' && g.results.overflowX === 'hidden');
    check('search exposes aria-expanded=true', g.aria === 'true', g.aria);
    check('multiple customer rows are rendered', g.rows.length >= 2, 'rows=' + g.rows.length);
    check('every row uses border-box sizing',
      g.rows.length > 0 && g.rows.every(r => r.boxSizing === 'border-box'));
    check('no row overflows horizontally',
      g.rows.length > 0 && g.rows.every(r => r.scrollWidth <= r.clientWidth + 2));
    check('status pills are rendered', g.pills.length >= 2, 'pills=' + g.pills.length);
    /* A flex item's computed display is blockified: the authored inline-flex
       becomes `flex` inside .ts-result. Both mean the pill is not block text. */
    check('status pills are flex, not block text',
      g.pills.length > 0 && g.pills.every(p => p.display === 'flex' || p.display === 'inline-flex'),
      'first=' + (g.pills[0] ? g.pills[0].display : 'none') +
      ' all=' + Array.from(new Set(g.pills.map(p => p.display))).join(','));
    check('status pills are fully inside the dropdown',
      g.pills.length > 0 && g.pills.every(p =>
        p.w > 20 && p.h > 10 && p.text.length > 0 &&
        p.left >= g.results.left - 1 && p.right <= g.results.right + 1),
      'first=' + (g.pills[0] ? g.pills[0].text : 'none'));
    check('secondary text does not overlap the pill',
      g.rows.length > 0 && g.rows.every(r => r.leftRight === null || r.pillLeft === null || r.leftRight <= r.pillLeft + 1));

    await snap(page, 'ticket_picker_fixed.png');

    /* Mouse selection must survive the portal move. */
    await page.locator('.ts-result').first().click();
    check('mouse click closes the dropdown', (await page.locator('#tnResults.open').count()) === 0);
    check('mouse click sets aria-expanded=false',
      (await page.locator('#tnSearch').getAttribute('aria-expanded')) === 'false');
    const mouseId = await page.locator('#tnCustomerId').inputValue();
    check('mouse click links a customer', parseInt(mouseId, 10) > 0, 'id=' + mouseId);
    check('selected customer card is visible', await page.locator('#tnSelected.open').isVisible());
    check('customer context card is visible', await page.locator('#tnContext.open').isVisible());

    /* Keyboard navigation now works even after focus moves into the portal. */
    await page.click('#tnChange');
    await page.fill('#tnSearch', TERM);
    await page.waitForSelector('.ts-result', { timeout: 12000 });
    await page.focus('#tnSearch');
    await page.keyboard.press('ArrowDown');
    await page.keyboard.press('ArrowDown');
    const focusedIndex = await page.evaluate(() =>
      document.activeElement && document.activeElement.dataset
        ? (document.activeElement.dataset.index || null) : null);
    check('second ArrowDown focuses second portalled result', focusedIndex === '1', 'index=' + focusedIndex);
    const expectedId = await page.evaluate(async q => {
      const r = await fetch('search_customers.php?q=' + encodeURIComponent(q), { credentials:'same-origin' });
      const d = await r.json();
      return d[1] ? String(d[1].id) : null;
    }, TERM);
    await page.keyboard.press('Enter');
    const keyboardId = await page.locator('#tnCustomerId').inputValue();
    check('keyboard Enter selects the second result', !!expectedId && keyboardId === expectedId,
      'expected=' + expectedId + ' actual=' + keyboardId);
    check('keyboard selection closes the dropdown', (await page.locator('#tnResults.open').count()) === 0);
    await snap(page, 'ticket_picker_selected.png');

    /* The design-system shell scrolls .main; the fixed list must follow. */
    await page.click('#tnChange');
    await page.fill('#tnSearch', TERM);
    await page.waitForSelector('.ts-result', { timeout: 12000 });
    await page.evaluate(() => { const m = document.querySelector('.main'); if (m) m.scrollTop = 120; });
    await page.waitForTimeout(250);
    const gs = await geometry(page);
    check('dropdown stays in viewport after shell scroll',
      gs.results.top >= -1 && gs.results.bottom <= gs.viewport.h + 1);
    check('dropdown stays horizontally aligned after shell scroll',
      Math.abs(gs.results.left - gs.input.left) <= 2);
    check('dropdown stays vertically anchored after shell scroll',
      Math.abs(gs.results.top - (gs.input.bottom + 6)) <= 3 ||
      Math.abs(gs.results.bottom - (gs.input.top - 6)) <= 3);
    check('dropdown remains topmost after shell scroll', gs.hitInside);
    await page.screenshot({ path: path.join(SHOTS, 'ticket_picker_scrolled.png') });

    /* Dark mode uses tokens on <body>, which the portalled list inherits. */
    await page.evaluate(() => localStorage.setItem('theme', 'dark'));
    await page.goto(BASE + '/ticket_new.php', { waitUntil: 'load' });
    check('dark mode applied to <body>',
      await page.evaluate(() => document.body.classList.contains('dark')));
    await page.fill('#tnSearch', TERM);
    await page.waitForSelector('.ts-result', { timeout: 12000 });
    await page.waitForTimeout(150);
    const gd = await geometry(page);
    check('dark dropdown remains portalled', gd.results.parent === 'body' && gd.results.portal);
    check('dark dropdown inherits card surface token',
      gd.results.background === gd.cardBg && gd.results.background !== 'rgba(0, 0, 0, 0)',
      gd.results.background + ' / ' + gd.cardBg);
    check('dark dropdown still has visible status pills',
      gd.pills.length >= 2 && gd.pills.every(p => p.w > 20 && p.h > 10));
    await snap(page, 'ticket_picker_dark.png');
    await page.evaluate(() => localStorage.removeItem('theme'));
    await page.goto(BASE + '/ticket_new.php', { waitUntil: 'load' });

    /* Outside click and Escape both close the portalled list. */
    await page.fill('#tnSearch', TERM);
    await page.waitForSelector('.ts-result', { timeout: 12000 });
    /* Click an uncovered heading: the open dropdown intentionally covers the
       subject field below it, so Playwright cannot click that field directly. */
    await page.click('h2.ts-title');
    check('outside click closes dropdown', (await page.locator('#tnResults.open').count()) === 0);
    await page.fill('#tnSearch', TERM);
    await page.waitForSelector('.ts-result', { timeout: 12000 });
    await page.focus('#tnSearch');
    await page.keyboard.press('Escape');
    check('Escape closes dropdown', (await page.locator('#tnResults.open').count()) === 0);

    check('no uncaught browser errors', pageErrors.length === 0, pageErrors.join(' | ') || 'clean');
  } finally {
    if (browser) await browser.close();
    cleanup();
    const final = state();
    check('fixture admin removed', final.picker_admin === 0);
    check('production row counts unchanged',
      JSON.stringify(final) === JSON.stringify(baseline),
      JSON.stringify(final));
  }

  const failed = results.filter(r => !r.ok);
  console.log('\n' + (results.length - failed.length) + '/' + results.length + ' PASS');
  if (failed.length) {
    console.log('FAILURES:\n' + failed.map(f => '  ' + f.name).join('\n'));
    process.exitCode = 3;
  }
})().catch(e => { console.error('FATAL', e); process.exit(2); });
