<?php
/**
 * radius_renew.php — single RADIUS write-through for every renewal path.
 *
 * Why this exists
 * ---------------
 * With the EXPIRED-pool model (see the header of cron_block_expired.php),
 * FreeRADIUS decides pool membership at authentication time from
 * `customers.expiry`. Updating that column alone is NOT enough. A renewal
 * must also repair two rows in `radcheck`, or the customer stays offline:
 *
 *   1. `Expiration` — the FreeRADIUS `authorize` section strips this
 *      check-item only for *currently expired* customers. As soon as
 *      customers.expiry moves into the future, a stale past value is no
 *      longer stripped and rlm_expiration hard-rejects the login.
 *
 *   2. `Auth-Type := Reject` — holds and inactive customers carry this.
 *      Renewing clears the hold in `customers`, but a leftover Reject in
 *      radcheck blocks every subsequent authentication.
 *
 * Before this helper, renew.php cleared the Reject only for static users,
 * cashdesk/renew.php never cleared it, and quick_renew.php wrote neither.
 *
 * Usage: call AFTER `customers.expiry` has been updated.
 *
 *   require_once __DIR__ . '/includes/radius_renew.php';
 *   $r = radius_apply_renewal($conn, $username, $new_expiry);
 *
 * Idempotent and safe to call repeatedly for the same username.
 */
if (!function_exists('radius_apply_renewal')) {
    /**
     * @param  mysqli $conn        live application connection
     * @param  string $username    PPPoE username (raw, escaped here)
     * @param  string $expiry_ymd  new expiry, Y-m-d (or any strtotime() form)
     * @param  string $time_of_day time appended to the Expiration attribute.
     *                             Renewals use 08:00:00; the manual end-date
     *                             tab uses 23:59:59.
     * @return array {ok:bool, expiration:string, cleared_reject:int, error?:string}
     */
    function radius_apply_renewal(mysqli $conn, string $username, string $expiry_ymd, string $time_of_day = '08:00:00'): array
    {
        $ts = strtotime($expiry_ymd);
        if ($ts === false) {
            return ['ok' => false, 'error' => 'invalid expiry', 'expiration' => '', 'cleared_reject' => 0];
        }

        /* FreeRADIUS rlm_expiration accepts "d M Y H:i:s" — keep this in one
           place so every renewal path writes the same format. */
        $rad = date('d M Y ', $ts) . $time_of_day;
        $u   = $conn->real_escape_string($username);
        $r   = $conn->real_escape_string($rad);

        /* 1. Upsert Expiration. Some legacy rows have duplicates; the UPDATE
              covers all of them, so no second row is created. */
        $ex = $conn->query("SELECT id FROM radcheck WHERE username='$u' AND attribute='Expiration' LIMIT 1");
        if ($ex && $ex->num_rows > 0) {
            $ok = (bool)$conn->query("UPDATE radcheck SET value='$r', op=':=' WHERE username='$u' AND attribute='Expiration'");
        } else {
            $ok = (bool)$conn->query("INSERT INTO radcheck (username,attribute,op,value) VALUES ('$u','Expiration',':=','$r')");
        }
        if (!$ok) {
            return ['ok' => false, 'error' => $conn->error, 'expiration' => $rad, 'cleared_reject' => 0];
        }

        /* 2. Remove any hard reject left by a hold / inactive status.
              Delete the attribute regardless of value — `Auth-Type` is never
              used for anything else in this schema. */
        $conn->query("DELETE FROM radcheck WHERE username='$u' AND attribute='Auth-Type'");
        $cleared = (int)$conn->affected_rows;

        return ['ok' => true, 'expiration' => $rad, 'cleared_reject' => $cleared];
    }
}
