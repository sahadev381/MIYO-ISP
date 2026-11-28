<?php
include 'config.php';
include 'includes/auth.php';

$page_title = "Welcome";
$active     = "main_dashboard";

/* Stats for welcome page
   branchWhere() returns "1=1" for superadmin or "branch_id = N" for others
   — always safe to use directly in WHERE / AND clauses */
$bwhere = branchWhere();   /* e.g.  "1=1"  or  "branch_id = 2" */

/* Build branch sub-filter for invoice queries (invoices have no branch_id column) */
if (isSuperAdmin()) {
    $invoice_branch = '';   /* no extra filter */
} else {
    $bid = (int)$_SESSION['branch_id'];
    $invoice_branch = " AND username IN (SELECT username FROM customers WHERE branch_id = $bid)";
}

/* Tickets branch condition */
if (isSuperAdmin()) {
    $ticket_branch = '';
} else {
    $bid = (int)$_SESSION['branch_id'];
    $ticket_branch = " AND branch_id = $bid";
}

$total_users   = $conn->query("SELECT COUNT(*) c FROM customers WHERE $bwhere")->fetch_assoc()['c'] ?? 0;
$active_users  = $conn->query("SELECT COUNT(*) c FROM customers WHERE status='active' AND (expiry IS NULL OR expiry > CURDATE()) AND $bwhere")->fetch_assoc()['c'] ?? 0;
/* "Expired" must use the same definition as report/expired_users.php. A bare
   status='expired' test never matches anything: cron_block_expired.php writes
   status='blocked', so this card always read 0.
   Boundary: expired from 00:00 on the expiry date => expiry <= CURDATE(). */
$expired_users = $conn->query("SELECT COUNT(*) c FROM customers WHERE (expiry <= CURDATE() OR status='expired') AND $bwhere")->fetch_assoc()['c'] ?? 0;
$online_users  = $conn->query("SELECT COUNT(*) c FROM radacct WHERE acctstoptime IS NULL")->fetch_assoc()['c'] ?? 0;
$open_tickets  = $conn->query("SELECT COUNT(*) c FROM tickets WHERE status='Open'$ticket_branch")->fetch_assoc()['c'] ?? 0;

$expiring_soon = $conn->query(
    "SELECT COUNT(*) c FROM customers
     WHERE expiry > CURDATE() AND expiry <= DATE_ADD(CURDATE(), INTERVAL 7 DAY)
       AND $bwhere"
)->fetch_assoc()['c'] ?? 0;

/* Revenue today */
$today_revenue = $conn->query(
    "SELECT COALESCE(SUM(amount),0) c FROM invoices
     WHERE DATE(created_at) = CURDATE()$invoice_branch"
)->fetch_assoc()['c'] ?? 0;

/* Month revenue */
$month_revenue = $conn->query(
    "SELECT COALESCE(SUM(amount),0) c FROM invoices
     WHERE MONTH(created_at) = MONTH(CURDATE())
       AND YEAR(created_at)  = YEAR(CURDATE())$invoice_branch"
)->fetch_assoc()['c'] ?? 0;

/* Greeting */
$hour = (int)date('H');
$greeting = $hour < 12 ? 'Good Morning' : ($hour < 17 ? 'Good Afternoon' : 'Good Evening');
$uname    = htmlspecialchars($_SESSION['username'] ?? 'Admin');
$role     = ucfirst($_SESSION['role'] ?? '');

include 'includes/header.php';
include 'includes/sidebar.php';
include 'includes/topbar.php';
?>

<style>
.welcome-wrap { padding:10px 0 30px; }

/* Hero */
.welcome-hero {
    background:linear-gradient(135deg, var(--ds-brand-active) 0%, var(--ds-violet) 60%, var(--ds-info) 100%);
    border-radius:18px;
    padding:36px 40px;
    margin-bottom:24px;
    display:flex;
    align-items:center;
    justify-content:space-between;
    gap:24px;
    flex-wrap:wrap;
    position:relative;
    overflow:hidden;
}

.welcome-hero::before {
    content:'';
    position:absolute;
    top:-60px; right:-60px;
    width:300px; height:300px;
    background:rgba(255,255,255,0.07);
    border-radius:50%;
}

