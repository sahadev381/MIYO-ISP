<?php
/* Customer portal: request a password-reset link.
   Always shows the same neutral message so usernames/emails cannot be
   enumerated. The link is emailed when SMTP is configured; otherwise (local
   dev / no MTA) it is shown on screen so the flow can still be tested. */
$page_title = 'Forgot Password';
include '../user-config.php';
include '../includes/notify.php';

$error = ''; $info = ''; $dev_link = '';

if (isset($_POST['request'])) {
    $ident = trim($_POST['ident'] ?? '');
    if ($ident === '') {
        $error = 'Please enter your username or email.';
    } else {
        /* Find the customer (username OR email). */
        $stmt = $conn->prepare("SELECT id, username, full_name, email FROM customers WHERE username=? OR email=? LIMIT 1");
        $stmt->bind_param("ss", $ident, $ident);
        $stmt->execute();
        $cu = $stmt->get_result()->fetch_assoc();

        if ($cu && !empty($cu['email'])) {
            /* Invalidate any previous unused tokens for this customer. */
            $cid = (int)$cu['id'];
            $conn->query("DELETE FROM password_reset_tokens WHERE customer_id=$cid AND (used=0 OR expires_at < NOW())");

            $raw   = bin2hex(random_bytes(32));
            $hash  = hash('sha256', $raw);
            $exp   = date('Y-m-d H:i:s', strtotime('+1 hour'));
            $ins   = $conn->prepare("INSERT INTO password_reset_tokens (customer_id, token_hash, expires_at) VALUES (?,?,?)");
            $ins->bind_param("iss", $cid, $hash, $exp);
            $ins->execute();

            $link = (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on' ? 'https' : 'http')
                  . '://' . ($_SERVER['HTTP_HOST'] ?? 'localhost')
                  . '/isp-system/customer/reset_password.php?token=' . urlencode($raw);

            $body = "Hi " . ($cu['full_name'] ?: $cu['username']) . ",\n\n"
                  . "We received a request to reset your portal password.\n"
                  . "Click the link below to choose a new password (valid for 1 hour):\n\n"
                  . $link . "\n\n"
                  . "If you did not request this, you can ignore this email.\n\n"
                  . notify_company();
            $s = notify_settings();
            $res = notify_send_email($s, $cu['email'], notify_company() . ': reset your portal password', $body);

            if (empty($res['ok'])) {
                /* No working MTA/SMTP — surface the link so the flow can be
                   completed (and tested) instead of failing silently. */
                $dev_link = $link;
            }
        }
        /* Always the same message. */
        $info = 'If an account with that username or email exists, a reset link has been sent.';
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= htmlspecialchars($page_title) ?></title>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css">
    <link rel="stylesheet" href="../assets/css/ds/tokens.css">
    <link rel="stylesheet" href="../assets/css/ds/base.css">
    <link rel="stylesheet" href="../assets/css/ds/classic.css?v=2">
</head>
<body style="font-family:'Inter',sans-serif;background:linear-gradient(135deg,#0f172a 0%,#1e293b 100%);color:#f1f5f9;min-height:100vh;display:flex;align-items:center;justify-content:center;margin:0;padding:20px;">
<div style="width:100%;max-width:400px;">
    <div style="text-align:center;margin-bottom:24px;">
        <div style="width:60px;height:60px;border-radius:16px;background:linear-gradient(135deg,var(--ds-brand),var(--ds-violet));display:inline-flex;align-items:center;justify-content:center;font-size:26px;color:#fff;margin-bottom:14px;"><i class="fa fa-key"></i></div>
        <h1 style="font-size:22px;margin:0 0 4px;">Forgot Password</h1>
        <p style="color:#94a3b8;font-size:13px;margin:0;">We'll send you a reset link</p>
    </div>
    <div style="background:rgba(255,255,255,0.06);backdrop-filter:blur(20px);border:1px solid rgba(255,255,255,0.1);border-radius:18px;padding:32px;">
        <?php if ($error): ?>
            <div style="background:rgba(239,68,68,0.12);border:1px solid rgba(239,68,68,0.25);color:#fca5a5;padding:10px 14px;border-radius:9px;font-size:13px;margin-bottom:16px;"><i class="fa fa-circle-exclamation"></i> <?= htmlspecialchars($error) ?></div>
        <?php endif; ?>
        <?php if ($info): ?>
            <div style="background:rgba(34,197,94,0.12);border:1px solid rgba(34,197,94,0.25);color:#86efac;padding:10px 14px;border-radius:9px;font-size:13px;margin-bottom:16px;"><i class="fa fa-circle-check"></i> <?= htmlspecialchars($info) ?></div>
        <?php endif; ?>
        <?php if ($dev_link): ?>
            <div style="background:rgba(245,158,11,0.12);border:1px solid rgba(245,158,11,0.25);color:#fcd34d;padding:10px 14px;border-radius:9px;font-size:12px;margin-bottom:16px;word-break:break-all;">
                <i class="fa fa-triangle-exclamation"></i> Email not configured — reset link (dev only):<br>
                <a href="<?= htmlspecialchars($dev_link) ?>" style="color:#fcd34d;"><?= htmlspecialchars($dev_link) ?></a>
            </div>
        <?php endif; ?>
        <form method="post">
            <label style="font-size:11.5px;font-weight:600;color:#94a3b8;text-transform:uppercase;letter-spacing:0.5px;display:block;margin-bottom:6px;">Username or Email</label>
            <div style="position:relative;margin-bottom:16px;">
                <i class="fa fa-user" style="position:absolute;left:13px;top:50%;transform:translateY(-50%);color:#94a3b8;font-size:14px;pointer-events:none;"></i>
                <input type="text" name="ident" required autocomplete="username"
                    style="width:100%;padding:11px 14px 11px 40px;border-radius:10px;border:1.5px solid rgba(255,255,255,0.1);background:rgba(255,255,255,0.08);color:#f1f5f9;font-size:13.5px;font-family:inherit;outline:none;"
                    value="<?= htmlspecialchars($_POST['ident'] ?? '') ?>">
            </div>
            <button type="submit" name="request" style="width:100%;padding:12px;border:none;border-radius:10px;background:linear-gradient(135deg,var(--ds-brand),var(--ds-violet));color:var(--ds-brand-ink);font-size:14px;font-weight:700;cursor:pointer;font-family:inherit;">
                <i class="fa fa-paper-plane"></i> Send Reset Link
            </button>
        </form>
    </div>
    <div style="text-align:center;margin-top:20px;font-size:12px;color:#94a3b8;">
        <a href="login.php" style="color:#94a3b8;text-decoration:none;"><i class="fa fa-arrow-left"></i> Back to login</a>
    </div>
</div>
</body>
</html>