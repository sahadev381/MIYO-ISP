<?php
/**
 * Shared presentation helpers for the support-ticket pages.
 *
 * Uses the app's design tokens so light/dark themes both work. The `ts-`
 * prefix is deliberate: ticket_dashboard.php still owns the older `tk-`
 * classes and the two must not collide.
 */

function ticket_h($value): string
{
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8');
}

function ticket_status_class(string $status): string
{
    return match ($status) {
        'Open'        => 'ts-open',
        'In Progress' => 'ts-progress',
        'Closed'      => 'ts-closed',
        default       => 'ts-closed',
    };
}

function ticket_priority_class(string $priority): string
{
    return match ($priority) {
        'High'   => 'ts-high',
        'Medium' => 'ts-medium',
        'Low'    => 'ts-low',
        default  => 'ts-medium',
    };
}

/** Avatar/name metadata for one ticket's assignee. */
function ticket_assignment_meta($assigneeId, array $adminMap, int $currentAdminId = 0): array
{
    $id = (int)($assigneeId ?? 0);
    if ($id <= 0 || !isset($adminMap[$id])) {
        return [
            'id'       => 0,
            'label'    => 'Unassigned',
            'initials' => '?',
            'class'    => 'ts-unassigned',
            'is_me'    => false,
        ];
    }
    $name = (string)($adminMap[$id]['username'] ?? ('Admin #' . $id));
    $short = function_exists('mb_substr') ? mb_substr($name, 0, 2, 'UTF-8') : substr($name, 0, 2);
    return [
        'id'       => $id,
        'label'    => $name,
        'initials' => strtoupper($short ?: 'A'),
        'class'    => ($id === $currentAdminId) ? 'ts-mine' : '',
        'is_me'    => ($id === $currentAdminId),
    ];
}

