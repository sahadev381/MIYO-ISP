<?php

include 'config.php';

/* Page info for include system */
$page_title = "ISP Billing Dashboard";
$active = "dashboard";

/* Auth check */
include 'includes/auth.php';
requireModule('customers');
requireView('customers');

/* Stats — branch-wise for non-superadmin */
$bwhere = branchWhere();
$total_users   = $conn->query("SELECT COUNT(*) c FROM customers WHERE $bwhere")->fetch_assoc()['c'] ?? 0;
/* Expiry boundary (single rule across the app): a customer is expired from
   00:00 on their expiry date, i.e. expiry <= CURDATE(). Mirrors FreeRADIUS
   authorize_reply_query, cron_block_expired.php and users.php. */
$active_users  = $conn->query("SELECT COUNT(*) c FROM customers WHERE status='active' AND (expiry IS NULL OR expiry > CURDATE()) AND $bwhere")->fetch_assoc()['c'] ?? 0;
/* "Expired" must use the same definition as report/expired_users.php. A bare
   status='expired' test never matches anything: cron_block_expired.php writes
   status='blocked', so this card always read 0. */
$expired_users = $conn->query("SELECT COUNT(*) c FROM customers WHERE (expiry <= CURDATE() OR status='expired') AND $bwhere")->fetch_assoc()['c'] ?? 0;
/* "Expiring" used to render $expired_users — a copy/paste slip that made this
   card identical to the Expired one. Match report/expiring_users.php (7 days). */
$expiring_users = $conn->query("SELECT COUNT(*) c FROM customers WHERE expiry > CURDATE() AND expiry <= DATE_ADD(CURDATE(), INTERVAL 7 DAY) AND $bwhere")->fetch_assoc()['c'] ?? 0;
$online_users  = $conn->query("SELECT COUNT(*) c FROM radacct WHERE acctstoptime IS NULL")->fetch_assoc()['c'] ?? 0;
$total_plans   = $conn->query("SELECT COUNT(*) c FROM plans")->fetch_assoc()['c'] ?? 0;
$total_tickets = $conn->query("SELECT COUNT(*) c FROM tickets WHERE status='open'" . branchFilter('', true))->fetch_assoc()['c'] ?? 0;

// FreeRADIUS Service Check
$radius_status = 'Unknown';

exec('systemctl is-active freeradius', $output, $return_var);

if($return_var === 0 && isset($output[0]) && trim($output[0]) == 'active') {
    $radius_status = 'Service OK';
    $radius_class = 'success';
} else {
    $radius_status = 'Service Not Running';
    $radius_class = 'danger';
}

/* Layout includes */
include 'includes/header.php';
include 'includes/sidebar.php';
include 'includes/topbar.php';
?>

<!-- Main Content -->
<div class="main" role="main">
<div class="table-box">
<h2>Customer Dashboard</h2>
<div class="cards" style="margin-bottom: 25px;">
        <div class="card"><div class="card-header" onclick="location.href='users.php'"><div><div class="card-title">Total Customers</div><div class="card-value"><?= number_format($total_users) ?></div></div><div class="card-icon blue"><i class="fa fa-users"></i></div></div></div>
        <div class="card"><div class="card-header" onclick="location.href='users.php?filter_status=active'"><div><div class="card-title">Active Users</div><div class="card-value"><?= number_format($active_users) ?></div></div><div class="card-icon green"><i class="fa fa-user-check"></i></div></div></div>
        <div class="card"><div class="card-header" onclick="location.href='online.php'"><div><div class="card-title">Online Now</div><div class="card-value"><?= number_format($online_users) ?></div></div><div class="card-icon cyan"><i class="fa fa-wifi"></i></div></div></div>
        <div class="card"><div class="card-header" onclick="location.href='report/expired_users.php'"><div><div class="card-title">Expired Users</div><div class="card-value"><?= number_format($expired_users) ?></div></div><div class="card-icon red"><i class="fa fa-user-xmark"></i></div></div></div>
<div class="card"><div class="card-header" onclick="location.href='report/expiring_users.php'"><div><div class="card-title">Expiring Users</div><div class="card-value"><?= number_format($expiring_users) ?></div></div><div class="card-icon orange"><i class="fa fa-clock"></i></div></div></div>

</div>


    <h2 style="margin:25px 0 15px;">Quick Actions</h2>
    <div class="links">
        <?php if (canView('customers')): ?>
        <a href="users.php"><i class="fa fa-users"></i>Customers</a>
        <?php endif; ?>
        <?php if (canEdit('settings')): ?>
        <a href="expire.php"><i class="fa fa-clock"></i>Expired Users</a>
        <?php endif; ?>
        <?php if (canView('plans')): ?>
        <a href="plans.php"><i class="fa fa-wifi"></i>Plans</a>
        <?php endif; ?>
        <?php if (canView('online')): ?>
        <a href="online.php"><i class="fa fa-signal"></i>Online Users</a>
        <?php endif; ?>
        <?php if (canView('tickets')): ?>
        <a href="tickets.php"><i class="fa fa-headset"></i>Support Tickets</a>
        <?php endif; ?>
        <?php if (canView('fup')): ?>
        <a href="fup_status.php"><i class="fa fa-signal"></i>FUP</a>
        <?php endif; ?>
        <?php if (canView('map')): ?>
        <a href="network.php"><i class="fa fa-sitemap"></i>Fiber Map &amp; Topology</a>
        <?php endif; ?>
        <?php if (canAdd('splitters')): ?>
        <a href="splitters.php"><i class="fa fa-sitemap"></i> Add Splitter</a>
        <?php endif; ?>
        <?php if (canAdd('olt')): ?>
        <a href="olt.php"><i class="fa fa-network-wired"></i> Add OLT</a>
        <?php endif; ?>
 </div>

</div>
</div>
<?php include 'includes/footer.php'; ?>
<script>
(function () {
    /* This page has no system-status widgets. Without this guard the poller
       threw "Cannot set properties of null (setting 'innerText')" every 5s. */
    if (!document.getElementById("cpu_bar")) return;

    function setText(id, value) {
        var el = document.getElementById(id);
        if (el) el.innerText = value;
    }
    function setBar(id, pct, label) {
        var el = document.getElementById(id);
        if (!el) return;
        el.style.width = pct + "%";
        el.innerText = (label === undefined) ? (pct + "%") : label;
    }

    function loadSystemStatus() {
        fetch("system_status.php")
            .then(function (r) { return r.json(); })
            .then(function (data) {
                setText("cpu_cores", data.cpu_cores);
                setText("load", data.load[0] + ", " + data.load[1] + ", " + data.load[2]);

                var cpu  = data.cpu_usage.toFixed(1);
                var mem  = data.mem_percent.toFixed(1);
                var swap = data.swap_percent.toFixed(1);
                var disk = data.disk_percent.toFixed(1);

                setBar("cpu_bar", cpu);
                setBar("mem_bar", mem, "Used " + mem + "%");
                setBar("swap_bar", swap, "Used " + swap + "%");
                setBar("disk_bar", disk, "Used " + disk + "%");
            })
            .catch(function () { /* endpoint unavailable — leave the panel as-is */ });
    }

    loadSystemStatus();
    setInterval(loadSystemStatus, 5000);
})();
</script>
