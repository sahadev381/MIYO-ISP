/**
 * What is left to do, in the admin shell:
 *
 *   1. hard-coded colours still inside page <style> blocks (the sweep's
 *      leftovers), reported per file
 *   2. collisions: a page rule that sets a colour on a class which the theme
 *      layer also styles with `!important` — the theme layer would win and
 *      the page's own rule would be dead
 */
const fs = require('fs');
const path = require('path');

const ROOT = path.resolve(__dirname, '..', '..', 'app');
const SKIP = ['vendor', 'deploy'];
const NEVER = ['payment/', 'customer/', 'cashdesk/', 'monitoring/', 'license/',
               'includes/user-header.php', 'includes/sidebar_befor_system.php'];

function walk(dir, out = []) {
  for (const e of fs.readdirSync(dir, { withFileTypes: true })) {
    if (SKIP.includes(e.name)) continue;
    const p = path.join(dir, e.name);
    if (e.isDirectory()) walk(p, out);
    else if (e.name.endsWith('.php')) out.push(p);
  }
  return out;
}

/* ── the theme layer's !important rules, by class and property ───────────── */
const classic = fs.readFileSync(path.join(ROOT, 'assets/css/ds/classic.css'), 'utf8');

/* A selector is a list of compounds joined by combinators. Two selectors
   collide when the theme's compounds are the page's compounds with extra
   ancestors in front — `body .uf-chip` beats `.uf-chip`, but `body .em-ib.edit`
   has nothing to do with the page's `.br-ib.edit`. */
function compounds(sel) {
  return sel.split(',')
    .map(s => s.trim())
    .filter(Boolean)
    .map(s => s.split(/\s*>\s*|\s+/).filter(Boolean).map(c => c.replace(/::?[a-z-]+(\([^)]*\))?$/gi, '')));
}
function sameCompound(a, b) {
  const cls = c => (c.match(/\.[a-z0-9_-]+/gi) || []).join('.').toLowerCase();
  const tag = c => (c.match(/^[a-z]+/i) || [''])[0].toLowerCase();
  return cls(a) === cls(b) && (cls(a) ? true : tag(a) === tag(b));
}
function themeWins(themeSel, pageSel) {
  const t = compounds(themeSel), p = compounds(pageSel);
  for (const tc of t) for (const pc of p) {
    const tTail = tc.slice(-1)[0], pTail = pc.slice(-1)[0];
    if (!sameCompound(tTail, pTail)) continue;
    const tAnc = tc.slice(0, -1), pAnc = pc.slice(0, -1);
    if (tAnc.length >= pAnc.length) {
      let ok = true;
      for (let i = 0; i < pAnc.length; i++) {
        if (!sameCompound(tAnc[tAnc.length - pAnc.length + i], pAnc[i])) { ok = false; break; }
      }
      if (ok) return true;
    }
  }
  return false;
}

const themeRules = [];
for (const m of classic.matchAll(/([^{}]+)\{([^{}]*)\}/g)) {
  const sel = m[1], body = m[2];
  if (!/!important/.test(body)) continue;
  const props = new Set();
  for (const d of body.matchAll(/([a-z-]+)\s*:\s*([^;]*);/gi)) props.add(d[1].toLowerCase());
  themeRules.push({ sel: sel.trim(), props });
}

const left = [];
const collisions = [];

for (const f of walk(ROOT)) {
  const rel = path.relative(ROOT, f).replace(/\\/g, '/');
  if (NEVER.some(n => rel.startsWith(n))) continue;
  const src = fs.readFileSync(f, 'utf8');
  if (!/includes\/(header|topbar)\.php/.test(src)) continue;

  for (const b of src.matchAll(/<style[^>]*>([\s\S]*?)<\/style>/g)) {
    const css = b[1];
    /* 1. leftover literal colours */
    const lits = [...css.matchAll(/#[0-9a-fA-F]{3,8}\b/g)].map(x => x[0].toLowerCase());
    const rgbs = [...css.matchAll(/rgba?\(\s*\d+\s*,\s*\d+\s*,\s*\d+\s*(?:,\s*[\d.]+\s*)?\)/g)]
      .map(x => x[0].replace(/\s+/g, ''));
    if (lits.length || rgbs.length) {
      left.push({ rel, lits: [...new Set(lits)], rgbs: [...new Set(rgbs)] });
    }

    /* 2. collisions with the theme layer */
    for (const rule of css.matchAll(/([^{}]+)\{([^{}]*)\}/g)) {
      const sel = rule[1], decl = rule[2];
      if (!/(^|[\s,>])(color|background|background-color|border-color|box-shadow)\s*:/.test(decl)) continue;
      const props = new Set();
      for (const d of decl.matchAll(/(color|background|background-color|border-color)\s*:/gi)) props.add(d[1].toLowerCase());
      for (const tr of themeRules) {
        if (!themeWins(tr.sel, sel)) continue;
        const both = [...props].filter(p => tr.props.has(p));
        if (both.length) collisions.push({ rel, sel: sel.trim(), props: both, themeSel: tr.sel });
      }
    }
  }
}

console.log('=== leftover literal colours in admin page styles ===');
if (!left.length) console.log('  none');
left.forEach(l => {
  console.log(`  ${l.rel}`);
  if (l.lits.length) console.log(`     hex : ${l.lits.join(' ')}`);
  if (l.rgbs.length) console.log(`     rgb : ${l.rgbs.join(' ')}`);
});

console.log(`\n=== theme-layer collisions (page rule would be dead) : ${collisions.length} ===`);
const seen = new Set();
collisions.forEach(c => {
  const k = `${c.sel}|${c.props.join(',')}|${c.themeSel}`;
  if (seen.has(k)) return;
  seen.add(k);
  console.log(`  page  : ${c.sel}   [${c.props.join(', ')}]  — ${c.rel}`);
  console.log(`  theme : ${c.themeSel}`);
});
