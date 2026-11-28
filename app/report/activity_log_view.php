<?php
include '../config.php';
include '../includes/auth.php';
include '../includes/logger.php';
Logger::setDB($conn);

if (!isset($_SESSION['user_id'])) { header("Location: /isp-system/index.php"); exit; }
requireView('logs');

$page_title = "Activity Logs";
$active     = "logs";

/* ── Filters ── */
$f_admin    = trim($_GET['admin']  ?? '');
$f_module   = trim($_GET['module'] ?? '');
$f_action   = trim($_GET['action'] ?? '');
$f_date     = trim($_GET['date']   ?? '');
$f_search   = trim($_GET['search'] ?? '');

$wheres = ['1=1'];
if ($f_admin)  $wheres[] = "username LIKE '%" . $conn->real_escape_string($f_admin)  . "%'";
if ($f_module) $wheres[] = "module   = '"     . $conn->real_escape_string($f_module)  . "'";
if ($f_action) $wheres[] = "action   = '"     . $conn->real_escape_string($f_action)  . "'";
if ($f_date)   $wheres[] = "DATE(created_at)  = '" . $conn->real_escape_string($f_date) . "'";
if ($f_search) $wheres[] = "(description LIKE '%" . $conn->real_escape_string($f_search) . "%' OR record_id LIKE '%" . $conn->real_escape_string($f_search) . "%')";
$where = implode(' AND ', $wheres);

/* ── CSV export ── */
if (isset($_GET['export'])) {
    $rows = $conn->query("SELECT * FROM activity_logs WHERE $where ORDER BY created_at DESC");
    header('Content-Type: text/csv');
    header('Content-Disposition: attachment; filename="activity_log_' . date('Ymd_His') . '.csv"');
    $out = fopen('php://output', 'w');
    fputcsv($out, ['ID','Admin','Module','Action','Record','Description','IP','Browser','Time']);
    while ($r = $rows->fetch_assoc())
        fputcsv($out, [$r['id'],$r['username'],$r['module'],$r['action'],$r['record_id'],$r['description'],$r['ip_address'],substr($r['user_agent'],0,60),$r['created_at']]);
    fclose($out); exit;
}

/* ── Pagination ── */
$per_page = max(10, min(100, (int)($_GET['per_page'] ?? 25)));
$page     = max(1, (int)($_GET['page'] ?? 1));
$total    = (int)$conn->query("SELECT COUNT(*) c FROM activity_logs WHERE $where")->fetch_assoc()['c'];
$pages    = max(1, (int)ceil($total / $per_page));
$page     = min($page, $pages);
$offset   = ($page - 1) * $per_page;

$result = $conn->query("SELECT * FROM activity_logs WHERE $where ORDER BY created_at DESC LIMIT $per_page OFFSET $offset");

/* ── Distinct values for filter dropdowns ── */
$modules = $conn->query("SELECT DISTINCT module FROM activity_logs ORDER BY module");
$actions = $conn->query("SELECT DISTINCT action FROM activity_logs ORDER BY action");

/* ── Action colour map ── */
function actionStyle($action) {
    $map = [
        'CREATE'  => ['#dcfce7','#16a34a','fa-plus-circle'],
        'UPDATE'  => ['#dbeafe','#1d4ed8','fa-pen'],
        'DELETE'  => ['#fee2e2','#dc2626','fa-trash'],
        'RENEW'   => ['#f0fdf4','#15803d','fa-rotate-right'],
        'GRACE'   => ['#fef9c3','#92400e','fa-clock'],
        'STATUS'  => ['#ede9fe','#6d28d9','fa-toggle-on'],
        'LOGIN'   => ['#cffafe','#0e7490','fa-right-to-bracket'],
        'LOGOUT'  => ['#f1f5f9','#64748b','fa-right-from-bracket'],
        'REBOOT'  => ['#ffedd5','#c2410c','fa-power-off'],
        'WIFI'    => ['#ede9fe','#7c3aed','fa-wifi'],
        'IMPORT'  => ['#dcfce7','#15803d','fa-file-import'],
    ];
    return $map[strtoupper($action)] ?? ['#f1f5f9','#64748b','fa-circle'];
}

