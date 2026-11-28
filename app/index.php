<?php
include 'config.php';
include 'includes/security.php';
include 'includes/logger.php';
require_once __DIR__ . '/includes/lang.php';
require_once __DIR__ . '/includes/csrf.php';

$security = new Security($conn);
Logger::setDB($conn);          /* auth_logs writer — used by the Logs > Auth Logs page */
$error = '';
$remainingAttempts = 0;

if (isset($_POST['login'])) {
    csrf_verify();
    $username = trim($_POST['username']);
    $password = $_POST['password'];
    $failedUserId = 0;         /* known admin id for a wrong-password attempt, else 0 */

    // Check if account is locked out
    if ($security->isLockedOut($username)) {
        $error = "Too many failed attempts. Please try again after 15 minutes.";
        Logger::auth(0, $username, 'LOGIN', 'FAILED');
    } else {
        $stmt = $conn->prepare("SELECT id, username, password, role, branch_id, sip_ext, call_center_enabled, totp_secret, totp_enabled FROM admins WHERE username=? LIMIT 1");
        $stmt->bind_param("s", $username);
        $stmt->execute();
        $result = $stmt->get_result();

        if ($result && $result->num_rows === 1) {
            $row = $result->fetch_assoc();
            $failedUserId = (int)$row['id'];
            if (password_verify($password, $row['password'])) {
                // Login successful
                $security->recordLoginAttempt($username, true);
                $security->logActivity($row['id'], $username, 'login', 'Admin login successful');
                Logger::auth((int)$row['id'], $row['username'], 'LOGIN', 'SUCCESS');

                /* 2FA gate: if the admin has TOTP enabled, hold the session
                   in a pending state and ask for the code before granting
                   full access. */
                if ((int)($row['totp_enabled'] ?? 0) === 1 && !empty($row['totp_secret'])) {
                    $_SESSION['2fa_pending_id']       = (int)$row['id'];
                    $_SESSION['2fa_pending_username'] = $row['username'];
                    $_SESSION['2fa_pending_role']     = $row['role'] ?? '';
                    $_SESSION['2fa_pending_branch']   = $row['branch_id'] ?? null;
                    $_SESSION['2fa_pending_sip']      = $row['sip_ext'] ?? null;
                    $_SESSION['2fa_pending_cc']       = $row['call_center_enabled'] ?? 0;
                    $_SESSION['2fa_pending_secret']  = $row['totp_secret'];
                    header("Location: admin_2fa_verify.php");
                    exit;
                }

                $_SESSION['user_id']   = (int)$row['id'];
                $_SESSION['username'] = $row['username'];
                $_SESSION['role']     = $row['role'] ?? '';
                $_SESSION['branch_id']= $row['branch_id'] ?? null;
                $_SESSION['login_time'] = time();

		$_SESSION['sip_ext'] = $row['sip_ext'];
		$_SESSION['call_center_enabled'] = $row['call_center_enabled'];
  				
                header("Location: welcome.php");
                exit;
            }
        }
        
        // Login failed
        $security->recordLoginAttempt($username, false);
        Logger::auth($failedUserId, $username, 'LOGIN', 'FAILED');

        $failedCount = $security->getFailedAttempts($username);
        $remainingAttempts = 5 - $failedCount;
        
        if ($remainingAttempts <= 0) {
            $error = "Too many failed attempts. Account locked for 15 minutes.";
        } else {
            $error = "Invalid username or password. $remainingAttempts attempts remaining.";
        }
    }
}