function ticket_ui_css(): void
{
?>
<style>
.ts-wrap { max-width:1240px; }
.ts-head { display:flex; justify-content:space-between; align-items:flex-start; gap:16px; flex-wrap:wrap; margin-bottom:20px; }
.ts-title { margin:0; font-size:20px; font-weight:800; color:var(--text-primary); display:flex; align-items:center; gap:10px; }
.ts-sub { margin:5px 0 0; font-size:12.5px; color:var(--text-muted); line-height:1.5; max-width:680px; }
.ts-actions { display:flex; gap:8px; flex-wrap:wrap; }

.ts-btn { display:inline-flex; align-items:center; justify-content:center; gap:7px; padding:9px 15px;
    border-radius:9px; border:1.5px solid var(--border-color); background:var(--bg-card);
    color:var(--text-secondary); font-size:12.5px; font-weight:700; font-family:inherit;
    text-decoration:none; cursor:pointer; transition:.14s; white-space:nowrap; }
.ts-btn:hover { text-decoration:none; border-color:var(--ds-brand); color:var(--ds-brand); transform:translateY(-1px); }
.ts-btn:disabled { opacity:.45; cursor:not-allowed; transform:none; }
.ts-btn--primary { background:var(--ds-brand); border-color:var(--ds-brand); color:var(--ds-ink-inverse); }
.ts-btn--primary:hover { background:var(--ds-brand-active); border-color:var(--ds-brand-active); color:var(--ds-ink-inverse); }
.ts-btn--danger { border-color:color-mix(in srgb, var(--ds-danger) 25%, transparent); color:var(--ds-danger); background:color-mix(in srgb, var(--ds-danger) 6%, transparent); }
.ts-btn--danger:hover { border-color:var(--ds-danger); color:var(--ds-ink-inverse); background:var(--ds-danger); }
.ts-btn--ghost { background:transparent; }
.ts-btn--sm { padding:6px 11px; font-size:11.5px; border-radius:8px; }

.ts-flash { display:flex; align-items:center; gap:9px; padding:11px 15px; border-radius:10px;
    font-size:12.5px; font-weight:600; margin-bottom:18px; }
.ts-flash--ok { background:color-mix(in srgb, var(--ds-success) 9%, transparent); border:1px solid color-mix(in srgb, var(--ds-success) 25%, transparent); color:var(--ds-success); }
.ts-flash--err { background:color-mix(in srgb, var(--ds-danger) 8%, transparent); border:1px solid color-mix(in srgb, var(--ds-danger) 25%, transparent); color:var(--ds-danger); }

/* ── Stats ── */
.ts-stats { display:grid; grid-template-columns:repeat(auto-fit,minmax(160px,1fr)); gap:13px; margin-bottom:18px; }
.ts-stat { background:var(--bg-card); border:1px solid var(--border-color); border-radius:13px;
    padding:15px 17px; display:flex; align-items:center; gap:12px; box-shadow:var(--shadow-sm); }
.ts-stat-ic { width:42px; height:42px; border-radius:11px; display:flex; align-items:center;
    justify-content:center; font-size:17px; flex-shrink:0; }
.ts-stat-val { font-size:21px; font-weight:800; color:var(--text-primary); line-height:1.1; }
.ts-stat-lbl { font-size:10.5px; font-weight:700; color:var(--text-muted);
    text-transform:uppercase; letter-spacing:.45px; margin-top:3px; }

/* ── Cards ── */
.ts-card { background:var(--bg-card); border:1px solid var(--border-color); border-radius:14px;
    box-shadow:var(--shadow-sm); overflow:hidden; }
.ts-card + .ts-card { margin-top:18px; }
.ts-card-head { display:flex; align-items:center; justify-content:space-between; gap:12px;
    padding:13px 18px; border-bottom:1px solid var(--border-color);
    background:linear-gradient(90deg,color-mix(in srgb, var(--ds-brand) 6%, transparent),transparent); }
.ts-card-head h3 { margin:0; font-size:14px; font-weight:700; color:var(--text-primary);
    display:flex; align-items:center; gap:9px; }
.ts-card-head .ts-muted { font-size:11.5px; color:var(--text-muted); font-weight:600; }
.ts-card-body { padding:18px; }

/* ── Forms ── */
.ts-form-grid { display:grid; grid-template-columns:1.18fr .82fr; gap:18px; align-items:start; }
.ts-side { display:flex; flex-direction:column; gap:18px; }
@media (max-width:980px) { .ts-form-grid, .ts-detail-grid { grid-template-columns:1fr; } }
.ts-detail-grid { display:grid; grid-template-columns:1.45fr .8fr; gap:18px; align-items:start; }

.ts-field { margin-bottom:18px; }
.ts-field:last-child { margin-bottom:0; }
.ts-label { display:block; font-size:10.5px; font-weight:800; text-transform:uppercase;
    letter-spacing:.55px; color:var(--text-muted); margin-bottom:7px; }
.ts-label .ts-req { color:var(--ds-danger); }
.ts-hint { font-size:11.5px; color:var(--text-muted); margin-top:6px; line-height:1.45; }
.ts-input, .ts-select, .ts-textarea { width:100%; padding:10px 12px; border-radius:9px;
    border:1.5px solid var(--border-input,var(--border-color)); background:var(--bg-input);
    color:var(--text-primary); font-size:13px; font-family:inherit; box-sizing:border-box; }
.ts-textarea { min-height:150px; resize:vertical; line-height:1.6; }
.ts-input:focus, .ts-select:focus, .ts-textarea:focus { outline:none; border-color:var(--ds-brand);
    box-shadow:0 0 0 3px color-mix(in srgb, var(--ds-brand) 13%, transparent); }
.ts-input:disabled, .ts-select:disabled, .ts-textarea:disabled { opacity:.55; cursor:not-allowed; }
.ts-input::placeholder, .ts-textarea::placeholder { color:var(--text-muted); opacity:.8; }

.ts-form-actions { display:flex; justify-content:flex-end; gap:9px; flex-wrap:wrap;
    padding:14px 18px; border-top:1px solid var(--border-color);
    background:var(--bg-table-row-alt,color-mix(in srgb, var(--ds-ink-3) 5%, transparent)); }
.ts-inline-form { display:flex; gap:8px; align-items:center; }
.ts-inline-form .ts-select { min-width:150px; }

/* Priority cards */
.ts-priority-grid { display:grid; grid-template-columns:repeat(3,1fr); gap:9px; }
.ts-priority { position:relative; cursor:pointer; }
.ts-priority input { position:absolute; opacity:0; width:1px; height:1px; }
.ts-priority-card { display:flex; flex-direction:column; gap:3px; padding:11px 12px; border-radius:10px;
    border:1.5px solid var(--border-color); background:var(--bg-card); color:var(--text-secondary);
    font-size:12px; font-weight:700; transition:.14s; }
.ts-priority-card small { font-size:10px; font-weight:600; color:var(--text-muted); }
.ts-priority-card i { font-size:14px; margin-bottom:2px; }
.ts-priority input:checked + .ts-priority-card { border-color:var(--ds-brand); background:color-mix(in srgb, var(--ds-brand) 8%, transparent); color:var(--ds-brand); }
.ts-priority input:focus-visible + .ts-priority-card { box-shadow:0 0 0 3px color-mix(in srgb, var(--ds-brand) 16%, transparent); }

/* Searchable customer picker */
.ts-picker { position:relative; }
.ts-results { position:absolute; z-index:40; top:calc(100% + 6px); left:0; right:0;
    max-height:280px; overflow-y:auto; overflow-x:hidden; box-sizing:border-box;
    border-radius:11px; border:1px solid var(--border-color);
    background:var(--bg-card); box-shadow:var(--shadow,0 12px 30px color-mix(in srgb, var(--ds-ink) 16%, transparent)); display:none; }
.ts-results.open { display:block; }
.ts-result { display:flex; align-items:center; justify-content:space-between; gap:10px;
    width:100%; box-sizing:border-box; padding:10px 13px; border:0; border-bottom:1px solid var(--border-color);
    background:transparent; color:var(--text-primary); text-align:left; cursor:pointer; font-family:inherit; }
.ts-result:last-child { border-bottom:0; }
.ts-result:hover, .ts-result:focus { background:var(--bg-table-row-alt,color-mix(in srgb, var(--ds-ink-3) 8%, transparent)); outline:none; }
.ts-result > div { flex:1; min-width:0; }
.ts-result b { display:block; font-size:12.5px; font-weight:700;
    overflow:hidden; text-overflow:ellipsis; white-space:nowrap; }
/* Scope the secondary-text rule to the left-hand block only. The trailing
   status pill is also a <span>; matching it made the badge a full-width muted
   text block that collided with the customer name. */
.ts-result > div > span { display:block; font-size:11px; color:var(--text-muted);
    margin-top:2px; overflow:hidden; text-overflow:ellipsis; white-space:nowrap; }
.ts-result > .ts-pill { display:inline-flex; flex-shrink:0; margin-top:0; }
.ts-picker-empty { padding:14px; font-size:12px; color:var(--text-muted); text-align:center; }
.ts-selected { display:none; align-items:flex-start; gap:12px; padding:13px 14px; border-radius:11px;
    border:1.5px solid color-mix(in srgb, var(--ds-brand) 30%, transparent); background:color-mix(in srgb, var(--ds-brand) 6%, transparent); }
.ts-selected.open { display:flex; }
.ts-selected-main { flex:1; min-width:0; }
.ts-selected-main b { display:block; font-size:13px; color:var(--text-primary); }
.ts-selected-main span { display:block; font-size:11.5px; color:var(--text-secondary); margin-top:3px; }
.ts-avatar { width:34px; height:34px; border-radius:50%; display:inline-flex; align-items:center;
    justify-content:center; flex-shrink:0; font-size:11px; font-weight:800; letter-spacing:.3px;
    background:color-mix(in srgb, var(--ds-brand) 12%, transparent); color:var(--ds-brand); border:1px solid color-mix(in srgb, var(--ds-brand) 20%, transparent); }
.ts-avatar--sm { width:27px; height:27px; font-size:10px; }

/* ── Toolbar / filters ── */
.ts-toolbar { display:flex; gap:10px; align-items:center; flex-wrap:wrap; padding:14px 18px;
    border-bottom:1px solid var(--border-color); }
.ts-toolbar .ts-search-wrap { position:relative; flex:1; min-width:220px; }
.ts-toolbar .ts-search-wrap i { position:absolute; left:12px; top:50%; transform:translateY(-50%);
    color:var(--text-muted); font-size:12px; }
.ts-toolbar .ts-search-wrap .ts-input { padding-left:34px; }
.ts-toolbar .ts-select { width:auto; min-width:145px; }
.ts-filter-note { margin-left:auto; font-size:11.5px; color:var(--text-muted); font-weight:600; }

/* ── Table ── */
.ts-table-scroll { overflow-x:auto; }
.ts-table { width:100%; border-collapse:collapse; font-size:12.5px; }
.ts-table thead th { text-align:left; padding:11px 16px; font-size:10.5px; font-weight:800;
    text-transform:uppercase; letter-spacing:.55px; color:var(--text-muted); white-space:nowrap;
    background:var(--bg-table-header,var(--bg-table-row-alt)); border-bottom:1px solid var(--border-color); }
.ts-table tbody td { padding:12px 16px; border-bottom:1px solid var(--border-color);
    color:var(--text-primary); vertical-align:middle; }
.ts-table tbody tr:last-child td { border-bottom:0; }
.ts-table tbody tr:hover td { background:var(--bg-table-row-alt,color-mix(in srgb, var(--ds-ink-3) 5%, transparent)); }
.ts-table tbody tr.ts-hidden { display:none; }
.ts-id { font-family:ui-monospace,SFMono-Regular,Menlo,monospace; font-size:11.5px; color:var(--text-muted); font-weight:700; }
.ts-subject { display:block; max-width:260px; overflow:hidden; text-overflow:ellipsis; white-space:nowrap; font-weight:600; }
.ts-subject-link { color:var(--text-primary); text-decoration:none; }
.ts-subject-link:hover { color:var(--ds-brand); text-decoration:underline; }
.ts-customer { font-size:12px; }
.ts-customer small { display:block; color:var(--text-muted); font-size:10.5px; margin-top:2px; }
.ts-date { font-size:11.5px; color:var(--text-muted); white-space:nowrap; }
.ts-row-actions { display:flex; gap:6px; flex-wrap:wrap; justify-content:flex-end; }
.ts-row-actions form { margin:0; }

.ts-pill { display:inline-flex; align-items:center; gap:5px; padding:3px 9px; border-radius:20px;
    font-size:10.5px; font-weight:700; white-space:nowrap; }
.ts-open { background:color-mix(in srgb, var(--ds-danger) 10%, transparent); color:var(--ds-danger); }
.ts-progress { background:color-mix(in srgb, var(--ds-warning) 12%, transparent); color:var(--ds-warning); }
.ts-closed { background:color-mix(in srgb, var(--ds-ink-3) 12%, transparent); color:var(--text-muted); }
.ts-high { background:color-mix(in srgb, var(--ds-danger) 10%, transparent); color:var(--ds-danger); }
.ts-medium { background:color-mix(in srgb, var(--ds-warning) 12%, transparent); color:var(--ds-warning); }
.ts-low { background:color-mix(in srgb, var(--ds-success) 12%, transparent); color:var(--ds-success); }

.ts-assignee { display:inline-flex; align-items:center; gap:7px; max-width:170px; }
.ts-assignee-name { font-size:11.5px; font-weight:700; overflow:hidden; text-overflow:ellipsis; white-space:nowrap; }
.ts-unassigned .ts-avatar { background:color-mix(in srgb, var(--ds-ink-3) 10%, transparent); color:var(--text-muted); border-color:var(--border-color); }
.ts-unassigned .ts-assignee-name { color:var(--text-muted); font-weight:600; }
.ts-mine .ts-avatar { background:color-mix(in srgb, var(--ds-success) 12%, transparent); color:var(--ds-success); border-color:color-mix(in srgb, var(--ds-success) 25%, transparent); }
.ts-mine .ts-assignee-name { color:var(--ds-success); }
.ts-assign-select { width:auto; min-width:135px; padding:6px 9px; font-size:11px; border-radius:8px; }

.ts-empty { padding:36px 20px; text-align:center; color:var(--text-muted); font-size:13px; }
.ts-empty i { font-size:28px; display:block; margin-bottom:10px; opacity:.5; }

/* ── Detail / conversation ── */
.ts-kv { display:grid; grid-template-columns:110px 1fr; gap:9px 12px; font-size:12.5px; }
.ts-kv dt { color:var(--text-muted); font-weight:700; }
.ts-kv dd { margin:0; color:var(--text-primary); font-weight:600; }
.ts-meta-stack { display:flex; flex-direction:column; gap:14px; }
.ts-assign-card { text-align:center; padding:6px 0 2px; }
.ts-assign-card .ts-avatar { width:52px; height:52px; font-size:15px; margin-bottom:9px; }
.ts-assign-name { font-size:15px; font-weight:800; color:var(--text-primary); }
.ts-assign-meta { font-size:11px; color:var(--text-muted); margin-top:4px; line-height:1.5; }
.ts-divider { height:1px; background:var(--border-color); margin:15px 0; }

.ts-conversation { display:flex; flex-direction:column; gap:14px; }
.ts-msg { border-radius:12px; padding:13px 15px; border:1px solid var(--border-color);
    background:var(--bg-table-row-alt,color-mix(in srgb, var(--ds-ink-3) 5%, transparent)); }
.ts-msg--admin { border-color:color-mix(in srgb, var(--ds-brand) 22%, transparent); background:color-mix(in srgb, var(--ds-brand) 6%, transparent); }
.ts-msg--customer { border-color:var(--border-color); }
.ts-msg-head { display:flex; justify-content:space-between; gap:10px; align-items:center;
    margin-bottom:8px; font-size:11px; color:var(--text-muted); }
.ts-msg-head b { font-size:11.5px; color:var(--text-primary); }
.ts-msg-body { font-size:12.5px; line-height:1.6; color:var(--text-primary); white-space:pre-wrap; word-break:break-word; }
.ts-reply-row { display:flex; gap:10px; align-items:flex-end; flex-wrap:wrap; margin-top:14px; }
.ts-reply-row .ts-select { width:auto; min-width:160px; }
.ts-footnote { font-size:11px; color:var(--text-muted); line-height:1.55; }
</style>
<?php
}
