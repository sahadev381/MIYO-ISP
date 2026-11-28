<?php
include '../config.php';
include '../includes/auth.php';   /* loads all canEdit, canView, isSuperAdmin */
include '../includes/logger.php';

$page_title = "Authentication Logs";
$active     = "logs";

/* Only allow superadmins */
if (!isset($_SESSION['user_id']) || !isSuperAdmin()) {
    header("Location: /isp-system/index.php");
    exit;
}

/* Pagination */
$limit  = 50;
$page   = max(1, (int)($_GET['page'] ?? 1));
$offset = ($page - 1) * $limit;

/* Filters */
$filter_status   = $_GET['status']   ?? '';
$filter_username = trim($_GET['user'] ?? '');

$where = '1=1';
/* Filter by EVENT, not by the raw status column.
   logout.php writes event=LOGOUT with status=SUCCESS, so a naive
   status='logout' filter matched nothing — that option was dead. */
if ($filter_status) {
    if ($filter_status === 'login') {
        $where .= " AND event='LOGIN' AND status='SUCCESS'";
    } elseif ($filter_status === 'failed') {
        $where .= " AND status='FAILED'";
    } elseif ($filter_status === 'logout') {
        $where .= " AND event='LOGOUT'";
    } else {
        $where .= " AND status='" . $conn->real_escape_string($filter_status) . "'";
    }
}
if ($filter_username) $where .= " AND username LIKE '%" . $conn->real_escape_string($filter_username) . "%'";

$totalResult = $conn->query("SELECT COUNT(*) as total FROM auth_logs WHERE $where");
$totalRows   = $totalResult ? (int)$totalResult->fetch_assoc()['total'] : 0;
$totalPages  = max(1, ceil($totalRows / $limit));
$page        = min($page, $totalPages);
$offset      = ($page - 1) * $limit;

$stmt = $conn->prepare("SELECT * FROM auth_logs WHERE $where ORDER BY created_at DESC LIMIT ? OFFSET ?");
$stmt->bind_param("ii", $limit, $offset);
$stmt->execute();
$result = $stmt->get_result();

include '../includes/header.php';
include '../includes/sidebar.php';
include '../includes/topbar.php';
?>

<div class="main" role="main">

<!-- Page header -->
<div style="display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:12px;margin-bottom:18px;">
    <div>
        <h2 style="margin:0;font-size:19px;color:var(--text-primary);display:flex;align-items:center;gap:10px;">
            <i class="fa fa-shield" style="color:var(--ds-accent);"></i> Authentication Logs
        </h2>
        <p style="margin:4px 0 0;font-size:12.5px;color:var(--text-muted);">
            All login, logout and failed attempt events — <?= number_format($totalRows) ?> records
        </p>
    </div>
</div>

<!-- Filters -->
<form method="get" style="display:flex;align-items:center;gap:10px;flex-wrap:wrap;margin-bottom:16px;">
    <div style="position:relative;">
        <i class="fa fa-user" style="position:absolute;left:10px;top:50%;transform:translateY(-50%);color:var(--text-muted);font-size:12px;"></i>
        <input type="text" name="user" value="<?= htmlspecialchars($filter_username) ?>"
            placeholder="Filter by username"
            style="padding:7px 12px 7px 30px;border-radius:8px;border:1.5px solid var(--border-input);
                   background:var(--bg-input);color:var(--text-primary);font-size:12.5px;outline:none;
                   font-family:var(--font-sans);width:200px;">
    </div>
    <select name="status" onchange="this.form.submit()"
        style="padding:7px 12px;border-radius:8px;border:1.5px solid var(--border-input);
               background:var(--bg-input);color:var(--text-primary);font-size:12.5px;font-family:var(--font-sans);cursor:pointer;">
        <option value="">All Events</option>
        <option value="login"  <?= $filter_status==='login' ?'selected':'' ?>>🔑 Login</option>
        <option value="failed" <?= $filter_status==='failed'?'selected':'' ?>>❌ Failed</option>
        <option value="logout" <?= $filter_status==='logout'?'selected':'' ?>>🚪 Logout</option>
    </select>
    <button type="submit"
        style="padding:7px 14px;border-radius:8px;border:none;background:var(--ds-brand);color:var(--ds-ink-inverse);
               font-size:12.5px;font-weight:600;cursor:pointer;display:flex;align-items:center;gap:6px;">
        <i class="fa fa-filter"></i> Filter
    </button>
    <?php if ($filter_status || $filter_username): ?>
    <a href="auth_log_view.php"
        style="padding:7px 12px;border-radius:8px;border:1.5px solid var(--border-color);
               background:var(--bg-card);color:var(--ds-danger);font-size:12.5px;text-decoration:none;
               display:flex;align-items:center;gap:5px;font-weight:500;">
        <i class="fa fa-xmark"></i> Clear
    </a>
    <?php endif; ?>
    <span style="margin-left:auto;font-size:12px;color:var(--text-muted);">
        Showing <strong style="color:var(--text-primary);"><?= ($page-1)*$limit+1 ?>–<?= min($page*$limit,$totalRows) ?></strong>
        of <strong style="color:var(--text-primary);"><?= number_format($totalRows) ?></strong>
    </span>
