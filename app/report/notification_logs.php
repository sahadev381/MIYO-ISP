<?php
/**
 * notification_logs.php — every SMS / email the system has tried to send.
 *
 * Reads `notification_log`, which includes/notify.php writes on every dispatch
 * attempt (welcome, expiry, expired, renew, ticket, test).
 *
 * Statuses: sent | failed | skipped | dry
 *   sent    — the gateway accepted it
 *   failed  — the gateway rejected it (detail holds the reason)
 *   skipped — the customer had no usable phone/email, or the event was off
 *   dry     — dry-run mode, nothing actually left the server
 */
include '../config.php';
include '../includes/auth.php';
requireView('logs');

$page_title = "Notification Logs";
$active     = "logs";

/* ── Filters ─────────────────────────────────────────────────────────── */
$f_user    = trim($_GET['user']    ?? '');
$f_event   = trim($_GET['event']   ?? '');
$f_channel = trim($_GET['channel'] ?? '');
$f_status  = trim($_GET['status']  ?? '');
$f_from    = trim($_GET['from']    ?? '');
$f_to      = trim($_GET['to']      ?? '');
$f_q       = trim($_GET['q']       ?? '');

$wheres = [];
$params = [];
$types  = '';

if ($f_user !== '')    { $wheres[] = "username LIKE ?";    $params[] = "%$f_user%";  $types .= 's'; }
if ($f_event !== '')   { $wheres[] = "event = ?";          $params[] = $f_event;     $types .= 's'; }
if ($f_channel !== '') { $wheres[] = "channel = ?";        $params[] = $f_channel;   $types .= 's'; }
if ($f_status !== '')  { $wheres[] = "status = ?";         $params[] = $f_status;    $types .= 's'; }
if ($f_from !== '')    { $wheres[] = "DATE(created_at) >= ?"; $params[] = $f_from;   $types .= 's'; }
if ($f_to !== '')      { $wheres[] = "DATE(created_at) <= ?"; $params[] = $f_to;     $types .= 's'; }
if ($f_q !== '') {
    $wheres[] = "(recipient LIKE ? OR subject LIKE ? OR body LIKE ? OR detail LIKE ?)";
    $like = "%$f_q%";
    array_push($params, $like, $like, $like, $like);
    $types .= 'ssss';
}

$where = $wheres ? implode(' AND ', $wheres) : '1=1';

/** Run a prepared SELECT and return the result set (or false). */
function nl_query(mysqli $conn, string $sql, string $types, array $params)
{
    $stmt = $conn->prepare($sql);
    if ($stmt === false) {
        return false;
    }
    if ($types !== '') {
        $stmt->bind_param($types, ...$params);
    }
    if ($stmt->execute() === false) {
        return false;
    }
    return $stmt->get_result();
}

/* ── Table exists? (defensive: never 500 a log page) ─────────────────── */
$has_table = (bool)$conn->query("SHOW TABLES LIKE 'notification_log'")->num_rows;

/* ── CSV export ──────────────────────────────────────────────────────── */
if (isset($_GET['export']) && $has_table) {
    $rows = nl_query($conn,
        "SELECT id, created_at, username, recipient, event, channel, status, subject, detail, period_key
           FROM notification_log WHERE $where ORDER BY id DESC LIMIT 20000",
        $types, $params);

    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="notification_logs_' . date('Ymd_His') . '.csv"');
    $out = fopen('php://output', 'w');
    fputcsv($out, ['ID', 'Time', 'Username', 'Recipient', 'Event', 'Channel', 'Status', 'Subject', 'Detail', 'Period']);
    if ($rows) {
        while ($r = $rows->fetch_assoc()) {
            fputcsv($out, [
                $r['id'], $r['created_at'], $r['username'], $r['recipient'],
                $r['event'], $r['channel'], $r['status'],
                $r['subject'], $r['detail'], $r['period_key'],
            ]);
        }
    }
    fclose($out);
    exit;
}

