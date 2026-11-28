/**
 * Token sweep — rewrite the legacy hard-coded colours in page-level
 * <style> blocks to design-system tokens.
 *
 * Why: 49 admin pages carry their own stylesheet with 1181 hard-coded hex
 * values. A page's <style> sits after the design-system stylesheets in the
 * document, so those literals win the cascade — which is why 49 pages ignore
 * the theme, ignore the dark mode, and look different from the shell.
 *
 * Scope: only files that actually load the design-system stylesheets
 * (they include includes/header.php or includes/topbar.php), plus the shared
 * admin includes. The customer portal, the cashdesk and the public payment
 * pages do NOT load the DS stylesheets, so `var(--ds-*)` would resolve to
 * nothing there — they are left alone.
 *
 * Run:  node tools/ui-preview/sweep-tokens.js [--dry]
 */
const fs = require('fs');
const path = require('path');

const ROOT = path.resolve(__dirname, '..', '..', 'app');
const DRY = process.argv.includes('--dry');

/* Files that render inside the admin shell but do not include it themselves. */
const SHARED_ADMIN = new Set([
  'includes/entity_modal.php',
  'includes/permission_ui.php',
  'includes/ticket_ui.php',
  'report/report_styles.php',
]);

/* Never touched: separate surfaces, or code that no longer runs. */
const NEVER = [
  'vendor/', 'deploy/', 'tools/', 'storage/', 'uploads/', 'templates/',
  'payment/', 'customer/', 'cashdesk/', 'monitoring/', 'license/',
  'includes/user-header.php',
  'includes/sidebar_befor_system.php',   // dead file, 0 references
];

/* ── The map ───────────────────────────────────────────────────────────────
   Every legacy hex in the product, grouped by what it MEANT. The shades
   inside a family (Tailwind's emerald-500 vs emerald-600, red-500 vs
   red-700) collapse onto one token: the shade was decoration, the
   meaning was "success" / "danger" / "brand". */
const MAP = {
  /* brand / blue */
  '#2563eb': '--ds-brand', '#3b82f6': '--ds-accent', '#1d4ed8': '--ds-brand-active',
  '#1e4e8c': '--ds-brand', '#1e40af': '--ds-brand-active', '#1e3a8a': '--ds-brand-active',
  '#4a76ab': '--ds-brand-3', '#2f6099': '--ds-brand-2',
  '#dbeafe': '--ds-brand-soft', '#eff6ff': '--ds-brand-soft', '#f0f7ff': '--ds-brand-soft',
  '#e0eaff': '--ds-brand-soft', '#bfdbfe': '--ds-brand-soft-line',

  /* success */
  '#16a34a': '--ds-success', '#059669': '--ds-success', '#047857': '--ds-success',
  '#15803d': '--ds-success', '#10b981': '--ds-success', '#0f766e': '--ds-success',
  '#0d9488': '--ds-success', '#1e7a52': '--ds-success',
  '#dcfce7': '--ds-success-soft', '#f0fdf4': '--ds-success-soft', '#4ade80': '--ds-success-soft',
  '#e7f4ed': '--ds-success-soft', '#bbf7d0': '--ds-success-line',

  /* danger */
  '#dc2626': '--ds-danger', '#ef4444': '--ds-danger', '#b91c1c': '--ds-danger',
  '#f87171': '--ds-danger', '#b43535': '--ds-danger',
  '#fee2e2': '--ds-danger-soft', '#fff1f2': '--ds-danger-soft', '#fff0f0': '--ds-danger-soft',
  '#fef2f2': '--ds-danger-soft', '#fca5a5': '--ds-danger-soft', '#fbe9e9': '--ds-danger-soft',
  '#fecaca': '--ds-danger-line', '#fecdd3': '--ds-danger-line',

  /* warning */
  '#b45309': '--ds-warning', '#d97706': '--ds-warning', '#f59e0b': '--ds-warning',
  '#92400e': '--ds-warning', '#c2410c': '--ds-warning', '#a16207': '--ds-warning',
  '#f97316': '--ds-warning',
  '#fef9c3': '--ds-warning-soft', '#ffedd5': '--ds-warning-soft',

  /* violet */
  '#7c3aed': '--ds-violet', '#6d28d9': '--ds-violet', '#8b5cf6': '--ds-violet',
  '#5b21b6': '--ds-violet', '#ede9fe': '--ds-violet-soft',

  /* info / cyan */
  '#0891b2': '--ds-info', '#0e7490': '--ds-info', '#1e6fa8': '--ds-info',

  /* ink */
  '#1e293b': '--ds-ink', '#0f172a': '--ds-ink', '#16233a': '--ds-ink',
  '#475569': '--ds-ink-2', '#64748b': '--ds-ink-3', '#94a3b8': '--ds-ink-3',
  '#7b889b': '--ds-ink-3', '#444': '--ds-ink-2', '#333': '--ds-ink-2', '#666': '--ds-ink-3',

  /* lines and surfaces */
  '#e2e8f0': '--ds-line', '#dce3ec': '--ds-line', '#dde5ef': '--ds-line', '#e5ebf3': '--ds-line',
  '#cbd5e1': '--ds-line-strong', '#d1d9e0': '--ds-line-strong',
  '#f1f5f9': '--ds-surface-2', '#f8fafc': '--ds-surface-2', '#f7f9fc': '--ds-surface-2',
  '#fafbfc': '--ds-surface-2', '#f6f9fd': '--ds-surface-2', '#e9eef5': '--ds-surface-2',
  '#eef2f7': '--ds-surface-3', '#f3f6fa': '--ds-canvas',
  '#f0fff4': '--ds-success-soft', '#f0f9ff': '--ds-info-soft', '#f6f9fd': '--ds-surface-2',
  '#eee': '--ds-line-soft',
};

