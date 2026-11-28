<?php
require '../config.php';
require '../includes/auth.php';
requireModule('call_center');
requireView('call_center');
$page_title = "Call Report";

$from = $_GET['from'] ?? date('Y-m-01');
$to   = $_GET['to'] ?? date('Y-m-d');

/* TOTAL CALLS */
$stmt = $conn->prepare("
    SELECT COUNT(*) as total
    FROM call_logs
    WHERE DATE(call_time) BETWEEN ? AND ?
");
$stmt->bind_param("ss", $from, $to);
$stmt->execute();
$total = $stmt->get_result()->fetch_assoc()['total'];

/* ANSWERED */
$stmt = $conn->prepare("
    SELECT COUNT(*) as total
    FROM call_logs
    WHERE call_status='Answered'
    AND DATE(call_time) BETWEEN ? AND ?
");
$stmt->bind_param("ss", $from, $to);
$stmt->execute();
$answered = $stmt->get_result()->fetch_assoc()['total'];

/* MISSED */
$stmt = $conn->prepare("
    SELECT COUNT(*) as total
    FROM call_logs
    WHERE call_status='No Answer'
    AND DATE(call_time) BETWEEN ? AND ?
");
$stmt->bind_param("ss", $from, $to);
$stmt->execute();
$missed = $stmt->get_result()->fetch_assoc()['total'];

/* BUSY */
$stmt = $conn->prepare("
    SELECT COUNT(*) as total
    FROM call_logs
    WHERE call_status='Busy'
    AND DATE(call_time) BETWEEN ? AND ?
");
$stmt->bind_param("ss", $from, $to);
$stmt->execute();
$busy = $stmt->get_result()->fetch_assoc()['total'];

/* FOLLOW UPS */
$stmt = $conn->prepare("
    SELECT COUNT(*) as total
    FROM call_logs
    WHERE follow_up_date IS NOT NULL
    AND DATE(call_time) BETWEEN ? AND ?
");
$stmt->bind_param("ss", $from, $to);
$stmt->execute();
$followups = $stmt->get_result()->fetch_assoc()['total'];

/* PER AGENT REPORT */
$agents = $conn->query("
    SELECT agent,
        COUNT(*) as total_calls,
        SUM(call_status='Answered') as answered,
        SUM(call_status='No Answer') as missed,
        SUM(call_status='Busy') as busy
    FROM call_logs
    WHERE DATE(call_time) BETWEEN '$from' AND '$to'
    GROUP BY agent
");

include '../includes/header.php';
include '../includes/sidebar.php';
include '../includes/topbar.php';
?>

<style>
.card {
    background:var(--ds-surface);
    padding:15px;
    border-radius:10px;
    box-shadow:0 2px 8px rgba(0,0,0,0.1);
    min-width:150px;
    text-align:center;
}
</style>

<div class="main" role="main">

<h2><i class="fa fa-bar-chart"></i> Call Center Report</h2>

<!-- FILTER -->
<form method="get" style="margin-bottom:15px;">
    <i class="fa fa-calendar"></i>
    <input type="date" name="from" value="<?= $from ?>">
    <input type="date" name="to" value="<?= $to ?>">
    <button type="submit">
        <i class="fa fa-filter"></i> Filter
    </button>
<?php echo csrf_field(); ?>
</form>

<!-- SUMMARY CARDS -->
<div style="display:flex;gap:10px;flex-wrap:wrap;">

    <div class="card">
        <i class="fa fa-phone"></i><br>
        Total Calls<br>
        <b><?= $total ?></b>
    </div>

    <div class="card">
        <i class="fa fa-check-circle"></i><br>
        Answered<br>
        <b><?= $answered ?></b>
    </div>

    <div class="card">
        <i class="fa fa-times-circle"></i><br>
        Missed<br>
        <b><?= $missed ?></b>
    </div>

    <div class="card">
        <i class="fa fa-exclamation-triangle"></i><br>
        Busy<br>
        <b><?= $busy ?></b>
    </div>

    <div class="card">
        <i class="fa fa-calendar-check-o"></i><br>
        Follow-ups<br>
        <b><?= $followups ?></b>
    </div>

</div>

<br>

<!-- AGENT REPORT -->
<h3><i class="fa fa-users"></i> Agent Performance</h3>

<table border="1" width="100%">

<tr>
    <th><i class="fa fa-user"></i> Agent</th>
    <th><i class="fa fa-phone"></i> Total</th>
    <th><i class="fa fa-check"></i> Answered</th>
    <th><i class="fa fa-close"></i> Missed</th>
    <th><i class="fa fa-exclamation"></i> Busy</th>
</tr>

<?php while($a = $agents->fetch_assoc()): ?>
<tr>
    <td><i class="fa fa-user-circle"></i> <?= $a['agent'] ?></td>
    <td><?= $a['total_calls'] ?></td>
    <td style="color:green;">
        <i class="fa fa-check-circle"></i> <?= $a['answered'] ?>
    </td>
    <td style="color:red;">
        <i class="fa fa-times-circle"></i> <?= $a['missed'] ?>
    </td>
    <td style="color:orange;">
        <i class="fa fa-exclamation-triangle"></i> <?= $a['busy'] ?>
    </td>
</tr>
<?php endwhile; ?>

</table>

</div>
