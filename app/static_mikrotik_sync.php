<?php
require_once 'config.php';
require_once 'includes/auth.php';
require_once __DIR__ . '/includes/csrf.php';
csrf_verify();
if (!file_exists(__DIR__ . '/includes/mikrotik_static.php')) {
    die('<div style="font-family:sans-serif;padding:30px;color:var(--ds-danger);"><h3>Missing file</h3><p>Upload <strong>includes/mikrotik_static.php</strong> to the server first.</p></div>');
}
require_once 'includes/mikrotik_static.php';
if (!isSuperAdmin()) { header('Location: index.php'); exit; }

$msg = '';
if (!empty($_GET['msg'])) {
    $user_synced = htmlspecialchars($_GET['user'] ?? '');
    $msg = "Synced" . ($user_synced ? " $user_synced" : " all users") . " to MikroTik successfully.";
}

/* ── Sync all static users to MikroTik ── */
if (isset($_POST['sync_all'])) {
    $statics = $conn->query("
        SELECT username, static_ip, router_nas_id, status, expiry
        FROM customers
        WHERE connection_type='static' AND static_ip IS NOT NULL AND static_ip != ''
    ")->fetch_all(MYSQLI_ASSOC);

    $ok = 0; $fail = 0;
    foreach ($statics as $u) {
        $today = date('Y-m-d');
        if ($u['status'] === 'active' && $u['expiry'] >= $today) {
            $r = mikrotik_whitelist_add($conn, $u['username'], $u['static_ip']);
        } else {
            $r = mikrotik_blacklist_add($conn, $u['username'], $u['static_ip']);
        }
        $r ? $ok++ : $fail++;
    }
    header("Location: static_mikrotik_sync.php?msg=all&ok=$ok&fail=$fail");
    exit;
}

/* Show sync_all result */
if (!empty($_GET['ok'])) {
    $msg = "Synced {$_GET['ok']} users to MikroTik. Failed: {$_GET['fail']}.";
}

/* Sync single user */
if (isset($_POST['sync_user'])) {
    $u = $conn->real_escape_string(trim($_POST['username']));
    mikrotik_whitelist_add($conn, $u);
    header("Location: static_mikrotik_sync.php?msg=synced&user=" . urlencode(trim($_POST['username'])));
    exit;
}

/* Re-fetch AFTER all POST handlers so display shows updated data */
$statics = $conn->query("
    SELECT c.username, c.static_ip, c.router_nas_id, c.status, c.expiry,
           n.shortname nas_name, n.ip_address nas_ip
    FROM customers c
    LEFT JOIN nas n ON c.router_nas_id = n.id
    WHERE c.connection_type = 'static'
    ORDER BY c.username
")->fetch_all(MYSQLI_ASSOC);

$page_title = "Static MikroTik Sync";
$active     = "network";
include 'includes/header.php';
include 'includes/sidebar.php';
include 'includes/topbar.php';
?>
<div class="main" role="main">
<div style="max-width:900px;">

<h2 style="font-size:18px;margin-bottom:16px;display:flex;align-items:center;gap:8px;">
    <i class="fa fa-rotate" style="color:var(--ds-brand);"></i> Static Users — MikroTik Sync
</h2>

<?php if ($msg): ?>
<div style="padding:10px 14px;border-radius:8px;background:var(--ds-success-soft);border:1px solid var(--ds-success);color:var(--ds-success);margin-bottom:14px;">
    <i class="fa fa-check"></i> <?= htmlspecialchars($msg) ?>
</div>
<?php endif; ?>

<form method="post" style="margin-bottom:16px;">
    <button type="submit" name="sync_all"
        style="padding:10px 20px;background:var(--ds-brand);color:var(--ds-ink-inverse);border:none;border-radius:9px;font-size:13px;font-weight:700;cursor:pointer;">
        <i class="fa fa-rotate"></i> Sync ALL Static Users to MikroTik
    </button>
    <small style="color:var(--ds-ink-3);margin-left:10px;">Creates queues + sets whitelist/blacklist for all static users</small>
<?php echo csrf_field(); ?>
</form>

<table style="width:100%;border-collapse:collapse;font-size:12.5px;">
<thead><tr>
    <th style="padding:9px 12px;text-align:left;">Username</th>
    <th style="padding:9px 12px;">Static IP</th>
    <th style="padding:9px 12px;">NAS</th>
    <th style="padding:9px 12px;">Status</th>
    <th style="padding:9px 12px;">Expiry</th>
    <th style="padding:9px 12px;"></th>
</tr></thead>
<tbody>
<?php foreach ($statics as $u):
    $active_u = $u['status']==='active' && $u['expiry'] >= date('Y-m-d');
?>
<tr style="border-bottom:1px solid var(--ds-line);">
    <td style="padding:9px 12px;font-weight:600;color:var(--ds-brand);"><?= htmlspecialchars($u['username']) ?></td>
    <td style="padding:9px 12px;font-family:monospace;"><?= htmlspecialchars($u['static_ip']??'—') ?></td>
    <td style="padding:9px 12px;font-size:12px;color:var(--ds-ink-3);"><?= htmlspecialchars($u['nas_name']??'Any') ?> <?= $u['nas_ip']?'('.$u['nas_ip'].')':'' ?></td>
    <td style="padding:9px 12px;">
        <span style="background:<?= $active_u?'var(--ds-success-soft)':'var(--ds-danger-soft)' ?>;color:<?= $active_u?'var(--ds-success)':'var(--ds-danger)' ?>;padding:2px 9px;border-radius:20px;font-size:10.5px;font-weight:700;">
            <?= $active_u ? 'Active' : 'Expired/Blocked' ?>
        </span>
    </td>
    <td style="padding:9px 12px;font-size:12px;"><?= htmlspecialchars($u['expiry']??'—') ?></td>
    <td style="padding:9px 12px;">
        <form method="post" style="margin:0;">
            <input type="hidden" name="sync_user" value="1">
            <input type="hidden" name="username" value="<?= htmlspecialchars($u['username']) ?>">
            <button type="submit" style="padding:4px 10px;background:var(--ds-brand);color:var(--ds-ink-inverse);border:none;border-radius:6px;font-size:11px;cursor:pointer;">
                <i class="fa fa-rotate"></i> Sync
            </button>
        <?php echo csrf_field(); ?>
</form>
    </td>
</tr>
<?php endforeach; ?>
</tbody>
</table>

</div>
</div>
<?php include 'includes/footer.php'; ?>
