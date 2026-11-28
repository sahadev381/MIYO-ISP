<?php
/*
 * user_graph_data.php
 * Returns JSON for usage graph.
 * SOURCE: radacct table directly — no dependency on usage_logs cron.
 *
 * Params:
 *   user  = username (required)
 *   range = daily | weekly | monthly | yearly  (default: daily)
 *   days  = number of past days to show for daily (default: 30)
 */
include 'config.php';

header('Content-Type: application/json');
header('Cache-Control: no-cache');

$user  = trim($_GET['user']  ?? '');
$range = trim($_GET['range'] ?? 'daily');
$days  = max(7, min(365, (int)($_GET['days'] ?? 30)));

if (!$user) {
    echo json_encode(['labels'=>[], 'download'=>[], 'upload'=>[], 'total'=>[], 'error'=>'No user']);
    exit;
}

$u = $conn->real_escape_string($user);

/* ── Build query based on range ────────────────────────────── */
switch ($range) {

    case 'weekly':
        /*  Last 24 weeks grouped by ISO week  */
        $sql = "
            SELECT
                DATE_FORMAT(acctstarttime, '%x-W%v')     AS label,
                ROUND(SUM(acctoutputoctets) / 1048576, 2) AS dl_mb,
                ROUND(SUM(acctinputoctets)  / 1048576, 2) AS ul_mb
            FROM radacct
            WHERE username = '$u'
              AND acctstarttime >= DATE_SUB(NOW(), INTERVAL 24 WEEK)
            GROUP BY DATE_FORMAT(acctstarttime, '%x%v'), label
            ORDER BY MIN(acctstarttime) ASC
        ";
        break;

    case 'monthly':
        /*  Last 24 months grouped by YYYY-MM  */
        $sql = "
            SELECT
                DATE_FORMAT(acctstarttime, '%b %Y')        AS label,
                ROUND(SUM(acctoutputoctets) / 1048576, 2)  AS dl_mb,
                ROUND(SUM(acctinputoctets)  / 1048576, 2)  AS ul_mb
            FROM radacct
            WHERE username = '$u'
              AND acctstarttime >= DATE_SUB(NOW(), INTERVAL 24 MONTH)
            GROUP BY DATE_FORMAT(acctstarttime, '%Y-%m'), label
            ORDER BY MIN(acctstarttime) ASC
        ";
        break;

    case 'yearly':
        /*  All years in data  */
        $sql = "
            SELECT
                DATE_FORMAT(acctstarttime, '%Y')           AS label,
                ROUND(SUM(acctoutputoctets) / 1048576, 2)  AS dl_mb,
                ROUND(SUM(acctinputoctets)  / 1048576, 2)  AS ul_mb
            FROM radacct
            WHERE username = '$u'
            GROUP BY label
            ORDER BY label ASC
        ";
        break;

    case 'daily':
    default:
        /*  Last N days grouped by date  */
        $sql = "
            SELECT
                DATE_FORMAT(acctstarttime, '%d %b')        AS label,
                ROUND(SUM(acctoutputoctets) / 1048576, 2)  AS dl_mb,
                ROUND(SUM(acctinputoctets)  / 1048576, 2)  AS ul_mb
            FROM radacct
            WHERE username = '$u'
              AND acctstarttime >= DATE_SUB(NOW(), INTERVAL $days DAY)
            GROUP BY DATE(acctstarttime), label
            ORDER BY DATE(acctstarttime) ASC
        ";
        break;
}

$result = $conn->query($sql);

if (!$result) {
    echo json_encode([
        'labels'   => [],
        'download' => [],
        'upload'   => [],
        'total'    => [],
        'error'    => $conn->error
    ]);
    exit;
}

$labels   = [];
$download = [];
$upload   = [];
$total    = [];

while ($row = $result->fetch_assoc()) {
    $dl = (float)$row['dl_mb'];
    $ul = (float)$row['ul_mb'];
    $labels[]   = $row['label'];
    $download[] = $dl;
    $upload[]   = $ul;
    $total[]    = round($dl + $ul, 2);
}

echo json_encode([
    'labels'   => $labels,
    'download' => $download,
    'upload'   => $upload,
    'total'    => $total,
    'count'    => count($labels),
    'range'    => $range,
]);
