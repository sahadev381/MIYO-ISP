<?php
include 'config.php';
include 'includes/auth.php';
require_once __DIR__ . '/includes/csrf.php';
csrf_verify();
requireView('financial');
$page_title = "Balances";
$active     = "financial";

/* ── Filters ── */
$tab    = in_array($_GET['tab']??'user',['user','admin']) ? ($_GET['tab']??'user') : 'user';
$f_q    = trim($_GET['q']??'');
$f_from = $_GET['from'] ?? date('Y-m-01');
$f_to   = $_GET['to']   ?? date('Y-m-d');

/* ── Admin balance top-up / deduct ── */
$flash = $_SESSION['bal_msg'] ?? ''; $flash_type = $_SESSION['bal_type'] ?? 'success';
unset($_SESSION['bal_msg'],$_SESSION['bal_type']);

if (isset($_POST['adjust_admin']) && isSuperAdmin()) {
    $aid  = (int)$_POST['admin_id'];
    $amt  = (float)$_POST['amount'];
    $type = $_POST['type'] === 'add' ? 'add' : 'deduct';
    $note = $conn->real_escape_string(trim($_POST['note']??''));
    if ($type === 'add') {
        $conn->query("UPDATE admins SET balance=balance+$amt WHERE id=$aid");
    } else {
        $conn->query("UPDATE admins SET balance=GREATEST(0,balance-$amt) WHERE id=$aid");
    }
    $_SESSION['bal_msg']  = "Balance ".($type==='add'?'added':'deducted').": Rs ".number_format($amt);
    $_SESSION['bal_type'] = 'success';
    header('Location: finance_balances.php?tab=admin'); exit;
}

/* ── User wallet top-up ── */
if (isset($_POST['adjust_user']) && isSuperAdmin()) {
    $uname = $conn->real_escape_string(trim($_POST['username']??''));
    $amt   = (float)$_POST['amount'];
    $type  = $_POST['type'] === 'add' ? 'add' : 'deduct';
    if ($type === 'add') {
        $conn->query("UPDATE customers SET wallet=wallet+$amt WHERE username='$uname'");
    } else {
        $conn->query("UPDATE customers SET wallet=GREATEST(0,wallet-$amt) WHERE username='$uname'");
    }
    $_SESSION['bal_msg']  = "User wallet ".($type==='add'?'topped up':'deducted').": Rs ".number_format($amt);
    $_SESSION['bal_type'] = 'success';
    header('Location: finance_balances.php?tab=user'); exit;
}

/* ── Queries ── */
$qw = $f_q ? "AND (c.username LIKE '%".$conn->real_escape_string($f_q)."%' OR c.full_name LIKE '%".$conn->real_escape_string($f_q)."%')" : '';
$aqw = $f_q ? "AND a.username LIKE '%".$conn->real_escape_string($f_q)."%'" : '';

