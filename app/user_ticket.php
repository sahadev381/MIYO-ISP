<?php
require_once 'config.php';
require_once 'includes/auth.php';
require_once __DIR__ . '/includes/csrf.php';
require_once __DIR__ . '/includes/notify.php';
csrf_verify();
requireView('tickets');

$username = $_GET['user'] ?? '';
if (!$username) die('No user specified');

$username_safe = $conn->real_escape_string($username);

/* Fetch the whole row: the notifier needs username / phone / email / expiry,
   and tickets.branch_id comes from the customer record. */
$customer = $conn->query("
    SELECT *
    FROM customers
    WHERE username='$username_safe'
    LIMIT 1
")->fetch_assoc();

if (!$customer) die('User not found');

$customer_id = (int)$customer['id'];

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['create_ticket'])) {

    $subject  = trim((string)($_POST['subject'] ?? ''));
    $message  = trim((string)($_POST['message'] ?? ''));
    $priority = in_array($_POST['priority'] ?? '', ['Low', 'Medium', 'High'], true)
              ? $_POST['priority'] : 'Medium';

    /* tickets.branch_id is NOT NULL with no default and MySQL runs under
       STRICT_TRANS_TABLES, so a missing branch made the insert fail. Use the
       customer's branch, falling back to the admin's own. */
    $branch_id = (int)($customer['branch_id'] ?? 0);
    if (!$branch_id) $branch_id = (int)($_SESSION['branch_id'] ?? 0);

    $ticket_id = 0;
    $error     = '';

    if ($subject === '' || $message === '') {
        $error = 'Subject and message are both required.';
    } elseif (!$branch_id) {
        $error = 'This customer has no branch assigned, so the ticket cannot be saved.';
    } else {
        $stmt = $conn->prepare("
            INSERT INTO tickets (customer_id, branch_id, subject, message, priority, status, created_at)
            VALUES (?, ?, ?, ?, ?, 'Open', NOW())
        ");
        if ($stmt === false) {
            $error = 'Could not prepare the ticket insert: ' . $conn->error;
        } else {
            /* 5 placeholders / 5 vars: customer i, branch i, subject s, message s, priority s */
            $stmt->bind_param('iisss', $customer_id, $branch_id, $subject, $message, $priority);
            if ($stmt->execute() === false) {
                $error = 'Could not save the ticket: ' . $stmt->error;
            } else {
                $ticket_id = (int)$conn->insert_id;
            }
            $stmt->close();
        }
    }

    /* Notify the customer. This file previously skipped this entirely, which
       is why creating a ticket here never sent an email or SMS. */
    $notice = '';
    if ($ticket_id) {
        $res  = notify_event('ticket', $customer, [
            'ticket_id'      => $ticket_id,
            'ticket_subject' => $subject,
        ]);
        $sent = (int)($res['sent'] ?? 0);
        $fail = (int)($res['failed'] ?? 0);
        $skip = (int)($res['skipped'] ?? 0);

        $why = [];
        foreach (($res['results'] ?? []) as $r) {
            if (!empty($r['detail'])) $why[] = $r['detail'];
        }
        $why_txt = $why ? ': ' . implode('; ', array_slice($why, 0, 2)) : '';

        if ($sent > 0) {
            $notice = "Customer notified{$why_txt}";
        } elseif ($fail > 0) {
            $notice = "Notification FAILED{$why_txt}";
        } elseif ($skip > 0) {
            $notice = "Notification skipped{$why_txt}";
        }
    }

    $msg = $ticket_id
         ? "Ticket #{$ticket_id} created." . ($notice ? "\n" . $notice : '')
         : "Could not create the ticket.\n{$error}";

    echo '<script>alert(' . json_encode($msg) . ');'
       . ($ticket_id
            ? "window.location='user_view.php?user=" . rawurlencode($customer['username']) . "&tab=ticket';"
            : '')
       . '</script>';
    exit;
}

$page_title = "Tickets - {$customer['username']}";
$active = "users";
?>
<?php if (isset($_GET['success'])): ?>
    <div class="alert alert-success" style="margin-bottom:15px;">
        Ticket created successfully!
    </div>
<?php endif; ?>

<div class="edit-container">
    <h2>Tickets for <?= htmlspecialchars($customer['username']) ?> (<?= htmlspecialchars($customer['full_name']) ?>)</h2>

<div style="margin-bottom:15px;">
    <a href="user_view.php?user=<?= $customer['username'] ?>&tab=ticket&action=add"
       class="btn-submit" style="padding:8px 15px;">
        + Add Ticket
    </a>
</div>

<?php
$action = $_GET['action'] ?? '';
?>

<?php if ($action === 'add'): ?>

<div class="card" style="padding:20px; margin-bottom:20px; background:#f9fafb;">
    <h3>Create Ticket</h3>

    <form method="POST">

        <div style="margin-bottom:10px;">
            <label>Subject</label><br>
            <input type="text" name="subject" required style="width:100%; padding:8px;">
        </div>

        <div style="margin-bottom:10px;">
            <label>Priority</label><br>
            <select name="priority" style="width:100%; padding:8px;">
                <option>Low</option>
                <option>Medium</option>
                <option>High</option>
            </select>
        </div>

        <div style="margin-bottom:10px;">
            <label>Message</label><br>
            <textarea name="message" required style="width:100%; padding:8px;"></textarea>
        </div>

        <button type="submit" name="create_ticket" class="btn-submit">
            Save Ticket
        </button>

        <a href="user_view.php?user=<?= $customer['username'] ?>&tab=ticket" 
           style="margin-left:10px;">Cancel</a>

    <?php echo csrf_field(); ?>
</form>
</div>

<?php endif; ?>

    <?php
    // Fetch tickets for this customer
    $tickets_res = $conn->query("
        SELECT id, subject, status, priority, created_at
        FROM tickets
        WHERE customer_id = $customer_id
        ORDER BY created_at DESC
    ");

    if ($tickets_res->num_rows === 0) {
        echo "<div class='alert alert-info'>No tickets found for this user.</div>";
    } else {
        echo "<table class='table' style='width:100%; border-collapse: collapse; margin-top:20px;'>";
        echo "<thead style='background:#f1f5f9;'><tr>
                <th style='padding:10px; border:1px solid #e2e8f0;'>ID</th>
                <th style='padding:10px; border:1px solid #e2e8f0;'>Subject</th>
                <th style='padding:10px; border:1px solid #e2e8f0;'>Priority</th>
                <th style='padding:10px; border:1px solid #e2e8f0;'>Status</th>
                <th style='padding:10px; border:1px solid #e2e8f0;'>Created</th>
                <th style='padding:10px; border:1px solid #e2e8f0;'>Action</th>
              </tr></thead><tbody>";

        while ($t = $tickets_res->fetch_assoc()) {
            $status_color = match($t['status']) {
                'Open' => '#16a34a',
                'In Progress' => '#facc15',
                'Closed' => '#ef4444',
                default => '#000'
            };
            $priority_color = match($t['priority']) {
                'Low' => '#2563eb',
                'Medium' => '#f59e0b',
                'High' => '#dc2626',
                default => '#000'
            };

            echo "<tr>
                    <td style='padding:10px; border:1px solid #e2e8f0;'>{$t['id']}</td>
                    <td style='padding:10px; border:1px solid #e2e8f0;'>{$t['subject']}</td>
                    <td style='padding:10px; border:1px solid #e2e8f0; color:$priority_color;'>{$t['priority']}</td>
                    <td style='padding:10px; border:1px solid #e2e8f0; color:$status_color;'>{$t['status']}</td>
                    <td style='padding:10px; border:1px solid #e2e8f0;'>{$t['created_at']}</td>
                    <td style='padding:10px; border:1px solid #e2e8f0;'>
                        <a href='ticket_view.php?id={$t['id']}' class='btn-submit' style='padding:5px 10px; font-size:12px;'>View</a>
                    </td>
                  </tr>";
        }

        echo "</tbody></table>";
    }
    ?>
</div>

<style>
.edit-container { margin:0 auto; }
.table th, .table td { text-align:left; }
.btn-submit { background:#3b82f6; color:#fff; border:none; border-radius:5px; text-decoration:none; }
.btn-submit:hover { background:#2563eb; }
.alert-info { background:#bfdbfe; color:#1e3a8a; padding:15px; border-radius:10px; margin-top:20px; }
</style>
