<?php
include 'config.php';
include 'includes/auth.php';

header('Content-Type: application/json');
header('Cache-Control: no-cache');

$q = trim($_GET['q'] ?? '');
if (strlen($q) < 2) { echo '[]'; exit; }

$safe = $conn->real_escape_string($q);

/* ── Branch filter: fix WHERE/AND logic ── */
if (isSuperAdmin()) {
    $branch_filter = '1=1';
} else {
    $branch_filter = 'c.branch_id = ' . (int)$_SESSION['branch_id'];
}

$sql = "
    SELECT
        c.id,
        c.branch_id,
        c.username,
        c.full_name,
        c.phone,
        c.email,
        c.status,
        c.expiry,
        b.name  AS branch_name,
        p.name  AS plan_name,
        IF(ra.username IS NOT NULL, 1, 0) AS is_online
    FROM customers c
    LEFT JOIN branches b ON c.branch_id = b.id
    LEFT JOIN plans    p ON c.plan_id   = p.id
    LEFT JOIN (
        SELECT DISTINCT username FROM radacct WHERE acctstoptime IS NULL
    ) ra ON ra.username = c.username
    WHERE
        ($branch_filter)
        AND (
            c.username   LIKE '%$safe%' OR
            c.full_name  LIKE '%$safe%' OR
            c.phone      LIKE '%$safe%' OR
            c.email      LIKE '%$safe%' OR
            c.address    LIKE '%$safe%' OR
            c.user_code  LIKE '%$safe%'
        )
    ORDER BY is_online DESC, c.full_name ASC
    LIMIT 15
";

$res = $conn->query($sql);

if (!$res) {
    echo json_encode(['error' => $conn->error]);
    exit;
}

$out = [];
while ($row = $res->fetch_assoc()) {
    $out[] = $row;
}

echo json_encode($out);
