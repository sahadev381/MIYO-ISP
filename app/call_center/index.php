<?php
require '../config.php';
require '../includes/auth.php';
requireModule('call_center');

$page_title = "Call Center";
$active = "call_center";

$search = $_GET['q'] ?? '';
$customers = [];

if ($search) {
    $stmt = $conn->prepare("
        SELECT username, full_name, phone
        FROM customers
        WHERE username LIKE ? OR full_name LIKE ?
    ");
    $like = "%$search%";
    $stmt->bind_param("ss", $like, $like);
    $stmt->execute();
    $result = $stmt->get_result();
    $customers = $result->fetch_all(MYSQLI_ASSOC);
}

/* Stats */
$today = date('Y-m-d');
$stat_today    = (int)$conn->query("SELECT COUNT(*) c FROM call_logs WHERE DATE(call_time)='$today'")->fetch_assoc()['c'];
$stat_followup = (int)$conn->query("SELECT COUNT(*) c FROM call_logs WHERE follow_up_date='$today'")->fetch_assoc()['c'];
$stat_open     = (int)$conn->query("SELECT COUNT(*) c FROM tickets WHERE status='Open'")->fetch_assoc()['c'];
$stat_expiring = (int)$conn->query("SELECT COUNT(*) c FROM customers WHERE expiry BETWEEN CURDATE() AND DATE_ADD(CURDATE(),INTERVAL 7 DAY)")->fetch_assoc()['c'];

include '../includes/header.php';
include '../includes/sidebar.php';
include '../includes/topbar.php';
?>
<style>
.cc-stats { display:grid;grid-template-columns:repeat(auto-fit,minmax(150px,1fr));gap:12px;margin-bottom:20px; }
.cc-stat  { background:var(--ds-surface);border:1px solid var(--ds-line);border-radius:13px;padding:15px;display:flex;align-items:center;gap:11px;box-shadow:var(--ds-shadow-sm);transition:transform .15s,box-shadow .15s; }
.cc-stat:hover { transform:translateY(-2px);box-shadow:var(--ds-shadow-md); }
.cc-stat-icon { width:40px;height:40px;border-radius:10px;display:flex;align-items:center;justify-content:center;font-size:16px;flex-shrink:0; }
.cc-stat-val { font-size:21px;font-weight:800;color:var(--ds-ink);line-height:1.1; }
.cc-stat-lbl { font-size:10.5px;font-weight:600;color:var(--ds-ink-3);text-transform:uppercase;letter-spacing:.4px;margin-top:2px; }

.cc-search-card { background:var(--ds-surface);border:1px solid var(--ds-line);border-radius:13px;padding:16px 20px;margin-bottom:18px;box-shadow:var(--ds-shadow-sm); }
.cc-search-row  { display:flex;gap:10px;align-items:center; }
.cc-search-inp  { flex:1;padding:10px 14px;border-radius:9px;border:1.5px solid var(--border-input,var(--ds-line-strong));background:var(--ds-surface-2);color:var(--ds-ink);font-size:13.5px;font-family:inherit;outline:none;transition:border-color .15s; }
.cc-search-inp:focus { border-color:var(--ds-accent);box-shadow:0 0 0 3px color-mix(in srgb, var(--ds-accent) 13%, transparent); }

.cc-btn { display:inline-flex;align-items:center;gap:6px;padding:9px 18px;border-radius:9px;font-size:13px;font-weight:600;border:none;cursor:pointer;font-family:inherit;text-decoration:none;transition:all .15s;white-space:nowrap; }
.cc-btn:hover { filter:brightness(.92);transform:translateY(-1px);text-decoration:none; }
.cc-btn-blue  { background:var(--ds-brand);color:var(--ds-ink-inverse); }
.cc-btn-amber { background:var(--ds-warning);color:var(--ds-ink-inverse); }
.cc-btn-gray  { background:var(--ds-surface);color:var(--ds-ink-2);border:1.5px solid var(--ds-line); }

.cc-nav { display:flex;gap:8px;margin-bottom:6px; }

.cc-grid { display:grid;grid-template-columns:repeat(auto-fill,minmax(290px,1fr));gap:14px;margin-top:16px; }

.cc-card { background:var(--ds-surface);border:1px solid var(--ds-line);border-radius:13px;overflow:hidden;box-shadow:var(--ds-shadow-sm);transition:transform .18s,box-shadow .18s; }
.cc-card:hover { transform:translateY(-3px);box-shadow:var(--ds-shadow-md); }
.cc-card-top { display:flex;align-items:center;gap:12px;padding:14px 16px;border-bottom:1px solid var(--ds-line); }
.cc-card-av  { width:42px;height:42px;border-radius:50%;background:linear-gradient(135deg,var(--ds-brand),var(--ds-violet));display:flex;align-items:center;justify-content:center;font-size:16px;font-weight:700;color:var(--ds-ink-inverse);flex-shrink:0; }
.cc-card-name { font-size:14px;font-weight:700;color:var(--ds-ink); }
.cc-card-user { font-size:12px;color:var(--ds-ink-3); }
.cc-card-body { padding:10px 16px; }
.cc-card-row  { display:flex;align-items:center;gap:7px;padding:3px 0;font-size:12.5px;color:var(--ds-ink-2); }
.cc-card-row i { width:14px;text-align:center;color:var(--ds-ink-3);font-size:11px; }
.cc-card-foot { padding:10px 16px;border-top:1px solid var(--ds-line);display:flex;gap:7px; }

.cc-empty { text-align:center;padding:50px 20px;color:var(--ds-ink-3);background:var(--ds-surface);border:1px solid var(--ds-line);border-radius:13px; }
.cc-empty i { font-size:42px;display:block;margin-bottom:12px;color:var(--ds-line-strong); }
</style>

<div class="main" role="main">
<div class="cc-wrap">

<!-- Page title -->
<div style="display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:12px;margin-bottom:20px;">
    <div>
        <h2 style="margin:0;font-size:19px;color:var(--text-primary);display:flex;align-items:center;gap:10px;">
            <i class="fa fa-headset" style="color:var(--ds-brand);"></i> Call Center
        </h2>
        <p style="margin:4px 0 0;font-size:12.5px;color:var(--text-muted);">Search and manage customer follow-ups</p>
    </div>
    <span style="font-size:12.5px;color:var(--text-muted);">
        <i class="fa fa-calendar" style="color:var(--ds-accent);margin-right:4px;"></i><?= date('l, d F Y') ?>
    </span>
</div>

<!-- Stats -->
<div class="cc-stats">
    <div class="cc-stat">
        <div class="cc-stat-icon" style="background:var(--ds-brand-soft);color:var(--ds-brand-active);"><i class="fa fa-phone"></i></div>
        <div><div class="cc-stat-val"><?= $stat_today ?></div><div class="cc-stat-lbl">Calls Today</div></div>
    </div>
    <div class="cc-stat">
        <div class="cc-stat-icon" style="background:var(--ds-warning-soft);color:var(--ds-warning);"><i class="fa fa-clock"></i></div>
        <div><div class="cc-stat-val"><?= $stat_followup ?></div><div class="cc-stat-lbl">Follow-Ups Today</div></div>
    </div>
    <div class="cc-stat">
        <div class="cc-stat-icon" style="background:var(--ds-danger-soft);color:var(--ds-danger);"><i class="fa fa-ticket"></i></div>
        <div><div class="cc-stat-val"><?= $stat_open ?></div><div class="cc-stat-lbl">Open Tickets</div></div>
    </div>
    <div class="cc-stat">
        <div class="cc-stat-icon" style="background:var(--ds-warning-soft);color:var(--ds-warning);"><i class="fa fa-calendar-xmark"></i></div>
        <div><div class="cc-stat-val"><?= $stat_expiring ?></div><div class="cc-stat-lbl">Expiring 7d</div></div>
    </div>
</div>

<!-- Nav -->
<div class="cc-nav">
    <a href="today_followup.php" class="cc-btn cc-btn-amber">
        <i class="fa fa-calendar-check"></i> Today's Follow-Ups
        <?php if ($stat_followup > 0): ?>
        <span style="background:rgba(0,0,0,.15);padding:0 6px;border-radius:10px;"><?= $stat_followup ?></span>
        <?php endif; ?>
    </a>
    <a href="index.php" class="cc-btn cc-btn-gray"><i class="fa fa-magnifying-glass"></i> Search Customers</a>
</div>

<!-- Search -->
<div class="cc-search-card">
    <form method="get" class="cc-search-row">
        <i class="fa fa-magnifying-glass" style="color:var(--ds-ink-3);font-size:15px;flex-shrink:0;"></i>
        <input type="text" name="q" class="cc-search-inp"
            placeholder="Search by username, name or phone…"
            value="<?= htmlspecialchars($search) ?>" autofocus>
        <button type="submit" class="cc-btn cc-btn-blue">
            <i class="fa fa-search"></i> Search
        </button>
        <?php if ($search): ?>
        <a href="index.php" class="cc-btn cc-btn-gray"><i class="fa fa-xmark"></i></a>
        <?php endif; ?>
    <?php echo csrf_field(); ?>
</form>
</div>

<!-- Results -->
<?php if ($search && empty($customers)): ?>
<div class="cc-empty">
    <i class="fa fa-user-slash"></i>
    <strong style="font-size:15px;display:block;margin-bottom:5px;color:var(--text-primary);">No customers found</strong>
    <p style="margin:0;font-size:13px;">No results for "<em><?= htmlspecialchars($search) ?></em>"</p>
</div>

<?php elseif ($customers): ?>
<div style="font-size:12.5px;color:var(--text-muted);margin-bottom:10px;">
    <i class="fa fa-circle-info" style="color:var(--ds-accent);margin-right:4px;"></i>
    <?= count($customers) ?> result<?= count($customers)!=1?'s':'' ?> for
    "<strong style="color:var(--text-primary);"><?= htmlspecialchars($search) ?></strong>"
</div>
<div class="cc-grid">
<?php foreach ($customers as $c):
    $init = strtoupper(substr($c['full_name'] ?: $c['username'], 0, 1));
?>
<div class="cc-card">
    <div class="cc-card-top">
        <div class="cc-card-av"><?= $init ?></div>
        <div>
            <div class="cc-card-name"><?= htmlspecialchars($c['full_name']) ?></div>
            <div class="cc-card-user"><i class="fa fa-at" style="font-size:10px;margin-right:2px;"></i><?= htmlspecialchars($c['username']) ?></div>
        </div>
    </div>
    <div class="cc-card-body">
        <div class="cc-card-row"><i class="fa fa-phone"></i><?= htmlspecialchars($c['phone'] ?: '—') ?></div>
    </div>
    <div class="cc-card-foot">
        <a href="profile.php?user=<?= urlencode($c['username']) ?>" class="cc-btn cc-btn-blue" style="flex:1;justify-content:center;padding:7px;font-size:12px;">
            <i class="fa fa-headset"></i> Open
        </a>
        <a href="../user_view.php?user=<?= urlencode($c['username']) ?>" class="cc-btn cc-btn-gray" style="padding:7px 10px;font-size:12px;">
            <i class="fa fa-eye"></i>
        </a>
        <?php if ($c['phone']): ?>
        <a href="clicktocall.php?number=<?= urlencode($c['phone']) ?>" class="cc-btn" style="background:var(--ds-success);color:var(--ds-ink-inverse);padding:7px 10px;font-size:12px;">
            <i class="fa fa-phone"></i>
        </a>
        <?php endif; ?>
    </div>
</div>
<?php endforeach; ?>
</div>

<?php else: ?>
<div class="cc-empty">
    <i class="fa fa-headset" style="color:var(--ds-accent);"></i>
    <strong style="font-size:15px;display:block;margin-bottom:5px;color:var(--text-primary);">Search for a customer</strong>
    <p style="margin:0;font-size:13px;">Type a username, name or phone number to get started.</p>
</div>
<?php endif; ?>

</div>
</div>
<?php include '../includes/footer.php'; ?>
