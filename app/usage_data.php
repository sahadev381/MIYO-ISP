<?php
require_once 'config.php';
require_once 'includes/auth.php';
requireView('customers');

$username = $conn->real_escape_string($_GET['user'] ?? '');
if (!$username) die("No user specified.");

/* ── helper: bytes → human ── */
function fmtBytes($b) {
    $b = (float)$b;
    if ($b <= 0)          return '0 B';
    if ($b >= 1073741824) return number_format($b / 1073741824, 2) . ' GB';
    if ($b >= 1048576)    return number_format($b / 1048576,    2) . ' MB';
    if ($b >= 1024)       return number_format($b / 1024,       2) . ' KB';
    return $b . ' B';
}

/* ── helper: seconds → Hh Mm Ss ── */
function fmtDuration($s) {
    $s = max(0, (int)$s);
    $h = floor($s / 3600);
    $m = floor(($s % 3600) / 60);
    $sec = $s % 60;
    if ($h > 0)  return sprintf('%dh %02dm %02ds', $h, $m, $sec);
    if ($m > 0)  return sprintf('%dm %02ds', $m, $sec);
    return $sec . 's';
}

/* ── Filters ── */
$filter_month = $_GET['month'] ?? '';   // YYYY-MM
$filter_status = $_GET['status'] ?? ''; // online | offline | ''

$where = "WHERE username = '$username'";
if ($filter_month) {
    $safe_month = $conn->real_escape_string($filter_month);
    $where .= " AND DATE_FORMAT(acctstarttime, '%Y-%m') = '$safe_month'";
}
if ($filter_status === 'online') {
    $where .= " AND acctstoptime IS NULL";
} elseif ($filter_status === 'offline') {
    $where .= " AND acctstoptime IS NOT NULL";
}

/* ── Pagination setup ── */
$u_per_page = 20;
$u_page     = max(1, (int)($_GET['upage'] ?? 1));

/* Total count */
$cnt_res  = $conn->query("SELECT COUNT(*) c FROM radacct $where");
$u_total  = $cnt_res ? (int)$cnt_res->fetch_assoc()['c'] : 0;
$u_pages  = max(1, (int)ceil($u_total / $u_per_page));
$u_page   = min($u_page, $u_pages);
$u_offset = ($u_page - 1) * $u_per_page;

