<?php /* Shared styles for all report pages */ ?>
<style>
.rp-wrap { padding:10px 0 30px; }
.rp-header { display:flex; align-items:flex-start; justify-content:space-between; flex-wrap:wrap; gap:12px; margin-bottom:18px; }
.rp-title { margin:0; font-size:19px; color:var(--text-primary); display:flex; align-items:center; gap:10px; }
.rp-title i { font-size:18px; }
.rp-subtitle { margin:4px 0 0; font-size:12.5px; color:var(--text-muted); }
.rp-header-actions { display:flex; gap:8px; flex-wrap:wrap; }

/* Filter bar */
.rp-filters { display:flex; align-items:flex-end; gap:10px; flex-wrap:wrap; background:var(--bg-card); border:1px solid var(--border-color); border-radius:12px; padding:14px 16px; margin-bottom:14px; box-shadow:var(--shadow-sm); }
.rp-filter-field { display:flex; flex-direction:column; gap:4px; flex:1; min-width:140px; }
.rp-filter-field label { font-size:10.5px; font-weight:700; text-transform:uppercase; letter-spacing:0.5px; color:var(--text-muted); }
.rp-input { padding:7px 11px; border-radius:8px; border:1.5px solid var(--border-color); background:var(--bg-input); color:var(--text-primary); font-size:12.5px; font-family:var(--font-sans); outline:none; transition:border-color .15s; }
.rp-input:focus { border-color:var(--ds-accent); box-shadow:0 0 0 3px color-mix(in srgb, var(--ds-accent) 13%, transparent); }

/* Summary bar */
.rp-summary { display:flex; align-items:center; gap:16px; padding:8px 16px; background:color-mix(in srgb, var(--ds-accent) 5%, transparent); border:1px solid color-mix(in srgb, var(--ds-accent) 12%, transparent); border-radius:10px; margin-bottom:12px; font-size:13px; color:var(--text-secondary); flex-wrap:wrap; }
.rp-sum-item { display:flex; align-items:center; gap:6px; }
.rp-sum-item strong { color:var(--text-primary); }

/* Buttons */
.rp-btn { display:inline-flex; align-items:center; gap:6px; padding:7px 14px; border-radius:8px; font-size:12.5px; font-weight:600; border:none; cursor:pointer; text-decoration:none; transition:all .15s; font-family:inherit; white-space:nowrap; }
.rp-btn:hover { filter:brightness(0.92); text-decoration:none; transform:translateY(-1px); }
.rp-btn-blue   { background:var(--ds-brand-soft); color:var(--ds-brand-active); }
.rp-btn-green  { background:var(--ds-success-soft); color:var(--ds-success); }
.rp-btn-orange { background:var(--ds-warning-soft); color:var(--ds-warning); }
.rp-btn-gray   { background:var(--bg-card); color:var(--text-secondary); border:1.5px solid var(--border-color); }
.rp-btn-red    { background:var(--ds-danger-soft); color:var(--ds-danger); }

/* Table */
.rp-table-wrap { overflow-x:auto; border-radius:12px; border:1px solid var(--border-color); box-shadow:var(--shadow-sm); margin-bottom:14px; }
.rp-table { width:100%; border-collapse:collapse; font-size:12.5px; }
.rp-table th { padding:10px 13px; text-align:left; color:var(--ds-brand-active); font-size:11px; font-weight:700; text-transform:uppercase; letter-spacing:0.4px; white-space:nowrap; border:none; }
.rp-table td { padding:9px 13px; border-bottom:1px solid var(--border-table); color:var(--text-table); background:var(--bg-table-row); vertical-align:middle; }
.rp-table tbody tr:nth-child(even) td { background:var(--bg-table-row-alt); }
.rp-table tbody tr:hover td { background:var(--bg-table-row-hover) !important; }
.rp-table tr:last-child td { border-bottom:none; }
.rp-num { color:var(--text-muted); font-size:11px; font-weight:700; font-family:monospace; text-align:center; }
td.rp-empty { padding:40px; text-align:center; color:var(--text-muted); }
td.rp-empty i { font-size:32px; display:block; margin-bottom:10px; color:var(--ds-line-strong); }

/* Pagination */
.rp-pagination { display:flex; align-items:center; justify-content:space-between; flex-wrap:wrap; gap:10px; padding:10px 0 4px; }
.rp-page-info { font-size:12px; color:var(--text-muted); }
.rp-page-btns { display:flex; gap:4px; flex-wrap:wrap; }
.rp-page-btn { display:inline-flex; align-items:center; justify-content:center; min-width:32px; height:32px; padding:0 8px; border-radius:7px; border:1.5px solid var(--border-color); background:var(--bg-card); color:var(--text-primary); text-decoration:none; font-size:12.5px; transition:all .15s; }
.rp-page-btn:hover { background:var(--ds-brand); color:var(--ds-ink-inverse); border-color:var(--ds-brand); text-decoration:none; }
.rp-page-btn.active { background:var(--ds-brand); color:var(--ds-ink-inverse); border-color:var(--ds-brand); font-weight:700; }
.rp-page-btn.disabled { opacity:.4; pointer-events:none; }
.rp-page-dot { color:var(--text-muted); padding:0 2px; font-size:13px; }

/* Diff viewer */
.rp-diff-btn { display:inline-flex; align-items:center; gap:4px; padding:2px 8px; border-radius:6px; border:1px solid var(--border-color); background:var(--bg-card); color:var(--text-muted); font-size:10.5px; cursor:pointer; margin-top:4px; font-family:inherit; }
.rp-diff { margin-top:6px; padding:8px; background:var(--bg-table-row-alt); border-radius:7px; font-size:11px; border:1px solid var(--border-color); }
.rp-diff-item { display:inline-block; padding:1px 6px; border-radius:4px; margin:2px 2px; font-family:monospace; }
.rp-diff-item.old { background:var(--ds-danger-soft); color:var(--ds-danger); }
.rp-diff-item.new { background:var(--ds-success-soft); color:var(--ds-success); }

/* Status badge */
.rp-badge { display:inline-flex; align-items:center; gap:4px; padding:2px 9px; border-radius:20px; font-size:10.5px; font-weight:700; text-transform:uppercase; white-space:nowrap; }
.rp-online   { background:var(--ds-success-soft); color:var(--ds-success); }
.rp-offline  { background:var(--ds-surface-2); color:var(--ds-ink-3); }
.rp-active   { background:var(--ds-brand-soft); color:var(--ds-brand-active); }
.rp-expired  { background:var(--ds-danger-soft); color:var(--ds-danger); }
.rp-expiring { background:var(--ds-warning-soft); color:var(--ds-warning); }
</style>
