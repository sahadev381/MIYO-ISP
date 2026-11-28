<?php
/**
 * customer/renew.php — SELF-SERVICE online renewal for the signed-in customer.
 *
 * The username is ALWAYS resolved from $_SESSION['customer_id'] — it is never
 * taken from the form, so a customer cannot renew somebody else's account.
 * The price and the new expiry are computed by the same server-side helper
 * (pg_quote) that payment/renew_pay.php uses, so the amount shown here is
 * exactly the amount the gateway will be asked to charge.
 *
 * Credentials come from Settings -> Payment API Keys. The page is ALWAYS
 * reachable (plan, prices and offline renewal instructions are useful even
 * before online payment is enabled); checkout buttons appear only for
 * gateways that are enabled, fully configured and have an adapter.
 */
$page_title = 'Renew Plan';
include '../user-config.php';
include '../includes/customer.php';
require_once __DIR__ . '/../includes/csrf.php';
require_once __DIR__ . '/../includes/payment_gateways.php';
require_once __DIR__ . '/../includes/payment_renewal.php';

$cid = (int)$_SESSION['customer_id'];

$stmt = $conn->prepare(
    "SELECT c.username, c.full_name, c.expiry, c.status, c.plan_id,
            p.name AS plan_name, p.speed, p.validity
       FROM customers c
       LEFT JOIN plans p ON p.id = c.plan_id
      WHERE c.id = ? LIMIT 1"
);
$stmt->bind_param('i', $cid);
$stmt->execute();
$cu = $stmt->get_result()->fetch_assoc();
$stmt->close();

if (!$cu || !$cu['username'] || !$cu['plan_id']) {
    include '../includes/user-header.php';
    echo '<div class="cp-alert ca-danger">Your account has no plan assigned. Please contact support before renewing online.</div>';
    echo '</main></body></html>';
    exit;
}

$username = (string)$cu['username'];
$gateways = pg_active($conn);

/* Server-side price / expiry quotes for each offered period. */
$periods = [];
foreach ([1, 3, 6, 12] as $mo) {
    $q = pg_quote($conn, $username, $mo);
    if ($q['ok']) $periods[$mo] = $q;
}

/* Recent online-renewal orders for this customer (read-only). */
$orders = [];
$oq = $conn->prepare(
    "SELECT txn_id, amount, gateway, status, created_at
       FROM wallet_transactions
      WHERE username = ? AND txn_id LIKE 'REN-%'
      ORDER BY id DESC LIMIT 8"
);
if ($oq) {
    $oq->bind_param('s', $username);
    if ($oq->execute()) $orders = $oq->get_result()->fetch_all(MYSQLI_ASSOC);
    $oq->close();
}

$days_left = $cu['expiry'] ? (int)ceil((strtotime($cu['expiry']) - strtotime(date('Y-m-d'))) / 86400) : 0;

include '../includes/user-header.php';
?>
<style>
.rn-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(150px,1fr));gap:10px;margin:4px 0 18px;}
.rn-period{
    border:2px solid var(--cp-border,var(--ds-line));border-radius:11px;padding:13px 12px;
    background:var(--cp-card,var(--ds-surface));cursor:pointer;text-align:center;
    transition:all .15s;user-select:none;
}
.rn-period:hover{border-color:var(--ds-brand);}
.rn-period.sel{border-color:var(--ds-brand);background:color-mix(in srgb, var(--ds-brand) 7%, transparent);}
.rn-period .rn-lbl{font-size:10.5px;font-weight:800;letter-spacing:.5px;text-transform:uppercase;opacity:.65;}
.rn-period .rn-amt{font-size:19px;font-weight:800;margin:5px 0 2px;}
.rn-period .rn-exp{font-size:10.5px;opacity:.7;}
.rn-summary{
    display:flex;flex-wrap:wrap;gap:12px;align-items:center;justify-content:space-between;
    background:var(--cp-soft,var(--ds-surface-2));border:1px solid var(--cp-border,var(--ds-line));
    border-radius:10px;padding:12px 15px;margin-bottom:16px;
}
.rn-summary .rn-total{font-size:22px;font-weight:800;color:var(--ds-brand);}
.rn-summary small{display:block;font-size:11px;opacity:.7;font-weight:600;}
.rn-gateways{display:flex;flex-wrap:wrap;gap:10px;}
.rn-gw{
    display:inline-flex;align-items:center;gap:9px;padding:11px 17px;
    border:1.5px solid var(--cp-border,var(--ds-line));border-radius:10px;
    background:var(--cp-card,var(--ds-surface));color:inherit;font-size:13px;font-weight:700;
    cursor:pointer;transition:all .15s;
}
.rn-gw:hover{border-color:var(--ds-brand);background:color-mix(in srgb, var(--ds-brand) 6%, transparent);}
.rn-gw i{font-size:16px;}
.rn-gw small{display:block;font-size:9.5px;font-weight:700;text-transform:uppercase;opacity:.65;}
.rn-note{font-size:12px;line-height:1.65;opacity:.8;margin:14px 0 0;}
.rn-empty{padding:16px;border:1px dashed var(--cp-border,var(--ds-line));border-radius:10px;font-size:13px;line-height:1.6;}
</style>

