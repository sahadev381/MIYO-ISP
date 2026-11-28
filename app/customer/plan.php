<?php
/**
 * customer/plan.php — SELF-SERVICE plan change for the signed-in customer.
 *
 * The customer picks a plan and a billing period; the price shown is a
 * PRORATED quote: the unused, already-paid days on the current plan are
 * credited against the new period's price. The checkout reuses the online
 * renewal flow end to end (payment/renew_pay.php carries an optional
 * plan_id; the gateway confirms; pg_order_complete switches the plan,
 * restarts the cycle from today and updates RADIUS). Nothing is applied
 * until the wallet confirms the payment.
 *
 * The username always comes from $_SESSION['customer_id'] — a customer can
 * only ever change their own plan. Every amount shown is computed by
 * pu_quote() server-side; the charge is re-quoted server-side again when
 * the order is created, so the browser cannot influence the price.
 */
$page_title = 'Change Plan';
include '../user-config.php';
include '../includes/customer.php';
require_once __DIR__ . '/../includes/csrf.php';
require_once __DIR__ . '/../includes/payment_gateways.php';
require_once __DIR__ . '/../includes/payment_renewal.php';
require_once __DIR__ . '/../includes/payment_plan_change.php';

$cid = (int)$_SESSION['customer_id'];

$stmt = $conn->prepare(
    "SELECT c.username, c.expiry, c.grace_days_given, c.plan_id,
            p.name AS plan_name, p.speed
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
    echo '<div class="cp-alert ca-danger">Your account has no plan assigned. Please contact support.</div>';
    echo '</main></body></html>';
    exit;
}

$username = (string)$cu['username'];
$gateways = pg_active($conn);

/* All other plans, each with a prorated quote for 1/3/6/12 months. */
$plans  = [];
$pq    = $conn->query("SELECT id, name, speed, validity FROM plans WHERE id <> " . (int)$cu['plan_id'] . " ORDER BY price_1m ASC, price ASC");
if ($pq) while ($r = $pq->fetch_assoc()) $plans[] = $r;

$periods = [1, 3, 6, 12];
$quotes  = [];   /* [plan_id][months] = pu_quote row */
foreach ($plans as $pl) {
    foreach ($periods as $mo) {
        $q = pu_quote($conn, $username, (int)$pl['id'], $mo);
        if ($q['ok']) $quotes[(int)$pl['id']][$mo] = $q;
    }
}

/* Unused, already-paid days on the current plan (display only; the charge
   is computed by pu_quote at order time). */
$todayTs = strtotime(date('Y-m-d'));
$unused_days = 0;
$curEnd = $cu['expiry'] ? strtotime((string)$cu['expiry']) - (max(0, (int)$cu['grace_days_given']) * 86400) : 0;
if ($curEnd > $todayTs) $unused_days = (int)floor(($curEnd - $todayTs) / 86400);

include '../includes/user-header.php';
?>
<style>
.pl-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(215px,1fr));gap:12px;margin:4px 0 18px;}
.pl-card{
    border:2px solid var(--cp-border,var(--ds-line));border-radius:13px;padding:15px 14px;
    background:var(--cp-card,var(--ds-surface));cursor:pointer;transition:all .15s;user-select:none;
    display:flex;flex-direction:column;
}
.pl-card:hover{border-color:var(--ds-brand);}
.pl-card.sel{border-color:var(--ds-brand);background:color-mix(in srgb, var(--ds-brand) 6%, transparent);box-shadow:0 4px 18px color-mix(in srgb, var(--ds-brand) 14%, transparent);}
.pl-card .pl-name{font-size:15px;font-weight:800;}
.pl-card .pl-speed{font-size:12px;color:var(--ds-ink-3);font-weight:600;margin:2px 0 10px;}
.pl-card .pl-cur{align-self:flex-start;font-size:10px;font-weight:800;letter-spacing:.4px;text-transform:uppercase;
                 background:var(--ds-success-soft);color:var(--ds-success);border-radius:20px;padding:2px 9px;margin-bottom:8px;}
