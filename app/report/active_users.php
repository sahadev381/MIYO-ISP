<?php
include '../config.php';
include '../includes/auth.php';
requireView('reports');
$page_title = "Online Users Report";
$active     = "reports";

$bwhere = branchWhere('c');
$f_q    = trim($_GET['q']   ?? '');
$f_plan = (int)($_GET['plan'] ?? 0);

$wheres = ["r.acctstoptime IS NULL", "($bwhere)"];
if ($f_q)   { $s=$conn->real_escape_string($f_q); $wheres[]="(r.username LIKE '%$s%' OR c.full_name LIKE '%$s%')"; }
if ($f_plan) $wheres[]="c.plan_id=$f_plan";
$where = implode(' AND ', $wheres);

if (isset($_GET['export'])) {
    $rows = $conn->query("SELECT r.username,c.full_name,p.name plan,p.speed,r.framedipaddress ip,r.nasipaddress nas,r.acctstarttime login,r.acctoutputoctets dl,r.acctinputoctets ul FROM radacct r LEFT JOIN customers c ON r.username=c.username LEFT JOIN plans p ON c.plan_id=p.id LEFT JOIN branches b ON c.branch_id=b.id WHERE $where ORDER BY r.acctstarttime DESC");
    header('Content-Type: text/csv');
    header('Content-Disposition: attachment; filename="online_users_'.date('Ymd_His').'.csv"');
    $o = fopen('php://output','w');
    fputcsv($o, ['Username','Full Name','Plan','Speed','IP','NAS IP','Login Time','Download','Upload']);
    while ($r = $rows->fetch_assoc()) fputcsv($o, array_values($r));
    fclose($o); exit;
}

$per_page = max(10,min(100,(int)($_GET['per_page']??25)));
$page     = max(1,(int)($_GET['page']??1));
$total    = (int)$conn->query("SELECT COUNT(*) c FROM radacct r LEFT JOIN customers c ON r.username=c.username LEFT JOIN plans p ON c.plan_id=p.id LEFT JOIN branches b ON c.branch_id=b.id WHERE $where")->fetch_assoc()['c'];
$pages    = max(1,(int)ceil($total/$per_page)); $page=min($page,$pages); $offset=($page-1)*$per_page;

$result = $conn->query("SELECT r.*,c.full_name,c.expiry,p.name plan_name,p.speed,b.name branch_name,TIMESTAMPDIFF(SECOND,r.acctstarttime,NOW()) dur_sec FROM radacct r LEFT JOIN customers c ON r.username=c.username LEFT JOIN plans p ON c.plan_id=p.id LEFT JOIN branches b ON c.branch_id=b.id WHERE $where ORDER BY r.acctstarttime DESC LIMIT $per_page OFFSET $offset");
$plans_list = $conn->query("SELECT id,name FROM plans ORDER BY name");

function fmtDur($s) { $s=(int)$s; $h=floor($s/3600); $m=floor(($s%3600)/60); return $h?"${h}h ${m}m":"${m}m"; }
function fmtBt($b) { $b=(float)$b; if(!$b) return '0 B'; if($b>=1073741824) return round($b/1073741824,2).' GB'; if($b>=1048576) return round($b/1048576,2).' MB'; return round($b/1024,1).' KB'; }

include '../includes/header.php'; include '../includes/sidebar.php'; include '../includes/topbar.php';
?>
<?php include __DIR__.'/report_styles.php'; ?>
<div class="main" role="main"><div class="rp-wrap">
<div class="rp-header">
    <div>
        <h2 class="rp-title"><i class="fa fa-signal" style="color:var(--ds-success);"></i> Online Users Report</h2>
        <p class="rp-subtitle"><?=number_format($total)?> session<?=$total!=1?'s':''?> active right now</p>
    </div>
    <div class="rp-header-actions">
        <button onclick="location.reload()" class="rp-btn rp-btn-blue"><i class="fa fa-rotate-right"></i> Refresh</button>
        <a href="?<?=http_build_query(array_merge($_GET,['export'=>1]))?>" class="rp-btn rp-btn-green"><i class="fa fa-download"></i> Export CSV</a>
    </div>