/* ── Pagination ──────────────────────────────────────────────────────── */
$per_page = max(10, min(200, (int)($_GET['per_page'] ?? 50)));
$page     = max(1, (int)($_GET['page'] ?? 1));

$total = 0;
$result = false;
$stats  = ['sent' => 0, 'failed' => 0, 'skipped' => 0, 'dry' => 0];

if ($has_table) {
    $cr = nl_query($conn, "SELECT COUNT(*) c FROM notification_log WHERE $where", $types, $params);
    if ($cr) {
        $total = (int)$cr->fetch_assoc()['c'];
    }

    $sr = nl_query($conn, "SELECT status, COUNT(*) c FROM notification_log WHERE $where GROUP BY status", $types, $params);
    if ($sr) {
        while ($x = $sr->fetch_assoc()) {
            $stats[$x['status']] = (int)$x['c'];
        }
    }

    $pages = max(1, (int)ceil($total / $per_page));
    $page  = min($page, $pages);
    $offset = ($page - 1) * $per_page;

    $result = nl_query($conn,
        "SELECT * FROM notification_log WHERE $where ORDER BY id DESC LIMIT $per_page OFFSET $offset",
        $types, $params);
} else {
    $pages = 1;
    $offset = 0;
}

/* ── Display helpers ─────────────────────────────────────────────────── */
$EVENT_META = [
    'welcome' => ['Welcome',        'fa-hand-wave',        '#2563eb', '#dbeafe'],
    'expiry'  => ['Expiry reminder', 'fa-hourglass-half',  '#b45309', '#fef3c7'],
    'expired' => ['Expired',        'fa-circle-xmark',     '#dc2626', '#fee2e2'],
    'renew'   => ['Renewal',        'fa-arrows-rotate',    '#16a34a', '#dcfce7'],
    'ticket'  => ['Ticket',         'fa-ticket',           '#7c3aed', '#ede9fe'],
    'test'    => ['Test',           'fa-flask',            '#64748b', '#f1f5f9'],
];

$STATUS_META = [
    'sent'    => ['Sent',    'fa-check-circle', '#16a34a', '#dcfce7'],
    'failed'  => ['Failed',  'fa-circle-xmark', '#dc2626', '#fee2e2'],
    'skipped' => ['Skipped', 'fa-forward',      '#92400e', '#fef3c7'],
    'dry'     => ['Dry run', 'fa-flask',        '#1d4ed8', '#dbeafe'],
];

$any_filter = $f_user !== '' || $f_event !== '' || $f_channel !== '' || $f_status !== ''
           || $f_from !== '' || $f_to !== '' || $f_q !== '';

include '../includes/header.php';
include '../includes/sidebar.php';
include '../includes/topbar.php';
?>
<?php include __DIR__ . '/report_styles.php'; ?>
<style>
.nl-strip { display:flex; gap:10px; flex-wrap:wrap; margin-bottom:14px; }
.nl-stat { flex:1; min-width:130px; background:var(--ds-surface); border:1px solid var(--ds-line);
           border-radius:11px; padding:12px 15px; box-shadow:var(--ds-shadow-sm); display:flex; align-items:center; gap:11px; }
.nl-stat-ico { width:34px; height:34px; border-radius:9px; display:flex; align-items:center; justify-content:center; font-size:14px; flex-shrink:0; }
.nl-stat-val { font-size:19px; font-weight:800; color:var(--ds-ink); line-height:1.1; }
.nl-stat-lbl { font-size:10.5px; font-weight:700; text-transform:uppercase; letter-spacing:.5px; color:var(--ds-ink-3); margin-top:2px; }
.nl-pill { display:inline-flex; align-items:center; gap:5px; padding:3px 10px; border-radius:20px;
           font-size:11px; font-weight:700; white-space:nowrap; }
