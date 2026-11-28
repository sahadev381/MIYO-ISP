<?php
require_once 'config.php';
require_once 'includes/auth.php';
requireView('finance_invoices');

$page_title = "Invoices";
$active     = "invoices";

$username = $conn->real_escape_string(trim($_GET['user'] ?? ''));
if (!$username) die("No user specified.");

/* ── Delete invoice ──
   When included in user_view.php: delete is handled there before HTML output.
   When accessed directly: handle here.
── */
if (isset($_GET['del_inv'])) {
    if (!defined('INCLUDED_IN_USER_VIEW')) {
        $id      = (int)$_GET['del_inv'];
        $invoice = $conn->query("SELECT * FROM invoices WHERE id=$id AND username='$username'")->fetch_assoc();
        if ($invoice) {
            $uname   = $conn->real_escape_string($invoice['username']);
            $amount  = (float)$invoice['amount'];
            $months  = (int)$invoice['months'];
            $admin_u = $conn->real_escape_string(trim($invoice['admin'] ?? ''));
            if ($admin_u !== '')
                $conn->query("UPDATE admins SET balance=balance+$amount WHERE username='$admin_u'");
            $conn->query("DELETE FROM payments_log WHERE invoice_id=$id");
            $conn->query("DELETE FROM invoices WHERE id=$id");
            $rc = $conn->query("SELECT id FROM recharge WHERE username='$uname' ORDER BY id DESC LIMIT 1");
            if ($rc && $rc->num_rows > 0) { $rcid=(int)$rc->fetch_assoc()['id']; $conn->query("DELETE FROM recharge WHERE id=$rcid"); }
            $p = $conn->query("SELECT p.validity FROM customers c JOIN plans p ON c.plan_id=p.id WHERE c.username='$uname' LIMIT 1")->fetch_assoc();
            if ($p && $months > 0) $conn->query("UPDATE customers SET expiry=DATE_SUB(expiry,INTERVAL ".((int)$p['validity']*$months)." DAY) WHERE username='$uname'");
        }
        header("Location: user_view.php?user=".urlencode($username)."&tab=invoice"); exit;
    }
    /* Included in user_view.php: delete already done, just continue rendering */
}

/* ── Toggle status ── */
if (isset($_GET['toggle_status'])) {
    $id  = (int)$_GET['toggle_status'];
    $inv = $conn->query("SELECT status FROM invoices WHERE id=$id AND username='$username'")->fetch_assoc();
    if ($inv) {
        $new_s = ($inv['status'] === 'paid') ? 'credit' : 'paid';
        $conn->query("UPDATE invoices SET status='$new_s' WHERE id=$id");
    }
    header("Location: user_view.php?user=" . urlencode($username) . "&tab=invoice");
    exit;
}

/* ── Pagination ── */
$i_per_page = 15;
$i_page     = max(1, (int)($_GET['ipage'] ?? 1));
$i_total    = (int)$conn->query("SELECT COUNT(*) c FROM invoices WHERE username='$username'")->fetch_assoc()['c'];
$i_pages    = max(1, ceil($i_total / $i_per_page));
$i_page     = min($i_page, $i_pages);
$i_offset   = ($i_page - 1) * $i_per_page;

