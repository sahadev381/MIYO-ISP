<?php
require 'config.php';
if (!moduleEnabled('cashdesk')) { echo json_encode([]); exit; }
if (!isLoggedIn()) { echo json_encode([]); exit; }
header('Content-Type: application/json');
$q = trim($_GET['q'] ?? '');
if (!$q) { echo json_encode([]); exit; }
$like = '%'.$conn->real_escape_string($q).'%';

/* Branch filter — superadmin sees all, others see own branch only */
$branch_where = '';
if (!isSuperAdmin() && !empty($_SESSION['branch_id'])) {
    $bid = (int)$_SESSION['branch_id'];
    $branch_where = "AND c.branch_id = $bid";
}

echo json_encode($conn->query("
    SELECT c.username, c.full_name, c.phone, c.expiry, c.status, c.plan_id,
           p.name plan_name
    FROM customers c LEFT JOIN plans p ON c.plan_id=p.id
    WHERE (c.username LIKE '$like' OR c.full_name LIKE '$like' OR c.phone LIKE '$like')
    $branch_where
    ORDER BY c.username LIMIT 12
")->fetch_all(MYSQLI_ASSOC));
