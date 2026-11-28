<?php
require_once 'config.php';
if (!class_exists('Logger')) { require_once 'includes/logger.php'; }
if (isset($conn)) Logger::setDB($conn);
require_once 'includes/auth.php';
require_once __DIR__ . '/includes/csrf.php';
require_once __DIR__ . '/includes/radius_renew.php';
require_once __DIR__ . '/includes/payment_gateways.php';
csrf_verify();

$page_title = "Renew Customer";
$active     = "recharge";

/* ── User ── */
$username = trim($_GET['user'] ?? $_POST['username'] ?? '');
if (!$username) die("No user specified. <a href='users.php'>Back</a>");

$user = $conn->query("SELECT * FROM customers WHERE username='" . $conn->real_escape_string($username) . "'")->fetch_assoc();
if (!$user) die("User not found.");

$plan = $conn->query("SELECT * FROM plans WHERE id=" . (int)$user['plan_id'])->fetch_assoc();
if (!$plan) die("No plan assigned to this user.");

/* Gateways configured under Settings -> Payment API Keys. Only fully
   configured gateways with a checkout adapter are offered here. */
$online_gateways = pg_active($conn);

/* Is this the first-ever invoice? */
$inv_count = $conn->query("SELECT COUNT(*) c FROM invoices WHERE username='" . $conn->real_escape_string($username) . "'")->fetch_assoc()['c'];
$is_new    = ($inv_count == 0);

/* One-time items (only shown for first invoice) */
$plan_items_res = $conn->query("SELECT * FROM plan_items WHERE status='active' ORDER BY category, name");
$plan_items_all = ($plan_items_res && $plan_items_res->num_rows > 0) ? $plan_items_res->fetch_all(MYSQLI_ASSOC) : [];

/* Load per-plan price overrides for this plan */
$plan_id_current = (int)($plan['id'] ?? 0);
$plan_item_overrides = [];
if ($plan_id_current && !empty($plan_items_all)) {
    $pr_res = $conn->query("SELECT item_id, price FROM plan_item_prices WHERE plan_id=$plan_id_current");
    if ($pr_res) while ($pr = $pr_res->fetch_assoc())
        $plan_item_overrides[$pr['item_id']] = (float)$pr['price'];
}
/* Apply plan-specific price to each item */
foreach ($plan_items_all as &$pit) {
    if (isset($plan_item_overrides[$pit['id']]))
        $pit['effective_price'] = $plan_item_overrides[$pit['id']];
    else
        $pit['effective_price'] = (float)$pit['price'];
}
unset($pit);

/* Period prices */
$price_1m  = (float)($plan['price_1m']  ?? $plan['price']);
$price_3m  = ($plan['price_3m']  !== null && $plan['price_3m']  !== '') ? (float)$plan['price_3m']  : null;
$price_6m  = ($plan['price_6m']  !== null && $plan['price_6m']  !== '') ? (float)$plan['price_6m']  : null;
$price_12m = ($plan['price_12m'] !== null && $plan['price_12m'] !== '') ? (float)$plan['price_12m'] : null;

$msg = ''; $msg_type = '';

/* ── DELETE HISTORY ── */
if (isset($_GET['del_history'])) {
    $rid = (int)$_GET['del_history'];
    $recharge = $conn->query("SELECT * FROM recharge WHERE id=$rid")->fetch_assoc();
    if ($recharge) {
        $uname = $conn->real_escape_string($recharge['username']);
        $months = (int)$recharge['months'];
        $p = $conn->query("SELECT p.validity FROM customers c JOIN plans p ON c.plan_id=p.id WHERE c.username='$uname'")->fetch_assoc();
        if ($p) {
            $days = $p['validity'] * $months;
            $conn->query("UPDATE customers SET expiry=DATE_SUB(expiry, INTERVAL $days DAY) WHERE username='$uname'");
        }
        $conn->query("DELETE FROM recharge WHERE id=$rid");
        $conn->query("DELETE FROM invoices WHERE username='$uname' AND months=$months ORDER BY id DESC LIMIT 1");
    }
    header("Location: user_view.php?user=" . urlencode($username) . "&tab=renew");
    exit;
}

/* ── DELETE INVOICE ── */
if (isset($_GET['del_invoice'])) {
    $inv_id = (int)$_GET['del_invoice'];
    $inv    = $conn->query("SELECT * FROM invoices WHERE id=$inv_id")->fetch_assoc();
    if ($inv) {
        $uname  = $conn->real_escape_string($inv['username']);
        $months = (int)$inv['months'];
        $p      = $conn->query("SELECT p.validity FROM customers c JOIN plans p ON c.plan_id=p.id WHERE c.username='$uname'")->fetch_assoc();
        if ($p) {
            $days = $p['validity'] * $months;
            $conn->query("UPDATE customers SET expiry=DATE_SUB(expiry, INTERVAL $days DAY) WHERE username='$uname'");
        }
        $conn->query("DELETE FROM invoices WHERE id=$inv_id");
        $conn->query("DELETE FROM recharge WHERE id=$inv_id");
    }
    header("Location: user_view.php?user=" . urlencode($username) . "&tab=renew");
    exit;
}

