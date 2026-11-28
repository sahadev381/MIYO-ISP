/**
 * Legacy-variable sweep.
 *
 * The colour sweep turned every hard-coded hex into a token, but a lot of
 * pages still asked for the OLD palette by name: var(--border-color),
 * var(--text-muted), var(--bg-card) … Those are theme.css's legacy slate
 * variables, not the design system's navy — so 36 pages still painted
 * themselves the old colour even though everything around them had moved.
 *
 * This maps those names onto the --ds-* equivalents, so the last of the
 * old palette goes with them.
 */
const fs = require('fs');
const path = require('path');

const ROOT = path.resolve(__dirname, '..', '..', 'app');
const DRY = process.argv.includes('--dry');

const MAP = {
  'bg-card': '--ds-surface',
  'bg-card-solid': '--ds-surface',
  'bg-input': '--ds-surface-2',
  'bg-table-row': '--ds-surface',
  'bg-table-row-alt': '--ds-table-stripe',
  'bg-table-row-hover': '--ds-table-hover',
  'border-color': '--ds-line',
  'border-input': '--ds-line-strong',
  'border-strong': '--ds-line-strong',
  'text-primary': '--ds-ink',
  'text-main': '--ds-ink',
  'text-secondary': '--ds-ink-2',
  'text-muted': '--ds-ink-3',
  'shadow-sm': '--ds-shadow-sm',
  'shadow': '--ds-shadow-md',
  'shadow-lg': '--ds-shadow-lg',
  'font-sans': '--ds-font-ui',
  'primary': '--ds-brand',
  'accent': '--ds-brand',
};

function walk(dir, out = []) {
  for (const e of fs.readdirSync(dir, { withFileTypes: true })) {
    if (e.name === 'vendor' || e.name === 'deploy') continue;
    const p = path.join(dir, e.name);
    if (e.isDirectory()) walk(p, out);
    else if (e.name.endsWith('.php')) out.push(p);
  }
  return out;
}

const stats = { files: 0, replaced: 0 };
const unmapped = new Map();

for (const f of walk(ROOT)) {
  const rel = path.relative(ROOT, f).replace(/\\/g, '/');
  /* the separate surfaces keep their own palette */
  if (/^(payment|monitoring|license|customer\/|cashdesk\/)/.test(rel)) continue;

  const src = fs.readFileSync(f, 'utf8');
  if (!/includes\/(header|topbar)\.php/.test(src)) continue;

  const out = src.replace(/(<style[^>]*>)([\s\S]*?)(<\/style>)/gi, (m, open, css, close) => {
    const next = css.replace(/var\(--([a-z0-9-]+)\)/gi, (mm, name) => {
      const key = name.toLowerCase();
      if (key.startsWith('ds-')) return mm;
      const token = MAP[key];
      if (!token) { if (!unmapped.has(key)) unmapped.set(key, rel); return mm; }
      stats.replaced++;
      return `var(${token})`;
    });
    return open + next + close;
  });

  if (out !== src) {
    stats.files++;
    if (!DRY) fs.writeFileSync(f, out);
  }
}

console.log(`files changed      : ${stats.files}`);
console.log(`var() replaced     : ${stats.replaced}`);
if (unmapped.size) {
  console.log(`\nno mapping for (left alone):`);
  for (const [k, rel] of unmapped) console.log(`  --${k}   e.g. ${rel}`);
}
if (!DRY) console.log('\nwritten');
