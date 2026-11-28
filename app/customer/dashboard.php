<?php
$page_title = 'Dashboard';
include '../user-config.php';
include '../includes/customer.php';
include '../includes/user-header.php';

$cid      = (int)$_SESSION['customer_id'];
$customer = $conn->query("
    SELECT c.*,p.name plan_name,p.speed,p.price,p.validity plan_days,b.name branch_name
    FROM customers c
    LEFT JOIN plans p ON c.plan_id=p.id
    LEFT JOIN branches b ON c.branch_id=b.id
    WHERE c.id=$cid
")->fetch_assoc();

$username   = $customer['username'];
$expiry_ts  = $customer['expiry'] ? strtotime($customer['expiry']) : 0;
$today_ts   = strtotime(date('Y-m-d'));
$days_left  = $expiry_ts ? (int)ceil(($expiry_ts - $today_ts) / 86400) : 0;
$plan_days  = (int)($customer['plan_days'] ?? 30);
$exp_pct    = $plan_days > 0 ? min(100, max(0, round($days_left / $plan_days * 100))) : 0;
$exp_class  = $days_left > 10 ? 'exp-good' : ($days_left > 3 ? 'exp-warn' : 'exp-danger');

/* Connection status */
$session = $conn->query("SELECT framedipaddress,acctstarttime FROM radacct WHERE username='".
    $conn->real_escape_string($username)."' AND acctstoptime IS NULL LIMIT 1")->fetch_assoc();
$is_online = !empty($session);

/* Last invoice */
$last_inv = $conn->query("SELECT * FROM invoices WHERE username='".$conn->real_escape_string($username)."' ORDER BY id DESC LIMIT 1")->fetch_assoc();

/* Open tickets */
$open_tickets = (int)$conn->query("SELECT COUNT(*) c FROM tickets WHERE customer_id=$cid AND status='Open'")->fetch_assoc()['c'];

/* Usage this month */
$usage = $conn->query("SELECT
    ROUND(COALESCE(SUM(acctoutputoctets),0)/1073741824,2) dl_gb,
    ROUND(COALESCE(SUM(acctinputoctets),0)/1073741824,2) ul_gb,
    COUNT(*) sessions
    FROM radacct WHERE username='".$conn->real_escape_string($username)."'
    AND MONTH(acctstarttime)=MONTH(NOW()) AND YEAR(acctstarttime)=YEAR(NOW())
")->fetch_assoc();

/* Grace state */
$grace_row   = $conn->query("SELECT grace_used,grace_days_given,grace_given_at FROM customers WHERE id=$cid LIMIT 1")->fetch_assoc();
$grace_given = (int)($grace_row['grace_used'] ?? 0);
$grace_days  = (int)($grace_row['grace_days_given'] ?? 0);
?>

<div class="cp-page-header">
    <h2>Welcome back, <?= htmlspecialchars($customer['full_name'] ?: $username) ?> 👋</h2>
    <p><?= date('l, d F Y') ?> &nbsp;·&nbsp; <?= htmlspecialchars($customer['branch_name'] ?? '') ?></p>
</div>

<!-- Stat chips -->
<div class="cp-stat-grid">
    <div class="cp-stat">
        <div class="cp-stat-icon" style="background:<?= $is_online?'var(--ds-success-soft)':'var(--ds-surface-2)' ?>;color:<?= $is_online?'var(--ds-success)':'var(--ds-ink-3)' ?>;">
            <i class="fa fa-<?= $is_online?'signal':'circle-dot' ?>"></i>
        </div>
        <div>
            <div class="cp-stat-val" style="color:<?= $is_online?'var(--ds-success)':'var(--ds-ink-3)' ?>;"><?= $is_online?'Online':'Offline' ?></div>
            <div class="cp-stat-lbl">Connection</div>
        </div>
    </div>
    <div class="cp-stat">
        <div class="cp-stat-icon" style="background:<?= $days_left>7?'var(--ds-success-soft)':($days_left>3?'var(--ds-warning-soft)':'var(--ds-danger-soft)') ?>;color:<?= $days_left>7?'var(--ds-success)':($days_left>3?'var(--ds-warning)':'var(--ds-danger)') ?>;">
            <i class="fa fa-calendar-days"></i>
        </div>
        <div>
            <div class="cp-stat-val" style="color:<?= $days_left>7?'var(--ds-success)':($days_left>3?'var(--ds-warning)':'var(--ds-danger)') ?>;">
                <?= $days_left > 0 ? $days_left.'d' : 'Exp.' ?>
            </div>
            <div class="cp-stat-lbl">Days Left</div>
        </div>
    </div>
    <div class="cp-stat">
        <div class="cp-stat-icon" style="background:var(--ds-brand-soft);color:var(--ds-brand-active);">
            <i class="fa fa-arrow-down"></i>
        </div>
        <div>
            <div class="cp-stat-val"><?= $usage['dl_gb'] ?? 0 ?> GB</div>
            <div class="cp-stat-lbl">DL This Month</div>
        </div>
    </div>
    <div class="cp-stat">
        <div class="cp-stat-icon" style="background:var(--ds-success-soft);color:var(--ds-success);">
            <i class="fa fa-arrow-up"></i>
        </div>
        <div>
            <div class="cp-stat-val"><?= $usage['ul_gb'] ?? 0 ?> GB</div>
            <div class="cp-stat-lbl">UL This Month</div>
        </div>
    </div>
    <div class="cp-stat">
        <div class="cp-stat-icon" style="background:var(--ds-violet-soft);color:var(--ds-violet);">
            <i class="fa fa-headset"></i>
        </div>
        <div>
            <div class="cp-stat-val"><?= $open_tickets ?></div>
            <div class="cp-stat-lbl">Open Tickets</div>
        </div>
    </div>
    <div class="cp-stat">
        <div class="cp-stat-icon" style="background:var(--ds-warning-soft);color:var(--ds-warning);">
            <i class="fa fa-wallet"></i>
        </div>
        <div>
            <div class="cp-stat-val">Rs <?= number_format($customer['wallet'] ?? 0) ?></div>
            <div class="cp-stat-lbl">Wallet</div>
        </div>
    </div>
</div>

<div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(300px,1fr));gap:16px;margin-bottom:16px;">

<!-- Plan & Connection -->
<div class="cp-card">
    <div class="cp-card-head" style="border-left:4px solid var(--ds-brand);">
        <span><i class="fa fa-wifi" style="color:var(--ds-brand);"></i> Plan & Connection</span>
        <span class="cp-badge <?= $is_online?'cb-green':'cb-gray' ?>">
            <i class="fa fa-circle" style="font-size:7px;"></i> <?= $is_online?'Online':'Offline' ?>
        </span>
    </div>
    <div class="cp-info-row">
        <span class="cp-info-lbl"><i class="fa fa-list-check"></i> Plan</span>
        <span class="cp-info-val"><strong><?= htmlspecialchars($customer['plan_name'] ?? '—') ?></strong></span>
    </div>
    <div class="cp-info-row">
        <span class="cp-info-lbl"><i class="fa fa-gauge-high"></i> Speed</span>
        <span class="cp-info-val" style="color:var(--ds-success);font-weight:700;"><?= htmlspecialchars($customer['speed'] ?? '—') ?></span>
    </div>
    <div class="cp-info-row">
        <span class="cp-info-lbl"><i class="fa fa-calendar-days"></i> Expiry</span>
        <span class="cp-info-val" style="color:<?= $days_left>7?'var(--ds-success)':($days_left>3?'var(--ds-warning)':'var(--ds-danger)') ?>;">
            <?= htmlspecialchars($customer['expiry'] ?? '—') ?>
            <?php if ($grace_given && $grace_days > 0): ?>
            <span class="cp-badge cb-amber" style="margin-left:6px;">
                <i class="fa fa-clock" style="font-size:8px;"></i> +<?= $grace_days ?>d grace
            </span>
            <?php endif; ?>
        </span>
    </div>
    <div class="cp-info-row">
        <span class="cp-info-lbl"><i class="fa fa-tag"></i> Price</span>
        <span class="cp-info-val">Rs <?= number_format($customer['price'] ?? 0) ?>/month</span>
    </div>
    <?php if ($is_online && $session['framedipaddress']): ?>
    <div class="cp-info-row">
        <span class="cp-info-lbl"><i class="fa fa-globe"></i> IP Address</span>
        <span class="cp-info-val"><code style="background:color-mix(in srgb, var(--ds-brand) 8%, transparent);color:var(--ds-brand);padding:1px 7px;border-radius:5px;font-size:12px;"><?= htmlspecialchars($session['framedipaddress']) ?></code></span>
    </div>
    <?php endif; ?>
    <!-- Expiry progress bar -->
    <div style="padding:12px 18px;">
        <div style="display:flex;justify-content:space-between;font-size:11.5px;color:var(--text-muted);margin-bottom:5px;">
            <span>Plan validity</span>
            <span><?= $days_left > 0 ? $days_left.' days left' : 'Expired' ?></span>
        </div>
        <div class="cp-progress">
            <div class="cp-progress-bar <?= $exp_class ?>" style="width:<?= $exp_pct ?>%;"></div>
        </div>
    </div>
</div>

<!-- Account Info -->
<div class="cp-card">
    <div class="cp-card-head" style="border-left:4px solid var(--ds-success);">
        <span><i class="fa fa-user" style="color:var(--ds-success);"></i> Account Info</span>
        <span class="cp-badge <?= $customer['status']==='active'?'cb-green':'cb-red' ?>">
            <?= ucfirst($customer['status'] ?? 'unknown') ?>
        </span>
    </div>
    <div class="cp-info-row">
        <span class="cp-info-lbl"><i class="fa fa-at"></i> Username</span>
        <span class="cp-info-val"><?= htmlspecialchars($username) ?></span>
    </div>
    <div class="cp-info-row">
        <span class="cp-info-lbl"><i class="fa fa-person"></i> Full Name</span>
        <span class="cp-info-val"><?= htmlspecialchars($customer['full_name'] ?? '—') ?></span>
    </div>
    <div class="cp-info-row">
        <span class="cp-info-lbl"><i class="fa fa-phone"></i> Phone</span>
        <span class="cp-info-val"><?= htmlspecialchars($customer['phone'] ?? '—') ?></span>
    </div>
    <div class="cp-info-row">
        <span class="cp-info-lbl"><i class="fa fa-envelope"></i> Email</span>
        <span class="cp-info-val"><?= htmlspecialchars($customer['email'] ?? '—') ?></span>
    </div>
    <div class="cp-info-row">
        <span class="cp-info-lbl"><i class="fa fa-location-dot"></i> Address</span>
        <span class="cp-info-val" style="font-size:12.5px;"><?= htmlspecialchars($customer['address'] ?? '—') ?></span>
    </div>
    <div class="cp-info-row">
        <span class="cp-info-lbl"><i class="fa fa-sitemap"></i> Branch</span>
        <span class="cp-info-val"><?= htmlspecialchars($customer['branch_name'] ?? '—') ?></span>
    </div>
    <div style="padding:14px 18px;border-top:1px solid var(--border);">
        <a href="profile.php" class="cp-btn cp-btn-gray cp-btn-sm" style="margin-right:8px;">
            <i class="fa fa-pen"></i> Edit Profile
        </a>
        <a href="change_password.php" class="cp-btn cp-btn-gray cp-btn-sm">
            <i class="fa fa-key"></i> Change Password
        </a>
    </div>
</div>

<?php /* Contact details from Settings → System Configuration. Rendered only
         when the office has filled them in — an empty card is noise. They
         used to be saved and never shown anywhere. */ ?>
<?php if (trim($GLOBALS['__ISP_SETTINGS']['support_phone'] ?? '') !== '' || trim($GLOBALS['__ISP_SETTINGS']['support_email'] ?? '') !== ''): ?>
<!-- Contact Us -->
<div class="cp-card">
    <div class="cp-card-head" style="border-left:4px solid var(--ds-warning);">
        <span><i class="fa fa-headset" style="color:var(--ds-warning);"></i> Contact Us</span>
    </div>
    <?php $sup_ph = trim($GLOBALS['__ISP_SETTINGS']['support_phone'] ?? ''); ?>
    <?php $sup_em = trim($GLOBALS['__ISP_SETTINGS']['support_email'] ?? ''); ?>
    <?php if ($sup_ph !== ''): ?>
    <div class="cp-info-row">
        <span class="cp-info-lbl"><i class="fa fa-phone"></i> Phone</span>
        <span class="cp-info-val"><a href="tel:<?= htmlspecialchars($sup_ph) ?>" style="color:var(--ds-link);font-weight:600;"><?= htmlspecialchars($sup_ph) ?></a></span>
    </div>
    <?php endif; ?>
    <?php if ($sup_em !== ''): ?>
    <div class="cp-info-row">
        <span class="cp-info-lbl"><i class="fa fa-envelope"></i> Email</span>
        <span class="cp-info-val"><a href="mailto:<?= htmlspecialchars($sup_em) ?>" style="color:var(--ds-link);font-weight:600;"><?= htmlspecialchars($sup_em) ?></a></span>
    </div>
    <?php endif; ?>
    <div class="cp-info-row">
        <span class="cp-info-lbl"><i class="fa fa-ticket"></i> Tickets</span>
        <span class="cp-info-val"><a href="ticket_new.php" style="color:var(--ds-link);font-weight:600;">Open a support ticket</a></span>
    </div>
</div>
<?php endif; ?>

</div><!-- /grid -->

<!-- Last invoice + quick actions -->
<div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(280px,1fr));gap:16px;">

