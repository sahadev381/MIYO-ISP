<?php
/**
 * payment/esewa_pay.php — legacy WALLET top-up via eSewa.
 *
 * Kept for compatibility. Credentials now come from Settings -> Payment API
 * Keys (encrypted store) instead of the old "YOUR_MERCHANT_CODE" placeholder.
 * The renewal form uses renew_pay.php / renew_verify.php instead.
 */
require_once __DIR__ . '/_common.php';

csrf_verify();
if (empty($_SESSION['user_id']) && empty($_SESSION['customer_id'])) {
    header('Location: /isp-system/index.php');
    exit;
}

$cfg      = pg_require_gateway($conn, 'esewa');
$username = pg_legacy_username($conn);
$amount   = (float)($_POST['amount'] ?? 0);

if ($username === '' || $amount <= 0) die('Invalid request.');

/* Pending row gives the callback a trusted username + amount to credit. */
$ref = pg_legacy_order($conn, $username, $amount, 'esewa');
if ($ref === '') die('Could not start the payment.');

$urls   = pg_callback_urls();
/* Carry the reference in the return URLs as a fallback for gateways that do
   not echo pid/data back. pg_legacy_complete() still re-verifies everything. */
$su = $urls['esewa_success'] . '&ref=' . rawurlencode($ref);
$fu = $urls['esewa_failure'] . '&ref=' . rawurlencode($ref);

$fields = pg_esewa_fields($cfg, $amount, $ref, $su, $fu);
$action = pg_esewa_action($cfg);

$html = '<form id="pgForm" method="POST" action="' . htmlspecialchars($action, ENT_QUOTES) . '">';
foreach ($fields as $k => $v) {
    $html .= '<input type="hidden" name="' . htmlspecialchars($k, ENT_QUOTES)
           . '" value="' . htmlspecialchars((string)$v, ENT_QUOTES) . '">';
}
$html .= '<noscript><button type="submit">Continue to eSewa</button></noscript></form>';

pg_legacy_page('Redirecting to eSewa',
    '<p>Top up wallet for <strong>' . htmlspecialchars($username) . '</strong>: Rs '
    . htmlspecialchars(number_format($amount, 2)) . '</p>' . $html
    . '<script>document.getElementById("pgForm").submit();</script>');
