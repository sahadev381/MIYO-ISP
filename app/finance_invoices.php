<?php
include 'config.php';
include 'includes/auth.php';
requireView('financial');
$page_title = "Invoice Collection";
$active     = "financial";

/* ── Filters ── */
$f_admin  = trim($_GET['admin']  ?? '');
$f_status = trim($_GET['status'] ?? '');
$f_method = trim($_GET['method'] ?? '');
$f_from   = $_GET['from'] ?? date('Y-m-01');
$f_to     = $_GET['to']   ?? date('Y-m-d');
$f_q      = trim($_GET['q']   ?? '');
$f_plan   = (int)($_GET['plan']  ?? 0);
$f_branch = (int)($_GET['branch']?? 0);
$per_page = max(15,min(100,(int)($_GET['per']??25)));
$page     = max(1,(int)($_GET['page']??1));

$wheres = ["DATE(i.created_at) BETWEEN '".$conn->real_escape_string($f_from)."' AND '".$conn->real_escape_string($f_to)."'"];
if ($f_admin)  $wheres[] = "i.admin='".$conn->real_escape_string($f_admin)."'";
if ($f_status) $wheres[] = "i.status='".$conn->real_escape_string($f_status)."'";
if ($f_method) $wheres[] = "i.payment_method='".$conn->real_escape_string($f_method)."'";
if ($f_plan)   $wheres[] = "i.plan_id=$f_plan";
if ($f_q)      $wheres[] = "(i.username LIKE '%".$conn->real_escape_string($f_q)."%' OR c.full_name LIKE '%".$conn->real_escape_string($f_q)."%')";
if ($f_branch && isSuperAdmin()) $wheres[] = "c.branch_id=$f_branch";
$where = implode(' AND ', $wheres);

/* CSV export */
if (isset($_GET['export'])) {
    $rows = $conn->query("SELECT i.*,c.full_name,b.name branch FROM invoices i LEFT JOIN customers c ON i.username=c.username LEFT JOIN branches b ON c.branch_id=b.id WHERE $where ORDER BY i.id DESC");
    header('Content-Type: text/csv');
    header('Content-Disposition: attachment; filename="invoices_'.date('Ymd').'.csv"');
    $out = fopen('php://output','w');
    fputcsv($out,['ID','Date','Username','Full Name','Plan','Months','Amount','Discount','Final','Method','Status','Admin','Branch','TxnID']);
    while ($r=$rows->fetch_assoc()) fputcsv($out,[$r['id'],date('d M Y H:i',strtotime($r['created_at'])),$r['username'],$r['full_name'],$r['plan_name'],$r['months'],$r['amount'],$r['discount_value'],$r['final_amount'],$r['payment_method'],$r['status'],$r['admin'],$r['branch'],$r['txn_id']]);
    fclose($out); exit;
}

$total   = (int)$conn->query("SELECT COUNT(*) cnt FROM invoices i LEFT JOIN customers c ON i.username=c.username WHERE $where")->fetch_assoc()['cnt'];
$pages   = max(1,(int)ceil($total/$per_page));
$page    = min($page,$pages);
$offset  = ($page-1)*$per_page;
$invoices= $conn->query("SELECT i.*,c.full_name,b.name branch_name FROM invoices i LEFT JOIN customers c ON i.username=c.username LEFT JOIN branches b ON c.branch_id=b.id WHERE $where ORDER BY i.id DESC LIMIT $per_page OFFSET $offset");
$totals  = $conn->query("SELECT COALESCE(SUM(i.final_amount),0) grand, COALESCE(SUM(CASE WHEN i.status='paid' THEN i.final_amount ELSE 0 END),0) paid_sum, COALESCE(SUM(CASE WHEN i.status='unpaid' THEN i.final_amount ELSE 0 END),0) unpaid_sum, COALESCE(SUM(CASE WHEN i.status='credit' THEN i.final_amount ELSE 0 END),0) credit_sum, COUNT(*) cnt, SUM(i.status='paid') paid_cnt, SUM(i.status='unpaid') unpaid_cnt, SUM(i.status='credit') credit_cnt FROM invoices i LEFT JOIN customers c ON i.username=c.username WHERE $where")->fetch_assoc();
$admins_list = $conn->query("SELECT DISTINCT admin FROM invoices WHERE admin IS NOT NULL ORDER BY admin");
$plans_list  = $conn->query("SELECT id,name FROM plans ORDER BY name");
$branch_list = $conn->query("SELECT id,name FROM branches ORDER BY name");

