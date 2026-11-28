<?php
require 'config.php';
require_once __DIR__ . '/../includes/radius_renew.php';
header('Content-Type: application/json');

/* ── Gate 0: module switched off globally ── */
if (!moduleEnabled('cashdesk')) {
    echo json_encode(['status'=>'error','message'=>'Cashdesk module is disabled']); exit;
}

/* ── Gate 1: Must be logged in ── */
if (!isLoggedIn()) {
    echo json_encode(['status'=>'error','message'=>'Not logged in']); exit;
}

/* ── Gate 2: Re-verify cashdesk permission from DB (not just session) ── */
$adm_s   = $conn->real_escape_string($_SESSION['admin']);
$adm_row = $conn->query("
    SELECT id, balance, role, permissions, branch_id
    FROM admins WHERE username='$adm_s' LIMIT 1
")->fetch_assoc();

if (!$adm_row) {
    echo json_encode(['status'=>'error','message'=>'Admin account not found']); exit;
}

$perms = json_decode($adm_row['permissions'] ?? '{}', true);
if (empty($perms['cashdesk'])) {
    echo json_encode(['status'=>'error','message'=>'CashDesk permission required. Contact your manager.']); exit;
}

/* ── Gate 2b: CSRF ──
 * This endpoint moves money: it deducts the cashier's balance, writes an
 * invoice, changes the customer's expiry and drops their PPPoE session.
 * It used to have no CSRF check at all, so any page could POST a renewal
 * using an already-authenticated cashier session.
 *
 * csrf_verify() dies with an HTML 403 page, which fetch().json() cannot
 * parse — so validate inline and answer in JSON (same pattern as
 * bulk_update.php). The token comes from cashdesk/index.php. */
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['status'=>'error','message'=>'POST required.']); exit;
}
$csrf_tok = (string)($_POST['csrf_token'] ?? '');
if ($csrf_tok === '' || empty($_SESSION['csrf_token'])
    || !hash_equals((string)$_SESSION['csrf_token'], $csrf_tok)) {
    http_response_code(403);
    echo json_encode(['status'=>'error','message'=>'Security token expired. Reload CashDesk and try again.']); exit;
}

$is_super   = ($adm_row['role'] === 'superadmin');
$adm_branch = $adm_row['branch_id'] ? (int)$adm_row['branch_id'] : null;
$adm_bal    = (float)$adm_row['balance'];