$logo = '';
$config = $conn->query("SELECT logo FROM system_config LIMIT 1")->fetch_assoc();
if ($config) {
    $logo = $config['logo'] ?? '';
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>ISP Admin Login</title>
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&family=JetBrains+Mono:wght@400;500&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css">
    <!-- Same token layer as the application, so the login screen cannot drift
         from the product palette. -->
    <link rel="stylesheet" href="assets/css/ds/tokens.css">
    <style>
        *, *::before, *::after { box-sizing:border-box; }

        body {
            margin:0;
            min-height:100dvh;
            display:grid;
            place-items:center;
            padding:clamp(16px, 4vw, 40px);
            font-family:var(--ds-font-ui);
            font-size:var(--ds-text-base);
            line-height:var(--ds-leading);
            color:var(--ds-ink);
            background-color:var(--ds-canvas);
            background-image:var(--ds-grad-mesh);
            background-attachment:fixed;
            background-size:cover;
            -webkit-font-smoothing:antialiased;
            -moz-osx-font-smoothing:grayscale;
        }

        /* ── Card ─────────────────────────────────────────────────────────── */
        .login-wrapper {
            display:grid;
            grid-template-columns:minmax(0, 1fr) minmax(0, 1fr);
            width:min(980px, 100%);
            overflow:hidden;
            border:1px solid transparent;
            border-radius:26px;
            background:linear-gradient(180deg, var(--ds-surface) 0%, var(--ds-glass) 100%) padding-box,
                linear-gradient(150deg,
                    var(--ds-glass-line) 0%,
                    var(--ds-line) 45%,
                    var(--ds-brand-soft-line) 100%) border-box;
            box-shadow:var(--ds-shadow-lg);
        }

        .login-left {
            display:flex;
            flex-direction:column;
            justify-content:center;
            padding:clamp(28px, 4vw, 52px);
        }

        /* ── Right panel: the brand moment ────────────────────────────────── */
        .login-right {
            position:relative;
            display:flex;
            align-items:center;
            padding:clamp(28px, 4vw, 48px);
            overflow:hidden;
            background-image:var(--ds-grad-brand);
            color:var(--ds-brand-ink);
        }

        /* Two soft highlights so the gradient panel has depth, not a flat fill */
        .login-right::before {
            content:"";
            position:absolute;
            inset:0;
            pointer-events:none;
            background-image:radial-gradient(circle at 18% 12%, rgba(255, 255, 255, 0.22), transparent 58%),
                radial-gradient(circle at 84% 92%, rgba(255, 255, 255, 0.14), transparent 55%);
        }

        .login-right-content { position:relative; z-index:1; width:100%; }

        .login-right-content h2 {
            margin:0 0 var(--ds-space-2);
            font-size:var(--ds-text-2xl);
            font-weight:800;
            letter-spacing:var(--ds-tracking-tight);
            line-height:1.15;
            color:var(--ds-brand-ink);
        }

        .login-right-content > p {
            margin:0 0 var(--ds-space-6);
            font-size:var(--ds-text-sm);
            line-height:1.6;
            color:rgba(255, 255, 255, 0.82);
        }

        .login-right-features { display:grid; gap:var(--ds-space-2); }

        .feature-item {
            display:flex;
            align-items:center;
            gap:var(--ds-space-3);
            padding:11px 14px;
            border:1px solid rgba(255, 255, 255, 0.22);
            border-radius:var(--ds-radius);
            background:rgba(255, 255, 255, 0.12);
            -webkit-backdrop-filter:blur(6px);
            backdrop-filter:blur(6px);
            font-size:var(--ds-text-sm);
            font-weight:var(--ds-weight-medium);
            color:var(--ds-ink-inverse);
        }

        .feature-item i {
            display:grid;
            place-items:center;
            flex-shrink:0;
            width:28px;
            height:28px;
            border-radius:var(--ds-radius-sm);
            background:rgba(255, 255, 255, 0.20);
            font-size:12px;
        }

        .feature-item span { line-height:1.3; }

        /* ── Logo ─────────────────────────────────────────────────────────── */
        .login-logo {
            display:grid;
            place-items:center;
            width:56px;
            height:56px;
            margin-bottom:var(--ds-space-5);
            border-radius:var(--ds-radius-lg);
            background-image:var(--ds-grad-brand);
            box-shadow:var(--ds-glow);
            color:var(--ds-ink-inverse);
        }

        .login-logo img {
            max-width:40px;
            max-height:40px;
            object-fit:contain;
            filter:brightness(0) invert(1);
        }

        .login-logo h1 { margin:0; font-size:22px; }

        /* ── Heading ──────────────────────────────────────────────────────── */
        .login-title {
            margin:0 0 var(--ds-space-1);
            font-size:var(--ds-text-3xl);
            font-weight:800;
            letter-spacing:var(--ds-tracking-tight);
            line-height:1.1;
            background-image:var(--ds-grad-brand);
            -webkit-background-clip:text;
            background-clip:text;
            color:transparent;
            -webkit-text-fill-color:transparent;
        }

        .login-subtitle {
            margin:0 0 var(--ds-space-6);
            font-size:var(--ds-text-sm);
            color:var(--ds-ink-3);
        }

        /* ── Form ─────────────────────────────────────────────────────────── */
        .form-group { margin-bottom:var(--ds-space-4); }

        .form-group label {
            display:block;
            margin-bottom:6px;
            font-size:var(--ds-text-2xs);
            font-weight:var(--ds-weight-bold);
            letter-spacing:var(--ds-tracking-wide);
            text-transform:uppercase;
            color:var(--ds-ink-2);
        }

        .input-wrapper { position:relative; }

        .input-wrapper > i {
            position:absolute;
            left:14px;
            top:50%;
            transform:translateY(-50%);
            font-size:13px;
            color:var(--ds-ink-3);
            pointer-events:none;
            transition:color var(--ds-dur-fast) ease;
        }

        .form-control {
            width:100%;
            height:48px;
            padding:0 14px 0 40px;
            border:1px solid var(--ds-line);
            border-radius:var(--ds-radius);
            background:var(--ds-surface);
            color:var(--ds-ink);
            font-family:inherit;
            font-size:var(--ds-text-base);
            transition:border-color var(--ds-dur-fast) ease,
                        box-shadow var(--ds-dur-fast) ease;
        }

        .form-control::placeholder { color:var(--ds-ink-3); }

        .form-control:focus {
            outline:none;
            border-color:var(--ds-brand);
            box-shadow:var(--ds-ring);
        }

        .input-wrapper:focus-within > i { color:var(--ds-brand); }

        /* ── Submit ───────────────────────────────────────────────────────── */
        .btn-login {
            display:flex;
            align-items:center;
            justify-content:center;
            gap:var(--ds-space-2);
            width:100%;
            height:48px;
            margin-top:var(--ds-space-2);
            border:0;
            border-radius:var(--ds-radius);
            background-image:var(--ds-grad-brand);
            color:var(--ds-ink-inverse);
            font-family:inherit;
            font-size:var(--ds-text-base);
            font-weight:var(--ds-weight-bold);
            cursor:pointer;
            box-shadow:var(--ds-glow);
            transition:transform var(--ds-dur-fast) ease,
                        filter var(--ds-dur-fast) ease,
                        box-shadow var(--ds-dur-fast) ease;
        }

        .btn-login:hover {
            filter:brightness(1.08);
            transform:translateY(-1px);
        }

        .btn-login:active { transform:translateY(0); filter:brightness(0.96); }

        .btn-login:focus-visible {
            outline:none;
            box-shadow:var(--ds-glow), var(--ds-ring);
        }

        /* ── Error ────────────────────────────────────────────────────────── */
        .error-message {
            display:flex;
            align-items:center;
            gap:var(--ds-space-2);
            margin-bottom:var(--ds-space-4);
            padding:11px 14px;
            border:1px solid var(--ds-danger-line);
            border-radius:var(--ds-radius);
            background:var(--ds-danger-soft);
            color:var(--ds-danger);
            font-size:var(--ds-text-sm);
            font-weight:var(--ds-weight-medium);
        }

        .login-footer {
            margin-top:var(--ds-space-6);
            font-size:var(--ds-text-2xs);
            text-align:center;
            color:var(--ds-ink-3);
        }

        /* ── Responsive ───────────────────────────────────────────────────── */
        @media (max-width: 900px) {
            .login-wrapper { grid-template-columns:minmax(0, 1fr); }
            .login-right { display:none; }
        }

        @media (max-width: 420px) {
            .login-left { padding:24px 20px; }
            .login-title { font-size:var(--ds-text-2xl); }
        }

        @media (prefers-reduced-motion: reduce) {
            .btn-login { transition:none; }
        }
    </style>
</head>
<body>
<script>
/* Honour the theme the user picked inside the app, so signing out does not
   flash them back into light mode. */
try { if (localStorage.getItem('theme') === 'dark') document.body.classList.add('dark'); } catch (e) {}
</script>
    <div class="login-wrapper">
        <div class="login-left">
            <div class="login-logo">
                <?php if(!empty($logo) && file_exists('uploads/'.$logo)): ?>
                    <img src="uploads/<?= htmlspecialchars($logo) ?>" alt="ISP SYSTEM">
                <?php else: ?>
                    <i class="fa fa-wifi" style="font-size: 22px; color: var(--ds-ink-inverse);"></i>
                <?php endif; ?>
            </div>
            
            <h1 class="login-title">ISP SYSTEM</h1>
            <p class="login-subtitle">Broadband Management Platform</p>
            
            <?php if($error): ?>
                <div class="error-message">
                    <i class="fa fa-circle-exclamation"></i>
                    <?= htmlspecialchars($error) ?>
                </div>
            <?php endif; ?>
            
            <form method="POST">
                <div class="form-group">
                    <label>Username</label>
                    <div class="input-wrapper">
                        <i class="fa fa-user"></i>
                        <input type="text" name="username" class="form-control" placeholder="Enter your username" required>
                    </div>
                </div>
                
                <div class="form-group">
                    <label>Password</label>
                    <div class="input-wrapper">
                        <i class="fa fa-lock"></i>
                        <input type="password" name="password" class="form-control" placeholder="Enter your password" required>
                    </div>
                </div>
                
                <button type="submit" name="login" class="btn-login">
                    <i class="fa fa-sign-in-alt"></i>
                    Sign In
                </button>
            <?php echo csrf_field(); ?>
</form>
            
            <div class="login-footer">
                &copy; <?= date('Y') ?> ISP Management System
            </div>
        </div>
        
        <div class="login-right">
            <div class="login-right-content">
                <h2>ISP Management</h2>
                <p>Complete solution for broadband network management</p>
                
                <div class="login-right-features">
                    <div class="feature-item">
                        <i class="fa fa-wifi"></i>
                        <span>TR-069 Device Management</span>
                    </div>
                    <div class="feature-item">
                        <i class="fa fa-chart-line"></i>
                        <span>Real-time Analytics</span>
                    </div>
                    <div class="feature-item">
                        <i class="fa fa-credit-card"></i>
                        <span>Online Payments</span>
                    </div>
                    <div class="feature-item">
                        <i class="fa fa-headset"></i>
                        <span>Tickets & Support</span>
                    </div>
                </div>
            </div>
        </div>
    </div>
</body>
</html>