<!-- Last invoice -->
<div class="cp-card">
    <div class="cp-card-head" style="border-left:4px solid var(--ds-violet);">
        <span><i class="fa fa-file-invoice" style="color:var(--ds-violet);"></i> Last Invoice</span>
        <a href="invoices.php" class="cp-badge cb-blue" style="font-size:10px;text-decoration:none;">View All</a>
    </div>
    <?php if ($last_inv): ?>
    <div class="cp-info-row">
        <span class="cp-info-lbl"><i class="fa fa-hashtag"></i> Invoice #</span>
        <span class="cp-info-val"><?= $last_inv['id'] ?></span>
    </div>
    <div class="cp-info-row">
        <span class="cp-info-lbl"><i class="fa fa-money-bill"></i> Amount</span>
        <span class="cp-info-val" style="font-weight:700;color:var(--ds-success);">Rs <?= number_format($last_inv['final_amount'] ?? $last_inv['amount']) ?></span>
    </div>
    <div class="cp-info-row">
        <span class="cp-info-lbl"><i class="fa fa-calendar-days"></i> Months</span>
        <span class="cp-info-val"><?= $last_inv['months'] ?> month<?= $last_inv['months']>1?'s':'' ?></span>
    </div>
    <div class="cp-info-row">
        <span class="cp-info-lbl"><i class="fa fa-circle-dot"></i> Status</span>
        <span class="cp-info-val">
            <span class="cp-badge <?= match($last_inv['status']??''){
                'paid'=>'cb-green','credit'=>'cb-amber',default=>'cb-red'} ?>">
                <?= ucfirst($last_inv['status'] ?? 'N/A') ?>
            </span>
        </span>
    </div>
    <div class="cp-info-row">
        <span class="cp-info-lbl"><i class="fa fa-calendar"></i> Date</span>
        <span class="cp-info-val"><?= date('d M Y', strtotime($last_inv['created_at'])) ?></span>
    </div>
    <?php else: ?>
    <div style="padding:30px;text-align:center;color:var(--text-muted);">
        <i class="fa fa-file-invoice" style="font-size:28px;display:block;margin-bottom:8px;color:var(--ds-line-strong);"></i>
        No invoices yet
    </div>
    <?php endif; ?>