.nl-recip { font-family:monospace; font-size:11.5px; color:var(--ds-ink-2); }
.nl-subj { font-size:12px; color:var(--ds-ink); max-width:260px; overflow:hidden; text-overflow:ellipsis; white-space:nowrap; }
.nl-det { font-size:11px; color:var(--ds-ink-3); max-width:260px; overflow:hidden; text-overflow:ellipsis; white-space:nowrap; }
.nl-body { margin:0; padding:9px 11px; background:var(--ds-table-stripe); border:1px solid var(--ds-line);
           border-radius:7px; font-size:11.5px; line-height:1.55; white-space:pre-wrap; word-break:break-word;
           color:var(--ds-ink-2); max-width:520px; }
details.nl-details > summary { cursor:pointer; font-size:11px; color:var(--ds-brand); font-weight:600; list-style:none; }
details.nl-details > summary::-webkit-details-marker { display:none; }
details.nl-details > summary:before { content:"\f078"; font-family:"Font Awesome 6 Free"; font-weight:900; font-size:9px; margin-right:5px; display:inline-block; transition:transform .15s; }
details.nl-details[open] > summary:before { transform:rotate(180deg); }
</style>

<div class="main" role="main"><div class="rp-wrap">

<div class="rp-header">
    <div>
        <h2 class="rp-title"><i class="fa fa-paper-plane" style="color:var(--ds-violet);"></i> Notification Logs</h2>
        <p class="rp-subtitle">
            Every SMS &amp; email dispatch attempt — <?= number_format($total) ?> record<?= $total === 1 ? '' : 's' ?>
            <?= $any_filter ? ' (filtered)' : '' ?>
        </p>
    </div>
    <div class="rp-header-actions">
        <button onclick="location.reload()" class="rp-btn rp-btn-blue"><i class="fa fa-rotate-right"></i> Refresh</button>
        <?php if ($has_table): ?>
        <a href="?<?= htmlspecialchars(http_build_query(array_merge($_GET, ['export' => 1]))) ?>"
           class="rp-btn rp-btn-green"><i class="fa fa-download"></i> Export CSV</a>
        <?php endif; ?>
    </div>
</div>

<?php if (!$has_table): ?>
    <div style="padding:18px 20px;border-radius:11px;background:color-mix(in srgb, var(--ds-danger) 8%, transparent);border:1px solid color-mix(in srgb, var(--ds-danger) 25%, transparent);
                color:var(--ds-danger);font-size:13px;display:flex;align-items:center;gap:9px;">
        <i class="fa fa-triangle-exclamation"></i>
        <span>The <code>notification_log</code> table does not exist yet, so nothing has been recorded.
              It is created the first time a notification is dispatched.</span>
    </div>
<?php else: ?>

<!-- Status strip -->
<div class="nl-strip">
    <div class="nl-stat">
        <div class="nl-stat-ico" style="background:var(--ds-violet-soft);color:var(--ds-violet);"><i class="fa fa-paper-plane"></i></div>
        <div><div class="nl-stat-val"><?= number_format($total) ?></div><div class="nl-stat-lbl">Total</div></div>
    </div>
    <div class="nl-stat">
        <div class="nl-stat-ico" style="background:var(--ds-success-soft);color:var(--ds-success);"><i class="fa fa-check-circle"></i></div>
        <div><div class="nl-stat-val"><?= number_format($stats['sent']) ?></div><div class="nl-stat-lbl">Sent</div></div>
    </div>
    <div class="nl-stat">
        <div class="nl-stat-ico" style="background:var(--ds-danger-soft);color:var(--ds-danger);"><i class="fa fa-circle-xmark"></i></div>
        <div><div class="nl-stat-val"><?= number_format($stats['failed']) ?></div><div class="nl-stat-lbl">Failed</div></div>
    </div>
    <div class="nl-stat">
        <div class="nl-stat-ico" style="background:var(--ds-warning-soft);color:var(--ds-warning);"><i class="fa fa-forward"></i></div>
        <div><div class="nl-stat-val"><?= number_format($stats['skipped']) ?></div><div class="nl-stat-lbl">Skipped</div></div>
    </div>
    <div class="nl-stat">
        <div class="nl-stat-ico" style="background:var(--ds-brand-soft);color:var(--ds-brand-active);"><i class="fa fa-flask"></i></div>
        <div><div class="nl-stat-val"><?= number_format($stats['dry']) ?></div><div class="nl-stat-lbl">Dry run</div></div>
    </div>