<div class="cp-page-header">
    <h2>Renew your plan</h2>
    <p>Your renewal prices are below. Pay online with a digital wallet, or at the office / cash desk.</p>
</div>

<div class="cp-card" style="margin-bottom:16px;">
    <div class="cp-card-head"><strong><i class="fa fa-circle-info"></i> Your subscription</strong></div>
    <div class="cp-card-body">
        <div class="cp-info-row"><span class="cp-info-lbl">Account</span><span class="cp-info-val"><?= htmlspecialchars($username) ?></span></div>
        <div class="cp-info-row"><span class="cp-info-lbl">Plan</span><span class="cp-info-val"><?= htmlspecialchars($cu['plan_name'] ?? '—') ?> <?= $cu['speed'] ? '(' . htmlspecialchars($cu['speed']) . ')' : '' ?></span></div>
        <div class="cp-info-row"><span class="cp-info-lbl">Current expiry</span><span class="cp-info-val"><?= htmlspecialchars($cu['expiry'] ?? '—') ?> <?= $days_left > 0 ? '(' . $days_left . ' days left)' : '(expired)' ?></span></div>
    </div>
</div>

<?php if (empty($periods)): ?>
<div class="cp-card">
    <div class="cp-card-head"><strong><i class="fa fa-circle-info"></i> Renewal</strong></div>
    <div class="cp-card-body">
        <div class="rn-empty">
            Renewal prices are not available for your plan because no price is configured.
            Please <a href="ticket_new.php">contact support</a> or pay at the office / cash desk.
        </div>
    </div>
</div>
<?php else: ?>
<?php $can_pay = !empty($gateways); ?>
<?php if ($can_pay): ?>
<form method="post" action="/isp-system/payment/renew_pay.php" id="rnForm">
    <?= csrf_field() ?>
    <input type="hidden" name="months" id="rnMonths" value="<?= (int)array_key_first($periods) ?>">
<?php endif; ?>

<div class="cp-card" style="margin-bottom:16px;">
    <div class="cp-card-head"><strong><i class="fa fa-calendar-check"></i> <?= $can_pay ? '1. Choose a billing period' : 'Renewal packages &amp; prices' ?></strong></div>
    <div class="cp-card-body">

        <div class="rn-grid">
            <?php foreach ($periods as $mo => $q): ?>
            <div class="rn-period <?= $mo === (int)array_key_first($periods) ? 'sel' : '' ?>"
                 data-months="<?= (int)$mo ?>" onclick="rnSelect(<?= (int)$mo ?>)">
                <div class="rn-lbl"><?= $mo === 1 ? '1 Month' : $mo . ' Months' ?></div>
                <div class="rn-amt">Rs <?= htmlspecialchars(number_format($q['amount'], 0)) ?></div>
                <div class="rn-exp">New expiry <?= htmlspecialchars($q['new_expiry']) ?></div>
            </div>
            <?php endforeach; ?>
        </div>

        <div class="rn-summary">
            <div>
                <small><?= $can_pay ? 'Amount to pay' : 'Price for the selected period' ?></small>
                <span class="rn-total" id="rnTotal">Rs <?= htmlspecialchars(number_format($periods[array_key_first($periods)]['amount'], 2)) ?></span>
            </div>
            <div>
                <small>New expiry date</small>
                <strong id="rnExpiry"><?= htmlspecialchars($periods[array_key_first($periods)]['new_expiry']) ?></strong>
            </div>
        </div>

        <?php if ($can_pay): ?>
        <div class="cp-card-head" style="padding-left:0;border:0;">
            <strong><i class="fa fa-credit-card"></i> 2. Choose how to pay</strong>
        </div>
        <div class="rn-gateways">
            <?php foreach ($gateways as $gk => $gcfg): ?>
            <button type="submit" name="gateway" value="<?= htmlspecialchars($gk, ENT_QUOTES) ?>" class="rn-gw">
                <i class="fa <?= htmlspecialchars($gcfg['icon']) ?>" style="color:<?= htmlspecialchars($gcfg['color']) ?>"></i>
                <span>Pay with <?= htmlspecialchars($gcfg['label']) ?>
                    <small><?= htmlspecialchars(ucfirst($gcfg['environment'])) ?></small>
                </span>
            </button>
            <?php endforeach; ?>
        </div>

        <p class="rn-note">
            <i class="fa fa-shield-halved"></i>
            Your account is extended <strong>only after the payment is confirmed by the wallet</strong>.
            If you cancel or the payment fails, nothing changes and you are not charged a renewal.
            The price is fixed by your plan on the server; it cannot be changed from this page.
        </p>
        <?php endif; ?>
    </div>