include 'includes/header.php';
include 'includes/sidebar.php';
include 'includes/topbar.php';
?>
<style>
.fn-nav{display:flex;gap:8px;flex-wrap:wrap;margin-bottom:18px;}
.fn-nav-link{display:inline-flex;align-items:center;gap:6px;padding:8px 16px;border-radius:9px;font-size:12.5px;font-weight:600;text-decoration:none;border:1.5px solid var(--ds-line);background:var(--ds-surface);color:var(--ds-ink-2);transition:all .15s;}
.fn-nav-link:hover{border-color:var(--ds-brand);color:var(--ds-brand);text-decoration:none;}
.fn-nav-link.active{background:var(--ds-brand);color:var(--ds-ink-inverse);border-color:var(--ds-brand);}
.fn-filters{display:flex;align-items:flex-end;gap:10px;flex-wrap:wrap;background:var(--ds-surface);border:1px solid var(--ds-line);border-radius:12px;padding:14px 16px;margin-bottom:14px;box-shadow:var(--ds-shadow-sm);}
.fn-ff{display:flex;flex-direction:column;gap:4px;flex:1;min-width:120px;}
.fn-ff label{font-size:10.5px;font-weight:700;text-transform:uppercase;letter-spacing:.4px;color:var(--ds-ink-3);}
.fn-inp{padding:7px 11px;border-radius:8px;border:1.5px solid var(--ds-line);background:var(--ds-surface-2);color:var(--ds-ink);font-size:12.5px;font-family:inherit;outline:none;transition:border-color .15s;width:100%;box-sizing:border-box;}
.fn-inp:focus{border-color:var(--ds-accent);box-shadow:0 0 0 3px color-mix(in srgb, var(--ds-accent) 12%, transparent);}
.fn-btn{display:inline-flex;align-items:center;gap:6px;padding:8px 14px;border-radius:8px;font-size:12.5px;font-weight:600;border:none;cursor:pointer;font-family:inherit;text-decoration:none;transition:all .15s;white-space:nowrap;}
.fn-btn:hover{filter:brightness(.92);text-decoration:none;}
.fnb-blue{background:var(--ds-brand);color:var(--ds-ink-inverse);}.fnb-green{background:var(--ds-success);color:var(--ds-ink-inverse);}.fnb-gray{background:var(--ds-surface);color:var(--ds-ink-2);border:1.5px solid var(--ds-line);}
.fn-chips{display:grid;grid-template-columns:repeat(auto-fit,minmax(140px,1fr));gap:10px;margin-bottom:14px;}
.fn-chip{background:var(--ds-surface);border:1px solid var(--ds-line);border-radius:10px;padding:12px 14px;display:flex;align-items:center;gap:10px;box-shadow:var(--ds-shadow-sm);}
.fn-chip-icon{width:36px;height:36px;border-radius:9px;display:flex;align-items:center;justify-content:center;font-size:14px;flex-shrink:0;}
.fn-chip-val{font-size:15px;font-weight:800;color:var(--ds-ink);line-height:1.1;}
.fn-chip-lbl{font-size:10.5px;font-weight:600;color:var(--ds-ink-3);text-transform:uppercase;letter-spacing:.3px;margin-top:2px;}
.fn-tw{overflow-x:auto;border-radius:12px;border:1px solid var(--ds-line);box-shadow:var(--ds-shadow-sm);}
.fn-t{width:100%;border-collapse:collapse;font-size:12.5px;}
.fn-t th{padding:10px 13px;background-color:transparent;background-image:var(--ds-grad-table-head);color:var(--ds-brand-active);text-align:left;font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:.4px;white-space:nowrap;}
.fn-t td{padding:9px 13px;border-bottom:1px solid var(--ds-line);vertical-align:middle;}
.fn-t tr:last-child td{border-bottom:none;}
.fn-t tbody tr:hover td{background:color-mix(in srgb, var(--ds-brand) 4%, transparent);}
.fn-badge{display:inline-flex;align-items:center;gap:3px;padding:2px 9px;border-radius:20px;font-size:10.5px;font-weight:700;}
.fb-paid{background:var(--ds-success-soft);color:var(--ds-success);}.fb-unpaid{background:var(--ds-danger-soft);color:var(--ds-danger);}.fb-credit{background:var(--ds-warning-soft);color:var(--ds-warning);}
.fn-pg{display:flex;gap:4px;flex-wrap:wrap;padding:10px 0 4px;}
.fn-pb{display:inline-flex;align-items:center;justify-content:center;min-width:32px;height:32px;border-radius:7px;border:1.5px solid var(--ds-line);background:var(--ds-surface);color:var(--ds-ink);text-decoration:none;font-size:12.5px;transition:all .15s;}
.fn-pb:hover{background:var(--ds-brand);color:var(--ds-ink-inverse);border-color:var(--ds-brand);text-decoration:none;}
.fn-pb.active{background:var(--ds-brand);color:var(--ds-ink-inverse);border-color:var(--ds-brand);font-weight:700;}
.fn-pb.disabled{opacity:.4;pointer-events:none;}
</style>

