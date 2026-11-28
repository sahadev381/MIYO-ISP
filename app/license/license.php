<?php
/**
 * License Verification System
 * Uses AES-256-CBC with proper IV for secure encryption.
 * The secret key is loaded from db_credentials.php (outside web root).
 * Maintains backward compatibility with old AES-128-ECB licenses.
 */

/**
 * Decode a raw license key string.
 *
 * Accepts either the contents of license/license.key or a key pasted by an
 * administrator into System Info. Keeping the decoder in one place means a
 * pasted key is validated with EXACTLY the same algorithm as the boot-time
 * check — a key can never be accepted here and then rejected at runtime.
 *
 * @param string $key          Raw base64 license key text.
 * @param bool   $log_failure  Log a diagnostic when decoding fails. Disabled
 *                             for "is this pasted key valid?" probes so a typo
 *                             does not fill the error log.
 * @return array|false         Decoded license data, or false on failure.
 */
function decode_license_key($key, $log_failure = true){
    /* The openssl extension is required. Guard it so a missing extension
       produces a readable message instead of a fatal error (HTTP 500). */
    if (!function_exists('openssl_decrypt') || !function_exists('openssl_cipher_iv_length')) {
        if ($log_failure) {
            error_log('ISP license error: PHP openssl extension is not installed.');
        }
        return false;
    }

    $secret_key = defined('LICENSE_SECRET_KEY') ? LICENSE_SECRET_KEY : 'DEFAULT_CHANGE_ME';

    $key = trim((string) $key);
    if ($key === '') {
        return false;
    }

    $decoded = base64_decode($key, true);
    if ($decoded === false) {
        $decoded = $key;
    }

    /* ── 1. New format: AES-256-CBC, payload = IV + ciphertext ───────────── */
    $iv_length = openssl_cipher_iv_length('aes-256-cbc');
    if ($iv_length && strlen($decoded) > $iv_length) {
        $iv        = substr($decoded, 0, $iv_length);
        $encrypted = substr($decoded, $iv_length);
        $json      = @openssl_decrypt($encrypted, 'aes-256-cbc', $secret_key, OPENSSL_RAW_DATA, $iv);
        if ($json !== false) {
            $license = json_decode($json, true);
            if (is_array($license) && isset($license['expire'])) {
                return $license;
            }
        }
    }

    /* ── 2. Legacy format: AES-128-ECB with hardcoded secret ─────────────── */
    $legacy_key = "MY_SUPER_ISP_SECRET";

    /* Try both the base64-decoded payload and the raw key text — older
       versions of this script were inconsistent about pre-decoding. */
    foreach ([$decoded, $key] as $candidate) {
        $json = @openssl_decrypt($candidate, "AES-128-ECB", $legacy_key);
        if ($json === false) {
            $json = @openssl_decrypt($candidate, "AES-128-ECB", $legacy_key, OPENSSL_RAW_DATA);
        }
        if ($json !== false) {
            $license = json_decode($json, true);
            if (is_array($license) && isset($license['expire'])) {
                return $license;
            }
        }
    }

    if ($log_failure) {
        error_log('ISP license error: license key could not be decrypted. Check LICENSE_SECRET_KEY in db_credentials.php.');
    }
    return false;
}

function get_license_data(){
    $file = __DIR__ . "/license.key";

    if (!file_exists($file)) {
        error_log('ISP license error: license.key not found at ' . $file);
        return false;
    }

    $key = trim(file_get_contents($file));
    if ($key === '') {
        error_log('ISP license error: license.key is empty.');
        return false;
    }

    return decode_license_key($key);
}

function check_license(){
    $license = get_license_data();
    $page    = basename($_SERVER['PHP_SELF'] ?? '');

    if (!$license) {
        /* No valid license at all (missing / corrupt / wrong secret). Let the
           login and System Info pages through so an administrator can paste a
           valid key and recover the install without shell access. Every other
           page stays blocked. */
        $recovery_pages = ['index.php', 'system_info.php', 'logout.php'];
        if (in_array($page, $recovery_pages, true)) {
            return;
        }

        http_response_code(500);
        die(
            "<h2>License Error</h2>"
            . "<p>The license file is missing, unreadable, or was encrypted with a different key.</p>"
            . "<p>Check <code>logs/php_errors.log</code> for details, and make sure "
            . "<code>LICENSE_SECRET_KEY</code> in <code>/var/www/db_credentials.php</code> "
            . "matches the key used to issue <code>license/license.key</code>.</p>"
            . '<p><a href="/isp-system/system_info.php">Open System Info to enter a valid license key</a></p>'
        );
    }

    $expire = strtotime($license['expire'] ?? '0');

    if (time() > $expire) {
        $allowed_pages = [
            "index.php",
            "dashboard.php",
            "users.php",
            "system_info.php",
            "logout.php"
        ];

        if (!in_array($page, $allowed_pages, true)) {
            /* Keep the interstitial readable and, crucially, give the admin a
               direct route to the renewal form. Previously this just said
               "Please renew your license" with no way to actually do it. */
            header('Content-Type: text/html; charset=utf-8');
            echo '<div style="color-scheme:light;font-family:system-ui,-apple-system,Segoe UI,sans-serif;'
               . 'max-width:520px;margin:9vh auto;padding:28px 30px;border:1px solid #e2dff0;'
               . 'border-radius:12px;background:#fff;color:#1e1b33;box-shadow:0 10px 30px rgba(30,27,51,.08)">'
               . '<h2 style="margin:0 0 10px;font-size:20px;letter-spacing:-.01em">License expired</h2>'
               . '<p style="margin:0 0 20px;line-height:1.6;color:#5b5675">This installation is running '
               . 'in read-only mode. Enter your renewed license key to restore full access.</p>'
               . '<a href="/isp-system/system_info.php" style="display:inline-block;padding:10px 16px;'
               . 'border-radius:9px;background:#5b4bf5;color:#fff;text-decoration:none;font-weight:600">'
               . 'Enter license key</a>'
               . '</div>';
            exit;
        }

        /* Allow POST only on the login page — PLUS the single license-renewal
           action on System Info. Without that exception an expired install can
           never be reactivated from the UI: every other POST is killed below as
           "System in READ ONLY mode" before the page handler ever runs.
           The renewed POST is still subject to auth, permissions and CSRF. */
        $renewal_post = ($page === 'system_info.php' && isset($_POST['activate_license']));

        if (($_SERVER['REQUEST_METHOD'] ?? '') == "POST" && $page != "index.php" && !$renewal_post) {
            die("System in READ ONLY mode");
        }
    }
}

/**
 * Generate a new license key (for admin use).
 * Usage: generate_license('2026-12-31', ['customer' => 'ISP Name'])
 */
function generate_license($expire_date, $extra_data = []) {
    $secret_key = defined('LICENSE_SECRET_KEY') ? LICENSE_SECRET_KEY : 'DEFAULT_CHANGE_ME';

    $data = array_merge([
        'expire' => $expire_date,
        'issued' => date('Y-m-d'),
    ], $extra_data);

    $json = json_encode($data);

    $iv = random_bytes(openssl_cipher_iv_length('aes-256-cbc'));
    $encrypted = openssl_encrypt($json, 'aes-256-cbc', $secret_key, OPENSSL_RAW_DATA, $iv);

    return base64_encode($iv . $encrypted);
}
