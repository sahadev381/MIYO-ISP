<?php
require 'config.php';
requireAuth();
$adm_s  = $conn->real_escape_string($_SESSION['admin']);
$f_from = $_GET['from'] ?? date('Y-m-01');
$f_to   = $_GET['to']   ?? date('Y-m-d');
$f_all  = isSuperAdmin() && !empty($_GET['all']);
$where  = "DATE(i.created_at) BETWEEN '".$conn->real_escape_string($f_from)."' AND '".$conn->real_escape_string($f_to)."'";
if (!$f_all) $where .= " AND i.admin='$adm_s'";
$stats  = $conn->query("SELECT COUNT(*) cnt, COALESCE(SUM(final_amount),0) total, COALESCE(SUM(CASE WHEN status='paid' THEN final_amount ELSE 0 END),0) paid FROM invoices i WHERE $where")->fetch_assoc();
$my_bal = (float)$conn->query("SELECT balance FROM admins WHERE username='$adm_s' LIMIT 1")->fetch_assoc()['balance'];
$rows   = $conn->query("SELECT i.*,c.full_name,b.name branch_name FROM invoices i LEFT JOIN customers c ON i.username=c.username LEFT JOIN branches b ON c.branch_id=b.id WHERE $where ORDER BY i.id DESC")->fetch_all(MYSQLI_ASSOC);
include 'header.php';
?>
<div class="cd-wrap">
<div style="display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:10px;margin-bottom:16px;">
  <h2 style="font-size:18px;font-weight:700;display:flex;align-items:center;gap:8px;"><i class="fa fa-chart-line" style="color:var(--blue);"></i> Collection Report</h2>
  <a href="index.php" class="cd-badge cdb-gr" style="text-decoration:none;padding:7px 14px;"><i class="fa fa-arrow-left"></i> Back</a>
</div>
<div style="display:flex;gap:10px;flex-wrap:wrap;align-items:flex-end;background:var(--card);border:1px solid var(--border);border-radius:12px;padding:14px 16px;margin-bottom:16px;">
  <form method="get" style="display:flex;gap:10px;flex-wrap:wrap;align-items:flex-end;width:100%;">
    <div><label class="cd-lbl">From</label><input type="date" name="from" value="<?=$f_from?>" class="cd-inp" style="width:auto;" onchange="this.form.submit()"></div>
    <div><label class="cd-lbl">To</label><input type="date" name="to" value="<?=$f_to?>" class="cd-inp" style="width:auto;" onchange="this.form.submit()"></div>
    <?php if(isSuperAdmin()):?><label style="display:flex;align-items:center;gap:6px;font-size:12.5px;font-weight:600;cursor:pointer;padding-bottom:4px;"><input type="checkbox" name="all" value="1" <?=$f_all?'checked':''?> onchange="this.form.submit()"> All Admins</label><?php endif;?>
    <button type="submit" style="padding:8px 14px;border-radius:8px;border:none;background:var(--blue);color:#fff;font-size:12.5px;font-weight:600;cursor:pointer;">Filter</button>
  </form>
</div>
<div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(150px,1fr));gap:12px;margin-bottom:16px;">
  <div class="cd-card" style="padding:14px 16px;display:flex;align-items:center;gap:10px;"><div style="width:36px;height:36px;border-radius:9px;background:#dcfce7;color:#16a34a;display:flex;align-items:center;justify-content:center;font-size:14px;"><i class="fa fa-coins"></i></div><div><div style="font-size:17px;font-weight:800;color:#16a34a;">Rs <?=number_format($stats['paid'])?></div><div style="font-size:10.5px;text-transform:uppercase;letter-spacing:.4px;color:var(--muted);">Collected</div></div></div>
  <div class="cd-card" style="padding:14px 16px;display:flex;align-items:center;gap:10px;"><div style="width:36px;height:36px;border-radius:9px;background:#dbeafe;color:#1d4ed8;display:flex;align-items:center;justify-content:center;font-size:14px;"><i class="fa fa-receipt"></i></div><div><div style="font-size:17px;font-weight:800;"><?=$stats['cnt']?></div><div style="font-size:10.5px;text-transform:uppercase;letter-spacing:.4px;color:var(--muted);">Invoices</div></div></div>
  <div class="cd-card" style="padding:14px 16px;display:flex;align-items:center;gap:10px;"><div style="width:36px;height:36px;border-radius:9px;background:#ede9fe;color:#7c3aed;display:flex;align-items:center;justify-content:center;font-size:14px;"><i class="fa fa-wallet"></i></div><div><div style="font-size:17px;font-weight:800;">Rs <?=number_format($my_bal)?></div><div style="font-size:10.5px;text-transform:uppercase;letter-spacing:.4px;color:var(--muted);">My Balance</div></div></div>
</div>
<div class="cd-card">
  <div class="cd-head"><i class="fa fa-list"></i> Invoices (<?=count($rows)?>)</div>
  <div style="overflow-x:auto;">
  <table class="cd-t">
    <thead><tr><th>#</th><th>Date</th><th>Customer</th><th>Plan</th><th>Period</th><th>Amount</th><?php if($f_all):?><th>Admin</th><?php endif;?><?php if($f_all):?><th>Branch</th><?php endif;?><th>Method</th><th>Status</th><th></th></tr></thead>
    <tbody>
    <?php if(empty($rows)):?><tr><td colspan="10" style="text-align:center;padding:30px;color:var(--muted);">No invoices.</td></tr><?php endif;?>
    <?php foreach($rows as $r):$sc=$r['status']==='paid'?'#16a34a':($r['status']==='unpaid'?'#dc2626':'#92400e');?>
    <tr>
      <td style="color:var(--muted);font-size:11px;"><?=$r['id']?></td>
      <td style="font-size:12px;white-space:nowrap;"><?=date('d M Y',strtotime($r['created_at']))?><br><span style="font-size:10px;color:var(--muted);"><?=date('H:i',strtotime($r['created_at']))?></span></td>
      <td><strong style="color:var(--blue);"><?=htmlspecialchars($r['username'])?></strong><?php if($r['full_name']):?><div style="font-size:11px;color:var(--muted);"><?=htmlspecialchars($r['full_name'])?></div><?php endif;?></td>
      <td style="font-size:12px;"><?=htmlspecialchars($r['plan_name']??'—')?></td>
      <td><span class="cd-badge cdb-b"><?=$r['months']?>mo</span></td>
      <td style="font-weight:700;color:var(--green);">Rs <?=number_format($r['final_amount'])?></td>
      <?php if($f_all):?><td style="font-size:12px;color:var(--muted);"><?=htmlspecialchars($r['admin']??'—')?></td><?php endif;?>
      <?php if($f_all):?><td style="font-size:12px;color:var(--muted);"><?=htmlspecialchars($r['branch_name']??'—')?></td><?php endif;?>
      <td style="font-size:12px;"><?=ucfirst($r['payment_method']??'—')?></td>
      <td><span style="font-size:11px;font-weight:700;color:<?=$sc?>;"><?=ucfirst($r['status']??'—')?></span></td>
      <td><a href="invoice.php?id=<?=$r['id']?>" target="_blank" class="cd-badge cdb-gr" style="text-decoration:none;"><i class="fa fa-print" style="font-size:9px;"></i></a></td>
    </tr>
    <?php endforeach;?>
    </tbody>
  </table>
  </div>
</div>
</div>
</body></html>