/* User wallets */
$users_res = $conn->query("
    SELECT c.id,c.username,c.full_name,c.phone,c.wallet,c.status,
           COALESCE(SUM(CASE WHEN i.status='unpaid' THEN i.final_amount ELSE 0 END),0) unpaid_total,
           (SELECT created_at FROM invoices WHERE username=c.username ORDER BY id DESC LIMIT 1) last_invoice
    FROM customers c
    LEFT JOIN invoices i ON c.username=i.username
    WHERE 1=1 $qw
    GROUP BY c.id
    ORDER BY c.wallet DESC, c.username ASC
    LIMIT 300
");
$users = $users_res ? $users_res->fetch_all(MYSQLI_ASSOC) : [];
$total_wallet = array_sum(array_column($users,'wallet'));
$total_unpaid_bal = array_sum(array_column($users,'unpaid_total'));

/* Admin balances */
$admins_res = $conn->query("
    SELECT a.id,a.username,a.role,a.balance,b.name branch_name,
           (SELECT COUNT(*) FROM invoices WHERE admin=a.username AND DATE(created_at)=CURDATE()) today_cnt,
           (SELECT COALESCE(SUM(final_amount),0) FROM invoices WHERE admin=a.username AND status='paid' AND DATE(created_at)=CURDATE()) today_amt,
           (SELECT COALESCE(SUM(final_amount),0) FROM invoices WHERE admin=a.username AND status='paid' AND created_at >= DATE_FORMAT(NOW(),'%Y-%m-01')) month_amt
    FROM admins a
    LEFT JOIN branches b ON a.branch_id=b.id
    WHERE 1=1 $aqw
    ORDER BY a.balance DESC
");
$admins = $admins_res ? $admins_res->fetch_all(MYSQLI_ASSOC) : [];
$total_admin_bal = array_sum(array_column($admins,'balance'));

/* Wallet transactions history */
$wt_where = "DATE(wt.created_at) BETWEEN '".$conn->real_escape_string($f_from)."' AND '".$conn->real_escape_string($f_to)."'";
if ($f_q) $wt_where .= " AND wt.username LIKE '%".$conn->real_escape_string($f_q)."%'";
$wt_res = $conn->query("SELECT wt.*, c.full_name FROM wallet_transactions wt LEFT JOIN customers c ON wt.username=c.username WHERE $wt_where ORDER BY wt.created_at DESC LIMIT 200");
$wallet_txns = $wt_res ? $wt_res->fetch_all(MYSQLI_ASSOC) : [];

include 'includes/header.php';
include 'includes/sidebar.php';
include 'includes/topbar.php';
?>
<style>
.fn-nav{display:flex;gap:8px;flex-wrap:wrap;margin-bottom:18px;}
.fn-nav-link{display:inline-flex;align-items:center;gap:6px;padding:8px 16px;border-radius:9px;font-size:12.5px;font-weight:600;text-decoration:none;border:1.5px solid var(--ds-line);background:var(--ds-surface);color:var(--ds-ink-2);transition:all .15s;}
.fn-nav-link:hover{border-color:var(--ds-brand);color:var(--ds-brand);text-decoration:none;}
.fn-nav-link.active{background:var(--ds-brand);color:var(--ds-ink-inverse);border-color:var(--ds-brand);}
.bal-tabs{display:flex;gap:0;background:var(--ds-surface);border:1px solid var(--ds-line);border-radius:10px;overflow:hidden;margin-bottom:18px;width:fit-content;}
.bal-tab{padding:9px 20px;font-size:13px;font-weight:600;cursor:pointer;text-decoration:none;color:var(--ds-ink-2);transition:all .15s;}
.bal-tab:hover{background:color-mix(in srgb, var(--ds-brand) 7%, transparent);text-decoration:none;}
.bal-tab.active{background:var(--ds-brand);color:var(--ds-ink-inverse);}
.bal-stat-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(160px,1fr));gap:12px;margin-bottom:18px;}
.bal-stat{background:var(--ds-surface);border:1px solid var(--ds-line);border-radius:12px;padding:14px;display:flex;align-items:center;gap:10px;box-shadow:var(--ds-shadow-sm);}
.bal-stat-icon{width:40px;height:40px;border-radius:10px;display:flex;align-items:center;justify-content:center;font-size:16px;flex-shrink:0;}
.bal-stat-val{font-size:17px;font-weight:800;color:var(--ds-ink);}
.bal-stat-lbl{font-size:11px;font-weight:600;color:var(--ds-ink-3);text-transform:uppercase;letter-spacing:.4px;margin-top:2px;}
.bal-card{background:var(--ds-surface);border:1px solid var(--ds-line);border-radius:13px;overflow:hidden;box-shadow:var(--ds-shadow-sm);margin-bottom:16px;}
.bal-head{padding:13px 18px;border-bottom:1px solid var(--ds-line);font-size:14px;font-weight:700;color:var(--ds-ink);border-left:4px solid transparent;display:flex;align-items:center;justify-content:space-between;}
.bal-t{width:100%;border-collapse:collapse;font-size:12.5px;}
.bal-t th{padding:9px 14px;background-color:transparent;background-image:var(--ds-grad-table-head);color:var(--ds-brand-active);text-align:left;font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:.4px;white-space:nowrap;}
.bal-t td{padding:9px 14px;border-bottom:1px solid var(--ds-line);vertical-align:middle;}
.bal-t tr:last-child td{border-bottom:none;}
.bal-t tbody tr:hover td{background:color-mix(in srgb, var(--ds-brand) 4%, transparent);}
.bal-badge{display:inline-flex;align-items:center;gap:3px;padding:2px 9px;border-radius:20px;font-size:10.5px;font-weight:700;}
.bab-green{background:var(--ds-success-soft);color:var(--ds-success);}.bab-red{background:var(--ds-danger-soft);color:var(--ds-danger);}
.bab-blue{background:var(--ds-brand-soft);color:var(--ds-brand-active);}.bab-amber{background:var(--ds-warning-soft);color:var(--ds-warning);}
.bab-purple{background:var(--ds-violet-soft);color:var(--ds-violet);}
.bal-btn{display:inline-flex;align-items:center;gap:5px;padding:5px 11px;border-radius:8px;font-size:11.5px;font-weight:600;border:none;cursor:pointer;font-family:inherit;text-decoration:none;transition:all .15s;}
.bal-btn:hover{filter:brightness(.92);text-decoration:none;}
.bbt-blue{background:var(--ds-brand);color:var(--ds-ink-inverse);}.bbt-green{background:var(--ds-success);color:var(--ds-ink-inverse);}.bbt-gray{background:var(--ds-surface);color:var(--ds-ink-2);border:1.5px solid var(--ds-line);}
/* Modal */
.bal-modal{display:none;position:fixed;top:0;left:0;width:100%;height:100%;background:rgba(0,0,0,.55);z-index:9999;align-items:center;justify-content:center;}
.bal-modal.open{display:flex;}
.bal-modal-box{background:var(--ds-surface);border-radius:14px;width:min(380px,94vw);box-shadow:0 20px 60px rgba(0,0,0,.25);animation:mIn .2s ease;}
@keyframes mIn{from{opacity:0;transform:scale(.95) translateY(-10px)}to{opacity:1;transform:scale(1) translateY(0)}}
.bal-modal-head{padding:14px 20px;background:linear-gradient(135deg,var(--ds-brand),var(--ds-violet));border-radius:14px 14px 0 0;display:flex;align-items:center;justify-content:space-between;}
.bal-modal-close{background:rgba(255,255,255,.15);border:none;width:28px;height:28px;border-radius:7px;cursor:pointer;color:var(--ds-ink-inverse);font-size:15px;display:flex;align-items:center;justify-content:center;}
.bal-inp{padding:8px 12px;border-radius:8px;border:1.5px solid var(--ds-line);background:var(--ds-surface-2);color:var(--ds-ink);font-size:13px;font-family:inherit;outline:none;transition:border-color .15s;width:100%;box-sizing:border-box;}
.bal-inp:focus{border-color:var(--ds-accent);box-shadow:0 0 0 3px color-mix(in srgb, var(--ds-accent) 12%, transparent);}
.bal-alert{padding:10px 15px;border-radius:9px;margin-bottom:14px;font-size:13px;display:flex;align-items:center;gap:9px;border:1px solid;}
.bla-success{background:color-mix(in srgb, var(--ds-success) 9%, transparent);color:var(--ds-success);border-color:color-mix(in srgb, var(--ds-success) 25%, transparent);}
.bla-danger{background:color-mix(in srgb, var(--ds-danger) 9%, transparent);color:var(--ds-danger);border-color:color-mix(in srgb, var(--ds-danger) 25%, transparent);}
</style>

