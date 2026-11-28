<?php
/**
 * payment_plan_change.php — SELF-SERVICE plan change with a prorated quote.
 *
 * A plan change is NOT a renewal: the customer is mid-cycle on the old plan
 * and wants the new plan NOW. The system's billing model is simple
 * (pay N months, get N x validity days), so the fair conversion is:
 *
 *   The customer's already-paid, still-unused days on the OLD plan are
 *   cancelled and credited at the old plan's daily rate against the price
 *   of the new period. What remains is what the wallet is asked to charge.
 *
 *     credit   = (old monthly / 30) x unused days
 *     due      = new plan period price - credit      (never below 0)
 *     expiry   = today + new validity x months       (the cycle restarts)
 *
 *   Example: 20 unused days on an Rs 800 plan, moving to an Rs 1,200 plan
 *   for 1 month → credit Rs 533, pay Rs 667, new expiry = today + 30 days.
 *   Across both transactions the customer has paid exactly the list value
 *   of the service they receive, and no double service window exists.
 *
 *   A credit larger than the new period price is deliberately FORFEITED, so
 *   switching to a cheap plan can never bank a refund or a free year.
 *
 * The engine from payment_renewal.php is reused end to end: this file only
 * produces the quote and the pending order (with the NEW plan frozen on its
 * invoice); pg_order_complete() applies the plan, the expiry and RADIUS.
 *
 * Nothing here is reachable without a signed-in portal/staff session — the
 * checkout still goes through payment/renew_pay.php, which resolves the
 * username from the session and re-quotes server-side.
 */

