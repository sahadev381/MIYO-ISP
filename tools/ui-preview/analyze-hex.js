// Full hex inventory with the CSS property each one appears in, so the
// legacy -> token map can be built precisely instead of guessed.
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

const stats = new Map();   // hex -> { props:Map, pages:Set, count }

for (const f of walk(ROOT)) {
  const t = fs.readFileSync(f, 'utf8');
  const rel = path.relative(ROOT, f).replace(/\\/g, '/');
  for (const b of t.matchAll(/<style[^>]*>([\s\S]*?)<\/style>/g)) {
    const css = b[1];
    // declaration: property: value;
    for (const d of css.matchAll(/([a-z-]+)\s*:\s*([^;{}]*);/gi)) {
      const prop = d[1].toLowerCase();
      const value = d[2];
      for (const h of value.matchAll(/#[0-9a-fA-F]{3,8}\b/g)) {
        const hex = h[0].toLowerCase();
        if (!stats.has(hex)) stats.set(hex, { props: new Map(), pages: new Set(), count: 0 });
        const s = stats.get(hex);
        s.count++;
        s.props.set(prop, (s.props.get(prop) || 0) + 1);
        s.pages.add(rel);
      }
    }
  }
}

const rows = [...stats.entries()]
  .map(([hex, s]) => ({
    hex,
    count: s.count,
    pages: s.pages.size,
    props: [...s.props.entries()].sort((a, b) => b[1] - a[1]).map(([p, n]) => `${p}×${n}`).join(','),
    sample: [...s.pages].slice(0, 2).join(', '),
  }))
  .sort((a, b) => b.count - a.count);

console.log(`distinct hex values across page <style> blocks: ${rows.length}`);
console.log(`total hex occurrences: ${rows.reduce((n, r) => n + r.count, 0)}\n`);
console.log('  hex        n   pages  properties                       sample');
for (const r of rows) {
  console.log(`  ${r.hex.padEnd(10)} ${String(r.count).padStart(3)} ${String(r.pages).padStart(4)}   ${r.props.padEnd(32)} ${r.sample}`);
}