/* ── Grand totals ── */
$totals = $conn->query("
    SELECT
        COALESCE(SUM(final_amount),0)   AS grand_total,
        COALESCE(SUM(amount),0)         AS subtotal_sum,
        COALESCE(SUM(discount_value),0) AS discount_sum,
        COUNT(*) AS total_count,
        SUM(status='paid')   AS paid_count,
        SUM(status='credit') AS credit_count,
        SUM(status='unpaid') AS unpaid_count
    FROM invoices WHERE username='$username'
")->fetch_assoc();

/* ── Invoices ── */
$invoices = $conn->query("
    SELECT * FROM invoices
    WHERE username='$username'
    ORDER BY created_at DESC
    LIMIT $i_per_page OFFSET $i_offset
");
?>

<style>
/* ── Invoice summary ── */
.inv-summary {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(140px, 1fr));
    gap: 10px;
    margin-bottom: 16px;
}
.inv-stat {
    background: var(--bg-card);
    border: 1px solid var(--border-color);
    border-radius: 11px;
    padding: 12px 14px;
    display: flex; align-items: center; gap: 10px;
}
.inv-stat-icon {
    width: 38px; height: 38px; border-radius: 9px;
    display: flex; align-items: center; justify-content: center;
    font-size: 15px; flex-shrink: 0;
}
.inv-stat-label { font-size: 10px; font-weight: 700; text-transform: uppercase; letter-spacing: 0.5px; color: var(--text-muted); }
.inv-stat-value { font-size: 16px; font-weight: 700; color: var(--text-primary); line-height: 1.2; }

/* status badges */
.inv-badge {
    display: inline-flex; align-items: center; gap: 4px;
    padding: 2px 9px; border-radius: 20px;
    font-size: 10px; font-weight: 700; text-transform: uppercase;
}
.ib-paid   { background: #dcfce7; color: #16a34a; }
.ib-credit { background: #fef9c3; color: #92400e; }
.ib-unpaid { background: #fee2e2; color: #dc2626; }

/* inv table */
.inv-table { width: 100%; border-collapse: collapse; font-size: 12.5px; }
.inv-table th {
    padding: 10px 12px; text-align: left;
    background-color:transparent;background-image:var(--ds-grad-table-head); color:var(--ds-brand-active);
    font-size: 11px; font-weight: 700;
    text-transform: uppercase; letter-spacing: 0.4px;
    white-space: nowrap;
}
.inv-table td {
    padding: 10px 12px;
    border-bottom: 1px solid var(--border-table);
    color: var(--text-table);
    background: var(--bg-table-row);
    vertical-align: middle;
    white-space: nowrap;
}
.inv-table tr:last-child td { border-bottom: none; }
.inv-table tr:hover td { background: var(--bg-table-row-hover); }
</style>

<!-- Summary -->
<div class="inv-summary">
    <div class="inv-stat">
        <div class="inv-stat-icon" style="background:#dbeafe;color:#1d4ed8;"><i class="fa fa-file-invoice"></i></div>
        <div>
            <div class="inv-stat-label">Total</div>
            <div class="inv-stat-value"><?= $totals['total_count'] ?></div>
        </div>
    </div>
    <div class="inv-stat">
        <div class="inv-stat-icon" style="background:#dcfce7;color:#16a34a;"><i class="fa fa-circle-check"></i></div>
        <div>
            <div class="inv-stat-label">Paid</div>
            <div class="inv-stat-value" style="color:#16a34a;"><?= $totals['paid_count'] ?></div>
        </div>
    </div>
    <div class="inv-stat">
        <div class="inv-stat-icon" style="background:#fef9c3;color:#92400e;"><i class="fa fa-clock"></i></div>
        <div>
            <div class="inv-stat-label">Credit</div>
            <div class="inv-stat-value" style="color:#92400e;"><?= $totals['credit_count'] ?></div>
        </div>
    </div>
    <div class="inv-stat">
        <div class="inv-stat-icon" style="background:#fee2e2;color:#dc2626;"><i class="fa fa-circle-exclamation"></i></div>
        <div>
            <div class="inv-stat-label">Unpaid</div>
            <div class="inv-stat-value" style="color:#dc2626;"><?= $totals['unpaid_count'] ?></div>
        </div>
    </div>
    <div class="inv-stat">
        <div class="inv-stat-icon" style="background:#ede9fe;color:#6d28d9;"><i class="fa fa-money-bill-wave"></i></div>
        <div>
            <div class="inv-stat-label">Grand Total</div>
            <div class="inv-stat-value">Rs <?= number_format($totals['grand_total']) ?></div>
        </div>
    </div>
</div>

<?php if ($i_total === 0): ?>
<div style="text-align:center;padding:40px 20px;color:var(--text-muted);">
    <i class="fa fa-file-invoice" style="font-size:38px;display:block;margin-bottom:12px;color:#cbd5e1;"></i>
    <p style="font-size:14px;font-weight:600;margin:0 0 5px;">No invoices yet</p>
    <p style="font-size:12px;margin:0;">Renew the customer first to generate invoices.</p>
</div>
<?php else: ?>

<div style="overflow-x:auto;border-radius:12px;border:1px solid var(--border-color);box-shadow:var(--shadow-sm);">
<table class="inv-table">
    <thead>
    <tr>
        <th>#</th>
        <th><i class="fa fa-hashtag"></i> ID</th>
        <th><i class="fa fa-calendar"></i> Date</th>
        <th><i class="fa fa-calendar-days"></i> Months</th>
        <th><i class="fa fa-list-check"></i> Plan</th>
        <th><i class="fa fa-money-bill"></i> Amount</th>
        <th><i class="fa fa-scissors"></i> Discount</th>
        <th><i class="fa fa-circle-check"></i> Final</th>
        <th><i class="fa fa-credit-card"></i> Method</th>
        <th><i class="fa fa-hashtag"></i> TXN</th>
        <th><i class="fa fa-circle-dot"></i> Status</th>
        <th><i class="fa fa-calendar-xmark"></i> Expiry</th>
        <th><i class="fa fa-user-gear"></i> Admin</th>
        <th><i class="fa fa-gear"></i></th>
    </tr>
    </thead>
    <tbody>
    <?php
    $row_num = ($i_page - 1) * $i_per_page + 1;
    while ($inv = $invoices->fetch_assoc()):
        $status     = $inv['status'] ?? 'unpaid';
        $status_cls = match($status) { 'paid'=>'ib-paid', 'credit'=>'ib-credit', default=>'ib-unpaid' };
        $disc_text  = ($inv['discount_type'] && $inv['discount_type'] !== 'none' && $inv['discount_value'] > 0)
            ? '— Rs ' . number_format($inv['discount_value']) . ($inv['discount_type']==='percent' ? ' %' : '')
            : '—';
        $method_icon = match($inv['payment_method'] ?? '') {
            'bank'=>'fa-building-columns', 'khalti'=>'fa-circle',
            'esewa'=>'fa-circle', 'cheque'=>'fa-file-lines', default=>'fa-money-bill'
        };
        $toggle_label = ($status === 'paid') ? 'Mark Credit' : 'Mark Paid';
        $toggle_style = ($status === 'paid')
            ? 'background:#fef9c3;color:#92400e;border:1px solid #fde68a;'
            : 'background:#dcfce7;color:#16a34a;border:1px solid #bbf7d0;';
    ?>
    <tr>
        <td style="color:var(--text-muted);font-size:11px;font-weight:700;"><?= $row_num++ ?></td>
        <td style="font-family:monospace;font-size:11.5px;color:#64748b;">#<?= $inv['id'] ?></td>
        <td style="font-size:12px;"><?= date('d M Y', strtotime($inv['created_at'])) ?><br>
            <span style="font-size:10px;color:var(--text-muted);"><?= date('H:i', strtotime($inv['created_at'])) ?></span></td>
        <td>
            <span style="background:rgba(37,99,235,0.1);color:#2563eb;padding:2px 9px;border-radius:20px;font-size:11px;font-weight:700;">
                <?= $inv['months'] ?> mo
            </span>
        </td>
        <td style="font-size:12px;"><?= htmlspecialchars($inv['plan_name'] ?? '—') ?></td>
        <td style="font-weight:600;">Rs <?= number_format($inv['amount']) ?></td>
        <td style="color:#dc2626;font-size:12px;"><?= $disc_text ?></td>
        <td style="font-weight:700;color:#16a34a;">Rs <?= number_format($inv['final_amount'] ?? $inv['amount']) ?></td>
        <td>
            <span style="display:inline-flex;align-items:center;gap:5px;font-size:12px;">
                <i class="fa <?= $method_icon ?>" style="color:#64748b;"></i>
                <?= ucfirst($inv['payment_method'] ?? '—') ?>
            </span>
        </td>
        <td style="font-family:monospace;font-size:11px;color:#64748b;">
            <?= htmlspecialchars($inv['txn_id'] ?? '—') ?>
        </td>
        <td><span class="inv-badge <?= $status_cls ?>"><?= ucfirst($status) ?></span></td>
        <td style="font-size:12px;"><?= $inv['expiry_date'] ? date('d M Y', strtotime($inv['expiry_date'])) : '—' ?></td>
        <td style="font-size:12px;color:var(--text-secondary);"><?= htmlspecialchars($inv['admin'] ?? '—') ?></td>
        <td>
            <div style="display:flex;gap:5px;align-items:center;">
                <a href="?user=<?= urlencode($username) ?>&toggle_status=<?= $inv['id'] ?>&ipage=<?= $i_page ?>"
                   style="display:inline-flex;align-items:center;gap:4px;padding:3px 8px;border-radius:7px;
                          font-size:10px;font-weight:700;text-decoration:none;<?= $toggle_style ?>">
                    <i class="fa fa-arrows-rotate"></i> <?= $toggle_label ?>
                </a>
                <?php if (canEdit('financial')): ?>
                <a href="?user=<?= urlencode($username) ?>&del_inv=<?= $inv['id'] ?>&ipage=<?= $i_page ?>"
                   onclick="return confirm('Delete invoice #<?= $inv['id'] ?>? This will rollback the expiry.')"
                   class="btn-icon btn-delete" title="Delete">
                    <i class="fa fa-trash"></i>
                </a>
                <?php endif; ?>
            </div>
        </td>
    </tr>
    <?php endwhile; ?>
    </tbody>
</table>
</div>

<!-- Pagination -->
<?php if ($i_pages > 1): ?>
<div style="display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:10px;margin-top:14px;">
    <div style="font-size:12px;color:var(--text-muted);">
        Showing <strong style="color:var(--text-primary);"><?= ($i_page-1)*$i_per_page+1 ?>–<?= min($i_page*$i_per_page,$i_total) ?></strong>
        of <strong style="color:var(--text-primary);"><?= $i_total ?></strong> invoices
        &nbsp;·&nbsp; Page <strong style="color:var(--text-primary);"><?= $i_page ?> / <?= $i_pages ?></strong>
    </div>
    <div style="display:flex;gap:4px;align-items:center;">
        <?php
        $base = '?user=' . urlencode($username) . '&tab=invoice&ipage=';
        $btn  = 'display:inline-flex;align-items:center;justify-content:center;min-width:32px;height:32px;padding:0 8px;border-radius:7px;border:1.5px solid var(--border-color);background:var(--bg-card);color:var(--text-primary);text-decoration:none;font-size:12.5px;transition:all .15s;';
        $dis  = 'opacity:0.4;pointer-events:none;';

        echo $i_page > 1
            ? '<a href="'.$base.($i_page-1).'" style="'.$btn.'width:32px;"><i class="fa fa-chevron-left" style="font-size:10px;"></i></a>'
            : '<span style="'.$btn.$dis.'width:32px;"><i class="fa fa-chevron-left" style="font-size:10px;"></i></span>';

        $ps = max(1,$i_page-2); $pe = min($i_pages,$i_page+2);
        if ($ps>1) { echo '<a href="'.$base.'1" style="'.$btn.'">1</a>'; if ($ps>2) echo '<span style="color:var(--text-muted);padding:0 2px;font-size:13px;">…</span>'; }
        for ($i=$ps;$i<=$pe;$i++) {
            $act = $i==$i_page ? 'background:#2563eb;color:#fff;border-color:#2563eb;font-weight:700;' : '';
            echo '<a href="'.$base.$i.'" style="'.$btn.$act.'">'.$i.'</a>';
        }
        if ($pe<$i_pages) { if ($pe<$i_pages-1) echo '<span style="color:var(--text-muted);padding:0 2px;font-size:13px;">…</span>'; echo '<a href="'.$base.$i_pages.'" style="'.$btn.'">'.$i_pages.'</a>'; }

        echo $i_page < $i_pages
            ? '<a href="'.$base.($i_page+1).'" style="'.$btn.'width:32px;"><i class="fa fa-chevron-right" style="font-size:10px;"></i></a>'
            : '<span style="'.$btn.$dis.'width:32px;"><i class="fa fa-chevron-right" style="font-size:10px;"></i></span>';
        ?>
    </div>
</div>
<?php endif; ?>

<?php endif; /* i_total > 0 */ ?>
