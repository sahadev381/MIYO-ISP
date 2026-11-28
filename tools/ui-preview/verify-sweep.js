// Post-sweep verification:
//   1. every var(--ds-*) referenced by a page style must exist in the DS CSS
//   2. no <style> block may have been broken (brace / tag balance)
//   3. the PHP files must still contain their PHP tags
const fs = require('fs');
const path = require('path');

const ROOT = path.resolve(__dirname, '..', '..', 'app');
const SKIP = ['vendor', 'deploy'];

function walk(dir, out = []) {
  for (const e of fs.readdirSync(dir, { withFileTypes: true })) {
    if (SKIP.includes(e.name)) continue;
    const p = path.join(dir, e.name);
    if (e.isDirectory()) walk(p, out);
    else if (e.name.endsWith('.php')) out.push(p);
  }
  return out;
}

/* 1. Which --ds-* tokens does the design system actually define? */
const defined = new Set();
for (const f of ['assets/css/ds/tokens.css', 'assets/css/ds/classic.css', 'assets/css/ds/base.css',
                 'assets/css/ds/shell.css', 'assets/css/ds/components.css', 'assets/css/ds/skin.css',
                 'assets/css/ds/utilities.css', 'assets/css/ds/layout.css']) {
  const p = path.join(ROOT, f);
  if (!fs.existsSync(p)) continue;
  const css = fs.readFileSync(p, 'utf8');
  for (const m of css.matchAll(/(--ds-[a-z0-9-]+)\s*:/g)) defined.add(m[1]);
}

const used = new Map();
let styleBlocks = 0, broken = 0, phpLost = 0;
const problems = [];

for (const f of walk(ROOT)) {
  const rel = path.relative(ROOT, f).replace(/\\/g, '/');
  const src = fs.readFileSync(f, 'utf8');
  if (!/<style[^>]*>/.test(src)) continue;

  for (const b of src.matchAll(/<style[^>]*>([\s\S]*?)<\/style>/g)) {
    styleBlocks++;
    const css = b[1];
    const open = (css.match(/\{/g) || []).length;
    const close = (css.match(/\}/g) || []).length;
    if (open !== close) { broken++; problems.push(`${rel}: unbalanced braces in <style> (${open} vs ${close})`); }
    for (const m of css.matchAll(/var\((--ds-[a-z0-9-]+)/g)) {
      if (!used.has(m[1])) used.set(m[1], new Set());
      used.get(m[1]).add(rel);
    }
  }
  /* PHP sanity: the file must still open a php tag if it had one */
  if (/<\?php/.test(src) === false && /\.php$/.test(rel) && /include|require/.test(src)) phpLost++;
}

console.log(`design-system tokens defined : ${defined.size}`);
console.log(`page <style> blocks scanned  : ${styleBlocks}`);
console.log(`broken style blocks          : ${broken}`);
console.log(`files that lost their php tag: ${phpLost}`);

const missing = [...used.keys()].filter(t => !defined.has(t)).sort();
console.log(`\ntokens referenced by pages   : ${used.size}`);
if (missing.length) {
  console.log(`\n!! UNDEFINED TOKENS (${missing.length}) — these would render as invalid:`);
  missing.forEach(t => {
    console.log(`   ${t}`);
    [...used.get(t)].slice(0, 3).forEach(r => console.log(`       ${r}`));
  });
} else {
  console.log('   every referenced token is defined — no undefined var() left');
}

if (problems.length) { console.log('\nPROBLEMS:'); problems.forEach(p => console.log('  ' + p)); }
