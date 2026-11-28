<?php
/**
 * test_kick.php — prove includes/session_kick.php terminates a live PPPoE session.
 *
 *   php deploy/test_kick.php <username>
 *
 * Prints the session before and after, so you can see the customer move off
 * the EXPIRED pool (10.10.10.x) and back onto the normal pool.
 */
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/session_kick.php';

$user = $argv[1] ?? 'pnt_test';

function live_session(mysqli $conn, string $user): ?array
{
    $st = $conn->prepare("SELECT radacctid, acctstarttime, framedipaddress, nasipaddress
                          FROM radacct WHERE username = ? AND acctstoptime IS NULL
                          ORDER BY radacctid DESC LIMIT 1");
    $st->bind_param('s', $user);
    $st->execute();
    $row = $st->get_result()->fetch_assoc();
    $st->close();
    return $row ?: null;
}

echo "=== BEFORE ===\n";
$b = live_session($conn, $user);
printf("  %s\n", $b ? "#{$b['radacctid']} ip={$b['framedipaddress']} since={$b['acctstarttime']} nas={$b['nasipaddress']}" : 'offline');

echo "\n=== KICK ===\n";
$t0 = microtime(true);
$n  = pppoe_kick($conn, $user, $detail);
printf("  returned=%d  detail=%s  (%.2fs)\n", $n, $detail, microtime(true) - $t0);

echo "\n=== AFTER (immediate) ===\n";
$a = live_session($conn, $user);
printf("  %s\n", $a ? "#{$a['radacctid']} ip={$a['framedipaddress']}" : 'offline — session closed');

echo "\n=== waiting up to 45s for re-authentication ===\n";
$deadline = time() + 45;
$newIp = null;
while (time() < $deadline) {
    sleep(3);
    $s = live_session($conn, $user);
    if ($s && (!$b || (int)$s['radacctid'] !== (int)$b['radacctid'])) {
        $newIp = $s['framedipaddress'];
        printf("  new session #%s ip=%s after %ds\n", $s['radacctid'], $newIp, 45 - ($deadline - time()));
        break;
    }
    echo "  … still down\n";
}

echo "\n=== RESULT ===\n";
if ($newIp === null) {
    echo "  customer did not reconnect within 45s (ONT may be idle — check manually)\n";
} elseif (str_starts_with($newIp, '10.10.10.')) {
    echo "  FAIL — came back on the EXPIRED pool ($newIp)\n";
} else {
    echo "  PASS — came back on the normal pool ($newIp)\n";
}