</div>
<form method="get" class="rp-filters">
    <div class="rp-filter-field" style="flex:2;"><label>Search</label><input type="text" name="q" value="<?=htmlspecialchars($f_q)?>" placeholder="Username or name…" class="rp-input"></div>
    <div class="rp-filter-field"><label>Package</label>
        <select name="plan" class="rp-input" onchange="this.form.submit()">
            <option value="0">All Packages</option>
            <?php if ($plans_list) while ($p=$plans_list->fetch_assoc()): ?><option value="<?=$p['id']?>" <?=$f_plan==$p['id']?'selected':''?>><?=htmlspecialchars($p['name'])?></option><?php endwhile; ?>
        </select></div>
    <select name="per_page" class="rp-input" style="max-width:110px;" onchange="this.form.submit()">
        <?php foreach([10,25,50,100] as $o): ?><option value="<?=$o?>" <?=$per_page==$o?'selected':''?>><?=$o?>/page</option><?php endforeach; ?>
    </select>
    <button type="submit" class="rp-btn rp-btn-blue"><i class="fa fa-filter"></i> Filter</button>
    <?php if ($f_q||$f_plan): ?><a href="active_users.php" class="rp-btn rp-btn-gray"><i class="fa fa-xmark"></i> Clear</a><?php endif; ?>
<?php echo csrf_field(); ?>
</form>
<div class="rp-table-wrap"><table class="rp-table">
<thead><tr>
    <th>#</th><th><i class="fa fa-user"></i> Username</th><th><i class="fa fa-wifi"></i> Plan / Speed</th>
    <th><i class="fa fa-globe"></i> IP Address</th><th><i class="fa fa-server"></i> NAS</th>
    <?php if (isSuperAdmin()): ?><th><i class="fa fa-sitemap"></i> Branch</th><?php endif; ?>
    <th><i class="fa fa-clock"></i> Login Time</th><th><i class="fa fa-hourglass-half"></i> Duration</th>
    <th><i class="fa fa-arrow-down"></i> DL</th><th><i class="fa fa-arrow-up"></i> UL</th>
</tr></thead>
<tbody>
<?php $rn=$offset+1; if ($result && $result->num_rows>0): while ($r=$result->fetch_assoc()): ?>
<tr>
    <td class="rp-num"><?=$rn++?></td>
    <td>
        <a href="/isp-system/user_view.php?user=<?=urlencode($r['username'])?>" style="color:var(--ds-brand);font-weight:600;text-decoration:none;"><?=htmlspecialchars($r['username'])?></a>
        <?php if ($r['full_name']): ?><div style="font-size:11px;color:var(--ds-ink-3);"><?=htmlspecialchars($r['full_name'])?></div><?php endif; ?>
    </td>
    <td><span class="rp-badge rp-active"><?=htmlspecialchars($r['plan_name']??'—')?></span><div style="font-size:11px;color:var(--ds-success);font-weight:600;"><?=htmlspecialchars($r['speed']??'')?></div></td>
    <td><code style="font-size:11.5px;background:color-mix(in srgb, var(--ds-accent) 8%, transparent);color:var(--ds-brand);padding:1px 6px;border-radius:4px;"><?=htmlspecialchars($r['framedipaddress']??'—')?></code></td>
    <td style="font-size:11.5px;color:var(--ds-ink-3);"><?=htmlspecialchars($r['nasipaddress']??'—')?></td>
    <?php if (isSuperAdmin()): ?><td style="font-size:12px;"><?=htmlspecialchars($r['branch_name']??'—')?></td><?php endif; ?>
    <td style="font-size:12px;"><?=$r['acctstarttime']?date('d M H:i',strtotime($r['acctstarttime'])):'—'?></td>
    <td><span style="font-family:monospace;font-size:12px;color:var(--ds-warning);"><?=fmtDur($r['dur_sec']??0)?></span></td>
    <td style="color:var(--ds-brand);font-weight:600;"><?=fmtBt($r['acctoutputoctets']??0)?></td>
    <td style="color:var(--ds-success);font-weight:600;"><?=fmtBt($r['acctinputoctets']??0)?></td>
</tr>
<?php endwhile; else: ?>
<tr><td colspan="<?=isSuperAdmin()?10:9?>" class="rp-empty"><i class="fa fa-wifi" style="color:var(--ds-success);"></i> No active sessions right now.</td></tr>
<?php endif; ?>
</tbody></table></div>
<?php include __DIR__.'/pagination_helper.php'; ?>
</div></div>
<?php include '../includes/footer.php'; ?>
