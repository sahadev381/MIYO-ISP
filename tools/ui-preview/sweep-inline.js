/**
 * Token sweep for INLINE style attributes.
 *
 * The `<style>` sweep covered 51 files, but a lot of colour is still written
 * straight into markup: 843 inline styles in the admin pages alone, plus
 * 102 in the customer portal and 17 in the cashdesk. Those are the last
 * places where the theme cannot reach.
 *
 * Scope: only files that load the design-system stylesheets — a page that
 * does not would render `var(--ds-*)` as nothing.
 */
const fs = require('fs');
const path = require('path');
const { tokenise } = require('./token-map.js');

const ROOT = path.resolve(__dirname, '..', '..', 'app');
const DRY = process.argv.includes('--dry');

/* Never touched: separate surfaces that do not load the design system, and
   code that no longer runs. */
const NEVER = ['vendor/', 'deploy/', 'tools/', 'storage/', 'uploads/', 'templates/',
  'payment/', 'monitoring/', 'license/', 'includes/sidebar_befor_system.php'];

function walk(dir, out = []) {
  for (const e of fs.readdirSync(dir, { withFileTypes: true })) {
    if (e.name === 'vendor' || e.name === 'deploy') continue;
    const p = path.join(dir, e.name);
    if (e.isDirectory()) walk(p, out);
    else if (e.name.endsWith('.php')) out.push(p);
  }
  return out;
}

const loadsDesignSystem = src =>
  /includes\/(header|topbar|user-header)\.php/.test(src) ||
  /cashdesk\/header\.php/.test(src) ||
  /assets\/css\/ds\//.test(src);

const stats = { files: 0, hex: 0, rgba: 0, white: 0 };
const skipped = new Map();

for (const f of walk(ROOT)) {
  const rel = path.relative(ROOT, f).replace(/\\/g, '/');
  if (NEVER.some(n => rel.startsWith(n))) continue;

  const src = fs.readFileSync(f, 'utf8');
  if (!loadsDesignSystem(src)) continue;

  /* only style="..." attributes — a colour in a <style> block is handled by
     the other sweep, and one in a JS string is not ours to touch */
  let out = src.replace(/style="([^"]*)"/g, (m, value) => {
    if (!/#[0-9a-fA-F]{3,8}\b|rgba?\(\s*\d/.test(value)) return m;
    const next = tokenise(value, null, stats, h => skipped.set(h, rel));
    return `style="${next}"`;
  });

  if (out !== src) {
    stats.files++;
    if (!DRY) fs.writeFileSync(f, out);
  }
}

console.log(`files changed          : ${stats.files}`);
console.log(`hex -> var(--ds-*)     : ${stats.hex}`);
console.log(`rgba -> color-mix()   : ${stats.rgba}`);
console.log(`#fff -> context token : ${stats.white}`);
if (skipped.size) {
  console.log(`\nnot mapped (${skipped.size}):`);
  for (const [hex, rel] of skipped) console.log(`  ${hex.padEnd(10)} e.g. ${rel}`);
}
if (!DRY) console.log('\nwritten');
