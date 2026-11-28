<?php
/*
 * clear_mac.php — legacy "Unlock MAC" endpoint.
 *
 * Delegates to the same authoritative helper the Unlock button in
 * user_view.php uses, so both routes clear the binding AND re-arm auto-lock
 * for the customer's next new connection. Uses prepared statements (the old
 * version interpolated the username straight into SQL).
 */
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/csrf.php';
require_once __DIR__ . '/includes/mac_lock.php';

csrf_verify();
requireAction('mac_lock');

$username = trim($_POST['username'] ?? '');
if ($username === '') die('Invalid request');

mac_lock_unlock_rearm($conn, $username);

header('Location: user_view.php?user=' . urlencode($username));
exit;
