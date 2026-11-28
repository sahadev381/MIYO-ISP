<?php
/*
 * auto_mac_lock.php — AJAX endpoint called from user_view.php.
 *
 * Binds the customer to the MAC of their live session and reports back what
 * happened, so the admin gets a real answer instead of a bare "OK".
 */
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/mac_lock.php';

header('Content-Type: application/json');

if (!canAction('mac_lock')) {
    http_response_code(403);
    echo json_encode(['ok' => false, 'action' => 'forbidden', 'message' => 'Missing MAC Lock permission.']);
    exit;
}

$username = trim($_POST['username'] ?? '');
if ($username === '') {
    http_response_code(400);
    echo json_encode(['ok' => false, 'action' => 'no_customer', 'message' => 'username required']);
    exit;
}

$res = liveMacAutoLock($conn, $username);

$okActions = ['locked_first', 'locked_recapture', 'kept', 'mirrored'];
$ok = in_array($res['action'], $okActions, true);

$message = match ($res['action']) {
    'locked_first'     => 'MAC locked to first incoming MAC ' . $res['mac'],
    'locked_recapture' => 'MAC re-locked to live MAC ' . $res['mac']
                          . ' (stored ' . ($res['previous'] ?? '—') . ' was never enforced)',
    'kept'             => 'Already locked to ' . $res['mac'],
    'mirrored'         => 'Lock verified; customer record repaired to ' . $res['mac'],
    'violation'        => 'Session used ' . $res['mac'] . ' but the account is locked to '
                          . $res['previous'] . ' — check for account sharing.',
    'no_session'       => 'No active session — the MAC will be locked on first login.',
    'waiting_new_mac'  => 'MAC unlocked — auto-lock is armed. Waiting for the customer\'s next new connection to lock automatically.',
    'not_armed'        => 'Auto MAC lock is disabled for this customer.',
    'disabled'         => 'Auto MAC lock is disabled in Settings.',
    'no_customer'      => 'Customer not found.',
    default            => $res['message'] ?? 'MAC lock failed.',
};

echo json_encode([
    'ok'       => $ok,
    'action'   => $res['action'],
    'mac'      => $res['mac'],
    'previous' => $res['previous'],
    'message'  => $message,
]);
