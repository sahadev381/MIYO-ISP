<?php
/* Use the same credentials file as the main app. The literal fallback that used
   to be here ('radius'/'radiuspass') did not match the live MySQL password, so
   every cashdesk page died with a 500 before it could render a login form. */
/* Use the same credentials file as the main app. Probe the same locations the
   main config.php probes, so a deployment that stores db_credentials.php
   outside the web root (or in the installer root, as the local dev setup
   does) is found here too — instead of falling back to a hard-coded
   'radius'/'radiuspass' that never matches a real install. */
$credFile = null;
$credCandidates = [];
if (getenv('ISP_CREDENTIALS_FILE')) $credCandidates[] = getenv('ISP_CREDENTIALS_FILE');
$credCandidates[] = '/var/www/db_credentials.php';
$credCandidates[] = dirname(__DIR__, 2) . '/db_credentials.php';   // installer root
$credCandidates[] = dirname(__DIR__) . '/db_credentials.php';       // app/
foreach ($credCandidates as $c) {
    if ($c && is_file($c)) { $credFile = $c; break; }
}
if ($credFile) {
    require_once $credFile;
    $conn = new mysqli(DB_HOST, DB_USER, DB_PASS, DB_NAME);
} else {
    $conn = new mysqli("localhost", "radius", "radiuspass", "radius");
}
if ($conn->connect_error) die("DB Error: " . $conn->connect_error);
if (!session_id()) session_start();

/* Shared CSRF helpers. The main app loads these from its own config.php, but
   CashDesk has a separate bootstrap, so csrf_token() / csrf_verify() were
   never defined here. Both sides use the same $_SESSION['csrf_token'], so a
   token minted on either one validates on the other. Must come AFTER the
   session_start() above. */
require_once __DIR__ . '/../includes/csrf.php';

/* Portal / multi-domain / SSL access enforcement (auto-detects 'cashdesk'). */
require_once __DIR__ . '/../includes/portal.php';
portal_enforce();

/* Global module switches (Settings → Modules) live in the parent app. */
require_once __DIR__ . '/../includes/modules.php';

/* ── Auth helpers ── */
function isLoggedIn() {
    return !empty($_SESSION['admin']);
}
function hasCashDesk() {
    /* Mirror includes/auth.php: a super admin always has the cashdesk right.
       Without this, the admin sidebar showed a Cashdesk link that the cashdesk
       login then refused. */
    if (isSuperAdmin()) return true;
    return !empty($_SESSION['permissions']['cashdesk']);
}
function isSuperAdmin() {
    return ($_SESSION['role'] ?? '') === 'superadmin';
}
function requireAuth() {
    if (!isLoggedIn())  { header("Location: login.php"); exit; }
    if (!hasCashDesk()) { header("Location: login.php?err=noperm"); exit; }
    /* Module switched off globally — the whole panel is unavailable. */
    if (!moduleEnabled('cashdesk')) { header("Location: login.php?err=moduleoff"); exit; }
}

/* Company name from isp-system DB */
function getCompany($conn) {
    $r = $conn->query("SELECT config_value FROM system_config WHERE config_key='company_name' LIMIT 1");
    return $r ? ($r->fetch_assoc()['config_value'] ?? 'ISP System') : 'ISP System';
}
