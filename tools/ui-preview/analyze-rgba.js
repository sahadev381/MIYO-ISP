// Two cases a naive hex->token rewrite gets wrong:
//   1. rgba(37,99,235,.2) — the old brand blue as an alpha; `var()` cannot
//      carry an alpha, so these need a different treatment.
//   2. #fff — meaning depends on the property: text on a coloured button
//      (must invert) vs a white panel (must stay a surface).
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

const rgba = new Map();
const whiteByProp = new Map();
const whiteSamples = [];

for (const f of walk(ROOT)) {
  const t = fs.readFileSync(f, 'utf8');
  const rel = path.relative(ROOT, f).replace(/\\/g, '/');
  for (const b of t.matchAll(/<style[^>]*>([\s\S]*?)<\/style>/g)) {
    const css = b[1];
    for (const d of css.matchAll(/([a-z-]+)\s*:\s*([^;{}]*);/gi)) {
      const prop = d[1].toLowerCase();
      const value = d[2];

      for (const r of value.matchAll(/rgba?\(\s*([\d.]+)\s*,\s*([\d.]+)\s*,\s*([\d.]+)\s*(?:,\s*([\d.]+)\s*)?\)/g)) {
        const key = `rgb(${r[1]},${r[2]},${r[3]})`;
        if (!rgba.has(key)) rgba.set(key, { props: new Map(), pages: new Set(), n: 0 });
        const s = rgba.get(key);
        s.n++;
        s.props.set(prop, (s.props.get(prop) || 0) + 1);
        s.pages.add(rel);
      }

      if (/#fff(?:fff)?\b/i.test(value)) {
        whiteByProp.set(prop, (whiteByProp.get(prop) || 0) + 1);
        if (prop === 'background' || prop === 'background-color' || prop.startsWith('border')) {
          if (whiteSamples.length < 12) {
            whiteSamples.push(`${rel}  [${prop}: ${value.trim().slice(0, 80)}]`);
          }
        }
      }
    }
  }
}

console.log('=== rgba() colours used in page styles ===');
[...rgba.entries()].sort((a, b) => b[1].n - a[1].n).forEach(([k, s]) => {
  console.log(`  ${k.padEnd(20)} n=${String(s.n).padStart(3)}  pages=${s.pages.size}  props=${[...s.props.keys()].join(',')}`);
});

console.log('\n=== #fff by property ===');
[...whiteByProp.entries()].sort((a, b) => b[1] - a[1]).forEach(([p, n]) => console.log(`  ${p.padEnd(18)} ${n}`));

console.log('\n=== #fff used as background/border (needs care) ===');
whiteSamples.forEach(s => console.log('  ' + s));
