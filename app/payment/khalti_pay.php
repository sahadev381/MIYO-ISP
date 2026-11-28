<?php
/**
 * payment/khalti_pay.php — legacy WALLET top-up via Khalti.
 *
 * Credentials come from Settings -> Payment API Keys (encrypted store), not
 * from getenv() placeholders. A pending WAL-... order is created before the
 * widget opens; khalti_verify.php credits it only after server-side
 * confirmation with the secret key.
 */
require_once __DIR__ . '/_common.php';

csrf_verify();
if (empty($_SESSION['user_id']) && empty($_SESSION['customer_id'])) {
    header('Location: /isp-system/index.php');
    exit;
}

$cfg      = pg_require_gateway($conn, 'khalti');
$username = pg_legacy_username($conn);
$amount   = (float)($_POST['amount'] ?? 0);

if ($username === '' || $amount <= 0) die('Invalid request.');

$ref   = pg_legacy_order($conn, $username, $amount, 'khalti');
if ($ref === '') die('Could not start the payment.');

$public = (string)$cfg['values']['public_key'];
$paisa  = (int)round($amount * 100);
$back   = !empty($_SESSION['customer_id'])
    ? '/isp-system/customer/dashboard.php'
    : '/isp-system/index.php';
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>Recharge wallet with Khalti</title>
<link rel="stylesheet" href="/isp-system/assets/css/theme.css">
<style>
body{font-family:Inter,system-ui,sans-serif;background:#f3f6fa;color:#16233a;margin:0;padding:44px 16px;}
.pg-box{max-width:520px;margin:0 auto;background:#fff;border:1px solid #dce3ec;border-radius:14px;padding:28px;}
h1{font-size:19px;margin:0 0 10px;} p{font-size:13.5px;line-height:1.6;color:#48586e;}
.pg-amt{font-size:26px;font-weight:800;color:#5b21b6;margin:10px 0 18px;}
.pg-btn{display:inline-flex;align-items:center;gap:8px;background:#5b21b6;color:#fff;border:0;border-radius:9px;padding:11px 18px;font-size:13px;font-weight:700;cursor:pointer;}
.pg-ref{font-size:11.5px;color:#7b889b;margin-top:18px;word-break:break-all;}
</style>
</head>
<body>
<div class="pg-box">
    <h1><i class="fa fa-mobile-screen-button"></i> Recharge wallet with Khalti</h1>
    <p>Top up wallet for <strong><?= htmlspecialchars($username) ?></strong>.</p>
    <div class="pg-amt">Rs <?= htmlspecialchars(number_format($amount, 2)) ?></div>

    <button type="button" class="pg-btn" id="pgPay"><i class="fa fa-lock"></i> Pay with Khalti</button>

    <form id="pgForm" method="POST" action="khalti_verify.php">
        <?= csrf_field() ?>
        <input type="hidden" name="ref" value="<?= htmlspecialchars($ref, ENT_QUOTES) ?>">
        <input type="hidden" name="amount" value="<?= $paisa ?>">
        <input type="hidden" name="token" id="pgToken" value="">
    </form>
    <p class="pg-ref">Reference: <?= htmlspecialchars($ref) ?> &middot; <?= htmlspecialchars($cfg['environment']) ?></p>
    <p><a href="<?= htmlspecialchars($back, ENT_QUOTES) ?>">Cancel and return</a></p>
</div>

<script src="https://khalti.com/static/khalti-checkout.js"></script>
<script>
var checkout = new KhaltiCheckout({
    publicKey: <?= json_encode($public, JSON_HEX_TAG | JSON_HEX_AMP) ?>,
    productIdentity: <?= json_encode($ref, JSON_HEX_TAG | JSON_HEX_AMP) ?>,
    productName: "Wallet Recharge",
    productUrl: window.location.href,
    paymentPreference: ["KHALTI","EBANKING","MOBILE_BANKING","CONNECT_IPS"],
    eventHandler: {
        onSuccess: function (p) {
            document.getElementById('pgToken').value = p.token;
            document.getElementById('pgForm').submit();
        },
        onError: function () { alert('Payment failed. No changes were made.'); },
        onClose: function () {}
    }
});
document.getElementById('pgPay').onclick = function () { checkout.show({amount: <?= $paisa ?>}); };
checkout.show({amount: <?= $paisa ?>});
</script>
</body>
</html>
