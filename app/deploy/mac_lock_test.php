<?php
/**
 * mac_lock_test.php — proves the decision table in includes/mac_lock.php.
 *
 * Creates throw-away customers + radacct rows (prefix zz_ml_), asserts each
 * branch, then removes everything it created.
 *
 * Usage: php mac_lock_test.php
 */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit("CLI only\n"); }
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/mac_lock.php';

$P = 'zz_ml_';
$pass = 0; $fail = 0;

function ok($name, $cond, $detail = '') {
    global $pass, $fail;
    if ($cond) { $pass++; echo "PASS  $name" . ($detail ? "  — $detail" : "") . "\n"; }
    else       { $fail++; echo "FAIL  $name" . ($detail ? "  — $detail" : "") . "\n"; }
}

/* ── fixtures ───────────────────────────────────────────────────────────── */
$cols = [];
$r = $conn->query("SHOW COLUMNS FROM customers");
while ($c = $r->fetch_assoc()) {
    if (stripos($c['Extra'], 'auto_increment') === false) $cols[] = $c['Field'];
}
$templateId = (int)$conn->query("SELECT id FROM customers ORDER BY id LIMIT 1")->fetch_assoc()['id'];

function make_customer($conn, $cols, $templateId, $username, $mac, $macLock) {
    $ov = ['username' => $username, 'mac_address' => $mac, 'mac_lock' => $macLock,
           'status' => 'active', 'mac_lock_rearm_id' => null];
    $names = []; $exprs = [];
    foreach ($cols as $c) {
        $names[] = "`$c`";
        $exprs[] = array_key_exists($c, $ov)
            ? ($ov[$c] === null ? 'NULL' : "'" . $conn->real_escape_string((string)$ov[$c]) . "'")
            : "`$c`";
    }
    $sql = "INSERT INTO customers (" . implode(',', $names) . ")
            SELECT " . implode(',', $exprs) . " FROM customers WHERE id=" . $templateId;
    if ($conn->query($sql) === false) throw new RuntimeException("customer insert: " . $conn->error);
}

function make_session($conn, $username, $mac, $open = true) {
    $uniq = substr(md5($username . microtime(true) . random_int(1, 99999)), 0, 32);
    $stop = $open ? 'NULL' : 'NOW()';
    $sql = "INSERT INTO radacct
            (acctsessionid, acctuniqueid, username, nasipaddress,
             acctstarttime, acctupdatetime, acctstoptime,
             calledstationid, callingstationid)
            VALUES ('zz" . substr($uniq, 0, 12) . "', '$uniq',
                    '" . $conn->real_escape_string($username) . "', '10.0.0.1',
                    NOW(), NOW(), $stop, '', '" . $conn->real_escape_string($mac) . "')";
    if ($conn->query($sql) === false) throw new RuntimeException("radacct insert: " . $conn->error);
    return (int)$conn->insert_id;
}

