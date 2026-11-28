<?php

include 'config.php';
include 'includes/auth.php';

$page_title = "Customers";
$active     = "users";

requireView('customers');
requireModule('customers');

/* ── Column visibility settings ── */
$default_columns = [
    'id' => 1, 'username' => 1, 'full_name' => 1, 'user_code' => 1,
    'phone' => 1, 'address' => 1, 'plan' => 1, 'ctype' => 1, 'branch' => 1,
    'expiry' => 1, 'created' => 1,
];

/* Ensure column_settings column exists in admins table */
$col_exists = $conn->query("SHOW COLUMNS FROM admins LIKE 'column_settings'");
if ($col_exists && $col_exists->num_rows === 0) {
    $conn->query("ALTER TABLE admins ADD COLUMN column_settings TEXT DEFAULT NULL");
}

/* Load saved settings and MERGE with defaults (saved overrides defaults) */
$res_col  = $conn->query("SELECT column_settings FROM admins WHERE id=" . (int)$USER_ID);
$row_col  = $res_col ? $res_col->fetch_assoc() : [];
$saved    = json_decode($row_col['column_settings'] ?? '{}', true);
/* Merge: start with defaults, override with whatever the user has saved */
$settings = array_merge($default_columns, is_array($saved) ? $saved : []);

/* ── Online usernames from radacct (PPPoE — case-insensitive) ── */
$online_usernames = [];
$res_on = $conn->query("SELECT DISTINCT username FROM radacct WHERE acctstoptime IS NULL");
if ($res_on) while ($r = $res_on->fetch_assoc())
    $online_usernames[strtolower($r['username'])] = $r['username'];

/* ── Static users online cache ── */
$static_online = [];
if ($conn->query("SHOW TABLES LIKE 'static_online_cache'")->num_rows) {
    $res_st = $conn->query("SELECT username FROM static_online_cache WHERE last_seen >= DATE_SUB(NOW(), INTERVAL 5 MINUTE)");
    if ($res_st) while ($r = $res_st->fetch_assoc())
        $static_online[strtolower($r['username'])] = true;
}



/* ── Filter options: branches & plans ── */
$branches_list = [];
$res_br = isSuperAdmin()
    ? $conn->query("SELECT id, name FROM branches ORDER BY name")
    : $conn->query("SELECT id, name FROM branches WHERE id=" . (int)$_SESSION['branch_id']);
if ($res_br) while ($r = $res_br->fetch_assoc()) $branches_list[] = $r;

$plans_list = [];
$res_pl = $conn->query("SELECT id, name FROM plans ORDER BY name");
if ($res_pl) while ($r = $res_pl->fetch_assoc()) $plans_list[] = $r;

/* ── Customer types ── */
$has_ctype = $conn->query("SHOW TABLES LIKE 'customer_types'")->num_rows > 0;
if (!$has_ctype) unset($default_columns['ctype']);
$types_list = [];
if ($has_ctype) {
    $res_ct = $conn->query("SELECT id, name, color FROM customer_types ORDER BY sort_order, name");
    if ($res_ct) while ($r = $res_ct->fetch_assoc()) $types_list[] = $r;
}

/* ── Read all filter params ──
   Parsing and WHERE-building live in includes/customer_filter.php so that
   bulk_update.php resolves "all customers matching the current filter" with
   exactly the same rules as this page. */
require_once __DIR__ . '/includes/customer_filter.php';

$fparams       = customer_filter_params($_GET);
$q             = $fparams['q'];
$filter_status = $fparams['filter_status'];   // active | expired | inactive | blocked
$filter_online = $fparams['filter_online'];   // online | offline
$filter_branch = $fparams['filter_branch'];
$filter_plan   = $fparams['filter_plan'];
$filter_type   = $fparams['filter_type'];
$filter_expiry = $fparams['filter_expiry'];   // expiring7 | expiring30

$q_safe = $conn->real_escape_string($q);

/* ── Branch guard ── */
$branch_clause = branchWhere('c');

/* ── Build WHERE conditions (shared with bulk_update.php) ── */
$where = customer_filter_where($conn, $fparams, $has_ctype);

/* ── Sorting ── */
/* The list opens oldest-customer-first (lowest id at the top), the reverse of
   how it used to open. buildUrl() below is a standalone function with no `use`
   clause, so it repeats this default — keep the two in step or the paging and
   sort links would silently flip the list back to newest-first. */
define('USERS_ORDER_DEFAULT', 'asc');

$sort          = $_GET['sort']  ?? 'id';
$order         = strtolower($_GET['order'] ?? USERS_ORDER_DEFAULT) === 'desc' ? 'desc' : 'asc';
$next_order    = $order === 'asc' ? 'desc' : 'asc';
$allowed_sort  = ['id','username','full_name','phone','address','plan_name','branch_name','expiry','created_at','pppoe_status','status'];
if ($has_ctype) $allowed_sort[] = 'type_name';
if (!in_array($sort, $allowed_sort)) $sort = 'id';

/* ── Pagination ── */
/* Rows per page: 25 by default. Kept as a constant because buildUrl() below is a
   plain function (no `use` clause) and has to fall back to the same number, or
   paging links would silently drop back to 10. */
define('USERS_PER_PAGE_DEFAULT', 25);

$per_page_opts = [10, 20, 25, 50, 100];
$_pp           = (int)($_GET['per_page'] ?? USERS_PER_PAGE_DEFAULT);  // safe cast first
$per_page      = in_array($_pp, $per_page_opts) ? $_pp : USERS_PER_PAGE_DEFAULT;
$page          = max(1, (int)($_GET['page'] ?? 1));

$count_res   = $conn->query("SELECT COUNT(*) c FROM customers c LEFT JOIN plans p ON c.plan_id=p.id LEFT JOIN branches b ON c.branch_id=b.id $where");
$total_count = $count_res ? (int)$count_res->fetch_assoc()['c'] : 0;
$total_pages = ($per_page > 0 && $total_count > 0) ? (int)ceil($total_count / $per_page) : 1;
$page        = min($page, $total_pages);
$offset      = ($page - 1) * $per_page;

/* ── Summary stats — uses base branch/plan filter only (no status filter applied) ── */
/* Build a base WHERE without status/online filter for sidebar counts */
$base_conds   = ["($branch_clause)"];
if ($filter_branch > 0 && isSuperAdmin()) $base_conds[] = "c.branch_id = $filter_branch";
if ($filter_plan   > 0)                   $base_conds[] = "c.plan_id = $filter_plan";
if ($has_ctype && $filter_type > 0)       $base_conds[] = "c.customer_type_id = $filter_type";
if ($has_ctype && $filter_type === -1)    $base_conds[] = "c.customer_type_id IS NULL";
$base_where   = 'WHERE ' . implode(' AND ', $base_conds);
$base_join    = "FROM customers c LEFT JOIN plans p ON c.plan_id=p.id LEFT JOIN branches b ON c.branch_id=b.id $base_where";

$stat_total    = (int)$conn->query("SELECT COUNT(*) c $base_join")->fetch_assoc()['c'];
$stat_active   = (int)$conn->query("SELECT COUNT(*) c $base_join AND (c.status='active' AND (c.expiry IS NULL OR c.expiry > CURDATE()))")->fetch_assoc()['c'];
$stat_expired  = (int)$conn->query("SELECT COUNT(*) c $base_join AND (c.expiry <= CURDATE() OR c.status='expired')")->fetch_assoc()['c'];
$stat_inactive = (int)$conn->query("SELECT COUNT(*) c $base_join AND c.status IN ('inactive','blocked','disabled','deactivated')")->fetch_assoc()['c'];
$stat_online   = (int)$conn->query("SELECT COUNT(*) c $base_join AND c.username IN (SELECT DISTINCT username FROM radacct WHERE acctstoptime IS NULL)")->fetch_assoc()['c'];
$stat_offline  = $stat_total - $stat_online;
$stat_expiring7  = (int)$conn->query("SELECT COUNT(*) c $base_join AND c.expiry > CURDATE() AND c.expiry <= DATE_ADD(CURDATE(), INTERVAL 7 DAY)")->fetch_assoc()['c'];
$stat_expiring30 = (int)$conn->query("SELECT COUNT(*) c $base_join AND c.expiry BETWEEN CURDATE() AND DATE_ADD(CURDATE(), INTERVAL 30 DAY)")->fetch_assoc()['c'];

/* ── Delete customer ── */
if (isset($_GET['del']) && canDelete('customers')) {
    $del_user = $conn->real_escape_string($_GET['del']);
    $conn->begin_transaction();
    try {
        foreach (['radacct','radreply','radcheck','radusergroup','customers'] as $t)
            $conn->query("DELETE FROM $t WHERE username='$del_user'");
        $conn->commit();
        header("Location: users.php?msg=deleted");
        exit;
    } catch (Exception $e) {
        $conn->rollback();
        die("Delete failed: " . $e->getMessage());
    }
}