.welcome-hero::after {
    content:'';
    position:absolute;
    bottom:-80px; left:30%;
    width:220px; height:220px;
    background:rgba(255,255,255,0.05);
    border-radius:50%;
}

.welcome-hero-text { position:relative; z-index:1; }

.welcome-greeting {
    font-size:13px;
    font-weight:600;
    color:rgba(255,255,255,0.7);
    text-transform:uppercase;
    letter-spacing:1px;
    margin-bottom:6px;
}

.welcome-name {
    font-size:28px;
    font-weight:700;
    color:var(--ds-ink-inverse);
    margin-bottom:8px;
}

.welcome-role {
    display:inline-flex;
    align-items:center;
    gap:6px;
    background:rgba(255,255,255,0.15);
    border-radius:20px;
    padding:4px 14px;
    font-size:12px;
    font-weight:600;
    color:rgba(255,255,255,0.9);
    backdrop-filter:blur(4px);
}

.welcome-hero-actions {
    display:flex;
    gap:10px;
    flex-wrap:wrap;
    position:relative;
    z-index:1;
}

.welcome-btn {
    display:inline-flex;
    align-items:center;
    gap:8px;
    padding:10px 20px;
    border-radius:10px;
    font-size:13px;
    font-weight:600;
    text-decoration:none;
    transition:all 0.2s;
    border:none;
    cursor:pointer;
}

.welcome-btn.primary {
    background:var(--ds-surface);
    color:var(--ds-brand-active);
}

.welcome-btn.primary:hover {
    background:var(--ds-brand-soft);
    color:var(--ds-brand-active);
    transform:translateY(-2px);
    text-decoration:none;
}

.welcome-btn.outline {
    background:rgba(255,255,255,0.15);
    color:var(--ds-ink-inverse);
    border:1.5px solid rgba(255,255,255,0.35);
    backdrop-filter:blur(4px);
}

.welcome-btn.outline:hover {
    background:rgba(255,255,255,0.25);
    color:var(--ds-ink-inverse);
    transform:translateY(-2px);
    text-decoration:none;
}

/* Stat cards */
.welcome-stats {
    display:grid;
    grid-template-columns:repeat(auto-fit, minmax(170px, 1fr));
    gap:14px;
    margin-bottom:24px;
}

.wstat {
    background:var(--ds-surface);
    border:1px solid var(--ds-line);
    border-radius:14px;
    padding:18px;
    display:flex;
    flex-direction:column;
    gap:10px;
    transition:transform 0.2s, box-shadow 0.2s;
    text-decoration:none;
    color:inherit;
}

.wstat:hover {
    transform:translateY(-3px);
    box-shadow:var(--ds-shadow-md);
    text-decoration:none;
    color:inherit;
}

.wstat-top {
    display:flex;
    align-items:center;
    justify-content:space-between;
}

.wstat-icon {
    width:42px; height:42px;
    border-radius:11px;
    display:flex; align-items:center; justify-content:center;
    font-size:18px;
}

.wstat-trend {
    font-size:10px;
    font-weight:700;
    padding:2px 7px;
    border-radius:20px;
}

.wstat-value {
    font-size:28px;
    font-weight:700;
    color:var(--ds-ink);
    line-height:1;
}

.wstat-label {
    font-size:11px;
    font-weight:600;
    color:var(--ds-ink-3);
    text-transform:uppercase;
    letter-spacing:0.5px;
}

/* Bottom grid */
.welcome-grid {
    display:grid;
    grid-template-columns:1fr 1fr;
    gap:18px;
}

.welcome-card {
    background:var(--ds-surface);
    border:1px solid var(--ds-line);
    border-radius:14px;
    overflow:hidden;
}

.welcome-card-head {
    padding:14px 18px;
    border-bottom:1px solid var(--ds-line);
    font-weight:600;
    font-size:13.5px;
    color:var(--ds-ink);
    display:flex;
    align-items:center;
    justify-content:space-between;
}

.welcome-card-head a {
    font-size:11px;
    font-weight:500;
    color:var(--ds-brand);
    text-decoration:none;
}

