/**
 * The shared semantic map: legacy hex colour -> design-system token.
 *
 * Every legacy shade in the product, grouped by what it MEANT. The shades
 * inside a family (Tailwind's emerald-500 vs emerald-600, red-500 vs
 * red-700) collapse onto one token: the shade was decoration, the meaning
 * was "success" / "danger" / "brand".
 */

/* hex -> token */
const HEX = {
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
  '#f0fff4': '--ds-success-soft', '#f0f9ff': '--ds-info-soft', '#eee': '--ds-line-soft',

  /* The remaining Tailwind steps and the two flat-UI classics. Same
     families, one more shade of each. */
  '#2ecc71': '--ds-success', '#e74c3c': '--ds-danger',
  '#cffafe': '--ds-info-soft', '#06b6d4': '--ds-info', '#0ea5e9': '--ds-info',
  '#0369a1': '--ds-info', '#1e3a5f': '--ds-brand-2',
  '#ddd': '--ds-line', '#fef3c7': '--ds-warning-soft', '#86efac': '--ds-success',
  '#60a5fa': '--ds-accent', '#93c5fd': '--ds-accent', '#fff7ed': '--ds-warning-soft',
  '#ea580c': '--ds-warning', '#854d0e': '--ds-warning', '#14532d': '--ds-success',
  '#ddd6fe': '--ds-violet-soft',
};

/* rgba(r,g,b,a) -> color-mix(in srgb, var(--token) N%, transparent) */
const RGBA = {
  '37,99,235': '--ds-brand', '16,185,129': '--ds-success', '239,68,68': '--ds-danger',
  '59,130,246': '--ds-accent', '245,158,11': '--ds-warning', '100,116,139': '--ds-ink-3',
  '220,38,38': '--ds-danger', '15,23,42': '--ds-ink', '148,163,184': '--ds-ink-3',
  '139,92,246': '--ds-violet', '13,148,136': '--ds-success', '22,163,74': '--ds-success',
  '217,119,6': '--ds-warning', '16,35,58': '--ds-ink', '16,32,56': '--ds-ink',
  '124,58,237': '--ds-violet',
};

/* #fff means different things depending on the property. */
function whiteToken(prop) {
  if (prop.startsWith('--')) {
    if (/(card|bg|surface|panel|white)/i.test(prop)) return '--ds-surface';
    return '--ds-ink-inverse';
  }
  if (prop === 'color' || prop === 'text-decoration-color') return '--ds-ink-inverse';
  if (prop === 'background' || prop === 'background-color') return '--ds-surface';
  return '--ds-ink-inverse';
}

/**
 * Rewrite the colour literals in a chunk of CSS.
 * `prop` is the property the value belongs to, or null when unknown.
 */
function tokenise(css, prop, stats, onSkip) {
  let v = css;

  v = v.replace(/rgba?\(\s*(\d+)\s*,\s*(\d+)\s*,\s*(\d+)\s*,\s*([\d.]+)\s*\)/gi, (m, r, g, b, a) => {
    const token = RGBA[`${r},${g},${b}`];
    if (!token) return m;                 /* white and black stay put */
    stats.rgba++;
    return `color-mix(in srgb, var(${token}) ${Math.round(parseFloat(a) * 100)}%, transparent)`;
  });

  v = v.replace(/#fff(?:fff)?\b/gi, () => { stats.white++; return `var(${whiteToken(prop || '')})`; });

  v = v.replace(/#([0-9a-fA-F]{3,8})\b/g, (m, hex) => {
    const token = HEX['#' + hex.toLowerCase()];
    if (!token) { if (onSkip) onSkip('#' + hex.toLowerCase()); return m; }
    stats.hex++;
    return `var(${token})`;
  });

  return v;
}

module.exports = { HEX, RGBA, whiteToken, tokenise };