<div class="main" role="main">
<div style="display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:12px;margin-bottom:18px;">
    <div>
        <h2 style="margin:0;font-size:19px;color:var(--text-primary);display:flex;align-items:center;gap:10px;">
            <i class="fa fa-file-invoice" style="color:var(--ds-brand);"></i> Invoice Collection
        </h2>
        <p style="margin:4px 0 0;font-size:12.5px;color:var(--text-muted);"><?= number_format($total) ?> invoices in filter</p>
    </div>
    <a href="?<?= http_build_query(array_merge($_GET,['export'=>1])) ?>" class="fn-btn fnb-green">
        <i class="fa fa-download"></i> Export CSV
    </a>
</div>

<div class="fn-nav">
    <a href="/isp-system/finance_dashboard.php" class="fn-nav-link"><i class="fa fa-gauge-high"></i> Dashboard</a>
    <a href="/isp-system/finance_invoices.php" class="fn-nav-link active"><i class="fa fa-file-invoice"></i> Invoices</a>
    <a href="/isp-system/finance_collection.php" class="fn-nav-link"><i class="fa fa-calendar-check"></i> Collection</a>
    <a href="/isp-system/finance_balances.php" class="fn-nav-link"><i class="fa fa-wallet"></i> Balances</a>
</div>


<!-- Filters -->
<form method="get" class="fn-filters">
    <div class="fn-ff"><label>From</label><input type="date" name="from" value="<?= $f_from ?>" class="fn-inp" onchange="this.form.submit()"></div>
    <div class="fn-ff"><label>To</label><input type="date" name="to" value="<?= $f_to ?>" class="fn-inp" onchange="this.form.submit()"></div>
    <div class="fn-ff" style="flex:2;"><label>Search</label><input type="text" name="q" value="<?= htmlspecialchars($f_q) ?>" class="fn-inp" placeholder="Username or name…"></div>
    <div class="fn-ff"><label>Collected By</label>
        <select name="admin" class="fn-inp" onchange="this.form.submit()">
            <option value="">All Admins</option>
            <?php if ($admins_list) while ($a=$admins_list->fetch_assoc()): ?>
            <option value="<?= htmlspecialchars($a['admin']) ?>" <?= $f_admin===$a['admin']?'selected':'' ?>><?= htmlspecialchars($a['admin']) ?></option>
            <?php endwhile; ?>
        </select>
    </div>
    <div class="fn-ff"><label>Status</label>
        <select name="status" class="fn-inp" onchange="this.form.submit()">
            <option value="">All</option>
            <option value="paid"   <?= $f_status==='paid'  ?'selected':'' ?>>✅ Paid</option>
            <option value="unpaid" <?= $f_status==='unpaid'?'selected':'' ?>>❌ Unpaid</option>
            <option value="credit" <?= $f_status==='credit'?'selected':'' ?>>📋 Credit</option>
        </select>
    </div>
    <div class="fn-ff"><label>Method</label>
        <select name="method" class="fn-inp" onchange="this.form.submit()">
            <option value="">All</option>
            <?php foreach(['cash'=>'💵 Cash','bank'=>'🏦 Bank','khalti'=>'🔵 Khalti','esewa'=>'🟢 eSewa','cheque'=>'📄 Cheque'] as $k=>$l): ?>
            <option value="<?=$k?>" <?=$f_method===$k?'selected':''?>><?=$l?></option>
            <?php endforeach; ?>
        </select>
    </div>
    <div class="fn-ff"><label>Plan</label>
        <select name="plan" class="fn-inp" onchange="this.form.submit()">
            <option value="0">All Plans</option>
            <?php if ($plans_list) while ($p=$plans_list->fetch_assoc()): ?>
            <option value="<?=$p['id']?>" <?=$f_plan==$p['id']?'selected':''?>><?=htmlspecialchars($p['name'])?></option>
            <?php endwhile; ?>
        </select>
    </div>
    <?php if (isSuperAdmin()): ?>
    <div class="fn-ff"><label>Branch</label>
        <select name="branch" class="fn-inp" onchange="this.form.submit()">
            <option value="0">All Branches</option>
            <?php if ($branch_list) while ($b=$branch_list->fetch_assoc()): ?>
            <option value="<?=$b['id']?>" <?=$f_branch==$b['id']?'selected':''?>><?=htmlspecialchars($b['name'])?></option>
            <?php endwhile; ?>
        </select>
    </div>
    <?php endif; ?>
    <select name="per" class="fn-inp" style="max-width:100px;" onchange="this.form.submit()">
        <?php foreach([15,25,50,100] as $o): ?><option value="<?=$o?>" <?=$per_page==$o?'selected':''?>><?=$o?>/pg</option><?php endforeach; ?>
    </select>
    <button type="submit" class="fn-btn fnb-blue"><i class="fa fa-filter"></i></button>
    <?php if ($f_admin||$f_status||$f_method||$f_q||$f_plan||$f_branch): ?>
    <a href="finance_invoices.php?from=<?=$f_from?>&to=<?=$f_to?>" class="fn-btn fnb-gray"><i class="fa fa-xmark"></i> Clear</a>
    <?php endif; ?>
