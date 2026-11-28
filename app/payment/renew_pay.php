<?php
/**
 * payment/renew_pay.php — start an ONLINE RENEWAL payment.
 *
 * Called by the "Pay online" block on the user renewal form. Works for both
 * an admin/cashdesk session and a customer-portal session; in the latter case
 * the username is taken from the session so a customer can never pay for (or
 * extend) somebody else's account.
 *
 * The amount and the new expiry are ALWAYS recomputed server-side from the
 * plan. The browser only supplies the number of months, the gateway and —
 * for a plan change — the plan it wants to move to. A request without
 * plan_id is a plain renewal and behaves exactly as it always has; with a
 * plan_id the prorated engine in payment_plan_change.php prices the order
 * (unused days on the current plan credited against the new period).
 */

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/csrf.php';
require_once __DIR__ . '/../includes/payment_gateways.php';
require_once __DIR__ . '/../includes/payment_renewal.php';
require_once __DIR__ . '/../includes/payment_plan_change.php';

csrf_verify();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: /isp-system/renew.php');
    exit;
}

/* ── Identity ───────────────────────────────────────────────────────────── */
$asCustomer = !empty($_SESSION['customer_id']) && empty($_SESSION['user_id']);
$isStaff    = !empty($_SESSION['user_id']);

if (!$asCustomer && !$isStaff) {
    header('Location: /isp-system/index.php');
    exit;
}

$username = '';
if ($asCustomer) {
    $s = $conn->prepare("SELECT username FROM customers WHERE id = ? LIMIT 1");
    if ($s) {
        $cid = (int)$_SESSION['customer_id'];
        $s->bind_param('i', $cid);
        if ($s->execute()) {
            $row = $s->get_result()->fetch_assoc();
            $username = (string)($row['username'] ?? '');
        }
        $s->close();
    }
} else {
    require_once __DIR__ . '/../includes/auth.php';
    if (!canView('customers')) {
        http_response_code(403);
        die('You do not have permission to start a renewal payment.');
    }
    $username = trim((string)($_POST['username'] ?? ''));
}

if ($username === '') die('Invalid renewal request: customer not found.');

/* ── Input ──────────────────────────────────────────────────────────────── */
$months  = (int)($_POST['months'] ?? 0);
$gateway = (string)($_POST['gateway'] ?? '');
$active  = pg_active($conn);

if ($months < 1 || $months > 36) die('Invalid renewal period.');
if (!isset($active[$gateway])) die('This online payment gateway is not available. Please contact support.');

/* A plan change arrives as an optional plan_id on top of months. The id is
   re-validated server-side by the quote — a customer cannot move to a plan
   that does not exist, has no price, or is the plan they are already on. */
$changeTo = (int)($_POST['plan_id'] ?? 0);

if ($changeTo > 0) {
    $order = pg_order_create_change($conn, $username, $changeTo, $months, $gateway);
    if (!$order['ok']) die(htmlspecialchars($order['error']));
    $q = ['plan_name' => $order['plan_name']];
} else {
    $q = pg_quote($conn, $username, $months);
    if (!$q['ok']) die(htmlspecialchars($q['error']));

    /* ── Create the pending order BEFORE leaving the site ───────────────────── */
    $order = pg_order_create($conn, $username, $months, $gateway);
    if (!$order['ok']) die(htmlspecialchars($order['error']));
}

$ref    = $order['ref'];
$amount = $order['amount'];
$cfg    = $active[$gateway];
$urls   = pg_callback_urls();
$total  = number_format($amount, 2, '.', '');
/* Wording for the redirect pages: a plan change moves the account, a
   renewal extends it. */
$verb   = $changeTo > 0 ? 'Switching' : 'Renewing';

/** Minimal, dependency-free redirect page (no admin shell on gateway hops). */
function pg_shell(string $title, string $body): void
{
    echo '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8">'
       . '<meta name="viewport" content="width=device-width,initial-scale=1">'
       . '<title>' . htmlspecialchars($title) . '</title>'
       . '<link rel="stylesheet" href="/isp-system/assets/css/theme.css">'
       . '<style>body{font-family:Inter,system-ui,-apple-system,"Segoe UI",sans-serif;background:#f3f6fa;color:#16233a;margin:0;padding:36px 16px;}'
       . '.pg-box{max-width:520px;margin:0 auto;background:#fff;border:1px solid #dce3ec;border-radius:14px;padding:26px;box-shadow:0 6px 24px rgba(16,35,58,.06);}'
       . 'h1{font-size:19px;margin:0 0 8px;}p{font-size:13.5px;line-height:1.6;color:#48586e;margin:0 0 14px;}'
       . '.pg-amt{font-size:26px;font-weight:800;color:#1e4e8c;margin:10px 0 18px;}'
       . '.pg-btn{display:inline-flex;align-items:center;gap:8px;background:#1e4e8c;color:#fff;border:0;border-radius:9px;padding:11px 18px;font-size:13px;font-weight:700;cursor:pointer;text-decoration:none;}'
       . '.pg-meta{font-size:11.5px;color:#7b889b;margin-top:18px;word-break:break-all;}'
       . '</style></head><body><div class="pg-box">' . $body . '</div></body></html>';
}

