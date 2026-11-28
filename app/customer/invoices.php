<?php
$page_title = 'My Invoices';
include '../user-config.php';
include '../includes/customer.php';
include '../includes/user-header.php';

$cid = (int)$_SESSION['customer_id'];
$cu  = $conn->query("SELECT username FROM customers WHERE id=$cid")->fetch_assoc();
$uname = $conn->real_escape_string($cu['username'] ?? '');

$per_page = 10;
$page     = max(1,(int)($_GET['page']??1));
$total    = (int)$conn->query("SELECT COUNT(*) c FROM invoices WHERE username='$uname'")->fetch_assoc()['c'];
$pages    = max(1,(int)ceil($total/$per_page));
$page     = min($page,$pages);
$offset   = ($page-1)*$per_page;

$invoices = $conn->query("SELECT * FROM invoices WHERE username='$uname' ORDER BY id DESC LIMIT $per_page OFFSET $offset");
$totals   = $conn->query("SELECT COALESCE(SUM(final_amount),0) grand,COUNT(*) cnt,SUM(status='paid') paid,SUM(status='credit') credit,SUM(status='unpaid') unpaid FROM invoices WHERE username='$uname'")->fetch_assoc();
?>

<div class="cp-page-header">
    <h2><i class="fa fa-file-invoice" style="color:var(--ds-violet);margin-right:8px;"></i>My Invoices</h2>
    <p><?= $total ?> invoice<?= $total!=1?'s':'' ?> total</p>
</div>

<!-- Summary -->
<div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(130px,1fr));gap:12px;margin-bottom:18px;">
    <?php
    $sumItems = [
        [$totals['cnt'],'Total','#dbeafe','#1d4ed8','fa-file-invoice'],
        [$totals['paid'],'Paid','#dcfce7','#16a34a','fa-circle-check'],
        [$totals['credit'],'Credit','#fef9c3','#92400e','fa-clock'],
        [$totals['unpaid'],'Unpaid','#fee2e2','#dc2626','fa-circle-exclamation'],
        ['Rs '.number_format($totals['grand']),'Total Paid','#ede9fe','#6d28d9','fa-money-bill-wave'],
    ];
    foreach ($sumItems as [$val,$lbl,$bg,$col,$ico]): ?>
    <div class="cp-stat">
        <div class="cp-stat-icon" style="background:<?=$bg?>;color:<?=$col?>;"><i class="fa <?=$ico?>"></i></div>
        <div><div class="cp-stat-val" style="font-size:16px;"><?=$val?></div><div class="cp-stat-lbl"><?=$lbl?></div></div>
    </div>
    <?php endforeach; ?>
</div>

<div class="cp-card">
    <div class="cp-card-head" style="border-left:4px solid var(--ds-violet);">
        <span><i class="fa fa-list" style="color:var(--ds-violet);"></i> Invoice History</span>
    </div>
    <div style="overflow-x:auto;">
    <table class="cp-table">
        <thead><tr>
            <th>#</th><th>Date</th><th>Months</th><th>Plan</th>
            <th>Amount</th><th>Method</th><th>Status</th><th>Expiry</th>
        </tr></thead>
        <tbody>
        <?php if ($invoices && $invoices->num_rows > 0):
            $rn = $offset+1;
            while ($inv=$invoices->fetch_assoc()):
                $sc = match($inv['status']??''){
                    'paid'=>'cb-green','credit'=>'cb-amber',default=>'cb-red'};
        ?>
        <tr>
            <td style="color:var(--text-muted);font-size:11px;font-weight:700;"><?=$rn++?></td>
            <td style="white-space:nowrap;"><?=date('d M Y',strtotime($inv['created_at']))?></td>
            <td><span class="cp-badge cb-blue"><?=$inv['months']?> mo</span></td>
            <td style="font-size:12px;"><?=htmlspecialchars($inv['plan_name']??'—')?></td>
            <td style="font-weight:700;color:var(--ds-success);">Rs <?=number_format($inv['final_amount']??$inv['amount'])?></td>
            <td style="font-size:12px;"><?=ucfirst($inv['payment_method']??'—')?></td>
            <td><span class="cp-badge <?=$sc?>"><?=ucfirst($inv['status']??'N/A')?></span></td>
            <td style="font-size:12px;"><?=$inv['expiry_date']?date('d M Y',strtotime($inv['expiry_date'])):'—'?></td>
        </tr>
        <?php endwhile; else: ?>
        <tr><td colspan="8" style="padding:30px;text-align:center;color:var(--text-muted);">
            <i class="fa fa-file-invoice" style="font-size:28px;display:block;margin-bottom:8px;color:var(--ds-line-strong);"></i>No invoices found.
        </td></tr>
        <?php endif; ?>
        </tbody>
    </table>
    </div>
    <!-- Pagination -->
    <?php if ($pages > 1): ?>
    <div style="display:flex;justify-content:space-between;align-items:center;padding:12px 16px;border-top:1px solid var(--border);flex-wrap:wrap;gap:8px;">
        <span style="font-size:12px;color:var(--text-muted);">Page <?=$page?> of <?=$pages?></span>
        <div style="display:flex;gap:4px;">
            <?php for ($i=1;$i<=$pages;$i++): ?>
            <a href="?page=<?=$i?>" style="display:inline-flex;align-items:center;justify-content:center;
                min-width:32px;height:32px;border-radius:7px;border:1.5px solid var(--border);
                background:<?=$i===$page?'var(--ds-brand)':'var(--bg-card)'?>;
                color:<?=$i===$page?'var(--ds-ink-inverse)':'var(--text-primary)'?>;font-size:12.5px;text-decoration:none;">
                <?=$i?>
            </a>
            <?php endfor; ?>
        </div>
    </div>
    <?php endif; ?>
</div>
</main></body></html>