<?php echo csrf_field(); ?>
</form>

<!-- Summary chips -->
<div class="fn-chips">
    <div class="fn-chip"><div class="fn-chip-icon" style="background:var(--ds-success-soft);color:var(--ds-success);"><i class="fa fa-circle-check"></i></div><div><div class="fn-chip-val">Rs <?= number_format($totals['paid_sum']) ?></div><div class="fn-chip-lbl">Paid (<?= $totals['paid_cnt'] ?>)</div></div></div>
    <div class="fn-chip"><div class="fn-chip-icon" style="background:var(--ds-danger-soft);color:var(--ds-danger);"><i class="fa fa-clock"></i></div><div><div class="fn-chip-val">Rs <?= number_format($totals['unpaid_sum']) ?></div><div class="fn-chip-lbl">Unpaid (<?= $totals['unpaid_cnt'] ?>)</div></div></div>
    <div class="fn-chip"><div class="fn-chip-icon" style="background:var(--ds-warning-soft);color:var(--ds-warning);"><i class="fa fa-file"></i></div><div><div class="fn-chip-val">Rs <?= number_format($totals['credit_sum']) ?></div><div class="fn-chip-lbl">Credit (<?= $totals['credit_cnt'] ?>)</div></div></div>
    <div class="fn-chip"><div class="fn-chip-icon" style="background:var(--ds-violet-soft);color:var(--ds-violet);"><i class="fa fa-coins"></i></div><div><div class="fn-chip-val">Rs <?= number_format($totals['grand']) ?></div><div class="fn-chip-lbl">Grand Total (<?= $totals['cnt'] ?>)</div></div></div>
</div>