</div>

<!-- Filters -->
<form method="get" class="rp-filters">
    <div class="rp-filter-field" style="flex:1.4;">
        <label>Username</label>
        <input type="text" name="user" value="<?= htmlspecialchars($f_user) ?>" placeholder="Filter by username…" class="rp-input">
    </div>
    <div class="rp-filter-field" style="flex:1.6;">
        <label>Search</label>
        <input type="text" name="q" value="<?= htmlspecialchars($f_q) ?>" placeholder="recipient, subject, body, detail…" class="rp-input">
    </div>
    <div class="rp-filter-field">
        <label>Event</label>
        <select name="event" class="rp-input" onchange="this.form.submit()">
            <option value="">All events</option>
            <?php foreach ($EVENT_META as $k => $m): ?>
                <option value="<?= $k ?>" <?= $f_event === $k ? 'selected' : '' ?>><?= $m[0] ?></option>
            <?php endforeach; ?>
        </select>
    </div>
    <div class="rp-filter-field" style="max-width:130px;">
        <label>Channel</label>
        <select name="channel" class="rp-input" onchange="this.form.submit()">
            <option value="">All</option>
            <option value="email" <?= $f_channel === 'email' ? 'selected' : '' ?>>Email</option>
            <option value="sms"   <?= $f_channel === 'sms'   ? 'selected' : '' ?>>SMS</option>
        </select>
    </div>
    <div class="rp-filter-field" style="max-width:140px;">
        <label>Status</label>
        <select name="status" class="rp-input" onchange="this.form.submit()">
            <option value="">All</option>
            <option value="sent"    <?= $f_status === 'sent'    ? 'selected' : '' ?>>Sent</option>
            <option value="failed"  <?= $f_status === 'failed'  ? 'selected' : '' ?>>Failed</option>
            <option value="skipped" <?= $f_status === 'skipped' ? 'selected' : '' ?>>Skipped</option>
            <option value="dry"     <?= $f_status === 'dry'     ? 'selected' : '' ?>>Dry run</option>
        </select>
    </div>
    <div class="rp-filter-field" style="max-width:155px;">
        <label>From</label>
        <input type="date" name="from" value="<?= htmlspecialchars($f_from) ?>" class="rp-input" onchange="this.form.submit()">
    </div>
    <div class="rp-filter-field" style="max-width:155px;">
        <label>To</label>
        <input type="date" name="to" value="<?= htmlspecialchars($f_to) ?>" class="rp-input" onchange="this.form.submit()">
    </div>
    <select name="per_page" class="rp-input" style="max-width:110px;" onchange="this.form.submit()">
        <?php foreach ([25, 50, 100, 200] as $o): ?>
            <option value="<?= $o ?>" <?= $per_page === $o ? 'selected' : '' ?>><?= $o ?>/page</option>
        <?php endforeach; ?>
    </select>
    <button type="submit" class="rp-btn rp-btn-blue"><i class="fa fa-filter"></i> Filter</button>
    <?php if ($any_filter): ?>
        <a href="notification_logs.php" class="rp-btn rp-btn-gray"><i class="fa fa-xmark"></i> Clear</a>
    <?php endif; ?>
</form>

<!-- Table -->
<div class="rp-table-wrap">
<table class="rp-table">
<thead><tr>
    <th style="width:50px;">#</th>
    <th><i class="fa fa-clock"></i> Time</th>
    <th><i class="fa fa-user"></i> Username</th>
    <th><i class="fa fa-at"></i> Recipient</th>
    <th><i class="fa fa-bolt"></i> Event</th>
    <th><i class="fa fa-tower-broadcast"></i> Channel</th>
    <th><i class="fa fa-circle-dot"></i> Status</th>
    <th><i class="fa fa-envelope-open-text"></i> Message / Detail</th>
