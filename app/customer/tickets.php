<?php
$page_title = 'Support Tickets';
include '../user-config.php';
include '../includes/customer.php';
include '../includes/user-header.php';

$cid     = (int)$_SESSION['customer_id'];
$filter  = $_GET['status'] ?? '';
$where   = "customer_id=$cid" . ($filter ? " AND status='".($cid=$conn->real_escape_string($filter))."'" : '');
$cid     = (int)$_SESSION['customer_id'];
$where   = "customer_id=$cid" . ($filter ? " AND status='".$conn->real_escape_string($filter)."'" : '');
$tickets = $conn->query("SELECT * FROM tickets WHERE $where ORDER BY id DESC");
$counts  = $conn->query("SELECT status,COUNT(*) c FROM tickets WHERE customer_id=$cid GROUP BY status")->fetch_all(MYSQLI_ASSOC);
$cnt     = array_column($counts,'c','status');
?>
<div class="cp-page-header">
    <h2><i class="fa fa-headset" style="color:var(--ds-violet);margin-right:8px;"></i>Support Tickets</h2>
    <p>Track your support requests</p>
</div>

<div style="display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:10px;margin-bottom:16px;">
    <div style="display:flex;gap:6px;flex-wrap:wrap;">
        <a href="tickets.php" style="padding:5px 12px;border-radius:20px;font-size:12px;font-weight:600;text-decoration:none;border:1.5px solid var(--border);background:<?= !$filter?'var(--ds-brand)':'var(--bg-card)' ?>;color:<?= !$filter?'var(--ds-ink-inverse)':'var(--text-secondary)' ?>;">All</a>
        <?php foreach (['Open'=>'cb-red','In Progress'=>'cb-amber','Closed'=>'cb-gray'] as $s=>$cls): ?>
        <a href="?status=<?= urlencode($s) ?>" style="padding:5px 12px;border-radius:20px;font-size:12px;font-weight:600;text-decoration:none;border:1.5px solid var(--border);background:<?= $filter===$s?'var(--ds-brand)':'var(--bg-card)' ?>;color:<?= $filter===$s?'var(--ds-ink-inverse)':'var(--text-secondary)' ?>;">
            <?= $s ?> <?php if ($cnt[$s] ?? 0): ?><span style="background:rgba(0,0,0,0.15);padding:0 5px;border-radius:10px;font-size:10px;"><?= $cnt[$s] ?></span><?php endif; ?>
        </a>
        <?php endforeach; ?>
    </div>
    <a href="ticket_new.php" class="cp-btn cp-btn-primary cp-btn-sm">
        <i class="fa fa-plus"></i> New Ticket
    </a>
</div>

<div class="cp-card">
    <div style="overflow-x:auto;">
    <table class="cp-table">
        <thead><tr>
            <th>#</th><th>Subject</th><th>Priority</th><th>Status</th><th>Date</th><th></th>
        </tr></thead>
        <tbody>
        <?php if ($tickets && $tickets->num_rows > 0):
            while ($t = $tickets->fetch_assoc()):
                $sc = match($t['status']??''){
                    'Open'=>'cb-red','In Progress'=>'cb-amber',default=>'cb-gray'};
                $pc = match($t['priority']??''){
                    'High'=>'cb-red','Low'=>'cb-green',default=>'cb-amber'};
        ?>
        <tr>
            <td style="font-family:monospace;font-size:11.5px;color:var(--text-muted);">#<?= $t['id'] ?></td>
            <td style="font-weight:600;max-width:220px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;">
                <a href="ticket_view.php?id=<?= $t['id'] ?>" style="color:var(--text-primary);text-decoration:none;">
                    <?= htmlspecialchars($t['subject']) ?>
                </a>
            </td>
            <td><span class="cp-badge <?= $pc ?>"><?= htmlspecialchars($t['priority'] ?? '—') ?></span></td>
            <td><span class="cp-badge <?= $sc ?>"><?= htmlspecialchars($t['status'] ?? '—') ?></span></td>
            <td style="font-size:12px;white-space:nowrap;"><?= date('d M Y', strtotime($t['created_at'])) ?></td>
            <td><a href="ticket_view.php?id=<?= $t['id'] ?>" class="cp-btn cp-btn-gray cp-btn-sm"><i class="fa fa-eye"></i> View</a></td>
        </tr>
        <?php endwhile; else: ?>
        <tr><td colspan="6" style="padding:40px;text-align:center;color:var(--text-muted);">
            <i class="fa fa-headset" style="font-size:32px;display:block;margin-bottom:10px;color:var(--ds-line-strong);"></i>
            No tickets found. <a href="ticket_new.php" style="color:var(--ds-brand);">Create one</a>
        </td></tr>
        <?php endif; ?>
        </tbody>
    </table>
    </div>
</div>

</main></body></html>
