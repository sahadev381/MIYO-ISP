/**
 * Tokenise the customer portal's PHP-level stylesheets.
 *
 * Same semantic map as the admin sweep, scoped to the portal:
 *   app/includes/user-header.php   (the shell + the AI chat widget)
 *   app/customer/*.php             (login, renew, router, …)
 *
 * Two things deliberately stay literal:
 *   • rgba(255,255,255,…) — a white overlay on a dark rail or a dark hero.
 *     Mapping it to --ds-ink-inverse would make it dark in dark mode and
 *     the element would vanish.
 *   • the login page's dark hero gradient — it is the page's own identity.
 */
const fs = require('fs');
const path = require('path');

const ROOT = path.resolve(__dirname, '..', '..', 'app');

/* hex -> token */
const MAP = {
  '#2563eb': '--ds-brand', '#3b82f6': '--ds-accent', '#1d4ed8': '--ds-brand-active',
  '#10b981': '--ds-success', '#4ade80': '--ds-success',
  '#16a34a': '--ds-success', '#059669': '--ds-success',
  '#ef4444': '--ds-danger', '#f87171': '--ds-danger', '#dc2626': '--ds-danger',
  '#f59e0b': '--ds-warning', '#d97706': '--ds-warning', '#b45309': '--ds-warning',
  '#7c3aed': '--ds-violet', '#6d28d9': '--ds-violet', '#8b5cf6': '--ds-violet',
  '#3b82f6 ': '--ds-accent',
  '#475569': '--ds-ink-2', '#0f172a': '--ds-ink', '#1e293b': '--ds-ink',
  '#64748b': '--ds-ink-3', '#94a3b8': '--ds-ink-3',
  '#f1f5f9': '--ds-surface-2', '#f8fafc': '--ds-surface-2', '#f6f9fd': '--ds-surface-2',
  '#e2e8f0': '--ds-line', '#dde5ef': '--ds-line',
  '#eff6ff': '--ds-brand-soft', '#dbeafe': '--ds-brand-soft',
  '#dcfce7': '--ds-success-soft', '#fee2e2': '--ds-danger-soft',
  '#fef9c3': '--ds-warning-soft', '#ede9fe': '--ds-violet-soft',
};

/* rgba(r,g,b,a) -> color-mix(in srgb, var(--token) N%, transparent) */
const RGBA = {
  '37,99,235': '--ds-brand', '59,130,246': '--ds-accent',
  '16,185,129': '--ds-success', '239,68,68': '--ds-danger',
  '245,158,11': '--ds-warning',
};

const files = [];
const custDir = path.join(ROOT, 'customer');
for (const e of fs.readdirSync(custDir)) if (e.endsWith('.php')) files.push(path.join(custDir, e));
files.push(path.join(ROOT, 'includes', 'user-header.php'));

function whiteToken(prop) {
  if (prop.startsWith('--')) return '--ds-ink-inverse';
  if (prop === 'color') return '--ds-ink-inverse';
  if (prop === 'background' || prop === 'background-color') return '--ds-surface';
  return '--ds-ink-inverse';
}

const stats = { hex: 0, rgba: 0, white: 0 };
const skipped = new Set();

for (const f of files) {
  let src = fs.readFileSync(f, 'utf8');
  const out = src.replace(/(<style[^>]*>)([\s\S]*?)(<\/style>)/gi, (m, open, css, close) => {
    const next = css.replace(/([a-z-]+)\s*:\s*([^;{}]*)(;)/gi, (full, prop, value, semi) => {
      let v = value;

      v = v.replace(/rgba?\(\s*(\d+)\s*,\s*(\d+)\s*,\s*(\d+)\s*,\s*([\d.]+)\s*\)/gi, (mm, r, g, b, a) => {
        const token = RGBA[`${r},${g},${b}`];
        if (!token) return mm;             /* white and black stay put */
        stats.rgba++;
        return `color-mix(in srgb, var(${token}) ${Math.round(parseFloat(a) * 100)}%, transparent)`;
      });

      v = v.replace(/#fff(?:fff)?\b/gi, () => { stats.white++; return `var(${whiteToken(prop.toLowerCase())})`; });

      v = v.replace(/#([0-9a-fA-F]{3,8})\b/g, (mm, hex) => {
        const token = MAP['#' + hex.toLowerCase()];
        if (!token) { skipped.add('#' + hex.toLowerCase()); return mm; }
        stats.hex++;
        return `var(${token})`;
      });

      return `${prop}:${v}${semi}`;
    });
    return open + next + close;
  });
  if (out !== src) fs.writeFileSync(f, out);
}

console.log(`portal files processed : ${files.length}`);
console.log(`hex -> var(--ds-*)      : ${stats.hex}`);
console.log(`rgba -> color-mix()    : ${stats.rgba}`);
console.log(`#fff -> context token  : ${stats.white}`);
if (skipped.size) console.log(`left literal: ${[...skipped].join(' ')}`);
