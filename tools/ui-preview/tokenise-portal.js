/**
 * Tokenise the customer portal's own stylesheet.
 *
 * user-theme.css keeps the portal's layout and components, but every colour
 * now resolves from a --ds-* token. The tricky part is the dark rail: the
 * theme brand is navy in light mode, which would vanish against the rail's
 * dark background — so rail accents use --brand-on-dark, a light tint of the
 * brand that reads on dark in both themes.
 */
const fs = require('fs');
const path = require('path');

const FILE = path.resolve(__dirname, '..', '..', 'app', 'assets', 'css', 'user-theme.css');

/* [from, to] — applied in order, each must match exactly once. */
const MAP = [
  /* Logo + avatar: the brand gradient, and brand ink so the label flips
     correctly in dark mode (the brand is a light blue there). */
  ['background: linear-gradient(135deg,#2563eb,#7c3aed);',
   'background: linear-gradient(135deg, var(--ds-brand), var(--ds-violet));'],
  ['.cp-logo-icon {\n    width: 36px; height: 36px; border-radius: 9px;',
   '.cp-logo-icon {\n    width: 36px; height: 36px; border-radius: 9px;'],
  ['display: flex; align-items: center; justify-content: center;\n    font-size: 16px; color: #fff; flex-shrink: 0;',
   'display: flex; align-items: center; justify-content: center;\n    font-size: 16px; color: var(--ds-brand-ink); flex-shrink: 0;'],
  ['.cp-logo-text { font-size: 15px; font-weight: 700; color: #fff; }',
   '.cp-logo-text { font-size: 15px; font-weight: 700; color: var(--text-sidebar-hover); }'],
  ['.cp-logo-sub  { font-size: 10px; color: #64748b; }',
   '.cp-logo-sub  { font-size: 10px; color: var(--text-sidebar); }'],

  /* The rail's nav label was #475569 — near-black on a near-black rail. */
  ['.cp-nav-label {\n    font-size: 10px; font-weight: 700; text-transform: uppercase;\n    letter-spacing: 1px; color: #475569;',
   '.cp-nav-label {\n    font-size: 10px; font-weight: 700; text-transform: uppercase;\n    letter-spacing: 1px; color: var(--text-sidebar);'],
  ['.cp-nav-link i { width: 16px; text-align: center; font-size: 14px; color: #64748b; flex-shrink: 0; }',
   '.cp-nav-link i { width: 16px; text-align: center; font-size: 14px; color: var(--text-sidebar); flex-shrink: 0; }'],
  ['.cp-nav-link:hover { background: rgba(59,130,246,0.15); color: #fff; }',
   '.cp-nav-link:hover { background: color-mix(in srgb, var(--ds-brand) 18%, transparent); color: var(--text-sidebar-hover); }'],
  ['.cp-nav-link:hover i { color: #60a5fa; }',
   '.cp-nav-link:hover i { color: var(--brand-on-dark); }'],
  ['.cp-nav-link.active { background: #2563eb; color: #fff; font-weight: 600; }',
   '.cp-nav-link.active { background: var(--ds-brand); color: var(--ds-brand-ink); font-weight: 600; }'],
  ['.cp-nav-link.active i { color: #bfdbfe; }',
   '.cp-nav-link.active i { color: var(--ds-brand-ink); }'],
  ['.cp-nav-link.danger { color: #f87171; }',
   '.cp-nav-link.danger { color: var(--ds-danger); }'],
  ['.cp-nav-link.danger:hover { background: rgba(239,68,68,0.15); color: #ef4444; }',
   '.cp-nav-link.danger:hover { background: color-mix(in srgb, var(--ds-danger) 18%, transparent); color: var(--ds-danger); }'],

  /* User card */
  ['font-weight: 700; color: #fff; font-size: 14px; flex-shrink: 0;',
   'font-weight: 700; color: var(--ds-brand-ink); font-size: 14px; flex-shrink: 0;'],
  ['.cp-user-name  { font-size: 13px; font-weight: 600; color: #f1f5f9; }',
   '.cp-user-name  { font-size: 13px; font-weight: 600; color: var(--text-sidebar-hover); }'],
  ['.cp-user-plan  { font-size: 11px; color: #64748b; }',
   '.cp-user-plan  { font-size: 11px; color: var(--text-sidebar); }'],

  /* Topbar */
  ['.cp-topbar-title { font-size: 15px; font-weight: 700; color: #f1f5f9; }',
   '.cp-topbar-title { font-size: 15px; font-weight: 700; color: var(--text-sidebar-hover); }'],
  ['color: #94a3b8; font-size: 15px; cursor: pointer;',
   'color: var(--text-sidebar); font-size: 15px; cursor: pointer;'],
  ['.cp-icon-btn:hover { background: rgba(255,255,255,0.08); color: #f1f5f9; }',
   '.cp-icon-btn:hover { background: rgba(255,255,255,0.08); color: var(--text-sidebar-hover); }'],

  /* Badges */
  ['.cb-green  { background: #dcfce7; color: #16a34a; }',
   '.cb-green  { background: var(--ds-success-soft); color: var(--ds-success); }'],
  ['.cb-red    { background: #fee2e2; color: #dc2626; }',
   '.cb-red    { background: var(--ds-danger-soft); color: var(--ds-danger); }'],
  ['.cb-amber  { background: #fef9c3; color: #92400e; }',
   '.cb-amber  { background: var(--ds-warning-soft); color: var(--ds-warning); }'],
  ['.cb-blue   { background: #dbeafe; color: #1d4ed8; }',
   '.cb-blue   { background: var(--ds-brand-soft); color: var(--ds-brand-active); }'],
  ['.cb-gray   { background: #f1f5f9; color: #64748b; }',
   '.cb-gray   { background: var(--ds-surface-3); color: var(--ds-ink-2); }'],
  ['.cb-purple { background: #ede9fe; color: #6d28d9; }',
   '.cb-purple { background: var(--ds-violet-soft); color: var(--ds-violet); }'],

  /* Buttons */
  ['.cp-btn-primary  { background: var(--primary); color: #fff; }',
   '.cp-btn-primary  { background: var(--ds-brand); color: var(--ds-brand-ink); }'],
  ['.cp-btn-green    { background: #16a34a; color: #fff; }',
   '.cp-btn-green    { background: var(--ds-success); color: var(--ds-ink-inverse); }'],
  ['.cp-btn-red      { background: #dc2626; color: #fff; }',
   '.cp-btn-red      { background: var(--ds-danger); color: var(--ds-ink-inverse); }'],

  /* Table — the header follows the admin's table style, and the cell loses
     its own background so the shared stripe and hover can show through. */
  ['.cp-table th { padding: 10px 14px; background: #1e3a5f; color: #fff; text-align: left; font-size: 11px; font-weight: 700; text-transform: uppercase; letter-spacing: 0.4px; white-space: nowrap; }',
   '.cp-table th { padding: 10px 14px; background: var(--ds-table-head-bg); color: var(--ds-table-head-ink); text-align: left; font-size: 12px; font-weight: 700; text-transform: uppercase; letter-spacing: 0.04em; white-space: nowrap; }'],
  ['.cp-table td { padding: 10px 14px; border-bottom: 1px solid var(--border); color: var(--text-primary); background: var(--bg-card); }',
   '.cp-table td { padding: 10px 14px; border-bottom: 1px solid var(--border); color: var(--text-primary); }'],
  ['.cp-table tbody tr:hover td { background: rgba(37,99,235,0.04); }',
   '.cp-table tbody tr:hover td { background: var(--ds-table-hover); }'],

  /* Inputs */
  ['.cp-input:focus { border-color: var(--primary); box-shadow: 0 0 0 3px rgba(37,99,235,0.13); }',
   '.cp-input:focus { border-color: var(--ds-brand); box-shadow: 0 0 0 3px var(--ds-brand-soft); }'],

  /* Alerts */
  ['.ca-success { background: rgba(16,185,129,0.1); color: #10b981; border-color: rgba(16,185,129,0.25); }',
   '.ca-success { background: color-mix(in srgb, var(--ds-success) 10%, transparent); color: var(--ds-success); border-color: color-mix(in srgb, var(--ds-success) 25%, transparent); }'],
  ['.ca-danger  { background: rgba(239,68,68,0.1);  color: #ef4444;  border-color: rgba(239,68,68,0.25); }',
   '.ca-danger  { background: color-mix(in srgb, var(--ds-danger) 10%, transparent);  color: var(--ds-danger);  border-color: color-mix(in srgb, var(--ds-danger) 25%, transparent); }'],
  ['.ca-info    { background: rgba(59,130,246,0.1);  color: #3b82f6;  border-color: rgba(59,130,246,0.25); }',
   '.ca-info    { background: color-mix(in srgb, var(--ds-info) 10%, transparent);  color: var(--ds-info);  border-color: color-mix(in srgb, var(--ds-info) 25%, transparent); }'],
  ['.ca-warning { background: rgba(245,158,11,0.1);  color: #f59e0b;  border-color: rgba(245,158,11,0.25); }',
   '.ca-warning { background: color-mix(in srgb, var(--ds-warning) 10%, transparent);  color: var(--ds-warning);  border-color: color-mix(in srgb, var(--ds-warning) 25%, transparent); }'],

  /* Ticket bubble */
  ['.tb-customer { background: #dbeafe; color: #1e3a5f; margin-left: auto; border-radius: 12px 12px 2px 12px; }',
   '.tb-customer { background: var(--ds-brand-soft); color: var(--ds-brand-active); margin-left: auto; border-radius: 12px 12px 2px 12px; }'],

  /* Expiry bar */
  ['.exp-good   { background: linear-gradient(90deg,#10b981,#34d399); }',
   '.exp-good   { background: linear-gradient(90deg, var(--ds-success), color-mix(in srgb, var(--ds-success) 55%, #ffffff)); }'],
  ['.exp-warn   { background: linear-gradient(90deg,#f59e0b,#fbbf24); }',
   '.exp-warn   { background: linear-gradient(90deg, var(--ds-warning), color-mix(in srgb, var(--ds-warning) 55%, #ffffff)); }'],
  ['.exp-danger { background: linear-gradient(90deg,#ef4444,#f87171); }',
   '.exp-danger { background: linear-gradient(90deg, var(--ds-danger), color-mix(in srgb, var(--ds-danger) 55%, #ffffff)); }'],
];

let css = fs.readFileSync(FILE, 'utf8');
let applied = 0;
const missed = [];

for (const [from, to] of MAP) {
  if (from === to) continue;
  const n = css.split(from).length - 1;
  if (n === 0) { missed.push(from.slice(0, 70)); continue; }
  css = css.split(from).join(to);
  applied += n;
}

fs.writeFileSync(FILE, css);

console.log(`user-theme.css: ${applied} replacement(s) applied`);
if (missed.length) {
  console.log(`\nNOT FOUND (${missed.length}):`);
  missed.forEach(m => console.log('  ' + m));
}

/* what literals are left? */
const left = [...new Set([...css.matchAll(/#[0-9a-fA-F]{3,8}\b/g)].map(m => m[0].toLowerCase()))];
const leftRgb = [...new Set([...css.matchAll(/rgba?\([^)]*\)/g)].map(m => m[0]))];
console.log(`\nhex left   : ${left.join(' ') || '(none)'}`);
console.log(`rgba left   : ${leftRgb.join(' ') || '(none)'}`);