/* ── Fetch users ── */
$sort_col = $sort === 'pppoe_status' ? 'pppoe_status' : ($sort === 'status' ? 'c.status' : $sort);
$users    = $conn->query("
    SELECT
        c.*,
        p.name AS plan_name,
        b.name AS branch_name,
        " . ($has_ctype ? "t.name AS type_name, t.color AS type_color," : "NULL AS type_name, NULL AS type_color,") . "
        CASE WHEN c.username IN (SELECT DISTINCT username FROM radacct WHERE acctstoptime IS NULL)
             THEN 1 ELSE 0 END AS pppoe_status
    FROM customers c
    LEFT JOIN plans    p ON c.plan_id   = p.id
    LEFT JOIN branches b ON c.branch_id = b.id
    " . ($has_ctype ? "LEFT JOIN customer_types t ON c.customer_type_id = t.id" : "") . "
    $where
    ORDER BY $sort_col $order
    LIMIT $per_page OFFSET $offset
");

/* ── Build base URL for pagination / sorting ── */
function buildUrl($overrides = []) {
    $params = [
        'q'             => $_GET['q']             ?? '',
        'filter_status' => $_GET['filter_status'] ?? '',
        'filter_online' => $_GET['filter_online'] ?? '',
        'filter_branch' => $_GET['filter_branch'] ?? '',
        'filter_plan'   => $_GET['filter_plan']   ?? '',
        'filter_type'   => $_GET['filter_type']   ?? '',
        'filter_expiry' => $_GET['filter_expiry'] ?? '',
        'sort'          => $_GET['sort']           ?? 'id',
        'order'         => $_GET['order']          ?? USERS_ORDER_DEFAULT,
        'per_page'      => $_GET['per_page']       ?? USERS_PER_PAGE_DEFAULT,
        'page'          => $_GET['page']           ?? 1,
    ];
    foreach ($overrides as $k => $v) $params[$k] = $v;
    // strip empty
    $params = array_filter($params, fn($v) => $v !== '' && $v !== '0' && $v !== 0);
    return 'users.php?' . http_build_query($params);
}

$sort_url = function($col) use ($sort, $next_order, $order) {
    $o = ($sort === $col) ? ($order === 'asc' ? 'desc' : 'asc') : 'desc';
    return buildUrl(['sort' => $col, 'order' => $o, 'page' => 1]);
};

$sort_icon = function($col) use ($sort, $order) {
    if ($sort !== $col) return '<i class="fa fa-sort" style="opacity:0.3;font-size:10px;margin-left:3px;"></i>';
    return $order === 'asc'
        ? '<i class="fa fa-sort-up" style="color:var(--ds-accent);font-size:10px;margin-left:3px;"></i>'
        : '<i class="fa fa-sort-down" style="color:var(--ds-accent);font-size:10px;margin-left:3px;"></i>';
};

/* has active filters? */
$has_filter = $q || $filter_status || $filter_online || $filter_branch || $filter_plan || $filter_type || $filter_expiry;

include 'includes/header.php';
include 'includes/sidebar.php';
include 'includes/topbar.php';
?>

<style>
/* ── Filter bar ── */
.uf-bar {
    background:var(--ds-surface);
    border:1px solid var(--ds-line);
    border-radius:14px;
    padding:14px 16px;
    margin-bottom:16px;
    box-shadow:var(--ds-shadow-sm);
}

.uf-row {
    display:flex;
    align-items:center;
    gap:8px;
    flex-wrap:wrap;
}

.uf-row + .uf-row { margin-top:10px; }

.uf-label {
    font-size:11px;
    font-weight:700;
    color:var(--ds-ink-3);
    text-transform:uppercase;
    letter-spacing:0.5px;
    white-space:nowrap;
    min-width:55px;
}

.uf-chip {
    display:inline-flex;
    align-items:center;
    gap:5px;
    padding:5px 12px;
    border-radius:20px;
    border:1.5px solid var(--ds-line);
    background:var(--ds-surface);
    color:var(--ds-ink-2);
    font-size:12px;
    font-weight:500;
    cursor:pointer;
    text-decoration:none;
    transition:all 0.15s;
    white-space:nowrap;
}

.uf-chip:hover {
    border-color:var(--ds-accent);
    color:var(--ds-brand);
    background:var(--ds-brand-soft);
    text-decoration:none;
}

.uf-chip.active {
    border-color:transparent;
    color:var(--ds-ink-inverse);
    font-weight:600;
}

.uf-chip.c-all      { }
.uf-chip.c-online   { }
.uf-chip.c-offline  { }
.uf-chip.c-active   { }
.uf-chip.c-expired  { }
.uf-chip.c-inactive { }

.uf-chip.active.c-all      { background:var(--ds-ink-3); }
.uf-chip.active.c-online   { background:var(--ds-success); }
.uf-chip.active.c-offline  { background:var(--ds-ink-3); }
.uf-chip.active.c-active   { background:var(--ds-brand); }
.uf-chip.active.c-expired  { background:var(--ds-danger); }
.uf-chip.active.c-inactive { background:var(--ds-warning); }
.uf-chip.active.c-expiring7  { background:var(--ds-warning); }
.uf-chip.active.c-expiring30 { background:var(--ds-info); }

.uf-select {
    padding:6px 10px;
    border-radius:8px;
    border:1.5px solid var(--ds-line);
    background:var(--ds-surface-2);
    color:var(--ds-ink);
    font-size:12.5px;
    font-family:var(--ds-font-ui);
    cursor:pointer;
    outline:none;
    min-width:150px;
    transition:border-color 0.15s;
}

.uf-select:focus { border-color:var(--ds-accent); }

/* Search reuses the topbar search component (.topbar-search /
   .topbar-search-input) so it looks identical to the header search.
   Only the width needs constraining inside the filter row. */
.uf-search-group {
    display:flex;
    align-items:center;
    gap:8px;
    margin:0;
    /* flex-basis:auto + no shrink => the form is always at least as wide as
       its own content (input + button). Shrinking below content used to push
       the Search button out of the form box and underneath the next dropdown,
       which made the button unclickable. */
    flex: 0 0 auto;
    max-width:100%;
    min-width:0;
}
.uf-topsearch {
    /* Fixed basis that is allowed to shrink on narrow screens; the button
       itself never shrinks, so the form can always be clicked. */
    flex:0 1 280px;
    width:280px;
    max-width:280px;
    min-width:140px;
}
.uf-topsearch .topbar-search-input { height:34px; }

.uf-search-btn {
    flex:0 0 auto;
    display:inline-flex;
    align-items:center;
    justify-content:center;
    gap:6px;
    height:34px;
    padding:0 15px;
    border-radius:8px;
    border:none;
    background:var(--ds-brand);
    color:var(--ds-ink-inverse);
    font-size:12px;
    font-weight:600;
    font-family:inherit;
    cursor:pointer;
    white-space:nowrap;
    transition:filter 0.15s, transform 0.05s;
}
.uf-search-btn:hover { filter:brightness(0.92); }
.uf-search-btn:active { transform:translateY(1px); }

.uf-clear {
    display:inline-flex;
    align-items:center;
    gap:5px;
    padding:5px 12px;
    border-radius:8px;
    border:1.5px solid var(--ds-danger-soft);
    background:var(--ds-danger-soft);
    color:var(--ds-danger);
    font-size:12px;
    font-weight:600;
    cursor:pointer;
    text-decoration:none;
    transition:all 0.15s;
}

.uf-clear:hover { background:var(--ds-danger-line); color:var(--ds-danger); text-decoration:none; }

/* Table header sort link */
.sort-th { white-space:nowrap; }
.sort-th a { color:inherit; text-decoration:none; display:inline-flex; align-items:center; gap:3px; }
.sort-th a:hover { color:var(--ds-brand); }

/* Row status background tints */
tr.row-expired td  { background:color-mix(in srgb, var(--ds-danger) 4%, transparent) !important; }
tr.row-inactive td { background:color-mix(in srgb, var(--ds-ink-3) 5%, transparent) !important; }

/* Action buttons */
.act-btn {
    display:inline-flex; align-items:center; justify-content:center;
    width:28px; height:28px; border-radius:6px;
    text-decoration:none; font-size:12px;
    transition:all 0.15s; border:none; cursor:pointer;
}
.act-btn:hover { transform:translateY(-1px); filter:brightness(0.9); }
.act-edit   { background:var(--ds-success-soft); color:var(--ds-success); }
.act-view   { background:var(--ds-brand-soft); color:var(--ds-brand); }
.act-fup    { background:var(--ds-info-soft); color:var(--ds-info); }
.act-delete { background:var(--ds-danger-soft); color:var(--ds-danger); }

/* Expiry badge */
.exp-badge {
    display:inline-block;
    padding:2px 8px;
    border-radius:20px;
    font-size:10.5px;
    font-weight:700;
    white-space:nowrap;
}

/* ── Dropdown button ── */
.uf-dropdown {
    position:relative;
    display:inline-block;
}

.uf-drop-btn {
    display:inline-flex;
    align-items:center;
    gap:6px;
    padding:6px 12px;
    border-radius:8px;
    border:1.5px solid var(--ds-line);
    background:var(--ds-surface);
    color:var(--ds-ink-2);
    font-size:12.5px;
    font-weight:500;
    cursor:pointer;
    transition:all 0.15s;
    font-family:inherit;
    white-space:nowrap;
}

.uf-drop-btn:hover {
    border-color:var(--ds-accent);
    color:var(--ds-brand);
    background:var(--ds-brand-soft);
}

.uf-drop-btn.uf-drop-active {
    background:var(--ds-brand);
    color:var(--ds-ink-inverse);
    border-color:var(--ds-brand);
    font-weight:600;
}

.uf-drop-panel {
    display:none;
    position:absolute;
    top:calc(100% + 6px);
    left:0;
    min-width:200px;
    background:var(--ds-surface);
    border:1px solid var(--ds-line);
    border-radius:12px;
    box-shadow:0 8px 30px color-mix(in srgb, var(--ds-ink) 15%, transparent);
    z-index:9998;
    overflow:hidden;
    animation:dropFadeIn 0.15s ease;
}

@keyframes dropFadeIn {
    from { opacity:0; transform:translateY(-6px); }
    to   { opacity:1; transform:translateY(0); }
}

.uf-dropdown.open .uf-drop-panel { display:block; }

.uf-drop-header {
    padding:10px 14px 8px;
    font-size:10.5px;
    font-weight:700;
    text-transform:uppercase;
    letter-spacing:0.7px;
    color:var(--ds-ink-3);
    border-bottom:1px solid var(--ds-surface-2);
    display:flex;
    align-items:center;
    gap:6px;
}

.uf-drop-item {
    display:flex;
    align-items:center;
    gap:8px;
    padding:9px 14px;
    font-size:13px;
    color:var(--ds-ink-2);
    text-decoration:none;
    cursor:pointer;
    border-bottom:1px solid var(--ds-surface-2);
    transition:background 0.12s;
}

.uf-drop-item:last-child { border-bottom:none; }

.uf-drop-item:hover {
    background:var(--ds-brand-soft);
    color:var(--ds-ink);
    text-decoration:none;
}

.uf-drop-item.selected {
    background:var(--ds-brand-soft);
    color:var(--ds-brand-active);
    font-weight:600;
}

.uf-drop-check {
    width:16px;
    font-size:12px;
    color:var(--ds-brand);
    font-weight:700;
    flex-shrink:0;
}

/* ── Bulk edit ────────────────────────────────────────────────────────────
   The selection column stays out of the way until the operator presses
   "Bulk Edit". `body.bulk-mode` is toggled from JS, so the table looks exactly
   as before for anyone who is only reading the list. */
.bulk-col { display:none; }
body.bulk-mode .bulk-col { display:table-cell; }

/* ── Columns hidden from the Columns menu ────────────────────────────────
   PHP stamps this class on the <th>/<td> of every column the operator has
   switched off. Without this rule the class is inert and a reload renders
   every column again. `!important` is deliberate: the JS toggles this class
   (never an inline display), so the rule and the menu can never disagree. */
.hidden-col { display:none !important; }

#bulkTopBtn.is-active {
    background:var(--ds-brand);
    border-color:var(--ds-brand);
    color:var(--ds-brand-ink);
}
#bulkTopBtn.is-active .fa-layer-group { color:var(--ds-brand-ink); }

#bulkEditBtn:disabled { cursor:not-allowed; }
</style>

<div class="main" role="main">

