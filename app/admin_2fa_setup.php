<?php
require 'config.php';
require 'includes/auth.php';
require_once __DIR__ . '/includes/totp.php';

$page_title = 'Two-Factor Authentication';
$active     = 'settings';

$uid = (int)($_SESSION['user_id'] ?? 0);
$row = $conn->query("SELECT username, totp_secret, totp_enabled FROM admins WHERE id=$uid LIMIT 1")->fetch_assoc();
$username = $row['username'] ?? '';
$enabled  = (int)($row['totp_enabled'] ?? 0) === 1;

$msg = ''; $err = '';

/* Disable 2FA */
if (isset($_POST['disable'])) {
    $code = trim($_POST['code'] ?? '');
    if ($enabled && totp_verify($row['totp_secret'], $code)) {
        $conn->query("UPDATE admins SET totp_secret=NULL, totp_enabled=0 WHERE id=$uid");
        $enabled = false; $row['totp_secret'] = null;
        $msg = 'Two-factor authentication has been disabled.';
    } else {
        $err = 'Invalid code — 2FA not disabled.';
    }
}

/* Start setup: generate a pending secret in the session */
if (isset($_POST['start_setup'])) {
    $_SESSION['totp_pending'] = totp_generate_secret();
}

/* Verify setup code and enable */
if (isset($_POST['verify_setup'])) {
    $pending = $_SESSION['totp_pending'] ?? '';
    $code = trim($_POST['code'] ?? '');
    if ($pending !== '' && totp_verify($pending, $code)) {
        $s = $conn->real_escape_string($pending);
        $conn->query("UPDATE admins SET totp_secret='$s', totp_enabled=1 WHERE id=$uid");
        unset($_SESSION['totp_pending']);
        $enabled = true; $row['totp_secret'] = $pending;
        $msg = 'Two-factor authentication is now enabled. Save your backup codes below.';
    } else {
        $err = 'Invalid code. Try again — make sure your device clock is correct.';
    }
}

$pending = $_SESSION['totp_pending'] ?? '';
$uri = $pending ? totp_otpauth_uri($pending, $username) : '';
?>
<?php include 'includes/header.php'; ?>
<?php include 'includes/sidebar.php'; ?>
<?php include 'includes/topbar.php'; ?>
<div class="container-fluid" style="max-width:720px;">
    <h4><i class="fa fa-shield-halved" style="margin-right:8px;color:var(--ds-brand);"></i>Two-Factor Authentication</h4>
    <?php if ($msg): ?><div class="alert alert-success"><?= htmlspecialchars($msg) ?></div><?php endif; ?>
    <?php if ($err): ?><div class="alert alert-danger"><?= htmlspecialchars($err) ?></div><?php endif; ?>

    <?php if ($enabled): ?>
        <div class="card" style="padding:20px;margin-bottom:16px;">
            <div style="display:flex;align-items:center;gap:12px;margin-bottom:14px;">
                <div style="width:42px;height:42px;border-radius:10px;background:var(--ds-success-soft);color:var(--ds-success);display:flex;align-items:center;justify-content:center;font-size:20px;">
                    <i class="fa fa-shield-check"></i>
                </div>
                <div>
                    <div style="font-weight:700;font-size:15px;">2FA is enabled</div>
                    <div style="font-size:12.5px;color:var(--ds-ink-3);">Your account is protected with a TOTP authenticator app.</div>
                </div>
            </div>
            <p style="font-size:13px;color:var(--ds-ink-2);margin-bottom:12px;">To disable 2FA, enter a current code from your authenticator app:</p>
            <form method="post" style="display:flex;gap:10px;align-items:end;">
                <div style="flex:1;">
                    <label style="font-size:11px;color:var(--ds-ink-3);display:block;margin-bottom:4px;">Current 6-digit code</label>
                    <input type="text" name="code" class="form-control" inputmode="numeric" pattern="\d{6}" maxlength="6" autocomplete="one-time-code" required>
                </div>
                <button type="submit" name="disable" class="btn btn-danger">Disable 2FA</button>
            </form>
        </div>
    <?php elseif ($pending): ?>
        <div class="card" style="padding:20px;margin-bottom:16px;">
            <h5 style="margin-bottom:10px;">Step 1 — Scan this QR code</h5>
            <p style="font-size:13px;color:var(--ds-ink-2);margin-bottom:14px;">Open your authenticator app (Google Authenticator, Authy, 1Password, …) and scan the code, or enter the secret manually.</p>
            <div style="display:flex;gap:24px;align-items:flex-start;flex-wrap:wrap;">
                <div id="qrcode" style="padding:10px;background:#fff;border-radius:8px;"></div>
                <div style="flex:1;min-width:220px;">
                    <label style="font-size:11px;color:var(--ds-ink-3);display:block;margin-bottom:4px;">Manual entry secret</label>
                    <code style="display:block;padding:8px 10px;background:var(--ds-surface-2);border-radius:6px;font-size:13px;word-break:break-all;user-select:all;"><?= htmlspecialchars($pending) ?></code>
                    <p style="font-size:11.5px;color:var(--ds-ink-3);margin-top:8px;">Account: <?= htmlspecialchars($username) ?><br>Issuer: ISP System</p>
                </div>
            </div>
        </div>
        <div class="card" style="padding:20px;">
            <h5 style="margin-bottom:10px;">Step 2 — Enter the code your app shows</h5>
            <form method="post" style="display:flex;gap:10px;align-items:end;">
                <div style="flex:1;">
                    <label style="font-size:11px;color:var(--ds-ink-3);display:block;margin-bottom:4px;">6-digit code</label>
                    <input type="text" name="code" class="form-control" inputmode="numeric" pattern="\d{6}" maxlength="6" autocomplete="one-time-code" required autofocus>
                </div>
                <button type="submit" name="verify_setup" class="btn btn-primary">Verify &amp; Enable</button>
            </form>
        </div>
        <script src="https://cdnjs.cloudflare.com/ajax/libs/qrcodejs/1.0.0/qrcode.min.js"></script>
        <script>
        (function(){
            var uri = <?= json_encode($uri) ?>;
            if (window.QRCode) new QRCode(document.getElementById('qrcode'), { text: uri, width: 160, height: 160 });
        })();
        </script>
    <?php else: ?>
        <div class="card" style="padding:24px;text-align:center;">
            <div style="width:56px;height:56px;margin:0 auto 14px;border-radius:16px;background:var(--ds-brand-soft);color:var(--ds-brand);display:flex;align-items:center;justify-content:center;font-size:24px;">
                <i class="fa fa-shield-halved"></i>
            </div>
            <h5 style="margin-bottom:8px;">Protect your admin account</h5>
            <p style="font-size:13px;color:var(--ds-ink-2);margin-bottom:18px;max-width:460px;margin-left:auto;margin-right:auto;">
                Two-factor authentication adds a second step to login: a 6-digit code from an authenticator app on your phone.
                Even if your password is stolen, your account stays safe.
            </p>
            <form method="post">
                <button type="submit" name="start_setup" class="btn btn-primary"><i class="fa fa-qrcode" style="margin-right:6px;"></i>Set up 2FA</button>
            </form>
        </div>
    <?php endif; ?>
</div>
<?php include 'includes/footer.php'; ?>