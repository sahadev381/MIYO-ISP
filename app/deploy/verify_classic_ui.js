/* verify_classic_ui.js — Phase 1 of the unified classic responsive UI.
 *
 *   node deploy/verify_classic_ui.js
 *
 * Phase 1 is deliberately CSS-only: ONE new stylesheet (assets/css/ds/classic.css)
 * plus ONE <link> in includes/header.php. This verifier proves:
 *   A. the stylesheet's token / flattening / container / responsive guarantees
 *   B. the header link is single, last, and removable
 *   C. live deployment: lint, checksums, HTTP delivery, nothing else touched
 *   D. computed styles on representative pages, light + dark, 4 device widths
 *   E. interaction regressions (modals, tables, buttons) and console errors
 *   F. rollback really is one link, and production data is untouched
 *
 * Creates one throwaway superadmin and deletes it in `finally`.
 */
const { chromium } = require('C:/Users/Anumesh Shrestha/AppData/Local/Temp/pw2/node_modules/playwright-core');
const { execFileSync } = require('child_process');
const crypto = require('crypto');
const fs   = require('fs');
const path = require('path');

const ROOT   = 'E:/claude-test/isp-system';
const BASE   = 'http://127.0.0.1/isp-system';
const RDIR   = '/var/www/html/isp-system';
const HOST   = 'ultranet@127.0.0.1';
const KEY    = path.join(process.env.USERPROFILE, '.ssh', 'isp_deploy');
const CHROME = 'C:/Program Files/Google/Chrome/Application/chrome.exe';
const SHOTS  = path.join(ROOT, 'deploy', 'shots');

const ADMU = 'zzclassic_sa';
const ADMP = 'ClassicUI#2026';

const NAVY = '#1e4e8c';
const NAVY_RGB = 'rgb(30, 78, 140)';

/* Representative pages: dashboard, list+table, modal CRUD, form, detail,
   network, ticketing, settings — one from every shell family. */
const PAGES = [
  'welcome.php', 'users.php', 'plans.php', 'branches.php',
  'nas.php', 'splitters.php', 'olt.php', 'tickets.php',
  'ticket_new.php', 'ticket_subjects.php', 'fup_test.php',
  'admin.php', 'roles.php', 'customer_types.php', 'module_settings.php'
];

/* Files Phase 1 must NOT have modified. */
const UNTOUCHED = [
  'assets/css/ds/tokens.css', 'assets/css/ds/base.css',
  'assets/css/ds/shell.css', 'assets/css/ds/layout.css',
  'assets/css/ds/components.css', 'assets/css/ds/utilities.css',
  'assets/css/ds/skin.css', 'assets/css/theme.css',
  'assets/css/forms.css', 'assets/css/media.css',
  'includes/footer.php', 'includes/sidebar.php',
  'includes/topbar.php', 'index.php'
];

