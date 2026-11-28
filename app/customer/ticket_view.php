<?php
$page_title = 'View Ticket';
include '../user-config.php';
require_once dirname(__DIR__) . '/includes/csrf.php';
csrf_verify();
include '../includes/customer.php';
include '../includes/user-header.php';

$cid = (int)$_SESSION['customer_id'];
$id  = (int)($_GET['id'] ?? 0);

$ticket = $conn->query("SELECT * FROM tickets WHERE id=$id AND customer_id=$cid")->fetch_assoc();
if (!$ticket) { echo '<div class="cp-alert ca-danger"><i class="fa fa-circle-exclamation"></i> Ticket not found.</div></main></body></html>'; exit; }

if (isset($_POST['reply'])) {
    $msg = $conn->real_escape_string(trim($_POST['message'] ?? ''));
    if ($msg) {
        $conn->query("INSERT INTO ticket_replies (ticket_id,sender,message) VALUES ($id,'Customer','$msg')");
        header("Location: ticket_view.php?id=$id"); exit;
    }
}

$replies = $conn->query("SELECT * FROM ticket_replies WHERE ticket_id=$id ORDER BY id ASC");

$sc = match($ticket['status']??'Open'){
    'Open'=>['cb-red','#dc2626'],'In Progress'=>['cb-amber','#92400e'],default=>['cb-gray','#64748b']};
$pc = match($ticket['priority']??'Medium'){
    'High'=>'cb-red','Low'=>'cb-green',default=>'cb-amber'};
?>
<div class="cp-page-header">
    <h2><i class="fa fa-ticket" style="color:var(--ds-brand);margin-right:8px;"></i><?= htmlspecialchars($ticket['subject']) ?></h2>
    <p>
        <span class="cp-badge <?= $sc[0] ?>" style="margin-right:6px;"><?= $ticket['status'] ?></span>
        <span class="cp-badge <?= $pc ?>" style="margin-right:6px;"><?= $ticket['priority'] ?></span>
        Opened <?= date('d M Y, H:i', strtotime($ticket['created_at'])) ?>
    </p>
</div>

<div style="max-width:680px;">

<!-- Original message -->
<div class="cp-card" style="margin-bottom:14px;">
    <div class="cp-card-head" style="border-left:4px solid <?= $sc[1] ?>;">
        <span><i class="fa fa-comment" style="color:<?= $sc[1] ?>;"></i> Original Message</span>
        <span style="font-size:12px;color:var(--text-muted);"><?= date('d M Y H:i', strtotime($ticket['created_at'])) ?></span>
    </div>
    <div style="padding:16px 18px;font-size:13.5px;color:var(--text-primary);line-height:1.7;">
        <?= nl2br(htmlspecialchars($ticket['message'])) ?>
    </div>
</div>

<!-- Replies -->
<?php if ($replies && $replies->num_rows > 0): ?>
<div class="cp-card" style="margin-bottom:14px;">
    <div class="cp-card-head"><span><i class="fa fa-comments" style="color:var(--ds-violet);"></i> Conversation</span></div>
    <div style="padding:16px 18px;display:flex;flex-direction:column;gap:12px;">
    <?php while ($r = $replies->fetch_assoc()):
        $is_cust = ($r['sender'] === 'Customer');
    ?>
    <div style="display:flex;flex-direction:column;align-items:<?= $is_cust?'flex-end':'flex-start' ?>;">
        <div style="display:flex;align-items:center;gap:6px;margin-bottom:4px;<?= $is_cust?'flex-direction:row-reverse':'' ?>">
            <div style="width:26px;height:26px;border-radius:50%;
                background:<?= $is_cust?'var(--ds-brand)':'var(--ds-success)' ?>;
                display:flex;align-items:center;justify-content:center;
                font-size:11px;font-weight:700;color:var(--ds-ink-inverse);">
                <?= $is_cust ? 'U' : 'S' ?>
            </div>
            <span style="font-size:11px;color:var(--text-muted);">
                <?= $is_cust ? 'You' : 'Support Team' ?>
                &nbsp;·&nbsp; <?= date('d M H:i', strtotime($r['created_at'])) ?>
            </span>
        </div>
        <div style="background:<?= $is_cust?'var(--ds-brand-soft)':'var(--bg-input)' ?>;
            color:<?= $is_cust?'var(--ds-brand-2)':'var(--text-primary)' ?>;
            border:1px solid <?= $is_cust?'var(--ds-brand-soft-line)':'var(--border)' ?>;
            padding:10px 14px;border-radius:<?= $is_cust?'12px 12px 3px 12px':'12px 12px 12px 3px' ?>;
            max-width:85%;font-size:13px;line-height:1.6;">
            <?= nl2br(htmlspecialchars($r['message'])) ?>
        </div>
    </div>
    <?php endwhile; ?>
    </div>
</div>
<?php endif; ?>

<!-- Reply form (only if not closed) -->
<?php if ($ticket['status'] !== 'Closed'): ?>
<div class="cp-card">
    <div class="cp-card-head" style="border-left:4px solid var(--ds-brand);">
        <span><i class="fa fa-reply" style="color:var(--ds-brand);"></i> Add Reply</span>
    </div>
    <form method="post" style="padding:16px 18px;">
        <div class="cp-form-group">
            <textarea name="message" class="cp-input" rows="4"
                placeholder="Type your reply..." required style="resize:vertical;"></textarea>
        </div>
        <div style="display:flex;gap:8px;">
            <button type="submit" name="reply" class="cp-btn cp-btn-primary">
                <i class="fa fa-paper-plane"></i> Send Reply
            </button>
            <a href="tickets.php" class="cp-btn cp-btn-gray"><i class="fa fa-arrow-left"></i> Back</a>
        </div>
    <?php echo csrf_field(); ?>
</form>
</div>
<?php else: ?>
<div class="cp-alert ca-info"><i class="fa fa-lock"></i> This ticket is closed. <a href="ticket_new.php">Open a new ticket</a> if you need further help.</div>
<?php endif; ?>

</div>
</main></body></html>
