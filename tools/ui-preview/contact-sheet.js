/**
 * Contact sheet — renders many pages side by side so a whole area of the
 * product can be checked in one screenshot.
 *
 *   node tools/ui-preview/contact-sheet.js <out.html> [--src=dir] [--pages=a,b,c]
 */
const fs = require('fs');
const path = require('path');
const { execFileSync } = require('child_process');

const ROOT = path.resolve(__dirname, '..', '..', 'app');
const PREV = path.resolve(__dirname);
const outArg = process.argv[2];
const srcArg = (process.argv.find(a => a.startsWith('--src=')) || '').slice(6);
const pagesArg = (process.argv.find(a => a.startsWith('--pages=')) || '').slice(7);

const DEFAULT_PAGES = [
  'admin.php', 'plans.php', 'plan_items.php', 'tickets.php',
  'online.php', 'finance_dashboard.php', 'olt.php', 'nas.php',
  'fup_status.php', 'user_add.php', 'user_view.php', 'report/expired_users.php',
  'customer_types.php', 'system_config.php', 'branches.php', 'roles.php',
  'call_center/dashboard.php', 'inventory/dashboard.php', 'finance/invoices.php',
  'report/new_users.php',
];

const pages = pagesArg ? pagesArg.split(',') : DEFAULT_PAGES;

const dir = path.join(PREV, 'sheet');
fs.mkdirSync(dir, { recursive: true });

const cells = [];
let i = 0;
for (const p of pages) {
  const name = `s${i++}.html`;
  const args = [path.join(PREV, 'make-preview.js'), p, path.join(dir, name)];
  if (srcArg) args.push(`--src=${srcArg}`);
  try {
    execFileSync('node', args, { stdio: 'pipe' });
  } catch (e) {
    console.error(`  skip ${p}: ${String(e.stderr || e.message).split('\n')[0]}`);
    continue;
  }
  cells.push({ p, name });
}

const html = `<!DOCTYPE html>
<html><head><meta charset="utf-8"><title>Contact sheet</title>
<style>
 body { margin:0; background:#e9edf3; font:12px/1.4 system-ui,sans-serif; color:#334155; }
 .grid { display:grid; grid-template-columns:repeat(4, 576px); gap:14px; padding:14px; }
 .cell { background:#fff; border:1px solid #cbd5e1; border-radius:6px; overflow:hidden; }
 .cap { padding:5px 8px; font-weight:700; background:#f1f5f9; border-bottom:1px solid #cbd5e1;
        white-space:nowrap; overflow:hidden; text-overflow:ellipsis; }
 .vp { width:576px; height:405px; overflow:hidden; }
 iframe { width:1280px; height:900px; border:0; transform:scale(.45); transform-origin:0 0; }
</style></head>
<body>
<div class="grid">
${cells.map(c => `  <div class="cell"><div class="cap">${c.p}</div>
   <div class="vp"><iframe src="./sheet/${c.name}" loading="eager"></iframe></div></div>`).join('\n')}
</div>
</body></html>`;

fs.writeFileSync(outArg, html);
console.log(`wrote ${outArg} with ${cells.length} page(s)`);