<div class="main" role="main">
<div style="display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:12px;margin-bottom:18px;">
    <div>
        <h2 style="margin:0;font-size:19px;color:var(--text-primary);display:flex;align-items:center;gap:10px;">
            <i class="fa fa-wallet" style="color:var(--ds-violet);"></i> Balances
        </h2>
        <p style="margin:4px 0 0;font-size:12.5px;color:var(--text-muted);">Customer wallets &amp; admin collection balances</p>
    </div>
</div>

<div class="fn-nav">
    <a href="/isp-system/finance_dashboard.php" class="fn-nav-link"><i class="fa fa-gauge-high"></i> Dashboard</a>
    <a href="/isp-system/finance_invoices.php" class="fn-nav-link"><i class="fa fa-file-invoice"></i> Invoices</a>
    <a href="/isp-system/finance_collection.php" class="fn-nav-link"><i class="fa fa-calendar-check"></i> Collection</a>
    <a href="/isp-system/finance_balances.php" class="fn-nav-link active"><i class="fa fa-wallet"></i> Balances</a>
</div>


<?php if ($flash): ?>
<div class="bal-alert bla-<?= $flash_type ?>">
    <i class="fa fa-<?=$flash_type==='success'?'check-circle':'circle-exclamation'?>"></i><?=$flash?>
</div>
<?php endif; ?>