/* ── RENEW ── */
if (isset($_POST['renew']) || isset($_POST['renew_credit'])) {
    $months         = (int)$_POST['months'];
    $payment_method = $conn->real_escape_string($_POST['payment_method'] ?? 'cash');
    $txn_id         = $conn->real_escape_string($_POST['txn_id'] ?? '');
    $discount_type  = in_array($_POST['discount_type'] ?? '', ['fixed','percent']) ? $_POST['discount_type'] : 'none';
    $discount_value = max(0, (float)($_POST['discount_value'] ?? 0));
    $installation   = $is_new ? max(0, (float)($_POST['installation_charge'] ?? 0)) : 0;
    $device         = $is_new ? max(0, (float)($_POST['device_charge'] ?? 0))        : 0;

    if ($months < 1) {
        $msg = "Please select a valid number of months.";
        $msg_type = 'danger';
    } else {
        /* ── CashDesk & Balance check ──
         * Non-superadmin must have cashdesk enabled AND sufficient balance.
         * Balance is deducted after successful renewal.
         */
        $admin_ok    = true;
        $admin_error = '';

        if (!isSuperAdmin()) {
            if (!hasCashDesk()) {
                $admin_ok    = false;
                $admin_error = 'You do not have CashDesk permission to collect payments. Contact your manager.';
            } else {
                /* Fetch current admin balance */
                $adm_row = $conn->query("SELECT id, balance FROM admins WHERE username='"
                    . $conn->real_escape_string($_SESSION['username']) . "' LIMIT 1")->fetch_assoc();
                $adm_id      = (int)($adm_row['id']      ?? 0);
                $adm_balance = (float)($adm_row['balance'] ?? 0);

                /* Calculate final_amount early to check against balance */
                $base_1m_pre = (float)($plan['price_1m'] ?? $plan['price']);
                $period_pre  = match((int)$months) {
                    3  => ($plan['price_3m']  !== null && $plan['price_3m']  !== '') ? (float)$plan['price_3m']  : $base_1m_pre * 3,
                    6  => ($plan['price_6m']  !== null && $plan['price_6m']  !== '') ? (float)$plan['price_6m']  : $base_1m_pre * 6,
                    12 => ($plan['price_12m'] !== null && $plan['price_12m'] !== '') ? (float)$plan['price_12m'] : $base_1m_pre * 12,
                    default => $base_1m_pre * $months,
                };
                $disc_type_pre  = in_array($_POST['discount_type'] ?? '', ['fixed','percent']) ? $_POST['discount_type'] : 'none';
                $disc_val_pre   = max(0, (float)($_POST['discount_value'] ?? 0));
                $inst_pre       = $is_new ? max(0, (float)($_POST['installation_charge'] ?? 0)) : 0;
                $dev_pre        = $is_new ? max(0, (float)($_POST['device_charge']       ?? 0)) : 0;
                $subtotal_pre   = $period_pre + $inst_pre + $dev_pre;
                $disc_amt_pre   = ($disc_type_pre === 'percent') ? ($subtotal_pre * $disc_val_pre / 100) : $disc_val_pre;
                $final_pre      = max(0, $subtotal_pre - $disc_amt_pre);

                if ($adm_balance < $final_pre) {
                    $admin_ok    = false;
                    $admin_error = 'Insufficient balance. Your balance is <strong>Rs ' . number_format($adm_balance) . '</strong> but this renewal costs <strong>Rs ' . number_format($final_pre) . '</strong>. Please top up your balance first.';
                }
            }
        }

        if (!$admin_ok) {
            $msg      = $admin_error;
            $msg_type = 'danger';
        } else { /* proceed with renewal */
        /* Period-specific pricing — use plan price_Xm columns if set */
        $base_1m = (float)($plan['price_1m'] ?? $plan['price']);
        $period_price = match((int)$months) {
            3  => ($plan['price_3m']  !== null && $plan['price_3m']  !== '') ? (float)$plan['price_3m']  : $base_1m * 3,
            6  => ($plan['price_6m']  !== null && $plan['price_6m']  !== '') ? (float)$plan['price_6m']  : $base_1m * 6,
            12 => ($plan['price_12m'] !== null && $plan['price_12m'] !== '') ? (float)$plan['price_12m'] : $base_1m * 12,
            default => $base_1m * $months,
        };

        /* Add selected one-time items (first invoice only) */
        $items_total = 0;
        $selected_items = [];
        if ($is_new && !empty($_POST['items'])) {
            $item_ids = array_map('intval', (array)$_POST['items']);
            foreach ($item_ids as $iid) {
                $irow = $conn->query("SELECT * FROM plan_items WHERE id=$iid AND status='active'")->fetch_assoc();
                if ($irow) {
                    /* Use plan-specific price if available */
                    $ppr = $conn->query("SELECT price FROM plan_item_prices WHERE item_id=$iid AND plan_id=$plan_id_current LIMIT 1")->fetch_assoc();
                    $irow['effective_price'] = $ppr ? (float)$ppr['price'] : (float)$irow['price'];
                    $items_total += $irow['effective_price'];
                    $selected_items[] = $irow;
                }
            }
        }

        $base_price = $period_price;
        $subtotal   = $base_price + $installation + $device + $items_total;

        $discount_amount = ($discount_type === 'percent')
            ? ($subtotal * $discount_value / 100)
            : $discount_value;
        $final_amount = max(0, $subtotal - $discount_amount);

        /* ── New expiry — deduct any grace days given this cycle ──
         *
         * Example: plan=30 days, grace=3 days given
         *   current_expiry = Jul 11 (Jul 8 original + 3 grace)
         *   base = Jul 11 − 3 grace = Jul 8
         *   new_expiry = Jul 8 + 30 = Aug 7  ✅ (not Aug 10)
         *
         * If already expired: start fresh from today, no grace deduction.
         */
        $today          = strtotime(date('Y-m-d'));
        $current_expiry = strtotime($user['expiry']);

        /* Read grace_days_given safely (column may need migration) */
        $gdr = $conn->query("SELECT grace_days_given FROM customers WHERE username='"
                . $conn->real_escape_string($username) . "' LIMIT 1");
        $grace_days_given = ($gdr && $gdr->num_rows > 0)
            ? (int)($gdr->fetch_assoc()['grace_days_given'] ?? 0) : 0;

        if ($current_expiry >= $today) {
            /* Subtract grace days from base, never below today */
            $base = max($today, $current_expiry - ($grace_days_given * 86400));
        } else {
            /* Already expired — start from today, ignore grace */
            $base             = $today;
            $grace_days_given = 0;
        }

        $new_expiry    = date('Y-m-d', $base + ($plan['validity'] * 86400 * $months));

        /* Invoice status */
        $invoice_status = isset($_POST['renew_credit']) ? 'credit'
            : ($is_new ? 'unpaid' : 'paid');

        /* Update customer + reset grace fields for new cycle */
        $conn->query("UPDATE customers SET
            expiry='$new_expiry',
            status='active',
            blocked=0,
            grace_used=0,
            grace_days_given=0,
            grace_given_at=NULL,
            grace_expiry_before=NULL
            WHERE username='" . $conn->real_escape_string($username) . "'");

        /* RADIUS: move Expiration into the future AND drop any hold/inactive
           hard reject. Both are required by the EXPIRED-pool model — see
           includes/radius_renew.php. Previously the Reject was only cleared
           for static users, so a held PPPoE customer renewed from this page
           was still refused at authentication. */
        $radius_state = radius_apply_renewal($conn, $username, $new_expiry);
        if (!$radius_state['ok']) {
            error_log('renew.php: RADIUS renewal write failed for ' . $username
                    . ' — ' . ($radius_state['error'] ?? 'unknown'));
        }

        /* Radius speed */
        $conn->query("DELETE FROM radreply WHERE username='" . $conn->real_escape_string($username) . "'");
        $speed = $conn->real_escape_string($plan['speed']);
        $conn->query("INSERT INTO radreply (username,attribute,op,value) VALUES ('" . $conn->real_escape_string($username) . "','Mikrotik-Rate-Limit',':=','$speed')");

        /* Invoice */
        /* `admin` used to be omitted, so every payment taken from this form was
           stored as the column default 'admin' — the cash report could not say
           who took the money. Record the signed-in operator, like cashdesk does. */
        $inv_admin = (string)($_SESSION['username'] ?? 'admin');
        $stmt = $conn->prepare("
            INSERT INTO invoices
                (username,plan_id,plan_name,amount,months,status,expiry_date,admin,created_at,
                 payment_method,txn_id,discount_type,discount_value,
                 installation_charge,device_charge,final_amount)
            VALUES (?,?,?,?,?,?,?,?,NOW(),?,?,?,?,?,?,?)
        ");
        $stmt->bind_param("sisdissssssdddd",
            $username, $plan['id'], $plan['name'],
            $subtotal, $months, $invoice_status, $new_expiry, $inv_admin,
            $payment_method, $txn_id,
            $discount_type, $discount_value,
            $installation, $device, $final_amount
        );
        $stmt->execute();
        $inv_id = $stmt->insert_id;
        $stmt->close();

        /* Save one-time items */
        if (!empty($selected_items)) {
            foreach ($selected_items as $sit) {
                $sn = $conn->real_escape_string($sit['name']);
                $sp = (float)($sit['effective_price'] ?? $sit['price']);
                $conn->query("INSERT INTO invoice_items (invoice_id,item_id,item_name,price)
                    VALUES ($inv_id,{$sit['id']},'$sn','$sp')");
            }
        }

        /* Recharge */
        $conn->query("INSERT INTO recharge (username,amount,months,created_at) VALUES ('" . $conn->real_escape_string($username) . "',$final_amount,$months,NOW())");

        /* Refresh */
        $user    = $conn->query("SELECT * FROM customers WHERE username='" . $conn->real_escape_string($username) . "'")->fetch_assoc();
        $inv_count++;
        $is_new  = false;
        $msg     = "✅ Renewed successfully! New expiry: <strong>$new_expiry</strong> — Amount: <strong>Rs " . number_format($final_amount) . "</strong>";
        $msg_type = 'success';

        /* ── Deduct from admin balance (non-superadmin only) ── */
        if (!isSuperAdmin() && hasCashDesk() && isset($adm_id) && $adm_id > 0) {
            $stmt_adm = $conn->prepare("UPDATE admins SET balance = GREATEST(0, balance - ?) WHERE id = ?");
            $stmt_adm->bind_param("di", $final_amount, $adm_id);
            $stmt_adm->execute();
        }

        /* ── Log renewal activity ── */
        Logger::activity(
            $_SESSION['user_id']   ?? 0,
            $_SESSION['username']  ?? 'admin',
            'Customer',
            'RENEW',
            $username,
            "Renewed $months month(s) — Rs " . number_format($final_amount) . " — New expiry: $new_expiry",
            null,
            [
                'months'        => $months,
                'plan'          => $plan['name'] ?? '',
                'amount'        => $final_amount,
                'new_expiry'    => $new_expiry,
                'payment_method'=> $payment_method ?? '',
                'invoice_status'=> $invoice_status ?? '',
                'admin'         => $_SESSION['username'] ?? '',
            ]
        );

        /* ── Notify the customer that the renewal went through ──
         *
         * $user was refreshed above, so its expiry is already the new one.
         * period_key ties the notification to the invoice: if this same
         * invoice is ever replayed, the customer is not messaged twice.
         */
        require_once __DIR__ . '/includes/notify.php';
        $notify_cust = $user;
        $notify_cust['plan_name'] = $plan['name'] ?? '';
        $notify_res = notify_event('renew', $notify_cust, [
            'amount'     => number_format((float)$final_amount, 0),
            'months'     => (int)$months,
            'invoice_id' => (int)$inv_id,
            'period_key' => 'inv-' . (int)$inv_id,
        ]);

        /* Never claim the receipt went out when it did not. The old code threw
           the result away, so "event switched off", "customer has no email"
           and a real SMTP failure all looked identical: a clean success
           banner and no mail. */
        $notify_bad = array_values(array_filter(
            $notify_res['results'] ?? [],
            fn($r) => empty($r['ok'])
        ));
        if ($notify_bad) {
            $msg .= ' — <span style="color:#b45309;">⚠ receipt not sent: '
                  . htmlspecialchars(implode('; ', array_map(
                        fn($r) => ($r['channel'] ?: 'system') . ' — ' . $r['detail'],
                        $notify_bad
                    )))
                  . '</span>';
        }

        /* ── Static users: unblock on MikroTik (whitelist, remove from blacklist) ── */
        $u_conn = $user['connection_type'] ?? 'pppoe';
        $u_sip  = $user['static_ip']       ?? '';
        if ($u_conn === 'static' && $u_sip) {
            require_once 'includes/mikrotik_static.php';
            mikrotik_whitelist_add($conn, $username, $u_sip);
            /* Auth-Type=Reject is already cleared for every connection type
               by radius_apply_renewal() above — no special case here. */
        }

        /* ── Force re-authentication so the renewal actually takes effect ──
         *
         * FreeRADIUS only hands out Framed-Pool / Mikrotik-Rate-Limit at
         * authentication time. An expired customer's live session is sitting
         * on the EXPIRED pool address (10.10.10.x) and keeps it — plus the old
         * speed — until the ONT happens to reconnect, which can be days.
         * Dropping the session makes MikroTik re-auth immediately. */
        require_once __DIR__ . '/includes/session_kick.php';
        $kick_detail = '';
        $kicked = pppoe_kick($conn, $username, $kick_detail);

        if ($kicked > 0) {
            $msg .= ' — <span style="color:#0369a1;">session reset, customer reconnects with a normal pool IP</span>';
            Logger::activity(
                $_SESSION['user_id']  ?? 0,
                $_SESSION['username'] ?? 'admin',
                'Customer', 'RECONNECT', $username,
                'Post-renewal session reset — ' . $kick_detail
            );
        }

        } /* end admin_ok else */
    }
}

/* ── Pagination for history ── */
$h_page     = max(1, (int)($_GET['hpage'] ?? 1));
$h_per_page = 10;
$h_total    = $conn->query("SELECT COUNT(*) c FROM recharge WHERE username='" . $conn->real_escape_string($username) . "'")->fetch_assoc()['c'];
$h_pages    = max(1, ceil($h_total / $h_per_page));
$h_page     = min($h_page, $h_pages);
$h_offset   = ($h_page - 1) * $h_per_page;

$history = $conn->query("
    SELECT r.*, i.payment_method, i.txn_id, i.final_amount, i.status AS inv_status,
           i.discount_type, i.discount_value, i.installation_charge, i.device_charge
    FROM recharge r
    LEFT JOIN invoices i ON i.username=r.username AND i.months=r.months
        AND ABS(TIMESTAMPDIFF(MINUTE, i.created_at, r.created_at)) < 2
    WHERE r.username='" . $conn->real_escape_string($username) . "'
    ORDER BY r.created_at DESC
    LIMIT $h_per_page OFFSET $h_offset
");
?>

<style>
/* ── Renew page ── */
.renew-wrap { max-width: 1100px; }

/* Info hero */
.renew-hero {
    display: flex;
    align-items: center;
    gap: 14px;
    padding: 16px 20px;
    background: var(--bg-card);
    border: 1px solid var(--border-color);
    border-radius: 14px;
    margin-bottom: 20px;
    flex-wrap: wrap;
    box-shadow: var(--shadow-sm);
}

.renew-hero-avatar {
    width: 50px; height: 50px;
    border-radius: 12px;
    background: linear-gradient(135deg, #2563eb, #7c3aed);
    display: flex; align-items: center; justify-content: center;
    font-size: 20px; font-weight: 700; color: #fff;
    flex-shrink: 0;
}

.renew-hero-info { flex: 1; min-width: 160px; }
.renew-hero-info h3 { margin: 0; font-size: 16px; color: var(--text-primary); }
.renew-hero-info p  { margin: 3px 0 0; font-size: 12px; color: var(--text-muted); }

.renew-hero-stats {
    display: flex; gap: 20px; flex-wrap: wrap;
}

.rhs {
    display: flex; flex-direction: column; align-items: center;
    padding: 8px 16px;
    background: var(--bg-table-row-alt);
    border-radius: 10px;
    border: 1px solid var(--border-color);
    min-width: 100px;
    text-align: center;
}

.rhs-label { font-size: 10px; font-weight: 700; text-transform: uppercase; letter-spacing: 0.5px; color: var(--text-muted); margin-bottom: 4px; }
.rhs-value { font-size: 15px; font-weight: 700; color: var(--text-primary); }

/* Section card */
.renew-section {
    background: var(--bg-card);
    border: 1px solid var(--border-color);
    border-radius: 14px;
    overflow: hidden;
    margin-bottom: 20px;
    box-shadow: var(--shadow-sm);
}

.renew-section-head {
    display: flex; align-items: center; justify-content: space-between;
    padding: 14px 20px;
    border-bottom: 1px solid var(--border-color);
    background: linear-gradient(90deg, rgba(37,99,235,0.06), transparent);
}

.renew-section-head h3 {
    margin: 0; font-size: 14px; font-weight: 700;
    color: var(--text-primary);
    display: flex; align-items: center; gap: 9px;
}

/* Form fields */
.renew-form-grid {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(200px, 1fr));
    gap: 14px;
    padding: 18px 20px;
}

.rf-field { display: flex; flex-direction: column; gap: 5px; }
.rf-label {
    font-size: 11.5px; font-weight: 600;
    color: var(--text-secondary);
    display: flex; align-items: center; gap: 6px;
    text-transform: uppercase; letter-spacing: 0.4px;
}
.rf-label i { font-size: 12px; }
.rf-input {
    padding: 9px 12px;
    border-radius: 8px;
    border: 1.5px solid var(--border-input);
    background: var(--bg-input);
    color: var(--text-primary);
    font-size: 13px;
    font-family: var(--font-sans);
    outline: none;
    transition: border-color 0.18s, box-shadow 0.18s;
}
.rf-input:focus {
    border-color: #3b82f6;
    box-shadow: 0 0 0 3px rgba(59,130,246,0.13);
    background: var(--bg-input-focus);
}

/* Price preview box */
.price-preview {
    margin: 0 20px 18px;
    padding: 14px 18px;
    background: linear-gradient(135deg, rgba(37,99,235,0.07), rgba(124,58,237,0.07));
    border: 1px solid rgba(37,99,235,0.18);
    border-radius: 10px;
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(130px, 1fr));
    gap: 12px;
}

.pp-item { display: flex; flex-direction: column; gap: 3px; }
.pp-item .pp-lbl { font-size: 10px; font-weight: 700; text-transform: uppercase; letter-spacing: 0.5px; color: var(--text-muted); }
.pp-item .pp-val { font-size: 18px; font-weight: 700; color: var(--text-primary); }
.pp-item .pp-val.highlight { color: #16a34a; }
.pp-item .pp-val.discount  { color: #dc2626; }

/* Action buttons */
.renew-actions {
    padding: 14px 20px 18px;
    display: flex; gap: 10px; flex-wrap: wrap;
    border-top: 1px solid var(--border-color);
}

/* History table */
.rh-table { width: 100%; border-collapse: collapse; font-size: 12.5px; }
.rh-table th {
    padding: 10px 13px; text-align: left;
    background-color:transparent;background-image:var(--ds-grad-table-head); color:var(--ds-brand-active);
    font-size: 11px; font-weight: 700;
    text-transform: uppercase; letter-spacing: 0.4px;
}
.rh-table th:first-child { border-radius: 0; }
.rh-table td {
    padding: 10px 13px;
    border-bottom: 1px solid var(--border-table);
    color: var(--text-table);
    background: var(--bg-table-row);
    vertical-align: middle;
}
.rh-table tr:last-child td { border-bottom: none; }
.rh-table tr:hover td { background: var(--bg-table-row-hover); }

/* Pagination */
.rh-pagination {
    display: flex; align-items: center; justify-content: space-between;
    padding: 12px 20px;
    border-top: 1px solid var(--border-color);
    flex-wrap: wrap; gap: 10px;
}

.rh-page-info { font-size: 12px; color: var(--text-muted); }

.rh-page-btns { display: flex; gap: 4px; align-items: center; }

.rpb {
    display: inline-flex; align-items: center; justify-content: center;
    min-width: 32px; height: 32px; padding: 0 8px;
    border-radius: 7px; font-size: 12.5px; font-weight: 500;
    border: 1.5px solid var(--border-color);
    background: var(--bg-card); color: var(--text-primary);
    text-decoration: none; transition: all 0.15s; cursor: pointer;
}
.rpb:hover    { background: #2563eb; color: #fff; border-color: #2563eb; text-decoration: none; }
.rpb.active   { background: #2563eb; color: #fff; border-color: #2563eb; font-weight: 700; }
.rpb.disabled { opacity: 0.35; pointer-events: none; }

/* Status badge */
.inv-status {
    display: inline-flex; align-items: center; gap: 4px;
    padding: 2px 8px; border-radius: 20px;
    font-size: 10px; font-weight: 700; text-transform: uppercase;
}
.is-paid    { background: #dcfce7; color: #16a34a; }
.is-credit  { background: #fef9c3; color: #92400e; }
.is-unpaid  { background: #fee2e2; color: #dc2626; }

/* ── Online payment (Settings -> Payment API Keys) ─────────────────────── */
.rf-online {
    margin: 0 20px 18px;
    border: 1.5px solid var(--border-color, #dce3ec);
    border-radius: 10px;
    background: var(--bg-input, #f8fafc);
    padding: 14px 16px;
}
.rf-online-head { display: flex; align-items: flex-start; gap: 10px; margin-bottom: 12px; }
.rf-online-head > i { color: #2563eb; font-size: 16px; margin-top: 2px; }
.rf-online-head strong { display: block; font-size: 13px; color: var(--text-primary); }
.rf-online-head span  {
    display: block; font-size: 11.5px; color: var(--text-muted);
    line-height: 1.5; margin-top: 3px;
}
.rf-online-btns { display: flex; flex-wrap: wrap; gap: 8px; }
.rf-online-btn {
    display: inline-flex; align-items: center; gap: 7px;
    padding: 9px 14px; border-radius: 9px; cursor: pointer;
    border: 1.5px solid var(--border-input, #d1d9e0);
    background: var(--bg-card, #fff); color: var(--text-primary);
    font-size: 12.5px; font-weight: 700; transition: all .15s;
}
.rf-online-btn:hover:not(:disabled) { border-color: #2563eb; background: rgba(37,99,235,.07); }
.rf-online-btn:disabled { opacity: .45; cursor: not-allowed; }
.rf-online-btn small {
    font-size: 9.5px; font-weight: 700; text-transform: uppercase;
    color: var(--text-muted); border: 1px solid var(--border-color);
    border-radius: 20px; padding: 1px 6px;
}
.rf-online-note { font-size: 11px; color: var(--text-muted); margin: 10px 0 0; line-height: 1.5; }
</style>

<?php if ($msg): ?>
<div style="padding:11px 16px;border-radius:10px;margin-bottom:16px;display:flex;align-items:center;gap:10px;font-size:13px;
    background:<?= $msg_type==='success'?'rgba(16,185,129,0.1)':'rgba(239,68,68,0.1)' ?>;
    border:1px solid <?= $msg_type==='success'?'rgba(16,185,129,0.3)':'rgba(239,68,68,0.3)' ?>;
    color:<?= $msg_type==='success'?'#16a34a':'#dc2626' ?>;">
    <i class="fa fa-<?= $msg_type==='success'?'check-circle':'circle-exclamation' ?>"></i>
    <?= $msg ?>
</div>
<?php endif; ?>

<div class="renew-wrap">

<!-- ── User info hero ── -->
<?php
/* ── Grace state for hero ── */
$rn_gdr      = $conn->query("SELECT grace_used,grace_days_given,grace_given_at FROM customers WHERE username='".$conn->real_escape_string($username)."' LIMIT 1");
$rn_grace    = ($rn_gdr && $rn_gdr->num_rows > 0) ? $rn_gdr->fetch_assoc() : [];
$rn_g_used   = (int)($rn_grace['grace_used']       ?? 0);
$rn_g_days   = (int)($rn_grace['grace_days_given']  ?? 0);
$rn_g_at     = $rn_grace['grace_given_at']           ?? null;
$rn_exp_ts   = !empty($user['expiry']) ? strtotime($user['expiry']) : 0;
$rn_today_ts = strtotime(date('Y-m-d'));
/* Grace live = flag set AND expiry still in future */
$rn_g_live   = ($rn_g_used === 1 && $rn_exp_ts >= $rn_today_ts);
/* Expiry colour */
$rn_ecol = $rn_g_live ? '#f59e0b' : ($rn_exp_ts >= $rn_today_ts ? '#16a34a' : '#dc2626');
/* Status badge */
if ($rn_g_live) { $rn_sc = 'is-credit'; $rn_sl = 'Grace Active'; }
elseif ($rn_exp_ts >= $rn_today_ts && $user['status']==='active') { $rn_sc = 'is-paid'; $rn_sl = 'Active'; }
else { $rn_sc = 'is-unpaid'; $rn_sl = 'Expired'; }
?>

<div class="renew-hero">
    <div class="renew-hero-avatar">
        <?= strtoupper(substr($user['full_name'] ?: $username, 0, 1)) ?>
    </div>
    <div class="renew-hero-info">
        <h3><?= htmlspecialchars($user['full_name'] ?: $username) ?></h3>
        <p>
            <i class="fa fa-at" style="margin-right:3px;"></i><?= htmlspecialchars($username) ?>
            &nbsp;·&nbsp;
            <i class="fa fa-wifi" style="margin-right:3px;"></i><?= htmlspecialchars($plan['name']) ?>
            &nbsp;·&nbsp;
            <i class="fa fa-gauge-high" style="margin-right:3px;"></i><?= htmlspecialchars($plan['speed']) ?>
        </p>
    </div>
    <div class="renew-hero-stats">

        <!-- EXPIRY -->
        <div class="rhs">
            <div class="rhs-label"><i class="fa fa-calendar-days"></i> Expiry</div>
            <div class="rhs-value" style="color:<?= $rn_ecol ?>;line-height:1.4;">
                <?= htmlspecialchars($user['expiry'] ?? 'N/A') ?>
                <?php if ($rn_g_live && $rn_g_days > 0): ?>
                <div style="margin-top:3px;">
                    <span style="background:rgba(245,158,11,0.13);border:1px solid rgba(245,158,11,0.35);
                        color:#f59e0b;padding:2px 8px;border-radius:20px;font-size:10px;font-weight:700;
                        display:inline-flex;align-items:center;gap:4px;">
                        <i class="fa fa-clock" style="font-size:8px;"></i>
                        +<?= $rn_g_days ?>d grace · deducted on next renew
                    </span>
                </div>
                <?php endif; ?>
            </div>
        </div>

        <!-- STATUS -->
        <div class="rhs">
            <div class="rhs-label"><i class="fa fa-circle-dot"></i> Status</div>
            <div class="rhs-value">
                <span class="inv-status <?= $rn_sc ?>">
                    <?php if ($rn_g_live): ?><i class="fa fa-clock" style="font-size:9px;"></i><?php endif; ?>
                    <?= $rn_sl ?>
                </span>
            </div>
        </div>

        <!-- GRACE chip — read-only display only -->
        <div class="rhs" style="min-width:120px;">
            <div class="rhs-label"><i class="fa fa-shield-halved"></i> Grace Days</div>
            <div class="rhs-value">
                <?php if ($rn_g_live && $rn_g_days > 0): ?>
                    <span style="background:rgba(245,158,11,0.1);border:1px solid rgba(245,158,11,0.3);
                        color:#f59e0b;padding:3px 10px;border-radius:20px;font-size:13px;font-weight:800;
                        display:inline-flex;align-items:center;gap:5px;">
                        <i class="fa fa-clock" style="font-size:10px;"></i>
                        <?= $rn_g_days ?> days
                    </span>
                    <div style="font-size:10px;color:#f59e0b;margin-top:4px;font-weight:600;">
                        Will be deducted on this renewal
                    </div>
                <?php else: ?>
                    <span style="font-size:16px;font-weight:800;color:var(--text-muted);">0</span>
                    <div style="font-size:10.5px;color:var(--text-muted);margin-top:2px;">
                        No grace given this cycle
                    </div>
                <?php endif; ?>
            </div>
        </div>

        <!-- WALLET -->
        <div class="rhs">
            <div class="rhs-label"><i class="fa fa-wallet"></i> Wallet</div>
            <div class="rhs-value">Rs <?= number_format($user['wallet'] ?? 0) ?></div>
        </div>

        <!-- PLAN PRICE -->
        <div class="rhs">
            <div class="rhs-label"><i class="fa fa-tag"></i> Plan Price</div>
            <div class="rhs-value">Rs <?= number_format($plan['price']) ?>/mo</div>
        </div>
    </div>
</div>

<!-- ── CashDesk Balance Notice ── -->
<?php if (!isSuperAdmin()): ?>
    <?php
    $adm_info = $conn->query("SELECT balance FROM admins WHERE username='"
        . $conn->real_escape_string($_SESSION['username']) . "' LIMIT 1")->fetch_assoc();
    $adm_bal  = (float)($adm_info['balance'] ?? 0);
    $has_cd   = hasCashDesk();
    ?>
    <?php if (!$has_cd): ?>
    <div style="display:flex;align-items:center;gap:12px;padding:14px 18px;
        background:rgba(239,68,68,.08);border:1px solid rgba(239,68,68,.25);
        border-radius:12px;margin-bottom:16px;font-size:13px;color:#dc2626;">
        <i class="fa fa-circle-xmark" style="font-size:20px;flex-shrink:0;"></i>
        <div>
            <strong>CashDesk Not Enabled</strong><br>
            <span style="font-size:12px;">You do not have CashDesk permission. Ask your manager to enable it before you can process renewals.</span>
        </div>
    </div>
    <?php else: ?>
    <div style="display:flex;align-items:center;justify-content:space-between;gap:12px;padding:13px 18px;
        background:<?= $adm_bal > 0 ? 'rgba(22,163,74,.08)' : 'rgba(239,68,68,.08)' ?>;
        border:1px solid <?= $adm_bal > 0 ? 'rgba(22,163,74,.25)' : 'rgba(239,68,68,.25)' ?>;
        border-radius:12px;margin-bottom:16px;">
        <div style="display:flex;align-items:center;gap:10px;">
            <i class="fa fa-wallet" style="font-size:20px;color:<?= $adm_bal > 0 ? '#16a34a' : '#dc2626' ?>;flex-shrink:0;"></i>
            <div>
                <div style="font-size:12px;font-weight:700;color:var(--text-muted);text-transform:uppercase;letter-spacing:.4px;">Your CashDesk Balance</div>
                <div style="font-size:20px;font-weight:800;color:<?= $adm_bal > 0 ? '#16a34a' : '#dc2626' ?>;">Rs <?= number_format($adm_bal) ?></div>
            </div>
        </div>
        <?php if ($adm_bal <= 0): ?>
        <div style="font-size:12px;color:#dc2626;font-weight:600;">
            <i class="fa fa-triangle-exclamation"></i> Insufficient balance — cannot process renewal
        </div>
        <?php endif; ?>
    </div>
    <?php endif; ?>
<?php endif; ?>

<!-- ── Renew Form Section ── -->
<div class="renew-section" id="renewSection" style="display:none;">
    <div class="renew-section-head">
        <h3>
            <i class="fa fa-rotate-right" style="color:#2563eb;"></i>
            Renew Plan — <?= htmlspecialchars($plan['name']) ?>
        </h3>
        <button onclick="toggleRenewForm(false)" class="btn btn-secondary" style="padding:5px 12px;font-size:12px;">
            <i class="fa fa-xmark"></i> Cancel
        </button>
    </div>

    <form method="post" id="renewForm">
        <input type="hidden" name="username" value="<?= htmlspecialchars($username) ?>">

        <div class="renew-form-grid">
            <div class="rf-field" style="grid-column:1/-1;">
                <label class="rf-label"><i class="fa fa-calendar-check"></i> Billing Period <span style="color:#ef4444;">*</span></label>
                <input type="hidden" name="months" id="rfMonths" value="">
                <div style="display:flex;gap:8px;flex-wrap:wrap;margin-top:4px;">
                    <?php
                    $p1m  = (float)($plan['price_1m']  ?? $plan['price']);
                    $p3m  = ($plan['price_3m']  !== null && $plan['price_3m']  !== '') ? (float)$plan['price_3m']  : null;
                    $p6m  = ($plan['price_6m']  !== null && $plan['price_6m']  !== '') ? (float)$plan['price_6m']  : null;
                    $p12m = ($plan['price_12m'] !== null && $plan['price_12m'] !== '') ? (float)$plan['price_12m'] : null;
                    $periods = [
                        [1,  $p1m,  '1 Month'],
                        [3,  $p3m,  '3 Months'],
                        [6,  $p6m,  '6 Months'],
                        [12, $p12m, '12 Months'],
                    ];
                    foreach ($periods as [$mo, $pr, $lbl]):
                        $eff = $pr !== null ? $pr : ($p1m * $mo);
                        $save = ($pr !== null && $pr < $p1m * $mo) ? round($p1m * $mo - $pr) : 0;
                    ?>
                    <div class="period-card" id="pc<?= $mo ?>"
                         onclick="selectPeriod(<?= $mo ?>, <?= $eff ?>)"
                         style="cursor:pointer;padding:10px 16px;border-radius:10px;border:2px solid var(--border-color);background:var(--bg-input,#f8fafc);text-align:center;min-width:100px;transition:all .15s;user-select:none;">
                        <div style="font-size:11.5px;font-weight:700;color:var(--text-muted);text-transform:uppercase;letter-spacing:.4px;"><?= $lbl ?></div>
                        <div style="font-size:17px;font-weight:800;color:var(--text-primary);margin-top:3px;">Rs <?= number_format($eff) ?></div>
                        <?php if ($save > 0): ?>
                        <div style="font-size:10px;color:#16a34a;font-weight:700;margin-top:2px;">Save Rs <?= number_format($save) ?></div>
                        <?php elseif ($pr === null): ?>
                        <div style="font-size:10px;color:var(--text-muted);margin-top:2px;"><?= $mo ?> × Rs <?= number_format($p1m) ?></div>
                        <?php endif; ?>
                    </div>
                    <?php endforeach; ?>
                </div>
                <div style="margin-top:10px;display:flex;align-items:center;gap:8px;">
                    <span style="font-size:12px;color:var(--text-muted);">Custom:</span>
                    <input type="number" id="customMonths" min="1" max="24" placeholder="e.g. 2"
                        style="width:70px;padding:6px 10px;border-radius:8px;border:1.5px solid var(--border-input,#d1d9e0);background:var(--bg-input);color:var(--text-primary);font-size:13px;outline:none;"
                        oninput="selectCustom(this.value)">
                    <span style="font-size:12px;color:var(--text-muted);">months (× Rs <?= number_format($p1m) ?>/mo)</span>
                </div>
            </div>

            <div class="rf-field">
                <label class="rf-label"><i class="fa fa-credit-card"></i> Payment Method</label>
                <select name="payment_method" class="rf-input">
                    <option value="cash">💵 Cash</option>
                    <option value="bank">🏦 Bank Transfer</option>
                    <option value="khalti">🔵 Khalti</option>
                    <option value="esewa">🟢 eSewa</option>
                    <option value="cheque">📄 Cheque</option>
                </select>
            </div>

            <div class="rf-field">
                <label class="rf-label"><i class="fa fa-hashtag"></i> Transaction ID</label>
                <input type="text" name="txn_id" class="rf-input" placeholder="Optional">
            </div>

            <div class="rf-field">
                <label class="rf-label"><i class="fa fa-percent"></i> Discount Type</label>
                <select name="discount_type" id="rfDiscType" class="rf-input" onchange="toggleDiscount();updatePreview();">
                    <option value="none">None</option>
                    <option value="fixed">Fixed (Rs)</option>
                    <option value="percent">Percent (%)</option>
                </select>
            </div>

            <div class="rf-field" id="rfDiscValueWrap" style="display:none;">
                <label class="rf-label"><i class="fa fa-tag"></i> Discount Value</label>
                <input type="number" name="discount_value" id="rfDiscValue" class="rf-input" value="0" min="0" oninput="updatePreview()">
            </div>

            <?php if ($is_new): ?>
            <div class="rf-field">
                <label class="rf-label"><i class="fa fa-screwdriver-wrench"></i> Installation Charge</label>
                <input type="number" name="installation_charge" id="rfInstall" class="rf-input" value="0" min="0" oninput="updatePreview()">
            </div>
            <div class="rf-field">
                <label class="rf-label"><i class="fa fa-router"></i> Device Charge</label>
                <input type="number" name="device_charge" id="rfDevice" class="rf-input" value="0" min="0" oninput="updatePreview()">
            </div>
            <?php endif; ?>
        </div>

        <!-- Live price preview -->
        <div class="price-preview" id="pricePreview" style="display:none;">
            <div class="pp-item">
                <div class="pp-lbl"><i class="fa fa-money-bill"></i> Base Price</div>
                <div class="pp-val" id="ppBase">Rs 0</div>
            </div>
            <?php if ($is_new): ?>
            <div class="pp-item">
                <div class="pp-lbl"><i class="fa fa-plus"></i> Extra Charges</div>
                <div class="pp-val" id="ppExtra">Rs 0</div>
            </div>
            <?php endif; ?>
            <div class="pp-item">
                <div class="pp-lbl"><i class="fa fa-equals"></i> Subtotal</div>
                <div class="pp-val" id="ppSubtotal">Rs 0</div>
            </div>
            <div class="pp-item">
                <div class="pp-lbl"><i class="fa fa-scissors"></i> Discount</div>
                <div class="pp-val discount" id="ppDiscount">— Rs 0</div>
            </div>
            <div class="pp-item">
                <div class="pp-lbl"><i class="fa fa-check-circle"></i> Final Amount</div>
                <div class="pp-val highlight" id="ppFinal">Rs 0</div>
            </div>
            <div class="pp-item">
                <div class="pp-lbl"><i class="fa fa-calendar"></i> New Expiry</div>
                <div class="pp-val" id="ppExpiry" style="font-size:13px;">—</div>
            </div>
        </div>

        <div class="renew-actions">
            <button type="submit" name="renew" value="1" class="btn btn-primary btn-lg"
                <?= (!isSuperAdmin() && !hasCashDesk()) ? 'disabled style="opacity:.5;cursor:not-allowed;"' : '' ?>>
                <i class="fa fa-check-circle"></i> Renew (Paid)
            </button>
            <button type="submit" name="renew_credit" value="1" class="btn btn-lg"
                style="background:#f59e0b;color:#fff;">
                <i class="fa fa-clock"></i> Renew (Credit)
            </button>
        </div>

        <?php if (!empty($online_gateways)): ?>
        <!-- Online payment — credentials come from Settings -> Payment API Keys.
             These buttons POST to payment/renew_pay.php via formaction, so the
             manual/credit renewal handler above is never triggered. -->
        <div class="rf-online">
            <div class="rf-online-head">
                <i class="fa fa-shield-halved"></i>
                <div>
                    <strong>Pay online — customer pays at checkout</strong>
                    <span>The account is renewed automatically only after the wallet confirms the
                          payment. Nothing changes if the payment fails or is cancelled.</span>
                </div>
            </div>
            <div class="rf-online-btns">
                <?php foreach ($online_gateways as $pg_key => $pg_cfg): ?>
                <button type="submit" name="gateway" value="<?= htmlspecialchars($pg_key, ENT_QUOTES) ?>"
                        formaction="/isp-system/payment/renew_pay.php"
                        data-online-pay="1" class="rf-online-btn"
                        <?= (!isSuperAdmin() && !hasCashDesk()) ? 'disabled title="You do not have permission to start a payment"' : '' ?>>
                    <i class="fa <?= htmlspecialchars($pg_cfg['icon']) ?>"
                       style="color:<?= htmlspecialchars($pg_cfg['color']) ?>"></i>
                    Pay with <?= htmlspecialchars($pg_cfg['label']) ?>
                    <small><?= htmlspecialchars(ucfirst($pg_cfg['environment'])) ?></small>
                </button>
                <?php endforeach; ?>
            </div>
            <p class="rf-online-note">
                The amount is recalculated server-side from the plan for the selected billing period;
                discounts and manual transaction IDs entered above do not apply to online payments.
            </p>
        </div>
        <?php endif; ?>

    <?php echo csrf_field(); ?>
</form>
</div>

<!-- ── Renewal History ── -->
<div class="renew-section">
    <div class="renew-section-head">
        <h3>
            <i class="fa fa-clock-rotate-left" style="color:#8b5cf6;"></i>
            Renewal History
            <span style="background:rgba(37,99,235,0.12);color:#2563eb;padding:1px 9px;border-radius:20px;font-size:11px;font-weight:700;">
                <?= $h_total ?>
            </span>
        </h3>
        <?php if (canEdit('customers')): ?>
        <button onclick="toggleRenewForm(true)" class="btn btn-primary" style="padding:7px 14px;font-size:12.5px;" id="btnOpenRenew">
            <i class="fa fa-rotate-right"></i> New Renewal
        </button>
        <?php endif; ?>
    </div>

    <?php if ($h_total === 0): ?>
    <div style="text-align:center;padding:40px 20px;color:var(--text-muted);">
        <i class="fa fa-receipt" style="font-size:38px;display:block;margin-bottom:12px;color:#cbd5e1;"></i>
        <p style="font-size:14px;font-weight:600;margin:0 0 5px;">No renewal history yet</p>
        <p style="font-size:12px;margin:0;">Click <strong>New Renewal</strong> above to create the first one.</p>
    </div>
    <?php else: ?>

    <div style="overflow-x:auto;">
    <table class="rh-table">
        <thead>
        <tr>
            <th>#</th>
            <th><i class="fa fa-hashtag"></i> ID</th>
            <th><i class="fa fa-calendar-check"></i> Date</th>
            <th><i class="fa fa-calendar-days"></i> Months</th>
            <th><i class="fa fa-money-bill-wave"></i> Amount</th>
            <th><i class="fa fa-tag"></i> Discount</th>
            <th><i class="fa fa-circle-check"></i> Final</th>
            <th><i class="fa fa-credit-card"></i> Method</th>
            <th><i class="fa fa-circle-info"></i> Status</th>
            <th><i class="fa fa-gear"></i></th>
        </tr>
        </thead>
        <tbody>
        <?php
        $row_num = ($h_page - 1) * $h_per_page + 1;
        while ($h = $history->fetch_assoc()):
            $disc_text = ($h['discount_type'] && $h['discount_type'] !== 'none' && $h['discount_value'] > 0)
                ? '— Rs ' . number_format($h['discount_value']) . ($h['discount_type']==='percent'?' %':'')
                : '—';
            $status_cls  = match($h['inv_status'] ?? '') { 'paid'=>'is-paid', 'credit'=>'is-credit', default=>'is-unpaid' };
            $status_lbl  = ucfirst($h['inv_status'] ?? 'N/A');
            $method_icon = match($h['payment_method'] ?? '') {
                'bank'   => 'fa-building-columns', 'khalti'  => 'fa-circle',
                'esewa'  => 'fa-circle',            'cheque'  => 'fa-file-lines',
                default  => 'fa-money-bill'
            };
        ?>
        <tr>
            <td style="color:var(--text-muted);font-size:11px;font-weight:700;"><?= $row_num++ ?></td>
            <td style="font-family:monospace;font-size:11.5px;color:#64748b;">#<?= $h['id'] ?></td>
            <td style="white-space:nowrap;font-size:12px;"><?= date('d M Y H:i', strtotime($h['created_at'])) ?></td>
            <td>
                <span style="background:rgba(37,99,235,0.1);color:#2563eb;padding:2px 9px;border-radius:20px;font-size:11px;font-weight:700;">
                    <?= $h['months'] ?> mo
                </span>
            </td>
            <td style="font-weight:600;">Rs <?= number_format($h['amount']) ?></td>
            <td style="color:#dc2626;font-size:12px;"><?= $disc_text ?></td>
            <td style="font-weight:700;color:#16a34a;">Rs <?= number_format($h['final_amount'] ?? $h['amount']) ?></td>
            <td>
                <span style="display:inline-flex;align-items:center;gap:5px;font-size:12px;color:var(--text-secondary);">
                    <i class="fa <?= $method_icon ?>"></i>
                    <?= ucfirst($h['payment_method'] ?? '—') ?>
                </span>
            </td>
            <td><span class="inv-status <?= $status_cls ?>"><?= $status_lbl ?></span></td>
            <td>
                <?php if (canEdit('customers')): ?>
                <a href="?user=<?= urlencode($username) ?>&del_history=<?= $h['id'] ?>&hpage=<?= $h_page ?>"
                   onclick="return confirm('Delete this renewal? The expiry will be rolled back.')"
                   class="btn-icon btn-delete" title="Delete">
                    <i class="fa fa-trash"></i>
                </a>
                <?php endif; ?>
            </td>
        </tr>
        <?php endwhile; ?>
        </tbody>
    </table>
    </div>

    <!-- Pagination -->
    <?php if ($h_pages > 1): ?>
    <div class="rh-pagination">
        <div class="rh-page-info">
            Showing <?= ($h_page-1)*$h_per_page+1 ?>–<?= min($h_page*$h_per_page,$h_total) ?> of <?= $h_total ?> records
            &nbsp;·&nbsp; Page <?= $h_page ?> of <?= $h_pages ?>
        </div>
        <div class="rh-page-btns">
            <?php
            $base_url = '?user=' . urlencode($username) . '&tab=renew&hpage=';
            /* Prev */
            if ($h_page > 1)
                echo '<a href="' . $base_url . ($h_page-1) . '" class="rpb" title="Previous"><i class="fa fa-chevron-left" style="font-size:10px;"></i></a>';
            else
                echo '<span class="rpb disabled"><i class="fa fa-chevron-left" style="font-size:10px;"></i></span>';

            /* Page numbers */
            $start = max(1, $h_page - 2);
            $end   = min($h_pages, $h_page + 2);
            if ($start > 1) { echo '<a href="'.$base_url.'1" class="rpb">1</a>'; if ($start > 2) echo '<span class="rpb disabled" style="border:none;background:none;">…</span>'; }
            for ($i = $start; $i <= $end; $i++) echo '<a href="'.$base_url.$i.'" class="rpb'.($i==$h_page?' active':'').'">'.$i.'</a>';
            if ($end < $h_pages) { if ($end < $h_pages-1) echo '<span class="rpb disabled" style="border:none;background:none;">…</span>'; echo '<a href="'.$base_url.$h_pages.'" class="rpb">'.$h_pages.'</a>'; }

            /* Next */
            if ($h_page < $h_pages)
                echo '<a href="' . $base_url . ($h_page+1) . '" class="rpb" title="Next"><i class="fa fa-chevron-right" style="font-size:10px;"></i></a>';
            else
                echo '<span class="rpb disabled"><i class="fa fa-chevron-right" style="font-size:10px;"></i></span>';
            ?>
        </div>
    </div>
    <?php endif; ?>

    <?php endif; /* h_total > 0 */ ?>
</div>

</div><!-- /renew-wrap -->

<script>
const PLAN_PRICE    = <?= (float)($plan['price_1m'] ?? $plan['price']) ?>;
const PLAN_VALIDITY = <?= (int)$plan['validity'] ?>;
const CURRENT_EXPIRY = '<?= $user['expiry'] ?>';
const IS_NEW        = <?= $is_new ? 'true' : 'false' ?>;
const GRACE_DAYS    = <?= (int)($user['grace_days_given'] ?? 0) ?>;

/* Period prices from DB — null means use 1m×months */
const PERIOD_PRICES = {
    1:  <?= number_format((float)($plan['price_1m'] ?? $plan['price']), 2, '.', '') ?>,
    3:  <?= $p3m  !== null ? number_format($p3m,  2, '.', '') : 'null' ?>,
    6:  <?= $p6m  !== null ? number_format($p6m,  2, '.', '') : 'null' ?>,
    12: <?= $p12m !== null ? number_format($p12m, 2, '.', '') : 'null' ?>,
};

function getPeriodPrice(months) {
    months = parseInt(months);
    if (PERIOD_PRICES[months] !== undefined && PERIOD_PRICES[months] !== null)
        return PERIOD_PRICES[months];
    return PLAN_PRICE * months;
}

function selectPeriod(months, price) {
    document.getElementById('rfMonths').value = months;
    /* Clear custom input */
    document.getElementById('customMonths').value = '';
    /* Highlight selected card */
    document.querySelectorAll('.period-card').forEach(function(el) {
        el.style.borderColor = 'var(--border-color)';
        el.style.background  = 'var(--bg-input, #f8fafc)';
        el.querySelector('div:nth-child(2)').style.color = 'var(--text-primary)';
    });
    var card = document.getElementById('pc' + months);
    if (card) {
        card.style.borderColor = '#2563eb';
        card.style.background  = 'rgba(37,99,235,0.07)';
        card.querySelector('div:nth-child(2)').style.color = '#2563eb';
    }
    updatePreview();
}

function selectCustom(val) {
    var mo = parseInt(val);
    if (!mo || mo < 1) return;
    document.getElementById('rfMonths').value = mo;
    /* Deselect period cards */
    document.querySelectorAll('.period-card').forEach(function(el) {
        el.style.borderColor = 'var(--border-color)';
        el.style.background  = 'var(--bg-input, #f8fafc)';
        el.querySelector('div:nth-child(2)').style.color = 'var(--text-primary)';
    });
    updatePreview();
}

function toggleRenewForm(show) {
    var s = document.getElementById('renewSection');
    var b = document.getElementById('btnOpenRenew');
    s.style.display = show ? 'block' : 'none';
    if (show) { s.scrollIntoView({behavior:'smooth',block:'start'}); }
}

function toggleDiscount() {
    var t = document.getElementById('rfDiscType').value;
    var w = document.getElementById('rfDiscValueWrap');
    if (w) w.style.display = (t !== 'none') ? 'flex' : 'none';
}

function updatePreview() {
    var months = parseInt(document.getElementById('rfMonths').value) || 0;
    if (!months) { document.getElementById('pricePreview').style.display = 'none'; return; }

    var base      = getPeriodPrice(months);
    var install   = IS_NEW ? (parseFloat(document.getElementById('rfInstall')?.value) || 0) : 0;
    var device    = IS_NEW ? (parseFloat(document.getElementById('rfDevice')?.value)  || 0) : 0;
    var extra     = install + device;
    var subtotal  = base + extra;

    var discType  = document.getElementById('rfDiscType').value;
    var discVal   = parseFloat(document.getElementById('rfDiscValue')?.value) || 0;
    var discAmt   = 0;
    if (discType === 'percent') discAmt = subtotal * discVal / 100;
    else if (discType === 'fixed') discAmt = discVal;
    var final = Math.max(0, subtotal - discAmt);

    /* Compute new expiry */
    var today   = new Date(); today.setHours(0,0,0,0);
    var expiry  = new Date(CURRENT_EXPIRY); expiry.setHours(0,0,0,0);
    var base_ts = (expiry > today) ? expiry : today;
    var newExp  = new Date(base_ts.getTime() + PLAN_VALIDITY * 86400000 * months);
    var expStr  = newExp.toISOString().split('T')[0];

    document.getElementById('pricePreview').style.display = 'grid';
    document.getElementById('ppBase').textContent      = 'Rs ' + Math.round(base).toLocaleString();
    if (IS_NEW && document.getElementById('ppExtra'))
        document.getElementById('ppExtra').textContent = 'Rs ' + Math.round(extra).toLocaleString();
    document.getElementById('ppSubtotal').textContent  = 'Rs ' + Math.round(subtotal).toLocaleString();
    document.getElementById('ppDiscount').textContent  = discAmt > 0 ? '— Rs ' + Math.round(discAmt).toLocaleString() : '—';
    document.getElementById('ppFinal').textContent     = 'Rs ' + Math.round(final).toLocaleString();
    document.getElementById('ppExpiry').textContent    = expStr;
}

/* Online-payment buttons need a billing period and an explicit confirmation. */
document.querySelectorAll('[data-online-pay]').forEach(function (btn) {
    btn.addEventListener('click', function (e) {
        var m = parseInt(document.getElementById('rfMonths').value, 10) || 0;
        if (m < 1) {
            e.preventDefault();
            alert('Please choose a billing period before starting an online payment.');
            document.getElementById('renewSection').scrollIntoView({behavior:'smooth', block:'start'});
            return false;
        }
        if (!confirm('Start an online payment for ' + m + ' month(s)? The account is renewed '
                   + 'only after the payment is confirmed by the gateway.')) {
            e.preventDefault();
            return false;
        }
    });
});
</script>