<!-- Table -->
<div class="fn-tw">
<table class="fn-t">
    <thead><tr>
        <th>#</th><th>ID</th><th>Date</th><th>Customer</th><th>Plan</th>
        <th>Months</th><th>Amount</th><th>Final</th><th>Method</th>
        <th>Status</th><th>Collected By</th>
        <?php if (isSuperAdmin()): ?><th>Branch</th><?php endif; ?>
        <th>TxnID</th>
    </tr></thead>
    <tbody>
    <?php $rn=$offset+1;
    if ($invoices && $invoices->num_rows > 0): while ($inv=$invoices->fetch_assoc()):
        $sc = match($inv['status']??'') { 'paid'=>'fb-paid','unpaid'=>'fb-unpaid',default=>'fb-credit' };
    ?>
    <tr>
        <td style="color:var(--text-muted);font-size:11px;font-weight:700;"><?=$rn++?></td>
        <td style="font-family:monospace;font-size:11.5px;color:var(--ds-ink-3);">#<?=$inv['id']?></td>
        <td style="font-size:12px;white-space:nowrap;"><?=date('d M Y',strtotime($inv['created_at']))?><br><span style="font-size:10px;color:var(--text-muted);"><?=date('H:i',strtotime($inv['created_at']))?></span></td>
        <td>
            <a href="user_view.php?user=<?=urlencode($inv['username'])?>" style="color:var(--ds-brand);font-weight:600;text-decoration:none;"><?=htmlspecialchars($inv['username'])?></a>
            <?php if ($inv['full_name']): ?><div style="font-size:11px;color:var(--text-muted);"><?=htmlspecialchars($inv['full_name'])?></div><?php endif; ?>
        </td>
        <td style="font-size:12px;max-width:120px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;"><?=htmlspecialchars($inv['plan_name']??'—')?></td>
        <td><span style="background:color-mix(in srgb, var(--ds-brand) 10%, transparent);color:var(--ds-brand);padding:2px 8px;border-radius:10px;font-size:11px;font-weight:700;"><?=$inv['months']?>mo</span></td>
        <td style="font-size:12px;color:var(--text-muted);">Rs <?=number_format($inv['amount'])?></td>
        <td style="font-weight:800;color:var(--ds-success);font-size:13px;">Rs <?=number_format($inv['final_amount'])?></td>
        <td style="font-size:12px;"><?=ucfirst($inv['payment_method']??'—')?></td>
        <td><span class="fn-badge <?=$sc?>"><?=ucfirst($inv['status'])?></span></td>
        <td style="font-size:12px;color:var(--text-muted);"><?=htmlspecialchars($inv['admin']??'—')?></td>
        <?php if (isSuperAdmin()): ?><td style="font-size:12px;"><?=htmlspecialchars($inv['branch_name']??'—')?></td><?php endif; ?>
        <td style="font-size:11px;color:var(--text-muted);font-family:monospace;"><?=htmlspecialchars($inv['txn_id']??'—')?></td>
    </tr>
    <?php endwhile; else: ?>
    <tr><td colspan="13" style="padding:40px;text-align:center;color:var(--text-muted);"><i class="fa fa-inbox" style="font-size:28px;display:block;margin-bottom:8px;color:var(--ds-line-strong);"></i> No invoices found.</td></tr>
    <?php endif; ?>
    </tbody>
</table>
</div>

<!-- Pagination -->
<div style="display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:10px;padding:10px 0;">
    <div style="font-size:12px;color:var(--text-muted);">Showing <?=$offset+1?>–<?=min($offset+$per_page,$total)?> of <?=number_format($total)?></div>
    <div class="fn-pg">
        <?php
        $g=$_GET; unset($g['page']); $bp='?'.http_build_query($g).'&page=';
        echo $page>1?'<a href="'.$bp.($page-1).'" class="fn-pb"><i class="fa fa-chevron-left" style="font-size:10px;"></i></a>':'<span class="fn-pb disabled"><i class="fa fa-chevron-left" style="font-size:10px;"></i></span>';
        $s=max(1,$page-2);$e=min($pages,$page+2);
        if($s>1){echo '<a href="'.$bp.'1" class="fn-pb">1</a>';if($s>2)echo '<span class="fn-pb disabled">…</span>';}
        for($i=$s;$i<=$e;$i++)echo '<a href="'.$bp.$i.'" class="fn-pb'.($i===$page?' active':'').'">'.$i.'</a>';
        if($e<$pages){if($e<$pages-1)echo '<span class="fn-pb disabled">…</span>';echo '<a href="'.$bp.$pages.'" class="fn-pb">'.$pages.'</a>';}
        echo $page<$pages?'<a href="'.$bp.($page+1).'" class="fn-pb"><i class="fa fa-chevron-right" style="font-size:10px;"></i></a>':'<span class="fn-pb disabled"><i class="fa fa-chevron-right" style="font-size:10px;"></i></span>';
        ?>
    </div>
</div>
</div>
<?php include 'includes/footer.php'; ?>
