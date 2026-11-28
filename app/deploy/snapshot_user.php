<?php
/**
 * deploy/snapshot_user.php — dump everything bulk_update.php can touch, as JSON,
 * so a test run can be reversed exactly.
 *
 * Usage: php snapshot_user.php <username>          # print snapshot
 *        php snapshot_user.php <username> --restore <file>
 */
require '/var/www/html/isp-system/config.php';

$u = $argv[1] ?? '';
if ($u === '') { fwrite(STDERR, "usage: snapshot_user.php <username> [--restore <file>]\n"); exit(1); }

function snap(mysqli $c, string $u): array
{
    $out = ['customers' => null, 'radcheck' => [], 'radreply' => []];
    $st = $c->prepare("SELECT username, plan_id, branch_id, customer_type_id, expiry,
                              status, blocked, COALESCE(on_hold,0) on_hold
                       FROM customers WHERE username = ? LIMIT 1");
    $st->bind_param('s', $u);
    $st->execute();
    $out['customers'] = $st->get_result()->fetch_assoc();

    foreach (['radcheck', 'radreply'] as $t) {
        $st = $c->prepare("SELECT attribute, op, value FROM `$t` WHERE username = ? ORDER BY attribute");
        $st->bind_param('s', $u);
        $st->execute();
        $r = $st->get_result();
        while ($x = $r->fetch_assoc()) $out[$t][] = $x;
    }
    return $out;
}

if (($argv[2] ?? '') === '--restore') {
    $file = $argv[3] ?? '';
    $data = json_decode((string)@file_get_contents($file), true);
    if (!$data) { fwrite(STDERR, "cannot read snapshot $file\n"); exit(1); }

    $c = $data['customers'];
    $st = $conn->prepare("UPDATE customers SET plan_id=?, branch_id=?, customer_type_id=?,
                                 expiry=?, status=?, blocked=?, on_hold=?
                          WHERE username=?");
    $st->bind_param('iiissiis',
        $c['plan_id'], $c['branch_id'], $c['customer_type_id'],
        $c['expiry'], $c['status'], $c['blocked'], $c['on_hold'], $u);
    $st->execute();
    echo "customers restored ({$st->affected_rows} row)\n";

    foreach (['radcheck', 'radreply'] as $t) {
        $conn->query("DELETE FROM `$t` WHERE username='" . $conn->real_escape_string($u) . "'");
        foreach ($data[$t] as $row) {
            $st = $conn->prepare("INSERT INTO `$t` (username, attribute, op, value) VALUES (?,?,?,?)");
            $st->bind_param('ssss', $u, $row['attribute'], $row['op'], $row['value']);
            $st->execute();
        }
        echo "$t restored (" . count($data[$t]) . " row(s))\n";
    }
    exit(0);
}

echo json_encode(snap($conn, $u), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), "\n";