try {
    /* ── Input ── */
    $username   = trim($_POST['username']    ?? '');
    $plan_id    = (int)($_POST['plan_id']    ?? 0);
    $months     = (int)($_POST['months']     ?? 1);
    $amount     = (float)($_POST['amount']   ?? 0);
    $fin        = (float)($_POST['final_amount'] ?? $amount);
    $disc_type  = in_array($_POST['disc_type']??'', ['none','fixed','percent'])
                    ? $_POST['disc_type'] : 'none';
    $disc_val   = max(0, (float)($_POST['disc_value'] ?? 0));
    $method     = $conn->real_escape_string(trim($_POST['method'] ?? 'cash'));
    $inv_status = in_array($_POST['inv_status']??'', ['paid','unpaid','credit'])
                    ? $_POST['inv_status'] : 'paid';

    if (!$username || !$plan_id || $months < 1)
        throw new Exception("Invalid input — username, plan and months are required.");

    /* ── Gate 3: Sufficient balance ── */
    if ($adm_bal < $fin)
        throw new Exception(
            "Insufficient balance. Your balance is Rs " . number_format($adm_bal) .
            " but this renewal costs Rs " . number_format($fin) .
            ". Ask your manager to top up your balance."
        );

    /* ── Fetch customer ── */
    $u_s  = $conn->real_escape_string($username);
    $cust = $conn->query("SELECT * FROM customers WHERE username='$u_s' LIMIT 1")->fetch_assoc();
    if (!$cust) throw new Exception("Customer '$username' not found.");

    /* ── Gate 4: Branch check — non-superadmin can only renew own branch customers ── */
    if (!$is_super && $adm_branch !== null) {
        $cust_branch = (int)($cust['branch_id'] ?? 0);
        if ($cust_branch !== $adm_branch) {
            throw new Exception(
                "Access denied. Customer '$username' belongs to a different branch. " .
                "You can only renew customers in your branch."
            );
        }
    }

    /* ── Fetch plan ── */
    $plan = $conn->query("SELECT * FROM plans WHERE id=$plan_id")->fetch_assoc();
    if (!$plan) throw new Exception("Plan not found.");

    /* ── Grace deduction ── */
    $grace    = (int)($cust['grace_days_given'] ?? 0);
    $today    = date('Y-m-d');
    $cur_exp  = $cust['expiry'] ?? $today;
    $base_exp = ($grace > 0)
        ? date('Y-m-d', strtotime($cur_exp) - ($grace * 86400))
        : $cur_exp;
    $days     = (int)($plan['validity'] ?? 30) * $months;
    $new_exp  = strtotime($base_exp) < strtotime($today)
        ? date('Y-m-d', strtotime("+{$days} days"))
        : date('Y-m-d', strtotime("{$base_exp} +{$days} days"));

    /* ── Deduct admin balance ── */
    /* Atomic: the WHERE guard stops a race with a concurrent deposit/renewal
       and prevents the balance going negative. */
    $dq = $conn->prepare("UPDATE admins SET balance = balance - ? WHERE id = ? AND balance >= ?");
    $dq->bind_param('did', $fin, $adm_row['id'], $fin);
    $dq->execute();
    if ($dq->affected_rows !== 1) throw new Exception("Insufficient balance (it changed while processing). Please refresh.");
    $new_bal = (float)$conn->query("SELECT balance FROM admins WHERE id={$adm_row['id']}")->fetch_assoc()['balance'];

    /* ── Insert invoice ── */
    $u_s  = $conn->real_escape_string($username);
    $pn_s = $conn->real_escape_string($plan['name']);
    $dt_s = $conn->real_escape_string($disc_type);   /* enum: none/fixed/percent */
    $ex_s = $conn->real_escape_string($new_exp);
    $st_s = $conn->real_escape_string($inv_status);
    $mt_s = $conn->real_escape_string($method);
    $ad_s = $conn->real_escape_string($_SESSION['admin']);
    $pi   = (int)$plan_id;
    $mo   = (int)$months;
    $conn->query("
        INSERT INTO invoices
            (username, plan_id, plan_name, months, amount,
             discount_type, discount_value, final_amount,
             expiry_date, status, payment_method, admin, created_at)
        VALUES
            ('$u_s', $pi, '$pn_s', $mo, $amount,
             '$dt_s', $disc_val, $fin,
             '$ex_s', '$st_s', '$mt_s', '$ad_s', NOW())
    ");
    $inv_id = $conn->insert_id;

    /* Ledger entry (table from migration.sql) — never break a renewal over logging */
    try {
        $neg = -$fin; $bef = $new_bal + $fin; $rt = 'renewal'; $rn = "Renewal $username ($months mo)";
        $lg = $conn->prepare("INSERT INTO admin_balance_log
            (admin_id, admin_username, type, amount, balance_before, balance_after, ref_id, note, created_by)
            VALUES (?,?,?,?,?,?,?,?,?)");
        $lg->bind_param('issdddiss', $adm_row['id'], $_SESSION['admin'], $rt, $neg, $bef, $new_bal, $inv_id, $rn, $_SESSION['admin']);
        $lg->execute();
    } catch (Throwable $e) { error_log('cashdesk ledger: '.$e->getMessage()); }

    /* ── Update customer ── */
    $conn->query("
        UPDATE customers SET
            expiry='$new_exp', status='active', blocked=0, plan_id=$plan_id,
            grace_used=0, grace_days_given=0, grace_given_at=NULL, grace_expiry_before=NULL
        WHERE username='$u_s'
    ");

    /* ── Update RADIUS ──
     * Expiration + clearing any hold/inactive Auth-Type=Reject. Cashdesk used
     * to write only Expiration, so a renewed held customer stayed rejected. */
    $radius_state = radius_apply_renewal($conn, $username, $new_exp);
    if (!$radius_state['ok']) {
        error_log('cashdesk/renew.php: RADIUS renewal write failed for ' . $username
                . ' — ' . ($radius_state['error'] ?? 'unknown'));
    }

    $speed_s = $conn->real_escape_string($plan['speed'] ?? '');
    if ($speed_s) {
        $conn->query("DELETE FROM radreply WHERE username='$u_s' AND attribute='Mikrotik-Rate-Limit'");
        $conn->query("INSERT INTO radreply (username,attribute,op,value) VALUES ('$u_s','Mikrotik-Rate-Limit',':=','$speed_s')");
    }

    /* ── Notify the customer ──
     *
     * Wrapped in its own try/catch on purpose. This endpoint returns JSON, and
     * the outer catch would turn any notification hiccup into
     * {"status":"error"} — reporting a failed renewal that actually succeeded.
     * The money has moved and the expiry is set; the customer's SMS is the
     * least important thing happening here.
     */
    $notify_summary = ['sent' => 0, 'failed' => 0, 'skipped' => 0, 'detail' => ''];
    try {
        require_once __DIR__ . '/../includes/notify.php';
        $notify_cust = $cust;
        $notify_cust['expiry']    = $new_exp;
        $notify_cust['plan_name'] = $plan['name'] ?? '';
        $nr = notify_event('renew', $notify_cust, [
            'amount'     => number_format((float)$fin, 0),
            'months'     => (int)$months,
            'invoice_id' => (int)$inv_id,
            'period_key' => 'inv-' . (int)$inv_id,
        ]);
        $bad = array_values(array_filter($nr['results'] ?? [], fn($r) => empty($r['ok'])));
        $notify_summary = [
            'sent'    => (int)($nr['sent']    ?? 0),
            'failed'  => (int)($nr['failed']  ?? 0),
            'skipped' => (int)($nr['skipped'] ?? 0),
            'detail'  => implode('; ', array_map(
                fn($r) => ($r['channel'] ?: 'system') . ' — ' . $r['detail'], $bad)),
        ];
    } catch (Throwable $e) {
        error_log('cashdesk renew notify: ' . $e->getMessage());
        $notify_summary['detail'] = 'exception: ' . $e->getMessage();
    }

    /* ── Force re-authentication so the renewal takes effect immediately ──
     * RADIUS only applies Framed-Pool / rate-limit at auth time, so without
     * this the customer keeps the EXPIRED pool address (10.10.10.x) and the
     * old speed until their ONT happens to reconnect. */
    $kick_detail = '';
    try {
        require_once __DIR__ . '/../includes/session_kick.php';
        $kicked = pppoe_kick($conn, $username, $kick_detail);

        /* Cashdesk had no audit trail at all. A cashier taking money and then
           forcibly dropping the customer's session is exactly the kind of
           action that has to be traceable, so record it — but never let a
           logging failure break a renewal that already took the cash. */
        if ($kicked > 0) {
            try {
                require_once __DIR__ . '/../includes/logger.php';
                if (class_exists('Logger')) {
                    Logger::setDB($conn);
                    Logger::activity(
                        (int)($_SESSION['admin_id'] ?? 0),
                        $_SESSION['admin'] ?? 'cashdesk',
                        'CashDesk', 'RECONNECT', $username,
                        'Post-renewal session reset — ' . $kick_detail
                    );
                }
            } catch (Throwable $le) {
                error_log('cashdesk renew activity log: ' . $le->getMessage());
            }
        }
    } catch (Throwable $e) {
        error_log('cashdesk renew kick: ' . $e->getMessage());
        $kick_detail = 'exception: ' . $e->getMessage();
    }

    echo json_encode([
        'status'     => 'success',
        'invoice_id' => $inv_id,
        'expiry'     => $new_exp,
        'balance'    => $new_bal,
        'grace_used' => $grace,
        'notify'     => $notify_summary,
        'reconnect'  => $kick_detail,
    ]);

} catch (Exception $e) {
    echo json_encode(['status' => 'error', 'message' => $e->getMessage()]);
}
