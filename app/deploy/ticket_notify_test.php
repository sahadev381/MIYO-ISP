<?php
/**
 * ticket_notify_test.php — DB side of the "create ticket from user page" test.
 *   php ticket_notify_test.php setup [email]
 *   php ticket_notify_test.php show
 *   php ticket_notify_test.php teardown
 */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit("CLI only\n"); }
require_once dirname(__DIR__) . '/config.php';

$U    = 'tickettest01';
$mode = $argv[1] ?? 'show';

if ($mode === 'setup') {
    $email = $argv[2] ?? '';

    foreach (['tickets' => 'customer_id', 'customers' => 'username'] as $t => $col) {
        if ($t === 'tickets') {
            $cid = 0;
            $r = $conn->query("SELECT id FROM customers WHERE username='$U' LIMIT 1");
            if ($r && $row = $r->fetch_row()) $cid = (int)$row[0];
            if ($cid) $conn->query("DELETE FROM tickets WHERE customer_id=$cid");
        } else {
            $conn->query("DELETE FROM customers WHERE username='$U'");
        }
    }
    $conn->query("DELETE FROM notification_log WHERE username='$U'");

    $r = $conn->query("SELECT id FROM branches ORDER BY id LIMIT 1");
    $branch = 1; if ($r && ($row = $r->fetch_row())) $branch = (int)$row[0];
    $r = $conn->query("SELECT id FROM plans ORDER BY id LIMIT 1");
    $plan = null; if ($r && ($row = $r->fetch_row())) $plan = (int)$row[0];

    $pass = password_hash('TestPass!2026', PASSWORD_DEFAULT);
    $name = 'Ticket Test User';
    $phone = '9856060283';
    $addr = 'Test Address';
    $exp = date('Y-m-d', strtotime('+30 days'));

    $s = $conn->prepare("INSERT INTO customers
        (username, password, full_name, phone, email, address, plan_id, branch_id, expiry, status)
        VALUES (?,?,?,?,?,?,?,?,?,'active')");
    if ($s === false) { echo "prepare failed: " . $conn->error . "\n"; exit(1); }
    $s->bind_param('ssssssiis', $U, $pass, $name, $phone, $email, $addr, $plan, $branch, $exp);
    if ($s->execute() === false) { echo "insert failed: " . $s->error . "\n"; exit(1); }
    echo "created $U (branch=$branch plan=$plan email=" . ($email ?: 'none') . " phone=$phone)\n";
    $s->close();
    exit(0);
}

if ($mode === 'teardown') {
    $cid = 0;
    $r = $conn->query("SELECT id FROM customers WHERE username='$U' LIMIT 1");
    if ($r && $row = $r->fetch_row()) $cid = (int)$row[0];
    if ($cid) { $conn->query("DELETE FROM tickets WHERE customer_id=$cid"); echo "tickets deleted: " . $conn->affected_rows . "\n"; }
    $conn->query("DELETE FROM customers WHERE username='$U'");
    echo "customer deleted: " . $conn->affected_rows . "\n";
    $conn->query("DELETE FROM notification_log WHERE username='$U'");
    echo "notification_log deleted: " . $conn->affected_rows . "\n";
    exit(0);
}

/* show */
echo "--- tickets for $U ---\n";
$r = $conn->query("SELECT t.id, t.subject, t.priority, t.status, t.branch_id, t.created_at
                     FROM tickets t JOIN customers c ON t.customer_id=c.id
                    WHERE c.username='$U' ORDER BY t.id DESC");
if ($r && $r->num_rows) { while ($x = $r->fetch_assoc()) {
    printf("  #%s | %s | %s | %s | branch=%s | %s\n", $x['id'], $x['subject'], $x['priority'], $x['status'], $x['branch_id'], $x['created_at']);
} } else { echo "  (none)\n"; }

echo "\n--- notification_log for $U ---\n";
$r = $conn->query("SELECT id, event, channel, recipient, status, LEFT(COALESCE(detail,''),70) d, created_at
                     FROM notification_log WHERE username='$U' ORDER BY id DESC");
if ($r && $r->num_rows) { while ($x = $r->fetch_assoc()) {
    printf("  #%s | %s/%s -> %s | %s | %s | %s\n", $x['id'], $x['event'], $x['channel'], $x['recipient'], $x['status'], $x['d'], $x['created_at']);
} } else { echo "  (none)\n"; }
