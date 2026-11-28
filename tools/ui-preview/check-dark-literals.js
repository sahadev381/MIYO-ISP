/**
 * Dark-mode safety check for a surface.
 *
 * A surface that resolves its colours from --ds-* re-themes itself the
 * moment `html[data-ds-theme="dark"]` is set — but any colour still
 * written as a literal stays put, and a light literal on a dark surface is
 * invisible. This lists the literals a surface still carries, and whether
 * each one sits on a permanently-dark background (the rail, the top bar,
 * a dark hero — those are fine) or on the themed canvas (those are not).
 */
const fs = require('fs');
const path = require('path');

const ROOT = path.resolve(__dirname, '..', '..', 'app');

/* the surfaces to check, and the selectors that are permanently dark */
const TARGETS = {
  'cashdesk': { dir: 'cashdesk', files: ['header.php', 'login.php', 'index.php', 'balance.php', 'report.php', 'renew.php', 'invoice.php', 'search.php'], dark: ['cd-top', 'cd-nav', 'cd-bal', 'cd-out', 'cd-brand', 'cdl-', 'brand'] },
  'customer': { dir: 'customer', files: null, dark: ['cp-sidebar', 'cp-topbar', 'cp-logo', 'cp-user', 'cp-icon-btn', 'cdl-', 'login'] },
};

for (const [name, cfg] of Object.entries(TARGETS)) {
  const dir = path.join(ROOT, cfg.dir);
  const files = cfg.files
    ? cfg.files.map(f => path.join(dir, f)).filter(f => fs.existsSync(f))
    : fs.readdirSync(dir).filter(f => f.endsWith('.php')).map(f => path.join(dir, f));

  console.log(`\n===== ${name} =====`);
  let total = 0;
  for (const f of files) {
    const src = fs.readFileSync(f, 'utf8');
    const blocks = [...src.matchAll(/<style[^>]*>([\s\S]*?)<\/style>/g)].map(m => m[1]);
    if (!blocks.length) continue;
    const css = blocks.join('\n');

    /* every rule that contains a literal colour */
    for (const rule of css.matchAll(/([^{}]+)\{([^{}]*)\}/g)) {
      const sel = rule[1].trim().replace(/\s+/g, ' ');
      const decl = rule[2];
      const lits = [...decl.matchAll(/#[0-9a-fA-F]{3,8}\b/g)].map(m => m[0].toLowerCase());
      const rgbs = [...decl.matchAll(/rgba?\(\s*\d+\s*,\s*\d+\s*,\s*\d+\s*(?:,\s*[\d.]+\s*)?\)/g)].map(m => m[0].replace(/\s+/g, ''));
      if (!lits.length && !rgbs.length) continue;
      total++;
      const onDark = cfg.dark.some(d => sel.includes(d));
      const note = onDark ? 'on a permanently-dark surface - fine' : 'ON A THEMED SURFACE - check';
      console.log(`  ${path.basename(f)}`);
      console.log(`     ${sel.slice(0, 88)}`);
      console.log(`     ${[...new Set([...lits, ...rgbs])].join(' ')}`);
      console.log(`     ${note}`);
    }
  }
  if (!total) console.log('  no literal colours at all');
}
