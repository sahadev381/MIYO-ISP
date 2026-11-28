<?php
/* call_center/inbound_poll.php — short-poll endpoint for inbound calls.

   The dashboard polls this every few seconds. We open an AMI socket, collect
   any inbound-call events that arrive in a short window, match the caller's
   number against the customers table, and return JSON. Nothing is stored: the
   browser dedupes popups by the returned id.

   This replaces the old long-polling ami_listener.php (which was never wired
   to anything and carried hard-coded credentials). */
require '../config.php';
require '../includes/auth.php';
requireModule('call_center');

header('Content-Type: application/json');

if (empty($_SESSION['user_id'])) { http_response_code(401); echo json_encode(['ok'=>false,'error'=>'unauthorised']); exit; }

$cfg    = $GLOBALS['__ISP_SETTINGS'] ?? [];
$host   = trim($cfg['ami_host']   ?? '') ?: '127.0.0.1';
$port   = (int)($cfg['ami_port']  ?? '') ?: 5038;
$user   = trim($cfg['ami_user']   ?? '') ?: 'admin';
$secret = trim($cfg['ami_secret'] ?? '');

if ($secret === '') { echo json_encode(['ok'=>true,'calls'=>[],'note'=>'AMI not configured']); exit; }

$fp = @fsockopen($host, $port, $errno, $errstr, 3);
if (!$fp) { echo json_encode(['ok'=>true,'calls'=>[],'note'=>'AMI unreachable']); exit; }

fwrite($fp, "Action: Login\r\nUsername: {$user}\r\nSecret: {$secret}\r\nEvents: on\r\n\r\n");

$deadline = microtime(true) + 2.5;
$buffer   = '';
$calls    = [];
$seen     = [];

while (microtime(true) < $deadline) {
    $line = @fgets($fp, 1024);
    if ($line === false) { usleep(100000); continue; }
    $buffer .= $line;
    if ($line === "\r\n" || $line === "\n") {
        if (preg_match('/Event:\s*(.+)/i', $buffer, $em)
            && preg_match('/CallerIDNum:\s*(.+)/i', $buffer, $cm)) {
            $event = trim($em[1]);
            $num   = trim($cm[1]);
            if ($num !== '' && strtolower($num) !== 'unknown'
                && (stripos($event, 'newchannel') !== false
                    || stripos($event, 'dial') !== false
                    || stripos($event, 'ring') !== false)) {
                $key = $num . '|' . date('YmdHi');
                if (!isset($seen[$key])) {
                    $seen[$key] = true;
                    /* look up the customer by phone (digits only). */
                    $digits = preg_replace('/\D/', '', $num);
                    $cust = null;
                    if ($digits !== '') {
                        $stmt = $conn->prepare("SELECT id, username, full_name, phone, plan_id, expiry FROM customers WHERE REPLACE(REPLACE(phone,' ',''),'-','') LIKE ? LIMIT 1");
                        if ($stmt) {
                            $like = '%' . $digits . '%';
                            $stmt->bind_param('s', $like);
                            $stmt->execute();
                            $cust = $stmt->get_result()->fetch_assoc();
                            $stmt->close();
                        }
                    }
                    $calls[] = [
                        'id'       => md5($num . microtime()),
                        'number'   => $num,
                        'time'     => date('H:i:s'),
                        'customer' => $cust ? [
                            'id'        => (int)$cust['id'],
                            'username'  => $cust['username'],
                            'name'      => $cust['full_name'],
                            'plan_id'   => (int)$cust['plan_id'],
                            'expiry'    => $cust['expiry'],
                        ] : null,
                    ];
                }
            }
        }
        $buffer = '';
    }
}

fwrite($fp, "Action: Logoff\r\n\r\n");
fclose($fp);

echo json_encode(['ok' => true, 'calls' => $calls]);