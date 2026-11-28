<?php
/**
 * payment/khalti_verify.php — Khalti return / callback for a WALLET top-up.
 *
 * The browser's token is worthless on its own: it is exchanged with Khalti's
 * /api/v2/payment/verify/ using the SECRET key from Settings -> Payment API
 * Keys. Only a positive server-side confirmation credits the wallet.
 */
require_once __DIR__ . '/_common.php';

$req = array_merge($_GET, $_POST);
$raw = file_get_contents('php://input');
$json = json_decode((string)$raw, true);
if (is_array($json)) $req = array_merge($req, $json);
$isJson = (is_array($json) && $raw !== '' && $raw !== false);

$back = !empty($_SESSION['customer_id'])
    ? '/isp-system/customer/dashboard.php'
    : '/isp-system/index.php';

if (($req['status'] ?? '') === 'failed') {
    pg_legacy_fail($conn, (string)($req['ref'] ?? ''));
    $r = ['ok' => false, 'message' => 'Payment was cancelled or failed. Your wallet was NOT changed.'];
} else {
    pg_require_gateway($conn, 'khalti');
    $ref = pg_legacy_ref_from($req, 'khalti');
    $r = ($ref === '')
        ? ['ok' => false, 'message' => 'Missing payment reference.']
        : pg_legacy_complete($conn, 'khalti', $ref, $req);
}

if ($isJson) {
    header('Content-Type: application/json');
    echo json_encode([
        'status'  => !empty($r['ok']) ? 'success' : 'failed',
        'message' => (string)($r['message'] ?? ''),
    ]);
    exit;
}

pg_legacy_result($r, $back);
