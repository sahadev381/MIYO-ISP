<?php
/**
 * CSRF Protection Helper
 * Include this file after config.php to enable CSRF tokens.
 *
 * Usage in forms:   echo csrf_field();
 * Verify on POST:   csrf_verify();  // dies with 403 if invalid
 */

/**
 * Generate or retrieve the CSRF token for this session.
 */
function csrf_token() {
    if (session_status() === PHP_SESSION_NONE) {
        session_start();
    }
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
        $_SESSION['csrf_token_time'] = time();
    }

    // Regenerate if expired
    $expiry = defined('CSRF_TOKEN_EXPIRY') ? CSRF_TOKEN_EXPIRY : 3600;
    if (time() - ($_SESSION['csrf_token_time'] ?? 0) > $expiry) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
        $_SESSION['csrf_token_time'] = time();
    }

    return $_SESSION['csrf_token'];
}

/**
 * Output a hidden input field with the CSRF token.
 * Use inside every <form> that does POST/PUT/DELETE.
 */
function csrf_field() {
    return '<input type="hidden" name="csrf_token" value="' . csrf_token() . '">';
}

/**
 * Verify the CSRF token on POST requests.
 * Call this at the top of any file that processes form submissions.
 * Dies with 403 if the token is missing or invalid.
 */
function csrf_verify() {
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $token = $_POST['csrf_token'] ?? '';
        $session_token = $_SESSION['csrf_token'] ?? '';

        if (empty($token) || empty($session_token) || !hash_equals($session_token, $token)) {
            http_response_code(403);
            die('<!DOCTYPE html><html><head><title>Security Error</title></head>
            <body style="font-family:sans-serif;display:flex;align-items:center;justify-content:center;height:100vh;margin:0;background:#f8fafc;">
            <div style="text-align:center;background:#fff;padding:40px;border-radius:12px;box-shadow:0 2px 10px rgba(0,0,0,0.1);">
            <h2 style="color:#dc2626;">Security Error</h2>
            <p style="color:#64748b;">CSRF token validation failed. Please go back and try again.</p>
            <a href="javascript:history.back()" style="color:#2563eb;text-decoration:none;">Go Back</a>
            </div></body></html>');
        }
    }
}