const results = [];
let n = 0;
function check(name, ok, detail) {
  const label = String(++n).padStart(3, '0') + ' ' + name;
  results.push({ name: label, ok: !!ok });
  console.log((ok ? 'PASS  ' : 'FAIL  ') + label + (detail !== undefined ? '  [' + detail + ']' : ''));
}
const src   = f => fs.readFileSync(path.join(ROOT, f), 'utf8');
const strip = s => s.replace(/\/\*[\s\S]*?\*\//g, '').replace(/^\s*\/\/[^\n]*/gm, '');
const has   = (s, re) => re.test(s);
const md5   = f => crypto.createHash('md5').update(fs.readFileSync(path.join(ROOT, f))).digest('hex');

/* WCAG relative luminance / contrast from a computed rgb() string. */
function luminance(rgb) {
  const m = String(rgb).match(/[\d.]+/g);
  if (!m || m.length < 3) return null;
  const c = m.slice(0, 3).map(Number).map(v => {
    const s = v / 255;
    return s <= 0.03928 ? s / 12.92 : Math.pow((s + 0.055) / 1.055, 2.4);
  });
  return 0.2126 * c[0] + 0.7152 * c[1] + 0.0722 * c[2];
}
function contrast(a, b) {
  const x = luminance(a), y = luminance(b);
  if (x === null || y === null) return null;
  return (Math.max(x, y) + 0.05) / (Math.min(x, y) + 0.05);
}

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
foreach (['admins','tickets','ticket_replies','customers','plans','nas','olts','splitters','branches','ticket_subjects'] as $t) {
  $o[$t]=(int)$conn->query("SELECT COUNT(*) c FROM $t")->fetch_assoc()['c'];
}
$o['fixture']=(int)$conn->query("SELECT COUNT(*) c FROM admins WHERE username='${ADMU}'")->fetch_assoc()['c'];
echo json_encode($o),PHP_EOL;
`));
}
function cleanup() {
  return remotePhp(`$conn->query("DELETE FROM admins WHERE username='${ADMU}'"); echo "cleaned",PHP_EOL;`).trim();
}

/* ── browser style probe ──────────────────────────────────────────────── */
function styleProbe() {
  const cs = el => el ? getComputedStyle(el) : null;
  const q  = s => document.querySelector(s);
  /* Read tokens from <body>, not <html>: body.dark re-declares them there, so
     documentElement would keep reporting the light :root values in dark mode. */
  const root    = getComputedStyle(document.body);
  const main    = q('.main');
  const layout  = q('.layout');
  const card    = q('.ds-card, .card, .table-box, .em-card, .ts-card, .ft-card, .panel, .box');
  const th      = q('table th');
  const btn     = q('.btn-primary, .ds-btn--primary, .ts-btn--primary');
  const side    = q('.novsidebar');
  const top     = q('.maintopbar');
  const wrapper = main
    ? Array.from(main.children).find(c => c.matches(
        '.ds-page,.table-box,.em-wrap,.ts-wrap,.ft-wrap,.edit-container,.cards,[style*="max-width"]'))
    : null;

  let applied = false;
  try {
    for (const sh of document.styleSheets) {
      if (sh.href && sh.href.indexOf('classic.css') !== -1) applied = sh.cssRules.length > 0;
    }
  } catch (e) { applied = false; }

  return {
    brand:        root.getPropertyValue('--ds-brand').trim(),
    brandHover:   root.getPropertyValue('--ds-brand-hover').trim(),
    radius:       root.getPropertyValue('--ds-radius').trim(),
    contentMax:   root.getPropertyValue('--ds-content-max').trim(),
    canvas:       root.getPropertyValue('--ds-canvas').trim(),
    surface:      root.getPropertyValue('--ds-surface').trim(),
    blur:         root.getPropertyValue('--ds-blur').trim(),
    mesh:         root.getPropertyValue('--ds-grad-mesh').trim(),
    sheen:        root.getPropertyValue('--ds-grad-sheen').trim(),
    layoutBgImg:  layout ? cs(layout).backgroundImage : 'MISSING',
    layoutBgCol:  layout ? cs(layout).backgroundColor : 'MISSING',
    mainBg:       main   ? cs(main).backgroundColor : 'MISSING',
    mainPadL:     main   ? cs(main).paddingLeft : 'MISSING',
    mainPadT:     main   ? cs(main).paddingTop : 'MISSING',
    sideBlur:     side   ? (cs(side).backdropFilter || cs(side).webkitBackdropFilter) : 'MISSING',
    topBlur:      top    ? (cs(top).backdropFilter  || cs(top).webkitBackdropFilter)  : 'MISSING',
    cardBgImg:    card   ? cs(card).backgroundImage : 'MISSING',
    cardBgCol:    card   ? cs(card).backgroundColor : 'MISSING',
    cardRadius:   card   ? cs(card).borderTopLeftRadius : 'MISSING',
    thBgImg:      th     ? cs(th).backgroundImage : 'MISSING',
    thBgCol:      th     ? cs(th).backgroundColor : 'MISSING',
    btnBg:        btn    ? cs(btn).backgroundColor : 'MISSING',
    btnColor:     btn    ? cs(btn).color : 'MISSING',
    wrapperMax:   wrapper ? cs(wrapper).maxWidth : 'MISSING',
    wrapperClass: wrapper ? wrapper.className : 'MISSING',
    linkCount:    document.querySelectorAll('link[href*="classic.css"]').length,
    applied,
    dark:         document.body.classList.contains('dark'),
    overflow:     document.documentElement.scrollWidth - document.documentElement.clientWidth,
    docW:         document.documentElement.clientWidth
  };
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

/* ══════════════════════════════════════════════════════════════════════
   A. Static guarantees — classic.css
   ══════════════════════════════════════════════════════════════════════ */
const css  = src('assets/css/ds/classic.css');
const cssS = strip(css);

check('classic.css carries the Phase 1 marker', has(css, /ISP_CLASSIC_V1/));
check('stylesheet documents the one-link rollback', has(css, /Rollback: remove the single <link>/));
check('stylesheet documents Classic Navy brand', has(css, /Classic Navy #1E4E8C/i));

let depth = 0, minDepth = 0;
for (const c of cssS) { if (c === '{') depth++; if (c === '}') { depth--; if (depth < minDepth) minDepth = depth; } }
check('CSS braces are balanced', depth === 0 && minDepth === 0, 'depth=' + depth);
check('no oklch colours leak into the classic layer', !has(css, /oklch\(/));
check('no legacy vivid indigo/violet/magenta hex', !has(css, /#(7c3aed|6366f1|8b5cf6|ec4899|2563eb|1d4ed8)/i));

/* Light tokens */
const rootBlock = (css.match(/:root \{([\s\S]*?)\}/) || [])[1] || '';
const darkBlock = (css.match(/body\.dark,\s*html\[data-ds-theme="dark"\] \{([\s\S]*?)\}/) || [])[1] || '';
const tok = (block, name) => {
  const m = block.match(new RegExp('--' + name + ':\\s*([^;]+);'));
  return m ? m[1].trim() : '';
};
check('light brand is Classic Navy', tok(rootBlock, 'ds-brand') === NAVY, tok(rootBlock, 'ds-brand'));
check('light brand hover is a darker navy', tok(rootBlock, 'ds-brand-hover') === '#153c6e');
check('light brand soft tint is navy-tinted', tok(rootBlock, 'ds-brand-soft') === '#eaf1f9');
check('light canvas is a neutral cool grey', tok(rootBlock, 'ds-canvas') === '#f3f6fa');
check('light surface is plain white', tok(rootBlock, 'ds-surface') === '#ffffff');
check('light line is a neutral grey', tok(rootBlock, 'ds-line') === '#dce3ec');
check('light ink is dark navy-grey', tok(rootBlock, 'ds-ink') === '#16233a');
check('one radius scale (8px)', tok(rootBlock, 'ds-radius') === '8px');
check('one content max width (1600px)', tok(rootBlock, 'ds-content-max') === '1600px');
check('content padding is fluid', /clamp\(/.test(tok(rootBlock, 'ds-content-pad')));
check('light declares color-scheme light', /color-scheme:\s*light/.test(rootBlock));

/* Flattening */
const flat = s => /linear-gradient\([^)]*#([0-9a-f]{6})[^)]*#\1[^)]*\)/i.test(s);
check('brand gradient is flattened to one colour', flat(tok(rootBlock, 'ds-grad-brand')));
check('soft gradient is flattened to one colour', flat(tok(rootBlock, 'ds-grad-brand-soft')));
check('table-head gradient is flattened', flat(tok(rootBlock, 'ds-grad-table-head')));
check('mesh backdrop is disabled', tok(rootBlock, 'ds-grad-mesh') === 'none');
check('sheen is disabled', tok(rootBlock, 'ds-grad-sheen') === 'none');
check('table head sheen is disabled', tok(rootBlock, 'ds-table-head-sheen') === 'none');
check('glass blur is zero', tok(rootBlock, 'ds-blur') === '0px');
check('all six glow tokens are transparent',
  [/--ds-glow:\s*0 0 0 0 transparent/, /--ds-glow-violet:\s*0 0 0 0 transparent/,
   /--ds-glow-cyan:\s*0 0 0 0 transparent/, /--ds-glow-mint:\s*0 0 0 0 transparent/,
   /--ds-glow-amber:\s*0 0 0 0 transparent/, /--ds-glow-rose:\s*0 0 0 0 transparent/
  ].every(re => has(rootBlock, re)));

/* Dark tokens */
check('dark selector supports body.dark and html[data-ds-theme]', darkBlock.length > 0);
check('dark brand is a light navy blue', tok(darkBlock, 'ds-brand') === '#7fb0ee');
check('dark canvas is a deep slate', tok(darkBlock, 'ds-canvas') === '#0f1721');
check('dark surface is a lifted slate', tok(darkBlock, 'ds-surface') === '#18232f');
check('dark ink is light', tok(darkBlock, 'ds-ink') === '#e9eff7');
check('dark declares color-scheme dark', /color-scheme:\s*dark/.test(darkBlock));
check('dark disables the mesh too', tok(darkBlock, 'ds-grad-mesh') === 'none');
check('dark glows are transparent', /--ds-glow:\s*0 0 0 0 transparent/.test(darkBlock));

/* Flattened rules */
check('.layout mesh is removed with !important', has(cssS, /body \.layout \{[^}]*background-image: none !important/));
check('sidebar/topbar blur is removed', has(cssS, /backdrop-filter: none !important/));
check('cards are opaque flat surfaces', has(cssS, /body \.ds-card,[\s\S]*?background: var\(--ds-surface\) !important/));
check('card sheen pseudo-element is hidden', has(cssS, /\.ds-card::after,[\s\S]*?display: none !important/));
check('card hover lift is removed', has(cssS, /\.card:hover \{ transform: none !important/));
check('KPI stat variants collapse to one accent', has(cssS, /--ds-stat-accent: var\(--ds-brand\) !important/));
check('legacy card colour cycle collapses to brand', has(cssS, /--card-accent: var\(--ds-brand\) !important/));
check('KPI rails use one brand colour', has(cssS, /\.ds-stat::before,[\s\S]*?background: var\(--ds-brand\) !important/));
check('legacy icon tiles use brand soft tint', has(cssS, /\.card-icon,[\s\S]*?background: var\(--ds-brand-soft\) !important/));
check('shared entity modal panel is flattened', has(cssS, /body \.em-modal-box \{[\s\S]*?--ds-surface\) !important/));
check('shared entity modal uses the 8px radius', has(cssS, /body \.em-modal-box \{[\s\S]*?border-radius: var\(--ds-radius\) !important/));
check('entity modal head/foot use the neutral line', has(cssS, /body \.em-modal-head \{[\s\S]*?border-bottom: 1px solid var\(--ds-line\)/));
check('entity modal head gradient is removed', has(cssS, /body \.em-modal-head \{[\s\S]*?background-image: none !important/));
check('primary button label follows --ds-brand-ink', has(cssS, /color: var\(--ds-brand-ink\) !important/));
check('light --ds-brand-ink is white', tok(rootBlock, 'ds-brand-ink') === '#ffffff');
check('dark --ds-brand-ink is dark', tok(darkBlock, 'ds-brand-ink') === '#0f1721');

/* One container */
const containerFamilies = ['.ds-page', '.table-box', '.em-wrap', '.ts-wrap',
  '.ft-wrap', '.edit-container', '.cards'];
check('one container rule covers all page families',
  containerFamilies.every(c => cssS.includes('body .main > ' + c + ',')),
  containerFamilies.filter(c => !cssS.includes('body .main > ' + c + ',')).join('|') || 'all');
check('inline 1300px wrappers are normalised', has(cssS, /\[style\*="max-width:1300px"\]/));
check('inline 1240px wrappers are normalised', has(cssS, /\[style\*="max-width:1240px"\]/));
check('container uses the shared max-width token', has(cssS, /max-width: var\(--ds-content-max\) !important/));
check('container is centred', has(cssS, /margin-left: auto !important/) && has(cssS, /margin-right: auto !important/));

/* One table / button / input */
check('table heads lose gradient fills', has(cssS, /body table th,[\s\S]*?background-image: none !important/));
check('table heads use uppercase labels', has(cssS, /text-transform: uppercase !important/));
check('tables are horizontally scrollable in their box', has(cssS, /body \.table-box \{ overflow-x: auto; overflow-y: hidden; \}/));
check('primary buttons use the single brand', has(cssS, /\.btn-primary,[\s\S]*?background: var\(--ds-brand\) !important/));
check('primary buttons stay navy on hover', has(cssS, /\.btn-primary:hover[\s\S]{0,220}background: var\(--ds-brand-hover\) !important/));
check('inputs use tokens for border, surface and ink', has(cssS, /body input\[type="text"\],[\s\S]*?--ds-surface\) !important/));
check('focus ring uses the brand', has(cssS, /:focus-visible \{ outline: 2px solid var\(--ds-brand\)/));

/* Responsive */
check('laptop breakpoint at 1200px', has(cssS, /@media \(max-width: 1200px\)/));
check('tablet breakpoint at 900px', has(cssS, /@media \(max-width: 900px\)/));
check('phone breakpoint at 600px', has(cssS, /@media \(max-width: 600px\)/));
check('tablet collapses two-column grids', has(cssS, /\.ts-two-col,[\s\S]{0,120}grid-template-columns: 1fr !important/));
check('phone uses 44px touch targets', has(cssS, /min-height: 44px !important/));
check('phone keeps a scrollable minimum table width', has(cssS, /body table \{ min-width: 640px; \}/));
check('phone sticks the first table column', has(cssS, /tbody td:first-child \{ position: sticky/));
check('coarse pointers get 44px targets', has(cssS, /@media \(pointer: coarse\)/));
check('iOS zoom-on-focus is prevented', has(cssS, /font-size: 16px;/));
check('safe-area insets are respected', has(cssS, /env\(safe-area-inset-left\)/));
check('reduced motion is honoured', has(cssS, /@media \(prefers-reduced-motion: reduce\)/));
check('print removes the shell', has(cssS, /@media print/));

/* ══════════════════════════════════════════════════════════════════════
   B. Static guarantees — header.php
   ══════════════════════════════════════════════════════════════════════ */
const hdr = src('includes/header.php');
const links = [...hdr.matchAll(/<link rel="stylesheet" href="([^"]+)"/g)].map(m => m[1]);
const classicIdx = links.findIndex(l => l.includes('classic.css'));
const skinIdx    = links.findIndex(l => l.includes('skin.css'));

check('header has exactly one classic.css link', links.filter(l => l.includes('classic.css')).length === 1);
check('classic.css is the LAST stylesheet', classicIdx === links.length - 1, 'idx=' + classicIdx + '/' + (links.length - 1));
check('classic.css loads after skin.css', classicIdx > skinIdx && skinIdx !== -1);
check('classic.css link is cache-busted', /classic\.css\?v=1/.test(hdr));
check('classic.css uses the app-absolute path', has(hdr, /href="\/isp-system\/assets\/css\/ds\/classic\.css/));
check('header documents single-link rollback', has(hdr, /Removing this one link rolls the whole classic theme back/));
check('all ten original DS stylesheets remain',
  ['theme.css', 'forms.css', 'media.css', 'tokens.css', 'base.css', 'shell.css', 'layout.css',
   'components.css', 'utilities.css', 'skin.css'].every(f => links.some(l => l.endsWith(f))));
check('no other PHP file links classic.css', !fs.readdirSync(ROOT)
  .filter(f => f.endsWith('.php') && f !== 'index.php')
  .some(f => /classic\.css/.test(fs.readFileSync(path.join(ROOT, f), 'utf8'))));
check('anti-FOUC pre-paint script is intact', has(hdr, /sb-pre-icons/) && has(hdr, /data-ds-theme/));

/* ══════════════════════════════════════════════════════════════════════
   C. Live deployment
   ══════════════════════════════════════════════════════════════════════ */
const lint = sshCmd('php -l ' + RDIR + '/includes/header.php');
check('remote PHP lint is clean', /No syntax errors/.test(lint));

const remoteHashes = {};
sshCmd('md5sum ' + [ 'includes/header.php', 'assets/css/ds/classic.css' ].concat(UNTOUCHED)
  .map(f => RDIR + '/' + f).join(' '))
  .trim().split('\n').forEach(line => {
    const parts = line.trim().split(/\s+/);
    if (parts.length >= 2) remoteHashes[parts[1].replace(RDIR + '/', '')] = parts[0];
  });

check('live header.php matches local byte-for-byte', remoteHashes['includes/header.php'] === md5('includes/header.php'));
check('live classic.css matches local byte-for-byte', remoteHashes['assets/css/ds/classic.css'] === md5('assets/css/ds/classic.css'));
check('classic.css is a substantial single layer', fs.statSync(path.join(ROOT, 'assets/css/ds/classic.css')).size > 20000);
UNTOUCHED.forEach(f => {
  check('untouched: ' + f, remoteHashes[f] === md5(f));
});

(async () => {
  const baseline = state();
  check('baseline has no stale classic fixture', baseline.fixture === 0);

  const denied = await fetch(BASE + '/deploy/verify_tickets.js');
  check('deploy/ remains HTTP 403', denied.status === 403, 'status=' + denied.status);

  const cssResp = await fetch(BASE + '/assets/css/ds/classic.css?v=1');
  const cssBody = await cssResp.text();
  check('classic.css is served over HTTP 200', cssResp.status === 200, 'status=' + cssResp.status);
  check('classic.css is served as text/css', (cssResp.headers.get('content-type') || '').includes('text/css'));
  check('served CSS contains the Phase 1 marker', cssBody.includes('ISP_CLASSIC_V1'));
  check('served CSS contains the navy brand', cssBody.includes(NAVY));
  check('served CSS size matches local', Buffer.byteLength(cssBody) === fs.statSync(path.join(ROOT, 'assets/css/ds/classic.css')).size);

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
  const pageErrors = [];
  const probes = {};

  try {
    browser = await chromium.launch({ executablePath: CHROME, headless: true });
    const ctx  = await browser.newContext({ viewport: { width: 1440, height: 1000 }, deviceScaleFactor: 1 });
    const page = await ctx.newPage();
    page.setDefaultTimeout(30000);
    page.on('pageerror', e => pageErrors.push(e.message));
    page.on('dialog', d => d.accept());

    await login(page, ADMU, ADMP);
    check('superadmin login succeeds', !page.url().includes('index.php'), page.url());

    /* ── D1. Every representative page, light, desktop ───────────────── */
    for (const p of PAGES) {
      let resp;
      try { resp = await page.goto(BASE + '/' + p, { waitUntil: 'load' }); }
      catch (e) { check('load ' + p, false, e.message.slice(0, 80)); continue; }
      check('HTTP 200 ' + p, resp && resp.status() === 200, resp ? 'status=' + resp.status() : 'no response');
      if (!resp || resp.status() !== 200) continue;

      const s = await page.evaluate(styleProbe);
      probes[p] = s;
      check('classic.css linked + applied ' + p, s.linkCount === 1 && s.applied);
      check('navy brand token ' + p, s.brand === NAVY, s.brand);
      check('8px radius token ' + p, s.radius === '8px', s.radius);
      check('1600px container token ' + p, s.contentMax === '1600px', s.contentMax);
      check('no mesh on .layout ' + p, s.layoutBgImg === 'none', s.layoutBgImg);
      check('no table-head gradient ' + p, s.thBgImg === 'none' || s.thBgImg === 'MISSING', s.thBgImg);
      check('no gradient on cards ' + p, s.cardBgImg === 'none' || s.cardBgImg === 'MISSING', s.cardBgImg);
      check('no glass blur on sidebar ' + p,
        s.sideBlur === 'none' || s.sideBlur === '' || s.sideBlur === 'MISSING', s.sideBlur);
      check('no horizontal document overflow ' + p, s.overflow <= 2, 'overflow=' + s.overflow);
    }

    const loaded = Object.keys(probes);
    check('all representative pages loaded', loaded.length === PAGES.length, loaded.length + '/' + PAGES.length);

    /* One container, one padding, one surface across every page */
    const pads = [...new Set(loaded.map(p => probes[p].mainPadL).filter(v => v !== 'MISSING'))];
    check('one shared .main padding across all pages', pads.length === 1, pads.join('|'));
    const canvases = [...new Set(loaded.map(p => probes[p].mainBg))];
    check('one shared .main background across all pages', canvases.length === 1, canvases.join('|'));
    const wrappers = [...new Set(loaded.map(p => probes[p].wrapperMax).filter(v => v !== 'MISSING'))];
    check('one shared container width across all pages', wrappers.length <= 1, wrappers.join('|'));
    if (wrappers.length === 1) check('container width equals the 1600px token', wrappers[0] === '1600px', wrappers[0]);

    /* Primary button colour on pages that have one */
    const btnPages = loaded.filter(p => probes[p].btnBg !== 'MISSING');
    check('primary buttons exist on representative pages', btnPages.length >= 3, 'count=' + btnPages.length);
    const btnColours = [...new Set(btnPages.map(p => probes[p].btnBg))];
    check('all primary buttons are the same navy', btnColours.length === 1 && btnColours[0] === NAVY_RGB,
      btnColours.join('|'));
    const lightContrast = contrast(probes['plans.php'].btnBg, probes['plans.php'].btnColor);
    check('light primary button meets WCAG AA 4.5:1',
      lightContrast !== null && lightContrast >= 4.5,
      lightContrast === null ? 'n/a' : lightContrast.toFixed(2) + ':1');

    /* ── D2. Rollback really is one link ─────────────────────────────── */
    await page.goto(BASE + '/plans.php', { waitUntil: 'load' });
    const rollback = await page.evaluate(() => {
      const link = document.querySelector('link[href*="classic.css"]');
      const before = getComputedStyle(document.documentElement).getPropertyValue('--ds-brand').trim();
      link.disabled = true;
      const after = getComputedStyle(document.documentElement).getPropertyValue('--ds-brand').trim();
      link.disabled = false;
      const restored = getComputedStyle(document.documentElement).getPropertyValue('--ds-brand').trim();
      return { before, after, restored };
    });
    check('disabling the one link removes the classic brand', rollback.after !== NAVY && rollback.after !== '', rollback.after);
    check('re-enabling restores Classic Navy', rollback.restored === NAVY, rollback.restored);

    /* ── D3. Interaction regressions ─────────────────────────────────── */
    check('Add Plan trigger is present',
      (await page.locator('.em-head-acts button[onclick="openEntityModal()"]').count()) === 1);
    const modalClosedAtStart = await page.locator('#planModal.open').count();
    check('Add Plan modal starts closed', modalClosedAtStart === 0);
    await page.locator('.em-head-acts button[onclick="openEntityModal()"]').click();
    await page.waitForTimeout(250);
    const modalOpen = await page.evaluate(() => {
      const el  = document.querySelector('#planModal');
      const box = document.querySelector('#planModal .em-modal-box');
      if (!el || !box) return null;
      const cs = getComputedStyle(el), bs = getComputedStyle(box);
      return { display: cs.display, visibility: cs.visibility, opacity: cs.opacity,
               open: el.classList.contains('open'),
               panelRadius: bs.borderTopLeftRadius, panelBg: bs.backgroundColor,
               panelBgImage: bs.backgroundImage };
    });
    check('Add Plan modal still opens', modalOpen && modalOpen.open && modalOpen.display === 'flex',
      modalOpen ? JSON.stringify(modalOpen) : 'no modal element');
    check('modal is not left hidden by theme rules',
      modalOpen && modalOpen.visibility === 'visible' && modalOpen.opacity !== '0');
    check('modal panel uses the shared 8px radius',
      modalOpen && modalOpen.panelRadius === '8px', modalOpen ? modalOpen.panelRadius : 'n/a');
    check('modal panel is a flat opaque surface',
      modalOpen && modalOpen.panelBgImage === 'none' && modalOpen.panelBg === 'rgb(255, 255, 255)',
      modalOpen ? modalOpen.panelBg + '/' + modalOpen.panelBgImage : 'n/a');
    const modalTitle = await page.locator('#planModal .em-modal-head h3').innerText().catch(() => '');
    check('modal title renders', /Add New Plan/i.test(modalTitle), modalTitle);
    await page.locator('#planModal .em-modal-x').click();
    check('modal closes again', (await page.locator('#planModal.open').count()) === 0);

    const thCount = await page.locator('table th').count();
    check('table headers still render', thCount > 0, 'count=' + thCount);
    const rowCount = await page.locator('table tbody tr').count();
    check('table rows still render', rowCount > 0, 'count=' + rowCount);

    /* ── D4. Dark mode ───────────────────────────────────────────────── */
    await page.evaluate(() => { try { localStorage.setItem('theme', 'dark'); } catch (e) {} });
    await page.goto(BASE + '/plans.php', { waitUntil: 'load' });
    const d = await page.evaluate(styleProbe);
    check('dark mode is active on body', d.dark);
    check('dark brand is the light navy', d.brand === '#7fb0ee', d.brand);
    check('dark canvas is the deep slate', d.canvas === '#0f1721');
    check('dark surface is the lifted slate', d.surface === '#18232f');
    check('dark layout still has no mesh', d.layoutBgImg === 'none', d.layoutBgImg);
    check('dark table head still has no gradient', d.thBgImg === 'none', d.thBgImg);
    check('dark primary buttons use the dark brand', d.btnBg === 'rgb(127, 176, 238)' || d.btnBg === 'MISSING', d.btnBg);
    const darkContrast = contrast(d.btnBg, d.btnColor);
    check('dark primary button meets WCAG AA 4.5:1',
      darkContrast !== null && darkContrast >= 4.5,
      darkContrast === null ? 'n/a' : darkContrast.toFixed(2) + ':1');
    check('dark mode has no horizontal overflow', d.overflow <= 2, 'overflow=' + d.overflow);
    await page.screenshot({ path: path.join(SHOTS, 'classic_dark_desktop.png'), fullPage: false });
    await page.locator('.em-head-acts button[onclick="openEntityModal()"]').click();
    await page.waitForTimeout(200);
    const darkPanel = await page.evaluate(() => {
      const el = document.querySelector('#planModal .em-modal-box');
      const hd = document.querySelector('#planModal .em-modal-head');
      const ft = document.querySelector('#planModal .em-modal-foot');
      if (!el) return null;
      return {
        bg: getComputedStyle(el).backgroundColor,
        bgImage: getComputedStyle(el).backgroundImage,
        headImage: hd ? getComputedStyle(hd).backgroundImage : 'MISSING',
        footImage: ft ? getComputedStyle(ft).backgroundImage : 'MISSING'
      };
    });
    check('dark modal panel is opaque and flat',
      darkPanel && darkPanel.bgImage === 'none' && darkPanel.bg !== 'rgba(0, 0, 0, 0)',
      darkPanel ? darkPanel.bg : 'n/a');
    check('dark modal head has no blue/teal gradient', darkPanel && darkPanel.headImage === 'none',
      darkPanel ? darkPanel.headImage : 'n/a');
    check('dark modal foot has no gradient', darkPanel && darkPanel.footImage === 'none',
      darkPanel ? darkPanel.footImage : 'n/a');
    await page.screenshot({ path: path.join(SHOTS, 'classic_dark_modal.png'), fullPage: false });
    await page.locator('#planModal .em-modal-x').click();

    await page.evaluate(() => { try { localStorage.setItem('theme', 'light'); } catch (e) {} });
    await page.goto(BASE + '/plans.php', { waitUntil: 'load' });

    /* ── D5. Four device widths ──────────────────────────────────────── */
    const devices = [
      { name: 'desktop', w: 1440, h: 1000, shot: 'classic_1440_desktop.png' },
      { name: 'laptop',  w: 1100, h: 800,  shot: 'classic_1100_laptop.png' },
      { name: 'ipad',    w: 820,  h: 1100, shot: 'classic_820_ipad.png' },
      { name: 'mobile',  w: 390,  h: 844,  shot: 'classic_390_mobile.png' }
    ];
    const widths = {};
    for (const dev of devices) {
      await page.setViewportSize({ width: dev.w, height: dev.h });
      await page.goto(BASE + '/plans.php', { waitUntil: 'load' });
      const s = await page.evaluate(styleProbe);
      widths[dev.name] = s;
      check('no page overflow @ ' + dev.name + ' ' + dev.w + 'px', s.overflow <= 2, 'overflow=' + s.overflow);
      check('navy brand survives @ ' + dev.name, s.brand === NAVY);
      check('mesh stays off @ ' + dev.name, s.layoutBgImg === 'none');
      check('viewport is honoured @ ' + dev.name, s.docW === dev.w, s.docW + ' vs ' + dev.w);
      await page.screenshot({ path: path.join(SHOTS, dev.shot), fullPage: false });
    }
    const padValues = devices.map(dv => parseFloat(widths[dv.name].mainPadL));
    check('padding shrinks from desktop to mobile', padValues[0] > padValues[3], padValues.join('/'));
    check('tablet padding is between desktop and mobile',
      padValues[0] >= padValues[2] && padValues[2] >= padValues[3], padValues.join('/'));

    /* Mobile usability: min touch target and no iOS zoom */
    const mobileTargets = await page.evaluate(() => {
      const p = document.querySelector('.em-head-acts .btn-primary');
      const s = document.querySelector('.btn-sm, .ds-btn--sm, .ts-btn--sm');
      const i = document.querySelector('input[type="text"], input[type="search"], select');
      return {
        primaryH: p ? getComputedStyle(p).minHeight : null,
        smallH:   s ? getComputedStyle(s).minHeight : null,
        inputFont: i ? getComputedStyle(i).fontSize : null
      };
    });
    check('mobile primary action has a 44px touch target',
      mobileTargets.primaryH === '44px', String(mobileTargets.primaryH));
    check('small buttons stay usable on mobile',
      mobileTargets.smallH === null || parseFloat(mobileTargets.smallH) >= 38,
      String(mobileTargets.smallH));

    /* A second page family on mobile to prove it is not page-specific */
    await page.goto(BASE + '/ticket_new.php', { waitUntil: 'load' });
    const mobileForm = await page.evaluate(styleProbe);
    check('form page has no overflow on mobile', mobileForm.overflow <= 2, 'overflow=' + mobileForm.overflow);
    check('form page keeps navy brand on mobile', mobileForm.brand === NAVY);
    await page.screenshot({ path: path.join(SHOTS, 'classic_390_mobile_form.png'), fullPage: false });

    /* Full-page desktop evidence + modal evidence */
    await page.setViewportSize({ width: 1440, height: 1000 });
    await page.goto(BASE + '/welcome.php', { waitUntil: 'load' });
    await page.screenshot({ path: path.join(SHOTS, 'classic_dashboard_full.png'), fullPage: true });
    await page.goto(BASE + '/plans.php', { waitUntil: 'load' });
    await page.locator('.em-head-acts button[onclick="openEntityModal()"]').click();
    await page.waitForTimeout(250);
    await page.screenshot({ path: path.join(SHOTS, 'classic_modal.png'), fullPage: false });

    check('no uncaught JavaScript errors', pageErrors.length === 0, pageErrors.slice(0, 3).join(' | '));

  } finally {
    if (browser) await browser.close();
    cleanup();
  }

  /* ── F. Production state unchanged ─────────────────────────────────── */
  const final = state();
  Object.keys(baseline).forEach(k => {
    if (k === 'fixture') return;
    check('production row count unchanged: ' + k, final[k] === baseline[k], baseline[k] + ' -> ' + final[k]);
  });
  check('fixture superadmin fully removed', final.fixture === 0);

  const pass = results.filter(r => r.ok).length;
  const fail = results.filter(r => !r.ok);
  console.log('\n' + '='.repeat(66));
  console.log('  ' + pass + '/' + results.length + ' PASS' + (fail.length ? '  ·  ' + fail.length + ' FAIL' : ''));
  console.log('='.repeat(66));
  if (fail.length) {
    fail.forEach(f => console.log('  FAIL  ' + f.name));
    process.exitCode = 1;
  }
})().catch(e => { console.error('FATAL', e); try { cleanup(); } catch (_) {} process.exitCode = 1; });
