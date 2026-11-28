<?php
/**
 * payment/renew_verify.php — gateway return / callback for ONLINE RENEWAL.
 *
 * This endpoint is reached from the customer's browser after the wallet
 * redirects back. It performs NO CSRF check (the gateway cannot know our
 * token); instead it verifies the gateway's own signature / server-to-server
 * confirmation before crediting anything. See includes/payment_verify.php.
 *
 * A repeated callback is safe: pg_order_complete() is idempotent.
 */

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/payment_gateways.php';
require_once __DIR__ . '/../includes/payment_renewal.php';
require_once __DIR__ . '/../includes/payment_verify.php';

$req = array_merge($_GET, $_POST);

$gateway = (string)($req['gateway'] ?? '');
$ref     = (string)($req['ref'] ?? '');

/* eSewa v2 puts the whole response in a base64 "data" parameter; ePay v1
   uses pid. Recover the reference when a gateway did not echo it back. */
if ($ref === '') {
    if (!empty($req['data'])) {
        $dec = json_decode((string)base64_decode((string)$req['data'], true), true);
        if (is_array($dec) && !empty($dec['transaction_uuid'])) {
            $ref     = (string)$dec['transaction_uuid'];
            $gateway = 'esewa';
        }
    } elseif (!empty($req['pid'])) {
        $ref     = (string)$req['pid'];
        $gateway = 'esewa';
    }
}

/* ── Cancelled / failed ─────────────────────────────────────────────────── */
if (($req['status'] ?? '') === 'failed') {
    if ($ref !== '') pg_order_fail($conn, $ref, 'Gateway reported a failed/cancelled payment.');
    $ok      = false;
    $message = 'Payment was cancelled or failed. Your subscription has NOT been changed.';
    $back    = '/isp-system/customer/dashboard.php';
    $new_exp = '';
    $amount  = 0;
} else {
    $result  = pg_verify_callback($conn, $gateway, $ref, $req);
    $ok      = !empty($result['ok']);
    $message = (string)($result['message'] ?? 'Payment could not be verified.');
    $new_exp = (string)($result['new_expiry'] ?? '');
    $amount  = (float)($result['amount'] ?? 0);
    $user    = (string)($result['username'] ?? ($result['order']['username'] ?? ''));
    $back    = !empty($_SESSION['customer_id'])
        ? '/isp-system/customer/dashboard.php'
        : '/isp-system/renew.php?user=' . rawurlencode($user);
}

?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title><?= $ok ? 'Renewal successful' : 'Payment not completed' ?></title>
<link rel="stylesheet" href="/isp-system/assets/css/theme.css">
<style>
body{font-family:Inter,system-ui,-apple-system,"Segoe UI",sans-serif;background:#f3f6fa;color:#16233a;margin:0;padding:48px 16px;}
.pg-box{max-width:540px;margin:0 auto;background:#fff;border:1px solid #dce3ec;border-radius:14px;padding:32px;box-shadow:0 8px 28px rgba(16,35,58,.07);}
.pg-icon{width:54px;height:54px;border-radius:50%;display:flex;align-items:center;justify-content:center;font-size:24px;margin-bottom:18px;}
.pg-ok{background:#e7f4ed;color:#1e7a52;} .pg-no{background:#fbe9e9;color:#b43535;}
h1{font-size:20px;margin:0 0 10px;} p{font-size:13.5px;line-height:1.65;color:#48586e;margin:0 0 12px;}
.pg-summary{background:#f7f9fc;border:1px solid #e5ebf3;border-radius:10px;padding:14px 16px;margin:18px 0;font-size:13px;}
.pg-summary div{display:flex;justify-content:space-between;gap:12px;padding:5px 0;}
.pg-summary strong{color:#16233a;}
.pg-btn{display:inline-flex;align-items:center;gap:8px;background:#1e4e8c;color:#fff;border:0;border-radius:9px;padding:11px 18px;font-size:13px;font-weight:700;cursor:pointer;text-decoration:none;margin-top:8px;}
.pg-ref{font-size:11.5px;color:#7b889b;margin-top:18px;word-break:break-all;}
</style>
</head>
<body>
<div class="pg-box">
    <div class="pg-icon <?= $ok ? 'pg-ok' : 'pg-no' ?>">
        <i class="fa <?= $ok ? 'fa-check' : 'fa-xmark' ?>"></i>
    </div>
    <h1><?= $ok ? 'Renewal complete' : 'Payment not completed' ?></h1>
    <p><?= htmlspecialchars($message) ?></p>

    <?php if ($ok && ($new_exp !== '' || $amount > 0)): ?>
    <div class="pg-summary">
        <?php if ($amount > 0): ?>
        <div><span>Amount paid</span><strong>Rs <?= htmlspecialchars(number_format($amount, 2)) ?></strong></div>
        <?php endif; ?>
        <?php if ($new_exp !== ''): ?>
        <div><span>New expiry date</span><strong><?= htmlspecialchars($new_exp) ?></strong></div>
        <?php endif; ?>
    </div>
    <?php endif; ?>

    <a class="pg-btn" href="<?= htmlspecialchars($back, ENT_QUOTES) ?>">
        <i class="fa fa-arrow-left"></i> <?= !empty($_SESSION['customer_id']) ? 'Back to my account' : 'Back to renewal' ?>
    </a>
    <?php if ($ref !== ''): ?>
    <p class="pg-ref">Reference: <?= htmlspecialchars($ref) ?></p>
    <?php endif; ?>
</div>
</body>
</html>
