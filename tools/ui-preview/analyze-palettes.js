// Inventory: which pages carry their own inline <style>, and which hex
// palettes do they use? Shared palettes are cheap to tokenise; unique ones
// are not.
const fs = require('fs');
const path = require('path');

const ROOT = path.resolve(__dirname, '..', '..', 'app');
const SKIP = ['vendor', 'deploy', 'storage', 'uploads', 'templates'];

function walk(dir, out = []) {
  for (const e of fs.readdirSync(dir, { withFileTypes: true })) {
    if (SKIP.includes(e.name)) continue;
    const p = path.join(dir, e.name);
    if (e.isDirectory()) walk(p, out);
    else if (e.name.endsWith('.php')) out.push(p);
  }
  return out;
}

// Which pages are in the admin shell (they include includes/header.php)?
const files = walk(ROOT);
const portalPages = [];
const adminPages = [];

for (const f of files) {
  const t = fs.readFileSync(f, 'utf8');
  const rel = path.relative(ROOT, f).replace(/\\/g, '/');
  if (/includes\/header\.php|includes\/topbar\.php/.test(t)) adminPages.push({ f, t, rel });
  else if (/user-header\.php|cashdesk\/header\.php/.test(t)) portalPages.push({ f, t, rel });
}

function palettes(list) {
  const map = new Map();
  for (const { t, rel } of list) {
    const blocks = [...t.matchAll(/<style[^>]*>([\s\S]*?)<\/style>/g)].map(m => m[1]);
    if (!blocks.length) continue;
    const css = blocks.join('\n');
    const hexes = [...new Set([...css.matchAll(/#[0-9a-fA-F]{3,8}\b/g)].map(m => m[0].toLowerCase()))];
    const key = hexes.slice().sort().join(',');
    if (!map.has(key)) map.set(key, { hexes, pages: [] });
    map.get(key).pages.push(rel);
  }
  return [...map.values()].sort((a, b) => b.pages.length - a.pages.length);
}

for (const [label, list] of [['ADMIN SHELL', adminPages], ['PORTAL/CASHDESK', portalPages]]) {
  const p = palettes(list);
  console.log(`\n===== ${label} — ${list.length} pages =====`);
  console.log(`pages with their own <style>: ${p.reduce((n, x) => n + x.pages.length, 0)}`);
  console.log(`distinct palettes: ${p.length}\n`);
  p.slice(0, 12).forEach((x, i) => {
    console.log(`  #${i + 1}  ${x.pages.length} page(s)  ${x.hexes.length} colours`);
    console.log(`      ${x.hexes.join(' ')}`);
    console.log(`      e.g. ${x.pages.slice(0, 3).join(', ')}${x.pages.length > 3 ? ', …' : ''}`);
  });
  if (p.length > 12) console.log(`  … and ${p.length - 12} more palettes`);
}

// Token usage inside page-level styles: how much already resolves to --ds-*?
let dsRefs = 0, hexRefs = 0;
for (const { t } of adminPages) {
  for (const m of t.matchAll(/<style[^>]*>([\s\S]*?)<\/style>/g)) {
    dsRefs += (m[1].match(/var\(--ds-/g) || []).length;
    hexRefs += (m[1].match(/#[0-9a-fA-F]{3,8}\b/g) || []).length;
  }
}
console.log(`\nadmin page styles: var(--ds-*) refs = ${dsRefs}, hex refs = ${hexRefs}`);