.pl-mo{display:grid;grid-template-columns:repeat(4,1fr);gap:5px;margin-top:auto;}
.pl-mo button{
    border:1px solid var(--cp-border,var(--ds-line));border-radius:8px;background:var(--cp-soft,var(--ds-surface-2));
    color:inherit;padding:7px 2px;font-size:11px;font-weight:700;cursor:pointer;line-height:1.25;transition:all .12s;
}
.pl-mo button small{display:block;font-size:9.5px;font-weight:600;opacity:.7;}
.pl-mo button:hover{border-color:var(--ds-brand);}
.pl-mo button.on{background:var(--ds-brand);border-color:var(--ds-brand);color:#fff;}
.pl-mo button.on small{opacity:.85;}
.pl-summary{
    display:flex;flex-wrap:wrap;gap:14px;align-items:center;justify-content:space-between;
    background:var(--cp-soft,var(--ds-surface-2));border:1px solid var(--cp-border,var(--ds-line));
    border-radius:11px;padding:13px 16px;margin-bottom:16px;
}
.pl-summary .pl-total{font-size:22px;font-weight:800;color:var(--ds-brand);}
.pl-summary small{display:block;font-size:11px;opacity:.7;font-weight:600;}
.pl-credit{color:var(--ds-success);font-weight:700;}
.pl-gateways{display:flex;flex-wrap:wrap;gap:10px;}
.pl-gw{
    display:inline-flex;align-items:center;gap:9px;padding:11px 17px;
    border:1.5px solid var(--cp-border,var(--ds-line));border-radius:10px;
    background:var(--cp-card,var(--ds-surface));color:inherit;font-size:13px;font-weight:700;
    cursor:pointer;transition:all .15s;
}
.pl-gw:hover{border-color:var(--ds-brand);background:color-mix(in srgb, var(--ds-brand) 6%, transparent);}
.pl-gw i{font-size:16px;}
.pl-gw small{display:block;font-size:9.5px;font-weight:700;text-transform:uppercase;opacity:.65;}
.pl-note{font-size:12px;line-height:1.65;opacity:.8;margin:14px 0 0;}
.pl-empty{padding:16px;border:1px dashed var(--cp-border,var(--ds-line));border-radius:10px;font-size:13px;line-height:1.6;}
</style>

<div class="cp-page-header">
    <h2>Change your plan</h2>
    <p>Move to a different package. Your unused days are credited automatically — no loss, no double payment.</p>
</div>

<div class="cp-card" style="margin-bottom:16px;">
    <div class="cp-card-head"><strong><i class="fa fa-circle-info"></i> Your current plan</strong></div>
    <div class="cp-card-body">
        <div class="cp-info-row"><span class="cp-info-lbl">Plan</span><span class="cp-info-val"><?= htmlspecialchars(($cu['plan_name'] ?? '—')) ?> <?= $cu['speed'] ? '(' . htmlspecialchars($cu['speed']) . ')' : '' ?></span></div>
        <div class="cp-info-row"><span class="cp-info-lbl">Current expiry</span><span class="cp-info-val"><?= htmlspecialchars($cu['expiry'] ?? '—') ?></span></div>
        <?php if ($unused_days > 0): ?>
        <div class="cp-info-row"><span class="cp-info-lbl">Unused days</span><span class="cp-info-val pl-credit"><?= $unused_days ?> day<?= $unused_days === 1 ? '' : 's' ?> of credit</span></div>
        <?php endif; ?>
    </div>
</div>

<?php if (empty($plans)): ?>
<div class="cp-card">
    <div class="cp-card-body"><div class="pl-empty">No other packages are available right now. <a href="ticket_new.php">Contact support</a> if you would like to change your plan.</div></div>
</div>
<?php else: ?>
<?php $can_pay = !empty($gateways); ?>
<?php if ($can_pay): ?>
<form method="post" action="/isp-system/payment/renew_pay.php" id="plForm">
    <?= csrf_field() ?>
    <input type="hidden" name="plan_id" id="plPlan" value="">
    <input type="hidden" name="months" id="plMonths" value="">
<?php endif; ?>

<div class="cp-card" style="margin-bottom:16px;">
    <div class="cp-card-head"><strong><i class="fa fa-arrows-rotate"></i> <?= $can_pay ? '1. Choose a package &amp; period' : 'Available packages &amp; prices' ?></strong></div>
    <div class="cp-card-body">

        <div class="pl-grid">
            <?php foreach ($plans as $pl): $pid = (int)$pl['id']; if (empty($quotes[$pid])) continue; ?>
            <div class="pl-card" id="plCard-<?= $pid ?>">
                <div class="pl-name"><?= htmlspecialchars((string)$pl['name']) ?></div>
                <div class="pl-speed"><?= htmlspecialchars((string)$pl['speed']) ?></div>
                <div class="pl-mo">
                    <?php foreach ($periods as $mo): if (empty($quotes[$pid][$mo])) continue; $q = $quotes[$pid][$mo]; ?>
                    <button type="button" data-plan="<?= $pid ?>" data-months="<?= $mo ?>"
                            onclick="plSelect(<?= $pid ?>,<?= $mo ?>)">
                        Rs <?= number_format($q['due'], 0) ?>
                        <small><?= $mo ?> mo</small>
                    </button>
                    <?php endforeach; ?>
                </div>
            </div>
            <?php endforeach; ?>
        </div>

        <div class="pl-summary" id="plSummary" style="display:none;">
            <div>
                <small>Amount to pay</small>
                <span class="pl-total" id="plTotal">—</span>
            </div>
            <div>
                <small><span class="pl-credit" id="plCreditLine">—</span></small>
                <small id="plDetail">—</small>
            </div>
            <div>
                <small>New expiry date</small>
                <strong id="plExpiry">—</strong>
            </div>
        </div>

        <?php if ($can_pay): ?>
        <div class="cp-card-head" style="padding-left:0;border:0;">
            <strong><i class="fa fa-credit-card"></i> 2. Choose how to pay</strong>
        </div>
        <div class="pl-gateways">
            <?php foreach ($gateways as $gk => $gcfg): ?>
            <button type="submit" name="gateway" value="<?= htmlspecialchars($gk, ENT_QUOTES) ?>" class="pl-gw" id="plPay-<?= htmlspecialchars($gk, ENT_QUOTES) ?>" style="display:none;">
                <i class="fa <?= htmlspecialchars($gcfg['icon']) ?>" style="color:<?= htmlspecialchars($gcfg['color']) ?>"></i>
                <span>Pay with <?= htmlspecialchars($gcfg['label']) ?>
                    <small><?= htmlspecialchars(ucfirst($gcfg['environment'])) ?></small>
                </span>
            </button>
            <?php endforeach; ?>
        </div>

        <p class="pl-note">
            <i class="fa fa-shield-halved"></i>
            Your plan switches <strong>only after the payment is confirmed by the wallet</strong>.
            If you cancel or the payment fails, nothing changes and you are not charged.
            The price is fixed by the server; it cannot be changed from this page.
        </p>
        <?php else: ?>
        <p class="pl-note">
            <i class="fa fa-store"></i>
            Online wallet payment is being set up. Note the package and amount above, then pay at our
            office / cash desk quoting your username <code><?= htmlspecialchars($username) ?></code> — your plan
            is switched as soon as the payment is recorded.
        </p>
        <?php endif; ?>
    </div>
</div>

<?php if ($can_pay): ?>
</form>
<?php endif; ?>
<?php endif; ?>

<script>
/* The quotes, exactly as computed server-side above. The checkout form
   posts only the plan id, the months and the gateway — the amount is
   re-quoted server-side when the order is created, so these numbers can
   never be tampered with. */
var PL_QUOTES = <?= json_encode($quotes) ?>;
var PL_GATEWAYS = <?= json_encode(array_keys($gateways)) ?>;
var PL_SEL = null;

function plSelect(planId, months) {
    var q = (PL_QUOTES[planId] || {})[months];
    if (!q) return;
    PL_SEL = { plan: planId, months: months, q: q };

    document.querySelectorAll('.pl-card').forEach(function (c) { c.classList.remove('sel'); });
    var card = document.getElementById('plCard-' + planId);
    if (card) card.classList.add('sel');
    document.querySelectorAll('.pl-mo button').forEach(function (b) { b.classList.remove('on'); });
    var btn = document.querySelector('.pl-mo button[data-plan="' + planId + '"][data-months="' + months + '"]');
    if (btn) btn.classList.add('on');

    var form = document.getElementById('plForm');
    if (form) {
        document.getElementById('plPlan').value = planId;
        document.getElementById('plMonths').value = months;
    }

    /* The credit fully covers the price: there is nothing for a wallet to
       charge, so checkout is hidden and support is offered instead. */
    var covered = q.due <= 0;
    var sum = document.getElementById('plSummary');
    sum.style.display = 'flex';
    document.getElementById('plTotal').textContent = covered ? 'Rs 0' : 'Rs ' + q.due.toFixed(2);
    document.getElementById('plCreditLine').textContent =
        q.credit > 0 ? '− Rs ' + q.credit.toFixed(2) + ' credit for ' + q.unused_days + ' unused day' + (q.unused_days === 1 ? '' : 's')
                     : 'No unused days to credit';
    document.getElementById('plDetail').textContent =
        'Rs ' + q.amount.toFixed(2) + ' for ' + months + ' month' + (months === 1 ? '' : 's') + ' on ' + q.plan_name;
    document.getElementById('plExpiry').textContent = q.new_expiry;

    PL_GATEWAYS.forEach(function (g) {
        var b = document.getElementById('plPay-' + g);
        if (b) b.style.display = covered ? 'none' : 'inline-flex';
    });
    var note = document.getElementById('plCoveredNote');
    if (covered && !note) {
        note = document.createElement('p');
        note.id = 'plCoveredNote';
        note.className = 'pl-note';
        note.innerHTML = '<i class="fa fa-circle-check" style="color:var(--ds-success)"></i> Your unused days cover the whole price. ' +
                         'Please <a href="ticket_new.php">contact support</a> or visit our office to make this switch.';
        sum.parentNode.appendChild(note);
    } else if (note) {
        note.style.display = covered ? '' : 'none';
    }
}
</script>