</div>

<!-- Quick Actions -->
<div class="cp-card">
    <div class="cp-card-head" style="border-left:4px solid var(--ds-warning);">
        <span><i class="fa fa-bolt" style="color:var(--ds-warning);"></i> Quick Actions</span>
    </div>
    <div style="padding:14px;display:grid;grid-template-columns:1fr 1fr;gap:10px;">
        <a href="renew.php" class="cp-btn cp-btn-green" style="justify-content:center;">
            <i class="fa fa-rotate-right"></i> Renew Plan
        </a>
        <a href="plan.php" class="cp-btn cp-btn-gray" style="justify-content:center;">
            <i class="fa fa-arrows-rotate"></i> Change Plan
        </a>
        <a href="ticket_new.php" class="cp-btn cp-btn-primary" style="justify-content:center;">
            <i class="fa fa-headset"></i> New Ticket
        </a>
        <a href="usage.php" class="cp-btn cp-btn-gray" style="justify-content:center;">
            <i class="fa fa-chart-bar"></i> My Usage
        </a>
        <a href="invoices.php" class="cp-btn cp-btn-gray" style="justify-content:center;">
            <i class="fa fa-file-invoice"></i> Invoices
        </a>
        <a href="profile.php" class="cp-btn cp-btn-gray" style="justify-content:center;">
            <i class="fa fa-user-gear"></i> Profile
        </a>
        <a href="tickets.php" class="cp-btn cp-btn-gray" style="justify-content:center;<?= $open_tickets?'border-color:var(--ds-danger);color:var(--ds-danger);':'' ?>">
            <i class="fa fa-ticket"></i> Tickets
            <?php if ($open_tickets): ?><span style="background:var(--ds-danger);color:var(--ds-ink-inverse);border-radius:20px;padding:0 5px;font-size:10px;"><?= $open_tickets ?></span><?php endif; ?>
        </a>
        <a href="change_password.php" class="cp-btn cp-btn-gray" style="justify-content:center;">
            <i class="fa fa-key"></i> Password
        </a>
    </div>
</div>

</div>

</main></body></html>
