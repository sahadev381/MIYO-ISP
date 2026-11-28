<?php
$page_title = 'My Profile';
include '../user-config.php';
require_once dirname(__DIR__) . '/includes/csrf.php';
csrf_verify();
include '../includes/customer.php';
include '../includes/user-header.php';

$cid = (int)$_SESSION['customer_id'];
$c   = $conn->query("SELECT c.*,p.name plan_name,p.speed FROM customers c LEFT JOIN plans p ON c.plan_id=p.id WHERE c.id=$cid")->fetch_assoc();

$msg = ''; $msg_type = '';

if (isset($_POST['save'])) {
    $phone   = $conn->real_escape_string(trim($_POST['phone']   ?? ''));
    $email   = $conn->real_escape_string(trim($_POST['email']   ?? ''));
    $address = $conn->real_escape_string(trim($_POST['address'] ?? ''));

    $conn->query("UPDATE customers SET phone='$phone',email='$email',address='$address' WHERE id=$cid");
    $msg = 'Profile updated successfully.';
    $msg_type = 'success';
    $c['phone'] = $phone; $c['email'] = $email; $c['address'] = $address;
}
?>
<div class="cp-page-header">
    <h2><i class="fa fa-user-gear" style="color:var(--ds-success);margin-right:8px;"></i>My Profile</h2>
    <p>View and update your contact information</p>
</div>

<?php if ($msg): ?>
<div class="cp-alert ca-<?= $msg_type ?>"><i class="fa fa-<?= $msg_type==='success'?'check-circle':'circle-exclamation' ?>"></i> <?= htmlspecialchars($msg) ?></div>
<?php endif; ?>

<div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(300px,1fr));gap:16px;">

<!-- Account read-only -->
<div class="cp-card">
    <div class="cp-card-head" style="border-left:4px solid var(--ds-brand);">
        <span><i class="fa fa-id-card" style="color:var(--ds-brand);"></i> Account Details</span>
    </div>
    <div class="cp-info-row">
        <span class="cp-info-lbl"><i class="fa fa-at"></i> Username</span>
        <span class="cp-info-val"><?= htmlspecialchars($c['username']) ?></span>
    </div>
    <div class="cp-info-row">
        <span class="cp-info-lbl"><i class="fa fa-person"></i> Full Name</span>
        <span class="cp-info-val"><?= htmlspecialchars($c['full_name'] ?? '—') ?></span>
    </div>
    <div class="cp-info-row">
        <span class="cp-info-lbl"><i class="fa fa-wifi"></i> Plan</span>
        <span class="cp-info-val"><?= htmlspecialchars($c['plan_name'] ?? '—') ?> &nbsp;<span style="color:var(--ds-success);font-size:12px;"><?= htmlspecialchars($c['speed'] ?? '') ?></span></span>
    </div>
    <div class="cp-info-row">
        <span class="cp-info-lbl"><i class="fa fa-calendar-days"></i> Expiry</span>
        <span class="cp-info-val" style="color:<?= strtotime($c['expiry']) > time()?'var(--ds-success)':'var(--ds-danger)' ?>;"><?= htmlspecialchars($c['expiry'] ?? '—') ?></span>
    </div>
    <div class="cp-info-row">
        <span class="cp-info-lbl"><i class="fa fa-circle-dot"></i> Status</span>
        <span class="cp-info-val"><span class="cp-badge <?= $c['status']==='active'?'cb-green':'cb-red' ?>"><?= ucfirst($c['status'] ?? '—') ?></span></span>
    </div>
    <div class="cp-info-row">
        <span class="cp-info-lbl"><i class="fa fa-wallet"></i> Wallet</span>
        <span class="cp-info-val" style="font-weight:700;">Rs <?= number_format($c['wallet'] ?? 0) ?></span>
    </div>
</div>

<!-- Editable info -->
<div class="cp-card">
    <div class="cp-card-head" style="border-left:4px solid var(--ds-success);">
        <span><i class="fa fa-pen" style="color:var(--ds-success);"></i> Edit Contact Info</span>
    </div>
    <form method="post" style="padding:18px;">
        <div class="cp-form-group">
            <label class="cp-label"><i class="fa fa-phone" style="margin-right:4px;"></i> Phone Number</label>
            <input type="text" name="phone" class="cp-input" value="<?= htmlspecialchars($c['phone'] ?? '') ?>" placeholder="Your phone number">
        </div>
        <div class="cp-form-group">
            <label class="cp-label"><i class="fa fa-envelope" style="margin-right:4px;"></i> Email Address</label>
            <input type="email" name="email" class="cp-input" value="<?= htmlspecialchars($c['email'] ?? '') ?>" placeholder="your@email.com">
        </div>
        <div class="cp-form-group">
            <label class="cp-label"><i class="fa fa-location-dot" style="margin-right:4px;"></i> Address</label>
            <textarea name="address" class="cp-input" rows="3" placeholder="Your address" style="resize:vertical;"><?= htmlspecialchars($c['address'] ?? '') ?></textarea>
        </div>
        <button type="submit" name="save" class="cp-btn cp-btn-primary">
            <i class="fa fa-floppy-disk"></i> Save Changes
        </button>
    <?php echo csrf_field(); ?>
</form>
</div>
</div>

</main></body></html>