include '../includes/header.php';
include '../includes/sidebar.php';
include '../includes/topbar.php';
?>

<?php include __DIR__ . '/report_styles.php'; ?>

<div class="main" role="main">
<div class="rp-wrap">

<div class="rp-header">
    <div>
        <h2 class="rp-title"><i class="fa fa-clock-rotate-left" style="color:var(--ds-violet);"></i> Activity Logs</h2>
        <p class="rp-subtitle">All admin actions — creates, edits, deletes, renewals and more</p>
    </div>
    <div class="rp-header-actions">
        <a href="?<?= http_build_query(array_merge($_GET, ['export'=>1])) ?>" class="rp-btn rp-btn-green">
            <i class="fa fa-download"></i> Export CSV
        </a>
    </div>
</div>

<!-- Filters -->
<form method="get" class="rp-filters">
    <div class="rp-filter-field">
        <label>Admin</label>
        <input type="text" name="admin" value="<?= htmlspecialchars($f_admin) ?>" placeholder="Admin username" class="rp-input">
    </div>
    <div class="rp-filter-field">
        <label>Module</label>
        <select name="module" class="rp-input" onchange="this.form.submit()">
            <option value="">All Modules</option>
            <?php if ($modules) while ($m = $modules->fetch_assoc()): ?>
            <option value="<?= $m['module'] ?>" <?= $f_module === $m['module'] ? 'selected' : '' ?>><?= htmlspecialchars($m['module']) ?></option>
            <?php endwhile; ?>
        </select>
    </div>
    <div class="rp-filter-field">
        <label>Action</label>
        <select name="action" class="rp-input" onchange="this.form.submit()">
            <option value="">All Actions</option>
            <?php if ($actions) while ($a = $actions->fetch_assoc()): ?>
            <option value="<?= $a['action'] ?>" <?= $f_action === $a['action'] ? 'selected' : '' ?>><?= htmlspecialchars($a['action']) ?></option>
            <?php endwhile; ?>
        </select>
    </div>
    <div class="rp-filter-field">
        <label>Date</label>
        <input type="date" name="date" value="<?= htmlspecialchars($f_date) ?>" class="rp-input" onchange="this.form.submit()">
    </div>
    <div class="rp-filter-field" style="flex:2;">
        <label>Search</label>
        <input type="text" name="search" value="<?= htmlspecialchars($f_search) ?>" placeholder="Description or record ID…" class="rp-input">
    </div>
    <button type="submit" class="rp-btn rp-btn-blue"><i class="fa fa-filter"></i> Filter</button>
    <?php if ($f_admin||$f_module||$f_action||$f_date||$f_search): ?>
    <a href="activity_log_view.php" class="rp-btn rp-btn-gray"><i class="fa fa-xmark"></i> Clear</a>
    <?php endif; ?>
    <select name="per_page" class="rp-input" style="max-width:110px;" onchange="this.form.submit()">
        <?php foreach ([10,25,50,100] as $o): ?>
        <option value="<?= $o ?>" <?= $per_page == $o ? 'selected' : '' ?>><?= $o ?>/page</option>
        <?php endforeach; ?>
    </select>
<?php echo csrf_field(); ?>
</form>

<!-- Summary -->
<div class="rp-summary">
    <div class="rp-sum-item">
        <i class="fa fa-list-ol" style="color:var(--ds-accent);"></i>
        <span><strong><?= number_format($total) ?></strong> records</span>
    </div>
    <div class="rp-sum-item">
        <i class="fa fa-book-open" style="color:var(--ds-violet);"></i>
        <span>Page <strong><?= $page ?></strong> of <strong><?= $pages ?></strong></span>
    </div>
</div>

