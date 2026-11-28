<?php
include 'config.php';
include 'includes/auth.php';
require_once __DIR__ . '/includes/csrf.php';
require_once __DIR__ . '/includes/radius_renew.php';
csrf_verify();
requireView('customers');
requireTab('renew');

/* SHOW ERRORS (important) */

$msg = "";
$error = "";

/* RENEW USER */
if (isset($_POST['renew'])) {
    requireEdit('customers');

    if (!isset($_POST['username'], $_POST['months'])) {
        $error = "Invalid request!";
    } else {

        /* Keep the raw value. Previously $_POST['username'] went straight
           into three SQL strings unescaped (SQL injection from any account
           with renew rights). Escape once, at each query boundary. */
        $username = trim((string)$_POST['username']);
        $u_esc    = $conn->real_escape_string($username);
        $months   = intval($_POST['months']);

        if ($username === '' || $months <= 0) {
            $error = "Invalid months!";
        } else {

            /* Get customer + plan */
            $q = $conn->query("
                SELECT 
                    c.username,
                    c.expiry,
                    c.plan_id,
                    p.name AS plan_name,
                    p.price,
                    p.validity
                FROM customers c
                JOIN plans p ON c.plan_id = p.id
                WHERE c.username = '$u_esc'
            ");

            if ($q === false || $q->num_rows == 0) {
                $error = "User not found!";
            } else {

                $row = $q->fetch_assoc();

                /* Calculate amount */
                $amount = $row['price'] * $months;

                /* Calculate expiry */
                $today = date('Y-m-d');
                $baseDate = ($row['expiry'] >= $today) ? $row['expiry'] : $today;
                $days = $row['validity'] * $months;

                $newExpiry = date('Y-m-d', strtotime("+$days days", strtotime($baseDate)));

                /* Update customer. blocked=0 matters: cron_block_expired sets
                   the flag on expiry, and a leftover 1 keeps the UI/reporting
                   showing the customer as blocked after they have paid. */
                $conn->query("
                    UPDATE customers 
                    SET expiry='$newExpiry', status='active', blocked=0
                    WHERE username='$u_esc'
                ");

                /* RADIUS write-through — this page used to change only
                   customers.expiry. A stale past radcheck Expiration then
                   hard-rejected the next login, and a hold's Auth-Type=Reject
                   was never removed. Both are handled by the shared helper. */
                $radius_state = radius_apply_renewal($conn, $username, $newExpiry);
                if (!$radius_state['ok']) {
                    error_log('quick_renew.php: RADIUS renewal write failed for '
                            . $username . ' — ' . ($radius_state['error'] ?? 'unknown'));
                }

                /* Insert invoice. invoices.plan_id is NOT NULL with no default,
                   so the old 4-column INSERT failed silently on MySQL 8 strict
                   mode — the page said "Renewal successful" but recorded no
                   sale at all. Write the full row and log any failure. */
                $plan_name_s = $conn->real_escape_string((string)($row['plan_name'] ?? ''));
                $plan_id     = (int)($row['plan_id'] ?? 0);
                $amount_d    = (float)$amount;
                $inv_admin   = $conn->real_escape_string((string)($_SESSION['username'] ?? 'admin'));
                $inv_ok      = $conn->query("
                    INSERT INTO invoices
                        (username, plan_id, plan_name, amount, months, expiry_date,
                         created_at, status, admin, payment_method, final_amount)
                    VALUES
                        ('$u_esc', $plan_id, '$plan_name_s', $amount_d, $months,
                         '$newExpiry', NOW(), 'paid', '$inv_admin', 'cash', $amount_d)
                ");
                $inv_id = $inv_ok ? (int)$conn->insert_id : 0;
                if (!$inv_ok) {
                    error_log('quick_renew.php: invoice insert failed for ' . $username
                            . ' — ' . $conn->error);
                }

                /* Force re-auth so the new pool/speed apply immediately —
                   same behaviour as renew.php and cashdesk/renew.php. Never
                   let a NAS timeout turn a paid renewal into an error. */
                try {
                    require_once __DIR__ . '/includes/session_kick.php';
                    $kick_detail = '';
                    pppoe_kick($conn, $username, $kick_detail);
                } catch (Throwable $e) {
                    error_log('quick_renew.php: session kick failed for '
                            . $username . ' — ' . $e->getMessage());
                }

                $msg = "Renewal successful! New expiry: $newExpiry";

                /* Notify the customer — same 'renew' event as Renew Customer.
                 * Pass the invoice id as period_key so a re-submit cannot spam
                 * the customer with duplicate receipts. */
                require_once __DIR__ . '/includes/notify.php';
                $nc = $conn->query("SELECT * FROM customers WHERE username='"
                        . $conn->real_escape_string($username) . "' LIMIT 1");
                if ($nc && ($nc_row = $nc->fetch_assoc())) {
                    $nc_row['plan_name'] = $row['plan_name'] ?? '';
                    notify_event('renew', $nc_row, [
                        'amount'     => number_format((float)$amount, 0),
                        'months'     => $months,
                        'invoice_id' => $inv_id,
                        'period_key' => $inv_id ? 'inv-' . $inv_id : 'qr-' . time(),
                    ]);
                }
            }
        }
    }
}

/* GET USERS */
$users = $conn->query("SELECT username FROM customers ORDER BY username ASC");

/* PAGE TITLE */
$page_title = "User Renewal";

include 'includes/header.php';
include 'includes/sidebar.php';
?>

<div class="main" role="main">

    <div class="topbar">
        <h1>User Renewal</h1>
    </div>

    <?php if ($msg) { ?>
        <div style="background:var(--ds-success);color:var(--ds-ink-inverse);padding:12px;border-radius:10px;margin-bottom:15px;">
            <?= $msg ?>
        </div>
    <?php } ?>

    <?php if ($error) { ?>
        <div style="background:var(--ds-danger);color:var(--ds-ink-inverse);padding:12px;border-radius:10px;margin-bottom:15px;">
            <?= $error ?>
        </div>
    <?php } ?>

    <div class="table-box">
        <h3>Renew User</h3>

        <form method="post">
            <table>
                <tr>
                    <td>User</td>
                    <td>
                        <select name="username" required>
                            <option value="">Select User</option>
                            <?php while ($u = $users->fetch_assoc()) { ?>
                                <option value="<?= $u['username'] ?>">
                                    <?= $u['username'] ?>
                                </option>
                            <?php } ?>
                        </select>
                    </td>
                </tr>

                <tr>
                    <td>Months</td>
                    <td>
                        <select name="months" required>
                            <option value="1">1 Month</option>
                            <option value="2">2 Months</option>
                            <option value="3">3 Months</option>
                            <option value="6">6 Months</option>
                            <option value="12">12 Months</option>
                        </select>
                    </td>
                </tr>

                <tr>
                    <td></td>
                    <td>
                        <button class="btn" name="renew">
                            Renew Now
                        </button>
                    </td>
                </tr>
            </table>
        <?php echo csrf_field(); ?>
</form>
    </div>

    <br>

    <div class="table-box">
        <h3>Renewal History</h3>

        <table>
            <tr>
                <th>ID</th>
                <th>User</th>
                <th>Amount</th>
                <th>Date</th>
            </tr>

            <?php
            $h = $conn->query("SELECT * FROM invoices ORDER BY id DESC");
            while ($i = $h->fetch_assoc()) {
            ?>
                <tr>
                    <td><?= $i['id'] ?></td>
                    <td><?= $i['username'] ?></td>
                    <td><?= $i['amount'] ?></td>
                    <td><?= $i['created_at'] ?></td>
                </tr>
            <?php } ?>
        </table>
    </div>

</div>

<?php include 'includes/footer.php'; ?>