</tr></thead>
<tbody>
<?php
$rn = $offset + 1;
if ($result && $result->num_rows > 0):
    while ($r = $result->fetch_assoc()):
        $ev  = $EVENT_META[$r['event']]  ?? [$r['event'] ?: '—', 'fa-circle', '#64748b', '#f1f5f9'];
        $st  = $STATUS_META[$r['status']] ?? [$r['status'] ?: '—', 'fa-circle', '#64748b', '#f1f5f9'];
        $is_email = $r['channel'] === 'email';
        $ch_label = $is_email ? 'Email' : 'SMS';
        $ch_icon  = $is_email ? 'fa-envelope' : 'fa-comment-sms';
        $has_body = trim((string)$r['body']) !== '';
?>
<tr>
    <td class="rp-num"><?= $rn++ ?></td>
    <td style="font-size:12px;white-space:nowrap;">
        <?= $r['created_at'] ? date('d M Y H:i:s', strtotime($r['created_at'])) : '—' ?>
    </td>
    <td>
        <?php if (!empty($r['username'])): ?>
            <a href="/isp-system/user_view.php?user=<?= urlencode($r['username']) ?>"
               style="color:var(--ds-brand);font-weight:600;text-decoration:none;font-size:12.5px;">
                <?= htmlspecialchars($r['username']) ?>
            </a>
        <?php else: ?>
            <span style="color:var(--text-muted);">—</span>
        <?php endif; ?>
    </td>
    <td><span class="nl-recip"><?= htmlspecialchars($r['recipient'] ?: '—') ?></span></td>
    <td>
        <span class="nl-pill" style="background:<?= $ev[3] ?>;color:<?= $ev[2] ?>;">
            <i class="fa <?= $ev[1] ?>" style="font-size:10px;"></i> <?= htmlspecialchars($ev[0]) ?>
        </span>
    </td>
    <td>
        <span class="nl-pill" style="background:var(--bg-table-row-alt);color:var(--text-secondary);">
            <i class="fa <?= $ch_icon ?>" style="font-size:10px;"></i> <?= $ch_label ?>
        </span>
    </td>
    <td>
        <span class="nl-pill" style="background:<?= $st[3] ?>;color:<?= $st[2] ?>;">
            <i class="fa <?= $st[1] ?>" style="font-size:10px;"></i> <?= htmlspecialchars($st[0]) ?>
        </span>
    </td>
    <td>
        <?php if (!empty($r['subject'])): ?>
            <div class="nl-subj" title="<?= htmlspecialchars($r['subject']) ?>"><?= htmlspecialchars($r['subject']) ?></div>
        <?php endif; ?>
        <?php if (!empty($r['detail'])): ?>
            <div class="nl-det" title="<?= htmlspecialchars($r['detail']) ?>"><?= htmlspecialchars($r['detail']) ?></div>
        <?php endif; ?>
        <?php if ($has_body): ?>
            <details class="nl-details">
                <summary>View body</summary>
                <div class="nl-body" style="margin-top:6px;"><?= htmlspecialchars($r['body']) ?></div>
            </details>
        <?php elseif (empty($r['subject']) && empty($r['detail'])): ?>
            <span style="color:var(--text-muted);font-size:11.5px;">—</span>
        <?php endif; ?>
        <?php if (!empty($r['period_key'])): ?>
            <div style="font-size:10.5px;color:var(--text-muted);margin-top:3px;">
                <i class="fa fa-key" style="font-size:9px;"></i> <?= htmlspecialchars($r['period_key']) ?>
            </div>
        <?php endif; ?>
    </td>
</tr>
<?php
    endwhile;
else:
?>
<tr>
    <td colspan="8" class="rp-empty">
        <i class="fa fa-paper-plane"></i>
        <?= $any_filter ? 'No notifications match these filters.' : 'No notifications have been sent yet.' ?>
    </td>
</tr>
<?php endif; ?>
</tbody>
</table>
</div>

<?php include __DIR__ . '/pagination_helper.php'; ?>

<?php endif; ?>
</div></div>
<?php include '../includes/footer.php'; ?>
