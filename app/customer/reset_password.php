<?php
/* Customer portal: consume a password-reset token and set a new password. */
$page_title = 'Reset Password';
include '../user-config.php';

$token = trim($_GET['token'] ?? $_POST['token'] ?? '');
$error = ''; $done = false;

/* Validate the token (if provided). */
$row = null;
if ($token !== '') {
    $hash = hash('sha256', $token);
    $stmt = $conn->prepare("SELECT prt.id, prt.customer_id, prt.expires_at, prt.used, c.username
                            FROM password_reset_tokens prt
                            JOIN customers c ON c.id = prt.customer_id
                            WHERE prt.token_hash=? LIMIT 1");
    $stmt->bind_param("s", $hash);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    if (!$row || (int)$row['used'] === 1 || strtotime($row['expires_at']) < time()) {
        $row = null;
        $error = 'This reset link is invalid or has expired. Please request a new one.';
    }
}

if (isset($_POST['reset']) && $row) {
    $pw  = $_POST['password']  ?? '';
    $pw2 = $_POST['password2'] ?? '';
    if (strlen($pw) < 6) {
        $error = 'Password must be at least 6 characters.';
    } elseif ($pw !== $pw2) {
        $error = 'The two passwords do not match.';
    } else {
        $hashed = password_hash($pw, PASSWORD_DEFAULT);
        $cid = (int)$row['customer_id'];
        $conn->query("UPDATE customers SET portal_password='$hashed' WHERE id=$cid");
        $conn->query("UPDATE password_reset_tokens SET used=1 WHERE id=" . (int)$row['id']);
        $done = true;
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
        <div style="width:60px;height:60px;border-radius:16px;background:linear-gradient(135deg,var(--ds-brand),var(--ds-violet));display:inline-flex;align-items:center;justify-content:center;font-size:26px;color:#fff;margin-bottom:14px;"><i class="fa fa-lock-open"></i></div>
        <h1 style="font-size:22px;margin:0 0 4px;">Reset Password</h1>
        <p style="color:#94a3b8;font-size:13px;margin:0;">Choose a new password for your portal</p>
    </div>
    <div style="background:rgba(255,255,255,0.06);backdrop-filter:blur(20px);border:1px solid rgba(255,255,255,0.1);border-radius:18px;padding:32px;">
        <?php if ($done): ?>
            <div style="text-align:center;">
                <div style="font-size:48px;color:#86efac;margin-bottom:12px;"><i class="fa fa-circle-check"></i></div>
                <p style="margin:0 0 20px;">Your password has been reset. You can now sign in.</p>
                <a href="login.php" style="display:inline-block;padding:11px 24px;border-radius:10px;background:linear-gradient(135deg,var(--ds-brand),var(--ds-violet));color:var(--ds-brand-ink);font-size:14px;font-weight:700;text-decoration:none;">Sign In</a>
            </div>
        <?php elseif ($error && !$row && $token === ''): ?>
            <div style="text-align:center;color:#94a3b8;">
                <p>No reset token provided.</p>
                <a href="forgot_password.php" style="color:var(--ds-brand);">Request a new link</a>
            </div>
        <?php elseif ($error): ?>
            <div style="background:rgba(239,68,68,0.12);border:1px solid rgba(239,68,68,0.25);color:#fca5a5;padding:10px 14px;border-radius:9px;font-size:13px;margin-bottom:16px;"><i class="fa fa-circle-exclamation"></i> <?= htmlspecialchars($error) ?></div>
            <div style="text-align:center;"><a href="forgot_password.php" style="color:var(--ds-brand);font-size:13px;">Request a new link</a></div>
        <?php elseif ($row): ?>
            <form method="post">
                <input type="hidden" name="token" value="<?= htmlspecialchars($token) ?>">
                <label style="font-size:11.5px;font-weight:600;color:#94a3b8;text-transform:uppercase;letter-spacing:0.5px;display:block;margin-bottom:6px;">New Password</label>
                <div style="position:relative;margin-bottom:16px;">
                    <i class="fa fa-lock" style="position:absolute;left:13px;top:50%;transform:translateY(-50%);color:#94a3b8;font-size:14px;pointer-events:none;"></i>
                    <input type="password" name="password" required minlength="6" autocomplete="new-password"
                        style="width:100%;padding:11px 14px 11px 40px;border-radius:10px;border:1.5px solid rgba(255,255,255,0.1);background:rgba(255,255,255,0.08);color:#f1f5f9;font-size:13.5px;font-family:inherit;outline:none;">
                </div>
                <label style="font-size:11.5px;font-weight:600;color:#94a3b8;text-transform:uppercase;letter-spacing:0.5px;display:block;margin-bottom:6px;">Confirm Password</label>
                <div style="position:relative;margin-bottom:16px;">
                    <i class="fa fa-lock" style="position:absolute;left:13px;top:50%;transform:translateY(-50%);color:#94a3b8;font-size:14px;pointer-events:none;"></i>
                    <input type="password" name="password2" required minlength="6" autocomplete="new-password"
                        style="width:100%;padding:11px 14px 11px 40px;border-radius:10px;border:1.5px solid rgba(255,255,255,0.1);background:rgba(255,255,255,0.08);color:#f1f5f9;font-size:13.5px;font-family:inherit;outline:none;">
                </div>
                <button type="submit" name="reset" style="width:100%;padding:12px;border:none;border-radius:10px;background:linear-gradient(135deg,var(--ds-brand),var(--ds-violet));color:var(--ds-brand-ink);font-size:14px;font-weight:700;cursor:pointer;font-family:inherit;">
                    <i class="fa fa-check"></i> Set New Password
                </button>
            </form>
        <?php endif; ?>
    </div>
    <div style="text-align:center;margin-top:20px;font-size:12px;color:#94a3b8;">
        <a href="login.php" style="color:#94a3b8;text-decoration:none;"><i class="fa fa-arrow-left"></i> Back to login</a>
    </div>
</div>
</body>
</html>