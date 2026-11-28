<?php
/**
 * stale_threshold_test.php — prove the stale-session window is correct.
 *
 * Creates three synthetic open sessions:
 *   A) last interim 6 min ago   -> must SURVIVE (old 5-min rule killed this)
 *   B) last interim 12 min ago  -> must SURVIVE (still inside 25-min window)
 *   C) last interim 40 min ago  -> must be CLOSED (genuinely abandoned)
 *
 *   php stale_threshold_test.php setup
 *   php stale_threshold_test.php check
 *   php stale_threshold_test.php teardown
 */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit("CLI only\n"); }
require_once dirname(__DIR__) . '/config.php';

$prefix = 'zzstaletest';
$mode   = $argv[1] ?? '';

function mk(mysqli $c, string $uid, string $user, int $minsAgo): void
{
    $stmt = $c->prepare("
        INSERT INTO radacct
            (acctsessionid, acctuniqueid, username, nasipaddress, acctstarttime, acctupdatetime,
             acctstoptime, acctterminatecause, acctsessiontime, callingstationid, acctinterval)
        VALUES (?, ?, ?, '10.255.255.1',
                NOW() - INTERVAL ? MINUTE, NOW() - INTERVAL ? MINUTE,
                NULL, '', ?, 'ZZ:ST:AL:ET:ES:T0', 600)
    ");
    if ($stmt === false) { echo "prepare failed: " . $c->error . "\n"; exit(1); }
    $secs = $minsAgo * 60;
    $stmt->bind_param('sssiii', $uid, $uid, $user, $minsAgo, $minsAgo, $secs);
    if ($stmt->execute() === false) { echo "insert failed: " . $stmt->error . "\n"; exit(1); }
    $stmt->close();
}

if ($mode === 'teardown') {
    $conn->query("DELETE FROM radacct WHERE username LIKE '$prefix%'");
    echo "deleted: " . $conn->affected_rows . "\n";
    exit(0);
}

if ($mode === 'setup') {
    $conn->query("DELETE FROM radacct WHERE username LIKE '$prefix%'");
    $t = time();
    mk($conn, "zzstaleA$t", "{$prefix}_a_6min",  6);
    mk($conn, "zzstaleB$t", "{$prefix}_b_12min", 12);
    mk($conn, "zzstaleC$t", "{$prefix}_c_40min", 40);
    echo "created 3 synthetic sessions\n";
    exit(0);
}

/* check */
$r = $conn->query("
    SELECT username,
           TIMESTAMPDIFF(MINUTE, acctupdatetime, NOW()) AS idle_min,
           acctstoptime,
           acctterminatecause
      FROM radacct
     WHERE username LIKE '$prefix%'
     ORDER BY username
");
if (!$r || $r->num_rows === 0) { echo "no test rows\n"; exit(1); }

$expect = [
    "{$prefix}_a_6min"  => 'OPEN',
    "{$prefix}_b_12min" => 'OPEN',
    "{$prefix}_c_40min" => 'CLOSED',
];

$pass = 0; $fail = 0;
printf("%-22s %-8s %-8s %-10s %s\n", 'username', 'idle', 'state', 'expected', 'result');
while ($x = $r->fetch_assoc()) {
    $state = $x['acctstoptime'] === null ? 'OPEN' : 'CLOSED';
    $want  = $expect[$x['username']] ?? '?';
    $ok    = ($state === $want);
    $ok ? $pass++ : $fail++;
    printf("%-22s %-8s %-8s %-10s %s\n",
        $x['username'], $x['idle_min'] . 'm', $state, $want, $ok ? 'PASS' : 'FAIL');
}
echo "\npass=$pass fail=$fail\n";
exit($fail > 0 ? 1 : 0);
