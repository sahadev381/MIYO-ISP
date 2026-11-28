/**
 * Port the finance sub-navigation into the root finance pages.
 *
 * The finance pages exist twice: at the app root (finance_dashboard.php,
 * …) which the sidebar links to, and in the finance/ folder which nothing
 * links to. The two had drifted: the root copies kept the .fn-nav CSS but
 * lost the <div class="fn-nav"> markup, while the folder copies kept both
 * — and pointed their nav at the root filenames, so from inside the folder
 * every link 404'd.
 *
 * The root copies are the live ones and their SQL is the more careful of
 * the two (MIN(created_at) for the chart label, qualified column names).
 * So: give the root copies the nav they were missing, and drop the dead
 * folder copies.
 */
const fs = require('fs');
const path = require('path');

const ROOT = path.resolve(__dirname, '..', '..', 'app');
const BASE = '/isp-system';

const PAGES = [
  { root: 'finance_dashboard.php', folder: 'finance/dashboard.php', active: null },
  { root: 'finance_invoices.php',  folder: 'finance/invoices.php',  active: 'Invoices' },
  { root: 'finance_collection.php', folder: 'finance/collection.php', active: 'Collection' },
  { root: 'finance_balances.php',  folder: 'finance/balances.php',  active: 'Balances' },
];

const NAV = `<div class="fn-nav">
    <a href="${BASE}/finance_dashboard.php"  class="fn-nav-link${'' /*active*/}"><i class="fa fa-gauge-high"></i> Dashboard</a>
    <a href="${BASE}/finance_invoices.php"   class="fn-nav-link"><i class="fa fa-file-invoice"></i> Invoices</a>
    <a href="${BASE}/finance_collection.php" class="fn-nav-link"><i class="fa fa-calendar-check"></i> Collection</a>
    <a href="${BASE}/finance_balances.php"   class="fn-nav-link"><i class="fa fa-wallet"></i> Balances</a>
</div>`;

function buildNav(active) {
  const items = [
    ['Dashboard',    'fa-gauge-high',      'finance_dashboard.php'],
    ['Invoices',     'fa-file-invoice',    'finance_invoices.php'],
    ['Collection',   'fa-calendar-check', 'finance_collection.php'],
    ['Balances',     'fa-wallet',         'finance_balances.php'],
  ];
  const rows = items.map(([label, icon, href]) => {
    const cls = active === label ? 'fn-nav-link active' : 'fn-nav-link';
    return `    <a href="${BASE}/${href}" class="${cls}"><i class="fa ${icon}"></i> ${label}</a>`;
  });
  return `<div class="fn-nav">\n${rows.join('\n')}\n</div>`;
}

let changed = 0;
for (const p of PAGES) {
  const rp = path.join(ROOT, p.root);
  let src = fs.readFileSync(rp, 'utf8');

  /* already there? */
  if (src.includes('<div class="fn-nav">')) { console.log(`  ${p.root}: nav already present`); continue; }

  /* the nav goes after the page header block and before the next section */
  const anchor = /\n\s*(<!--\s*Filters\s*-->|<!--\s*Stats\s*-->|<!--\s*Chart|<!--\s*Balance|<\?php if \(\$flash\): \?>)/;
  const m = src.match(anchor);
  if (!m) { console.log(`  ${p.root}: NO ANCHOR FOUND - skipped`); continue; }

  const nav = buildNav(p.active);
  src = src.slice(0, m.index) + '\n\n' + nav + '\n' + src.slice(m.index);
  fs.writeFileSync(rp, src);
  changed++;
  console.log(`  ${p.root}: nav inserted (active: ${p.active ?? 'none'})`);
}

/* the CSS must be there too */
console.log('');
for (const p of PAGES) {
  const src = fs.readFileSync(path.join(ROOT, p.root), 'utf8');
  const hasCss = /\.fn-nav\{/.test(src) && /\.fn-nav-link\{/.test(src);
  const hasMark = src.includes('<div class="fn-nav">');
  console.log(`  ${p.root.padEnd(24)} css:${hasCss ? 'yes' : 'NO '}  markup:${hasMark ? 'yes' : 'NO '}`);
}
console.log(`\nfiles changed: ${changed}`);
