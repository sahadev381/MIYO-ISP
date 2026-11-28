<?php
require 'config.php';
$error = '';

/* Login CSRF. Keep this as a soft failure: a stale tab should re-render the
   form with a message, not land on the HTML 403 page csrf_verify() emits.
   The token is minted by csrf_field() below on the first GET. */
$csrf_ok = true;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $ctok = (string)($_POST['csrf_token'] ?? '');
    $csrf_ok = ($ctok !== '' && !empty($_SESSION['csrf_token'])
                && hash_equals((string)$_SESSION['csrf_token'], $ctok));
    if (!$csrf_ok) $error = 'Your session expired. Please try signing in again.';
}

/* If a super admin switched the Cashdesk module off, nobody gets in — not even
   with valid credentials. Say so plainly instead of failing the password check. */
$module_off = !moduleEnabled('cashdesk');
if ($module_off) {
    $error = 'The Cashdesk module is switched off. A super admin can re-enable it in Settings → Modules.';
}
if (!$module_off && $csrf_ok && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $u = trim($_POST['username'] ?? '');
    $p = $_POST['password']     ?? '';
    $r = $conn->prepare("SELECT id,username,password,role,branch_id,permissions FROM admins WHERE username=? LIMIT 1");
    $r->bind_param("s", $u); $r->execute();
    $adm = $r->get_result()->fetch_assoc();
    if (!$adm) {
        $error = "User not found.";
    } elseif (!password_verify($p, $adm['password'])) {
        $error = "Wrong password.";
    } else {
        $perms = json_decode($adm['permissions'] ?? '{}', true);
        if (empty($perms['cashdesk']) && ($adm['role'] ?? '') !== 'superadmin') {
            $error = "You do not have CashDesk permission.";
        } else {
            $_SESSION['admin']       = $adm['username'];
            $_SESSION['admin_id']    = $adm['id'];
            $_SESSION['role']        = $adm['role'];
            $_SESSION['branch_id']   = $adm['branch_id'] ?? null;
            $_SESSION['permissions'] = $perms;
            header("Location: index.php"); exit;
        }
    }
}
$company = getCompany($conn);
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>CashDesk Login — <?= htmlspecialchars($company) ?></title>
<link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;600;700;800&display=swap" rel="stylesheet">
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css">
<!-- The design system, so the cashdesk login carries the same brand as the
     admin shell, the portal and the cashdesk itself. -->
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
    /* ── The cashdesk login ────────────────────────────────────────────────
       A full-bleed dark hero with a glass panel. The text on it cannot come
       from --ds-ink: that is dark in light mode and would vanish against
       the hero, so those colours live here and the accents come from the
       brand.

       The class names are prefixed cdl- because this page loads the design
       system, and the design system owns .card and .btn. */
    :root {
        --cdl-ink:      #f1f5f9;
        --cdl-muted:    #94a3b8;
        --cdl-danger:   color-mix(in srgb, var(--ds-danger) 45%, #ffffff);
        --cdl-on-dark:  var(--ds-brand-on-dark);
    }
    *{box-sizing:border-box;margin:0;padding:0}
    body{font-family:'Inter',sans-serif;min-height:100vh;display:flex;align-items:center;justify-content:center;
         background:linear-gradient(135deg,#0f172a 0%,color-mix(in srgb, var(--ds-brand) 45%, #0f172a) 60%,#1e293b 100%);
         color:var(--cdl-ink);padding:20px;}
    .cdl-box{width:100%;max-width:380px;}
    .cdl-brand{text-align:center;margin-bottom:24px;}
    .cdl-brand-icon{width:60px;height:60px;border-radius:16px;background:linear-gradient(135deg,var(--cdl-on-dark),var(--ds-violet));
             display:inline-flex;align-items:center;justify-content:center;font-size:26px;color:var(--ds-brand-ink);margin-bottom:12px;}
    .cdl-brand h1{color:var(--cdl-ink);font-size:22px;margin-bottom:4px;}
    .cdl-brand p{color:var(--cdl-muted);font-size:13px;}
    .cdl-card{background:rgba(255,255,255,.06);backdrop-filter:blur(20px);border:1px solid rgba(255,255,255,.1);
          border-radius:18px;padding:30px;}
    .cdl-err{background:color-mix(in srgb, var(--ds-danger) 12%, transparent);
         border:1px solid color-mix(in srgb, var(--ds-danger) 25%, transparent);color:var(--cdl-danger);
         padding:10px 14px;border-radius:9px;font-size:13px;margin-bottom:16px;display:flex;align-items:center;gap:8px;}
    .cdl-lbl{display:block;font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:.5px;
         color:var(--cdl-muted);margin-bottom:6px;}
    .cdl-inp-wrap{position:relative;margin-bottom:14px;}
    .cdl-inp-wrap i{position:absolute;left:13px;top:50%;transform:translateY(-50%);color:var(--cdl-muted);font-size:14px;pointer-events:none;}

    /* The glass field. The design system styles bare inputs with !important
       so every form in the product matches; here the field is a translucent
       panel on a dark hero, so it has to win that fight back — and it needs
       the type attribute in the selector to outrank `body input[type="text"]`. */
    body .cdl-card input[type="text"],
    body .cdl-card input[type="password"] {
        width:100%;padding:11px 14px 11px 40px !important;border-radius:10px !important;
        border:1.5px solid rgba(255,255,255,.1) !important;background:rgba(255,255,255,.08) !important;
        color:var(--cdl-ink) !important;font-size:13.5px !important;font-family:inherit !important;
        outline:none;transition:border-color .18s;}
    body .cdl-card input::placeholder{color:var(--cdl-muted) !important;}
    body .cdl-card input:focus{border-color:var(--cdl-on-dark) !important;
        box-shadow:0 0 0 3px color-mix(in srgb, var(--cdl-on-dark) 22%, transparent) !important;}
    .cdl-eye{position:absolute;right:12px;top:50%;transform:translateY(-50%);background:none;border:none;
         cursor:pointer;color:var(--cdl-muted);font-size:14px;padding:0;}
    .cdl-btn{width:100%;padding:12px;border:none;border-radius:10px;
         background:linear-gradient(135deg,var(--cdl-on-dark),var(--ds-violet));color:var(--ds-brand-ink);
         font-size:14px;font-weight:700;
         cursor:pointer;font-family:inherit;margin-top:4px;transition:opacity .2s;}
    .cdl-btn:hover{opacity:.9;}
    .cdl-foot{text-align:center;margin-top:18px;font-size:12px;color:var(--cdl-muted);}
    </style>

</head>
<body>
<div class="cdl-box">
  <div class="cdl-brand">
    <div class="cdl-brand-icon"><i class="fa fa-cash-register"></i></div>
    <h1><?= htmlspecialchars($company) ?></h1>
    <p>CashDesk — Collection Portal</p>
  </div>
  <div class="cdl-card">
    <?php if ($error): ?><div class="cdl-err"><i class="fa fa-circle-exclamation"></i><?= htmlspecialchars($error) ?></div><?php endif; ?>
    <?php if (($_GET['err'] ?? '') === 'moduleoff'): ?>
    <div class="cdl-err"><i class="fa fa-power-off"></i>The Cashdesk module is switched off.</div>
    <?php elseif (isset($_GET['err'])): ?>
    <div class="cdl-err"><i class="fa fa-lock"></i>You do not have CashDesk permission.</div>
    <?php endif; ?>
    <form method="post">
      <?= csrf_field() ?>
      <label class="cdl-lbl">Username</label>
      <div class="cdl-inp-wrap"><i class="fa fa-user"></i>
        <input type="text" name="username" placeholder="Your username" required autocomplete="username"
               value="<?= htmlspecialchars($_POST['username']??'') ?>">
      </div>
      <label class="cdl-lbl">Password</label>
      <div class="cdl-inp-wrap"><i class="fa fa-lock"></i>
        <input type="password" id="pw" name="password" placeholder="Your password" required autocomplete="current-password">
        <button type="button" class="cdl-eye" onclick="var e=document.getElementById('pw');e.type=e.type==='password'?'text':'password';this.querySelector('i').className=e.type==='password'?'fa fa-eye':'fa fa-eye-slash';">
          <i class="fa fa-eye"></i></button>
      </div>
      <button type="submit" class="cdl-btn"><i class="fa fa-right-to-bracket"></i> Sign In</button>
    </form>
  </div>
  <div class="cdl-foot">&copy; <?= date('Y') ?> <?= htmlspecialchars($company) ?></div>
</div>
</body></html>