<?php if (isset($_GET['msg']) && $_GET['msg'] === 'deleted'): ?>
<div style="padding:10px 16px;border-radius:10px;margin-bottom:14px;background:color-mix(in srgb, var(--ds-success) 10%, transparent);
    border:1px solid color-mix(in srgb, var(--ds-success) 25%, transparent);color:var(--ds-success);font-size:13px;display:flex;align-items:center;gap:8px;">
    <i class="fa fa-check-circle"></i> Customer deleted successfully.
</div>
<?php endif; ?>

<!-- ── Filter bar ── -->
<div class="uf-bar">

    <!-- Single row: Search + Dropdowns + Utilities -->
    <div class="uf-row" style="gap:8px;flex-wrap:wrap;">

        <!-- Search — header component; submits on Enter or the Search button.
             No auto-submit while typing: partial input like "pnt" would
             otherwise fire a query on every keystroke pause. -->
        <form method="get" id="searchForm" class="uf-search-group">
            <div class="topbar-search uf-topsearch">
                <i class="fa fa-magnifying-glass topbar-search-icon" aria-hidden="true"></i>
                <input type="text" name="q" value="<?= htmlspecialchars($q) ?>"
                    class="topbar-search-input"
                    placeholder="Search customer by name, phone, username…"
                    autocomplete="off" spellcheck="false"
                    aria-label="Search customers">
            </div>
            <button type="submit" class="uf-search-btn" title="Search">
                <i class="fa fa-magnifying-glass" aria-hidden="true"></i> Search
            </button>
            <?php foreach (['filter_status','filter_online','filter_branch','filter_plan','filter_type','filter_expiry','sort','order','per_page'] as $hf): ?>
            <input type="hidden" name="<?= $hf ?>" value="<?= htmlspecialchars($_GET[$hf] ?? '') ?>">
            <?php endforeach; ?>
        </form>

        <!-- Connection status dropdown -->
        <div class="uf-dropdown" id="onlineDrop">
            <?php
            $onlineLabels = [''=> 'Connection', 'online'=> '🟢 Online', 'offline'=> '⚫ Offline'];
            $onlineLbl = $onlineLabels[$filter_online] ?? 'Connection';
            ?>
            <button class="uf-drop-btn <?= $filter_online ? 'uf-drop-active' : '' ?>"
                onclick="toggleDrop('onlineDrop')">
                <i class="fa fa-signal" style="color:<?= $filter_online ? 'var(--ds-ink-inverse)' : 'var(--ds-success)' ?>;"></i>
                <?= htmlspecialchars($onlineLbl) ?>
                <i class="fa fa-chevron-down" style="font-size:9px;margin-left:2px;"></i>
            </button>
            <div class="uf-drop-panel">
                <div class="uf-drop-header"><i class="fa fa-signal"></i> Connection Status</div>
                <a href="<?= buildUrl(['filter_online'=>'','page'=>1]) ?>"
                   class="uf-drop-item <?= !$filter_online ? 'selected' : '' ?>">
                    <span class="uf-drop-check"><?= !$filter_online ? '✓' : '' ?></span>
                    <span style="display:inline-block;width:8px;height:8px;border-radius:50%;background:var(--ds-line-strong);margin-right:4px;"></span>
                    All Connections
                    <span style="margin-left:auto;font-size:11px;color:var(--ds-ink-3);"><?= number_format($stat_total) ?></span>
                </a>
                <a href="<?= buildUrl(['filter_online'=>'online','page'=>1]) ?>"
                   class="uf-drop-item <?= $filter_online==='online' ? 'selected' : '' ?>">
                    <span class="uf-drop-check"><?= $filter_online==='online' ? '✓' : '' ?></span>
                    <span style="display:inline-block;width:8px;height:8px;border-radius:50%;background:var(--ds-success);margin-right:4px;"></span>
                    Online Now
                    <span style="margin-left:auto;font-size:11px;color:var(--ds-success);font-weight:700;"><?= number_format($stat_online) ?></span>
                </a>
                <a href="<?= buildUrl(['filter_online'=>'offline','page'=>1]) ?>"
                   class="uf-drop-item <?= $filter_online==='offline' ? 'selected' : '' ?>">
                    <span class="uf-drop-check"><?= $filter_online==='offline' ? '✓' : '' ?></span>
                    <span style="display:inline-block;width:8px;height:8px;border-radius:50%;background:var(--ds-ink-3);margin-right:4px;"></span>
                    Offline
                    <span style="margin-left:auto;font-size:11px;color:var(--ds-ink-3);font-weight:700;"><?= number_format($stat_offline) ?></span>
                </a>
            </div>
        </div>

        <!-- Account status dropdown -->
        <div class="uf-dropdown" id="statusDrop">
            <?php
            $statusLabels = [''=> 'Status', 'active'=>'✅ Active', 'expired'=>'❌ Expired', 'inactive'=>'🚫 Inactive'];
            $statusLbl = $statusLabels[$filter_status] ?? 'Status';
            ?>
            <button class="uf-drop-btn <?= $filter_status ? 'uf-drop-active' : '' ?>"
                onclick="toggleDrop('statusDrop')">
                <i class="fa fa-user-gear" style="color:<?= $filter_status ? 'var(--ds-ink-inverse)' : 'var(--ds-violet)' ?>;"></i>
                <?= htmlspecialchars($statusLbl) ?>
                <i class="fa fa-chevron-down" style="font-size:9px;margin-left:2px;"></i>
            </button>
            <div class="uf-drop-panel">
                <div class="uf-drop-header"><i class="fa fa-user-gear"></i> Account Status</div>
                <a href="<?= buildUrl(['filter_status'=>'','page'=>1]) ?>"
                   class="uf-drop-item <?= !$filter_status ? 'selected' : '' ?>">
                    <span class="uf-drop-check"><?= !$filter_status ? '✓' : '' ?></span>
                    All Status
                    <span style="margin-left:auto;font-size:11px;color:var(--ds-ink-3);"><?= number_format($stat_total) ?></span>
                </a>
                <a href="<?= buildUrl(['filter_status'=>'active','page'=>1]) ?>"
                   class="uf-drop-item <?= $filter_status==='active' ? 'selected' : '' ?>">
                    <span class="uf-drop-check"><?= $filter_status==='active' ? '✓' : '' ?></span>
                    <i class="fa fa-circle-check" style="color:var(--ds-success);width:14px;"></i>
                    Active
                    <span style="margin-left:auto;font-size:11px;color:var(--ds-success);font-weight:700;"><?= number_format($stat_active) ?></span>
                </a>
                <a href="<?= buildUrl(['filter_status'=>'expired','page'=>1]) ?>"
                   class="uf-drop-item <?= $filter_status==='expired' ? 'selected' : '' ?>">
                    <span class="uf-drop-check"><?= $filter_status==='expired' ? '✓' : '' ?></span>
                    <i class="fa fa-calendar-xmark" style="color:var(--ds-danger);width:14px;"></i>
                    Expired
                    <span style="margin-left:auto;font-size:11px;color:var(--ds-danger);font-weight:700;"><?= number_format($stat_expired) ?></span>
                </a>
                <a href="<?= buildUrl(['filter_status'=>'inactive','page'=>1]) ?>"
                   class="uf-drop-item <?= $filter_status==='inactive' ? 'selected' : '' ?>">
                    <span class="uf-drop-check"><?= $filter_status==='inactive' ? '✓' : '' ?></span>
                    <i class="fa fa-ban" style="color:var(--ds-warning);width:14px;"></i>
                    Inactive / Blocked
                    <span style="margin-left:auto;font-size:11px;color:var(--ds-warning);font-weight:700;"><?= number_format($stat_inactive) ?></span>
                </a>
            </div>
        </div>

        <!-- Expiry dropdown -->
        <div class="uf-dropdown" id="expiryDrop">
            <?php
            $expiryLabels = [''=> 'Expiry', 'expiring7'=>'⚠️ 7 Days', 'expiring30'=>'📅 30 Days'];
            $expiryLbl = $expiryLabels[$filter_expiry] ?? 'Expiry';
            ?>
            <button class="uf-drop-btn <?= $filter_expiry ? 'uf-drop-active' : '' ?>"
                onclick="toggleDrop('expiryDrop')">
                <i class="fa fa-calendar-days" style="color:<?= $filter_expiry ? 'var(--ds-ink-inverse)' : 'var(--ds-warning)' ?>;"></i>
                <?= htmlspecialchars($expiryLbl) ?>
                <i class="fa fa-chevron-down" style="font-size:9px;margin-left:2px;"></i>
            </button>
            <div class="uf-drop-panel">
                <div class="uf-drop-header"><i class="fa fa-calendar-days"></i> Expiry Window</div>
                <a href="<?= buildUrl(['filter_expiry'=>'','page'=>1]) ?>"
                   class="uf-drop-item <?= !$filter_expiry ? 'selected' : '' ?>">
                    <span class="uf-drop-check"><?= !$filter_expiry ? '✓' : '' ?></span>
                    All Time
                </a>
                <a href="<?= buildUrl(['filter_expiry'=>'expiring7','page'=>1]) ?>"
                   class="uf-drop-item <?= $filter_expiry==='expiring7' ? 'selected' : '' ?>">
                    <span class="uf-drop-check"><?= $filter_expiry==='expiring7' ? '✓' : '' ?></span>
                    <i class="fa fa-clock" style="color:var(--ds-warning);width:14px;"></i>
                    Expiring in 7 days
                    <span style="margin-left:auto;font-size:11px;color:var(--ds-warning);font-weight:700;"><?= number_format($stat_expiring7) ?></span>
                </a>
                <a href="<?= buildUrl(['filter_expiry'=>'expiring30','page'=>1]) ?>"
                   class="uf-drop-item <?= $filter_expiry==='expiring30' ? 'selected' : '' ?>">
                    <span class="uf-drop-check"><?= $filter_expiry==='expiring30' ? '✓' : '' ?></span>
                    <i class="fa fa-calendar" style="color:var(--ds-info);width:14px;"></i>
                    Expiring in 30 days
                    <span style="margin-left:auto;font-size:11px;color:var(--ds-info);font-weight:700;"><?= number_format($stat_expiring30) ?></span>
                </a>
            </div>
        </div>

    <!-- Row 2: Branch dropdown + Package dropdown + utilities -->
    <div class="uf-row" style="display:contents;">

        <!-- Branch dropdown button -->
        <?php if (isSuperAdmin() && count($branches_list) > 0): ?>
        <div class="uf-dropdown" id="branchDrop">
            <button class="uf-drop-btn <?= $filter_branch ? 'uf-drop-active' : '' ?>"
                onclick="toggleDrop('branchDrop')">
                <i class="fa fa-sitemap" style="color:<?= $filter_branch ? 'var(--ds-ink-inverse)' : 'var(--ds-info)' ?>;"></i>
                <?php
                $branchLabel = 'All Branches';
                foreach ($branches_list as $b) { if ($b['id'] == $filter_branch) { $branchLabel = $b['name']; break; } }
                echo htmlspecialchars($branchLabel);
                ?>
                <i class="fa fa-chevron-down" style="font-size:9px;margin-left:2px;"></i>
            </button>
            <div class="uf-drop-panel">
                <div class="uf-drop-header"><i class="fa fa-sitemap"></i> Branch</div>
                <a href="<?= buildUrl(['filter_branch'=>0,'page'=>1]) ?>"
                   class="uf-drop-item <?= !$filter_branch ? 'selected' : '' ?>">
                    <span class="uf-drop-check"><?= !$filter_branch ? '✓' : '' ?></span>
                    All Branches
                </a>
                <?php foreach ($branches_list as $b): ?>
                <a href="<?= buildUrl(['filter_branch'=>$b['id'],'page'=>1]) ?>"
                   class="uf-drop-item <?= $filter_branch == $b['id'] ? 'selected' : '' ?>">
                    <span class="uf-drop-check"><?= $filter_branch == $b['id'] ? '✓' : '' ?></span>
                    <?= htmlspecialchars($b['name']) ?>
                </a>
                <?php endforeach; ?>
            </div>
        </div>
        <?php endif; ?>

        <!-- Package dropdown button -->
        <div class="uf-dropdown" id="planDrop">
            <button class="uf-drop-btn <?= $filter_plan ? 'uf-drop-active' : '' ?>"
                onclick="toggleDrop('planDrop')">
                <i class="fa fa-wifi" style="color:<?= $filter_plan ? 'var(--ds-ink-inverse)' : 'var(--ds-violet)' ?>;"></i>
                <?php
                $planLabel = 'All Packages';
                foreach ($plans_list as $p) { if ($p['id'] == $filter_plan) { $planLabel = $p['name']; break; } }
                echo htmlspecialchars($planLabel);
                ?>
                <i class="fa fa-chevron-down" style="font-size:9px;margin-left:2px;"></i>
            </button>
            <div class="uf-drop-panel">
                <div class="uf-drop-header"><i class="fa fa-wifi"></i> Package / Plan</div>
                <!-- Search inside dropdown -->
                <div style="padding:6px 10px;border-bottom:1px solid var(--ds-surface-2);">
                    <div style="position:relative;">
                        <i class="fa fa-magnifying-glass" style="position:absolute;left:8px;top:50%;transform:translateY(-50%);color:var(--ds-ink-3);font-size:11px;"></i>
                        <input type="text" id="planSearch" placeholder="Search packages…"
                            oninput="filterDropItems('planDrop', this.value)"
                            style="width:100%;padding:5px 8px 5px 26px;border-radius:6px;border:1.5px solid var(--ds-line);
                                   font-size:12px;outline:none;box-sizing:border-box;font-family:inherit;">
                    </div>
                </div>
                <div style="max-height:220px;overflow-y:auto;scrollbar-width:thin;">
                <a href="<?= buildUrl(['filter_plan'=>0,'page'=>1]) ?>"
                   class="uf-drop-item <?= !$filter_plan ? 'selected' : '' ?>">
                    <span class="uf-drop-check"><?= !$filter_plan ? '✓' : '' ?></span>
                    All Packages
                </a>
                <?php foreach ($plans_list as $p): ?>
                <a href="<?= buildUrl(['filter_plan'=>$p['id'],'page'=>1]) ?>"
                   class="uf-drop-item <?= $filter_plan == $p['id'] ? 'selected' : '' ?>"
                   data-label="<?= htmlspecialchars(strtolower($p['name'])) ?>">
                    <span class="uf-drop-check"><?= $filter_plan == $p['id'] ? '✓' : '' ?></span>
                    <?= htmlspecialchars($p['name']) ?>
                </a>
                <?php endforeach; ?>
                </div>
            </div>
        </div>

        <!-- Customer type dropdown -->
        <?php if ($has_ctype && count($types_list) > 0): ?>
        <div class="uf-dropdown" id="typeDrop">
            <button class="uf-drop-btn <?= $filter_type ? 'uf-drop-active' : '' ?>"
                onclick="toggleDrop('typeDrop')">
                <i class="fa fa-tags" style="color:<?= $filter_type ? 'var(--ds-ink-inverse)' : 'var(--ds-warning)' ?>;"></i>
                <?php
                $typeLabel = 'All Types';
                if ($filter_type === -1) $typeLabel = 'Unassigned';
                else foreach ($types_list as $t) { if ($t['id'] == $filter_type) { $typeLabel = $t['name']; break; } }
                echo htmlspecialchars($typeLabel);
                ?>
                <i class="fa fa-chevron-down" style="font-size:9px;margin-left:2px;"></i>
            </button>
            <div class="uf-drop-panel">
                <div class="uf-drop-header"><i class="fa fa-tags"></i> Customer Type</div>
                <a href="<?= buildUrl(['filter_type'=>0,'page'=>1]) ?>"
                   class="uf-drop-item <?= !$filter_type ? 'selected' : '' ?>">
                    <span class="uf-drop-check"><?= !$filter_type ? '✓' : '' ?></span>
                    All Types
                </a>
                <?php foreach ($types_list as $t): ?>
                <a href="<?= buildUrl(['filter_type'=>$t['id'],'page'=>1]) ?>"
                   class="uf-drop-item <?= $filter_type == $t['id'] ? 'selected' : '' ?>">
                    <span class="uf-drop-check"><?= $filter_type == $t['id'] ? '✓' : '' ?></span>
                    <span style="display:inline-block;width:8px;height:8px;border-radius:50%;margin-right:2px;
                                 background:<?= htmlspecialchars($t['color'] ?: 'var(--ds-ink-3)') ?>;"></span>
                    <?= htmlspecialchars($t['name']) ?>
                </a>
                <?php endforeach; ?>
                <a href="<?= buildUrl(['filter_type'=>-1,'page'=>1]) ?>"
                   class="uf-drop-item <?= $filter_type === -1 ? 'selected' : '' ?>"
                   style="border-top:1px solid var(--ds-surface-2);margin-top:4px;padding-top:7px;">
                    <span class="uf-drop-check"><?= $filter_type === -1 ? '✓' : '' ?></span>
                    <i class="fa fa-circle-question" style="color:var(--ds-ink-3);font-size:11px;"></i>
                    Unassigned
                </a>
            </div>
        </div>
        <?php endif; ?>

        <!-- Clear filters -->
        <?php if ($has_filter): ?>
        <a href="users.php" class="uf-clear">
            <i class="fa fa-filter-circle-xmark"></i> Clear All
        </a>
        <?php endif; ?>

        <!-- Result count -->
        <div style="display:flex;align-items:center;gap:5px;font-size:12px;color:var(--text-muted);">
            <i class="fa fa-users" style="color:var(--ds-ink-3);"></i>
            <strong style="color:var(--text-primary);"><?= number_format($total_count) ?></strong>
            customer<?= $total_count !== 1 ? 's' : '' ?>
            <?php if ($has_filter): ?>
            <span class="uf-flag">filtered</span>
            <?php endif; ?>
        </div>

        <!-- Right side utilities -->
        <div style="margin-left:auto;display:flex;align-items:center;gap:8px;flex-wrap:wrap;">

            <!-- Per page -->
            <form method="get" id="ppForm" style="display:flex;align-items:center;gap:5px;margin:0;">
                <?php foreach (['q','filter_status','filter_online','filter_branch','filter_plan','filter_type','filter_expiry','sort','order'] as $hf): ?>
                <input type="hidden" name="<?= $hf ?>" value="<?= htmlspecialchars($_GET[$hf] ?? '') ?>">
                <?php endforeach; ?>
                <input type="hidden" name="page" value="1">
                <select name="per_page" class="uf-select" style="min-width:110px;" onchange="document.getElementById('ppForm').submit()">
                    <?php foreach ($per_page_opts as $opt): ?>
                    <option value="<?= $opt ?>" <?= $per_page === $opt ? 'selected' : '' ?>><?= $opt ?> / page</option>
                    <?php endforeach; ?>
                </select>
            <?php echo csrf_field(); ?>
