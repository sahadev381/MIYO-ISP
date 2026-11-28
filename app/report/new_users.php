<?php
include '../config.php';
include '../includes/auth.php';
requireView('reports');
$page_title = "New Users";
$active     = "reports";

$f_q       = trim($_GET['q']      ?? '');
$f_branch  = (int)($_GET['branch'] ?? 0);
$f_plan    = (int)($_GET['plan']   ?? 0);
$f_from    = $_GET['from'] ?? date('Y-m-01');
$f_to      = $_GET['to']   ?? date('Y-m-d');

$bwhere = branchWhere('c');
$wheres = ["($bwhere)", "DATE(c.created_at) BETWEEN '".$conn->real_escape_string($f_from)."' AND '".$conn->real_escape_string($f_to)."'"];
if ($f_q)     { $s=$conn->real_escape_string($f_q); $wheres[]="(c.username LIKE '%$s%' OR c.full_name LIKE '%$s%' OR c.phone LIKE '%$s%')"; }
if ($f_branch && isSuperAdmin()) $wheres[] = "c.branch_id = $f_branch";
if ($f_plan)  $wheres[] = "c.plan_id = $f_plan";
$where = implode(' AND ', $wheres);

if (isset($_GET['export'])) {
    $rows = $conn->query("SELECT c.user_code,c.username,c.full_name,c.phone,c.address,c.status,p.name plan,p.speed,b.name branch,c.expiry,c.created_at FROM customers c LEFT JOIN plans p ON c.plan_id=p.id LEFT JOIN branches b ON c.branch_id=b.id WHERE $where ORDER BY c.created_at DESC");
    header('Content-Type: text/csv');
    header('Content-Disposition: attachment; filename="new_users_'.date('Ymd').'.csv"');
    $o = fopen('php://output','w');
    fputcsv($o, ['Code','Username','Full Name','Phone','Address','Status','Plan','Speed','Branch','Expiry','Created']);
    while ($r = $rows->fetch_assoc()) fputcsv($o, array_values($r));
    fclose($o); exit;
}

$per_page = max(10,min(100,(int)($_GET['per_page']??25)));
$page     = max(1,(int)($_GET['page']??1));
$total    = (int)$conn->query("SELECT COUNT(*) c FROM customers c LEFT JOIN plans p ON c.plan_id=p.id LEFT JOIN branches b ON c.branch_id=b.id WHERE $where")->fetch_assoc()['c'];
$pages    = max(1,(int)ceil($total/$per_page)); $page=min($page,$pages); $offset=($page-1)*$per_page;

$result = $conn->query("SELECT c.*,p.name plan_name,p.speed,b.name branch_name FROM customers c LEFT JOIN plans p ON c.plan_id=p.id LEFT JOIN branches b ON c.branch_id=b.id WHERE $where ORDER BY c.created_at DESC LIMIT $per_page OFFSET $offset");
$branches_list = $conn->query("SELECT id,name FROM branches ORDER BY name");
$plans_list    = $conn->query("SELECT id,name FROM plans ORDER BY name");

include '../includes/header.php'; include '../includes/sidebar.php'; include '../includes/topbar.php';
?>
<?php include __DIR__.'/report_styles.php'; ?>
<div class="main" role="main"><div class="rp-wrap">
<div class="rp-header">
    <div>
        <h2 class="rp-title"><i class="fa fa-user-plus" style="color:var(--ds-success);"></i> New Customers</h2>
        <p class="rp-subtitle"><?=number_format($total)?> customer<?=$total!=1?'s':''?> registered <?=date('d M', strtotime($f_from))?> – <?=date('d M Y', strtotime($f_to))?></p>
    </div>
    <div class="rp-header-actions">
        <a href="?<?=http_build_query(array_merge($_GET,['export'=>1]))?>" class="rp-btn rp-btn-green"><i class="fa fa-download"></i> Export CSV</a>
    </div>
