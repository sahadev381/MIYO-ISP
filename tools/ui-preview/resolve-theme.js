/**
 * Resolve a surface's colours in both themes, without a browser.
 *
 * A surface that resolves its colours from --ds-* re-themes itself when
 * html[data-ds-theme="dark"] is set. This walks the cascade by hand —
 * :root, then the dark override — and resolves the var() references, so
 * the chain can be checked without rendering anything.
 */
const fs = require('fs');
const path = require('path');

const ROOT = path.resolve(__dirname, '..', '..', 'app');

function read(p) { return fs.readFileSync(path.join(ROOT, p), 'utf8'); }

/* every custom property the design system defines, in light mode */
function collect(css, selectorRe) {
  const out = new Map();
  for (const m of css.matchAll(new RegExp(`(${selectorRe})\\s*\\{([^{}]*)\\}`, 'g'))) {
    for (const d of m[2].matchAll(/(--[a-z0-9-]+)\s*:\s*([^;]+);/gi)) {
      out.set(d[1], d[2].trim());
    }
  }
  return out;
}

const classic = read('assets/css/ds/classic.css');
const cashdesk = read('cashdesk/header.php');

const light = collect(classic, ':root');
const dark = collect(classic, 'body\\.dark,\\s*html\\[data-ds-theme="dark"\\]');
const surface = collect(cashdesk, ':root');

function resolve(name, map, depth = 0) {
  if (depth > 8) return '…';
  const v = map.get(name);
  if (v === undefined) return undefined;
  let out = v;
  for (const m of v.matchAll(/var\((--[a-z0-9-]+)(?:\s*,\s*([^)]*))?\)/g)) {
    const sub = resolve(m[1], map, depth + 1);
    if (sub === undefined) return `UNDEFINED(${m[1]})`;
    out = out.replace(m[0], sub);
  }
  return out;
}

console.log('Cashdesk surface colours, resolved in both themes\n');
console.log('  token          light                dark');
console.log('  ' + '-'.repeat(64));
for (const t of surface.keys()) {
  if (!t.startsWith('--') || t === '--') continue;
  const l = resolve(t, new Map([...surface, ...light]));
  const d = resolve(t, new Map([...surface, ...dark]));
  const mark = (l === d) ? '  (same)' : '';
  console.log(`  ${t.padEnd(14)} ${String(l).slice(0, 20).padEnd(20)} ${String(d).slice(0, 20)}${mark}`);
}

/* and the tokens the surface reaches for that must exist in both modes */
console.log('\n  every --ds-* the surface uses, and its value in each theme:');
const used = new Set();
for (const v of surface.values()) {
  for (const m of v.matchAll(/var\((--ds-[a-z0-9-]+)\)/g)) used.add(m[1]);
}
for (const t of [...used].sort()) {
  const l = resolve(t, light), d = resolve(t, dark);
  console.log(`  ${t.padEnd(24)} ${String(l).padEnd(24)} ${d}`);
}
