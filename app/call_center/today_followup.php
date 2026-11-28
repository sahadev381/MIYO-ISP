<?php
/**
 * call_center/today_followup.php — today's calling list.
 *
 * This page used to also carry "Expiring in 7 days"; that now has its own page
 * (expiry_followup.php), so each screen has one job.
 *
 * Overdue follow-ups stay here on purpose: a follow-up that came due yesterday
 * is still today's work, and hiding it on another screen is how it gets
 * forgotten.
 */
require '../config.php';
require '../includes/auth.php';
requireModule('call_center');

$page_title = "Today's Follow-Ups";
$active = "call_center";

$today = date('Y-m-d');

/* ── Scheduled for today ── */
$stmt = $conn->prepare("
    SELECT c.username, c.full_name, c.phone, l.follow_up_date, l.notes
    FROM customers c
    LEFT JOIN call_logs l ON c.username = l.customer_username
    WHERE l.follow_up_date = ?
    ORDER BY l.call_time DESC
");
$stmt->bind_param("s", $today);
$stmt->execute();
$customers = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$stmt->close();

/* ── Missed: due before today and nobody has called that customer since ──
   One row per customer (their oldest missed follow-up), not one per log row. */
$overdue_count = (int)$conn->query("
    SELECT COUNT(DISTINCT f.customer_username) v
      FROM call_logs f
     WHERE f.follow_up_date IS NOT NULL
       AND f.follow_up_date < CURDATE()
       AND NOT EXISTS (SELECT 1 FROM call_logs n
                        WHERE n.customer_username = f.customer_username
                          AND n.call_time >= f.follow_up_date)
")->fetch_assoc()['v'];

$overdue = $conn->query("
    SELECT * FROM (
        SELECT c.username, c.full_name, c.phone, f.follow_up_date,
               DATEDIFF(CURDATE(), f.follow_up_date) AS days_late,
               ROW_NUMBER() OVER (PARTITION BY c.username ORDER BY f.follow_up_date ASC) rn
          FROM call_logs f
          JOIN customers c ON c.username = f.customer_username
         WHERE f.follow_up_date IS NOT NULL
           AND f.follow_up_date < CURDATE()
           AND NOT EXISTS (SELECT 1 FROM call_logs n
                            WHERE n.customer_username = f.customer_username
                              AND n.call_time >= f.follow_up_date)
    ) t
    WHERE rn = 1
    ORDER BY follow_up_date ASC
    LIMIT 10
");

include '../includes/header.php';
include '../includes/sidebar.php';
include '../includes/topbar.php';
?>
<style>
.cc-table-wrap { overflow-x:auto;border-radius:12px;border:1px solid var(--ds-line);box-shadow:var(--ds-shadow-sm);margin-bottom:24px; }
.cc-table { width:100%;border-collapse:collapse;font-size:12.5px; }
.cc-table th { padding:10px 14px;background-color:transparent;background-image:var(--ds-grad-table-head);color:var(--ds-brand-active);text-align:left;font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:.4px;white-space:nowrap; }
.cc-table td { padding:10px 14px;border-bottom:1px solid var(--ds-line);color:var(--ds-ink);vertical-align:middle; }
.cc-table tr:last-child td { border-bottom:none; }
.cc-table tbody tr:hover td { background:color-mix(in srgb, var(--ds-brand) 4%, transparent); }

.cc-btn { display:inline-flex;align-items:center;gap:5px;padding:5px 12px;border-radius:8px;font-size:11.5px;font-weight:600;border:none;cursor:pointer;font-family:inherit;text-decoration:none;transition:all .15s; }
.cc-btn:hover { filter:brightness(.92);text-decoration:none; }
.cc-btn-blue  { background:var(--ds-brand);color:var(--ds-ink-inverse); }
.cc-btn-green { background:var(--ds-success);color:var(--ds-ink-inverse); }
.cc-btn-gray  { background:var(--ds-surface);color:var(--ds-ink-2);border:1.5px solid var(--ds-line); }
.cc-btn-amber { background:var(--ds-warning);color:var(--ds-ink-inverse); }

.cc-section { margin-bottom:10px;display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:8px; }
.cc-section-title { font-size:16px;font-weight:700;color:var(--ds-ink);display:flex;align-items:center;gap:9px; }
.cc-count { padding:2px 9px;border-radius:20px;font-size:11px;font-weight:700; }

.cc-badge { display:inline-flex;align-items:center;gap:4px;padding:2px 9px;border-radius:20px;font-size:10.5px;font-weight:700; }
.cb-green { background:var(--ds-success-soft);color:var(--ds-success); }
.cb-red   { background:var(--ds-danger-soft);color:var(--ds-danger); }
.cb-amber { background:var(--ds-warning-soft);color:var(--ds-warning); }

.cc-empty-row td { padding:30px;text-align:center;color:var(--ds-ink-3); }
.cc-head-actions { display:flex;gap:8px;flex-wrap:wrap; }
</style>

<div class="main" role="main">

<div style="display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:12px;margin-bottom:22px;">
    <div>
        <h2 style="margin:0;font-size:19px;color:var(--text-primary);display:flex;align-items:center;gap:10px;">
            <i class="fa fa-calendar-check" style="color:var(--ds-warning);"></i> Today's Follow-Ups
        </h2>
        <p style="margin:4px 0 0;font-size:12.5px;color:var(--text-muted);"><?= date('l, d F Y') ?></p>
    </div>
    <div class="cc-head-actions">
        <a href="dashboard.php" class="cc-btn cc-btn-gray"><i class="fa fa-gauge-high"></i> Dashboard</a>
        <a href="expiry_followup.php" class="cc-btn cc-btn-amber"><i class="fa fa-calendar-xmark"></i> Expiry Follow Up</a>
    </div>
</div>

<!-- ── OVERDUE ── -->
<?php if ($overdue_count > 0): ?>
<div class="cc-section">
    <div class="cc-section-title">
        <i class="fa fa-clock-rotate-left" style="color:var(--ds-danger);"></i> Missed follow-ups
        <span class="cc-count" style="background:var(--ds-danger-soft);color:var(--ds-danger);"><?= number_format($overdue_count) ?></span>
    </div>
    <span style="font-size:11.5px;color:var(--text-muted);">Due before today, nobody called since.</span>
</div>
<div class="cc-table-wrap">
<table class="cc-table">
    <thead><tr>
        <th><i class="fa fa-user"></i> Customer</th>
        <th><i class="fa fa-phone"></i> Phone</th>
        <th><i class="fa fa-calendar"></i> Was due</th>
        <th><i class="fa fa-hourglass-half"></i> Late</th>
        <th><i class="fa fa-gear"></i></th>
    </tr></thead>
    <tbody>
    <?php if ($overdue && $overdue->num_rows > 0): while ($o = $overdue->fetch_assoc()):
        $late = (int)$o['days_late'];
    ?>
    <tr style="background:color-mix(in srgb, var(--ds-danger) 3%, transparent);">
        <td>
            <div style="font-weight:600;"><?= htmlspecialchars($o['full_name'] ?: $o['username']) ?></div>
            <div style="font-size:11.5px;color:var(--text-muted);">@<?= htmlspecialchars($o['username']) ?></div>
        </td>
        <td>
            <?php if ($o['phone']): ?>
            <a href="tel:<?= htmlspecialchars($o['phone']) ?>" style="color:var(--ds-brand);font-weight:600;text-decoration:none;">
                <i class="fa fa-phone" style="font-size:10px;margin-right:4px;"></i><?= htmlspecialchars($o['phone']) ?>
            </a>
            <?php else: ?><span style="color:var(--text-muted);">—</span><?php endif; ?>
        </td>
        <td><span class="cc-badge cb-red"><?= date('d M Y', strtotime($o['follow_up_date'])) ?></span></td>
        <td style="font-weight:700;color:var(--ds-danger);"><?= $late ?>d</td>
        <td><a href="profile.php?user=<?= urlencode($o['username']) ?>" class="cc-btn cc-btn-blue"><i class="fa fa-headset"></i> Call</a></td>
    </tr>
    <?php endwhile; endif; ?>
    </tbody>
</table>
</div>
<?php endif; ?>

<!-- ── TODAY ── -->
<div class="cc-section">
    <div class="cc-section-title">
        <i class="fa fa-clock" style="color:var(--ds-warning);"></i> Scheduled for today
        <span class="cc-count" style="background:var(--ds-warning-soft);color:var(--ds-warning);"><?= count($customers) ?></span>
    </div>
</div>
<div class="cc-table-wrap">
<table class="cc-table">
    <thead><tr>
        <th><i class="fa fa-user"></i> Customer</th>
        <th><i class="fa fa-phone"></i> Phone</th>
        <th><i class="fa fa-sticky-note"></i> Notes</th>
        <th><i class="fa fa-calendar"></i> Follow-Up Date</th>
        <th><i class="fa fa-gear"></i></th>
    </tr></thead>
    <tbody>
    <?php if ($customers): foreach ($customers as $c): ?>
    <tr>
        <td>
            <div style="font-weight:600;"><?= htmlspecialchars($c['full_name'] ?: $c['username']) ?></div>
            <div style="font-size:11.5px;color:var(--text-muted);">@<?= htmlspecialchars($c['username']) ?></div>
        </td>
        <td>
            <?php if ($c['phone']): ?>
            <a href="tel:<?= htmlspecialchars($c['phone']) ?>" style="color:var(--ds-brand);font-weight:600;text-decoration:none;">
                <i class="fa fa-phone" style="font-size:10px;margin-right:4px;"></i><?= htmlspecialchars($c['phone']) ?>
            </a>
            <?php else: ?><span style="color:var(--text-muted);">—</span><?php endif; ?>
        </td>
        <td style="max-width:220px;font-size:12px;"><?= htmlspecialchars($c['notes'] ?: '—') ?></td>
        <td><span class="cc-badge cb-amber"><?= $c['follow_up_date'] ?></span></td>
        <td><a href="profile.php?user=<?= urlencode($c['username']) ?>" class="cc-btn cc-btn-blue"><i class="fa fa-headset"></i> Open</a></td>
    </tr>
    <?php endforeach; else: ?>
    <tr class="cc-empty-row"><td colspan="5">
        <i class="fa fa-check-circle" style="font-size:26px;color:var(--ds-success);display:block;margin-bottom:7px;"></i>
        No follow-ups scheduled for today.
    </td></tr>
    <?php endif; ?>
    </tbody>
</table>
</div>

</div>
<script src="assets/js/script.js"></script>
<?php include '../includes/footer.php'; ?>