/* ── eSewa ──────────────────────────────────────────────────────────────── */
if ($gateway === 'esewa') {
    $success = $urls['renew_success'] . '&gateway=esewa&ref=' . rawurlencode($ref);
    $failure = $urls['renew_failure'] . '&gateway=esewa&ref=' . rawurlencode($ref);
    $action  = pg_esewa_action($cfg);
    $fields  = pg_esewa_fields($cfg, $amount, $ref, $success, $failure);

    $html = '<form id="pgForm" method="POST" action="' . htmlspecialchars($action, ENT_QUOTES) . '">';
    foreach ($fields as $k => $v) {
        $html .= '<input type="hidden" name="' . htmlspecialchars($k, ENT_QUOTES) . '" value="' . htmlspecialchars((string)$v, ENT_QUOTES) . '">';
    }
    $html .= '<noscript><button class="pg-btn" type="submit">Continue to eSewa</button></noscript></form>';

    pg_shell('Redirecting to eSewa',
        '<h1><i class="fa fa-wallet"></i> Redirecting to eSewa…</h1>'
        . '<p>' . $verb . ' <strong>' . htmlspecialchars($username) . '</strong> to ' . htmlspecialchars($q['plan_name']) . ' for ' . $months
        . ' month(s).</p>'
        . '<div class="pg-amt">Rs ' . htmlspecialchars(number_format($amount, 2)) . '</div>'
        . $html
        . '<p class="pg-meta">Order reference: ' . htmlspecialchars($ref) . ' &middot; ' . htmlspecialchars($cfg['environment']) . '</p>'
        . '<script>document.getElementById("pgForm").submit();</script>');
    exit;
}

/* ── Khalti ─────────────────────────────────────────────────────────────── */
if ($gateway === 'khalti') {
    $public = (string)$cfg['values']['public_key'];
    $paisa  = (int)round($amount * 100);
    $return = $urls['renew_return'] . '?gateway=khalti&ref=' . rawurlencode($ref);

    pg_shell('Pay with Khalti',
        '<h1><i class="fa fa-mobile-screen-button"></i> Renew with Khalti</h1>'
        . '<p>' . $verb . ' <strong>' . htmlspecialchars($username) . '</strong> to ' . htmlspecialchars($q['plan_name']) . ' for ' . $months
        . ' month(s).</p>'
        . '<div class="pg-amt">Rs ' . htmlspecialchars(number_format($amount, 2)) . '</div>'
        . '<button type="button" class="pg-btn" id="pgPay"><i class="fa fa-lock"></i> Pay with Khalti</button>'
        . '<form id="pgForm" method="POST" action="' . htmlspecialchars($return, ENT_QUOTES) . '">'
        . csrf_field()
        . '<input type="hidden" name="gateway" value="khalti">'
        . '<input type="hidden" name="ref" value="' . htmlspecialchars($ref, ENT_QUOTES) . '">'
        . '<input type="hidden" name="amount" value="' . $paisa . '">'
        . '<input type="hidden" name="token" id="pgToken" value="">'
        . '</form>'
        . '<p class="pg-meta">Order reference: ' . htmlspecialchars($ref) . ' &middot; ' . htmlspecialchars($cfg['environment']) . '</p>'
        . '<script src="https://khalti.com/static/khalti-checkout.js"></script>'
        . '<script>'
        . 'var cfg={publicKey:' . json_encode($public, JSON_HEX_TAG | JSON_HEX_AMP) . ','
        . 'productIdentity:' . json_encode($ref, JSON_HEX_TAG | JSON_HEX_AMP) . ','
        . 'productName:"Internet Renewal",productUrl:window.location.href,'
        . 'paymentPreference:["KHALTI","EBANKING","MOBILE_BANKING","CONNECT_IPS"],'
        . 'eventHandler:{onSuccess:function(p){document.getElementById("pgToken").value=p.token;'
        . 'document.getElementById("pgForm").submit();},'
        . 'onError:function(e){alert("Payment failed. No changes were made.");},onClose:function(){}}};'
        . 'var checkout=new KhaltiCheckout(cfg);'
        . 'document.getElementById("pgPay").onclick=function(){checkout.show({amount:' . $paisa . '});};'
        . 'checkout.show({amount:' . $paisa . '});'
        . '</script>');
    exit;
}

/* Unreachable today: pg_active() only returns gateways with an adapter. */
die('No checkout adapter is installed for this gateway.');