<?php echo csrf_field(); ?>
</form>

<!-- Table -->
<div style="overflow-x:auto;border-radius:12px;border:1px solid var(--border-color);box-shadow:var(--shadow-sm);">
<table style="width:100%;border-collapse:collapse;font-size:12.5px;">
    <thead>
    <tr>
        <th style="padding:10px 13px;text-align:center;font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:0.4px;width:50px;">#</th>
        <th style="padding:10px 13px;text-align:left;font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:0.4px;">
            <i class="fa fa-user" style="margin-right:5px;"></i> Username
        </th>
        <th style="padding:10px 13px;text-align:left;font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:0.4px;">
            <i class="fa fa-tag" style="margin-right:5px;"></i> Event
        </th>
        <th style="padding:10px 13px;text-align:center;font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:0.4px;">
            <i class="fa fa-circle-dot" style="margin-right:5px;"></i> Status
        </th>
        <th style="padding:10px 13px;text-align:left;font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:0.4px;">
            <i class="fa fa-globe" style="margin-right:5px;"></i> IP Address
        </th>
        <th style="padding:10px 13px;text-align:left;font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:0.4px;">
            <i class="fa fa-desktop" style="margin-right:5px;"></i> Browser / Device
        </th>
        <th style="padding:10px 13px;text-align:left;font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:0.4px;">
            <i class="fa fa-clock" style="margin-right:5px;"></i> Timestamp
        </th>
    </tr>
    </thead>
    <tbody>
    <?php
    $row_num = ($page - 1) * $limit + 1;
    if ($result && $result->num_rows > 0):
        while ($row = $result->fetch_assoc()):
            $status = strtolower($row['status'] ?? '');
            $s_color = match($status) {
                'success' => ['#dcfce7','#16a34a','fa-circle-check'],
                'failed'  => ['#fee2e2','#dc2626','fa-circle-xmark'],
                'logout'  => ['#f1f5f9','#64748b','fa-right-from-bracket'],
                default   => ['#f1f5f9','#64748b','fa-circle'],
            };
    ?>
    <tr style="border-bottom:1px solid var(--border-table);"
        onmouseover="this.style.background='var(--bg-table-row-hover)'"
        onmouseout="this.style.background=''">
        <td style="padding:9px 13px;text-align:center;background:var(--bg-table-row);">
            <span style="font-size:10px;font-weight:700;color:var(--text-muted);font-family:monospace;"><?= $row_num++ ?></span>
        </td>
        <td style="padding:9px 13px;background:var(--bg-table-row);">
            <span style="font-weight:600;color:var(--text-primary);">
                <i class="fa fa-user-circle" style="color:var(--ds-ink-3);margin-right:5px;"></i>
                <?= htmlspecialchars($row['username'] ?? '—') ?>
            </span>
        </td>
        <td style="padding:9px 13px;background:var(--bg-table-row);">
            <?php
            $ev = strtoupper($row['event'] ?? '');
            $ev_map = [
                'LOGIN'  => ['#dcfce7', '#16a34a', 'fa-right-to-bracket'],
                'LOGOUT' => ['#f1f5f9', '#64748b', 'fa-right-from-bracket'],
            ];
            [$ev_bg, $ev_col, $ev_icon] = $ev_map[$ev] ?? ['#f1f5f9', '#64748b', 'fa-tag'];
            ?>
            <span style="display:inline-flex;align-items:center;gap:5px;padding:2px 9px;border-radius:6px;
                         font-size:10.5px;font-weight:700;letter-spacing:0.2px;
                         background:<?= $ev_bg ?>;color:<?= $ev_col ?>;">
                <i class="fa <?= $ev_icon ?>"></i> <?= htmlspecialchars($ev ?: '—') ?>
            </span>
        </td>
        <td style="padding:9px 13px;text-align:center;background:var(--bg-table-row);">
            <span style="display:inline-flex;align-items:center;gap:4px;padding:2px 9px;border-radius:20px;
                         font-size:10px;font-weight:700;text-transform:uppercase;
                         background:<?= $s_color[0] ?>;color:<?= $s_color[1] ?>;">
                <i class="fa <?= $s_color[2] ?>"></i>
                <?= ucfirst($status ?: 'N/A') ?>
            </span>
        </td>
        <td style="padding:9px 13px;background:var(--bg-table-row);">
            <code style="font-size:11.5px;color:var(--ds-accent);background:color-mix(in srgb, var(--ds-accent) 8%, transparent);
                          padding:2px 7px;border-radius:5px;">
                <?= htmlspecialchars($row['ip_address'] ?? '—') ?>
            </code>
        </td>
        <td style="padding:9px 13px;background:var(--bg-table-row);">
            <span style="font-size:11.5px;color:var(--text-secondary);max-width:200px;
                         display:inline-block;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;">
                <?= htmlspecialchars($row['device'] ?? '—') ?>
            </span>
        </td>
        <td style="padding:9px 13px;background:var(--bg-table-row);">
            <span style="font-size:12px;color:var(--text-primary);">
                <?= date('d M Y', strtotime($row['created_at'])) ?>
            </span><br>
            <span style="font-size:10px;color:var(--text-muted);font-family:monospace;">
                <?= date('H:i:s', strtotime($row['created_at'])) ?>
            </span>
        </td>
    </tr>
    <?php endwhile;
    else: ?>
    <tr>
        <td colspan="7" style="padding:40px;text-align:center;color:var(--text-muted);background:var(--bg-table-row);">
            <i class="fa fa-shield" style="font-size:36px;display:block;margin-bottom:12px;color:var(--ds-line-strong);"></i>
            No authentication logs found
            <?= ($filter_status||$filter_username) ? '— try clearing the filter.' : '' ?>
        </td>
    </tr>
    <?php endif; ?>
    </tbody>
