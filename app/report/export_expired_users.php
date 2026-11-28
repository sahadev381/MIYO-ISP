<?php
include '../config.php';
include '../includes/auth.php';
requireView('reports');

header('Content-Type: text/csv');
header('Content-Disposition: attachment; filename="expired_users.csv"');

$output = fopen('php://output', 'w');

// CSV Header
fputcsv($output, ['Username', 'Plan', 'Speed', 'Expiry Date', 'Status']);

$limit = 30;

/* Same definition as report/expired_users.php */
$bwhere = branchWhere('u');

$result = $conn->query("
    SELECT
        u.username,
        u.expiry,
        u.status,
        p.name AS plan_name,
        p.speed
    FROM customers u
    LEFT JOIN plans p ON u.plan_id = p.id
    WHERE (u.expiry <= CURDATE() OR u.status = 'expired')
      AND ($bwhere)
    ORDER BY u.expiry DESC
    LIMIT $limit
");

if ($result) {
    while ($row = $result->fetch_assoc()) {
        fputcsv($output, [
            $row['username'],
            $row['plan_name'],
            $row['speed'],
            $row['expiry'],
            $row['status']
        ]);
    }
}

fclose($output);
exit;
