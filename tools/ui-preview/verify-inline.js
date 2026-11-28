// Post-sweep verification for the inline-style pass:
//   1. no PHP block may have changed (only style="..." attributes were meant
//      to be touched — a mistake there would break the page)
//   2. every token an inline style references must exist
//   3. nothing outside a style attribute may have changed
const fs = require('fs');
const path = require('path');

const ROOT = path.resolve(__dirname, '..', '..', 'app');
const BACKUP = path.resolve(process.env.TEMP || '.', 'isp-inline-sweep-backup');

function walk(dir, out = []) {
  for (const e of fs.readdirSync(dir, { withFileTypes: true })) {
    if (e.name === 'vendor' || e.name === 'deploy') continue;
    const p = path.join(dir, e.name);
    if (e.isDirectory()) walk(p, out);
    else if (e.name.endsWith('.php')) out.push(p);
  }
  return out;
}

/* 1. the token set */
const defined = new Set();
for (const f of ['tokens.css', 'classic.css', 'base.css', 'shell.css', 'components.css',
                 'skin.css', 'utilities.css', 'layout.css']) {
  const p = path.join(ROOT, 'assets', 'css', 'ds', f);
  if (!fs.existsSync(p)) continue;
  for (const m of fs.readFileSync(p, 'utf8').matchAll(/(--ds-[a-z0-9-]+)\s*:/g)) defined.add(m[1]);
}

/* 2. compare against the backup */
let checked = 0, bad = [], missing = new Map();

for (const f of walk(ROOT)) {
  const rel = path.relative(ROOT, f).replace(/\\/g, '/');
  const key = rel.replace(/[\\/]/g, '__').replace(/[^a-zA-Z0-9._-]/g, '_');
  const bak = path.join(BACKUP, key);
  if (!fs.existsSync(bak)) continue;
  checked++;

  const now = fs.readFileSync(f, 'utf8');
  const old = fs.readFileSync(bak, 'utf8');

  /* strip every style="..." attribute AND every <style> block from both —
     what remains must match. The other sweeps also work on <style> blocks,
     so a check that ignored them would flag their changes as damage. */
  const strip = s => s.replace(/style="[^"]*"/g, 'style=""')
                     .replace(/(<style[^>]*>)([\s\S]*?)(<\/style>)/gi, '$1$3');
  if (strip(now) !== strip(old)) bad.push(`${rel}: changed outside a style attribute`);

  /* the PHP blocks themselves must be untouched — except for the style
     attributes inside them, which is exactly what the sweep is for */
  const phpBlocks = s => (s.match(/<\?php[\s\S]*?\?>/g) || [])
    .map(b => b.replace(/style="[^"]*"/g, 'style=""')).join('\n');
  if (phpBlocks(now) !== phpBlocks(old)) bad.push(`${rel}: a PHP block changed outside a style attribute`);

  /* every token used in an inline style must exist */
  for (const m of now.matchAll(/style="([^"]*)"/g)) {
    for (const t of m[1].matchAll(/var\((--ds-[a-z0-9-]+)/g)) {
      if (!defined.has(t[1])) missing.set(t[1], rel);
    }
  }
}

console.log(`files compared with the backup : ${checked}`);
if (!checked && !fs.existsSync(BACKUP)) {
  console.log('  (note: %TEMP%\\isp-inline-sweep-backup was deleted after the');
  console.log('   backup-cleanup decision — the diff-vs-backup part of this check');
  console.log('   is vacuous now. Token definition check below still runs.)');
}
console.log(`problems                      : ${bad.length}`);
bad.slice(0, 12).forEach(b => console.log('  ' + b));
if (missing.size) {
  console.log(`\nUNDEFINED TOKENS (${missing.size}):`);
  for (const [t, rel] of missing) console.log(`  ${t}  e.g. ${rel}`);
} else {
  console.log('every token used inline is defined');
}
