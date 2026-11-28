/**
 * Diff the duplicated finance pages.
 *
 * There are two copies of every finance page: one at the app root
 * (finance_dashboard.php, …) which the sidebar links to, and one in the
 * finance/ folder. They have already drifted. This normalises the two
 * things that are *meant* to differ — the include paths and the sub-nav
 * bar — and reports what is left: real feature differences.
 */
const fs = require('fs');
const path = require('path');

const ROOT = path.resolve(__dirname, '..', '..', 'app');
const PAIRS = [
  ['finance_dashboard.php', 'finance/dashboard.php'],
  ['finance_collection.php', 'finance/collection.php'],
  ['finance_balances.php', 'finance/balances.php'],
  ['finance_invoices.php', 'finance/invoices.php'],
];

function normalise(s, variant) {
  let t = s;
  /* the include paths are correct for each location */
  t = t.replace(/'\.\.\/config\.php'/g, "'config.php'")
       .replace(/'\.\.\/includes\//g, "'includes/")
       .replace(/dirname\(__DIR__\) \. '\/includes\//g, "'includes/")
       .replace(/'\.\.\/includes\/([a-z_]+\.php)'/g, "'includes/$1'")
       .replace(/'\.\.\/vendor\//g, "'vendor/")
       .replace(/'\.\.\/db\//g, "'db/");
  /* the sub-nav bar exists only in the root copy */
  t = t.replace(/<div class="fn-nav">[\s\S]*?<\/div>\s*\n\s*<div class="fn-nav">[\s\S]*?<\/div>/g, '');
  t = t.replace(/^\s*<div class="fn-nav">[\s\S]*?^<\/div>\s*$/gm, '');
  t = t.replace(/<div class="fn-nav">[\s\S]*?<\/div>\s*<\/div>/g, '</div>');
  /* whitespace */
  t = t.split('\n').map(l => l.trim()).filter(l => l !== '').join('\n');
  return t;
}

function diff(a, b) {
  const A = a.split('\n'), B = b.split('\n');
  const out = [];
  let i = 0, j = 0;
  while (i < A.length || j < B.length) {
    if (A[i] === B[j]) { i++; j++; continue; }
    /* look ahead a little for a resync */
    let found = false;
    for (let k = 1; k <= 6 && !found; k++) {
      if (A[i] !== undefined && A.slice(i, i + k).join('\n') === B.slice(j, j + k).join('\n')) {
        out.push({ type: 'only-root', lines: A.slice(i, i + k) }); i += k; found = true;
      } else if (B[j] !== undefined && B.slice(j, j + k).join('\n') === A.slice(i, i + k).join('\n')) {
        out.push({ type: 'only-folder', lines: B.slice(j, j + k) }); j += k; found = true;
      }
    }
    if (!found) {
      out.push({ type: 'only-root', lines: [A[i]] });
      out.push({ type: 'only-folder', lines: [B[j]] });
      i++; j++;
    }
  }
  return out;
}

for (const [root, folder] of PAIRS) {
  const rp = path.join(ROOT, root), fp = path.join(ROOT, folder);
  const r = fs.readFileSync(rp, 'utf8'), f = fs.readFileSync(fp, 'utf8');
  const d = diff(normalise(r, 'root'), normalise(f, 'folder'));
  const onlyRoot = d.filter(x => x.type === 'only-root');
  const onlyFolder = d.filter(x => x.type === 'only-folder');

  console.log(`\n===== ${root}  vs  ${folder} =====`);
  console.log(`  root copy   : ${r.split('\n').length} lines`);
  console.log(`  folder copy: ${f.split('\n').length} lines`);
  console.log(`  differences after normalising paths + nav: ${d.length}`);
  if (onlyRoot.length) {
    console.log(`\n  -- only in the ROOT copy (${onlyRoot.length}) --`);
    onlyRoot.slice(0, 14).forEach(x => x.lines.forEach(l => console.log(`     ${l.slice(0, 140)}`)));
  }
  if (onlyFolder.length) {
    console.log(`\n  -- only in the FOLDER copy (${onlyFolder.length}) --`);
    onlyFolder.slice(0, 14).forEach(x => x.lines.forEach(l => console.log(`     ${l.slice(0, 140)}`)));
  }
}
