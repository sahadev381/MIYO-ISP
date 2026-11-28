<?php
/**
 * e2e_admin_fixture.php — create / reset a dedicated test admin used by the
 * Playwright harnesses. Safe: only ever touches the account named `e2echeck`.
 *
 *   sudo -n -u www-data php deploy/e2e_admin_fixture.php
 *   sudo -n -u www-data php deploy/e2e_admin_fixture.php drop
 */
include __DIR__ . '/../config.php';

$U = 'e2echeck';
$P = 'E2eCheck!2026';
$action = $argv[1] ?? 'create';

$conn->query("DELETE FROM admins WHERE username = '$U'");
if ($action === 'drop') { echo "e2e admin removed\n"; exit; }

$cols = [];
$r = $conn->query("SHOW COLUMNS FROM admins");
while ($c = $r->fetch_assoc()) $cols[$c['Field']] = $c;

echo "admins columns: " . implode(', ', array_keys($cols)) . "\n";

$hash = password_hash($P, PASSWORD_DEFAULT);

/* Build the INSERT from whatever columns actually exist. */
$vals = ['username' => "'$U'", 'password' => "'" . $conn->real_escape_string($hash) . "'"];
if (isset($cols['full_name']))  $vals['full_name']  = "'E2E Check'";
if (isset($cols['email']))      $vals['email']      = "'e2e@example.invalid'";
if (isset($cols['role']))       $vals['role']       = "'superadmin'";
if (isset($cols['role_id'])) {
    $rid = 1;
    $rr = $conn->query("SELECT id FROM roles ORDER BY id LIMIT 1");
    if ($rr && $x = $rr->fetch_assoc()) $rid = (int)$x['id'];
    $vals['role_id'] = (string)$rid;
}
if (isset($cols['status']))     $vals['status']     = "'active'";
if (isset($cols['is_active']))  $vals['is_active']  = '1';
if (isset($cols['created_at'])) $vals['created_at'] = 'NOW()';
if (isset($cols['login_attempts'])) $vals['login_attempts'] = '0';

$keys = array_keys($vals);
$sql  = "INSERT INTO admins (" . implode(',', $keys) . ") VALUES (" . implode(',', array_values($vals)) . ")";

if ($conn->query($sql)) {
    echo "e2e admin created id=" . $conn->insert_id . "\n";
} else {
    echo "ERR " . $conn->error . "\n";
    exit(1);
}
