<?php
$page_title = 'Change Password';
include '../user-config.php';
require_once dirname(__DIR__) . '/includes/csrf.php';
csrf_verify();
include '../includes/customer.php';
include '../includes/user-header.php';

$cid = (int)$_SESSION['customer_id'];
$msg = ''; $msg_type = '';

if (isset($_POST['save'])) {
    $cur  = $_POST['current_password']  ?? '';
    $new1 = $_POST['new_password']      ?? '';
    $new2 = $_POST['confirm_password']  ?? '';

    $row  = $conn->query("SELECT password FROM customers WHERE id=$cid")->fetch_assoc();

    if (!password_verify($cur, $row['password'] ?? '')) {
        $msg = 'Current password is incorrect.'; $msg_type = 'danger';
    } elseif (strlen($new1) < 6) {
        $msg = 'New password must be at least 6 characters.'; $msg_type = 'danger';
    } elseif ($new1 !== $new2) {
        $msg = 'New passwords do not match.'; $msg_type = 'danger';
    } else {
        $hash = password_hash($new1, PASSWORD_DEFAULT);
        $h    = $conn->real_escape_string($hash);
        $conn->query("UPDATE customers SET password='$h' WHERE id=$cid");
        /* Also update radcheck password */
        $cu  = $conn->query("SELECT username FROM customers WHERE id=$cid")->fetch_assoc();
        $u   = $conn->real_escape_string($cu['username'] ?? '');
        $conn->query("UPDATE radcheck SET value='$h' WHERE username='$u' AND attribute='Cleartext-Password'");
        $msg = 'Password changed successfully!'; $msg_type = 'success';
    }
}
?>
<div class="cp-page-header">
    <h2><i class="fa fa-key" style="color:var(--ds-warning);margin-right:8px;"></i>Change Password</h2>
    <p>Update your account password</p>
</div>

<?php if ($msg): ?><div class="cp-alert ca-<?= $msg_type ?>"><i class="fa fa-<?= $msg_type==='success'?'check-circle':'circle-exclamation' ?>"></i> <?= htmlspecialchars($msg) ?></div><?php endif; ?>

<div style="max-width:420px;">
<div class="cp-card">
    <div class="cp-card-head" style="border-left:4px solid var(--ds-warning);">
        <span><i class="fa fa-lock" style="color:var(--ds-warning);"></i> Set New Password</span>
    </div>
    <form method="post" style="padding:18px;">
        <div class="cp-form-group">
            <label class="cp-label">Current Password</label>
            <input type="password" name="current_password" class="cp-input" placeholder="Enter current password" required autocomplete="current-password">
        </div>
        <div class="cp-form-group">
            <label class="cp-label">New Password</label>
            <input type="password" name="new_password" class="cp-input" placeholder="Minimum 6 characters" required autocomplete="new-password" id="np1">
        </div>
        <div class="cp-form-group">
            <label class="cp-label">Confirm New Password</label>
            <input type="password" name="confirm_password" class="cp-input" placeholder="Repeat new password" required autocomplete="new-password" id="np2"
                oninput="document.getElementById('pwMatch').textContent=this.value&&this.value!==document.getElementById('np1').value?'Passwords do not match':''">
            <div id="pwMatch" style="font-size:11.5px;color:var(--ds-danger);margin-top:4px;"></div>
        </div>
        <button type="submit" name="save" class="cp-btn cp-btn-primary">
            <i class="fa fa-floppy-disk"></i> Update Password
        </button>
    <?php echo csrf_field(); ?>
</form>
</div>
</div>

</main></body></html>
