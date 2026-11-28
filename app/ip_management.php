<?php
require 'config.php';
require 'includes/auth.php';
require_once __DIR__ . '/includes/csrf.php';
csrf_verify();
requireView('ip_management');
$page_title = "IP Management";
$active     = "ip_management";

$msg = ''; $msg_type = 'success';

/* ── Create / Edit Pool ── */
if (isset($_POST['save_pool'])) {
    if ((int)($_POST['pool_id'] ?? 0)) { requireEdit('ip_management'); }
    else { requireAdd('ip_management'); }
    $pname  = trim($_POST['pool_name'] ?? '');
    $start  = trim($_POST['start_ip']  ?? '');
    $end    = trim($_POST['end_ip']    ?? '');
    $desc   = trim($_POST['description'] ?? '');
    $pid    = (int)($_POST['pool_id'] ?? 0);
    if (!$pname || !$start || !$end) {
        $msg = 'Pool name, start IP and end IP are required.'; $msg_type = 'danger';
    } else {
        $pname_s = $conn->real_escape_string($pname);
        $start_s = $conn->real_escape_string($start);
        $end_s   = $conn->real_escape_string($end);
        $desc_s  = $conn->real_escape_string($desc);
        if ($pid) {
            $conn->query("UPDATE ip_pools SET pool_name='$pname_s',start_ip='$start_s',end_ip='$end_s',description='$desc_s' WHERE id=$pid");
            /* Repopulate radippool for updated pool */
            _sync_radippool($conn, $pname_s, $start_s, $end_s);
            $msg = "Pool updated and synced to FreeRADIUS.";
        } else {
            $exists = $conn->query("SELECT id FROM ip_pools WHERE pool_name='$pname_s'")->num_rows;
            if ($exists) { $msg = "Pool name already exists."; $msg_type='danger'; }
            else {
                $conn->query("INSERT INTO ip_pools (pool_name,start_ip,end_ip,description) VALUES ('$pname_s','$start_s','$end_s','$desc_s')");
                /* Populate radippool so FreeRADIUS can assign IPs */
                _sync_radippool($conn, $pname_s, $start_s, $end_s);
                $msg = "Pool '$pname' created and synced to FreeRADIUS.";
            }
        }
    }
}

/* ── Delete Pool ── */
if (isset($_POST['delete_pool'])) {
    requireDelete('ip_management');
    $pid = (int)$_POST['pool_id'];
    /* Get pool name before delete to clean radippool */
    $pool_row = $conn->query("SELECT pool_name FROM ip_pools WHERE id=$pid LIMIT 1")->fetch_assoc();
    $conn->query("DELETE FROM ip_pools WHERE id=$pid");
    if ($pool_row) {
        $del_pname = $conn->real_escape_string($pool_row['pool_name']);
        $conn->query("DELETE FROM radippool WHERE pool_name='$del_pname'");
    }
    $msg = "Pool deleted.";
}

/* ── Sync existing pool to radippool ── */
if (isset($_POST['sync_pool'])) {
    requireEdit('ip_management');
    $pid = (int)$_POST['pool_id'];
    $pr  = $conn->query("SELECT pool_name,start_ip,end_ip FROM ip_pools WHERE id=$pid LIMIT 1")->fetch_assoc();
    if ($pr) {
        _sync_radippool($conn, $pr['pool_name'], $pr['start_ip'], $pr['end_ip']);
        $msg = "Pool '{$pr['pool_name']}' synced to FreeRADIUS radippool.";
    }
}

/* ── Assign Pool to User ── */
if (isset($_POST['assign_pool'])) {
    requireEdit('ip_management');
    $uname = trim($_POST['username'] ?? '');
    $pool  = trim($_POST['pool']     ?? '');
    $u_s   = $conn->real_escape_string($uname);
    $p_s   = $conn->real_escape_string($pool);
    if (!$uname || !$pool) { $msg='Username and pool required.'; $msg_type='danger'; }
    else {
        $conn->query("DELETE FROM radreply WHERE username='$u_s' AND attribute='Framed-Pool'");
        $conn->query("INSERT INTO radreply (username,attribute,op,value) VALUES ('$u_s','Framed-Pool',':=','$p_s')");
        $msg = "Pool '$pool' assigned to '$uname'.";
    }
}

/* ── Remove Pool from User ── */
if (isset($_POST['remove_pool'])) {
    requireEdit('ip_management');
    $uname = trim($_POST['username'] ?? '');
    $u_s   = $conn->real_escape_string($uname);
    $conn->query("DELETE FROM radreply WHERE username='$u_s' AND attribute='Framed-Pool'");
    $msg = "Pool removed from '$uname'.";
}