/* Grand totals across ALL sessions (shown in summary cards) */
$tot_res  = $conn->query("
    SELECT
        COALESCE(SUM(acctoutputoctets), 0) AS tdl,
        COALESCE(SUM(acctinputoctets),  0) AS tul,
        COALESCE(SUM(IF(acctstoptime IS NULL,
            TIMESTAMPDIFF(SECOND, acctstarttime, NOW()),
            TIMESTAMPDIFF(SECOND, acctstarttime, acctstoptime)
        )), 0) AS tdr
    FROM radacct $where
");
$tot      = $tot_res ? $tot_res->fetch_assoc() : [];
$total_dl  = (float)($tot['tdl'] ?? 0);
$total_ul  = (float)($tot['tul'] ?? 0);
$total_dur = (int)($tot['tdr'] ?? 0);

/* ── Per-session rows (paginated) ── */
$sql = "
    SELECT
        radacctid,
        acctstarttime,
        acctstoptime,
        acctinputoctets     AS upload_bytes,
        acctoutputoctets    AS download_bytes,
        acctinputoctets + acctoutputoctets AS total_bytes,
        IF(acctstoptime IS NULL,
            TIMESTAMPDIFF(SECOND, acctstarttime, NOW()),
            TIMESTAMPDIFF(SECOND, acctstarttime, acctstoptime)
        ) AS duration_sec,
        framedipaddress     AS ip_address,
        callingstationid    AS mac_address,
        nasipaddress        AS nas_ip,
        acctterminatecause  AS terminate_cause,
        acctstoptime IS NULL AS is_live
    FROM radacct
    $where
    ORDER BY acctstarttime DESC
    LIMIT $u_per_page OFFSET $u_offset
";

$res  = $conn->query($sql);
$rows = [];
if ($res) {
    while ($r = $res->fetch_assoc()) {
        $rows[] = $r;
    }
}

/* ── Month list for filter ── */
$month_res = $conn->query("
    SELECT DISTINCT DATE_FORMAT(acctstarttime,'%Y-%m') AS ym,
                    DATE_FORMAT(acctstarttime,'%M %Y')  AS label
    FROM radacct WHERE username='$username'
    ORDER BY ym DESC LIMIT 36
");
$months = [];
if ($month_res) while ($mr = $month_res->fetch_assoc()) $months[] = $mr;

/* terminate cause colour */
function causeBadge($cause, $live) {
    if ($live) return '<span style="background:#dcfce7;color:#16a34a;padding:2px 8px;border-radius:20px;font-size:10px;font-weight:700;display:inline-flex;align-items:center;gap:4px;"><i class="fa fa-circle" style="font-size:7px;"></i> Live</span>';
    $cause = strtolower(trim($cause));
    $map = [
        'user-request'         => ['#dbeafe','#1d4ed8','User Request'],
        'lost-carrier'         => ['#fee2e2','#dc2626','Lost Carrier'],
        'lost-service'         => ['#fee2e2','#dc2626','Lost Service'],
        'idle-timeout'         => ['#fef9c3','#92400e','Idle Timeout'],
        'session-timeout'      => ['#fef9c3','#92400e','Session Timeout'],
        'admin-reset'          => ['#ede9fe','#6d28d9','Admin Reset'],
        'nas-reboot'           => ['#ffedd5','#c2410c','NAS Reboot'],
        'port-error'           => ['#fee2e2','#dc2626','Port Error'],
        'service-unavailable'  => ['#fee2e2','#dc2626','Unavailable'],
        'supplicant-restart'   => ['#f0fdf4','#15803d','Supplicant'],
    ];
    foreach ($map as $key => $v) {
        if (str_contains($cause, $key)) {
            return "<span style='background:{$v[0]};color:{$v[1]};padding:2px 8px;border-radius:20px;font-size:10px;font-weight:700;'>{$v[2]}</span>";
        }
    }
    $label = $cause ? ucfirst($cause) : 'Unknown';
    return "<span style='background:#f1f5f9;color:#64748b;padding:2px 8px;border-radius:20px;font-size:10px;font-weight:700;'>$label</span>";
}
?>

<style>
.usage-wrap { font-family: var(--font-sans, 'Inter', sans-serif); }

/* Summary bar */
.usage-summary {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(160px, 1fr));
    gap: 12px;
    margin-bottom: 18px;
}

.usage-stat {
    background: var(--bg-card, #fff);
    border: 1px solid var(--border-color, #e2e8f0);
    border-radius: 12px;
    padding: 14px 16px;
    display: flex;
    align-items: center;
    gap: 12px;
}

.usage-stat-icon {
    width: 40px; height: 40px;
    border-radius: 10px;
    display: flex; align-items: center; justify-content: center;
    font-size: 17px;
    flex-shrink: 0;
}

.usage-stat-body { min-width: 0; }

.usage-stat-label {
    font-size: 11px;
    font-weight: 600;
    text-transform: uppercase;
    letter-spacing: 0.5px;
    color: var(--text-muted, #94a3b8);
    margin-bottom: 3px;
}

.usage-stat-value {
    font-size: 17px;
    font-weight: 700;
    color: var(--text-primary, #1e293b);
    white-space: nowrap;
}

/* Filter bar */
.usage-filters {
    display: flex;
    align-items: center;
    gap: 10px;
    margin-bottom: 14px;
    flex-wrap: wrap;
}

.usage-filters select,
.usage-filters input {
    padding: 6px 10px;
    border-radius: 8px;
    border: 1.5px solid var(--border-color, #e2e8f0);
    background: var(--bg-input, #f8fafc);
    color: var(--text-primary, #1e293b);
    font-size: 12.5px;
    font-family: inherit;
    outline: none;
}

.usage-filters select:focus,
.usage-filters input:focus {
    border-color: #3b82f6;
    box-shadow: 0 0 0 3px rgba(59,130,246,0.13);
}

.usage-filters label {
    font-size: 12px;
    font-weight: 600;
    color: var(--text-muted, #64748b);
}

/* Table */
.usage-table-wrap {
    overflow-x: auto;
    border-radius: 12px;
    border: 1px solid var(--border-color, #e2e8f0);
    box-shadow: var(--shadow-sm, 0 1px 4px rgba(0,0,0,0.08));
}

.usage-table {
    width: 100%;
    border-collapse: collapse;
    font-size: 12.5px;
    min-width: 900px;
}

.usage-table thead tr {
    background: #2563eb;
    color: #fff;
}

.usage-table thead th {
    padding: 10px 12px;
    font-size: 11px;
    font-weight: 700;
    text-transform: uppercase;
    letter-spacing: 0.5px;
    white-space: nowrap;
    border: none;
    text-align: left;
}

.usage-table thead th:first-child { border-radius: 12px 0 0 0; }
.usage-table thead th:last-child  { border-radius: 0 12px 0 0; }

.usage-table tbody tr {
    border-bottom: 1px solid var(--border-table, #f1f5f9);
    transition: background 0.12s;
}

.usage-table tbody tr:last-child { border-bottom: none; }

.usage-table tbody tr:hover { background: var(--bg-table-row-hover, #f0f7ff); }

.usage-table tbody tr.row-live {
    background: rgba(16,185,129,0.05);
}

.usage-table tbody tr.row-live:hover { background: rgba(16,185,129,0.1); }

.usage-table td {
    padding: 9px 12px;
    color: var(--text-table, #1e293b);
    vertical-align: middle;
    background: transparent;
    border: none;
    white-space: nowrap;
}

.usage-table td.text-mono {
    font-family: 'JetBrains Mono', 'Fira Code', monospace;
    font-size: 11.5px;
}

/* Data bars */
.data-bar-wrap { display: flex; align-items: center; gap: 6px; }
.data-bar {
    flex: 1; height: 5px;
    background: var(--border-color, #e2e8f0);
    border-radius: 10px; overflow: hidden;
    min-width: 50px; max-width: 80px;
}
.data-bar-fill { height: 100%; border-radius: 10px; }

/* Row number */
.row-num {
    font-size: 10px;
    font-weight: 700;
    color: #94a3b8;
    background: var(--bg-table-row-alt, #f8fafc);
    border-radius: 4px;
    padding: 1px 5px;
    font-family: monospace;
}

/* Empty state */
.usage-empty {
    text-align: center;
    padding: 50px 20px;
    color: var(--text-muted, #94a3b8);
}

.usage-empty i {
    font-size: 42px;
    margin-bottom: 12px;
    display: block;
    color: #cbd5e1;
}
</style>

<div class="usage-wrap">

<?php if (empty($rows)): ?>
<div class="usage-empty">
    <i class="fa fa-clock-rotate-left"></i>
    <p style="font-size:15px;font-weight:600;margin:0 0 6px;">No session data found</p>
    <p style="font-size:13px;margin:0;">
        <?= $filter_month || $filter_status ? 'Try removing the filter.' : 'This user has no recorded sessions yet.' ?>
    </p>
</div>
<?php else: ?>

<!-- ── Summary cards ── -->
<div class="usage-summary">
    <div class="usage-stat">
        <div class="usage-stat-icon" style="background:#dbeafe;color:#2563eb;">
            <i class="fa fa-list-ol"></i>
        </div>
        <div class="usage-stat-body">
            <div class="usage-stat-label">Total Sessions</div>
            <div class="usage-stat-value"><?= count($rows) ?></div>
        </div>
    </div>
    <div class="usage-stat">
        <div class="usage-stat-icon" style="background:#dcfce7;color:#16a34a;">
            <i class="fa fa-arrow-down"></i>
        </div>
        <div class="usage-stat-body">
            <div class="usage-stat-label">Total Download</div>
            <div class="usage-stat-value"><?= fmtBytes($total_dl) ?></div>
        </div>
    </div>
    <div class="usage-stat">
        <div class="usage-stat-icon" style="background:#ede9fe;color:#7c3aed;">
            <i class="fa fa-arrow-up"></i>
        </div>
        <div class="usage-stat-body">
            <div class="usage-stat-label">Total Upload</div>
            <div class="usage-stat-value"><?= fmtBytes($total_ul) ?></div>
        </div>
    </div>
    <div class="usage-stat">
        <div class="usage-stat-icon" style="background:#fef9c3;color:#92400e;">
            <i class="fa fa-database"></i>
        </div>
        <div class="usage-stat-body">
            <div class="usage-stat-label">Total Data</div>
            <div class="usage-stat-value"><?= fmtBytes($total_dl + $total_ul) ?></div>
        </div>
    </div>
    <div class="usage-stat">
        <div class="usage-stat-icon" style="background:#ffedd5;color:#c2410c;">
            <i class="fa fa-clock"></i>
        </div>
        <div class="usage-stat-body">
            <div class="usage-stat-label">Total Online Time</div>
            <div class="usage-stat-value"><?= fmtDuration($total_dur) ?></div>
        </div>
    </div>
</div>

<!-- ── Filters ── -->
<form method="get" class="usage-filters">
    <input type="hidden" name="user" value="<?= htmlspecialchars($_GET['user'] ?? '') ?>">
    <input type="hidden" name="tab"  value="usage">

    <label for="uf_month">Month:</label>
    <select name="month" id="uf_month" onchange="this.form.submit()">
        <option value="">All Time</option>
        <?php foreach ($months as $mo): ?>
        <option value="<?= $mo['ym'] ?>" <?= $filter_month === $mo['ym'] ? 'selected' : '' ?>>
            <?= htmlspecialchars($mo['label']) ?>
        </option>
        <?php endforeach; ?>
    </select>

    <label for="uf_status">Status:</label>
    <select name="status" id="uf_status" onchange="this.form.submit()">
        <option value=""  <?= $filter_status === '' ? 'selected' : '' ?>>All</option>
        <option value="online"  <?= $filter_status === 'online'  ? 'selected' : '' ?>>Online Only</option>
        <option value="offline" <?= $filter_status === 'offline' ? 'selected' : '' ?>>Offline Only</option>
    </select>

    <?php if ($filter_month || $filter_status): ?>
    <a href="?user=<?= urlencode($_GET['user'] ?? '') ?>&tab=usage"
       style="font-size:12px;color:#ef4444;text-decoration:none;display:flex;align-items:center;gap:4px;">
        <i class="fa fa-xmark"></i> Clear
    </a>
    <?php endif; ?>

    <span style="margin-left:auto;font-size:12px;color:var(--text-muted);">
        Showing <strong><?= count($rows) ?></strong> session<?= count($rows) !== 1 ? 's' : '' ?>
    </span>
<?php echo csrf_field(); ?>
</form>

<!-- ── Per-session table ── -->
<div class="usage-table-wrap">
<table class="usage-table">
    <thead>
    <tr>
        <th>#</th>
        <th><i class="fa fa-play" style="margin-right:4px;"></i> Login Time</th>
        <th><i class="fa fa-stop" style="margin-right:4px;"></i> Logout Time</th>
        <th><i class="fa fa-hourglass-half" style="margin-right:4px;"></i> Duration</th>
        <th><i class="fa fa-arrow-down" style="margin-right:4px;color:#86efac;"></i> Download</th>
        <th><i class="fa fa-arrow-up" style="margin-right:4px;color:#c4b5fd;"></i> Upload</th>
        <th><i class="fa fa-database" style="margin-right:4px;"></i> Total Data</th>
        <th><i class="fa fa-globe" style="margin-right:4px;"></i> IP Address</th>
        <th><i class="fa fa-ethernet" style="margin-right:4px;"></i> MAC</th>
        <th><i class="fa fa-server" style="margin-right:4px;"></i> NAS IP</th>
        <th><i class="fa fa-circle-info" style="margin-right:4px;"></i> Disconnect Reason</th>
    </tr>
    </thead>
    <tbody>
    <?php
    /* max bytes across all sessions for bar scaling */
    $max_dl = max(1, max(array_column($rows, 'download_bytes')));
    $max_ul = max(1, max(array_column($rows, 'upload_bytes')));

    foreach ($rows as $i => $r):
        $live       = (bool)$r['is_live'];
        $dl         = (float)$r['download_bytes'];
        $ul         = (float)$r['upload_bytes'];
        $dur        = (int)$r['duration_sec'];
        $dl_pct     = min(100, round($dl / $max_dl * 100));
        $ul_pct     = min(100, round($ul / $max_ul * 100));
        $login_fmt  = $r['acctstarttime']
                        ? date('d M Y H:i:s', strtotime($r['acctstarttime']))
                        : '—';
        $logout_fmt = $live ? '—' : ($r['acctstoptime']
                        ? date('d M Y H:i:s', strtotime($r['acctstoptime']))
                        : '—');
        $row_class  = $live ? 'row-live' : '';
    ?>
    <tr class="<?= $row_class ?>">

        <!-- # -->
        <td><span class="row-num"><?= count($rows) - $i ?></span></td>

        <!-- Login -->
        <td class="text-mono"><?= htmlspecialchars($login_fmt) ?></td>

        <!-- Logout -->
        <td class="text-mono">
            <?php if ($live): ?>
            <span style="color:#10b981;font-weight:600;font-size:11px;">
                <i class="fa fa-circle" style="font-size:7px;"></i> Active
            </span>
            <?php else: ?>
            <?= htmlspecialchars($logout_fmt) ?>
            <?php endif; ?>
        </td>

        <!-- Duration -->
        <td>
            <span style="font-weight:600;color:var(--text-primary);">
                <?= fmtDuration($dur) ?>
            </span>
        </td>

        <!-- Download -->
        <td>
            <div class="data-bar-wrap">
                <span style="font-weight:600;color:#2563eb;min-width:70px;"><?= fmtBytes($dl) ?></span>
                <div class="data-bar">
                    <div class="data-bar-fill" style="width:<?= $dl_pct ?>%;background:#3b82f6;"></div>
                </div>
            </div>
        </td>

        <!-- Upload -->
        <td>
            <div class="data-bar-wrap">
                <span style="font-weight:600;color:#7c3aed;min-width:70px;"><?= fmtBytes($ul) ?></span>
                <div class="data-bar">
                    <div class="data-bar-fill" style="width:<?= $ul_pct ?>%;background:#8b5cf6;"></div>
                </div>
            </div>
        </td>

        <!-- Total -->
        <td>
            <span style="font-weight:700;color:var(--text-primary);"><?= fmtBytes($dl + $ul) ?></span>
        </td>

        <!-- IP -->
        <td class="text-mono">
            <?php if ($r['ip_address']): ?>
            <a href="http://<?= htmlspecialchars($r['ip_address']) ?>" target="_blank"
               style="color:#3b82f6;text-decoration:none;" title="Open device">
                <?= htmlspecialchars($r['ip_address']) ?>
            </a>
            <?php else: ?>
            <span style="color:var(--text-muted);">—</span>
            <?php endif; ?>
        </td>

        <!-- MAC -->
        <td class="text-mono" style="font-size:11px;color:var(--text-secondary);">
            <?= htmlspecialchars($r['mac_address'] ?: '—') ?>
        </td>

        <!-- NAS IP -->
        <td class="text-mono" style="font-size:11px;color:var(--text-secondary);">
            <?= htmlspecialchars($r['nas_ip'] ?: '—') ?>
        </td>

        <!-- Disconnect reason -->
        <td><?= causeBadge($r['terminate_cause'], $live) ?></td>

    </tr>
    <?php endforeach; ?>
    </tbody>

    <!-- Totals footer -->
    <tfoot>
    <tr style="background:var(--bg-table-header,#2563eb);font-weight:700">
        <td colspan="4" style="padding:10px 12px;font-size:12px;text-align:left;">
            <i class="fa fa-sigma" style="margin-right:6px;"></i> Totals (<?= count($rows) ?> sessions)
        </td>
        <td style="padding:10px 12px;font-size:12.5px;">
            <span style="color:#bfdbfe;"><?= fmtBytes($total_dl) ?></span>
        </td>
        <td style="padding:10px 12px;font-size:12.5px;">
            <span style="color:#ddd6fe;"><?= fmtBytes($total_ul) ?></span>
        </td>
        <td style="padding:10px 12px;font-size:12.5px;">
            <span style="color:#fef9c3;"><?= fmtBytes($total_dl + $total_ul) ?></span>
        </td>
        <td colspan="4" style="padding:10px 12px;font-size:12px;text-align:right;">
            Online time: <?= fmtDuration($total_dur) ?>
        </td>
    </tr>
    </tfoot>
</table>
</div><!-- /usage-table-wrap -->

    <!-- Pagination -->
    <?php if ($u_pages > 1): ?>
    <div style="display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;
                gap:10px;padding:12px 16px;border-top:1px solid var(--border-color);">
        <div style="font-size:12px;color:var(--text-muted);">
            Showing
            <strong style="color:var(--text-primary);"><?= ($u_page-1)*$u_per_page+1 ?>–<?= min($u_page*$u_per_page,$u_total) ?></strong>
            of <strong style="color:var(--text-primary);"><?= $u_total ?></strong> sessions
            &nbsp;·&nbsp; Page <strong style="color:var(--text-primary);"><?= $u_page ?></strong> of <strong style="color:var(--text-primary);"><?= $u_pages ?></strong>
        </div>
        <div style="display:flex;gap:4px;align-items:center;flex-wrap:wrap;">
        <?php
            $burl = '?user=' . urlencode($_GET['user'] ?? '') . '&tab=usage'
                  . ($filter_month  ? '&month='  . urlencode($filter_month)  : '')
                  . ($filter_status ? '&status=' . urlencode($filter_status) : '')
                  . '&upage=';

            /* styles stored in variables — no single quotes inside double-quoted strings */
            $sq  = "display:inline-flex;align-items:center;justify-content:center;width:32px;height:32px;"
                 . "border-radius:7px;border:1.5px solid var(--border-color);"
                 . "background:var(--bg-card);color:var(--text-primary);"
                 . "text-decoration:none;font-size:11px;";
            $num = "display:inline-flex;align-items:center;justify-content:center;min-width:32px;height:32px;"
                 . "padding:0 8px;border-radius:7px;border:1.5px solid var(--border-color);"
                 . "background:var(--bg-card);color:var(--text-primary);"
                 . "text-decoration:none;font-size:12.5px;";
            $act = $num . "background:#2563eb;color:#fff;border-color:#2563eb;font-weight:700;";
            $dis = $sq  . "opacity:0.4;pointer-events:none;cursor:default;";
            $dot = "color:var(--text-muted);padding:0 2px;font-size:13px;";

            /* Prev button */
            if ($u_page > 1)
                echo '<a href="' . $burl . ($u_page-1) . '" style="' . $sq . '"><i class="fa fa-chevron-left"></i></a>';
            else
                echo '<span style="' . $dis . '"><i class="fa fa-chevron-left"></i></span>';

            /* Page number buttons */
            $ps = max(1, $u_page - 2);
            $pe = min($u_pages, $u_page + 2);

            if ($ps > 1) {
                echo '<a href="' . $burl . '1" style="' . $num . '">1</a>';
                if ($ps > 2) echo '<span style="' . $dot . '">…</span>';
            }

            for ($pi = $ps; $pi <= $pe; $pi++) {
                $style = ($pi === $u_page) ? $act : $num;
                echo '<a href="' . $burl . $pi . '" style="' . $style . '">' . $pi . '</a>';
            }

            if ($pe < $u_pages) {
                if ($pe < $u_pages - 1) echo '<span style="' . $dot . '">…</span>';
                echo '<a href="' . $burl . $u_pages . '" style="' . $num . '">' . $u_pages . '</a>';
            }

            /* Next button */
            if ($u_page < $u_pages)
                echo '<a href="' . $burl . ($u_page+1) . '" style="' . $sq . '"><i class="fa fa-chevron-right"></i></a>';
            else
                echo '<span style="' . $dis . '"><i class="fa fa-chevron-right"></i></span>';
        ?>
        </div>
    </div>
    <?php endif; ?>

</div><!-- /usage-table-wrap -->

<?php endif; ?>
</div><!-- /usage-wrap -->
