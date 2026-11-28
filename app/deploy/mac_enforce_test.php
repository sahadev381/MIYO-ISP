<?php
/**
 * mac_enforce_test.php — end-to-end proof that the MAC lock written by
 * liveMacAutoLock() is actually enforced by FreeRADIUS.
 *
 * Creates a throw-away RADIUS user, then sends two Access-Requests with
 * radclient: one from the locked MAC (must be accepted) and one from a
 * different MAC (must be rejected). Cleans up afterwards.
 *
 * Usage: php mac_enforce_test.php
 */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit("CLI only\n"); }
require_once __DIR__ . '/../config.php';

$U    = 'zz_radtest';
$PASS = 'TestPass123!';
$GOOD = 'AA:BB:CC:00:00:09';
$BAD  = 'AA:BB:CC:00:00:0A';

function radius_auth($user, $pass, $mac) {
    $req = sprintf("User-Name = %s\nUser-Password = %s\nCalling-Station-Id = %s\n",
        $user, $pass, $mac);
    $tmp = tempnam(sys_get_temp_dir(), 'rad');
    file_put_contents($tmp, $req);
    $out = shell_exec("/usr/bin/radclient -x -r 2 -t 3 127.0.0.1:1812 auth testing123 < " . escapeshellarg($tmp) . " 2>&1");
    @unlink($tmp);
    return (string)$out;
}

$cleanup = function () use ($conn, $U) {
    $conn->query("DELETE FROM radcheck  WHERE username='" . $conn->real_escape_string($U) . "'");
    $conn->query("DELETE FROM radreply  WHERE username='" . $conn->real_escape_string($U) . "'");
    $conn->query("DELETE FROM radusergroup WHERE username='" . $conn->real_escape_string($U) . "'");
};
$cleanup();

$pass = 0; $fail = 0;
function ok($n, $c, $d = '') {
    global $pass, $fail;
    if ($c) { $pass++; echo "PASS  $n" . ($d ? "  — $d" : "") . "\n"; }
    else    { $fail++; echo "FAIL  $n" . ($d ? "  — $d" : "") . "\n"; }
}

/* ── 1. baseline: user with a password but NO MAC lock ──────────────────── */
$st = $conn->prepare("INSERT INTO radcheck (username, attribute, op, value) VALUES (?, 'Cleartext-Password', ':=', ?)");
$st->bind_param('ss', $U, $PASS); $st->execute(); $st->close();

$out = radius_auth($U, $PASS, $BAD);
ok('baseline (no MAC lock): any MAC is accepted', stripos($out, 'Access-Accept') !== false,
   trim(preg_replace('/\s+/', ' ', substr($out, 0, 70))));

/* ── 2. apply the lock the way the cron does ────────────────────────────── */
$conn->query("DELETE FROM radcheck WHERE username='" . $conn->real_escape_string($U) . "' AND attribute='Calling-Station-Id'");
$st = $conn->prepare("INSERT INTO radcheck (username, attribute, op, value) VALUES (?, 'Calling-Station-Id', '==', ?)");
$st->bind_param('ss', $U, $GOOD); $st->execute(); $st->close();

/* ── 3. correct MAC + correct password → accept ─────────────────────────── */
$out = radius_auth($U, $PASS, $GOOD);
ok('locked MAC: correct device accepted', stripos($out, 'Access-Accept') !== false,
   trim(preg_replace('/\s+/', ' ', substr($out, 0, 70))));

/* ── 4. wrong MAC + correct password → reject ───────────────────────────── */
$out = radius_auth($U, $PASS, $BAD);
ok('locked MAC: other device rejected', stripos($out, 'Access-Reject') !== false,
   trim(preg_replace('/\s+/', ' ', substr($out, 0, 70))));

/* ── 5. wrong MAC + WRONG password → still reject (no bypass) ───────────── */
$out = radius_auth($U, 'nope', $BAD);
ok('locked MAC: wrong password also rejected', stripos($out, 'Access-Reject') !== false);

/* ── 6. correct MAC + wrong password → reject (password still required) ─── */
$out = radius_auth($U, 'nope', $GOOD);
ok('locked MAC: password still required', stripos($out, 'Access-Reject') !== false);

$cleanup();
$left = $conn->query("SELECT COUNT(*) n FROM radcheck WHERE username='zz_radtest'")->fetch_assoc()['n'];
ok('cleanup removed test rows', (int)$left === 0, "remaining=$left");

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