if (!function_exists('pu_plan_amount')) {

    /** Period price for a plan row, exactly like pg_quote: the price_Nm
     *  column when set, otherwise monthly x months. */
    function pu_plan_amount(array $plan, int $months): float
    {
        $period = [1 => 'price_1m', 3 => 'price_3m', 6 => 'price_6m', 12 => 'price_12m'];
        $amount = null;
        if (isset($period[$months]) && isset($plan[$period[$months]])
            && $plan[$period[$months]] !== null && $plan[$period[$months]] !== '') {
            $amount = (float)$plan[$period[$months]];
        }
        if ($amount === null || $amount <= 0) {
            $monthly = (float)($plan['price_1m'] ?? 0);
            if ($monthly <= 0) $monthly = (float)($plan['price'] ?? 0);
            $amount = $monthly * $months;
        }
        return round($amount, 2);
    }

    /**
     * Prorated plan-change quote.
     * @return array{ok:true, amount:float, credit:float, due:float,
     *               unused_days:int, months:int, new_expiry:string,
     *               plan_id:int, plan_name:string, speed:string, validity:int}
     *               | array{ok:false, error:string}
     */
    function pu_quote($conn, string $username, int $new_plan_id, int $months): array
    {
        $fail = ['ok' => false, 'error' => 'Invalid plan change request.'];
        if ($username === '' || $new_plan_id < 1 || $months < 1 || $months > 36) return $fail;

        /* The customer and BOTH plans in one query. */
        $stmt = $conn->prepare(
            "SELECT c.username, c.expiry, c.grace_days_given, c.plan_id AS cur_plan_id,
                    po.name AS cur_name, po.price AS cur_price, po.price_1m AS cur_1m,
                    p.id AS plan_id, p.name AS plan_name, p.speed, p.validity,
                    p.price, p.price_1m, p.price_3m, p.price_6m, p.price_12m
               FROM customers c
               JOIN plans po ON po.id = c.plan_id
               JOIN plans p  ON p.id  = ?
              WHERE c.username = ? LIMIT 1"
        );
        if (!$stmt) return ['ok' => false, 'error' => 'Database error.'];
        $stmt->bind_param('is', $new_plan_id, $username);
        if (!$stmt->execute()) { $stmt->close(); return ['ok' => false, 'error' => 'Database error.']; }
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if (!$row) return ['ok' => false, 'error' => 'Customer or plan not found.'];

        if ((int)$row['cur_plan_id'] === $new_plan_id) {
            return ['ok' => false, 'error' => 'This is already your current plan. Use "Renew" to extend it.'];
        }
        if (!((int)$row['validity'] > 0)) {
            return ['ok' => false, 'error' => 'The selected plan has no validity configured.'];
        }

        /* What the new period costs. */
        $amount = pu_plan_amount($row, $months);
        if ($amount <= 0) return ['ok' => false, 'error' => 'The selected plan has no price configured.'];

        /* Unused, already-paid days on the current plan. Granted grace days
           were free, so they must not earn credit — the same rule pg_quote
           uses when extending from a grace-extended expiry. */
        $todayTs  = strtotime(date('Y-m-d'));
        $cur      = (string)($row['expiry'] ?? '');
        $grace    = max(0, (int)($row['grace_days_given'] ?? 0));
        $endTs    = $cur !== '' ? strtotime($cur) - ($grace * 86400) : 0;
        $unused   = $endTs > $todayTs ? (int)floor(($endTs - $todayTs) / 86400) : 0;

        $monthly  = (float)($row['cur_1m'] ?? 0);
        if ($monthly <= 0) $monthly = (float)($row['cur_price'] ?? 0);
        $credit   = ($monthly > 0 && $unused > 0)
            ? min($amount, round(($monthly / 30) * $unused, 2))
            : 0.0;
        $due      = max(0.0, round($amount - $credit, 2));

        /* The cycle restarts: the unused days were cancelled for credit, so
           the new period starts today, not at the old anniversary. */
        $validity = (int)$row['validity'];
        $expiry   = date('Y-m-d', $todayTs + ($validity * $months * 86400));

        return [
            'ok'          => true,
            'username'    => $row['username'],
            'plan_id'     => (int)$row['plan_id'],
            'plan_name'   => (string)$row['plan_name'],
            'speed'       => (string)($row['speed'] ?? ''),
            'validity'    => $validity,
            'months'      => $months,
            'amount'      => $amount,
            'unused_days' => $unused,
            'credit'      => $credit,
            'due'         => $due,
            'new_expiry'  => $expiry,
        ];
    }

    /**
     * Create a pending plan-change order + its unpaid invoice. The invoice
     * carries the NEW plan and the frozen prorated amounts, so the gateway
     * callback — which reads the invoice — completes into exactly what was
     * quoted. Idempotency, RADIUS and the ledger stay in pg_order_complete().
     * @return array {ok, ref?, amount?, error?}
     */
    function pg_order_create_change($conn, string $username, int $new_plan_id, int $months, string $gateway): array
    {
        $q = pu_quote($conn, $username, $new_plan_id, $months);
        if (!$q['ok']) return $q;
        if ($q['due'] <= 0) {
            return ['ok' => false, 'error' => 'Your unused days cover the whole price — no payment is needed. Please contact support to make the switch.'];
        }

        $ref = pg_order_ref();

        try {
            $conn->begin_transaction();

            $w = $conn->prepare(
                "INSERT INTO wallet_transactions (username, amount, gateway, status, txn_id, created_at)
                 VALUES (?, ?, ?, 'pending', ?, NOW())"
            );
            $w->bind_param('sdss', $username, $q['due'], $gateway, $ref);
            if (!$w->execute()) { $w->close(); throw new RuntimeException('order insert failed'); }
            $order_id = $w->insert_id;
            $w->close();

            /* The invoice shows the full new period price, the credit as a
               fixed discount, and the charged amount as the final total —
               the same columns the office invoice form fills, so it renders
               correctly everywhere an invoice is displayed. */
            $i = $conn->prepare(
                "INSERT INTO invoices
                    (username, plan_id, plan_name, amount, months, status, expiry_date,
                     admin, created_at, payment_method, txn_id, discount_type,
                     discount_value, installation_charge, device_charge, final_amount)
                 VALUES (?, ?, ?, ?, ?, 'unpaid', ?, 'online', NOW(), ?, ?,
                         'fixed', ?, 0, 0, ?)"
            );
            if (!$i) throw new RuntimeException('invoices prepare failed');
            $i->bind_param('sisdisssdd', $username, $q['plan_id'], $q['plan_name'], $q['amount'],
                           $months, $q['new_expiry'], $gateway, $ref, $q['credit'], $q['due']);
            if (!$i->execute()) { $i->close(); throw new RuntimeException('invoice insert failed'); }
            $invoice_id = $i->insert_id;
            $i->close();

            $conn->commit();
        } catch (Throwable $e) {
            try { $conn->rollback(); } catch (Throwable $ignored) {}
            error_log('payment_plan_change: order create failed — ' . $e->getMessage());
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
            'amount'     => $q['due'],
            'new_expiry' => $q['new_expiry'],
            'plan_name'  => $q['plan_name'],
        ];
    }
}
