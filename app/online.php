<?php
include 'config.php';
include 'includes/auth.php';
requireView('online');

$page_title = "Online Users";
$active = "online";

/* Branch-aware online users query */
$branch_join  = '';
$branch_where = '';
if (!isSuperAdmin()) {
    $bid = (int)$_SESSION['branch_id'];
    $branch_where = "AND c.branch_id = $bid";
}

$q = $conn->query("
    SELECT ra.username, ra.acctstarttime, ra.acctsessiontime,
           ra.framedipaddress, ra.callingstationid,
           c.plan_id, c.branch_id,
           p.name AS plan_name, p.speed,
           b.name AS branch_name
    FROM radacct ra
    LEFT JOIN customers c ON ra.username = c.username
    LEFT JOIN plans p ON c.plan_id = p.id
    LEFT JOIN branches b ON c.branch_id = b.id
    WHERE ra.acctstoptime IS NULL
    $branch_where
    ORDER BY ra.acctstarttime DESC
");

include 'includes/header.php';
include 'includes/sidebar.php';
include 'includes/topbar.php';
?>

<div class="main" role="main">
<div class="form-page" style="max-width:1300px;">

<div class="form-page-header">
    <div>
        <h2><i class="fa fa-signal"></i> Online Users</h2>
        <p style="color:var(--text-muted);margin:4px 0 0;">Currently active PPPoE sessions</p>
    </div>
    <div style="display:flex;gap:10px;">
        <button onclick="location.reload()" class="btn btn-secondary">
            <i class="fa fa-rotate-right"></i> Refresh
        </button>
        <a href="dashboard.php" class="btn btn-secondary"><i class="fa fa-arrow-left"></i> Back</a>
    </div>
</div>

<div id="msg-box" style="margin-bottom:10px;"></div>

<div class="form-card">
    <div class="form-card-header" style="justify-content:space-between;">
        <span><i class="fa fa-users" style="color:var(--ds-success);"></i> Active Sessions</span>
        <span id="onlineCount" style="background:color-mix(in srgb, var(--ds-success) 15%, transparent);color:var(--ds-success);padding:4px 12px;border-radius:20px;font-size:13px;font-weight:700;">
            <i class="fa fa-circle" style="font-size:8px;"></i>
            <?= $q->num_rows ?> Online
        </span>
    </div>
    <div style="overflow-x:auto;padding:10px;">
    <table>
        <thead>
        <tr>
            <th><i class="fa fa-user"></i> Username</th>
            <?php if (isSuperAdmin()): ?><th><i class="fa fa-sitemap"></i> Branch</th><?php endif; ?>
            <th><i class="fa fa-list"></i> Plan</th>
            <th><i class="fa fa-gauge"></i> Speed</th>
            <th><i class="fa fa-globe"></i> IP Address</th>
            <th><i class="fa fa-ethernet"></i> MAC Address</th>
            <th><i class="fa fa-clock"></i> Login Time</th>
            <th><i class="fa fa-hourglass-half"></i> Duration</th>
            <th><i class="fa fa-gear"></i> Action</th>
        </tr>
        </thead>
        <tbody>
        <?php while ($u = $q->fetch_assoc()):
            $login    = strtotime($u['acctstarttime']);
            $duration = time() - $login;
            $hours    = floor($duration / 3600);
            $mins     = floor(($duration % 3600) / 60);
            $secs     = $duration % 60;
        ?>
        <tr>
            <td>
                <a href="user_view.php?user=<?= urlencode($u['username']) ?>" class="username-link">
                    <i class="fa fa-user" style="margin-right:5px;color:var(--ds-accent);"></i>
                    <?= htmlspecialchars($u['username']) ?>
                </a>
            </td>
            <?php if (isSuperAdmin()): ?>
            <td><?= htmlspecialchars($u['branch_name'] ?? 'N/A') ?></td>
            <?php endif; ?>
            <td><?= htmlspecialchars($u['plan_name'] ?? 'N/A') ?></td>
            <td><span style="color:var(--ds-success);font-weight:600;"><?= htmlspecialchars($u['speed'] ?? '-') ?></span></td>
            <td><code style="background:color-mix(in srgb, var(--ds-accent) 10%, transparent);color:var(--ds-accent);padding:2px 7px;border-radius:4px;"><?= htmlspecialchars($u['framedipaddress'] ?? '-') ?></code></td>
            <td><small style="color:var(--text-muted);"><?= htmlspecialchars($u['callingstationid'] ?? '-') ?></small></td>
            <td><small><?= htmlspecialchars($u['acctstarttime']) ?></small></td>
            <td>
                <span style="font-family:monospace;font-size:13px;color:var(--ds-warning);">
                    <?= sprintf("%02d:%02d:%02d", $hours, $mins, $secs) ?>
                </span>
            </td>
            <td>
                <?php if (canEdit('online') || isSuperAdmin()): ?>
                <button type="button"
                    class="btn-icon btn-delete disconnect-btn"
                    data-username="<?= htmlspecialchars($u['username']) ?>"
                    title="Disconnect">
                    <i class="fa fa-power-off"></i>
                </button>
                <?php endif; ?>
            </td>
        </tr>
        <?php endwhile; ?>
        </tbody>
    </table>
    </div>
</div>

</div>
</div>

<?php include 'includes/footer.php'; ?>
<script>
document.querySelectorAll('.disconnect-btn').forEach(function(btn) {
    btn.addEventListener('click', function() {
        const username = this.dataset.username;
        if (!confirm('Disconnect PPPoE user: ' + username + '?')) return;
        const fd = new FormData();
        fd.append('username', username);
        fetch('disconnect_user.php', { method: 'POST', body: fd })
            .then(r => r.json())
            .then(data => {
                const box = document.getElementById('msg-box');
                box.innerHTML = '<div class="alert alert-' + (data.status === 'ok' ? 'success' : 'danger') + '">' +
                    '<i class="fa fa-' + (data.status === 'ok' ? 'check-circle' : 'circle-exclamation') + '"></i> ' +
                    (data.message || (data.status === 'ok' ? 'User disconnected.' : 'Failed.')) + '</div>';
                if (data.status === 'ok') {
                    btn.closest('tr').style.opacity = '0.4';
                }
            })
            .catch(() => {
                document.getElementById('msg-box').innerHTML = '<div class="alert alert-danger"><i class="fa fa-circle-exclamation"></i> Network error.</div>';
            });
    });
});
</script>
