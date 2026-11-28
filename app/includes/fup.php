<?php
/**
 * includes/fup.php — FUP (Fair Usage Policy) shared engine.
 *
 * SINGLE SOURCE OF TRUTH
 * ----------------------
 * Usage for a FUP period is summed straight from `radacct` for the CURRENT
 * period. The period start is derived from the plan's `fup_reset`:
 *      daily   → today 00:00
 *      weekly  → Monday of this week 00:00
 *      monthly → the 1st of this month 00:00
 *
 * Because the window simply moves forward at every boundary, usage "auto-resets"
 * with no destructive UPDATE: at 00:00 the next day / Monday / 1st, rows before
 * the new period start are no longer counted, so the sum drops back to 0 and the
 * customer returns to full plan speed on the next run.
 *
 * MANUAL RESET
 * ------------
 * A manual "Reset" sets user_usage.last_reset = NOW(). The effective window is
 * max(period_start, last_reset) *inside the current period*, so a manual reset
 * only shortens the CURRENT period — it never leaks into the next one. When the
 * next period starts, period_start overtakes last_reset and the reset expires
 * automatically.
 *
 * This replaces the old behaviour where manual resets only zeroed a cached
 * counter that the period-based cron never read.
 */

if (!function_exists('fup_period_start')) {

    /** Start (Y-m-d) of the current FUP period for a given reset type. */
    function fup_period_start(string $reset): string
    {
        switch ($reset) {
            case 'daily':
                return date('Y-m-d');
            case 'weekly':
                return date('Y-m-d', strtotime('monday this week'));
            case 'monthly':
            default:
                return date('Y-m-01');
        }
    }

    /** Seconds that PHP's clock is ahead of MySQL's clock (cached per request). */
    function fup_db_offset(mysqli $conn): int
    {
        static $off = null;
        if ($off !== null) {
            return $off;
        }
        $now = $conn->real_escape_string(date('Y-m-d H:i:s'));
        $r   = $conn->query("SELECT TIMESTAMPDIFF(SECOND, NOW(), '$now') AS d");
        $off = $r ? (int)$r->fetch_assoc()['d'] : 0;
        return $off;
    }

    /**
     * Effective window start expressed in MySQL / radacct time.
     *
     * radacct timestamps are written by FreeRADIUS using the MySQL/system clock
     * (UTC on this server), while PHP runs in Asia/Kathmandu (+05:45). We take
     * the LOCAL period boundary (so a "daily" reset lands at local midnight) and
     * shift it onto the DB clock by the measured PHP−MySQL offset, so the
     * comparison against radacct.acctstarttime is apples-to-apples.
     *
     * A manual reset (user_usage.last_reset, which is MySQL NOW()) shortens the
     * window only when it falls inside the current period.
     */
    function fup_window_start(mysqli $conn, string $reset, ?string $last_reset): string
    {
        $local_midnight = fup_period_start($reset) . ' 00:00:00';
        $db_start       = date('Y-m-d H:i:s', strtotime($local_midnight) - fup_db_offset($conn));

        if ($last_reset !== null && $last_reset !== '' && $last_reset > $db_start) {
            return $last_reset;
        }
        return $db_start;
    }

    /** Usage in GB for the current FUP window (from radacct). */
    function fup_period_usage_gb(mysqli $conn, string $username, string $reset, ?string $last_reset): float
    {
        $u     = $conn->real_escape_string($username);
        $start = $conn->real_escape_string(fup_window_start($conn, $reset, $last_reset));
        $r = $conn->query("
            SELECT ROUND(COALESCE(SUM(acctoutputoctets + acctinputoctets), 0) / 1073741824, 3) AS g
            FROM radacct
            WHERE username = '$u'
              AND acctstarttime >= '$start'
        ");
        return $r ? (float)($r->fetch_assoc()['g'] ?? 0) : 0.0;
    }

    /**
     * Target speed + tier for a plan row and usage.
     * Expects keys: speed, fup1_limit, fup1_speed, fup2_limit, fup2_speed,
     *               fup3_limit, fup3_speed.
     * Returns ['speed' => string, 'status' => 'Normal'|'FUP1'|'FUP2'|'FUP3'].
     */
    function fup_target(array $plan, float $usage): array
    {
        $speed  = $plan['speed'];
        $status = 'Normal';

        $l1 = (float)($plan['fup1_limit'] ?? 0);
        $l2 = (float)($plan['fup2_limit'] ?? 0);
        $l3 = (float)($plan['fup3_limit'] ?? 0);

        if ($l3 > 0 && $usage >= $l3) {
            $speed  = $plan['fup3_speed'];
            $status = 'FUP3';
        } elseif ($l2 > 0 && $usage >= $l2) {
            $speed  = $plan['fup2_speed'];
            $status = 'FUP2';
        } elseif ($l1 > 0 && $usage >= $l1) {
            $speed  = $plan['fup1_speed'];
            $status = 'FUP1';
        }

        return ['speed' => $speed, 'status' => $status];
    }

    /**
     * Run FUP enforcement for every active customer on a FUP plan.
     *
     * For each customer it:
     *   - computes period usage (respecting manual reset),
     *   - writes the period usage back to user_usage (so the UI stays in sync),
     *   - updates radreply's Mikrotik-Rate-Limit when the tier changed,
     *   - optionally disconnects the live PPPoE session so the new speed applies
     *     immediately (requires the NAS row; silently skipped if unavailable).
     *
     * Returns ['checked','changed','disconnected','errors'].
     */
    function fup_run(mysqli $conn, ?callable $log = null, bool $doDisconnect = true): array
    {
        $log   = $log ?: function ($m) {};
        $stats = ['checked' => 0, 'changed' => 0, 'disconnected' => 0, 'errors' => 0];

        $res = $conn->query("
            SELECT c.username,
                   p.speed, p.fup_reset,
                   p.fup1_limit, p.fup1_speed,
                   p.fup2_limit, p.fup2_speed,
                   p.fup3_limit, p.fup3_speed,
                   u.last_reset
            FROM customers c
            JOIN plans p ON c.plan_id = p.id
            LEFT JOIN user_usage u ON u.username = c.username
            WHERE c.status = 'active'
              AND (p.fup1_limit > 0 OR p.fup2_limit > 0 OR p.fup3_limit > 0)
        ");

        if (!$res) {
            $log("FUP query failed: " . $conn->error);
            return $stats;
        }

        $nasCache   = [];
        $apiReady   = false;

        while ($row = $res->fetch_assoc()) {
            $stats['checked']++;

            $username = $row['username'];
            $u        = $conn->real_escape_string($username);
            $reset    = $row['fup_reset'] ?: 'monthly';

            $usage  = fup_period_usage_gb($conn, $username, $reset, $row['last_reset'] ?? null);
            $target = fup_target($row, $usage);
            $speed  = (string)$target['speed'];
            $tier   = $target['status'];

            /* Current speed stored in RADIUS */
            $cr  = $conn->query("SELECT value FROM radreply WHERE username='$u' AND attribute='Mikrotik-Rate-Limit' LIMIT 1");
            $cur = ($cr && $cr->num_rows) ? $cr->fetch_assoc()['value'] : null;

            /* Keep user_usage in sync with period usage (drives the FUP page). */
            $us = $conn->real_escape_string((string)$usage);
            $ss = $conn->real_escape_string($speed);
            $conn->query("
                INSERT INTO user_usage (username, usage_gb, current_speed, last_update)
                VALUES ('$u', '$us', '$ss', NOW())
                ON DUPLICATE KEY UPDATE
                    usage_gb = '$us',
                    current_speed = '$ss',
                    last_update = NOW()
            ");

            if ($cur === $speed) {
                continue; // already at the correct speed
            }

            /* Apply the new speed to RADIUS */
            if ($cur !== null) {
                $conn->query("UPDATE radreply SET value='$ss' WHERE username='$u' AND attribute='Mikrotik-Rate-Limit'");
            } else {
                $conn->query("INSERT INTO radreply (username, attribute, op, value) VALUES ('$u', 'Mikrotik-Rate-Limit', ':=', '$ss')");
            }
            $stats['changed']++;
            $log(sprintf('%s: %s  %s -> %s  (usage %.3f GB)', $username, $tier, $cur ?? 'none', $speed, $usage));

            if (!$doDisconnect) {
                continue;
            }

            /* Disconnect the live session so MikroTik re-auths at the new speed. */
            $ar = $conn->query("SELECT nasipaddress FROM radacct WHERE username='$u' AND acctstoptime IS NULL ORDER BY radacctid DESC LIMIT 1");
            if (!$ar || $ar->num_rows === 0) {
                continue; // offline — nothing to disconnect
            }
            $nasIp = $ar->fetch_assoc()['nasipaddress'];

            if (!array_key_exists($nasIp, $nasCache)) {
                $nip = $conn->real_escape_string($nasIp);
                $nr  = $conn->query("SELECT * FROM nas WHERE (ip_address='$nip' OR nasname='$nip') AND status=1 LIMIT 1");
                $nasCache[$nasIp] = ($nr && $nr->num_rows) ? $nr->fetch_assoc() : false;
            }
            $nas = $nasCache[$nasIp];
            if (!$nas) {
                continue; // no NAS record — RADIUS already updated, will apply on next reconnect
            }

            try {
                if (!$apiReady) {
                    require_once __DIR__ . '/../api/routeros_api.class.php';
                    $apiReady = true;
                }
                $API = new RouterosAPI();
                $API->port = (int)$nas['api_port'];
                if ($API->connect($nas['ip_address'], $nas['api_user'], $nas['api_pass'])) {
                    $active = $API->comm('/ppp/active/print', ['?name' => $username]);
                    if (!empty($active)) {
                        foreach ($active as $session) {
                            $API->comm('/ppp/active/remove', ['.id' => $session['.id']]);
                        }
                        $stats['disconnected']++;
                    }
                    $API->disconnect();
                }
            } catch (\Throwable $e) {
                $stats['errors']++;
                $log("$username: disconnect error: " . $e->getMessage());
            }
        }

        return $stats;
    }
}
