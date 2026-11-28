<?php
include '../config.php';
include '../includes/auth.php';
require_once __DIR__ . '/../includes/security.php';

if (!isset($_SESSION['user_id'])) { header("Location: /isp-system/index.php"); exit; }
requireView('logs');

$page_title = "Login History";
$active     = "logs";

$sec = new Security($conn);

$f_user   = trim($_GET['user']   ?? '');
$f_status = trim($_GET['status'] ?? '');
$f_date   = trim($_GET['date']   ?? '');
$limit    = max(10, min(500, (int)($_GET['limit'] ?? 50)));

/* Build a filtered query — getLoginHistory() only filters by username, so
   for status/date we query login_attempts directly but keep the Security
   class as the single owner of that table's semantics. */
$wheres = ['1=1'];
if ($f_user)   $wheres[] = "username LIKE '%" . $conn->real_escape_string($f_user) . "%'";
if ($f_status) $wheres[] = "status = '" . $conn->real_escape_string($f_status) . "'";
if ($f_date)   $wheres[] = "DATE(attempt_time) = '" . $conn->real_escape_string($f_date) . "'";
$sql = "SELECT * FROM login_attempts WHERE " . implode(' AND ', $wheres)
     . " ORDER BY attempt_time DESC LIMIT " . (int)$limit;
$res = $conn->query($sql);
$rows = $res ? $res->fetch_all(MYSQLI_ASSOC) : [];

/* Aggregate counts for the header chips */
$tot = $conn->query("SELECT status, COUNT(*) c FROM login_attempts GROUP BY status")->fetch_all(MYSQLI_ASSOC);
$counts = array_column($tot, 'c', 'status');
?>
<?php include '../includes/header.php'; ?>
<style>
.lh-wrap{padding:20px;}
.lh-chips{display:flex;gap:10px;flex-wrap:wrap;margin-bottom:16px;}
.lh-chip{padding:8px 14px;border-radius:8px;background:var(--bg-card);border:1px solid var(--border);font-size:12.5px;}
.lh-chip b{font-size:16px;display:block;margin-bottom:2px;}
.lh-chip.ok b{color:var(--ds-success);}
.lh-chip.fail b{color:var(--ds-danger);}
.lh-chip.block b{color:var(--ds-warning);}
.lh-filters{display:flex;gap:10px;flex-wrap:wrap;margin-bottom:16px;align-items:end;}
.lh-filters label{font-size:11px;color:var(--ds-ink-3);display:block;margin-bottom:4px;}
.lh-filters input,.lh-filters select{padding:7px 10px;border:1px solid var(--border);border-radius:6px;background:var(--bg-card);color:var(--text-primary);font-size:13px;}
.lh-table{width:100%;border-collapse:collapse;background:var(--bg-card);border-radius:10px;overflow:hidden;}
.lh-table th,.lh-table td{padding:9px 12px;font-size:13px;border-bottom:1px solid var(--border);}
.lh-table th{background:var(--bg-hover);font-weight:600;text-align:left;}
.lh-table tr:last-child td{border-bottom:0;}
.lh-badge{display:inline-block;padding:2px 8px;border-radius:12px;font-size:11px;font-weight:600;}
.lh-badge.success{background:var(--ds-success-soft);color:var(--ds-success);}
.lh-badge.failed{background:var(--ds-danger-soft);color:var(--ds-danger);}
.lh-badge.blocked{background:var(--ds-warning-soft);color:var(--ds-warning);}
</style>
<div class="lh-wrap">
    <div class="cp-page-header" style="margin-bottom:16px;">
        <h2><i class="fa fa-shield-halved" style="color:var(--ds-brand);margin-right:8px;"></i>Login History</h2>
        <p>Every admin login attempt — successes, failures and lockouts.</p>
    </div>

    <div class="lh-chips">
        <div class="lh-chip ok"><b><?= (int)($counts['success'] ?? 0) ?></b>Successful</div>
        <div class="lh-chip fail"><b><?= (int)($counts['failed'] ?? 0) ?></b>Failed</div>
        <div class="lh-chip block"><b><?= (int)($counts['blocked'] ?? 0) ?></b>Blocked</div>
        <div class="lh-chip"><b><?= count($rows) ?></b>Shown</div>
    </div>

    <form method="get" class="lh-filters">
        <div><label>Username</label><input name="user" value="<?= htmlspecialchars($f_user) ?>" placeholder="any"></div>
        <div><label>Status</label>
            <select name="status">
                <option value="">All</option>
                <?php foreach (['success','failed','blocked'] as $st): ?>
                <option value="<?= $st ?>" <?= $f_status===$st?'selected':'' ?>><?= ucfirst($st) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div><label>Date</label><input type="date" name="date" value="<?= htmlspecialchars($f_date) ?>"></div>
        <div><label>Limit</label><input type="number" name="limit" value="<?= (int)$limit ?>" min="10" max="500" style="width:80px;"></div>
        <div><button type="submit" class="cp-btn cp-btn-primary cp-btn-sm"><i class="fa fa-filter"></i> Filter</button></div>
        <div><a href="login_history.php" class="cp-btn cp-btn-gray cp-btn-sm">Reset</a></div>
    </form>

    <table class="lh-table">
        <thead><tr>
            <th>Time</th><th>Username</th><th>Status</th><th>IP address</th><th>User agent</th>
        </tr></thead>
        <tbody>
        <?php if (!$rows): ?>
            <tr><td colspan="5" style="text-align:center;color:var(--ds-ink-3);padding:24px;">No login attempts recorded yet.</td></tr>
        <?php endif; ?>
        <?php foreach ($rows as $r): ?>
            <tr>
                <td><?= htmlspecialchars($r['attempt_time']) ?></td>
                <td><?= htmlspecialchars($r['username']) ?></td>
                <td><span class="lh-badge <?= htmlspecialchars($r['status']) ?>"><?= htmlspecialchars(ucfirst($r['status'])) ?></span></td>
                <td><?= htmlspecialchars($r['ip_address']) ?></td>
                <td style="max-width:260px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;" title="<?= htmlspecialchars($r['user_agent']) ?>"><?= htmlspecialchars($r['user_agent']) ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
</div>
<?php include '../includes/footer.php'; ?>