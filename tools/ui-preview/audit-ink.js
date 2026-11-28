// The one real risk in the sweep: a rule that had `color:#fff` on a LIGHT
// background. White text on a light panel was already bad; after the sweep
// the panel follows the theme (dark in dark mode) while the text becomes
// --ds-ink-inverse (also dark in dark mode) — so it could go from "bad" to
// "invisible". Find any rule that pairs an inverted ink with a surface.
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

const INK = '--ds-ink-inverse';
const SURFACE = /--ds-surface|--ds-surface-2|--ds-surface-3|--ds-canvas|--ds-brand-soft|--ds-success-soft|--ds-danger-soft|--ds-warning-soft|--ds-violet-soft|--ds-info-soft/;

const hits = [];
for (const f of walk(ROOT)) {
  const rel = path.relative(ROOT, f).replace(/\\/g, '/');
  const src = fs.readFileSync(f, 'utf8');
  for (const b of src.matchAll(/<style[^>]*>([\s\S]*?)<\/style>/g)) {
    for (const rule of b[1].matchAll(/([^{}]+)\{([^{}]*)\}/g)) {
      const sel = rule[1].trim(), decl = rule[2];
      if (!decl.includes(`var(${INK})`)) continue;
      const bg = decl.match(/background(?:-color)?\s*:\s*([^;]+)/);
      if (!bg) continue;
      if (!SURFACE.test(bg[1])) continue;
      hits.push({ rel, sel, bg: bg[1].trim() });
    }
  }
}

console.log(`rules pairing inverted ink with a light-able surface: ${hits.length}`);
const seen = new Set();
hits.forEach(h => {
  const k = h.sel + '|' + h.bg;
  if (seen.has(k)) return;
  seen.add(k);
  console.log(`  ${h.rel}\n     ${h.sel}  { background:${h.bg}; color:var(${INK}) }`);
});
