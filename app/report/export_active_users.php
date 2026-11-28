<?php
include '../config.php';
include '../includes/auth.php';
requireView('reports');

header('Content-Type: text/csv');
header('Content-Disposition: attachment; filename="active_users.csv"');

$output = fopen('php://output', 'w');

// CSV Header
fputcsv($output, ['Username', 'Full Name', 'Plan', 'Speed', 'IP', 'NAS IP', 'Login Time', 'Download', 'Upload']);

$limit = 30;

/* Same definition as report/active_users.php — sessions still open */
$bwhere = branchWhere('c');

$result = $conn->query("
    SELECT
        r.username,
        c.full_name,
        p.name          AS plan_name,
        p.speed,
        r.framedipaddress,
        r.nasipaddress,
        r.acctstarttime,
        r.acctoutputoctets,
        r.acctinputoctets
    FROM radacct r
    LEFT JOIN customers c ON r.username = c.username
    LEFT JOIN plans p     ON c.plan_id  = p.id
    WHERE r.acctstoptime IS NULL
      AND ($bwhere)
    ORDER BY r.acctstarttime DESC
    LIMIT $limit
");

if ($result) {
    while ($row = $result->fetch_assoc()) {
        fputcsv($output, [
            $row['username'],
            $row['full_name'],
            $row['plan_name'],
            $row['speed'],
            $row['framedipaddress'],
            $row['nasipaddress'],
            $row['acctstarttime'],
            $row['acctoutputoctets'],
            $row['acctinputoctets']
        ]);
    }
}

fclose($output);
exit;