.welcome-card-head a:hover { text-decoration:underline; }

.welcome-card-body { padding:6px 0; }

/* Quick actions */
.quick-actions {
    display:grid;
    grid-template-columns:1fr 1fr;
    gap:10px;
    padding:14px;
}

.qa-btn {
    display:flex;
    align-items:center;
    gap:10px;
    padding:12px 14px;
    border-radius:10px;
    text-decoration:none;
    font-size:12.5px;
    font-weight:600;
    border:1.5px solid var(--ds-line);
    background:var(--ds-surface);
    color:var(--ds-ink);
    transition:all 0.18s;
}

.qa-btn:hover {
    text-decoration:none;
    transform:translateY(-2px);
    box-shadow:var(--ds-shadow-sm);
}

.qa-btn i { font-size:16px; }

/* Recent row */
.recent-row {
    display:flex;
    align-items:center;
    gap:12px;
    padding:10px 18px;
    border-bottom:1px solid var(--ds-line);
    font-size:12.5px;
    transition:background 0.12s;
}

.recent-row:last-child { border-bottom:none; }
.recent-row:hover { background:var(--ds-table-hover); }

.recent-avatar {
    width:32px; height:32px;
    border-radius:8px;
    display:flex; align-items:center; justify-content:center;
    font-size:12px; font-weight:700; color:var(--ds-ink-inverse);
    flex-shrink:0;
    background:linear-gradient(135deg, var(--ds-accent), var(--ds-violet));
}

.recent-info { flex:1; min-width:0; }
.recent-name { font-weight:600; color:var(--ds-ink); white-space:nowrap; overflow:hidden; text-overflow:ellipsis; }
.recent-meta { font-size:11px; color:var(--ds-ink-3); }

@media (max-width: 768px) {
    .welcome-grid { grid-template-columns:1fr; }
    .welcome-hero { padding:24px 20px; }
    .welcome-name { font-size:22px; }
    .welcome-stats { grid-template-columns:repeat(2, 1fr); }
}
</style>

<div class="main" role="main">
<div class="welcome-wrap">

<!-- ── Hero ── -->
<div class="welcome-hero">
    <div class="welcome-hero-text">
        <div class="welcome-greeting"><i class="fa fa-sun" style="margin-right:5px;"></i><?= $greeting ?></div>
        <div class="welcome-name"><?= $uname ?> 👋</div>
        <div class="welcome-role">
            <i class="fa fa-shield-halved"></i>
            <?= $role ?>
            <?php if (!isSuperAdmin() && $_SESSION['branch_id']): ?>
            &nbsp;·&nbsp;
            <?php
            $br = $conn->query("SELECT name FROM branches WHERE id=" . (int)$_SESSION['branch_id'])->fetch_assoc();
            echo htmlspecialchars($br['name'] ?? 'Branch');
            ?>
            <?php else: ?>
            &nbsp;·&nbsp; All Branches
            <?php endif; ?>
        </div>
        <div style="margin-top:10px;font-size:12px;color:rgba(255,255,255,0.6);">
            <i class="fa fa-calendar" style="margin-right:5px;"></i>
            <?= date('l, d F Y') ?>
            &nbsp;&nbsp;
            <i class="fa fa-clock" style="margin-right:5px;"></i>
            <span id="liveClock"><?= date('H:i:s') ?></span>
        </div>
    </div>
    <div class="welcome-hero-actions">
        <?php if (canView('customers')): ?>
        <a href="users.php" class="welcome-btn primary">
            <i class="fa fa-users"></i> View Customers
        </a>
        <?php endif; ?>
        <a href="dashboard.php" class="welcome-btn outline">
            <i class="fa fa-gauge-high"></i> Dashboard
        </a>
    </div>
</div>

