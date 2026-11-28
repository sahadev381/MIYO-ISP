<?php
require '../config.php';
require '../includes/auth.php';
requireModule('call_center');
//if(!isset($_SESSION['agent'])) header("Location: ../login.php");

$username = $_GET['user'] ?? '';
if(!$username) die("No user specified");

$u_safe = $conn->real_escape_string($username);

/*
// Fetch customer info
$stmt = $conn->prepare("SELECT username, full_name, phone, email FROM customers WHERE username=?");
$stmt->bind_param("s", $username);
$stmt->execute();
$customer = $stmt->get_result()->fetch_assoc();
 */
$customer = $conn->query("
    SELECT c.*, p.name plan_name, p.speed, p.price, b.name branch_name
    FROM customers c
    LEFT JOIN plans p ON c.plan_id = p.id
    LEFT JOIN branches b ON c.branch_id = b.id
    WHERE c.username = '$u_safe' LIMIT 1
")->fetch_assoc();

if(!$customer) die("Customer not found");

// Save call log — ORIGINAL LOGIC UNCHANGED
if($_SERVER['REQUEST_METHOD'] === 'POST'){

    $status = $_POST['status'] ?? '';
    $notes = $_POST['notes'] ?? '';
    $call_reason = $_POST['call_reason'] ?? '';
    $technician_required = $_POST['technician_required'] ?? 0;
    $next_action = $_POST['next_action'] ?? '';
    $follow_up = !empty($_POST['follow_up_date']) ? $_POST['follow_up_date'] : NULL;

    $stmt = $conn->prepare("
        INSERT INTO call_logs
        (customer_username, agent, call_time, call_status, notes, follow_up_date,
        call_reason, resolution, technician_required, next_action)
        VALUES (?, ?, NOW(), ?, ?, ?, ?, ?, ?, ?)
    ");

    $stmt->bind_param(
        "sssssssis",
        $username,
        $_SESSION['username'],
        $_POST['status'],
        $_POST['notes'],
        $follow_up,
        $_POST['call_reason'],
        $_POST['status'],
        $_POST['technician_required'],
        $_POST['next_action']
    );

    $stmt->execute();

    // IF TECHNICIAN REQUIRED → CREATE TICKET
    if($technician_required == 1){
        $cust = $conn->prepare("SELECT id, branch_id FROM customers WHERE username=?");
        $cust->bind_param("s", $username);
        $cust->execute();
        $cdata = $cust->get_result()->fetch_assoc();

        $customer_id = $cdata['id'];
        $branch_id   = $cdata['branch_id'];

        $check = $conn->prepare("SELECT id FROM tickets WHERE customer_id=? AND status='Open' ORDER BY id DESC LIMIT 1");
        $check->bind_param("i", $customer_id);
        $check->execute();

        if($check->get_result()->num_rows == 0){
            $subject  = $call_reason;
            $message  = "Call Center Ticket\n----------------------\n";
            $message .= "Customer: $username\nAgent: " . $_SESSION['username'] . "\nDate: " . date('Y-m-d H:i:s') . "\n\n";
            $message .= "Issue: $call_reason\nStatus: $status\n";
            if(!empty($notes))       $message .= "Notes: $notes\n";
            if(!empty($next_action)) $message .= "Next Action: $next_action\n";
            $message .= "\nGenerated from Call Center Panel";

            $priority = ($call_reason == "Internet Down") ? "High" : "Medium";

            $t = $conn->prepare("INSERT INTO tickets (customer_id, subject, message, priority, branch_id) VALUES (?, ?, ?, ?, ?)");
            $t->bind_param("isssi", $customer_id, $subject, $message, $priority, $branch_id);
            $t->execute();
            $ticket_id = $t->insert_id;

            $reply = $conn->prepare("INSERT INTO ticket_replies (ticket_id, sender, message) VALUES (?, ?, ?)");
            $sender = "Admin";
            $reply->bind_param("iss", $ticket_id, $sender, $message);
            $reply->execute();
        }
    }

    $save_msg = "Call saved successfully!";
}

// Fetch call history
$stmt = $conn->prepare("SELECT * FROM call_logs WHERE customer_username=? ORDER BY call_time DESC");
$stmt->bind_param("s", $username);
$stmt->execute();
$calls = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);

// Delete call log
if(isset($_GET['delete_call'])){
    $call_id = (int)$_GET['delete_call'];
    $del = $conn->prepare("DELETE FROM call_logs WHERE id=?");
    $del->bind_param("i", $call_id);
    $del->execute();
    header("Location: profile.php?user=" . urlencode($username));
    exit;
}

$page_title = "Call Center — " . ($customer['full_name'] ?: $username);
$active = "call_center";

include '../includes/header.php';
include '../includes/sidebar.php';
include '../includes/topbar.php';
?>
<style>
/* ── Profile header ── */
.crm-top {
    background:var(--ds-grad-brand);
    border-radius:14px; padding:20px 24px;
    display:flex; align-items:center; gap:16px; flex-wrap:wrap;
    margin-bottom:18px; box-shadow:var(--ds-shadow-md);
}
.crm-av {
    width:54px;height:54px;border-radius:50%;
    background:rgba(255,255,255,.2);border:2px solid rgba(255,255,255,.3);
    display:flex;align-items:center;justify-content:center;
    font-size:20px;font-weight:800;color:var(--ds-ink-inverse);flex-shrink:0;
}
.crm-name { font-size:17px;font-weight:800;color:var(--ds-ink-inverse);margin:0 0 3px; }
.crm-meta { display:flex;flex-wrap:wrap;gap:12px;font-size:12.5px;color:rgba(255,255,255,.78); }
.crm-meta span { display:flex;align-items:center;gap:5px; }
.crm-btns { margin-left:auto;display:flex;gap:8px;flex-wrap:wrap; }

/* Buttons */
.cc-btn { display:inline-flex;align-items:center;gap:6px;padding:8px 15px;border-radius:9px;font-size:12.5px;font-weight:600;border:none;cursor:pointer;font-family:inherit;text-decoration:none;transition:all .15s; }
.cc-btn:hover { filter:brightness(.9);text-decoration:none; }
.ccb-green  { background:var(--ds-success);color:var(--ds-ink-inverse); }
.ccb-white  { background:var(--ds-surface);color:var(--ds-brand-active); }
.ccb-ghost  { background:rgba(255,255,255,.15);color:var(--ds-ink-inverse);border:1px solid rgba(255,255,255,.3); }
.ccb-blue   { background:var(--ds-brand);color:var(--ds-ink-inverse); }
.ccb-red    { background:var(--ds-danger);color:var(--ds-ink-inverse); }
.ccb-gray   { background:var(--ds-surface);color:var(--ds-ink-2);border:1.5px solid var(--ds-line); }

/* Alert */
.crm-alert { padding:11px 16px;border-radius:10px;margin-bottom:14px;font-size:13px;display:flex;align-items:center;gap:10px;border:1px solid;background:color-mix(in srgb, var(--ds-success) 8%, transparent);color:var(--ds-success);border-color:color-mix(in srgb, var(--ds-success) 25%, transparent); }

/* Cards */
.crm-card { display:grid; background:var(--ds-surface);border:1px solid var(--ds-line);border-radius:13px;overflow:hidden;margin-bottom:16px;box-shadow:var(--ds-shadow-sm); }
.crm-card-head { padding:13px 18px;border-bottom:1px solid var(--ds-line);font-size:14px;font-weight:700;color:var(--ds-ink);display:flex;align-items:center;justify-content:space-between;border-left:4px solid transparent; }

/* Info rows */
.crm-row { display:flex;align-items:center;padding:9px 18px;border-bottom:1px solid var(--ds-line);font-size:13px;gap:10px; }
.crm-row:last-child { border-bottom:none; }
.crm-lbl { min-width:110px;color:var(--ds-ink-3);font-size:12.5px;display:flex;align-items:center;gap:5px; }
.crm-lbl i { width:13px;text-align:center;font-size:11px;color:var(--ds-ink-3); }
.crm-val { font-weight:600;color:var(--ds-ink); }

/* Table */
.crm-table { width:100%;border-collapse:collapse;font-size:12.5px; }
.crm-table th { padding:10px 13px;background-color:transparent;background-image:var(--ds-grad-table-head);color:var(--ds-brand-active);text-align:left;font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:.4px;white-space:nowrap; }
.crm-table td { padding:10px 13px;border-bottom:1px solid var(--ds-line);vertical-align:middle; }
.crm-table tr:last-child td { border-bottom:none; }
.crm-table tbody tr:hover td { background:color-mix(in srgb, var(--ds-brand) 4%, transparent); }

/* Badge */
.cc-badge { display:inline-flex;align-items:center;gap:4px;padding:2px 9px;border-radius:20px;font-size:10.5px;font-weight:700; }
.cb-green { background:var(--ds-success-soft);color:var(--ds-success); }
.cb-red   { background:var(--ds-danger-soft);color:var(--ds-danger); }
.cb-amber { background:var(--ds-warning-soft);color:var(--ds-warning); }
.cb-gray  { background:var(--ds-surface-2);color:var(--ds-ink-3); }

/* Modal */
.crm-modal { display:none;position:fixed;top:0;left:0;width:100%;height:100%;background:rgba(0,0,0,.55);z-index:9999;align-items:center;justify-content:center; }
.crm-modal.open { display:flex; }
.crm-modal-box { background:var(--ds-surface);border-radius:16px;width:min(480px,94vw);max-height:90vh;overflow-y:auto;box-shadow:0 20px 60px rgba(0,0,0,.25);animation:mIn .2s ease; }
@keyframes mIn { from{opacity:0;transform:scale(.95) translateY(-10px)} to{opacity:1;transform:scale(1) translateY(0)} }
.crm-modal-head { padding:14px 20px;background:var(--ds-grad-brand);border-radius:16px 16px 0 0;display:flex;align-items:center;justify-content:space-between; }
.crm-modal-head h3 { margin:0;color:var(--ds-ink-inverse);font-size:15px;display:flex;align-items:center;gap:8px; }
.crm-modal-close { background:rgba(255,255,255,.15);border:none;width:30px;height:30px;border-radius:8px;cursor:pointer;color:var(--ds-ink-inverse);font-size:16px;display:flex;align-items:center;justify-content:center; }
.crm-modal-close:hover { background:rgba(255,255,255,.28); }

/* Form */
.crm-field { display:flex;flex-direction:column;gap:5px;margin-bottom:14px; }
.crm-label { font-size:11.5px;font-weight:700;color:var(--ds-ink-2);text-transform:uppercase;letter-spacing:.4px;display:flex;align-items:center;gap:5px; }
.crm-label i { font-size:10px;color:var(--ds-ink-3); }
.crm-select,.crm-input,.crm-textarea { padding:8px 12px;border-radius:8px;border:1.5px solid var(--border-input,var(--ds-line-strong));background:var(--bg-input,var(--ds-surface-2));color:var(--ds-ink);font-size:13px;font-family:inherit;outline:none;transition:border-color .15s;width:100%;box-sizing:border-box; }
.crm-select:focus,.crm-input:focus,.crm-textarea:focus { border-color:var(--ds-accent);box-shadow:0 0 0 3px color-mix(in srgb, var(--ds-accent) 13%, transparent); }
</style>

<div class="main" role="main">

<?php if(!empty($save_msg)): ?>
<div class="crm-alert"><i class="fa fa-check-circle"></i> <?= htmlspecialchars($save_msg) ?></div>
<?php endif; ?>

<!-- ── Header ── -->
<div class="crm-top">
    <div class="crm-av"><?= strtoupper(substr($customer['full_name'] ?: $username, 0, 1)) ?></div>
    <div style="flex:1;min-width:0;">
        <div class="crm-name"><?= htmlspecialchars($customer['full_name']) ?></div>
        <div class="crm-meta">
            <span><i class="fa fa-at"></i><?= htmlspecialchars($customer['username']) ?></span>
            <span><i class="fa fa-phone"></i><?= htmlspecialchars($customer['phone']) ?></span>
            <?php if ($customer['email']): ?>
            <span><i class="fa fa-envelope"></i><?= htmlspecialchars($customer['email']) ?></span>
            <?php endif; ?>
        </div>
    </div>
    <div class="crm-btns">
        <button class="cc-btn ccb-green"
            onclick="startCall('<?= $_SESSION['sip_ext'] ?? '1001' ?>','<?= htmlspecialchars(addslashes($customer['phone'])) ?>')">
            <i class="fa fa-phone" id="callBtnIcon"></i> Call
        </button>
        <button class="cc-btn ccb-white" onclick="openModal()">
            <i class="fa fa-plus"></i> Log Call
        </button>
        <a href="../user_view.php?user=<?= urlencode($username) ?>" class="cc-btn ccb-ghost" target="_blank">
            <i class="fa fa-eye"></i> Profile
        </a>
        <a href="index.php" class="cc-btn ccb-ghost">
            <i class="fa fa-arrow-left"></i>
        </a>
    </div>
</div>

<!-- ── 2-col layout ── -->
<div style="display:grid;grid-template-columns:280px 1fr;gap:16px;align-items:start;">

<!-- Customer info card -->
<div>
    <div class="crm-card">
        <div class="crm-card-head" style="border-left-color:var(--ds-brand);">
            <span><i class="fa fa-user" style="color:var(--ds-brand);"></i> Customer Info</span>
        </div>

        <div class="crm-row" style="border-left-color:var(--ds-brand);">
            <i class="fa fa-user" style="color:var(--ds-brand);"></i> Account Info
            <span class="cc-badge <?= $customer['status']==='active'?'cb-green':'cb-red' ?>" style="margin-left:auto;"><?= ucfirst($customer['status'] ?? '—') ?></span>
        </div>

	<div class="crm-row"><span class="crm-lbl"><i class="fa fa-at"></i> Username</span><span class="crm-val"><?= htmlspecialchars($username) ?></span></div>
	<div class="crm-row"><span class="crm-lbl"><i class="fa fa-phone"></i> Phone</span>
	<span class="cp-info-val">
                <a style="color:var(--ds-brand);text-decoration:none;"><?= htmlspecialchars($customer['phone']) ?></a>
            </span>
</div>
        <div class="crm-row"><span class="crm-lbl"><i class="fa fa-envelope"></i> Email</span><span class="crm-val" style="font-size:12px;"><?= htmlspecialchars($customer['email'] ?: '—') ?></span></div>

	  <div class="crm-row"><span class="crm-info-lbl"><i class="fa fa-location-dot"></i> Address</span><span class="crm-info-val" style="font-size:12px;"><?= htmlspecialchars($customer['address'] ?: '—') ?></span></div>
        <div class="crm-row"><span class="crm-info-lbl"><i class="fa fa-wifi"></i> Plan</span><span class="crm-info-val"><?= htmlspecialchars($customer['plan_name'] ?: '—') ?></span></div>
        <div class="crm-row"><span class="crm-info-lbl"><i class="fa fa-gauge-high"></i> Speed</span><span class="crm-info-val" style="color:var(--ds-success);font-weight:700;"><?= htmlspecialchars($customer['speed'] ?: '—') ?></span></div>
        <div class="crm-row"><span class="crm-info-lbl"><i class="fa fa-calendar-days"></i> Expiry</span>
            <span class="crm-info-val" style="color:<?= $days_left>7?'var(--ds-success)':($days_left>0?'var(--ds-warning)':'var(--ds-danger)') ?>;font-weight:700;">
                <?= $customer['expiry'] ?: '—' ?>
            </span>
        </div>
        <div class="crm-row"><span class="crm-info-lbl"><i class="fa fa-sitemap"></i> Branch</span><span class="crm-info-val"><?= htmlspecialchars($customer['branch_name'] ?: '—') ?></span></div>
        <div style="padding:12px 18px;display:flex;gap:8px;">
            <a href="../user_view.php?user=<?= urlencode($username) ?>&tab=renew" class="cc-btn ccb-green" style="flex:1;justify-content:center;">
                <i class="fa fa-rotate-right"></i> Renew
            </a>
            <a href="../user_view.php?user=<?= urlencode($username) ?>" class="cc-btn ccb-blue" style="flex:1;justify-content:center;">
                <i class="fa fa-eye"></i> Full Profile
            </a>
        </div>

	<div style="padding:12px 18px;display:flex;gap:8px;">
            <button class="cc-btn ccb-blue" style="flex:1;justify-content:center;"
                onclick="startCall('<?= $_SESSION['sip_ext'] ?? '1001' ?>','<?= htmlspecialchars(addslashes($customer['phone'])) ?>')">
                <i class="fa fa-phone"></i> Call Now
            </button>
            <button class="cc-btn ccb-gray" style="flex:1;justify-content:center;" onclick="openModal()">
                <i class="fa fa-plus"></i> Log Call
            </button>
        </div>
    </div>
</div>


<!-- Call history card -->
<div>
    <div class="crm-card">
        <div class="crm-card-head" style="border-left-color:var(--ds-violet);">
            <span><i class="fa fa-clock-rotate-left" style="color:var(--ds-violet);"></i> Call History</span>
            <span style="background:var(--ds-violet-soft);color:var(--ds-violet);padding:2px 9px;border-radius:20px;font-size:11px;font-weight:700;"><?= count($calls) ?></span>
        </div>

        <?php if($calls): ?>
        <div style="overflow-x:auto;">
        <table class="crm-table">
            <thead><tr>
                <th><i class="fa fa-clock"></i> Date</th>
                <th><i class="fa fa-circle-dot"></i> Status</th>
                <th><i class="fa fa-user"></i> Agent</th>
                <th><i class="fa fa-comment"></i> Notes</th>
                <th><i class="fa fa-calendar"></i> Follow-up</th>
                <th><i class="fa fa-tags"></i> Reason</th>
                <th><i class="fa fa-wrench"></i> Tech</th>
                <th><i class="fa fa-forward"></i> Next</th>
                <th></th>
            </tr></thead>
            <tbody>
            <?php foreach($calls as $c):
                $sc = match($c['call_status'] ?? '') {
                    'Solved','Answered' => 'cb-green',
                    'Pending','Busy'    => 'cb-amber',
                    default             => 'cb-red'
                };
            ?>
            <tr>
                <td style="white-space:nowrap;font-size:12px;"><?= date('d M Y H:i', strtotime($c['call_time'])) ?></td>
                <td><span class="cc-badge <?= $sc ?>"><?= htmlspecialchars($c['call_status'] ?? '—') ?></span></td>
                <td style="font-size:12px;color:var(--text-muted);"><?= htmlspecialchars($c['agent'] ?? '—') ?></td>
                <td style="max-width:150px;font-size:12px;"><?= htmlspecialchars($c['notes'] ?: '—') ?></td>
                <td style="font-size:12px;white-space:nowrap;"><?= $c['follow_up_date'] ?: '—' ?></td>
                <td style="font-size:12px;"><?= htmlspecialchars($c['call_reason'] ?: '—') ?></td>
                <td>
                    <?php if($c['technician_required']): ?>
                    <span class="cc-badge cb-red"><i class="fa fa-wrench" style="font-size:8px;"></i> Yes</span>
                    <?php else: ?><span style="color:var(--text-muted);font-size:12px;">No</span><?php endif; ?>
                </td>
                <td style="font-size:12px;"><?= htmlspecialchars($c['next_action'] ?: '—') ?></td>
                <td>
                    <div style="display:flex;gap:5px;">
                        <button type="button"
                            onclick="startCall('<?= $_SESSION['sip_ext'] ?? '1001' ?>','<?= htmlspecialchars(addslashes($customer['phone'])) ?>')"
                            class="cc-btn ccb-blue" style="padding:4px 8px;" title="Call again">
                            <i class="fa fa-phone"></i>
                        </button>
                        <a href="?user=<?= urlencode($username) ?>&delete_call=<?= $c['id'] ?>"
                           onclick="return confirm('Delete this call log?')"
                           class="cc-btn ccb-red" style="padding:4px 8px;">
                            <i class="fa fa-trash"></i>
                        </a>
                    </div>
                </td>
            </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        </div>
        <?php else: ?>
        <div style="text-align:center;padding:36px;color:var(--text-muted);">
            <i class="fa fa-phone" style="font-size:32px;display:block;margin-bottom:10px;color:var(--ds-line-strong);"></i>
            No call history yet. Click <strong>Log Call</strong> to record the first call.
        </div>
        <?php endif; ?>
    </div>
</div>
</div><!-- /grid -->
</div><!-- /main -->

<!-- ── Log Call Modal ── -->
<div class="crm-modal" id="callModal" onclick="if(event.target===this)closeModal()">
    <div class="crm-modal-box">
        <div class="crm-modal-head">
            <h3><i class="fa fa-phone"></i> Log Call — <?= htmlspecialchars($customer['full_name']) ?></h3>
            <button class="crm-modal-close" onclick="closeModal()"><i class="fa fa-xmark"></i></button>
        </div>
        <form method="post" style="padding:20px;">
            <div style="display:grid;grid-template-columns:1fr 1fr;gap:12px;">
                <div class="crm-field">
                    <label class="crm-label"><i class="fa fa-tags"></i> Call Reason</label>
                    <select name="call_reason" class="crm-select">
                        <option>Billing Issue</option>
                        <option>Internet Down</option>
                        <option>Slow Internet</option>
                        <option>Others</option>
                    </select>
                </div>
                <div class="crm-field">
                    <label class="crm-label"><i class="fa fa-circle-dot"></i> Status</label>
                    <select name="status" class="crm-select">
                        <option>Solved</option>
                        <option>Pending</option>
                        <option>Open</option>
                    </select>
                </div>
                <div class="crm-field">
                    <label class="crm-label"><i class="fa fa-wrench"></i> Technician Required</label>
                    <select name="technician_required" class="crm-select">
                        <option value="0">No</option>
                        <option value="1">Yes — create ticket</option>
                    </select>
                </div>
                <div class="crm-field">
                    <label class="crm-label"><i class="fa fa-forward"></i> Next Action</label>
                    <select name="next_action" class="crm-select">
                        <option>Call Back</option>
                        <option>Send Technician</option>
                        <option>Suspend User</option>
                        <option>No Action</option>
                    </select>
                </div>
            </div>
            <div class="crm-field">
                <label class="crm-label"><i class="fa fa-sticky-note"></i> Notes</label>
                <textarea name="notes" class="crm-textarea" rows="3" placeholder="Call notes…"></textarea>
            </div>
            <div class="crm-field">
                <label class="crm-label"><i class="fa fa-calendar"></i> Follow-Up Date (optional)</label>
                <input type="date" name="follow_up_date" class="crm-input">
            </div>
            <div style="display:flex;gap:10px;">
                <button type="submit" class="cc-btn ccb-blue" style="padding:9px 20px;font-size:13px;">
                    <i class="fa fa-floppy-disk"></i> Save Call Log
                </button>
                <button type="button" onclick="closeModal()" class="cc-btn ccb-gray" style="padding:9px 16px;font-size:13px;">
                    <i class="fa fa-xmark"></i> Cancel
                </button>
            </div>
        <?php echo csrf_field(); ?>
</form>
    </div>
</div>

<script>
function openModal()  { document.getElementById('callModal').classList.add('open'); document.body.style.overflow='hidden'; }
function closeModal() { document.getElementById('callModal').classList.remove('open'); document.body.style.overflow=''; }
document.addEventListener('keydown', function(e){ if(e.key==='Escape') closeModal(); });

/* ── ORIGINAL startCall function — unchanged ── */
function startCall(ext, number){
    document.querySelector("#callBtnIcon").classList.add("fa-spin");

    // ALWAYS OPEN MODAL FIRST
    openModal();

    // SEND CALL REQUEST
    fetch("clicktocall.php", {
        method: "POST",
        headers: {'Content-Type': 'application/x-www-form-urlencoded'},
        body: "agent_ext=" + ext + "&customer_number=" + number
    })
    .then(res => res.text())
    .then(data => {
        document.querySelector("#callBtnIcon").classList.remove("fa-spin");
        console.log("AMI Response:", data);
        if(data.includes("Success") || data.includes("Response: Success")){
            alert("Call Initiated Successfully");
        } else {
            alert("Call sent but status unclear");
        }
    })
    .catch(err => {
        document.querySelector("#callBtnIcon").classList.remove("fa-spin");
        console.error(err);
        alert("Call request failed");
    });
}
</script>

<script src="assets/js/script.js"></script>
<?php include '../includes/footer.php'; ?>
