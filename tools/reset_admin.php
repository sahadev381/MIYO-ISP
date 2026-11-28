<?php
/**
 * Reset the superadmin password (useful if it was lost).
 *   php tools/reset_admin.php                 -> generates a random password
 *   php tools/reset_admin.php "NewPass123"   -> sets an explicit password
 */
$cred = '/var/www/db_credentials.php';
if (!file_exists($cred)) { fwrite(STDERR, "ISP System not installed on this host.\n"); exit(1); }
require $cred;
mysqli_report(MYSQLI_REPORT_OFF);
$db = new mysqli(DB_HOST, DB_USER, DB_PASS, DB_NAME);
if ($db->connect_error) { fwrite(STDERR, "DB error: {$db->connect_error}\n"); exit(1); }
$db->set_charset('utf8mb4');

$pass = $argv[1] ?? bin2hex(random_bytes(8));
$hash = password_hash($pass, PASSWORD_BCRYPT, ['cost' => 12]);
$stmt = $db->prepare("UPDATE admins SET password = ? WHERE role = 'superadmin' ORDER BY id LIMIT 1");
$stmt->bind_param('s', $hash);
if (!$stmt->execute()) { fwrite(STDERR, "Update failed: {$stmt->error}\n"); exit(1); }
echo "Superadmin password reset.\n";
echo "Affected rows: {$stmt->affected_rows}\n";
echo "New password : $pass\n";
echo "Login at     : http://<server>/isp-system/\n";