/* ── Assign Static IP ── */
if (isset($_POST['assign_static'])) {
    requireEdit('ip_management');
    $uname = trim($_POST['username'] ?? '');
    $ip    = trim($_POST['static_ip'] ?? '');
    $u_s   = $conn->real_escape_string($uname);
    if (!filter_var($ip, FILTER_VALIDATE_IP)) { $msg='Invalid IP address.'; $msg_type='danger'; }
    else {
        $conn->query("DELETE FROM radreply WHERE username='$u_s' AND attribute='Framed-IP-Address'");
        $conn->query("INSERT INTO radreply (username,attribute,op,value) VALUES ('$u_s','Framed-IP-Address',':=','$ip')");
        $msg = "Static IP '$ip' assigned to '$uname'.";
    }
}

/* ── Remove Static IP ── */
if (isset($_POST['remove_static'])) {
    requireEdit('ip_management');
    $uname = trim($_POST['username'] ?? '');
    $u_s   = $conn->real_escape_string($uname);
    $conn->query("DELETE FROM radreply WHERE username='$u_s' AND attribute='Framed-IP-Address'");
    $msg = "Static IP removed from '$uname'.";
}

/* ── Helper: populate radippool from ip range ── */
function _sync_radippool($conn, $pool_name, $start_ip, $end_ip) {
    $pn_s = $conn->real_escape_string($pool_name);

    /* Remove free (unassigned) IPs — keep assigned ones (username != '') */
    $conn->query("DELETE FROM radippool WHERE pool_name='$pn_s' AND username=''");

    $start = ip2long($start_ip);
    $end   = ip2long($end_ip);
    if ($start === false || $end === false || $start > $end) return;
    $end = min($end, $start + 1000);

    /* Insert IPs with expiry_time in past = available for allocation */
    $values = [];
    for ($ip_long = $start; $ip_long <= $end; $ip_long++) {
        $ip_s    = $conn->real_escape_string(long2ip($ip_long));
        $values[] = "('$pn_s','$ip_s','','','','','2000-01-01 00:00:00')";
    }

    if (!empty($values)) {
        foreach (array_chunk($values, 100) as $batch) {
            $conn->query("INSERT IGNORE INTO radippool
                (pool_name, framedipaddress, nasipaddress, pool_key,
                 callingstationid, username, expiry_time)
                VALUES " . implode(',', $batch));
        }
    }
}

/* ── Ensure ip_pools table exists ── */
$conn->query("CREATE TABLE IF NOT EXISTS `ip_pools` (
    `id` int AUTO_INCREMENT PRIMARY KEY,
    `pool_name` varchar(100) NOT NULL UNIQUE,
    `start_ip` varchar(45) NOT NULL,
    `end_ip` varchar(45) NOT NULL,
    `description` varchar(255) DEFAULT NULL,
    `created_at` timestamp DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

/* ── Data ── */
$pools = $conn->query("SELECT * FROM ip_pools ORDER BY pool_name")->fetch_all(MYSQLI_ASSOC);

/* Users with pool or static IP assigned */
$assigned = $conn->query("
    SELECT r.username, r.attribute, r.value,
           c.full_name, c.status, c.expiry
    FROM radreply r
    LEFT JOIN customers c ON r.username=c.username
    WHERE r.attribute IN ('Framed-Pool','Framed-IP-Address')
    ORDER BY r.attribute, r.username
")->fetch_all(MYSQLI_ASSOC);

/* Pool usage counts from radreply */
$pool_usage = [];
foreach ($assigned as $a) {
    if ($a['attribute'] === 'Framed-Pool') {
        $pool_usage[$a['value']] = ($pool_usage[$a['value']] ?? 0) + 1;
    }
}

/* Customer list for autocomplete */
$customers = $conn->query("SELECT username, full_name FROM customers ORDER BY username")->fetch_all(MYSQLI_ASSOC);

include 'includes/header.php';
include 'includes/sidebar.php';
include 'includes/topbar.php';
?>
<style>
.ip-nav{display:flex;gap:8px;flex-wrap:wrap;margin-bottom:18px;}
.ip-nav-link{display:inline-flex;align-items:center;gap:6px;padding:8px 16px;border-radius:9px;font-size:12.5px;font-weight:600;text-decoration:none;border:1.5px solid var(--ds-line);background:var(--ds-surface);color:var(--ds-ink-2);transition:all .15s;cursor:pointer;}
.ip-nav-link:hover,.ip-nav-link.active{background:var(--ds-brand);color:var(--ds-ink-inverse);border-color:var(--ds-brand);text-decoration:none;}

.ip-stats{display:grid;grid-template-columns:repeat(auto-fit,minmax(150px,1fr));gap:12px;margin-bottom:20px;}
.ip-stat{background:var(--ds-surface);border:1px solid var(--ds-line);border-radius:11px;padding:14px 16px;display:flex;align-items:center;gap:10px;box-shadow:var(--ds-shadow-sm);}
.ip-stat-icon{width:36px;height:36px;border-radius:9px;display:flex;align-items:center;justify-content:center;font-size:14px;flex-shrink:0;}
.ip-stat-val{font-size:18px;font-weight:800;color:var(--ds-ink);}
.ip-stat-lbl{font-size:10.5px;font-weight:600;color:var(--ds-ink-3);text-transform:uppercase;letter-spacing:.4px;margin-top:2px;}

.ip-card{background:var(--ds-surface);border:1px solid var(--ds-line);border-radius:13px;overflow:hidden;box-shadow:var(--ds-shadow-sm);margin-bottom:16px;}
.ip-card-head{padding:12px 18px;border-bottom:1px solid var(--ds-line);font-size:14px;font-weight:700;color:var(--ds-ink);border-left:4px solid transparent;display:flex;align-items:center;justify-content:space-between;}
.ip-form{padding:16px 18px;display:flex;flex-wrap:wrap;gap:10px;align-items:flex-end;}
.ip-ff{display:flex;flex-direction:column;gap:4px;flex:1;min-width:140px;}
.ip-ff label{font-size:10.5px;font-weight:700;text-transform:uppercase;letter-spacing:.4px;color:var(--ds-ink-3);}
.ip-inp{padding:8px 11px;border-radius:8px;border:1.5px solid var(--ds-line);background:var(--ds-surface-2);color:var(--ds-ink);font-size:12.5px;font-family:inherit;outline:none;transition:border-color .15s;width:100%;box-sizing:border-box;}
.ip-inp:focus{border-color:var(--ds-accent);box-shadow:0 0 0 3px color-mix(in srgb, var(--ds-accent) 12%, transparent);}
.ip-btn{display:inline-flex;align-items:center;gap:5px;padding:8px 14px;border-radius:8px;font-size:12.5px;font-weight:600;border:none;cursor:pointer;font-family:inherit;transition:all .15s;white-space:nowrap;text-decoration:none;}
.ip-btn:hover{filter:brightness(.92);}
.ipb-blue{background:var(--ds-brand);color:var(--ds-ink-inverse);}.ipb-green{background:var(--ds-success);color:var(--ds-ink-inverse);}
.ipb-red{background:var(--ds-danger);color:var(--ds-ink-inverse);}.ipb-gray{background:var(--ds-surface);color:var(--ds-ink-2);border:1.5px solid var(--ds-line);}
.ipb-amber{background:var(--ds-warning);color:var(--ds-ink-inverse);}

.ip-tw{overflow-x:auto;}
.ip-t{width:100%;border-collapse:collapse;font-size:12.5px;}
.ip-t th{padding:9px 14px;background-color:transparent;background-image:var(--ds-grad-table-head);color:var(--ds-brand-active);text-align:left;font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:.4px;white-space:nowrap;}
.ip-t td{padding:9px 14px;border-bottom:1px solid var(--ds-line);vertical-align:middle;}
.ip-t tr:last-child td{border-bottom:none;}
.ip-t tbody tr:hover td{background:color-mix(in srgb, var(--ds-brand) 4%, transparent);}
.ip-badge{display:inline-flex;align-items:center;gap:3px;padding:2px 9px;border-radius:20px;font-size:10.5px;font-weight:700;}
.ipbg-blue{background:var(--ds-brand-soft);color:var(--ds-brand-active);}.ipbg-green{background:var(--ds-success-soft);color:var(--ds-success);}
.ipbg-red{background:var(--ds-danger-soft);color:var(--ds-danger);}.ipbg-purple{background:var(--ds-violet-soft);color:var(--ds-violet);}

/* Pool edit modal */
.ip-modal{display:none;position:fixed;inset:0;background:rgba(0,0,0,.55);z-index:9999;align-items:center;justify-content:center;}
.ip-modal.open{display:flex;}
.ip-modal-box{background:var(--ds-surface);border-radius:14px;width:min(460px,94vw);box-shadow:0 20px 60px rgba(0,0,0,.25);animation:ipMIn .2s ease;overflow:hidden;}
@keyframes ipMIn{from{opacity:0;transform:scale(.95) translateY(-10px)}to{opacity:1;transform:scale(1) translateY(0)}}
.ip-modal-head{padding:14px 20px;background:var(--ds-grad-brand);display:flex;align-items:center;justify-content:space-between;}
.ip-modal-close{background:rgba(255,255,255,.15);border:none;width:28px;height:28px;border-radius:7px;cursor:pointer;color:var(--ds-ink-inverse);font-size:15px;display:flex;align-items:center;justify-content:center;}

/* Tabs */
.ip-tabs{display:flex;background:var(--ds-surface);border:1px solid var(--ds-line);border-radius:10px;overflow:hidden;width:fit-content;margin-bottom:18px;}
.ip-tab{padding:8px 20px;font-size:13px;font-weight:600;cursor:pointer;color:var(--ds-ink-2);border:none;background:none;font-family:inherit;transition:all .15s;}
.ip-tab:hover{background:color-mix(in srgb, var(--ds-brand) 7%, transparent);}
.ip-tab.active{background:var(--ds-brand);color:var(--ds-ink-inverse);}
</style>

<div class="main" role="main">

<!-- Header -->
<div style="display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:12px;margin-bottom:18px;">
    <div>
        <h2 style="margin:0;font-size:19px;color:var(--text-primary);display:flex;align-items:center;gap:10px;">
            <i class="fa fa-network-wired" style="color:var(--ds-brand);"></i> IP Management
        </h2>
        <p style="margin:4px 0 0;font-size:12.5px;color:var(--text-muted);">Manage IP pools and assign static IPs or pools to users</p>
    </div>
    <?php if (canAdd('ip_management')): ?>
    <button class="ip-btn ipb-blue" onclick="openPoolModal()">
        <i class="fa fa-plus"></i> New Pool
    </button>
    <?php endif; ?>
</div>

<?php if ($msg): ?>
<div style="padding:11px 16px;border-radius:9px;margin-bottom:16px;font-size:13px;display:flex;align-items:center;gap:9px;border:1px solid;
    background:<?= $msg_type==='danger' ? 'color-mix(in srgb, var(--ds-danger) 8%, transparent)' : 'color-mix(in srgb, var(--ds-success) 8%, transparent)' ?>;
    color:<?= $msg_type==='danger' ? 'var(--ds-danger)' : 'var(--ds-success)' ?>;
    border-color:<?= $msg_type==='danger' ? 'color-mix(in srgb, var(--ds-danger) 25%, transparent)' : 'color-mix(in srgb, var(--ds-success) 25%, transparent)' ?>;">
    <i class="fa fa-<?= $msg_type==='danger' ? 'circle-exclamation' : 'circle-check' ?>"></i>
    <?= htmlspecialchars($msg) ?>
</div>
<?php endif; ?>

<!-- Stats -->
<div class="ip-stats">
    <div class="ip-stat"><div class="ip-stat-icon" style="background:var(--ds-brand-soft);color:var(--ds-brand-active);"><i class="fa fa-layer-group"></i></div><div><div class="ip-stat-val"><?= count($pools) ?></div><div class="ip-stat-lbl">IP Pools</div></div></div>
    <div class="ip-stat"><div class="ip-stat-icon" style="background:var(--ds-success-soft);color:var(--ds-success);"><i class="fa fa-users"></i></div><div><div class="ip-stat-val"><?= count(array_filter($assigned, fn($a) => $a['attribute']==='Framed-Pool')) ?></div><div class="ip-stat-lbl">Pool Assigned</div></div></div>
    <div class="ip-stat"><div class="ip-stat-icon" style="background:var(--ds-violet-soft);color:var(--ds-violet);"><i class="fa fa-bullseye"></i></div><div><div class="ip-stat-val"><?= count(array_filter($assigned, fn($a) => $a['attribute']==='Framed-IP-Address')) ?></div><div class="ip-stat-lbl">Static IPs</div></div></div>
    <div class="ip-stat"><div class="ip-stat-icon" style="background:var(--ds-warning-soft);color:var(--ds-warning);"><i class="fa fa-circle-nodes"></i></div><div><div class="ip-stat-val"><?= count($customers) ?></div><div class="ip-stat-lbl">Total Customers</div></div></div>
</div>

<!-- Tabs -->
<div class="ip-tabs">
    <button class="ip-tab active" onclick="switchTab('pools',this)"><i class="fa fa-layer-group"></i> Pools</button>
    <button class="ip-tab" onclick="switchTab('assign',this)"><i class="fa fa-user-plus"></i> Assign Pool</button>
    <button class="ip-tab" onclick="switchTab('static',this)"><i class="fa fa-bullseye"></i> Static IP</button>
    <button class="ip-tab" onclick="switchTab('assigned',this)"><i class="fa fa-list"></i> All Assigned</button>
</div>

<!-- ══════════════════════════════════
     TAB: IP POOLS
══════════════════════════════════ -->
<div id="tab-pools">
<div class="ip-card">
    <div class="ip-card-head" style="border-left-color:var(--ds-brand);">
        <span><i class="fa fa-layer-group" style="color:var(--ds-brand);margin-right:8px;"></i> IP Pools</span>
        <span style="font-size:12px;color:var(--text-muted);"><?= count($pools) ?> pools</span>
    </div>
    <div class="ip-tw">
    <table class="ip-t">
        <thead><tr>
            <th>Pool Name</th><th>Start IP</th><th>End IP</th>
            <th>Description</th><th>Users Assigned</th><th>Created</th><th></th>
        </tr></thead>
        <tbody>
        <?php if (empty($pools)): ?>
        <tr><td colspan="7" style="text-align:center;padding:30px;color:var(--text-muted);">
            <i class="fa fa-layer-group" style="font-size:28px;display:block;margin-bottom:8px;color:var(--ds-line-strong);"></i>
            No pools yet. Click <strong>New Pool</strong> to create one.
        </td></tr>
        <?php endif; ?>
        <?php foreach ($pools as $p): ?>
        <tr>
            <td><span class="ip-badge ipbg-blue"><i class="fa fa-layer-group" style="font-size:9px;"></i> <?= htmlspecialchars($p['pool_name']) ?></span></td>
            <td style="font-family:monospace;font-size:12.5px;"><?= htmlspecialchars($p['start_ip']) ?></td>
            <td style="font-family:monospace;font-size:12.5px;"><?= htmlspecialchars($p['end_ip']) ?></td>
            <td style="font-size:12px;color:var(--text-muted);"><?= htmlspecialchars($p['description'] ?? '—') ?></td>
            <td>
                <span class="ip-badge <?= ($pool_usage[$p['pool_name']] ?? 0) > 0 ? 'ipbg-green' : 'ipbg-blue' ?>">
                    <?= $pool_usage[$p['pool_name']] ?? 0 ?> users
                </span>
            </td>
            <td style="font-size:12px;color:var(--text-muted);"><?= date('d M Y', strtotime($p['created_at'])) ?></td>
            <td>
                <div style="display:flex;gap:5px;">
                    <?php if (canEdit('ip_management')): ?>
                    <button class="ip-btn ipb-gray" style="padding:5px 9px;"
                        onclick="openPoolModal(<?= $p['id'] ?>,'<?= htmlspecialchars(addslashes($p['pool_name'])) ?>','<?= htmlspecialchars(addslashes($p['start_ip'])) ?>','<?= htmlspecialchars(addslashes($p['end_ip'])) ?>','<?= htmlspecialchars(addslashes($p['description']??'')) ?>')">
                        <i class="fa fa-pen"></i>
                    </button>
                    <?php endif; ?>
                    <!-- Sync to FreeRADIUS -->
                    <?php if (canEdit('ip_management')): ?>
                    <form method="post" style="margin:0;" title="Sync IPs to FreeRADIUS radippool">
                        <input type="hidden" name="pool_id" value="<?= $p['id'] ?>">
                        <button type="submit" name="sync_pool" class="ip-btn ipb-blue" style="padding:5px 9px;" title="Sync to FreeRADIUS">
                            <i class="fa fa-rotate"></i>
                        </button>
                    <?php echo csrf_field(); ?>
</form>
                    <?php endif; ?>
                    <?php if (canDelete('ip_management')): ?>
                    <form method="post" style="margin:0;" onsubmit="return confirm('Delete pool <?= htmlspecialchars(addslashes($p['pool_name'])) ?>?')">
                        <input type="hidden" name="pool_id" value="<?= $p['id'] ?>">
                        <button type="submit" name="delete_pool" class="ip-btn ipb-red" style="padding:5px 9px;"><i class="fa fa-trash"></i></button>
                    <?php echo csrf_field(); ?>
</form>
                    <?php endif; ?>
                </div>
            </td>
        </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    </div>
</div>
</div>

<!-- ══════════════════════════════════
     TAB: ASSIGN POOL
══════════════════════════════════ -->
<div id="tab-assign" style="display:none;">
<div class="ip-card">
    <div class="ip-card-head" style="border-left-color:var(--ds-success);">
        <span><i class="fa fa-user-plus" style="color:var(--ds-success);margin-right:8px;"></i> Assign Pool to User</span>
    </div>
    <form method="post" class="ip-form">
        <div class="ip-ff" style="flex:2;">
            <label>Customer Username</label>
            <input type="text" name="username" list="cust-list" class="ip-inp" placeholder="Type username…" required>
            <datalist id="cust-list">
                <?php foreach ($customers as $cu): ?>
                <option value="<?= htmlspecialchars($cu['username']) ?>"><?= htmlspecialchars($cu['full_name'] ?? '') ?></option>
                <?php endforeach; ?>
            </datalist>
        </div>
        <div class="ip-ff">
            <label>IP Pool</label>
            <select name="pool" class="ip-inp" required>
                <option value="">Select pool…</option>
                <?php foreach ($pools as $p): ?>
                <option value="<?= htmlspecialchars($p['pool_name']) ?>"><?= htmlspecialchars($p['pool_name']) ?> (<?= htmlspecialchars($p['start_ip']) ?>–<?= htmlspecialchars($p['end_ip']) ?>)</option>
                <?php endforeach; ?>
            </select>
        </div>
        <?php if (canEdit('ip_management')): ?>
        <button type="submit" name="assign_pool" class="ip-btn ipb-green"><i class="fa fa-check"></i> Assign Pool</button>
        <?php endif; ?>
    <?php echo csrf_field(); ?>
</form>
</div>

<!-- Users with pool assigned -->
<div class="ip-card">
    <div class="ip-card-head" style="border-left-color:var(--ds-success);">
        <span><i class="fa fa-list" style="color:var(--ds-success);margin-right:8px;"></i> Users with Pool Assignment</span>
    </div>
    <div class="ip-tw">
    <table class="ip-t">
        <thead><tr><th>Username</th><th>Full Name</th><th>Assigned Pool</th><th>Status</th><th>Expiry</th><th></th></tr></thead>
        <tbody>
        <?php $pool_rows = array_filter($assigned, fn($a)=>$a['attribute']==='Framed-Pool');
        if (empty($pool_rows)): ?>
        <tr><td colspan="6" style="padding:24px;text-align:center;color:var(--text-muted);">No pool assignments yet.</td></tr>
        <?php endif; ?>
        <?php foreach ($pool_rows as $a): ?>
        <tr>
            <td><a href="user_view.php?user=<?= urlencode($a['username']) ?>" style="color:var(--ds-brand);font-weight:600;text-decoration:none;"><?= htmlspecialchars($a['username']) ?></a></td>
            <td style="font-size:12px;"><?= htmlspecialchars($a['full_name'] ?? '—') ?></td>
            <td><span class="ip-badge ipbg-blue"><i class="fa fa-layer-group" style="font-size:9px;"></i> <?= htmlspecialchars($a['value']) ?></span></td>
            <td><span class="ip-badge <?= $a['status']==='active'?'ipbg-green':'ipbg-red' ?>"><?= htmlspecialchars($a['status']??'—') ?></span></td>
            <td style="font-size:12px;"><?= htmlspecialchars($a['expiry']??'—') ?></td>
            <td>
                <?php if (canEdit('ip_management')): ?>
                <form method="post" style="margin:0;" onsubmit="return confirm('Remove pool from <?= htmlspecialchars(addslashes($a['username'])) ?>?')">
                    <input type="hidden" name="username" value="<?= htmlspecialchars($a['username']) ?>">
                    <button type="submit" name="remove_pool" class="ip-btn ipb-red" style="padding:4px 9px;font-size:11.5px;"><i class="fa fa-trash"></i> Remove</button>
                <?php echo csrf_field(); ?>
</form>
                <?php endif; ?>
            </td>
        </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    </div>
</div>
</div>

<!-- ══════════════════════════════════
     TAB: STATIC IP
══════════════════════════════════ -->
<div id="tab-static" style="display:none;">
<div class="ip-card">
    <div class="ip-card-head" style="border-left-color:var(--ds-violet);">
        <span><i class="fa fa-bullseye" style="color:var(--ds-violet);margin-right:8px;"></i> Assign Static IP to User</span>
    </div>
    <form method="post" class="ip-form">
        <div class="ip-ff" style="flex:2;">
            <label>Customer Username</label>
            <input type="text" name="username" list="cust-list" class="ip-inp" placeholder="Type username…" required>
        </div>
        <div class="ip-ff">
            <label>Static IP Address</label>
            <input type="text" name="static_ip" class="ip-inp" placeholder="e.g. 192.168.10.50" required pattern="^(\d{1,3}\.){3}\d{1,3}$">
        </div>
        <?php if (canEdit('ip_management')): ?>
        <button type="submit" name="assign_static" class="ip-btn ipb-blue"><i class="fa fa-check"></i> Assign Static IP</button>
        <?php endif; ?>
    <?php echo csrf_field(); ?>
</form>
</div>

<!-- Users with static IP -->
<div class="ip-card">
    <div class="ip-card-head" style="border-left-color:var(--ds-violet);">
        <span><i class="fa fa-list" style="color:var(--ds-violet);margin-right:8px;"></i> Users with Static IP</span>
    </div>
    <div class="ip-tw">
    <table class="ip-t">
        <thead><tr><th>Username</th><th>Full Name</th><th>Static IP</th><th>Status</th><th>Expiry</th><th></th></tr></thead>
        <tbody>
        <?php $static_rows = array_filter($assigned, fn($a)=>$a['attribute']==='Framed-IP-Address');
        if (empty($static_rows)): ?>
        <tr><td colspan="6" style="padding:24px;text-align:center;color:var(--text-muted);">No static IPs assigned yet.</td></tr>
        <?php endif; ?>
        <?php foreach ($static_rows as $a): ?>
        <tr>
            <td><a href="user_view.php?user=<?= urlencode($a['username']) ?>" style="color:var(--ds-brand);font-weight:600;text-decoration:none;"><?= htmlspecialchars($a['username']) ?></a></td>
            <td style="font-size:12px;"><?= htmlspecialchars($a['full_name'] ?? '—') ?></td>
            <td><span class="ip-badge ipbg-purple" style="font-family:monospace;"><i class="fa fa-globe" style="font-size:9px;"></i> <?= htmlspecialchars($a['value']) ?></span></td>
            <td><span class="ip-badge <?= $a['status']==='active'?'ipbg-green':'ipbg-red' ?>"><?= htmlspecialchars($a['status']??'—') ?></span></td>
            <td style="font-size:12px;"><?= htmlspecialchars($a['expiry']??'—') ?></td>
            <td>
                <?php if (canEdit('ip_management')): ?>
                <form method="post" style="margin:0;" onsubmit="return confirm('Remove static IP from <?= htmlspecialchars(addslashes($a['username'])) ?>?')">
                    <input type="hidden" name="username" value="<?= htmlspecialchars($a['username']) ?>">
                    <button type="submit" name="remove_static" class="ip-btn ipb-red" style="padding:4px 9px;font-size:11.5px;"><i class="fa fa-trash"></i> Remove</button>
                <?php echo csrf_field(); ?>
</form>
                <?php endif; ?>
            </td>
        </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    </div>
</div>
</div>

<!-- ══════════════════════════════════
     TAB: ALL ASSIGNED
══════════════════════════════════ -->
<div id="tab-assigned" style="display:none;">
<div class="ip-card">
    <div class="ip-card-head" style="border-left-color:var(--ds-warning);">
        <span><i class="fa fa-list" style="color:var(--ds-warning);margin-right:8px;"></i> All IP Assignments</span>
        <span style="font-size:12px;color:var(--text-muted);"><?= count($assigned) ?> total</span>
    </div>
    <div class="ip-tw">
    <table class="ip-t">
        <thead><tr><th>Username</th><th>Full Name</th><th>Type</th><th>Value</th><th>Status</th><th>Expiry</th><th></th></tr></thead>
        <tbody>
        <?php if (empty($assigned)): ?>
        <tr><td colspan="7" style="padding:24px;text-align:center;color:var(--text-muted);">No assignments yet.</td></tr>
        <?php endif; ?>
        <?php foreach ($assigned as $a):
            $is_pool   = $a['attribute'] === 'Framed-Pool';
            $type_lbl  = $is_pool ? 'Pool' : 'Static IP';
            $type_cls  = $is_pool ? 'ipbg-blue' : 'ipbg-purple';
            $val_cls   = $is_pool ? 'ipbg-blue' : 'ipbg-purple';
        ?>
        <tr>
            <td><a href="user_view.php?user=<?= urlencode($a['username']) ?>" style="color:var(--ds-brand);font-weight:600;text-decoration:none;"><?= htmlspecialchars($a['username']) ?></a></td>
            <td style="font-size:12px;"><?= htmlspecialchars($a['full_name'] ?? '—') ?></td>
            <td><span class="ip-badge <?= $type_cls ?>"><?= $type_lbl ?></span></td>
            <td><span class="ip-badge <?= $val_cls ?>" style="font-family:monospace;"><?= htmlspecialchars($a['value']) ?></span></td>
            <td><span class="ip-badge <?= $a['status']==='active'?'ipbg-green':'ipbg-red' ?>"><?= htmlspecialchars($a['status']??'—') ?></span></td>
            <td style="font-size:12px;"><?= htmlspecialchars($a['expiry']??'—') ?></td>
            <td>
                <?php if (canEdit('ip_management')): ?>
                <form method="post" style="margin:0;" onsubmit="return confirm('Remove assignment?')">
                    <input type="hidden" name="username" value="<?= htmlspecialchars($a['username']) ?>">
                    <button type="submit" name="<?= $is_pool ? 'remove_pool' : 'remove_static' ?>"
                        class="ip-btn ipb-red" style="padding:4px 9px;font-size:11.5px;">
                        <i class="fa fa-trash"></i>
                    </button>
                <?php echo csrf_field(); ?>
</form>
                <?php endif; ?>
            </td>
        </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    </div>
</div>
</div>

</div><!-- /main -->

<!-- ── Pool Create/Edit Modal ── -->
<div class="ip-modal" id="poolModal" onclick="if(event.target===this)closePoolModal()">
    <div class="ip-modal-box">
        <div class="ip-modal-head">
            <h3 style="margin:0;color:var(--ds-ink-inverse);font-size:15px;display:flex;align-items:center;gap:9px;">
                <i class="fa fa-layer-group"></i> <span id="poolModalTitle">New IP Pool</span>
            </h3>
            <button class="ip-modal-close" onclick="closePoolModal()"><i class="fa fa-xmark"></i></button>
        </div>
        <form method="post" style="padding:20px;display:flex;flex-direction:column;gap:13px;">
            <input type="hidden" name="pool_id" id="poolModalId" value="0">
            <div>
                <label style="font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:.4px;color:var(--text-muted);display:block;margin-bottom:5px;">Pool Name</label>
                <input type="text" name="pool_name" id="poolModalName" class="ip-inp" placeholder="e.g. default_pool" required>
            </div>
            <div style="display:grid;grid-template-columns:1fr 1fr;gap:10px;">
                <div>
                    <label style="font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:.4px;color:var(--text-muted);display:block;margin-bottom:5px;">Start IP</label>
                    <input type="text" name="start_ip" id="poolModalStart" class="ip-inp" placeholder="192.168.1.100" required>
                </div>
                <div>
                    <label style="font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:.4px;color:var(--text-muted);display:block;margin-bottom:5px;">End IP</label>
                    <input type="text" name="end_ip" id="poolModalEnd" class="ip-inp" placeholder="192.168.1.200" required>
                </div>
            </div>
            <div>
                <label style="font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:.4px;color:var(--text-muted);display:block;margin-bottom:5px;">Description (optional)</label>
                <input type="text" name="description" id="poolModalDesc" class="ip-inp" placeholder="e.g. FTTH pool for Bhaktapur">
            </div>
            <div style="display:flex;gap:8px;padding-top:4px;">
                <button type="submit" name="save_pool" class="ip-btn ipb-blue" style="padding:9px 18px;font-size:13px;">
                    <i class="fa fa-floppy-disk"></i> Save Pool
                </button>
                <button type="button" onclick="closePoolModal()" class="ip-btn ipb-gray" style="padding:9px 14px;font-size:13px;">
                    Cancel
                </button>
            </div>
        <?php echo csrf_field(); ?>
</form>
    </div>
</div>

<script>
/* Tab switch */
function switchTab(name, btn) {
    ['pools','assign','static','assigned'].forEach(function(t) {
        document.getElementById('tab-'+t).style.display = t===name ? 'block' : 'none';
    });
    document.querySelectorAll('.ip-tab').forEach(function(b) { b.classList.remove('active'); });
    btn.classList.add('active');
}

/* Pool modal */
function openPoolModal(id, name, start, end, desc) {
    document.getElementById('poolModalId').value    = id    || 0;
    document.getElementById('poolModalName').value  = name  || '';
    document.getElementById('poolModalStart').value = start || '';
    document.getElementById('poolModalEnd').value   = end   || '';
    document.getElementById('poolModalDesc').value  = desc  || '';
    document.getElementById('poolModalTitle').textContent = id ? 'Edit Pool' : 'New IP Pool';
    document.getElementById('poolModal').classList.add('open');
    document.body.style.overflow = 'hidden';
}
function closePoolModal() {
    document.getElementById('poolModal').classList.remove('open');
    document.body.style.overflow = '';
}
document.addEventListener('keydown', function(e) {
    if (e.key === 'Escape') closePoolModal();
});
</script>

<?php include 'includes/footer.php'; ?>
