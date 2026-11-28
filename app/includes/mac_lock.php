<?php
/*
 * includes/mac_lock.php — authoritative auto MAC-lock engine.
 *
 * A customer is "locked" only when BOTH of these are true:
 *   1. customers.mac_address holds a MAC, and
 *   2. radcheck has Calling-Station-Id == that same MAC  (the enforced value)
 *
 * If radcheck has no Calling-Station-Id row, the account was never actually
 * enforced — the stored MAC is just an unverified legacy/imported value. In
 * that case we bind the account to the FIRST MAC we observe on a live session
 * and write the radcheck row, so the lock becomes real.
 *
 * Precedence:
 *   radcheck  >  customers.mac_address
 * because radcheck is what FreeRADIUS actually enforces, and an admin "Lock
 * MAC" click writes radcheck (it may not touch customers.mac_address).
 *
 * Rules:
 *   - system_config.auto_mac_lock = '0'  -> auto lock disabled globally
 *   - customers.mac_lock = 0             -> auto lock DISABLED for that user
 *     (a deliberate per-customer opt-out; the Unlock button never sets this)
 *   - a verified lock is NEVER overwritten automatically; a session arriving
 *     from a different MAC is reported as a violation instead
 *
 * ── Unlock / re-arm ───────────────────────────────────────────────────────
 * Clicking "Unlock MAC" must NOT disable auto-lock — it must clear the current
 * binding and RE-ARM the account for the NEXT connection. mac_lock_unlock_rearm():
 *   - deletes the radcheck Calling-Station-Id row
 *   - sets customers.mac_address = NULL and mac_lock = 1 (still armed)
 *   - records customers.mac_lock_rearm_id = highest radacctid of sessions that
 *     were ALREADY online at unlock time (NULL when the user was offline)
 * The engine then ignores those pre-existing sessions and binds to the first
 * session with radacctid > mac_lock_rearm_id — a genuinely new connection,
 * even if the customer simply reconnects from the same device. Writing any
 * lock clears the marker.
 *
 * Why an id and not "just re-lock to the first MAC seen"? Because the old PPPoE
 * session is often still open right after the admin clicks Unlock. Without the
 * marker the next cron tick would immediately re-lock to that OLD device and
 * the new device would be rejected — the exact bug this fixes.
 *
 * The re-arm column is optional: on a database that has not been migrated the
 * engine still works, it just falls back to "lock to the first live MAC".
 */