</form>

            <!-- Column toggle -->
            <div class="uf-dropdown" id="colDrop" style="position:relative;">
                <button class="uf-drop-btn" onclick="toggleDrop('colDrop')" style="background:var(--bg-card);color:var(--text-secondary);">
                    <i class="fa fa-table-columns" style="color:var(--ds-ink-3);"></i> Columns
                    <i class="fa fa-chevron-down" style="font-size:9px;margin-left:2px;"></i>
                </button>
                <div class="uf-drop-panel" style="right:0;left:auto;min-width:200px;">
                    <div class="uf-drop-header"><i class="fa fa-table-columns"></i> Show / Hide Columns</div>
                    <?php foreach ($default_columns as $col => $val): ?>
                    <label class="uf-drop-item" style="cursor:pointer;user-select:none;" onclick="event.stopPropagation()">
                        <span class="uf-drop-check" id="colCheck_<?= $col ?>"><?= !empty($settings[$col]) ? '✓' : '' ?></span>
                        <input type="checkbox" style="display:none;"
                               id="colCb_<?= $col ?>"
                               onchange="toggleColumn('<?= $col ?>', this.checked)"
                               <?= !empty($settings[$col]) ? 'checked' : '' ?>>
                        <i class="fa fa-<?= [
                            'id'=>'hashtag','username'=>'user','full_name'=>'person',
                            'user_code'=>'barcode','phone'=>'phone','address'=>'location-dot',
                            'plan'=>'wifi','ctype'=>'tags','branch'=>'sitemap','expiry'=>'calendar','created'=>'calendar-plus'
                        ][$col] ?? 'circle' ?>" style="color:var(--ds-ink-3);width:14px;font-size:12px;"></i>
                        <?= ucfirst(str_replace('_', ' ', $col)) ?>
                    </label>
                    <?php endforeach; ?>
                    <div class="uf-drop-foot">
                        <button onclick="setAllCols(true)"  class="uf-col-btn on">All On</button>
                        <button onclick="setAllCols(false)" class="uf-col-btn off">All Off</button>
                    </div>
                </div>
            </div>

            <!-- Bulk edit — reveals the selection column; a second press exits -->
            <?php if (canEdit('customers') && canAction('bulk_edit')): ?>
            <button type="button" id="bulkTopBtn" onclick="toggleBulkMode()" class="btn btn-secondary">
                <i class="fa fa-layer-group" aria-hidden="true"></i>
                <span id="bulkTopLabel">Bulk Edit</span>
                <span id="bulkBadge" class="uf-badge"></span>
            </button>
            <?php endif; ?>

            <!-- Add customer -->
            <?php if (canAdd('customers')): ?>
            <!-- This button carried its own inline hex (#2563eb) and its own
                 8px radius, so it rendered as a sharp-cornered blue rectangle
                 next to the rounded buttons of the design system. It now
                 uses the shared button classes like every other action. -->
            <a href="user_add.php" class="btn btn-primary">
                <i class="fa fa-user-plus" aria-hidden="true"></i> Add Customer
            </a>
            <?php endif; ?>
    </div><!-- /uf-row -->
</div><!-- /uf-bar -->

<!-- ── TABLE ── -->
<div style="background:var(--bg-card);border:1px solid var(--border-color);border-radius:14px;
    overflow:hidden;box-shadow:var(--shadow-sm);">
<div style="overflow-x:auto;">
<table style="width:100%;border-collapse:collapse;font-size:12.5px;">
<thead>
<tr>
    <?php if (canEdit('customers') && canAction('bulk_edit')): ?>
    <th class="bulk-col" style="padding:11px 6px;text-align:center;width:34px;">
        <input type="checkbox" id="bulkAll" onclick="bulkToggleAll(this)"
               style="width:15px;height:15px;cursor:pointer;vertical-align:middle;"
               title="Select every customer on this page">
    </th>
    <?php endif; ?>
    <th style="padding:11px 10px;text-align:center;font-size:11px;font-weight:700;width:36px">
        <i class="fa fa-wifi"></i>
    </th>
    <th class="sort-th id      <?= empty($settings['id'])        ? 'hidden-col' : '' ?>" style="padding:11px 12px;text-align:left;"><a href="<?= $sort_url('id') ?>">ID<?= $sort_icon('id') ?></a></th>
    <th class="sort-th username <?= empty($settings['username'])  ? 'hidden-col' : '' ?>" style="padding:11px 12px;text-align:left;"><a href="<?= $sort_url('username') ?>"><i class="fa fa-user" style="margin-right:4px;"></i>Username<?= $sort_icon('username') ?></a></th>
    <th class="sort-th full_name<?= empty($settings['full_name']) ? 'hidden-col' : '' ?>" style="padding:11px 12px;text-align:left;"><a href="<?= $sort_url('full_name') ?>"><i class="fa fa-person" style="margin-right:4px;"></i>Full Name<?= $sort_icon('full_name') ?></a></th>
    <th class="sort-th user_code<?= empty($settings['user_code']) ? 'hidden-col' : '' ?>" style="padding:11px 12px;text-align:left;"><a href="<?= $sort_url('id') ?>"><i class="fa fa-barcode" style="margin-right:4px;"></i>Code<?= $sort_icon('id') ?></a></th>
    <th class="sort-th phone    <?= empty($settings['phone'])     ? 'hidden-col' : '' ?>" style="padding:11px 12px;text-align:left;"><a href="<?= $sort_url('phone') ?>"><i class="fa fa-phone" style="margin-right:4px;"></i>Phone<?= $sort_icon('phone') ?></a></th>
    <th class="sort-th address  <?= empty($settings['address'])   ? 'hidden-col' : '' ?>" style="padding:11px 12px;text-align:left;"><a href="<?= $sort_url('address') ?>"><i class="fa fa-location-dot" style="margin-right:4px;"></i>Address<?= $sort_icon('address') ?></a></th>
    <th class="sort-th plan     <?= empty($settings['plan'])      ? 'hidden-col' : '' ?>" style="padding:11px 12px;text-align:left;"><a href="<?= $sort_url('plan_name') ?>"><i class="fa fa-wifi" style="margin-right:4px;"></i>Package<?= $sort_icon('plan_name') ?></a></th>
    <?php if ($has_ctype): ?>
    <th class="sort-th ctype    <?= empty($settings['ctype'])     ? 'hidden-col' : '' ?>" style="padding:11px 12px;text-align:left;"><a href="<?= $sort_url('type_name') ?>"><i class="fa fa-tags" style="margin-right:4px;"></i>Type<?= $sort_icon('type_name') ?></a></th>
    <?php endif; ?>
    <th class="sort-th branch   <?= empty($settings['branch'])    ? 'hidden-col' : '' ?>" style="padding:11px 12px;text-align:left;"><a href="<?= $sort_url('branch_name') ?>"><i class="fa fa-sitemap" style="margin-right:4px;"></i>Branch<?= $sort_icon('branch_name') ?></a></th>
    <th class="sort-th expiry   <?= empty($settings['expiry'])    ? 'hidden-col' : '' ?>" style="padding:11px 12px;text-align:left;"><a href="<?= $sort_url('expiry') ?>"><i class="fa fa-calendar" style="margin-right:4px;"></i>Expiry<?= $sort_icon('expiry') ?></a></th>
    <th class="sort-th created  <?= empty($settings['created'])   ? 'hidden-col' : '' ?>" style="padding:11px 12px;text-align:left;"><a href="<?= $sort_url('created_at') ?>"><i class="fa fa-calendar-plus" style="margin-right:4px;"></i>Joined<?= $sort_icon('created_at') ?></a></th>
    <th style="padding:11px 12px;text-align:center;font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:0.4px">Action</th>
</tr>
</thead>
<tbody>
<?php
$row_num = $offset + 1;
if ($users && $users->num_rows > 0):
    $today = date('Y-m-d');
    while ($u = $users->fetch_assoc()):
        $u_conn_type  = $u['connection_type'] ?? 'pppoe';
        $is_online    = ($u_conn_type === 'static')
            ? isset($static_online[strtolower($u['username'])])
            : isset($online_usernames[strtolower($u['username'])]);
        $expiry_date  = $u['expiry'] ? date('Y-m-d', strtotime($u['expiry'])) : null;
        $days_left    = $expiry_date ? (int)((strtotime($expiry_date) - strtotime($today)) / 86400) : null;
        $acct_status  = strtolower($u['status'] ?? 'active');
        /* Expired from 00:00 on the expiry date itself — same boundary as
           FreeRADIUS and cron_block_expired.php. */
        $is_expired   = ($days_left !== null && $days_left <= 0);
        $row_class    = ($acct_status === 'expired' || $is_expired) ? 'row-expired'
                      : ($acct_status === 'inactive' ? 'row-inactive' : '');

        /* expiry badge */
        if ($expiry_date === null) {
            $exp_html = '<span style="color:var(--text-muted);font-size:12px;">—</span>';
        } elseif ($days_left < 0) {
            $exp_html = '<span class="exp-badge" style="background:var(--ds-danger-soft);color:var(--ds-danger);">'
                      . date('d M Y', strtotime($expiry_date)) . '<br><span style="font-size:9px;">Expired ' . abs($days_left) . 'd ago</span></span>';
        } elseif ($days_left === 0) {
            $exp_html = '<span class="exp-badge" style="background:var(--ds-danger-soft);color:var(--ds-danger);">'
                      . date('d M Y', strtotime($expiry_date)) . '<br><span style="font-size:9px;">Expired today</span></span>';
        } elseif ($days_left <= 3) {
            $exp_html = '<span class="exp-badge" style="background:var(--ds-warning-soft);color:var(--ds-warning);">'
                      . date('d M Y', strtotime($expiry_date)) . '<br><span style="font-size:9px;">' . $days_left . 'd left ⚠️</span></span>';
        } elseif ($days_left <= 7) {
            $exp_html = '<span class="exp-badge" style="background:var(--ds-warning-soft);color:var(--ds-warning);">'
                      . date('d M Y', strtotime($expiry_date)) . '<br><span style="font-size:9px;">' . $days_left . 'd left</span></span>';
        } else {
            $exp_html = '<span class="exp-badge" style="background:var(--ds-success-soft);color:var(--ds-success);">'
                      . date('d M Y', strtotime($expiry_date)) . '<br><span style="font-size:9px;">' . $days_left . 'd left</span></span>';
        }

        /* account status badge */
        $st_map = [
            'active'   => ['#dcfce7','#16a34a'],
            'expired'  => ['#fee2e2','#dc2626'],
            'inactive' => ['#f1f5f9','#64748b'],
        ];
        [$st_bg, $st_col] = $st_map[$acct_status] ?? ['#f1f5f9','#64748b'];
?>
<tr class="<?= $row_class ?>" style="border-bottom:1px solid var(--border-table);"
    onmouseover="this.style.background='var(--bg-table-row-hover)'"
    onmouseout="this.style.background=''">

    <!-- Bulk select -->
    <?php if (canEdit('customers') && canAction('bulk_edit')): ?>
    <td class="bulk-col" style="text-align:center;padding:9px 6px;background:transparent;">
        <input type="checkbox" class="bulk-cb"
               value="<?= htmlspecialchars($u['username'], ENT_QUOTES) ?>"
               onchange="bulkOnRowChange()"
               style="width:15px;height:15px;cursor:pointer;vertical-align:middle;">
    </td>
    <?php endif; ?>

    <!-- Online indicator -->
    <td style="text-align:center;padding:9px 8px;background:transparent;">
        <?php if ($is_online): ?>
        <span title="<?= $u_conn_type==='static' ? 'Static — Online' : 'PPPoE — Online' ?>"
            style="display:inline-flex;align-items:center;justify-content:center;width:22px;height:22px;border-radius:50%;
                   background:<?= $u_conn_type==='static' ? 'var(--ds-brand-soft)' : 'var(--ds-success-soft)' ?>;">
            <i class="<?= $u_conn_type==='static' ? 'fa fa-ethernet' : 'fa fa-circle' ?>"
               style="font-size:<?= $u_conn_type==='static' ? '10px' : '7px' ?>;
                      color:<?= $u_conn_type==='static' ? 'var(--ds-brand)' : 'var(--ds-success)' ?>;"></i>
        </span>
        <?php else: ?>
        <span title="<?= $u_conn_type==='static' ? 'Static — Offline' : 'PPPoE — Offline' ?>"
            style="display:inline-flex;align-items:center;justify-content:center;width:22px;height:22px;border-radius:50%;background:var(--ds-surface-2);">
            <i class="<?= $u_conn_type==='static' ? 'fa fa-ethernet' : 'fa fa-circle' ?>"
               style="font-size:<?= $u_conn_type==='static' ? '10px' : '7px' ?>;color:var(--ds-line-strong);"></i>
        </span>
        <?php endif; ?>
    </td>

    <td class="id       <?= empty($settings['id'])        ? 'hidden-col' : '' ?>" style="padding:9px 12px;color:var(--text-muted);font-size:11px;font-weight:700;font-family:monospace;"><?= $u['id'] ?></td>

    <td class="username <?= empty($settings['username'])  ? 'hidden-col' : '' ?>" style="padding:9px 12px;">
        <a href="user_view.php?user=<?= urlencode($u['username']) ?>"
           style="color:var(--ds-brand);font-weight:600;text-decoration:none;font-size:13px;">
            <?= htmlspecialchars($u['username']) ?>
        </a>
        <div style="margin-top:2px;">
            <span style="background:<?= $st_bg ?>;color:<?= $st_col ?>;padding:1px 6px;
                border-radius:10px;font-size:9px;font-weight:700;text-transform:uppercase;">
                <?= ucfirst($acct_status) ?>
            </span>
        </div>
    </td>

    <td class="full_name<?= empty($settings['full_name']) ? 'hidden-col' : '' ?>" style="padding:9px 12px;">
        <a href="user_view.php?user=<?= urlencode($u['username']) ?>"
           style="color:var(--text-primary);font-weight:500;text-decoration:none;">
            <?= htmlspecialchars($u['full_name'] ?? '—') ?>
        </a>
    </td>

    <td class="user_code<?= empty($settings['user_code']) ? 'hidden-col' : '' ?>" style="padding:9px 12px;font-family:monospace;font-size:11.5px;color:var(--text-secondary);">
        <?= htmlspecialchars($u['user_code'] ?? '—') ?>
    </td>

    <td class="phone    <?= empty($settings['phone'])     ? 'hidden-col' : '' ?>" style="padding:9px 12px;">
        <?php if ($u['phone']): ?>
        <a href="tel:<?= htmlspecialchars($u['phone']) ?>" style="color:var(--text-primary);text-decoration:none;font-size:12.5px;">
            <?= htmlspecialchars($u['phone']) ?>
        </a>
        <?php else: ?><span style="color:var(--text-muted);">—</span><?php endif; ?>
    </td>

    <td class="address  <?= empty($settings['address'])   ? 'hidden-col' : '' ?>" style="padding:9px 12px;font-size:12px;color:var(--text-secondary);max-width:160px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;">
        <?= htmlspecialchars($u['address'] ?? '—') ?>
    </td>

    <td class="plan     <?= empty($settings['plan'])      ? 'hidden-col' : '' ?>" style="padding:9px 12px;">
        <?php if ($u['plan_name']): ?>
        <a href="<?= buildUrl(['filter_plan'=>$u['plan_id'],'page'=>1]) ?>"
           style="display:inline-flex;align-items:center;gap:4px;background:color-mix(in srgb, var(--ds-violet) 10%, transparent);
                  color:var(--ds-violet);padding:2px 8px;border-radius:10px;font-size:11.5px;font-weight:600;
                  text-decoration:none;" title="Filter by this package">
            <i class="fa fa-wifi" style="font-size:9px;"></i>
            <?= htmlspecialchars($u['plan_name']) ?>
        </a>
        <?php else: ?><span style="color:var(--text-muted);">—</span><?php endif; ?>
    </td>

    <?php if ($has_ctype): ?>
    <td class="ctype    <?= empty($settings['ctype'])     ? 'hidden-col' : '' ?>" style="padding:9px 12px;">
        <?php if (!empty($u['type_name'])): ?>
        <a href="<?= buildUrl(['filter_type'=>$u['customer_type_id'],'page'=>1]) ?>"
           style="display:inline-flex;align-items:center;gap:5px;padding:2px 9px;border-radius:10px;
                  font-size:11.5px;font-weight:600;text-decoration:none;
                  background:<?= htmlspecialchars($u['type_color'] ?: 'var(--ds-ink-3)') ?>1a;
                  color:<?= htmlspecialchars($u['type_color'] ?: 'var(--ds-ink-3)') ?>;"
           title="Filter by this customer type">
            <span style="width:7px;height:7px;border-radius:50%;background:<?= htmlspecialchars($u['type_color'] ?: 'var(--ds-ink-3)') ?>;"></span>
            <?= htmlspecialchars($u['type_name']) ?>
        </a>
        <?php else: ?><span style="color:var(--text-muted);">—</span><?php endif; ?>
    </td>
    <?php endif; ?>

    <td class="branch   <?= empty($settings['branch'])    ? 'hidden-col' : '' ?>" style="padding:9px 12px;">
        <?php if ($u['branch_name'] && isSuperAdmin()): ?>
        <a href="<?= buildUrl(['filter_branch'=>$u['branch_id'],'page'=>1]) ?>"
           style="display:inline-flex;align-items:center;gap:4px;background:rgba(6,182,212,0.1);
                  color:var(--ds-info);padding:2px 8px;border-radius:10px;font-size:11.5px;font-weight:600;
                  text-decoration:none;" title="Filter by this branch">
            <i class="fa fa-sitemap" style="font-size:9px;"></i>
            <?= htmlspecialchars($u['branch_name']) ?>
        </a>
        <?php else: ?>
        <span style="font-size:12px;color:var(--text-secondary);">
            <?= htmlspecialchars($u['branch_name'] ?? '—') ?>
        </span>
        <?php endif; ?>
    </td>

    <td class="expiry   <?= empty($settings['expiry'])    ? 'hidden-col' : '' ?>" style="padding:9px 12px;">
        <?= $exp_html ?>
    </td>

    <td class="created  <?= empty($settings['created'])   ? 'hidden-col' : '' ?>" style="padding:9px 12px;font-size:12px;color:var(--text-secondary);">
        <?= !empty($u['created_at']) && $u['created_at'] !== '0000-00-00 00:00:00'
            ? date('d M Y', strtotime($u['created_at'])) : '—' ?>
    </td>

    <td style="padding:9px 10px;text-align:center;">
        <div style="display:flex;gap:4px;justify-content:center;flex-wrap:nowrap;">
            <a href="user_view.php?user=<?= urlencode($u['username']) ?>" class="act-btn act-view" title="View Profile">
                <i class="fa fa-eye"></i>
            </a>
            <?php if (canEdit('customers')): ?>
            <a href="user_edit.php?user=<?= urlencode($u['username']) ?>" class="act-btn act-edit" title="Edit">
                <i class="fa fa-pen-to-square"></i>
            </a>
            <a href="fup_reset.php?username=<?= urlencode($u['username']) ?>" class="act-btn act-fup"
               title="Reset FUP" onclick="return confirm('Reset FUP for <?= htmlspecialchars(addslashes($u['username'])) ?>?')">
                <i class="fa fa-rotate-right"></i>
            </a>
            <?php endif; ?>
            <?php if (canDelete('customers')): ?>
            <a href="users.php?del=<?= urlencode($u['username']) ?>&<?= http_build_query(array_intersect_key($_GET, array_flip(['filter_status','filter_online','filter_branch','filter_plan','filter_type','filter_expiry','sort','order','per_page','page']))) ?>"
               class="act-btn act-delete" title="Delete"
               onclick="return confirm('Permanently delete <?= htmlspecialchars(addslashes($u['username'])) ?>? This cannot be undone.')">
                <i class="fa fa-trash"></i>
            </a>
            <?php endif; ?>
        </div>
    </td>
</tr>
<?php endwhile;
else: ?>
<tr>
    <td colspan="<?= 12 + ($has_ctype ? 1 : 0) + ((canEdit('customers') && canAction('bulk_edit')) ? 1 : 0) ?>"
        style="padding:50px;text-align:center;color:var(--text-muted);background:var(--bg-table-row);">
        <i class="fa fa-users-slash" style="font-size:36px;display:block;margin-bottom:12px;color:var(--ds-line-strong);"></i>
        <strong style="font-size:14px;display:block;margin-bottom:6px;">No customers found</strong>
        <span style="font-size:12.5px;">
            <?= $has_filter ? 'Try adjusting or clearing your filters.' : 'No customers added yet.' ?>
        </span>
        <?php if ($has_filter): ?>
        <br><a href="users.php" style="color:var(--ds-accent);font-size:12.5px;margin-top:8px;display:inline-block;">Clear all filters</a>
        <?php endif; ?>
    </td>
</tr>
<?php endif; ?>
</tbody>
</table>
</div>

<!-- ── Pagination ── -->
<?php if ($total_pages > 1 || $total_count > 10): ?>
<div style="display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;
            gap:10px;padding:12px 16px;border-top:1px solid var(--border-color);">
    <div style="font-size:12px;color:var(--text-muted);">
        Showing
        <strong style="color:var(--text-primary);"><?= number_format($offset+1) ?>–<?= number_format(min($offset+$per_page,$total_count)) ?></strong>
        of <strong style="color:var(--text-primary);"><?= number_format($total_count) ?></strong>
        · Page <strong style="color:var(--text-primary);"><?= $page ?></strong> / <strong style="color:var(--text-primary);"><?= $total_pages ?></strong>
    </div>
    <?php if ($total_pages > 1): ?>
    <div style="display:flex;gap:4px;align-items:center;flex-wrap:wrap;">
        <?php
        $pbase = buildUrl(['page'=>'__P__']);
        $sq    = "display:inline-flex;align-items:center;justify-content:center;width:32px;height:32px;border-radius:7px;border:1.5px solid var(--border-color);background:var(--bg-card);color:var(--text-primary);text-decoration:none;font-size:11px;";
        $num   = "display:inline-flex;align-items:center;justify-content:center;min-width:32px;height:32px;padding:0 8px;border-radius:7px;border:1.5px solid var(--border-color);background:var(--bg-card);color:var(--text-primary);text-decoration:none;font-size:12.5px;";
        $act   = $num . "background:#2563eb;color:#fff;border-color:#2563eb;font-weight:700;";
        $dis   = $sq  . "opacity:0.35;pointer-events:none;";
        $dot   = "color:var(--text-muted);padding:0 2px;";

        echo $page > 1
            ? '<a href="'.str_replace('__P__',$page-1,$pbase).'" style="'.$sq.'"><i class="fa fa-chevron-left" style="font-size:10px;"></i></a>'
            : '<span style="'.$dis.'"><i class="fa fa-chevron-left" style="font-size:10px;"></i></span>';

        $ps = max(1,$page-2); $pe = min($total_pages,$page+2);
        if ($ps>1) { echo '<a href="'.str_replace('__P__',1,$pbase).'" style="'.$num.'">1</a>'; if ($ps>2) echo '<span style="'.$dot.'">…</span>'; }
        for ($i=$ps;$i<=$pe;$i++) echo '<a href="'.str_replace('__P__',$i,$pbase).'" style="'.($i===$page?$act:$num).'">'.$i.'</a>';
        if ($pe<$total_pages) { if ($pe<$total_pages-1) echo '<span style="'.$dot.'">…</span>'; echo '<a href="'.str_replace('__P__',$total_pages,$pbase).'" style="'.$num.'">'.$total_pages.'</a>'; }

        echo $page < $total_pages
            ? '<a href="'.str_replace('__P__',$page+1,$pbase).'" style="'.$sq.'"><i class="fa fa-chevron-right" style="font-size:10px;"></i></a>'
            : '<span style="'.$dis.'"><i class="fa fa-chevron-right" style="font-size:10px;"></i></span>';
        ?>
    </div>
    <?php endif; ?>
</div>
<?php endif; ?>
</div>

<?php if (canEdit('customers') && canAction('bulk_edit')): ?>
<!-- ══ Bulk selection bar (shown only while bulk mode is on) ══ -->
<div id="bulkBar" style="display:none;position:fixed;left:50%;transform:translateX(-50%);bottom:22px;
     z-index:900;align-items:center;gap:12px;padding:10px 14px;border-radius:12px;
     background:var(--ds-ink);color:var(--ds-ink-inverse);box-shadow:0 10px 30px rgba(0,0,0,.3);font-size:12.5px;white-space:nowrap;">
    <span><strong id="bulkCount">0</strong> selected</span>
    <?php if ($total_count > 0): ?>
    <button type="button" id="bulkAllBtn" onclick="bulkSelectAllMatching()"
        style="background:rgba(255,255,255,.14);border:0;color:var(--ds-ink-inverse);padding:5px 10px;border-radius:7px;
               cursor:pointer;font-size:12px;font-weight:600;">
        Select all <?= number_format($total_count) ?> matching this filter
    </button>
    <?php endif; ?>
    <button type="button" onclick="bulkClear()"
        style="background:transparent;border:1px solid rgba(255,255,255,.28);color:var(--ds-line);padding:5px 10px;
               border-radius:7px;cursor:pointer;font-size:12px;">
        Clear
    </button>
    <button type="button" id="bulkEditBtn" onclick="openBulkModal()" disabled
        style="background:var(--ds-violet);border:0;color:var(--ds-ink-inverse);padding:6px 14px;border-radius:7px;
               font-weight:700;font-size:12px;">
        <i class="fa fa-pen-to-square"></i> Edit
    </button>
    <button type="button" onclick="exitBulkMode()" title="Leave bulk mode"
        style="background:transparent;border:1px solid rgba(255,255,255,.28);color:var(--ds-line);padding:5px 10px;
               border-radius:7px;cursor:pointer;font-size:12px;">
        Cancel
    </button>
</div>

<!-- ══ Bulk edit modal ══ -->
<div id="bulkModal" style="display:none;position:fixed;inset:0;z-index:1000;background:color-mix(in srgb, var(--ds-ink) 55%, transparent);
     align-items:center;justify-content:center;padding:18px;">
  <div style="background:var(--bg-card);border:1px solid var(--border-color);border-radius:14px;
       width:100%;max-width:660px;max-height:92vh;overflow:auto;box-shadow:0 24px 60px rgba(0,0,0,.32);">

    <div style="display:flex;align-items:center;gap:10px;padding:16px 18px;border-bottom:1px solid var(--border-color);">
        <i class="fa fa-layer-group" style="color:var(--ds-violet);font-size:16px;"></i>
        <div>
            <div style="font-size:14px;font-weight:800;color:var(--text-primary);">Bulk edit customers</div>
            <div style="font-size:11.5px;color:var(--text-muted);">
                Applying to <strong id="bulkModalCount">0</strong> customer(s). Only ticked fields are changed.
            </div>
        </div>
        <button type="button" onclick="closeBulkModal()"
            style="margin-left:auto;background:transparent;border:0;font-size:18px;color:var(--text-muted);cursor:pointer;"
            title="Close">&times;</button>
    </div>

    <form id="bulkForm" onsubmit="return submitBulk(event)">
        <?= csrf_field() ?>
        <input type="hidden" name="scope" id="bulkScope" value="selected">
        <div id="bulkUsernames"></div>

        <!-- current filter, used only when scope=filter -->
        <?php foreach (['q','filter_status','filter_online','filter_branch','filter_plan','filter_type','filter_expiry'] as $fk): ?>
        <input type="hidden" name="<?= $fk ?>" value="<?= htmlspecialchars((string)($_GET[$fk] ?? '')) ?>">
        <?php endforeach; ?>

        <div style="padding:6px 18px 4px;">

            <!-- Package -->
            <div style="display:grid;grid-template-columns:20px 132px 1fr;gap:10px;align-items:center;
                        padding:10px 0;border-bottom:1px solid var(--border-table);">
                <input type="checkbox" name="set_plan" value="1" id="set_plan"
                       onchange="bulkToggleField('plan')"
                       style="width:15px;height:15px;cursor:pointer;">
                <label for="set_plan" style="font-size:12.5px;font-weight:600;color:var(--text-primary);cursor:pointer;">
                    <i class="fa fa-wifi" style="color:var(--ds-brand);width:14px;"></i> Package
                </label>
                <select name="plan_id" id="plan_id" disabled
                        style="padding:7px 9px;border-radius:8px;border:1px solid var(--border-color);
                               background:var(--bg-card);color:var(--text-primary);font-size:12.5px;width:100%;">
                    <?php foreach ($plans_list as $p): ?>
                    <option value="<?= (int)$p['id'] ?>"><?= htmlspecialchars($p['name']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>

            <!-- Customer type -->
            <?php if ($has_ctype): ?>
            <div style="display:grid;grid-template-columns:20px 132px 1fr;gap:10px;align-items:center;
                        padding:10px 0;border-bottom:1px solid var(--border-table);">
                <input type="checkbox" name="set_type" value="1" id="set_type"
                       onchange="bulkToggleField('type')"
                       style="width:15px;height:15px;cursor:pointer;">
                <label for="set_type" style="font-size:12.5px;font-weight:600;color:var(--text-primary);cursor:pointer;">
                    <i class="fa fa-tags" style="color:var(--ds-info);width:14px;"></i> Customer type
                </label>
                <select name="customer_type_id" id="customer_type_id" disabled
                        style="padding:7px 9px;border-radius:8px;border:1px solid var(--border-color);
                               background:var(--bg-card);color:var(--text-primary);font-size:12.5px;width:100%;">
                    <option value="0">— Not set —</option>
                    <?php foreach ($types_list as $ct): ?>
                    <option value="<?= (int)$ct['id'] ?>"><?= htmlspecialchars($ct['name']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <?php endif; ?>

            <!-- Branch (superadmin only) -->
            <?php if (isSuperAdmin()): ?>
            <div style="display:grid;grid-template-columns:20px 132px 1fr;gap:10px;align-items:center;
                        padding:10px 0;border-bottom:1px solid var(--border-table);">
                <input type="checkbox" name="set_branch" value="1" id="set_branch"
                       onchange="bulkToggleField('branch')"
                       style="width:15px;height:15px;cursor:pointer;">
                <label for="set_branch" style="font-size:12.5px;font-weight:600;color:var(--text-primary);cursor:pointer;">
                    <i class="fa fa-sitemap" style="color:var(--ds-violet);width:14px;"></i> Branch
                </label>
                <select name="branch_id" id="branch_id" disabled
                        style="padding:7px 9px;border-radius:8px;border:1px solid var(--border-color);
                               background:var(--bg-card);color:var(--text-primary);font-size:12.5px;width:100%;">
                    <?php foreach ($branches_list as $b): ?>
                    <option value="<?= (int)$b['id'] ?>"><?= htmlspecialchars($b['name']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <?php endif; ?>

            <!-- Expiry -->
            <div style="display:grid;grid-template-columns:20px 132px 1fr;gap:10px;align-items:center;
                        padding:10px 0;border-bottom:1px solid var(--border-table);">
                <input type="checkbox" name="set_expiry" value="1" id="set_expiry"
                       onchange="bulkToggleField('expiry')"
                       style="width:15px;height:15px;cursor:pointer;">
                <label for="set_expiry" style="font-size:12.5px;font-weight:600;color:var(--text-primary);cursor:pointer;">
                    <i class="fa fa-calendar" style="color:var(--ds-warning);width:14px;"></i> Expiry date
                </label>
                <div style="display:flex;gap:8px;flex-wrap:wrap;">
                    <select name="expiry_mode" id="expiry_mode" disabled onchange="bulkExpiryMode()"
                            data-bulk-field="expiry"
                            style="padding:7px 9px;border-radius:8px;border:1px solid var(--border-color);
                                   background:var(--bg-card);color:var(--text-primary);font-size:12.5px;flex:1 1 190px;">
                        <option value="today_days">Set to today + N days</option>
                        <option value="add_days">Add N days to current expiry</option>
                        <option value="add_months">Add N months to current expiry</option>
                        <option value="set">Set an exact date</option>
                    </select>
                    <span id="expiryNumWrap" style="display:flex;align-items:center;gap:5px;">
                        <input type="number" name="expiry_days" id="expiry_days" value="30" min="1" max="3650"
                               disabled data-bulk-field="expiry"
                               style="width:78px;padding:7px 9px;border-radius:8px;border:1px solid var(--border-color);
                                      background:var(--bg-card);color:var(--text-primary);font-size:12.5px;">
                        <span id="expiryUnit" style="font-size:11.5px;color:var(--text-muted);">days</span>
                    </span>
                    <input type="date" name="expiry_date" id="expiry_date" disabled data-bulk-field="expiry"
                           style="display:none;padding:7px 9px;border-radius:8px;border:1px solid var(--border-color);
                                  background:var(--bg-card);color:var(--text-primary);font-size:12.5px;">
                </div>
            </div>

            <!-- Status -->
            <div style="display:grid;grid-template-columns:20px 132px 1fr;gap:10px;align-items:center;
                        padding:10px 0;">
                <input type="checkbox" name="set_status" value="1" id="set_status"
                       onchange="bulkToggleField('status')"
                       style="width:15px;height:15px;cursor:pointer;">
                <label for="set_status" style="font-size:12.5px;font-weight:600;color:var(--text-primary);cursor:pointer;">
                    <i class="fa fa-toggle-on" style="color:var(--ds-success);width:14px;"></i> Status
                </label>
                <select name="status" id="status" disabled
                        style="padding:7px 9px;border-radius:8px;border:1px solid var(--border-color);
                               background:var(--bg-card);color:var(--text-primary);font-size:12.5px;width:100%;">
                    <option value="active">Active — allow service, clear block</option>
                    <option value="inactive">Inactive — refuse service</option>
                    <option value="blocked">Blocked — refuse service</option>
                </select>
            </div>

            <div id="bulkResult" style="display:none;margin:6px 0 2px;padding:10px 12px;border-radius:9px;
                 font-size:12.5px;line-height:1.5;"></div>
        </div>

        <div style="display:flex;gap:9px;justify-content:flex-end;padding:14px 18px;
                    border-top:1px solid var(--border-color);">
            <button type="button" onclick="closeBulkModal()"
                style="padding:8px 16px;border-radius:8px;border:1px solid var(--border-color);
                       background:var(--bg-card);color:var(--text-secondary);font-size:12.5px;font-weight:600;cursor:pointer;">
                Cancel
            </button>
            <button type="submit" id="bulkSubmit"
                style="padding:8px 18px;border-radius:8px;border:0;background:var(--ds-violet);color:var(--ds-ink-inverse);
                       font-size:12.5px;font-weight:700;cursor:pointer;">
                <i class="fa fa-check"></i> Apply changes
            </button>
        </div>
    </form>
  </div>
</div>
<?php endif; ?>

</div><!-- /main -->

<?php include 'includes/footer.php'; ?>

<script>
/* CSRF token for AJAX saves */
const CSRF_TOKEN = <?= json_encode(csrf_token()) ?>;

/* ── Toggle column visibility ── */
function toggleColumn(col, state) {
    /* Update checkmark in panel */
    var chk  = document.getElementById('colCb_' + col);
    var mark = document.getElementById('colCheck_' + col);
    if (chk)  chk.checked   = state;
    if (mark) mark.textContent = state ? '✓' : '';

    /* Visibility is driven by the .hidden-col class, not an inline style —
       PHP re-renders that same class on the next page load, so the saved
       preference and the table can never drift apart. */
    document.querySelectorAll('.' + col).forEach(function(el) {
        el.style.display = '';
        el.classList.toggle('hidden-col', !state);
    });

    /* Save to server */
    fetch('save_columns.php', {
        method: 'POST',
        headers: {'Content-Type': 'application/x-www-form-urlencoded'},
        body: 'col=' + encodeURIComponent(col) + '&state=' + (state ? 1 : 0)
            + '&csrf_token=' + encodeURIComponent(CSRF_TOKEN)
    })
    .then(function(r) { return r.json(); })
    .then(function(d) {
        if (d.status !== 'ok') console.warn('Column save error:', d.msg);
    })
    .catch(function(err) { console.warn('Column save network error:', err); });
}

/* ── Set all columns ── */
function setAllCols(state) {
    <?php foreach (array_keys($default_columns) as $col): ?>
    toggleColumn('<?= $col ?>', state);
    <?php endforeach; ?>
}

/* ── Dropdown toggle ── */
function toggleDrop(id) {
    var el = document.getElementById(id);
    var isOpen = el.classList.contains('open');
    /* Close all dropdowns first */
    document.querySelectorAll('.uf-dropdown.open').forEach(function(d) {
        d.classList.remove('open');
    });
    if (!isOpen) el.classList.add('open');
}

/* ── Filter items in dropdown search ── */
function filterDropItems(dropId, query) {
    var q = query.toLowerCase();
    var drop = document.getElementById(dropId);
    drop.querySelectorAll('.uf-drop-item[data-label]').forEach(function(item) {
        var label = item.getAttribute('data-label') || '';
        item.style.display = label.includes(q) ? '' : 'none';
    });
}

/* ── Close all dropdowns on outside click ── */
document.addEventListener('click', function(e) {
    if (!e.target.closest('.uf-dropdown')) {
        document.querySelectorAll('.uf-dropdown.open').forEach(function(d) {
            d.classList.remove('open');
        });
    }
});

/* ══════════════════════ Bulk edit ══════════════════════ */
var BULK_FILTER_TOTAL = <?= (int)$total_count ?>;
var bulkAllMatching   = false;   /* true = "every customer matching the filter" */
var bulkMode          = false;   /* true = selection column is visible */

function bulkBoxes() {
    return Array.prototype.slice.call(document.querySelectorAll('.bulk-cb'));
}
function bulkSelected() {
    return bulkBoxes().filter(function(c) { return c.checked; })
                      .map(function(c) { return c.value; });
}
function bulkIsFilterScope() { return bulkAllMatching && BULK_FILTER_TOTAL > 0; }
function bulkSelCount()      { return bulkIsFilterScope() ? BULK_FILTER_TOTAL : bulkSelected().length; }

/* Entering bulk mode reveals the checkbox column (CSS: body.bulk-mode) and the
   bottom bar. Leaving it hides both and drops the selection, so the list goes
   back to its normal read-only layout. */
function enterBulkMode() {
    bulkMode = true;
    document.body.classList.add('bulk-mode');

    var bar   = document.getElementById('bulkBar');
    var btn   = document.getElementById('bulkTopBtn');
    var label = document.getElementById('bulkTopLabel');

    if (bar)   bar.style.display = 'flex';
    if (btn)   btn.classList.add('is-active');
    if (label) label.textContent = 'Done';

    bulkSync();
}

function exitBulkMode() {
    bulkMode        = false;
    bulkAllMatching = false;

    document.body.classList.remove('bulk-mode');
    bulkBoxes().forEach(function(c) { c.checked = false; });

    var bar   = document.getElementById('bulkBar');
    var btn   = document.getElementById('bulkTopBtn');
    var label = document.getElementById('bulkTopLabel');

    if (bar)   bar.style.display = 'none';
    if (btn)   btn.classList.remove('is-active');
    if (label) label.textContent = 'Bulk Edit';

    closeBulkModal();
    bulkSync();
}

function toggleBulkMode() {
    if (bulkMode) exitBulkMode(); else enterBulkMode();
}

function bulkSync() {
    var n     = bulkSelCount();
    var cnt   = document.getElementById('bulkCount');
    var badge = document.getElementById('bulkBadge');
    var edit  = document.getElementById('bulkEditBtn');

    if (cnt) cnt.textContent = n.toLocaleString();

    if (badge) {
        badge.style.display = (bulkMode && n > 0) ? 'inline-block' : 'none';
        badge.textContent   = n.toLocaleString();
    }
    if (edit) {
        edit.disabled      = (n === 0);
        edit.style.opacity = (n === 0) ? .45 : 1;
    }

    var all = document.getElementById('bulkAll');
    if (all) {
        var boxes = bulkBoxes();
        var every = boxes.length > 0 && boxes.every(function(c) { return c.checked; });
        all.checked       = every;
        all.indeterminate = !every && boxes.some(function(c) { return c.checked; });
    }

    var allBtn = document.getElementById('bulkAllBtn');
    if (allBtn) allBtn.style.display = bulkIsFilterScope() ? 'none' : '';
}

function bulkToggleAll(el) {
    bulkAllMatching = false;
    bulkBoxes().forEach(function(c) { c.checked = el.checked; });
    bulkSync();
}

/* Ticking one row by hand means the operator is hand-picking again, so drop
   out of "all matching the filter" mode. */
function bulkOnRowChange() {
    bulkAllMatching = false;
    bulkSync();
}

function bulkSelectAllMatching() {
    bulkAllMatching = true;
    bulkBoxes().forEach(function(c) { c.checked = true; });
    bulkSync();
}

function bulkClear() {
    bulkAllMatching = false;
    bulkBoxes().forEach(function(c) { c.checked = false; });
    bulkSync();
}

/* Enable/disable one field group from its "apply this" checkbox. */
function bulkToggleField(name) {
    var box = document.getElementById('set_' + name);
    if (!box) return;

    var on  = box.checked;
    var map = { plan: 'plan_id', type: 'customer_type_id', branch: 'branch_id', status: 'status' };

    document.querySelectorAll('[data-bulk-field="' + name + '"]').forEach(function(el) {
        el.disabled      = !on;
        el.style.opacity = on ? 1 : .55;
    });
    if (map[name]) {
        var el = document.getElementById(map[name]);
        if (el) { el.disabled = !on; el.style.opacity = on ? 1 : .55; }
    }
    if (name === 'expiry') bulkExpiryMode();
}

function bulkExpiryMode() {
    var modeEl  = document.getElementById('expiry_mode');
    if (!modeEl) return;
    var m       = modeEl.value;
    var numWrap = document.getElementById('expiryNumWrap');
    var dateEl  = document.getElementById('expiry_date');
    var daysEl  = document.getElementById('expiry_days');
    var unit    = document.getElementById('expiryUnit');
    var isDate  = (m === 'set');

    numWrap.style.display = isDate ? 'none' : 'flex';
    dateEl.style.display  = isDate ? '' : 'none';
    if (unit) unit.textContent = (m === 'add_months') ? 'months' : 'days';

    var on = document.getElementById('set_expiry').checked;
    dateEl.disabled = !on;
    if (daysEl) daysEl.disabled = !on;
}

function openBulkModal() {
    var n = bulkSelCount();
    if (n === 0) {
        alert('Tick the customers you want to change — or click "Select all … matching this filter" — then press Bulk Edit.');
        return;
    }

    var wrap = document.getElementById('bulkUsernames');
    wrap.innerHTML = '';
    if (!bulkIsFilterScope()) {
        bulkSelected().forEach(function(u) {
            var i = document.createElement('input');
            i.type = 'hidden'; i.name = 'usernames[]'; i.value = u;
            wrap.appendChild(i);
        });
    }
    document.getElementById('bulkScope').value = bulkIsFilterScope() ? 'filter' : 'selected';
    document.getElementById('bulkModalCount').textContent = n.toLocaleString();

    var res = document.getElementById('bulkResult');
    res.style.display = 'none';

    document.getElementById('bulkModal').style.display = 'flex';

    ['plan', 'type', 'branch', 'expiry', 'status'].forEach(bulkToggleField);
}

function closeBulkModal() {
    document.getElementById('bulkModal').style.display = 'none';
}

function bulkShowResult(msg, ok) {
    var el = document.getElementById('bulkResult');
    el.style.display    = 'block';
    el.style.background = ok ? 'rgba(22,163,74,.10)' : 'rgba(220,38,38,.10)';
    el.style.border     = '1px solid ' + (ok ? 'rgba(22,163,74,.30)' : 'rgba(220,38,38,.30)');
    el.style.color      = ok ? '#16a34a' : '#dc2626';
    el.textContent      = msg;
}

async function submitBulk(ev) {
    ev.preventDefault();

    var form = document.getElementById('bulkForm');
    var btn  = document.getElementById('bulkSubmit');
    var orig = btn.innerHTML;

    btn.disabled  = true;
    btn.innerHTML = '<i class="fa fa-spinner fa-spin"></i> Applying…';

    try {
        var res  = await fetch('bulk_update.php', { method: 'POST', body: new FormData(form) });
        var data = null;
        try { data = await res.json(); } catch (e) { data = null; }
        if (!data) throw new Error('The server returned HTTP ' + res.status + ' without JSON.');

        if (data.status !== 'ok') throw new Error(data.message || 'The update failed.');

        bulkShowResult(data.message, true);
        setTimeout(function() { window.location.reload(); }, 1400);

    } catch (err) {
        bulkShowResult(err.message, false);
        btn.disabled  = false;
        btn.innerHTML = orig;
    }
    return false;
}

/* Escape closes the modal */
document.addEventListener('keydown', function(e) {
    if (e.key === 'Escape') {
        var m = document.getElementById('bulkModal');
        if (m && m.style.display === 'flex') closeBulkModal();
    }
});

/* Keep the header checkbox honest on first paint */
if (document.readyState !== 'loading') bulkSync();
else document.addEventListener('DOMContentLoaded', bulkSync);
</script>