</div>
<form method="get" class="rp-filters">
    <div class="rp-filter-field"><label>From</label><input type="date" name="from" value="<?=htmlspecialchars($f_from)?>" class="rp-input" onchange="this.form.submit()"></div>
    <div class="rp-filter-field"><label>To</label><input type="date" name="to" value="<?=htmlspecialchars($f_to)?>" class="rp-input" onchange="this.form.submit()"></div>
    <div class="rp-filter-field" style="flex:2;"><label>Search</label><input type="text" name="q" value="<?=htmlspecialchars($f_q)?>" placeholder="Username, name, phone…" class="rp-input"></div>
    <?php if (isSuperAdmin()): ?>
    <div class="rp-filter-field"><label>Branch</label>
        <select name="branch" class="rp-input" onchange="this.form.submit()">
            <option value="0">All Branches</option>
            <?php if ($branches_list) while ($b=$branches_list->fetch_assoc()): ?><option value="<?=$b['id']?>" <?=$f_branch==$b['id']?'selected':''?>><?=htmlspecialchars($b['name'])?></option><?php endwhile; ?>
        </select></div>
    <?php endif; ?>
    <div class="rp-filter-field"><label>Package</label>
        <select name="plan" class="rp-input" onchange="this.form.submit()">
            <option value="0">All</option>
            <?php if ($plans_list) while ($p=$plans_list->fetch_assoc()): ?><option value="<?=$p['id']?>" <?=$f_plan==$p['id']?'selected':''?>><?=htmlspecialchars($p['name'])?></option><?php endwhile; ?>
        </select></div>
    <select name="per_page" class="rp-input" style="max-width:110px;" onchange="this.form.submit()">
        <?php foreach([10,25,50,100] as $o): ?><option value="<?=$o?>" <?=$per_page==$o?'selected':''?>><?=$o?>/page</option><?php endforeach; ?>
    </select>
    <button type="submit" class="rp-btn rp-btn-blue"><i class="fa fa-filter"></i> Filter</button>
<?php echo csrf_field(); ?>
</form>
<div class="rp-table-wrap"><table class="rp-table">
<thead><tr>
    <th>#</th><th><i class="fa fa-barcode"></i> Code</th><th><i class="fa fa-user"></i> Username</th>
    <th><i class="fa fa-person"></i> Full Name</th><th><i class="fa fa-phone"></i> Phone</th>
    <th><i class="fa fa-wifi"></i> Package</th>
    <?php if (isSuperAdmin()): ?><th><i class="fa fa-sitemap"></i> Branch</th><?php endif; ?>
    <th><i class="fa fa-circle-dot"></i> Status</th><th><i class="fa fa-calendar"></i> Expiry</th><th><i class="fa fa-calendar-plus"></i> Joined</th><th><i class="fa fa-gear"></i></th>
</tr></thead>
<tbody>
<?php $rn=$offset+1; if ($result && $result->num_rows>0): while ($r=$result->fetch_assoc()):
    $st = $r['status']??'active';
    $stcls = $st==='active'?'rp-active':($st==='expired'?'rp-expired':'rp-offline');
?>
<tr>
    <td class="rp-num"><?=$rn++?></td>
    <td style="font-family:monospace;font-size:11.5px;color:var(--ds-ink-3);"><?=htmlspecialchars($r['user_code']??'—')?></td>
    <td><a href="/isp-system/user_view.php?user=<?=urlencode($r['username'])?>" style="color:var(--ds-brand);font-weight:600;text-decoration:none;"><?=htmlspecialchars($r['username'])?></a></td>
    <td><?=htmlspecialchars($r['full_name']??'—')?></td>
    <td style="font-size:12px;"><?=htmlspecialchars($r['phone']??'—')?></td>
    <td><span class="rp-badge rp-active"><?=htmlspecialchars($r['plan_name']??'—')?></span></td>
    <?php if (isSuperAdmin()): ?><td style="font-size:12px;"><?=htmlspecialchars($r['branch_name']??'—')?></td><?php endif; ?>
    <td><span class="rp-badge <?=$stcls?>"><?=ucfirst($st)?></span></td>
    <td style="font-size:12px;"><?=$r['expiry']??'—'?></td>
    <td style="font-size:12px;"><?=$r['created_at']?date('d M Y', strtotime($r['created_at'])):'—'?></td>
    <td><a href="/isp-system/user_view.php?user=<?=urlencode($r['username'])?>" class="rp-btn rp-btn-blue" style="padding:4px 10px;font-size:11px;"><i class="fa fa-eye"></i> View</a></td>
</tr>
<?php endwhile; else: ?>
<tr><td colspan="<?=isSuperAdmin()?11:10?>" class="rp-empty"><i class="fa fa-inbox"></i> No new customers found in this period.</td></tr>
<?php endif; ?>
</tbody></table></div>
<?php include __DIR__.'/pagination_helper.php'; ?>
</div></div>
<?php include '../includes/footer.php'; ?>