</div>

<?php if ($can_pay): ?>
</form>
<?php else: ?>
<div class="cp-card">
    <div class="cp-card-head"><strong><i class="fa fa-store"></i> How to renew right now</strong></div>
    <div class="cp-card-body">
        <div class="rn-empty">
            <strong>Online wallet payment is being set up.</strong> You can still renew today:
            <ol style="margin:10px 0 0;padding-left:20px;line-height:1.9;">
                <li>Note the package and amount above.</li>
                <li>Pay at our office / cash desk, or ask support for the available payment methods.</li>
                <li>Quote your username <code><?= htmlspecialchars($username) ?></code> — your plan is extended as soon as the payment is recorded.</li>
            </ol>
            <div style="margin-top:14px;display:flex;gap:9px;flex-wrap:wrap;">
                <a class="cp-btn cp-btn-primary" href="ticket_new.php"><i class="fa fa-headset"></i> Contact support</a>
                <a class="cp-btn cp-btn-gray" href="invoices.php"><i class="fa fa-file-invoice"></i> My invoices</a>
            </div>
            <br><small>(An administrator can enable online wallets under <strong>Settings &rarr; Payment API Keys</strong>.)</small>
        </div>
    </div>
</div>
<?php endif; ?>
<?php endif; ?>

<?php if (!empty($orders)): ?>
<div class="cp-card">
    <div class="cp-card-head"><strong><i class="fa fa-clock-rotate-left"></i> Recent online payments</strong></div>
    <div class="cp-card-body">
        <table class="cp-table">
            <thead><tr><th>Reference</th><th>Gateway</th><th>Amount</th><th>Status</th><th>Date</th></tr></thead>
            <tbody>
            <?php foreach ($orders as $o): ?>
                <tr>
                    <td style="font-family:monospace;font-size:11.5px;"><?= htmlspecialchars($o['txn_id']) ?></td>
                    <td><?php
                        /* Show the merchant-facing name, not the internal key
                           (e.g. "eSewa" instead of "esewa"). */
                        $gk = (string)$o['gateway'];
                        $gr = pg_registry()[$gk]['label'] ?? '';
                        echo htmlspecialchars($gr !== '' ? $gr : ucfirst($gk));
                    ?></td>
                    <td>Rs <?= htmlspecialchars(number_format((float)$o['amount'], 2)) ?></td>
                    <td><span class="cp-badge <?= $o['status'] === 'paid' ? 'cb-green' : ($o['status'] === 'failed' ? 'cb-red' : 'cb-amber') ?>"><?= htmlspecialchars(ucfirst((string)$o['status'])) ?></span></td>
                    <td><?= htmlspecialchars((string)$o['created_at']) ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>
<?php endif; ?>

<script>
var RN_QUOTES = <?= json_encode(array_map(function ($q) {
    return ['amount' => $q['amount'], 'expiry' => $q['new_expiry']];
}, $periods), JSON_HEX_TAG | JSON_HEX_AMP) ?>;

function rnSelect(mo) {
    var q = RN_QUOTES[mo];
    if (!q) return;
    /* rnMonths only exists when the checkout form is rendered. The price grid
       is still interactive (read-only) when online payment is not set up. */
    var m = document.getElementById('rnMonths');
    if (m) m.value = mo;
    document.getElementById('rnTotal').textContent  = 'Rs ' + Number(q.amount).toLocaleString(undefined, {minimumFractionDigits:2, maximumFractionDigits:2});
    document.getElementById('rnExpiry').textContent = q.expiry;
    document.querySelectorAll('.rn-period').forEach(function (el) {
        el.classList.toggle('sel', parseInt(el.getAttribute('data-months'), 10) === parseInt(mo, 10));
    });
}
</script>

</main></body></html>