<!-- Tab switcher -->
<div class="bal-tabs">
    <a href="?tab=user"  class="bal-tab <?=$tab==='user' ?'active':''?>"><i class="fa fa-users"></i> Customer Wallets</a>
    <a href="?tab=admin" class="bal-tab <?=$tab==='admin'?'active':''?>"><i class="fa fa-user-shield"></i> Admin Balances</a>
</div>

<!-- Search / filter bar -->
<form method="get" style="display:flex;gap:10px;flex-wrap:wrap;align-items:center;margin-bottom:16px;">
    <input type="hidden" name="tab" value="<?=$tab?>">
    <input type="text" name="q" value="<?=htmlspecialchars($f_q)?>" placeholder="Search username…"
        style="padding:8px 12px;border-radius:9px;border:1.5px solid var(--border-color);background:var(--bg-input);color:var(--text-primary);font-size:13px;font-family:inherit;outline:none;flex:1;min-width:180px;">
    <?php if ($tab==='user'): ?>
    <input type="date" name="from" value="<?=$f_from?>" style="padding:8px 12px;border-radius:9px;border:1.5px solid var(--border-color);background:var(--bg-input);color:var(--text-primary);font-size:13px;outline:none;">
    <input type="date" name="to"   value="<?=$f_to?>"   style="padding:8px 12px;border-radius:9px;border:1.5px solid var(--border-color);background:var(--bg-input);color:var(--text-primary);font-size:13px;outline:none;">
    <?php endif; ?>
    <button type="submit" class="bal-btn bbt-blue"><i class="fa fa-search"></i> Search</button>
    <?php if ($f_q): ?><a href="?tab=<?=$tab?>" class="bal-btn bbt-gray"><i class="fa fa-xmark"></i></a><?php endif; ?>
<?php echo csrf_field(); ?>
</form>

<?php if ($tab === 'user'): ?>

<!-- Customer wallet stats -->
<div class="bal-stat-grid">
    <div class="bal-stat"><div class="bal-stat-icon" style="background:var(--ds-violet-soft);color:var(--ds-violet);"><i class="fa fa-wallet"></i></div><div><div class="bal-stat-val">Rs <?=number_format($total_wallet)?></div><div class="bal-stat-lbl">Total Wallet Balance</div></div></div>
    <div class="bal-stat"><div class="bal-stat-icon" style="background:var(--ds-danger-soft);color:var(--ds-danger);"><i class="fa fa-clock"></i></div><div><div class="bal-stat-val">Rs <?=number_format($total_unpaid_bal)?></div><div class="bal-stat-lbl">Total Unpaid Invoices</div></div></div>
    <div class="bal-stat"><div class="bal-stat-icon" style="background:var(--ds-brand-soft);color:var(--ds-brand-active);"><i class="fa fa-users"></i></div><div><div class="bal-stat-val"><?=count($users)?></div><div class="bal-stat-lbl">Total Customers</div></div></div>
    <div class="bal-stat"><div class="bal-stat-icon" style="background:var(--ds-success-soft);color:var(--ds-success);"><i class="fa fa-circle-check"></i></div><div><div class="bal-stat-val"><?=count(array_filter($users,fn($u)=>$u['wallet']>0))?></div><div class="bal-stat-lbl">With Wallet Balance</div></div></div>
</div>

