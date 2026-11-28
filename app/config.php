<?php
/**
 * ISP System — Central Configuration
 * Loads DB credentials from outside the web root for security.
 */

/* ---------------------------------------------------------------------------
 * 1. Locate db_credentials.php
 *
 * The file must live OUTSIDE the web root. Because the app can be deployed at
 * different depths, we probe the known-good locations in order of safety:
 *   - env var ISP_CREDENTIALS_FILE (explicit override)
 *   - /var/www/db_credentials.php        (standard deploy: app in /var/www/html/isp-system)
 *   - two levels up                      (app in /var/www/html/isp-system -> /var/www)
 *   - one level up                       (app in /var/www/isp-system -> /var/www)
 * ------------------------------------------------------------------------- */
$credCandidates = [];

$envCred = getenv('ISP_CREDENTIALS_FILE');
if ($envCred) {
    $credCandidates[] = $envCred;
}

$credCandidates[] = '/var/www/db_credentials.php';
$credCandidates[] = dirname(__DIR__, 2) . '/db_credentials.php';
$credCandidates[] = dirname(__DIR__, 1) . '/db_credentials.php';

$credFile = null;
foreach ($credCandidates as $candidate) {
    if ($candidate && @file_exists($candidate)) {
        $credFile = $candidate;
        break;
    }
}

if ($credFile === null) {
    error_log('ISP config error: db_credentials.php not found. Searched: ' . implode(', ', $credCandidates));
    http_response_code(500);
    die('Configuration error: credentials file not found. Please contact the administrator.');
}

require_once $credFile;
unset($credCandidates, $envCred, $candidate, $credFile);

/* ---------------------------------------------------------------------------
 * 2. Error handling — quiet in production, verbose in development
 * ------------------------------------------------------------------------- */
$__logDir = __DIR__ . '/logs';
if (!is_dir($__logDir)) {
    @mkdir($__logDir, 0775, true);
}

if (defined('APP_ENV') && APP_ENV === 'development') {
    ini_set('display_errors', 1);
    ini_set('display_startup_errors', 1);
    error_reporting(E_ALL);
} else {
    ini_set('display_errors', 0);
    ini_set('display_startup_errors', 0);
    error_reporting(E_ALL & ~E_DEPRECATED & ~E_STRICT);
    ini_set('log_errors', 1);
    ini_set('error_log', $__logDir . '/php_errors.log');
}
unset($__logDir);

/* ---------------------------------------------------------------------------
 * 3. Hard requirement checks — fail with a readable message, never a 500
 * ------------------------------------------------------------------------- */
$__required = ['mysqli', 'openssl', 'mbstring', 'json'];
$__missing  = [];
foreach ($__required as $__ext) {
    if (!extension_loaded($__ext)) {
        $__missing[] = $__ext;
    }
}
if ($__missing) {
    error_log('ISP config error: missing PHP extensions: ' . implode(', ', $__missing));
    http_response_code(500);
    die(
        'Server configuration error: missing PHP extension(s): '
        . htmlspecialchars(implode(', ', $__missing), ENT_QUOTES, 'UTF-8')
        . '. Install them with: sudo apt-get install -y php8.4-openssl php8.4-mbstring'
    );
}
unset($__required, $__missing, $__ext);

/* ---------------------------------------------------------------------------
 * 4. License check
 * ------------------------------------------------------------------------- */
require_once __DIR__ . '/license/license.php';
check_license();

/* ---------------------------------------------------------------------------
 * 5. Database connection
 *
 * PHP 8.1+ makes mysqli throw mysqli_sql_exception by default. This codebase
 * was written for PHP 7 semantics, where query() returns false on error and
 * callers guard with `if (!$result)`. With exceptions on, ONE bad query (a
 * missing column, a typo in a report) kills the entire page with an uncaught
 * exception and the browser just sees HTTP 500.
 *
 * MYSQLI_REPORT_ERROR keeps every error visible in logs/php_errors.log as a
 * warning, but lets those existing `if (!$result)` guards do their job.
 * ------------------------------------------------------------------------- */
mysqli_report(MYSQLI_REPORT_ERROR);

$conn = new mysqli(DB_HOST, DB_USER, DB_PASS, DB_NAME);
if ($conn->connect_error) {
    error_log('DB Connection failed: ' . $conn->connect_error);
    http_response_code(500);
    die('Database connection error. Please contact administrator.');
}
$conn->set_charset('utf8mb4');

/* ---------------------------------------------------------------------------
 * 5b. Runtime settings this request immediately depends on
 *
 *     Three Settings → System Configuration switches previously saved values
 *     that nothing read:
 *       timezone        — every date('Y-m-d') (expiry math, cron day bounds)
 *                         ran on php.ini's default zone, so an admin who set
 *                         Asia/Kathmandu on a UTC server got a 5h45m billing
 *                         day shift. Applied here, once, for every request
 *                         that includes config.php — web pages AND cron.
 *       login_timeout   — admin idle auto-logout, consumed by auth.php.
 *       support_email / support_phone — consumed by the customer portal.
 *
 *     One indexed query per request; the values land in a global so includes
 *     that run before any page code (auth.php, AJAX endpoints) can reach
 *     them without a second query.
 * ------------------------------------------------------------------------- */
$__settings = [];
$__st = $conn->query(
    "SELECT config_key, config_value FROM system_config
      WHERE config_key IN ('timezone','login_timeout','support_email','support_phone',
                           'ami_host','ami_port','ami_user','ami_secret','ami_context')"
);
if ($__st) {
    while ($__r = $__st->fetch_assoc()) $__settings[$__r['config_key']] = (string)$__r['config_value'];
    $__st->close();
}
$__tz = $__settings['timezone'] ?? 'Asia/Kathmandu';
date_default_timezone_set(
    in_array($__tz, timezone_identifiers_list(), true) ? $__tz : 'Asia/Kathmandu'
);
$GLOBALS['__ISP_SETTINGS'] = $__settings;
unset($__settings, $__st, $__r, $__tz);

/* ---------------------------------------------------------------------------
 * 6. Session with secure cookie settings
 * ------------------------------------------------------------------------- */
if (session_status() === PHP_SESSION_NONE) {
    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => '/',
        'httponly' => true,
        'secure'   => (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off'),
        'samesite' => 'Lax',
    ]);
    session_start();
}

/* ---------------------------------------------------------------------------
 * 7. CSRF helpers
 *
 * Loaded centrally so that every page rendering a form has csrf_field()
 * available. Previously each page had to include it individually, and any page
 * that forgot died with "Call to undefined function csrf_field()" halfway
 * through rendering its HTML (which shows up as a truncated page, often still
 * with HTTP 200). require_once makes the per-page includes harmless.
 * ------------------------------------------------------------------------- */
require_once __DIR__ . '/includes/csrf.php';

/* ---------------------------------------------------------------------------
 * 8. Portal / multi-domain / SSL access enforcement
 *    Runs on every request. Auto-detects the active portal from the script
 *    path (admin / cashdesk / customer) and applies the access mode + optional
 *    Force-HTTPS redirect configured in Settings → Portal & Domains.
 *    It is a no-op until an admin sets a domain + restrictive mode, so it can
 *    never silently break the base site.
 * ------------------------------------------------------------------------- */
require_once __DIR__ . '/includes/portal.php';
portal_enforce();
