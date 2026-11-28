<?php
/**
 * payment/esewa_verify.php — eSewa return / callback for a WALLET top-up.
 *
 * No CSRF check: eSewa cannot know our token. Instead the exact order
 * reference, amount, merchant code and HMAC signature are verified and the
 * transaction is confirmed with eSewa's own server before anything is
 * credited. See includes/payment_verify.php.
 */
require_once __DIR__ . '/_common.php';

$req  = array_merge($_GET, $_POST);
$back = !empty($_SESSION['customer_id'])
    ? '/isp-system/customer/dashboard.php'
    : '/isp-system/index.php';

$ref = pg_legacy_ref_from($req, 'esewa');

if (($req['status'] ?? '') === 'failed') {
    pg_legacy_fail($conn, $ref);
    pg_legacy_result(
        ['ok' => false, 'message' => 'Payment was cancelled or failed. Your wallet was NOT changed.'],
        $back
    );
    exit;
}

pg_require_gateway($conn, 'esewa');   // exits with a setup hint if not configured

if ($ref === '') {
    pg_legacy_result(['ok' => false, 'message' => 'Missing payment reference.'], $back);
    exit;
}

$r = pg_legacy_complete($conn, 'esewa', $ref, $req);
pg_legacy_result($r, $back);