</table>
</div>

<!-- Pagination -->
<?php if ($totalPages > 1): ?>
<div style="display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:10px;margin-top:14px;">
    <div style="font-size:12px;color:var(--text-muted);">
        Page <strong style="color:var(--text-primary);"><?= $page ?></strong> of
        <strong style="color:var(--text-primary);"><?= $totalPages ?></strong>
    </div>
    <div style="display:flex;gap:4px;align-items:center;flex-wrap:wrap;">
        <?php
        $burl = '?page=';
        if ($filter_status)   $burl .= '&status=' . urlencode($filter_status);
        if ($filter_username) $burl .= '&user='   . urlencode($filter_username);
        $burl = 'auth_log_view.php?'
              . ($filter_status   ? 'status='  . urlencode($filter_status)   . '&' : '')
              . ($filter_username ? 'user='    . urlencode($filter_username) . '&' : '')
              . 'page=';

        $sq  = "display:inline-flex;align-items:center;justify-content:center;width:32px;height:32px;"
             . "border-radius:7px;border:1.5px solid var(--border-color);"
             . "background:var(--bg-card);color:var(--text-primary);text-decoration:none;font-size:11px;";
        $num = "display:inline-flex;align-items:center;justify-content:center;min-width:32px;height:32px;"
             . "padding:0 8px;border-radius:7px;border:1.5px solid var(--border-color);"
             . "background:var(--bg-card);color:var(--text-primary);text-decoration:none;font-size:12.5px;";
        $act = $num . "background:#2563eb;color:#fff;border-color:#2563eb;font-weight:700;";
        $dis = $sq  . "opacity:0.4;pointer-events:none;";
        $dot = "color:var(--text-muted);padding:0 2px;font-size:13px;";

        echo $page > 1
            ? '<a href="' . $burl . ($page-1) . '" style="' . $sq . '"><i class="fa fa-chevron-left"></i></a>'
            : '<span style="' . $dis . '"><i class="fa fa-chevron-left"></i></span>';

        $ps = max(1, $page-2); $pe = min($totalPages, $page+2);
        if ($ps > 1) { echo '<a href="' . $burl . '1" style="' . $num . '">1</a>'; if ($ps > 2) echo '<span style="' . $dot . '">…</span>'; }
        for ($i = $ps; $i <= $pe; $i++) {
            $s = ($i === $page) ? $act : $num;
            echo '<a href="' . $burl . $i . '" style="' . $s . '">' . $i . '</a>';
        }
        if ($pe < $totalPages) { if ($pe < $totalPages-1) echo '<span style="' . $dot . '">…</span>'; echo '<a href="' . $burl . $totalPages . '" style="' . $num . '">' . $totalPages . '</a>'; }

        echo $page < $totalPages
            ? '<a href="' . $burl . ($page+1) . '" style="' . $sq . '"><i class="fa fa-chevron-right"></i></a>'
            : '<span style="' . $dis . '"><i class="fa fa-chevron-right"></i></span>';
        ?>
    </div>
</div>
<?php endif; ?>

</div><!-- /main -->
<?php include '../includes/footer.php'; ?>
