<?php
include '../config.php';
include '../includes/auth.php';
requireView('reports');

header('Content-Type: text/csv');
header('Content-Disposition: attachment; filename="expiring_users.csv"');

$output = fopen('php://output', 'w');

// CSV Header
fputcsv($output, ['Username', 'Plan', 'Speed', 'Expiry Date', 'Status']);

$limit = 30;

/* Same definition as report/expiring_users.php (default window: 7 days) */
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
    WHERE u.expiry >= CURDATE()
      AND u.expiry <= DATE_ADD(CURDATE(), INTERVAL 7 DAY)
      AND ($bwhere)
    ORDER BY u.expiry ASC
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