<!-- ── Stats ── -->
<div class="welcome-stats">

    <a href="users.php" class="wstat">
        <div class="wstat-top">
            <div class="wstat-icon" style="background:var(--ds-brand-soft);color:var(--ds-brand-active);">
                <i class="fa fa-users"></i>
            </div>
            <span class="wstat-trend" style="background:var(--ds-brand-soft);color:var(--ds-brand-active);">Total</span>
        </div>
        <div class="wstat-value"><?= number_format($total_users) ?></div>
        <div class="wstat-label">Total Customers</div>
    </a>

    <a href="users.php?filter_status=active" class="wstat">
        <div class="wstat-top">
            <div class="wstat-icon" style="background:var(--ds-success-soft);color:var(--ds-success);">
                <i class="fa fa-circle-check"></i>
            </div>
            <span class="wstat-trend" style="background:var(--ds-success-soft);color:var(--ds-success);">Active</span>
        </div>
        <div class="wstat-value"><?= number_format($active_users) ?></div>
        <div class="wstat-label">Active Accounts</div>
    </a>

    <a href="online.php" class="wstat">
        <div class="wstat-top">
            <div class="wstat-icon" style="background:var(--ds-info-soft);color:var(--ds-info);">
                <i class="fa fa-signal"></i>
            </div>
            <span class="wstat-trend" style="background:var(--ds-info-soft);color:var(--ds-info);">Now</span>
        </div>
        <div class="wstat-value" style="color:var(--ds-info);"><?= number_format($online_users) ?></div>
        <div class="wstat-label">Online Now</div>
    </a>

    <a href="users.php?filter_status=expired" class="wstat">
        <div class="wstat-top">
            <div class="wstat-icon" style="background:var(--ds-danger-soft);color:var(--ds-danger);">
                <i class="fa fa-user-xmark"></i>
            </div>
            <span class="wstat-trend" style="background:var(--ds-danger-soft);color:var(--ds-danger);">Expired</span>
        </div>
        <div class="wstat-value" style="color:var(--ds-danger);"><?= number_format($expired_users) ?></div>
        <div class="wstat-label">Expired Accounts</div>
    </a>

    <a href="tickets.php" class="wstat">
        <div class="wstat-top">
            <div class="wstat-icon" style="background:var(--ds-warning-soft);color:var(--ds-warning);">
                <i class="fa fa-headset"></i>
            </div>
            <span class="wstat-trend" style="background:var(--ds-warning-soft);color:var(--ds-warning);">Open</span>
        </div>
        <div class="wstat-value" style="color:var(--ds-warning);"><?= number_format($open_tickets) ?></div>
        <div class="wstat-label">Open Tickets</div>
    </a>

    <div class="wstat">
        <div class="wstat-top">
            <div class="wstat-icon" style="background:var(--ds-warning-soft);color:var(--ds-warning);">
                <i class="fa fa-clock"></i>
            </div>
            <span class="wstat-trend" style="background:var(--ds-warning-soft);color:var(--ds-warning);">Soon</span>
        </div>
        <div class="wstat-value" style="color:var(--ds-warning);"><?= number_format($expiring_soon) ?></div>
        <div class="wstat-label">Expiring in 7 Days</div>
    </div>

    <div class="wstat">
        <div class="wstat-top">
            <div class="wstat-icon" style="background:var(--ds-success-soft);color:var(--ds-success);">
                <i class="fa fa-money-bill-wave"></i>
            </div>
            <span class="wstat-trend" style="background:var(--ds-success-soft);color:var(--ds-success);">Today</span>
        </div>
        <div class="wstat-value" style="font-size:20px;">Rs <?= number_format($today_revenue) ?></div>
        <div class="wstat-label">Today's Revenue</div>
    </div>

    <div class="wstat">
        <div class="wstat-top">
            <div class="wstat-icon" style="background:var(--ds-violet-soft);color:var(--ds-violet);">
                <i class="fa fa-chart-line"></i>
            </div>
            <span class="wstat-trend" style="background:var(--ds-violet-soft);color:var(--ds-violet);">Month</span>
        </div>
        <div class="wstat-value" style="font-size:20px;">Rs <?= number_format($month_revenue) ?></div>
        <div class="wstat-label">Month Revenue</div>
    </div>

</div>