<!-- User balances table -->
<div class="bal-card">
    <div class="bal-head" style="border-left-color:var(--ds-violet);">
        <span><i class="fa fa-wallet" style="color:var(--ds-violet);margin-right:8px;"></i> Customer Wallets</span>
        <?php if (isSuperAdmin()): ?>
        <button class="bal-btn bbt-green" onclick="openUserModal()"><i class="fa fa-plus"></i> Adjust Wallet</button>
        <?php endif; ?>
    </div>
    <div style="overflow-x:auto;">
    <table class="bal-t">
        <thead><tr>
            <th>Customer</th><th>Phone</th><th>Status</th>
            <th>Wallet Balance</th><th>Unpaid Invoices</th><th>Last Invoice</th><th></th>
        </tr></thead>
        <tbody>
        <?php foreach ($users as $u):
            $wc = $u['wallet'] > 0 ? '#16a34a' : ($u['wallet'] < 0 ? '#dc2626' : 'var(--text-muted)');
        ?>
        <tr>
            <td><a href="user_view.php?user=<?=urlencode($u['username'])?>" style="color:var(--ds-brand);font-weight:600;text-decoration:none;"><?=htmlspecialchars($u['username'])?></a><?php if($u['full_name']): ?><div style="font-size:11px;color:var(--text-muted);"><?=htmlspecialchars($u['full_name'])?></div><?php endif; ?></td>
            <td style="font-size:12px;"><?=htmlspecialchars($u['phone']??'—')?></td>
            <td><span class="bal-badge <?=$u['status']==='active'?'bab-green':'bab-red'?>"><?=ucfirst($u['status'])?></span></td>
            <td><span style="font-size:15px;font-weight:800;color:<?=$wc?>;">Rs <?=number_format($u['wallet'],2)?></span></td>
            <td><?php if($u['unpaid_total']>0): ?><span style="font-weight:700;color:var(--ds-danger);">Rs <?=number_format($u['unpaid_total'])?></span><?php else: ?><span style="color:var(--ds-success);font-size:12px;"><i class="fa fa-check"></i> Clear</span><?php endif; ?></td>
            <td style="font-size:12px;color:var(--text-muted);"><?=$u['last_invoice']?date('d M Y',strtotime($u['last_invoice'])):'—'?></td>
            <td>
                <div style="display:flex;gap:5px;">
                    <?php if (isSuperAdmin()): ?>
                    <button class="bal-btn bbt-green" onclick="openUserModal('<?=htmlspecialchars(addslashes($u['username']))?>',<?=$u['wallet']?>)" title="Adjust wallet"><i class="fa fa-pen"></i></button>
                    <?php endif; ?>
                    <a href="user_view.php?user=<?=urlencode($u['username'])?>" class="bal-btn bbt-gray"><i class="fa fa-eye"></i></a>
                </div>
            </td>
        </tr>
        <?php endforeach; if(empty($users)): ?>
        <tr><td colspan="7" style="padding:30px;text-align:center;color:var(--text-muted);">No customers found.</td></tr>
        <?php endif; ?>
        </tbody>
    </table>
    </div>
</div>

<!-- Wallet transactions -->
<?php if (!empty($wallet_txns)): ?>
<div class="bal-card">
    <div class="bal-head" style="border-left-color:var(--ds-info);">
        <span><i class="fa fa-clock-rotate-left" style="color:var(--ds-info);margin-right:8px;"></i> Wallet Transactions</span>
        <span style="font-size:12px;color:var(--text-muted);"><?=$f_from?> → <?=$f_to?></span>
    </div>
    <div style="overflow-x:auto;">
    <table class="bal-t">
        <thead><tr><th>Date</th><th>Username</th><th>Amount</th><th>Gateway</th><th>Status</th><th>TxnID</th></tr></thead>
        <tbody>
        <?php foreach ($wallet_txns as $wt):
            $wsc = in_array($wt['status'],['success','PAID','Completed']) ? 'bab-green' : 'bab-red';
        ?>
        <tr>
            <td style="font-size:12px;white-space:nowrap;"><?=date('d M Y H:i',strtotime($wt['created_at']))?></td>
            <td><a href="user_view.php?user=<?=urlencode($wt['username'])?>" style="color:var(--ds-brand);font-weight:600;text-decoration:none;"><?=htmlspecialchars($wt['username'])?></a><?php if($wt['full_name']): ?><div style="font-size:11px;color:var(--text-muted);"><?=htmlspecialchars($wt['full_name'])?></div><?php endif; ?></td>
            <td style="font-weight:700;color:var(--ds-success);">Rs <?=number_format($wt['amount'],2)?></td>
            <td style="font-size:12px;"><?=htmlspecialchars($wt['gateway']??'—')?></td>
            <td><span class="bal-badge <?=$wsc?>"><?=htmlspecialchars($wt['status'])?></span></td>
            <td style="font-size:11px;font-family:monospace;color:var(--text-muted);"><?=htmlspecialchars($wt['txn_id']??'—')?></td>
        </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    </div>
</div>
<?php endif; ?>

<?php else: /* Admin tab */ ?>

<!-- Admin balance stats -->
<div class="bal-stat-grid">
    <div class="bal-stat"><div class="bal-stat-icon" style="background:var(--ds-success-soft);color:var(--ds-success);"><i class="fa fa-coins"></i></div><div><div class="bal-stat-val">Rs <?=number_format($total_admin_bal)?></div><div class="bal-stat-lbl">Total Admin Balances</div></div></div>
    <div class="bal-stat"><div class="bal-stat-icon" style="background:var(--ds-brand-soft);color:var(--ds-brand-active);"><i class="fa fa-user-shield"></i></div><div><div class="bal-stat-val"><?=count($admins)?></div><div class="bal-stat-lbl">Total Admins</div></div></div>
