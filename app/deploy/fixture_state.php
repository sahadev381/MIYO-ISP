<?php
/** deploy/fixture_state.php — radius rows + reject count for the zzbulk fixtures. */
require '/var/www/html/isp-system/config.php';

$like = 'zzbulk%';

echo "-- radcheck --\n";
$st = $conn->prepare("SELECT username, attribute, value FROM radcheck
                      WHERE username LIKE ? ORDER BY username, attribute");
$st->bind_param('s', $like);
$st->execute();
$r = $st->get_result();
if (!$r->num_rows) echo "  (none)\n";
while ($x = $r->fetch_assoc())
    printf("  %-10s %-22s %s\n", $x['username'], $x['attribute'], $x['value']);

echo "-- radreply --\n";
$st = $conn->prepare("SELECT username, attribute, value FROM radreply
                      WHERE username LIKE ? ORDER BY username");
$st->bind_param('s', $like);
$st->execute();
$r = $st->get_result();
if (!$r->num_rows) echo "  (none)\n";
while ($x = $r->fetch_assoc())
    printf("  %-10s %-22s %s\n", $x['username'], $x['attribute'], $x['value']);

$st = $conn->prepare("SELECT COUNT(*) v FROM radcheck
                      WHERE username LIKE ? AND attribute = 'Auth-Type'");
$st->bind_param('s', $like);
$st->execute();
echo "-- Auth-Type reject rows: " . $st->get_result()->fetch_assoc()['v'] . " --\n";