/* rgba() carries an alpha that var() cannot hold — color-mix() can. */
const RGBA = {
  '37,99,235': '--ds-brand', '16,185,129': '--ds-success', '239,68,68': '--ds-danger',
  '59,130,246': '--ds-accent', '245,158,11': '--ds-warning', '100,116,139': '--ds-ink-3',
  '220,38,38': '--ds-danger', '15,23,42': '--ds-ink', '148,163,184': '--ds-ink-3',
  '139,92,246': '--ds-violet', '13,148,136': '--ds-success', '22,163,74': '--ds-success',
  '217,119,6': '--ds-warning', '16,35,58': '--ds-ink', '16,32,56': '--ds-ink',
  '124,58,237': '--ds-violet',
};

const BACKUP = path.resolve(process.env.TEMP || '.', 'isp-token-sweep-backup');

function walk(dir, out = []) {
  for (const e of fs.readdirSync(dir, { withFileTypes: true })) {
    const p = path.join(dir, e.name);
    if (e.isDirectory()) walk(p, out);
    else if (e.name.endsWith('.php')) out.push(p);
  }
  return out;
}

function inScope(rel) {
  if (NEVER.some(n => rel.replace(/\\/g, '/').startsWith(n))) return false;
  return true;
}

function loadsDesignSystem(src) {
  return /includes\/header\.php|includes\/topbar\.php/.test(src) ||
         /assets\/css\/ds\//.test(src);
}

/* #fff means different things depending on the property. */
function whiteToken(prop) {
  /* A custom property that names a surface is a surface, not inverted ink. */
  if (prop.startsWith('--')) {
    if (/(card|bg|surface|panel|white)/i.test(prop)) return '--ds-surface';
    return '--ds-ink-inverse';
  }
  if (prop === 'color' || prop === 'text-decoration-color') return '--ds-ink-inverse';
  if (prop === 'background' || prop === 'background-color') return '--ds-surface';
  if (prop.startsWith('border')) return '--ds-ink-inverse';
  return '--ds-ink-inverse';
}

const stats = { files: 0, hex: 0, rgba: 0, white: 0, skipped: [] };

function rewriteCss(css, rel) {
  return css.replace(/([a-z-]+)\s*:\s*([^;{}]*)(;)/gi, (full, prop, value, semi) => {
    let v = value;

    /* rgba(r,g,b,a) -> color-mix(in srgb, var(--token) X%, transparent) */
    v = v.replace(/rgba?\(\s*(\d+)\s*,\s*(\d+)\s*,\s*(\d+)\s*,\s*([\d.]+)\s*\)/gi, (m, r, g, b, a) => {
      const token = RGBA[`${r},${g},${b}`];
      if (!token) return m;
      const pct = Math.round(parseFloat(a) * 100);
      stats.rgba++;
      return `color-mix(in srgb, var(${token}) ${pct}%, transparent)`;
    });

    /* #fff / #ffffff — meaning depends on the property */
    v = v.replace(/#fff(?:fff)?\b/gi, () => {
      const tok = whiteToken(prop.toLowerCase());
      stats.white++;
      return `var(${tok})`;
    });

    /* the rest: exact map */
    v = v.replace(/#([0-9a-fA-F]{3,8})\b/g, (m, hex) => {
      const token = MAP['#' + hex.toLowerCase()];
      if (!token) {
        if (!stats.skipped.some(s => s.hex === '#' + hex.toLowerCase())) {
          stats.skipped.push({ hex: '#' + hex.toLowerCase(), rel });
        }
        return m;
      }
      stats.hex++;
      return `var(${token})`;
    });

    return `${prop}:${v}${semi}`;
  });
}

const targets = [];
for (const f of walk(ROOT)) {
  const rel = path.relative(ROOT, f).replace(/\\/g, '/');
  if (!inScope(rel)) continue;
  const src = fs.readFileSync(f, 'utf8');
  const shared = SHARED_ADMIN.has(rel);
  if (!shared && !loadsDesignSystem(src)) continue;
  if (!/<style[^>]*>/.test(src)) continue;
  targets.push({ f, rel, src });
}

console.log(`scope: ${targets.length} files (admin shell + shared admin includes)\n`);

for (const t of targets) {
  let out = t.src.replace(/(<style[^>]*>)([\s\S]*?)(<\/style>)/gi, (m, open, css, close) => {
    if (/var\(--ds-/.test(css) && !/#[0-9a-fA-F]{3,8}\b/.test(css)) return m;
    return open + rewriteCss(css, t.rel) + close;
  });
  if (out !== t.src) {
    stats.files++;
    if (!DRY) {
      /* The key must be unique: finance/dashboard.php and finance_dashboard.php
         would otherwise share a backup name and overwrite each other. */
      const bak = path.join(BACKUP, t.rel.replace(/[\\/]/g, '__').replace(/[^a-zA-Z0-9._-]/g, '_'));
      fs.mkdirSync(path.dirname(bak), { recursive: true });
      fs.writeFileSync(bak, t.src);
      fs.writeFileSync(t.f, out);
    }
  }
}

console.log(`files changed          : ${stats.files}`);
console.log(`hex -> var(--ds-*)     : ${stats.hex}`);
console.log(`rgba -> color-mix()   : ${stats.rgba}`);
console.log(`#fff -> context token : ${stats.white}`);
if (stats.skipped.length) {
  console.log(`\nnot mapped (left as-is, ${stats.skipped.length}):`);
  stats.skipped.forEach(s => console.log(`  ${s.hex.padEnd(10)} e.g. ${s.rel}`));
}
if (!DRY) console.log(`\noriginals backed up to: ${BACKUP}`);