</div>

<!-- Admin balances table -->
<div class="bal-card">
    <div class="bal-head" style="border-left-color:var(--ds-warning);">
        <span><i class="fa fa-user-shield" style="color:var(--ds-warning);margin-right:8px;"></i> Admin Collection Balances</span>
        <?php if (isSuperAdmin()): ?>
        <button class="bal-btn bbt-blue" onclick="openAdminModal()"><i class="fa fa-plus"></i> Adjust Balance</button>
        <?php endif; ?>
    </div>
    <div style="overflow-x:auto;">
    <table class="bal-t">
        <thead><tr>
            <th>Admin</th><th>Role</th><th>Branch</th>
            <th>Balance</th><th>Today Collected</th><th>This Month</th><th></th>
        </tr></thead>
        <tbody>
        <?php foreach ($admins as $a):
            $rc = match($a['role']??'') { 'superadmin'=>'bab-purple','manager'=>'bab-blue',default=>'bab-amber' };
        ?>
        <tr>
            <td style="font-weight:700;color:var(--text-primary);"><?=htmlspecialchars($a['username'])?></td>
            <td><span class="bal-badge <?=$rc?>"><?=ucfirst($a['role']??'—')?></span></td>
            <td style="font-size:12px;color:var(--text-muted);"><?=htmlspecialchars($a['branch_name']??'—')?></td>
            <td><span style="font-size:16px;font-weight:800;color:<?=$a['balance']>0?'var(--ds-success)':'var(--text-muted)'?>;">Rs <?=number_format($a['balance'])?></span></td>
            <td>
                <span style="font-weight:700;color:var(--ds-brand);">Rs <?=number_format($a['today_amt'])?></span>
                <?php if($a['today_cnt']>0): ?><div style="font-size:11px;color:var(--text-muted);"><?=$a['today_cnt']?> invoices</div><?php endif; ?>
            </td>
            <td style="font-weight:700;color:var(--ds-success);">Rs <?=number_format($a['month_amt'])?></td>
            <td>
                <?php if (isSuperAdmin()): ?>
                <div style="display:flex;gap:5px;">
                    <button class="bal-btn bbt-green" onclick="openAdminModal(<?=$a['id']?>,'<?=htmlspecialchars(addslashes($a['username']))?>',<?=$a['balance']?>)"><i class="fa fa-pen"></i></button>
                </div>
                <?php endif; ?>
            </td>
        </tr>
        <?php endforeach; if(empty($admins)): ?>
        <tr><td colspan="7" style="padding:30px;text-align:center;color:var(--text-muted);">No admins found.</td></tr>
        <?php endif; ?>
        </tbody>
    </table>
    </div>
</div>

<?php endif; ?>
</div><!-- /main -->

<!-- ── User Wallet Modal ── -->
<div class="bal-modal" id="userModal" onclick="if(event.target===this)this.classList.remove('open')">
    <div class="bal-modal-box">
        <div class="bal-modal-head">
            <h3 style="margin:0;color:var(--ds-ink-inverse);font-size:14px;display:flex;align-items:center;gap:8px;"><i class="fa fa-wallet"></i> Adjust Customer Wallet</h3>
            <button class="bal-modal-close" onclick="document.getElementById('userModal').classList.remove('open')"><i class="fa fa-xmark"></i></button>
        </div>
        <form method="post" style="padding:18px;">
            <input type="hidden" name="adjust_user" value="1">
            <div style="margin-bottom:12px;">
                <label style="font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:.4px;color:var(--text-muted);display:block;margin-bottom:5px;">Username</label>
                <input type="text" name="username" id="um_user" class="bal-inp" placeholder="Customer username" required>
            </div>
            <div style="margin-bottom:12px;">
                <label style="font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:.4px;color:var(--text-muted);display:block;margin-bottom:5px;">Current Balance</label>
                <div id="um_bal" style="font-size:16px;font-weight:800;color:var(--ds-violet);padding:4px 0;">—</div>
            </div>
            <div style="display:grid;grid-template-columns:1fr 1fr;gap:10px;margin-bottom:12px;">
                <div>
                    <label style="font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:.4px;color:var(--text-muted);display:block;margin-bottom:5px;">Type</label>
                    <select name="type" class="bal-inp">
                        <option value="add">➕ Add / Top-Up</option>
                        <option value="deduct">➖ Deduct</option>
                    </select>
                </div>
                <div>
                    <label style="font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:.4px;color:var(--text-muted);display:block;margin-bottom:5px;">Amount (Rs)</label>
                    <input type="number" name="amount" class="bal-inp" min="0" step="0.01" placeholder="0.00" required>
                </div>
            </div>
            <div style="display:flex;gap:8px;">
                <button type="submit" class="bal-btn bbt-green" style="padding:9px 18px;font-size:13px;"><i class="fa fa-floppy-disk"></i> Save</button>
                <button type="button" onclick="document.getElementById('userModal').classList.remove('open')" class="bal-btn bbt-gray" style="padding:9px 14px;font-size:13px;"><i class="fa fa-xmark"></i></button>
            </div>
        <?php echo csrf_field(); ?>