<!-- Table -->
<div class="rp-table-wrap">
<table class="rp-table">
    <thead>
    <tr>
        <th style="width:50px;">#</th>
        <th><i class="fa fa-user"></i> Admin</th>
        <th><i class="fa fa-cube"></i> Module</th>
        <th><i class="fa fa-bolt"></i> Action</th>
        <th><i class="fa fa-tag"></i> Record</th>
        <th><i class="fa fa-align-left"></i> Description</th>
        <th><i class="fa fa-globe"></i> IP</th>
        <th><i class="fa fa-clock"></i> Time</th>
    </tr>
    </thead>
    <tbody>
    <?php
    $row_num = $offset + 1;
    if ($result && $result->num_rows > 0):
        while ($r = $result->fetch_assoc()):
            [$bg,$col,$icon] = actionStyle($r['action']);
            $old = $r['old_data'] ? json_decode($r['old_data'], true) : null;
            $new = $r['new_data'] ? json_decode($r['new_data'], true) : null;
    ?>
    <tr>
        <td class="rp-num"><?= $row_num++ ?></td>
        <td>
            <span style="font-weight:600;color:var(--text-primary);">
                <i class="fa fa-user-shield" style="color:var(--ds-ink-3);font-size:11px;margin-right:4px;"></i>
                <?= htmlspecialchars($r['username'] ?? '—') ?>
            </span>
        </td>
        <td>
            <span style="background:color-mix(in srgb, var(--ds-accent) 10%, transparent);color:var(--ds-brand);padding:2px 8px;border-radius:10px;font-size:11px;font-weight:600;">
                <?= htmlspecialchars($r['module'] ?? '—') ?>
            </span>
        </td>
        <td>
            <span style="background:<?= $bg ?>;color:<?= $col ?>;padding:2px 9px;border-radius:20px;font-size:11px;font-weight:700;display:inline-flex;align-items:center;gap:4px;">
                <i class="fa <?= $icon ?>" style="font-size:9px;"></i>
                <?= htmlspecialchars($r['action'] ?? '—') ?>
            </span>
        </td>
        <td>
            <a href="/isp-system/user_view.php?user=<?= urlencode($r['record_id'] ?? '') ?>"
               style="color:var(--ds-accent);font-weight:600;font-size:12.5px;text-decoration:none;">
                <?= htmlspecialchars($r['record_id'] ?? '—') ?>
            </a>
        </td>
        <td style="max-width:260px;">
            <div style="font-size:12.5px;color:var(--text-primary);"><?= htmlspecialchars($r['description'] ?? '—') ?></div>
            <?php if ($old || $new): ?>
            <button type="button" class="rp-diff-btn" onclick="toggleDiff(this)">
                <i class="fa fa-code-compare"></i> Show diff
            </button>
            <div class="rp-diff" style="display:none;">
                <?php if ($old): ?>
                <div style="margin-bottom:4px;"><span style="color:var(--ds-danger);font-size:10px;font-weight:700;">BEFORE:</span>
                    <?php foreach ($old as $k=>$v): ?><span class="rp-diff-item old"><?= htmlspecialchars("$k: $v") ?></span><?php endforeach; ?>
                </div>
                <?php endif; ?>
                <?php if ($new): ?>
                <div><span style="color:var(--ds-success);font-size:10px;font-weight:700;">AFTER:</span>
                    <?php foreach ($new as $k=>$v): ?><span class="rp-diff-item new"><?= htmlspecialchars("$k: $v") ?></span><?php endforeach; ?>
                </div>
                <?php endif; ?>
            </div>
            <?php endif; ?>
        </td>
        <td><code style="font-size:11px;color:var(--ds-ink-3);"><?= htmlspecialchars($r['ip_address'] ?? '—') ?></code></td>
        <td style="font-size:12px;white-space:nowrap;"><?= date('d M Y H:i', strtotime($r['created_at'])) ?></td>
    </tr>
    <?php endwhile;
    else: ?>
    <tr><td colspan="8" class="rp-empty"><i class="fa fa-inbox"></i> No activity logs found<?= ($f_admin||$f_module||$f_action||$f_date||$f_search)?' matching your filters':''; ?>.</td></tr>
    <?php endif; ?>
    </tbody>
</table>
</div>

<?php include __DIR__ . '/pagination_helper.php'; ?>

</div></div>
<?php include '../includes/footer.php'; ?>
<script>
function toggleDiff(btn) {
    var diff = btn.nextElementSibling;
    if (diff.style.display === 'none') { diff.style.display = 'block'; btn.innerHTML = '<i class="fa fa-xmark"></i> Hide diff'; }
    else { diff.style.display = 'none'; btn.innerHTML = '<i class="fa fa-code-compare"></i> Show diff'; }
}
</script>
