<?php
/**
 * includes/payment_renewal.php
 * ----------------------------------------------------------------------------
 * Pending-order + completion model for ONLINE RENEWAL payments.
 *
 * Why an order exists
 * -------------------
 * A gateway callback is untrusted and can arrive twice (browser return,
 * gateway server callback, user refresh). We therefore create one pending
 * order BEFORE redirecting to the wallet, and only apply the renewal when a
 * verified callback completes that exact order. Completing the same order a
 * second time is a no-op, so a customer can never be renewed twice for one
 * payment.
 *
 * Storage (no new table)
 * ----------------------
 *   wallet_transactions : one row, txn_id = our order reference. This is the
 *                         idempotency lock (status pending -> paid/failed).
 *   invoices            : one 'unpaid' invoice with the same reference.
 *   recharge, customers, radcheck/radreply : written on successful payment.
 *
 * The amount is ALWAYS recomputed from the plan on the server. Nothing the
 * browser posts can change what the customer is charged or how long the
 * renewal lasts.
 * ----------------------------------------------------------------------------
 */

if (!function_exists('pg_quote')) {

    /** Resolve a customer + plan into a server-side price / expiry preview. */
    function pg_quote($conn, string $username, int $months): array
    {
        $fail = ['ok' => false, 'error' => 'Invalid renewal request.'];
        if ($username === '' || $months < 1 || $months > 36) return $fail;

        $stmt = $conn->prepare(
            "SELECT c.username, c.expiry, c.plan_id, c.status, c.grace_days_given,
                    p.name AS plan_name, p.validity, p.speed, p.price,
                    p.price_1m, p.price_3m, p.price_6m, p.price_12m
               FROM customers c
               JOIN plans p ON p.id = c.plan_id
              WHERE c.username = ? LIMIT 1"
        );
        if (!$stmt) return ['ok' => false, 'error' => 'Database error.'];
        $stmt->bind_param('s', $username);
        if (!$stmt->execute()) { $stmt->close(); return ['ok' => false, 'error' => 'Database error.']; }
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if (!$row) return ['ok' => false, 'error' => 'Customer or plan not found.'];

        /* Period price when available, otherwise monthly price x months. */
        $period = [1 => 'price_1m', 3 => 'price_3m', 6 => 'price_6m', 12 => 'price_12m'];
        $amount = null;
        if (isset($period[$months]) && $row[$period[$months]] !== null && $row[$period[$months]] !== '') {
            $amount = (float)$row[$period[$months]];
        }
        if ($amount === null || $amount <= 0) {
            $monthly = (float)($row['price_1m'] ?? 0);
            if ($monthly <= 0) $monthly = (float)($row['price'] ?? 0);
            $amount = $monthly * $months;
        }
        if ($amount <= 0) return ['ok' => false, 'error' => 'This plan has no price configured.'];

        /* Exactly the same base-date rule as renew.php: a current expiry that
           already includes granted grace days must not be extended twice. If
           the account has expired, start fresh from today. */
        $todayTs = strtotime(date('Y-m-d'));
        $cur     = (string)($row['expiry'] ?? '');
        $grace   = max(0, (int)($row['grace_days_given'] ?? 0));
        if ($cur !== '' && strtotime($cur) >= $todayTs) {
            $baseTs = max($todayTs, strtotime($cur) - ($grace * 86400));
        } else {
            $baseTs = $todayTs;
        }
        $days = max(1, (int)$row['validity']) * $months;

        return [
            'ok'         => true,
            'username'   => $row['username'],
            'plan_id'    => (int)$row['plan_id'],
            'plan_name'  => (string)$row['plan_name'],
            'speed'      => (string)($row['speed'] ?? ''),
            'validity'   => (int)$row['validity'],
            'months'     => $months,
            'amount'     => round($amount, 2),
            'new_expiry' => date('Y-m-d', $baseTs + ($days * 86400)),
        ];
    }

    /** Generate a URL-safe, unique order reference. */
    function pg_order_ref(): string
    {
        return 'REN-' . date('Ymd') . '-' . strtoupper(substr(bin2hex(random_bytes(8)), 0, 12));
    }

    /**
     * Create a pending renewal order.
     * @return array {ok, ref?, amount?, error?}
     */
    function pg_order_create($conn, string $username, int $months, string $gateway): array
    {
        $q = pg_quote($conn, $username, $months);
        if (!$q['ok']) return $q;

        $ref    = pg_order_ref();
        $amount = $q['amount'];
        $expiry = $q['new_expiry'];

        try {
            $conn->begin_transaction();

            $w = $conn->prepare(
                "INSERT INTO wallet_transactions (username, amount, gateway, status, txn_id, created_at)
                 VALUES (?, ?, ?, 'pending', ?, NOW())"
            );
            $w->bind_param('sdss', $username, $amount, $gateway, $ref);
            if (!$w->execute()) { $w->close(); throw new RuntimeException('order insert failed'); }
            $order_id = $w->insert_id;
            $w->close();

            $i = $conn->prepare(
                "INSERT INTO invoices
                    (username, plan_id, plan_name, amount, months, status, expiry_date,
                     admin, created_at, payment_method, txn_id, discount_type,
                     discount_value, installation_charge, device_charge, final_amount)
                 VALUES (?, ?, ?, ?, ?, 'unpaid', ?, 'online', NOW(), ?, ?,
                         'none', 0, 0, 0, ?)"
            );
            if (!$i) throw new RuntimeException('invoices prepare failed');
            /* 9 placeholders: username, plan_id, plan_name, amount, months,
               expiry_date, payment_method, txn_id, final_amount. */
            $i->bind_param('sisdisssd', $username, $q['plan_id'], $q['plan_name'], $amount,
                           $months, $expiry, $gateway, $ref, $amount);
            if (!$i->execute()) { $i->close(); throw new RuntimeException('invoice insert failed'); }
            $invoice_id = $i->insert_id;
            $i->close();

            $conn->commit();
        } catch (Throwable $e) {
            try { $conn->rollback(); } catch (Throwable $ignored) {}
            error_log('payment_renewal: order create failed — ' . $e->getMessage());
            return ['ok' => false, 'error' => 'Could not start the payment. Please try again.'];
        }

        return [
            'ok'         => true,
            'ref'        => $ref,
            'order_id'   => $order_id,
            'invoice_id' => $invoice_id,
            'username'   => $username,
            'months'     => $months,
            'gateway'    => $gateway,
            'amount'     => $amount,
            'new_expiry' => $expiry,
            'plan_name'  => $q['plan_name'],
        ];
    }

    /** Look up an order without changing it. */
    function pg_order_get($conn, string $ref): ?array
    {
        $stmt = $conn->prepare(
            "SELECT id, username, amount, gateway, status, txn_id
               FROM wallet_transactions WHERE txn_id = ? LIMIT 1"
        );
        if (!$stmt) return null;
        $stmt->bind_param('s', $ref);
        if (!$stmt->execute()) { $stmt->close(); return null; }
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        $inv = null;
        $i = $conn->prepare("SELECT id, months, status, txn_id FROM invoices WHERE txn_id = ? ORDER BY id DESC LIMIT 1");
        if ($i) {
            $i->bind_param('s', $ref);
            if ($i->execute()) $inv = $i->get_result()->fetch_assoc() ?: null;
            $i->close();
        }
        if (!$row) return null;
        $row['invoice'] = $inv;
        return $row;
    }

    /** Mark an order as failed / cancelled (no renewal is applied). */
    function pg_order_fail($conn, string $ref, string $note = ''): bool
    {
        $stmt = $conn->prepare(
            "UPDATE wallet_transactions SET status='failed' WHERE txn_id=? AND status='pending'"
        );
        if (!$stmt) return false;
        $stmt->bind_param('s', $ref);
        $ok = $stmt->execute();
        $stmt->close();
        if ($note !== '') error_log('payment_renewal: order ' . $ref . ' failed — ' . $note);
        return (bool)$ok;
    }

    /**
     * Complete a VERIFIED order: mark it paid, extend the subscription, repair
     * RADIUS, and write the ledger rows. Idempotent — a second call only
     * reports 'duplicate'.
     *
     * Only ever call this AFTER the gateway has positively confirmed the charge.
     *
     * @return array {ok:bool, duplicate:bool, message:string, new_expiry?:string}
     */
    function pg_order_complete($conn, string $ref, string $gateway, string $gateway_txn = ''): array
    {
        require_once __DIR__ . '/radius_renew.php';

        try {
            $conn->begin_transaction();

            /* Lock the order row — this is the single idempotency gate. */
            $lock = $conn->prepare(
                "SELECT id, username, amount, gateway, status
                   FROM wallet_transactions WHERE txn_id = ? LIMIT 1 FOR UPDATE"
            );
            if (!$lock) throw new RuntimeException('lock prepare failed');
            $lock->bind_param('s', $ref);
            if (!$lock->execute()) { $lock->close(); throw new RuntimeException('lock failed'); }
            $order = $lock->get_result()->fetch_assoc();
            $lock->close();

            if (!$order) {
                $conn->rollback();
                return ['ok' => false, 'duplicate' => false, 'message' => 'Payment reference not found.'];
            }
            if ($order['status'] === 'paid') {
                $conn->commit();
                return ['ok' => true, 'duplicate' => true, 'message' => 'This payment was already applied.'];
            }
            if ($order['status'] !== 'pending') {
                $conn->rollback();
                return ['ok' => false, 'duplicate' => false, 'message' => 'This payment was cancelled or failed.'];
            }
            if ($gateway !== '' && $order['gateway'] !== $gateway) {
                $conn->rollback();
                return ['ok' => false, 'duplicate' => false, 'message' => 'Gateway mismatch for this payment.'];
            }

            /* Invoice carries the months AND the expiry that was quoted when
               the customer started the payment. Freeze that expiry: a manual
               renewal or a grace change between checkout and callback must
               not silently alter what the customer already paid for. A
               plan-change order also carries the NEW plan id here (a plain
               renewal carries the customer's current plan, so the update
               below is a no-op for it). */
            $iv = $conn->prepare("SELECT id, months, plan_id, plan_name, expiry_date FROM invoices WHERE txn_id = ? ORDER BY id DESC LIMIT 1");
            if (!$iv) throw new RuntimeException('invoice lookup failed');
            $iv->bind_param('s', $ref);
            $iv->execute();
            $invoice = $iv->get_result()->fetch_assoc();
            $iv->close();
            $months = max(1, min(36, (int)($invoice['months'] ?? 1)));

            /* A plan-change invoice names the plan the customer BOUGHT.
               Switch the customer onto it BEFORE pg_quote, so the speed
               written to RADIUS below and the plan recorded in the ledger
               are the new plan's, not the old one's. For a plain renewal
               invoice.plan_id is the current plan, so this does nothing.
               Inside the transaction: if anything fails later, this rolls
               back with it, and the idempotency gate above means a repeat
               callback never re-applies. */
            $inv_plan = (int)($invoice['plan_id'] ?? 0);
            if ($inv_plan > 0) {
                $cp = $conn->prepare("UPDATE customers SET plan_id=? WHERE username=? AND plan_id<>?");
                if ($cp) {
                    $cp->bind_param('isi', $inv_plan, $username, $inv_plan);
                    $cp->execute();
                    $cp->close();
                }
            }

            $q = pg_quote($conn, (string)$order['username'], $months);
            if (!$q['ok']) { $conn->rollback(); return ['ok' => false, 'duplicate' => false, 'message' => $q['error']]; }

            $username   = (string)$order['username'];
            $amount     = (float)$order['amount'];
            $new_expiry = !empty($invoice['expiry_date'])
                ? (string)$invoice['expiry_date']
                : $q['new_expiry'];

            /* 1) Customer + grace reset — mirrors renew.php exactly. */
            $cu = $conn->prepare(
                "UPDATE customers SET
                    expiry=?, status='active', blocked=0,
                    grace_used=0, grace_days_given=0,
                    grace_given_at=NULL, grace_expiry_before=NULL
                 WHERE username=?"
            );
            if (!$cu) throw new RuntimeException('customer update failed');
            $cu->bind_param('ss', $new_expiry, $username);
            if (!$cu->execute()) { $cu->close(); throw new RuntimeException('customer update failed'); }
            $cu->close();

            /* 2) RADIUS Expiration + clear any hold / inactive hard reject. */
            $rad = radius_apply_renewal($conn, $username, $new_expiry);
            if (!$rad['ok']) {
                error_log('payment_renewal: RADIUS write failed for ' . $username . ' — ' . ($rad['error'] ?? 'unknown'));
            }

            /* 3) Re-apply the plan speed — same full radreply reset renew.php
                  does, so stale reply attributes cannot linger. */
            if ($q['speed'] !== '') {
                $dr = $conn->prepare("DELETE FROM radreply WHERE username=?");
                if ($dr) { $dr->bind_param('s', $username); $dr->execute(); $dr->close(); }
                $ir = $conn->prepare("INSERT INTO radreply (username, attribute, op, value) VALUES (?, 'Mikrotik-Rate-Limit', ':=', ?)");
                if ($ir) { $ir->bind_param('ss', $username, $q['speed']); $ir->execute(); $ir->close(); }
            }

            /* 4) Ledger: recharge + cash report + invoice. */
            $rc = $conn->prepare("INSERT INTO recharge (username, amount, months, created_at) VALUES (?, ?, ?, NOW())");
            if ($rc) { $rc->bind_param('sdi', $username, $amount, $months); $rc->execute(); $rc->close(); }

            $pl = $conn->prepare(
                "INSERT INTO payments_log (username, invoice_id, amount, method, created_at, plan_id, months, admin_id)
                 VALUES (?, ?, ?, ?, NOW(), ?, ?, 0)"
            );
            if ($pl) {
                $inv_id  = (int)($invoice['id'] ?? 0);
                $plan_id = (int)$q['plan_id'];
                $method  = substr($gateway ?: $order['gateway'], 0, 20);
                $pl->bind_param('sidsii', $username, $inv_id, $amount, $method, $plan_id, $months);
                $pl->execute();
                $pl->close();
            }

            /* Keep the ORDER reference in wallet_transactions (idempotency),
               store the gateway's transaction id on the invoice instead. */
            $txn = ($gateway_txn !== '') ? substr($gateway_txn, 0, 100) : $ref;
            $ui = $conn->prepare("UPDATE invoices SET status='paid', txn_id=? WHERE txn_id=? AND status='unpaid'");
            if ($ui) { $ui->bind_param('ss', $txn, $ref); $ui->execute(); $ui->close(); }

            $uw = $conn->prepare("UPDATE wallet_transactions SET status='paid' WHERE id=? AND status='pending'");
            if (!$uw) throw new RuntimeException('order update failed');
            $id = (int)$order['id'];
            $uw->bind_param('i', $id);
            $uw->execute();
            $uw->close();

            $conn->commit();

            /* ── Receipt notification ────────────────────────────────────────
               An office renewal (renew.php / cashdesk/renew.php) fires the
               'renew' event, so the customer gets an email/SMS receipt. An
               ONLINE renewal used to apply everything above and stay silent,
               which made the portal feel like a black hole. Fire the same
               event here, at the single point every online-renewal callback
               flows through, with the invoice id as the de-dup key — the
               idempotency gate above already returns early on a repeat
               callback, so this cannot double-send.
               notify_event() records failures and returns them; it never
               raises, and a notification failure must never lose a paid
               renewal. */
            try {
                require_once __DIR__ . '/notify.php';
                if (function_exists('notify_event')) {
                    $nc = $conn->prepare(
                        "SELECT c.*, p.name AS plan_name
                           FROM customers c
                           LEFT JOIN plans p ON p.id = c.plan_id
                          WHERE c.username = ? LIMIT 1"
                    );
                    if ($nc) {
                        $nc->bind_param('s', $username);
                        $nc->execute();
                        $notify_cust = $nc->get_result()->fetch_assoc();
                        $nc->close();
                        if ($notify_cust) {
                            notify_event('renew', $notify_cust, [
                                'amount'     => number_format($amount, 0),
                                'months'     => (int)$months,
                                'invoice_id' => (int)($invoice['id'] ?? 0),
                                'period_key' => 'inv-' . (int)($invoice['id'] ?? 0),
                            ]);
                        }
                    }
                }
            } catch (Throwable $ne) {
                error_log('payment_renewal: receipt notification failed for ' . $username . ' — ' . $ne->getMessage());
            }

            return [
                'ok'         => true,
                'duplicate'  => false,
                'message'    => 'Renewal payment confirmed.',
                'username'   => $username,
                'months'     => $months,
                'amount'     => $amount,
                'new_expiry' => $new_expiry,
            ];

        } catch (Throwable $e) {
            try { $conn->rollback(); } catch (Throwable $ignored) {}
            error_log('payment_renewal: complete failed — ' . $e->getMessage());
            return ['ok' => false, 'duplicate' => false, 'message' => 'Could not apply the renewal. Please contact support with reference ' . $ref . '.'];
        }
    }
}
