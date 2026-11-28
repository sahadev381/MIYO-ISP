<?php
/**
 * deploy/fix_hold_anomalies.php
 *
 * Repairs customers whose `on_hold` flag does not match the hold machinery
 * that user_view.php actually implements.
 *
 * A REAL hold (the HOLD button) writes all of:
 *   expiry                 = today + 10 years   (so cron_block_expired skips it)
 *   hold_date              = today
 *   hold_expiry_snapshot   = the customer's real expiry
 *   radcheck Auth-Type := Reject                (so RADIUS refuses them)
 *
 * A legacy/HMS import set on_hold = 1 but none of the above. Those rows are
 * not actually suspended. Since 2026-11-03 the expiry rule no longer skips
 * on_hold, so past-expiry ones are already blocked and parked in the EXPIRED
 * pool by FreeRADIUS. The only remaining leak is on_hold rows that are still
 * INSIDE their paid period: they authenticate normally and get a normal pool.
 *
 * Usage (dry-run is the default — nothing is written without --apply):
 *   php fix_hold_anomalies.php                    # report only
 *   php fix_hold_anomalies.php --apply --hold     # suspend the future-expiry ones
 *   php fix_hold_anomalies.php --apply --release  # clear on_hold on expired ones
 *
 * --hold     apply the real hold state to on_hold rows that are NOT expired
 *            (they keep their paid days in hold_expiry_snapshot and get them
 *            back on UNHOLD).
 * --release  clear on_hold on rows that are ALREADY expired. Their on_hold
 *            flag is meaningless now; expiry/blocked already describe them.
 *
 * Both actions are reversible: --hold via the normal UNHOLD button, --release
 * by re-setting on_hold = 1.
 */
require_once __DIR__ . '/../config.php';

$apply   = in_array('--apply',   $argv, true);
$do_hold = in_array('--hold',    $argv, true);
$release = in_array('--release', $argv, true);

if (!$do_hold && !$release) {
    $do_hold = $release = true;          // dry-run shows both groups
    $both    = true;
} else {
    $both    = false;
}

/* Rows that carry on_hold = 1 but are not in the real hold state. */
const ANOM = "COALESCE(c.on_hold, 0) = 1
              AND c.expiry <= DATE_ADD(CURDATE(), INTERVAL 5 YEAR)
              AND NOT EXISTS (SELECT 1 FROM radcheck rc
                              WHERE rc.username = c.username
                                AND rc.attribute = 'Auth-Type'
                                AND rc.value = 'Reject')";

function show(mysqli $c, string $sql, string $label): int {
    $r = $c->query($sql);
    if (!$r) { echo "  SQL ERROR: {$c->error}\n"; return -1; }
    $n = (int)($r->fetch_row()[0] ?? 0);
    printf("  %-52s %d\n", $label, $n);
    return $n;
}

echo $apply ? "=== APPLY MODE ===\n" : "=== DRY RUN (nothing will be written) ===\n";

$future = show($conn,
    "SELECT COUNT(*) FROM customers c WHERE " . ANOM . " AND c.expiry > CURDATE()",
    "on_hold, still inside paid period (would SUSPEND)");
$past = show($conn,
    "SELECT COUNT(*) FROM customers c WHERE " . ANOM . " AND c.expiry <= CURDATE()",
    "on_hold, already expired (on_hold flag is meaningless)");

if ($future > 0) {
    echo "\n--- the $future customer(s) that would be suspended by --hold ---\n";
    $r = $conn->query("SELECT c.username, c.expiry, DATEDIFF(c.expiry, CURDATE()) d,
                              COALESCE(c.connection_type,'pppoe') t,
                              (SELECT COUNT(*) FROM radacct ra
                                WHERE ra.username=c.username AND ra.acctstoptime IS NULL) live
                       FROM customers c WHERE " . ANOM . " AND c.expiry > CURDATE()
                       ORDER BY c.expiry");
    printf("  %-28s %-12s %5s %-8s %s\n", 'username', 'expiry', 'days', 'type', 'live');
    while ($x = $r->fetch_assoc())
        printf("  %-28s %-12s %5s %-8s %s\n",
            $x['username'], $x['expiry'], $x['d'], $x['t'], $x['live'] ? 'ONLINE' : '-');
}

if (!$apply) {
    echo "\nNothing written. Re-run with --apply --hold and/or --apply --release.\n";
    exit(0);
}

/* ── --hold ───────────────────────────────────────────────────────────── */
if ($do_hold && $future > 0) {
    echo "\n=== suspending $future customer(s) ===\n";
    $sel = $conn->query("SELECT c.username, c.expiry FROM customers c
                         WHERE " . ANOM . " AND c.expiry > CURDATE()");
    $rows = $sel->fetch_all(MYSQLI_ASSOC);

    $upd = $conn->prepare("UPDATE customers
                              SET hold_expiry_snapshot = ?,
                                  hold_date            = COALESCE(hold_date, CURDATE()),
                                  expiry               = DATE_ADD(CURDATE(), INTERVAL 10 YEAR)
                            WHERE username = ?");
    $rej = $conn->prepare("INSERT INTO radcheck (username, attribute, op, value)
                           VALUES (?, 'Auth-Type', ':=', 'Reject')");
    $del = $conn->prepare("DELETE FROM radcheck WHERE username = ? AND attribute = 'Auth-Type'");

    $conn->begin_transaction();
    try {
        $n = 0;
        foreach ($rows as $x) {
            $u = $x['username'];
            $snap = $x['expiry'];
            $upd->bind_param('ss', $snap, $u);
            $upd->execute();
            $del->bind_param('s', $u);
            $del->execute();
            $rej->bind_param('s', $u);
            $rej->execute();
            $n++;
        }
        $conn->commit();
        echo "  suspended $n customer(s); real expiry kept in hold_expiry_snapshot\n";
    } catch (\Throwable $e) {
        $conn->rollback();
        echo "  ROLLED BACK: " . $e->getMessage() . "\n";
    }
}

/* ── --release ────────────────────────────────────────────────────────── */
if ($release && $past > 0) {
    echo "\n=== clearing meaningless on_hold on $past expired customer(s) ===\n";
    if ($conn->query("UPDATE customers SET on_hold = 0, hold_date = NULL,
                          hold_expiry_snapshot = NULL
                      WHERE " . ANOM . " AND expiry <= CURDATE()")) {
        echo "  cleared on {$conn->affected_rows} row(s)\n";
    } else {
        echo "  FAILED: {$conn->error}\n";
    }
}

echo "\n=== after ===\n";
show($conn, "SELECT COUNT(*) FROM customers c WHERE " . ANOM,
    "remaining on_hold anomalies");
show($conn, "SELECT COUNT(*) FROM customers WHERE COALESCE(on_hold,0)=1",
    "on_hold = 1 total");