if (!function_exists('mac_lock_normalize')) {

    /** Normalise a MAC to AA:BB:CC:DD:EE:FF (uppercase). Returns null if invalid. */
    function mac_lock_normalize($mac) {
        $hex = strtoupper(preg_replace('/[^0-9A-Fa-f]/', '', (string)$mac));
        if (strlen($hex) !== 12) return null;
        return implode(':', str_split($hex, 2));
    }

    /** Global switch: system_config.auto_mac_lock (absent => enabled). */
    function mac_lock_enabled($conn) {
        $r = $conn->query("SELECT config_value FROM system_config
                           WHERE config_key='auto_mac_lock' LIMIT 1");
        if ($r === false || $r->num_rows === 0) return true;
        return (int)$r->fetch_assoc()['config_value'] !== 0;
    }

    /**
     * Is the re-arm column present? Cached per request. Keeps the engine
     * usable on an unmigrated database instead of failing every query.
     */
    function mac_lock_rearm_supported($conn) {
        static $cache = null;
        if ($cache !== null) return $cache;
        $r = $conn->query("SHOW COLUMNS FROM customers LIKE 'mac_lock_rearm_id'");
        return $cache = ($r !== false && $r->num_rows > 0);
    }

    /** Current lock state for one customer. */
    function mac_lock_state($conn, $username) {
        $out = ['found' => false, 'armed' => false, 'stored' => null,
                'radcheck' => null, 'rearm_id' => 0];

        $hasCol = mac_lock_rearm_supported($conn);
        $sql    = 'SELECT mac_address, mac_lock'
                . ($hasCol ? ', mac_lock_rearm_id' : '')
                . ' FROM customers WHERE username=? LIMIT 1';

        $stmt = $conn->prepare($sql);
        if ($stmt === false) return $out;
        $stmt->bind_param('s', $username);
        $stmt->execute();
        $cust = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if (!$cust) return $out;

        $out['found']    = true;
        $out['armed']    = ($cust['mac_lock'] === null) ? true : ((int)$cust['mac_lock'] !== 0);
        $out['stored']   = mac_lock_normalize($cust['mac_address']);
        $out['rearm_id'] = $hasCol ? (int)($cust['mac_lock_rearm_id'] ?? 0) : 0;
        $out['radcheck'] = mac_lock_read_radcheck($conn, $username);
        return $out;
    }

    /** The enforced Calling-Station-Id value (normalised), or null. */
    function mac_lock_read_radcheck($conn, $username) {
        $stmt = $conn->prepare("SELECT value FROM radcheck
                                WHERE username=? AND attribute='Calling-Station-Id' LIMIT 1");
        if ($stmt === false) return null;
        $stmt->bind_param('s', $username);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        return $row ? mac_lock_normalize($row['value']) : null;
    }

    /**
     * Write the lock: customers.mac_address + radcheck Calling-Station-Id,
     * atomically. Any successful write also clears a pending re-arm marker.
     * Returns true on success.
     */
    function mac_lock_apply($conn, $username, $mac, $mirror_only = false) {
        $mac = mac_lock_normalize($mac);
        if ($mac === null) return false;

        $conn->begin_transaction();
        try {
            if (!$mirror_only) {
                $del = $conn->prepare("DELETE FROM radcheck
                                       WHERE username=? AND attribute='Calling-Station-Id'");
                if ($del === false) throw new RuntimeException('prepare delete: ' . $conn->error);
                $del->bind_param('s', $username);
                if ($del->execute() === false) throw new RuntimeException('delete: ' . $del->error);
                $del->close();

                $ins = $conn->prepare("INSERT INTO radcheck (username, attribute, op, value)
                                       VALUES (?, 'Calling-Station-Id', '==', ?)");
                if ($ins === false) throw new RuntimeException('prepare insert: ' . $conn->error);
                $ins->bind_param('ss', $username, $mac);
                if ($ins->execute() === false) throw new RuntimeException('insert: ' . $ins->error);
                $ins->close();
            }

            $clear = mac_lock_rearm_supported($conn) ? ', mac_lock_rearm_id=NULL' : '';
            $upd = $conn->prepare("UPDATE customers SET mac_address=?" . $clear . " WHERE username=?");
            if ($upd === false) throw new RuntimeException('prepare update: ' . $conn->error);
            $upd->bind_param('ss', $mac, $username);
            if ($upd->execute() === false) throw new RuntimeException('update: ' . $upd->error);
            $upd->close();

            $conn->commit();
            return true;
        } catch (Throwable $e) {
            $conn->rollback();
            error_log('mac_lock_apply(' . $username . '): ' . $e->getMessage());
            return false;
        }
    }

    /**
     * Newest live (open) session as ['id' => radacctid, 'mac' => normalised].
     * $after_id > 0 restricts to sessions opened AFTER that id — used while a
     * re-arm is pending so the pre-unlock session is ignored.
     */
    function mac_lock_live_session($conn, $username, $after_id = 0, $include_history = false) {
        $base = "SELECT radacctid, callingstationid FROM radacct
                 WHERE username=?
                   AND callingstationid IS NOT NULL AND callingstationid<>''";
        $open = $include_history ? '' : ' AND acctstoptime IS NULL';
        $tail = ' ORDER BY radacctid DESC LIMIT 1';
        $after_id = (int)$after_id;

        if ($after_id > 0) {
            $stmt = $conn->prepare($base . ' AND radacctid > ?' . $open . $tail);
            if ($stmt === false) return null;
            $stmt->bind_param('si', $username, $after_id);
        } else {
            $stmt = $conn->prepare($base . $open . $tail);
            if ($stmt === false) return null;
            $stmt->bind_param('s', $username);
        }
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if (!$row) return null;
        return ['id' => (int)$row['radacctid'],
                'mac' => mac_lock_normalize($row['callingstationid'])];
    }

    /** MAC of the newest live (open) session, normalised. Null if none. */
    function mac_lock_live_mac($conn, $username, $include_history = false) {
        $s = mac_lock_live_session($conn, $username, 0, $include_history);
        return $s ? $s['mac'] : null;
    }

    /**
     * Admin "Unlock MAC": clear enforcement and RE-ARM auto-lock for the next
     * new connection. Atomic. Used by user_view.php and clear_mac.php so both
     * endpoints behave identically.
     *
     * Returns ['ok'=>bool, 'waiting'=>bool, 'after_id'=>int, 'message'=>string].
     */
    function mac_lock_unlock_rearm($conn, $username) {
        $username = trim((string)$username);
        if ($username === '') return ['ok' => false, 'waiting' => false,
                                      'after_id' => 0, 'message' => 'No username.'];

        $hasCol = mac_lock_rearm_supported($conn);
        $conn->begin_transaction();
        try {
            /* Highest radacctid of sessions already online at unlock time. */
            $max = 0;
            $q = $conn->prepare("SELECT MAX(radacctid) AS mid FROM radacct
                                 WHERE username=? AND acctstoptime IS NULL");
            if ($q === false) throw new RuntimeException('prepare max: ' . $conn->error);
            $q->bind_param('s', $username);
            $q->execute();
            $row = $q->get_result()->fetch_assoc();
            $q->close();
            if ($row && $row['mid'] !== null) $max = (int)$row['mid'];

            $del = $conn->prepare("DELETE FROM radcheck
                                   WHERE username=? AND attribute='Calling-Station-Id'");
            if ($del === false) throw new RuntimeException('prepare delete: ' . $conn->error);
            $del->bind_param('s', $username);
            if ($del->execute() === false) throw new RuntimeException('delete: ' . $del->error);
            $del->close();

            $set = 'UPDATE customers SET mac_address=NULL, mac_lock=1';
            if ($hasCol && $max > 0) {
                $upd = $conn->prepare($set . ', mac_lock_rearm_id=? WHERE username=?');
                if ($upd === false) throw new RuntimeException('prepare update: ' . $conn->error);
                $upd->bind_param('is', $max, $username);
            } elseif ($hasCol) {
                $upd = $conn->prepare($set . ', mac_lock_rearm_id=NULL WHERE username=?');
                if ($upd === false) throw new RuntimeException('prepare update: ' . $conn->error);
                $upd->bind_param('s', $username);
            } else {
                $upd = $conn->prepare($set . ' WHERE username=?');
                if ($upd === false) throw new RuntimeException('prepare update: ' . $conn->error);
                $upd->bind_param('s', $username);
            }
            if ($upd->execute() === false) throw new RuntimeException('update: ' . $upd->error);
            $upd->close();

            $conn->commit();
            $waiting = ($hasCol && $max > 0);
            return [
                'ok'       => true,
                'waiting'  => $waiting,
                'after_id' => $max,
                'message'  => $waiting
                    ? 'MAC unlocked. Auto-lock is re-armed — the next new connection will be locked automatically.'
                    : 'MAC unlocked. Auto-lock is re-armed — the next connection will be locked automatically.',
            ];
        } catch (Throwable $e) {
            $conn->rollback();
            error_log('mac_lock_unlock_rearm(' . $username . '): ' . $e->getMessage());
            return ['ok' => false, 'waiting' => false, 'after_id' => 0,
                    'message' => 'Unlock failed: ' . $e->getMessage()];
        }
    }

    /**
     * Main entry point. Idempotent — safe to call on every page load, every
     * cron tick and on every Access-Accept.
     *
     * Returns:
     *   ['action' => ..., 'mac' => ..., 'previous' => ..., 'message' => ...]
     *
     * action is one of:
     *   locked_first      - no lock existed, bound to the first observed MAC
     *   locked_recapture  - stored MAC was never enforced, re-bound to the live MAC
     *   kept              - verified lock already matches the live session
     *   mirrored          - radcheck was right, customers.mac_address was repaired
     *   violation         - verified lock, but the live session used another MAC
     *   waiting_new_mac   - unlocked + re-armed, still on the pre-unlock session
     *   no_session        - nothing online, nothing to do
     *   disabled / not_armed / no_customer / error
     */
    function liveMacAutoLock($conn, $username, array $opts = []) {
        $username = trim((string)$username);
        if ($username === '') return ['action' => 'no_customer', 'mac' => null, 'previous' => null];

        try {
            return mac_lock_decide($conn, $username, $opts);
        } catch (Throwable $e) {
            error_log('liveMacAutoLock(' . $username . '): ' . $e->getMessage());
            return ['action' => 'error', 'mac' => null, 'previous' => null,
                    'message' => $e->getMessage()];
        }
    }

    function mac_lock_decide($conn, $username, array $opts = []) {
        if (!mac_lock_enabled($conn)) {
            return ['action' => 'disabled', 'mac' => null, 'previous' => null];
        }

        $state = mac_lock_state($conn, $username);
        if (!$state['found']) return ['action' => 'no_customer', 'mac' => null, 'previous' => null];
        if (!$state['armed'])  return ['action' => 'not_armed',  'mac' => null, 'previous' => null];

        $allow_history = !empty($opts['allow_history']);
        $rearm         = (int)($state['rearm_id'] ?? 0);
        $liveRow       = mac_lock_live_session($conn, $username, $rearm, $allow_history);

        if ($liveRow === null || $liveRow['mac'] === null) {
            /* With a pending re-arm, the ONLY sessions are the ones that were
               already online when the admin clicked Unlock. Do not re-lock to
               that old device — wait for a fresh connection instead. */
            if ($rearm > 0) {
                return [
                    'action'   => 'waiting_new_mac',
                    'mac'      => null,
                    'previous' => $state['stored'],
                    'message'  => 'Waiting for a new connection (pre-unlock session ignored).',
                ];
            }
            return ['action' => 'no_session', 'mac' => null, 'previous' => $state['stored']];
        }

        $live      = $liveRow['mac'];
        $enforced  = $state['radcheck'];   // authoritative
        $stored    = $state['stored'];

        /* ── Case 1: a real, enforced lock exists ───────────────────────── */
        if ($enforced !== null) {
            if (strcasecmp($enforced, $live) !== 0) {
                /* Session predates the lock, or RADIUS is not enforcing it. */
                return [
                    'action'   => 'violation',
                    'mac'      => $live,
                    'previous' => $enforced,
                    'message'  => "locked to {$enforced}, session used {$live}",
                ];
            }
            /* Enforced value matches the session — just repair the mirror. */
            if ($stored === null || strcasecmp($stored, $enforced) !== 0 || $rearm > 0) {
                mac_lock_apply($conn, $username, $enforced, true);
                return [
                    'action'   => 'mirrored',
                    'mac'      => $enforced,
                    'previous' => $stored,
                    'message'  => "customers.mac_address repaired to {$enforced}",
                ];
            }
            return ['action' => 'kept', 'mac' => $enforced, 'previous' => $stored];
        }

        /* ── Case 2: never enforced — bind to the first NEW incoming MAC ─── */
        $ok = mac_lock_apply($conn, $username, $live, false);
        if (!$ok) return ['action' => 'error', 'mac' => $live, 'previous' => $stored];

        return [
            'action'   => $stored === null ? 'locked_first' : 'locked_recapture',
            'mac'      => $live,
            'previous' => $stored,
            'message'  => $stored === null
                ? "locked to first MAC {$live}"
                : "re-locked {$stored} -> {$live} (previous value was never enforced)",
        ];
    }
}
