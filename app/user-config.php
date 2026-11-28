<?php
/**
 * Customer Portal Bootstrap
 * -----------------------------------------------------------------------------
 * Every file in /customer/ (and includes/user-header.php) includes this to get a
 * live database connection in $conn.
 *
 * It deliberately does NOT enforce login — customer/login.php and
 * customer/chat_api.php need to run before a session exists. The auth guard
 * lives in includes/customer.php.
 *
 * Uses require_once so it is safe to include alongside config.php.
 */

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/lang.php';

/* Make sure a connection object is always available. */
if (!isset($conn) || !($conn instanceof mysqli)) {
    error_log('user-config.php: database connection unavailable');
    http_response_code(500);
    die('Database connection error. Please contact administrator.');
}