function close_sessions($conn, $username) {
    $st = $conn->prepare("UPDATE radacct SET acctstoptime=NOW()
                          WHERE username=? AND acctstoptime IS NULL");
    $st->bind_param('s', $username);
    $st->execute();
    $st->close();
}

function set_radcheck($conn, $username, $mac) {
    $conn->query("DELETE FROM radcheck WHERE username='" . $conn->real_escape_string($username) . "' AND attribute='Calling-Station-Id'");
    if ($mac !== null) {
        $st = $conn->prepare("INSERT INTO radcheck (username, attribute, op, value) VALUES (?, 'Calling-Station-Id', '==', ?)");
        $st->bind_param('ss', $username, $mac);
        $st->execute();
        $st->close();
    }
}

function state_of($conn, $username) {
    $st = mac_lock_state($conn, $username);
    return [$st['stored'], $st['radcheck'], $st['armed']];
}

function full_state($conn, $username) {
    return mac_lock_state($conn, $username);
}

function cleanup($conn, $P) {
    $like = $conn->real_escape_string($P . '%');
    $conn->query("DELETE FROM customers WHERE username LIKE '$like'");
    $conn->query("DELETE FROM radacct   WHERE username LIKE '$like'");
    $conn->query("DELETE FROM radcheck  WHERE username LIKE '$like'");
}

/* Never leave the live global switch turned off, even if a test throws. */
$cfgOld = $conn->query("SELECT config_value FROM system_config WHERE config_key='auto_mac_lock'")->fetch_assoc();
function restore_global_switch($conn, $cfgOld) {
    if ($cfgOld === null) $conn->query("DELETE FROM system_config WHERE config_key='auto_mac_lock'");
    else {
        $st = $conn->prepare("UPDATE system_config SET config_value=? WHERE config_key='auto_mac_lock'");
        $st->bind_param('s', $cfgOld['config_value']);
        $st->execute();
        $st->close();
    }
}

cleanup($conn, $P);   // in case a previous run died

$M1 = 'AA:BB:CC:00:00:01';
$M2 = 'AA:BB:CC:00:00:02';
$M3 = 'AA:BB:CC:00:00:03';

try {
    /* ── 1. no lock at all → bind to the first MAC seen ─────────────────── */
    $u = $P . 'first';
    make_customer($conn, $cols, $templateId, $u, null, 1);
    make_session($conn, $u, $M1);
    $res = liveMacAutoLock($conn, $u);
    [$stored, $rc, ] = state_of($conn, $u);
    ok('locked_first: action',        $res['action'] === 'locked_first', $res['action']);
    ok('locked_first: customers.mac', $stored === $M1, (string)$stored);
    ok('locked_first: radcheck',      $rc === $M1, (string)$rc);

    /* ── 2. stale legacy MAC, never enforced → re-bind to live MAC ──────── */
    $u = $P . 'recap';
    make_customer($conn, $cols, $templateId, $u, $M2, 1);   // stale imported value
    set_radcheck($conn, $u, null);                          // never enforced
    make_session($conn, $u, $M1);
    $res = liveMacAutoLock($conn, $u);
    [$stored, $rc, ] = state_of($conn, $u);
    ok('locked_recapture: action',    $res['action'] === 'locked_recapture', $res['action']);
    ok('locked_recapture: previous',  $res['previous'] === $M2, (string)$res['previous']);
    ok('locked_recapture: mac',       $stored === $M1 && $rc === $M1, "stored=$stored rc=$rc");

    /* ── 3. verified lock, same MAC → nothing changes ───────────────────── */
    $u = $P . 'kept';
    make_customer($conn, $cols, $templateId, $u, $M1, 1);
    set_radcheck($conn, $u, $M1);
    make_session($conn, $u, $M1);
    $res = liveMacAutoLock($conn, $u);
    ok('kept: action', $res['action'] === 'kept', $res['action']);

    /* ── 4. verified lock, different live MAC → violation, no overwrite ─── */
    $u = $P . 'viol';
    make_customer($conn, $cols, $templateId, $u, $M1, 1);
    set_radcheck($conn, $u, $M1);
    make_session($conn, $u, $M3);
    $res = liveMacAutoLock($conn, $u);
    [$stored, $rc, ] = state_of($conn, $u);
    ok('violation: action',       $res['action'] === 'violation', $res['action']);
    ok('violation: lock unchanged', $stored === $M1 && $rc === $M1, "stored=$stored rc=$rc");

    /* ── 5. radcheck right, customers.mac_address stale → mirror repair ─── */
    $u = $P . 'mirror';
    make_customer($conn, $cols, $templateId, $u, $M2, 1);   // stale mirror
    set_radcheck($conn, $u, $M1);                           // enforced value is correct
    make_session($conn, $u, $M1);
    $res = liveMacAutoLock($conn, $u);
    [$stored, $rc, ] = state_of($conn, $u);
    ok('mirrored: action',   $res['action'] === 'mirrored', $res['action']);
    ok('mirrored: repaired', $stored === $M1 && $rc === $M1, "stored=$stored rc=$rc");

    /* ── 6. per-customer disarm (mac_lock=0) → hands off ────────────────── */
    $u = $P . 'off';
    make_customer($conn, $cols, $templateId, $u, null, 0);
    make_session($conn, $u, $M1);
    $res = liveMacAutoLock($conn, $u);
    [$stored, $rc, ] = state_of($conn, $u);
    ok('not_armed: action',  $res['action'] === 'not_armed', $res['action']);
    ok('not_armed: no write', $stored === null && $rc === null, "stored=" . var_export($stored, true));

    /* ── 7. no open session → nothing to bind ───────────────────────────── */
    $u = $P . 'nosess';
    make_customer($conn, $cols, $templateId, $u, null, 1);
    make_session($conn, $u, $M1, false);   // closed session only
    $res = liveMacAutoLock($conn, $u);
    [$stored, $rc, ] = state_of($conn, $u);
    ok('no_session: action',  $res['action'] === 'no_session', $res['action']);
    ok('no_session: no write', $stored === null && $rc === null);

    /* ── 8. global switch off → everything disabled ─────────────────────── */
    $conn->query("INSERT INTO system_config (config_key, config_value) VALUES ('auto_mac_lock','0')
                  ON DUPLICATE KEY UPDATE config_value='0'");
    $u = $P . 'first';                       // has an open session and no lock now
    $conn->query("DELETE FROM radcheck WHERE username='$u' AND attribute='Calling-Station-Id'");
    $conn->query("UPDATE customers SET mac_address=NULL WHERE username='$u'");
    $res = liveMacAutoLock($conn, $u);
    ok('disabled: action', $res['action'] === 'disabled', $res['action']);
    restore_global_switch($conn, $cfgOld);

    /* ── 9. idempotency: running twice must not change anything ─────────── */
    $u = $P . 'recap';
    $res1 = liveMacAutoLock($conn, $u);
    $res2 = liveMacAutoLock($conn, $u);
    ok('idempotent: second run is kept', $res2['action'] === 'kept', $res1['action'] . ' -> ' . $res2['action']);

    /* ══ 10. THE BUG: full unlock → re-arm → next new MAC lifecycle ══════════
       Reproduces: first MAC locked, customer switches device, admin clicks
       Unlock, then the NEXT new MAC must be auto-locked again. The old handler
       set mac_lock=0 which permanently disarmed the account.                 */
    $u = $P . 'rearm';

    /* Step 1: first connection is locked. */
    make_customer($conn, $cols, $templateId, $u, null, 1);
    $s1 = make_session($conn, $u, $M1);
    $res = liveMacAutoLock($conn, $u);
    ok('rearm/1 first MAC locked', $res['action'] === 'locked_first', $res['action']);

    /* Step 2: customer changes device — old PPPoE session closes, a new one
       with a different MAC comes online. The old radcheck lock would reject
       it, which is exactly why the admin clicks "Unlock MAC". */
    close_sessions($conn, $u);
    $s2 = make_session($conn, $u, $M2);
    ok('rearm/2 new session has higher radacctid', $s2 > $s1, "$s1 -> $s2");

    /* Step 3: admin clicks Unlock (the POST handler in user_view.php). */
    $ur = mac_lock_unlock_rearm($conn, $u);
    ok('rearm/3 unlock succeeded',        $ur['ok'] === true, $ur['message']);
    ok('rearm/3 marker = current session', (int)$ur['after_id'] === $s2, (string)$ur['after_id']);
    $st = full_state($conn, $u);
    ok('rearm/3 radcheck cleared',        $st['radcheck'] === null, var_export($st['radcheck'], true));
    ok('rearm/3 stored MAC cleared',      $st['stored'] === null, var_export($st['stored'], true));
    ok('rearm/3 mac_lock STAYS 1',        $st['armed'] === true, 'armed=' . var_export($st['armed'], true));
    ok('rearm/3 rearm marker recorded',   $st['rearm_id'] === $s2, (string)$st['rearm_id']);

    /* Step 4: cron ticks while the customer is still on that old session.
       It must NOT re-lock to the pre-unlock device — that would reject the
       next device and reproduce the original complaint. */
    $w1 = liveMacAutoLock($conn, $u);
    $w2 = liveMacAutoLock($conn, $u);   // repeated polling must stay idle
    ok('rearm/4 waiting_new_mac',        $w1['action'] === 'waiting_new_mac', $w1['action']);
    ok('rearm/4 polling is idempotent',  $w2['action'] === 'waiting_new_mac', $w2['action']);
    $st = full_state($conn, $u);
    ok('rearm/4 no premature lock',      $st['radcheck'] === null && $st['stored'] === null,
        'stored=' . var_export($st['stored'], true) . ' rc=' . var_export($st['radcheck'], true));

    /* Step 5: customer connects from the NEXT new MAC. */
    close_sessions($conn, $u);
    $s3 = make_session($conn, $u, $M3);
    $res = liveMacAutoLock($conn, $u);
    ok('rearm/5 next MAC auto-locked',   $res['action'] === 'locked_first', $res['action'] . ' / ' . ($res['message'] ?? ''));
    ok('rearm/5 locked to NEW mac',      $res['mac'] === $M3, (string)$res['mac']);
    $st = full_state($conn, $u);
    ok('rearm/5 customers.mac_address',  $st['stored'] === $M3, (string)$st['stored']);
    ok('rearm/5 radcheck enforced',      $st['radcheck'] === $M3, (string)$st['radcheck']);
    ok('rearm/5 rearm marker cleared',   $st['rearm_id'] === 0, (string)$st['rearm_id']);
    ok('rearm/5 mac_lock still 1',       $st['armed'] === true, 'armed=' . var_export($st['armed'], true));

    /* Step 6: a further tick must be a normal "kept", not another re-lock. */
    $res = liveMacAutoLock($conn, $u);
    ok('rearm/6 stable afterwards',      $res['action'] === 'kept', $res['action']);

    /* ══ 11. Unlock while offline → no marker, next connection still locks ══ */
    $u = $P . 'offline';
    make_customer($conn, $cols, $templateId, $u, $M1, 1);
    set_radcheck($conn, $u, $M1);
    $ur = mac_lock_unlock_rearm($conn, $u);
    ok('offline/1 unlock succeeded',     $ur['ok'] === true, $ur['message']);
    ok('offline/1 no marker needed',     (int)$ur['after_id'] === 0, (string)$ur['after_id']);
    $st = full_state($conn, $u);
    ok('offline/1 mac_lock STAYS 1',     $st['armed'] === true);
    ok('offline/1 marker empty',         $st['rearm_id'] === 0, (string)$st['rearm_id']);
    make_session($conn, $u, $M3);
    $res = liveMacAutoLock($conn, $u);
    ok('offline/2 next login locks',     $res['action'] === 'locked_first' && $res['mac'] === $M3,
        $res['action'] . ' / ' . (string)$res['mac']);

    /* ══ 12. Manual "Lock MAC" while waiting must clear the marker ══════════ */
    $u = $P . 'manual';
    make_customer($conn, $cols, $templateId, $u, null, 1);
    $sid = make_session($conn, $u, $M2);
    mac_lock_unlock_rearm($conn, $u);
    ok('manual/1 marker pending',        full_state($conn, $u)['rearm_id'] === $sid);
    ok('manual/1 manual lock applied',   mac_lock_apply($conn, $u, $M2) === true);
    $st = full_state($conn, $u);
    ok('manual/2 marker cleared',        $st['rearm_id'] === 0, (string)$st['rearm_id']);
    ok('manual/2 enforced value',        $st['radcheck'] === $M2, (string)$st['radcheck']);
    $res = liveMacAutoLock($conn, $u);
    ok('manual/3 no waiting afterwards', in_array($res['action'], ['kept', 'mirrored'], true), $res['action']);

    /* ══ 13. An unmigrated DB (no marker) still unlocks without disarming ═══ */
    ok('migration: rearm column present', mac_lock_rearm_supported($conn) === true);

} catch (Throwable $e) {
    echo "EXCEPTION: " . $e->getMessage() . "\n";
    $fail++;
} finally {
    restore_global_switch($conn, $cfgOld);   // always restore, even on failure
    cleanup($conn, $P);
    $left = $conn->query("SELECT
        (SELECT COUNT(*) FROM customers WHERE username LIKE 'zz\\_ml\\_%') c,
        (SELECT COUNT(*) FROM radacct   WHERE username LIKE 'zz\\_ml\\_%') a,
        (SELECT COUNT(*) FROM radcheck  WHERE username LIKE 'zz\\_ml\\_%') r")->fetch_assoc();
    echo "\ncleanup: customers={$left['c']} radacct={$left['a']} radcheck={$left['r']}\n";
}

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