</form>
    </div>
</div>

<!-- ── Admin Balance Modal ── -->
<div class="bal-modal" id="adminModal" onclick="if(event.target===this)this.classList.remove('open')">
    <div class="bal-modal-box">
        <div class="bal-modal-head">
            <h3 style="margin:0;color:var(--ds-ink-inverse);font-size:14px;display:flex;align-items:center;gap:8px;"><i class="fa fa-user-shield"></i> Adjust Admin Balance</h3>
            <button class="bal-modal-close" onclick="document.getElementById('adminModal').classList.remove('open')"><i class="fa fa-xmark"></i></button>
        </div>
        <form method="post" style="padding:18px;">
            <input type="hidden" name="adjust_admin" value="1">
            <input type="hidden" name="admin_id" id="am_id">
            <div style="margin-bottom:12px;">
                <label style="font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:.4px;color:var(--text-muted);display:block;margin-bottom:5px;">Admin</label>
                <div id="am_name" style="font-size:15px;font-weight:700;color:var(--text-primary);">—</div>
            </div>
            <div style="margin-bottom:12px;">
                <label style="font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:.4px;color:var(--text-muted);display:block;margin-bottom:5px;">Current Balance</label>
                <div id="am_bal" style="font-size:16px;font-weight:800;color:var(--ds-warning);">—</div>
            </div>
            <div style="display:grid;grid-template-columns:1fr 1fr;gap:10px;margin-bottom:12px;">
                <div>
                    <label style="font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:.4px;color:var(--text-muted);display:block;margin-bottom:5px;">Type</label>
                    <select name="type" class="bal-inp">
                        <option value="add">➕ Add</option>
                        <option value="deduct">➖ Deduct</option>
                    </select>
                </div>
                <div>
                    <label style="font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:.4px;color:var(--text-muted);display:block;margin-bottom:5px;">Amount (Rs)</label>
                    <input type="number" name="amount" class="bal-inp" min="0" step="1" placeholder="0" required>
                </div>
            </div>
            <div style="display:flex;gap:8px;">
                <button type="submit" class="bal-btn bbt-green" style="padding:9px 18px;font-size:13px;"><i class="fa fa-floppy-disk"></i> Save</button>
                <button type="button" onclick="document.getElementById('adminModal').classList.remove('open')" class="bal-btn bbt-gray" style="padding:9px 14px;font-size:13px;"><i class="fa fa-xmark"></i></button>
            </div>
        <?php echo csrf_field(); ?>
</form>
    </div>
</div>

<script>
function openUserModal(username, balance) {
    document.getElementById('um_user').value = username || '';
    document.getElementById('um_bal').textContent = balance !== undefined ? 'Rs ' + parseFloat(balance).toLocaleString() : '—';
    document.getElementById('userModal').classList.add('open');
}
function openAdminModal(id, name, balance) {
    document.getElementById('am_id').value = id || '';
    document.getElementById('am_name').textContent = name || '—';
    document.getElementById('am_bal').textContent = balance !== undefined ? 'Rs ' + parseFloat(balance).toLocaleString() : '—';
    document.getElementById('adminModal').classList.add('open');
}
document.addEventListener('keydown', function(e) {
    if (e.key === 'Escape') {
        document.querySelectorAll('.bal-modal.open').forEach(m => m.classList.remove('open'));
    }
});
</script>
<?php include 'includes/footer.php'; ?>
