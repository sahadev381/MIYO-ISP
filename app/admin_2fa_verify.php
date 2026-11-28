<?php
require 'config.php';
require_once __DIR__ . '/includes/totp.php';

/* Pending 2FA login only. */
if (empty($_SESSION['2fa_pending_id']) || empty($_SESSION['2fa_pending_secret'])) {
    header("Location: /isp-system/index.php");
    exit;
}

$err = '';
if (isset($_POST['verify'])) {
    $code = trim($_POST['code'] ?? '');
    if (totp_verify($_SESSION['2fa_pending_secret'], $code)) {
        /* Promote the pending login into a full session. */
        $_SESSION['user_id']             = (int)$_SESSION['2fa_pending_id'];
        $_SESSION['username']            = $_SESSION['2fa_pending_username'];
        $_SESSION['role']                = $_SESSION['2fa_pending_role'] ?? '';
        $_SESSION['branch_id']           = $_SESSION['2fa_pending_branch'] ?? null;
        $_SESSION['login_time']          = time();
        $_SESSION['sip_ext']             = $_SESSION['2fa_pending_sip'] ?? null;
        $_SESSION['call_center_enabled'] = $_SESSION['2fa_pending_cc'] ?? 0;
        foreach (['2fa_pending_id','2fa_pending_username','2fa_pending_role','2fa_pending_branch','2fa_pending_sip','2fa_pending_cc','2fa_pending_secret'] as $k) unset($_SESSION[$k]);
        header("Location: /isp-system/welcome.php");
        exit;
    } else {
        $err = 'Invalid code. Check your authenticator app and try again.';
    }
}
if (isset($_POST['cancel'])) {
    foreach (['2fa_pending_id','2fa_pending_username','2fa_pending_role','2fa_pending_branch','2fa_pending_sip','2fa_pending_cc','2fa_pending_secret'] as $k) unset($_SESSION[$k]);
    header("Location: /isp-system/index.php");
    exit;
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Two-Factor Verification — ISP System</title>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css">
    <link rel="stylesheet" href="assets/css/ds/tokens.css">
    <link rel="stylesheet" href="assets/css/ds/base.css">
    <link rel="stylesheet" href="assets/css/ds/classic.css?v=2">
</head>
<body style="font-family:var(--ds-font-ui);background:var(--ds-canvas);min-height:100vh;display:flex;align-items:center;justify-content:center;padding:20px;">
<div style="width:100%;max-width:400px;background:var(--ds-surface);border:1px solid var(--ds-line);border-radius:16px;padding:32px;box-shadow:var(--ds-shadow-lg);">
    <div style="text-align:center;margin-bottom:20px;">
        <div style="width:56px;height:56px;margin:0 auto 14px;border-radius:16px;background:var(--ds-brand-soft);color:var(--ds-brand);display:flex;align-items:center;justify-content:center;font-size:24px;">
            <i class="fa fa-shield-halved"></i>
        </div>
        <h2 style="margin:0 0 4px;font-size:20px;">Two-Factor Verification</h2>
        <p style="margin:0;font-size:13px;color:var(--ds-ink-3);">Enter the 6-digit code from your authenticator app for <strong><?= htmlspecialchars($_SESSION['2fa_pending_username'] ?? '') ?></strong>.</p>
    </div>
    <?php if ($err): ?>
        <div style="background:var(--ds-danger-soft);border:1px solid var(--ds-danger-line);color:var(--ds-danger);padding:10px 14px;border-radius:9px;font-size:13px;margin-bottom:16px;">
            <i class="fa fa-circle-exclamation"></i> <?= htmlspecialchars($err) ?>
        </div>
    <?php endif; ?>
    <form method="post" autocomplete="off">
        <label style="font-size:11.5px;font-weight:600;color:var(--ds-ink-2);text-transform:uppercase;letter-spacing:0.5px;display:block;margin-bottom:6px;">6-digit code</label>
        <input type="text" name="code" inputmode="numeric" pattern="\d{6}" maxlength="6" autocomplete="one-time-code" required autofocus
               style="width:100%;height:48px;padding:0 14px;border:1px solid var(--ds-line);border-radius:8px;background:var(--ds-surface);color:var(--ds-ink);font-size:20px;letter-spacing:6px;text-align:center;font-family:inherit;margin-bottom:16px;">
        <div style="display:flex;gap:10px;">
            <button type="submit" name="verify" class="btn btn-primary" style="flex:1;"><i class="fa fa-check"></i> Verify</button>
            <button type="submit" name="cancel" class="btn btn-secondary">Cancel</button>
        </div>
    </form>
</div>
</body>
</html>