<?php
/*
 * asterisk_status.php — JSON probe of the Asterisk AMI, polled by the
 * telephony status widget on main_dashboard.php.
 *
 * This endpoint used to be an open door: it included nothing (no config,
 * no auth), logged in to AMI with credentials hard-coded in the file
 * ("admin" / "Enter@123"), and answered anyone who asked. Now it requires
 * an admin session, and uses the AMI settings the administrator saved in
 * Settings -> System Configuration (ami_host/port/user/secret) — which
 * previously existed only as rows nobody read.
 *
 * Auth failure and AMI down are deliberately reported the same way the
 * widget already displays ("No response" / "Down"), so no new UI was
 * needed.
 */
require_once __DIR__ . '/config.php';

header('Content-Type: application/json');

/* Admin session required — this is a dashboard widget, not a public probe. */
if (empty($_SESSION['user_id'])) {
    http_response_code(401);
    echo json_encode(['status' => 'down', 'message' => 'Not authorised']);
    exit;
}

$cfg = $GLOBALS['__ISP_SETTINGS'] ?? [];
$host   = trim($cfg['ami_host']   ?? '') ?: '127.0.0.1';
$port   = (int)($cfg['ami_port']  ?? '') ?: 5038;
$user   = trim($cfg['ami_user']   ?? '');
$secret = trim($cfg['ami_secret'] ?? '');

if ($user === '' || $secret === '') {
    echo json_encode([
        'status'  => 'down',
        'message' => 'AMI not configured (Settings → System Configuration)',
    ]);
    exit;
}

$fp = @fsockopen($host, $port, $errno, $errstr, 3);

if (!$fp) {
    echo json_encode([
        'status'  => 'down',
        'message' => 'Asterisk not reachable',
    ]);
    exit;
}

/* Try AMI login with the configured credentials */
fwrite($fp, "Action: Login\r\nUsername: {$user}\r\nSecret: {$secret}\r\n\r\n");

$response = '';
while (!feof($fp)) {
    $response .= fgets($fp, 1024);
    if (strpos($response, "Message: Authentication accepted") !== false) {
        break;
    }
}

fwrite($fp, "Action: Logoff\r\n\r\n");
fclose($fp);

/* Check response */
if (strpos($response, 'Authentication accepted') !== false) {
    echo json_encode([
        'status'  => 'up',
        'message' => 'Asterisk reachable',
    ]);
} else {
    echo json_encode([
        'status'  => 'down',
        'message' => 'AMI credentials rejected',
    ]);
}
