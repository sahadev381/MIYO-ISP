<?php
/** cleanup_e2e_types.php — remove any leftover E2E customer types + the fixture customer. */
include __DIR__ . '/../config.php';

$r = $conn->query("SELECT id, name FROM customer_types WHERE name LIKE 'E2E %'");
if ($r) {
    while ($t = $r->fetch_assoc()) {
        $conn->query("UPDATE customers SET customer_type_id = NULL WHERE customer_type_id = " . (int)$t['id']);
        $conn->query("DELETE FROM customer_types WHERE id = " . (int)$t['id']);
        echo "removed type #{$t['id']} {$t['name']}\n";
    }
}
/* Safety net: make sure the 5 default types are still present. */
$defaults = ['Home','SOHO','Corporate','Tender','Institution'];
$have = [];
$r = $conn->query("SELECT name FROM customer_types");
while ($t = $r->fetch_assoc()) $have[$t['name']] = true;
$missing = array_values(array_diff($defaults, array_keys($have)));
if ($missing) echo "MISSING default types: " . implode(', ', $missing) . " (run the migration to re-seed)\n";
else echo "all default types present\n";

$conn->query("DELETE FROM customers WHERE username = 'ctype_e2e_user'");
echo "fixture customer removed\n";
