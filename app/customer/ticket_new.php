<?php
$page_title = 'New Support Ticket';
include '../user-config.php';
require_once dirname(__DIR__) . '/includes/csrf.php';
csrf_verify();
include '../includes/customer.php';
include '../includes/user-header.php';

$cid = (int)$_SESSION['customer_id'];
$error = ''; $success = '';

if (isset($_POST['submit'])) {
    $subject  = $conn->real_escape_string(trim($_POST['subject']  ?? ''));
    $message  = $conn->real_escape_string(trim($_POST['message']  ?? ''));
    $priority = in_array($_POST['priority']??'',['Low','Medium','High']) ? $_POST['priority'] : 'Medium';

    if (!$subject || !$message) {
        $error = 'Subject and message are required.';
    } else {
        $br = $conn->query("SELECT branch_id FROM customers WHERE id=$cid LIMIT 1")->fetch_assoc();
        $branch_id = (int)($br['branch_id'] ?? 0);
        $stmt = $conn->prepare("INSERT INTO tickets (customer_id,subject,message,priority,branch_id,status) VALUES (?,?,?,?,?,'Open')");
        $stmt->bind_param("isssi", $cid, $subject, $message, $priority, $branch_id);
        if ($stmt->execute()) {
            $ticket_id = (int)$conn->insert_id;

            /* ── Confirmation notification ──────────────────────────────────
               When STAFF open a ticket for a customer, the 'ticket' event
               tells that customer it was created. When the customer opens
               one here, nothing was sent — they submitted the form and got
               silence until somebody answered. Fire the same event so the
               customer gets the email/SMS confirmation the staff-side flow
               produces. The ticket id is the de-dup key, so even if this
               somehow ran twice the customer gets one message. A dead SMS
               gateway must never lose a created ticket: notify_event()
               records failures instead of raising, and this is wrapped
               anyway. */
            try {
                require_once dirname(__DIR__) . '/includes/notify.php';
                if (function_exists('notify_event')) {
                    $nc = $conn->prepare(
                        "SELECT c.*, p.name AS plan_name
                           FROM customers c
                           LEFT JOIN plans p ON p.id = c.plan_id
                          WHERE c.id = ? LIMIT 1"
                    );
                    if ($nc) {
                        $nc->bind_param('i', $cid);
                        $nc->execute();
                        $notify_cust = $nc->get_result()->fetch_assoc();
                        $nc->close();
                        if ($notify_cust) {
                            notify_event('ticket', $notify_cust, [
                                'ticket_id'      => $ticket_id,
                                'ticket_subject' => $subject,
                                'period_key'     => 'ticket-' . $ticket_id,
                            ]);
                        }
                    }
                }
            } catch (Throwable $ne) {
                error_log('customer/ticket_new.php: notify_event failed — ' . $ne->getMessage());
            }

            header("Location: tickets.php?created=1"); exit;
        } else {
            $error = 'Failed to create ticket. Please try again.';
        }
    }
}
?>
<div class="cp-page-header">
    <h2><i class="fa fa-plus-circle" style="color:var(--ds-brand);margin-right:8px;"></i>New Support Ticket</h2>
    <p>Describe your issue and we'll get back to you as soon as possible</p>
</div>

<?php if ($error): ?><div class="cp-alert ca-danger"><i class="fa fa-circle-exclamation"></i> <?= htmlspecialchars($error) ?></div><?php endif; ?>

<div style="max-width:640px;">
<div class="cp-card">
    <div class="cp-card-head" style="border-left:4px solid var(--ds-brand);">
        <span><i class="fa fa-ticket" style="color:var(--ds-brand);"></i> Ticket Details</span>
    </div>
    <form method="post" style="padding:18px;">
        <div class="cp-form-group">
            <label class="cp-label"><i class="fa fa-heading" style="margin-right:4px;"></i> Subject <span style="color:var(--ds-danger);">*</span></label>
            <input type="text" name="subject" class="cp-input" value="<?= htmlspecialchars($_POST['subject'] ?? '') ?>" placeholder="Brief description of your issue" required>
        </div>
        <div class="cp-form-group">
            <label class="cp-label"><i class="fa fa-flag" style="margin-right:4px;"></i> Priority</label>
            <div style="display:flex;gap:8px;flex-wrap:wrap;">
                <?php foreach (['Low'=>['cb-green','#16a34a'],'Medium'=>['cb-amber','#92400e'],'High'=>['cb-red','#dc2626']] as $p=>[$cls,$col]): ?>
                <label style="display:flex;align-items:center;gap:5px;cursor:pointer;padding:6px 12px;border-radius:8px;border:1.5px solid var(--border);font-size:12.5px;font-weight:500;transition:all .15s;">
                    <input type="radio" name="priority" value="<?= $p ?>" <?= (($_POST['priority']??'Medium')===$p)?'checked':'' ?> style="display:none;"
                        onchange="document.querySelectorAll('.prio-lbl').forEach(e=>e.style.background='');this.parentElement.style.background='rgba(37,99,235,0.08)';this.parentElement.style.borderColor='#2563eb';">
                    <span class="cp-badge <?= $cls ?>" style="pointer-events:none;"><?= $p ?></span>
                </label>
                <?php endforeach; ?>
            </div>
        </div>
        <div class="cp-form-group">
            <label class="cp-label"><i class="fa fa-align-left" style="margin-right:4px;"></i> Message <span style="color:var(--ds-danger);">*</span></label>
            <textarea name="message" class="cp-input" rows="6" placeholder="Describe your issue in detail..." required style="resize:vertical;"><?= htmlspecialchars($_POST['message'] ?? '') ?></textarea>
        </div>
        <div style="display:flex;gap:10px;">
            <button type="submit" name="submit" class="cp-btn cp-btn-primary">
                <i class="fa fa-paper-plane"></i> Submit Ticket
            </button>
            <a href="tickets.php" class="cp-btn cp-btn-gray"><i class="fa fa-xmark"></i> Cancel</a>
        </div>
    <?php echo csrf_field(); ?>
</form>
</div>
</div>

</main></body></html>
