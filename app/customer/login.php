<?php
session_start();
if (isset($_SESSION['customer_id'])) { header("Location: dashboard.php"); exit; }
include '../user-config.php';

$error = '';

if (isset($_POST['login'])) {
    $u = trim($_POST['username'] ?? '');
    $p = $_POST['password']     ?? '';

    $q = $conn->prepare("
        SELECT id, password, portal_password, portal_enabled
        FROM customers WHERE username=? LIMIT 1
    ");
    $q->bind_param("s", $u);
    $q->execute();
    $res = $q->get_result()->fetch_assoc();

    if (!$res) {
        $error = "Invalid username or password.";
    } elseif ((int)($res['portal_enabled'] ?? 1) === 0) {
        $error = "Portal access is disabled for your account. Please contact support.";
    } else {
        /* Try portal_password first (if set), else fall back to main password */
        $portal_pw = $res['portal_password'] ?? '';
        $main_pw   = $res['password']        ?? '';

        $auth = false;
        if ($portal_pw && password_verify($p, $portal_pw)) {
            $auth = true;
        } elseif (!$portal_pw && $main_pw && hash_equals((string)$main_pw, (string)$p)) {
            /* No portal password set — fallback to main password */
            $auth = true;
        }

        if ($auth) {
            $_SESSION['customer_id'] = $res['id'];
            header("Location: dashboard.php"); exit;
        } else {
            $error = "Invalid username or password.";
        }
    }
}

/* Get system name */
$sys     = $conn->query("SELECT config_value FROM system_config WHERE config_key='company_name' LIMIT 1")->fetch_assoc();
$company = $sys['config_value'] ?? 'ISP Portal';
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= htmlspecialchars($company) ?> — Customer Login</title>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css">
    <!-- The design system, so the login carries the same brand as the admin
         shell and the portal behind it. -->
    <link rel="stylesheet" href="../assets/css/ds/tokens.css">
    <link rel="stylesheet" href="../assets/css/ds/base.css">
    <link rel="stylesheet" href="../assets/css/ds/classic.css?v=2">
    <?php
    require_once __DIR__ . '/../includes/design_system.php';
    if (function_exists('ds_render_custom_css')) {
        echo '<style id="ds-custom">' . ds_render_custom_css() . '</style>';
    }
    ?>
        <style>
    /* ── The customer portal login ───────────────────────────────────────────
       The hero is a full-bleed dark surface, so the text on it cannot come
       from --ds-ink: that is dark in light mode and would vanish. Those
       colours live here, and the accents come from the brand. */
    :root {
        --login-ink:      #f1f5f9;   /* text on the hero        */
        --login-muted:    #94a3b8;   /* labels, icons, hints    */
        --login-danger:   color-mix(in srgb, var(--ds-danger) 40%, #ffffff);
        --login-on-dark:  var(--ds-brand-on-dark);
    }

    *, *::before, *::after { box-sizing:border-box; }
    body {
        font-family:'Inter', sans-serif;
        background:linear-gradient(135deg, #0f172a 0%, color-mix(in srgb, var(--ds-brand) 45%, #0f172a) 60%, #1e293b 100%);
        color:var(--login-ink);
        min-height:100vh; display:flex; align-items:center;
        justify-content:center; margin:0; padding:20px;
    }
    .login-wrap { width:100%; max-width:400px; display:flex; flex-direction:column; gap:0; }
    .login-brand { text-align:center; margin-bottom:24px; }
    .login-brand-icon { width:60px; height:60px; border-radius:16px; background:linear-gradient(135deg, var(--login-on-dark), var(--ds-violet)); display:inline-flex; align-items:center; justify-content:center; font-size:26px; color:var(--ds-brand-ink); margin-bottom:14px; }
    .login-brand h1 { color:var(--login-ink); font-size:22px; margin:0 0 4px; }
    .login-brand p  { color:var(--login-muted); font-size:13px; margin:0; }
    .login-card { background:rgba(255,255,255,0.06); backdrop-filter:blur(20px); border:1px solid rgba(255,255,255,0.1); border-radius:18px; padding:32px; }
    .lbl { font-size:11.5px; font-weight:600; color:var(--login-muted); text-transform:uppercase; letter-spacing:0.5px; display:block; margin-bottom:6px; }
    .inp-wrap { position:relative; margin-bottom:16px; }
    .inp-wrap i.ico { position:absolute; left:13px; top:50%; transform:translateY(-50%); color:var(--login-muted); font-size:14px; pointer-events:none; }

    /* The glass field. The design system styles bare inputs with !important
       so every form in the product matches; here the field is a translucent
       panel on a dark hero, so it has to win that fight back — and it needs
       the type attribute in the selector to outrank the design system's
       `body input[type="text"]`. */
    body .login-card input[type="text"],
    body .login-card input[type="password"] {
        width:100%; padding:11px 14px 11px 40px !important; border-radius:10px !important;
        border:1.5px solid rgba(255,255,255,0.1) !important; background:rgba(255,255,255,0.08) !important;
        color:var(--login-ink) !important; font-size:13.5px !important; font-family:inherit !important;
        outline:none; transition:border-color .18s, box-shadow .18s; }
    body .login-card input::placeholder { color:var(--login-muted) !important; }
    body .login-card input:focus { border-color:var(--login-on-dark) !important; box-shadow:0 0 0 3px color-mix(in srgb, var(--login-on-dark) 22%, transparent) !important; background:rgba(255,255,255,.11) !important; }
    .eye-btn { position:absolute; right:12px; top:50%; transform:translateY(-50%); background:none; border:none; cursor:pointer; color:var(--login-muted); font-size:14px; padding:0; }
    .btn-login { width:100%; padding:12px; border:none; border-radius:10px; background:linear-gradient(135deg, var(--login-on-dark), var(--ds-violet)); color:var(--ds-brand-ink); font-size:14px; font-weight:700; cursor:pointer; font-family:inherit; display:flex; align-items:center; justify-content:center; gap:8px; transition:opacity .2s, transform .15s; margin-top:4px; }
    .btn-login:hover { opacity:.92; transform:translateY(-1px); }
    .error-box { background:color-mix(in srgb, var(--ds-danger) 12%, transparent); border:1px solid color-mix(in srgb, var(--ds-danger) 25%, transparent); color:var(--login-danger); padding:10px 14px; border-radius:9px; font-size:13px; margin-bottom:16px; display:flex; align-items:center; gap:8px; }
    .login-footer { text-align:center; margin-top:20px; font-size:12px; color:var(--login-muted); }
    </style>

</head>
<body>
<div class="login-wrap">
    <div class="login-brand">
        <div class="login-brand-icon"><i class="fa fa-tower-broadcast"></i></div>
        <h1><?= htmlspecialchars($company) ?></h1>
        <p>Customer Self-Service Portal</p>
    </div>
    <div class="login-card">
        <h2 style="color:var(--ds-surface-2);font-size:18px;margin:0 0 20px;text-align:center;"><?= __('Sign In to Your Account') ?></h2>
        <?php if ($error): ?>
        <div class="error-box"><i class="fa fa-circle-exclamation"></i> <?= htmlspecialchars($error) ?></div>
        <?php endif; ?>
        <form method="post" autocomplete="on">
            <label class="lbl"><?= __("Username") ?></label>
            <div class="inp-wrap">
                <i class="fa fa-user ico"></i>
                <input type="text" name="username" placeholder="<?= __("Your username") ?>" required autocomplete="username"
                    value="<?= htmlspecialchars($_POST['username'] ?? '') ?>">
            </div>
            <label class="lbl"><?= __("Password") ?></label>
            <div class="inp-wrap">
                <i class="fa fa-lock ico"></i>
                <input type="password" id="portalPw" name="password" placeholder="<?= __("Your password") ?>" required autocomplete="current-password">
                <button type="button" class="eye-btn" onclick="var el=document.getElementById('portalPw');el.type=el.type==='password'?'text':'password';this.querySelector('i').className=el.type==='password'?'fa fa-eye':'fa fa-eye-slash';">
                    <i class="fa fa-eye"></i>
                </button>
            </div>
            <button type="submit" name="login" class="btn-login">
                <i class="fa fa-right-to-bracket"></i> Sign In
            </button>
        <?php echo csrf_field(); ?>
</form>
    </div>
    <div style="text-align:center;margin-top:14px;font-size:12.5px;">
        <a href="forgot_password.php" style="color:var(--login-muted);text-decoration:none;"><i class="fa fa-key" style="margin-right:4px;"></i>Forgot your password?</a>
    </div>
    <div class="login-footer">&copy; <?= date('Y') ?> <?= htmlspecialchars($company) ?>. All rights reserved.</div>
</div>
</body>
</html>