<!-- ── Bottom grid ── -->
<div class="welcome-grid">

    <!-- Quick actions -->
    <div class="welcome-card">
        <div class="welcome-card-head">
            <span><i class="fa fa-bolt" style="color:var(--ds-warning);margin-right:7px;"></i> Quick Actions</span>
        </div>
        <div class="quick-actions">
            <?php if (canEdit('customers')): ?>
            <a href="user_add.php" class="qa-btn">
                <i class="fa fa-user-plus" style="color:var(--ds-brand);"></i> Add Customer
            </a>
            <?php endif; ?>
            <?php if (canView('tickets')): ?>
            <a href="tickets.php" class="qa-btn">
                <i class="fa fa-headset" style="color:var(--ds-danger);"></i> Open Tickets
            </a>
            <?php endif; ?>
            <?php if (canView('online')): ?>
            <a href="online.php" class="qa-btn">
                <i class="fa fa-signal" style="color:var(--ds-info);"></i> Online Users
            </a>
            <?php endif; ?>
          
  <?php if (canView('financial')): ?>
            <a href="financial.php" class="qa-btn">
                <i class="fa fa-credit-card" style="color:var(--ds-success);"></i> Finances
            </a>
            <?php endif; ?>
          
            <?php if (canView('reports')): ?>
            <a href="report/expiring_users.php" class="qa-btn">
                <i class="fa fa-clock" style="color:var(--ds-warning);"></i> Expiring Users
            </a>
            <?php endif; ?>
                            </div>
    </div>

    <!-- Recent customers -->
    <div class="welcome-card">
        <div class="welcome-card-head">
            <span><i class="fa fa-user-clock" style="color:var(--ds-accent);margin-right:7px;"></i> Recently Added</span>
            <a href="users.php">View All →</a>
        </div>
        <div class="welcome-card-body">
        <?php
        $bwhere2 = branchWhere('c');
        $recent = $conn->query("
            SELECT c.username, c.full_name, c.status, c.created_at,
                   p.name AS plan_name
            FROM customers c
            LEFT JOIN plans p ON c.plan_id = p.id
            WHERE $bwhere2
            ORDER BY c.created_at DESC
            LIMIT 7
        ");
        if ($recent && $recent->num_rows > 0):
            while ($rc = $recent->fetch_assoc()):
                $init = strtoupper(substr($rc['full_name'] ?: $rc['username'], 0, 1));
                $is_active = $rc['status'] === 'active';
        ?>
        <a href="user_view.php?user=<?= urlencode($rc['username']) ?>" class="recent-row" style="text-decoration:none;">
            <div class="recent-avatar"><?= $init ?></div>
            <div class="recent-info">
                <div class="recent-name"><?= htmlspecialchars($rc['full_name'] ?: $rc['username']) ?></div>
                <div class="recent-meta">
                    @<?= htmlspecialchars($rc['username']) ?>
                    <?php if ($rc['plan_name']): ?>
                    · <?= htmlspecialchars($rc['plan_name']) ?>
                    <?php endif; ?>
                </div>
            </div>
            <div>
                <?php if ($is_active): ?>
                <span style="background:var(--ds-success-soft);color:var(--ds-success);padding:2px 8px;border-radius:20px;font-size:10px;font-weight:700;">Active</span>
                <?php else: ?>
                <span style="background:var(--ds-danger-soft);color:var(--ds-danger);padding:2px 8px;border-radius:20px;font-size:10px;font-weight:700;">Expired</span>
                <?php endif; ?>
            </div>
        </a>
        <?php endwhile;
        else: ?>
        <div style="text-align:center;padding:30px;color:var(--text-muted);font-size:13px;">
            <i class="fa fa-users" style="font-size:28px;display:block;margin-bottom:8px;color:var(--ds-line-strong);"></i>
            No customers yet
        </div>
        <?php endif; ?>
        </div>
    </div>

</div>

</div><!-- /welcome-wrap -->
</div><!-- /main -->

<?php include 'includes/footer.php'; ?>

<script>
/* Live clock */
(function () {
    function tick() {
        var el = document.getElementById('liveClock');
        if (!el) return;
        var now = new Date();
        el.textContent =
            String(now.getHours()).padStart(2,'0') + ':' +
            String(now.getMinutes()).padStart(2,'0') + ':' +
            String(now.getSeconds()).padStart(2,'0');
    }
    setInterval(tick, 1000);
})();
</script>
