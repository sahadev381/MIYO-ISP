<?php
include 'config.php';
include 'includes/auth.php';
requireModule('customers');
requireAdd('import');
$active = "import";
$page_title = "Import Customers";
require_once __DIR__ . '/includes/csrf.php';
csrf_verify();
include 'includes/header.php';
include 'includes/sidebar.php';
include 'includes/topbar.php';


require __DIR__ . '/vendor/autoload.php';

use PhpOffice\PhpSpreadsheet\IOFactory;

$msg = "";

if (isset($_POST['import'])) {

    if (!empty($_FILES['excel']['name'])) {

        $fileTmp = $_FILES['excel']['tmp_name'];

        try {
            $spreadsheet = IOFactory::load($fileTmp);
            $sheet = $spreadsheet->getActiveSheet();
            $rows = $sheet->toArray();

            $count = 0;

            /* The Simultaneous-Use policy is read once per import, not per
               row — the same rule user_add.php applies to a single new
               customer, so imported customers get the same RADIUS limit the
               settings page promises for everyone. */
            $sim_q = @$conn->query("SELECT config_value FROM system_config WHERE config_key='simultaneous_use' LIMIT 1");
            $sim   = ($sim_q && $sim_q->num_rows) ? max(1, (int)$sim_q->fetch_assoc()['config_value']) : 1;
            $sim_s = (string)$sim;

            foreach ($rows as $index => $row) {

                // Skip header
                if ($index == 0) continue;

                $name     = trim($row[0] ?? '');
                $username = trim($row[1] ?? '');
                $password = trim($row[2] ?? '');
                $phone    = trim($row[3] ?? '');
                $address  = trim($row[4] ?? '');
                $email    = trim($row[5] ?? '');
                $package  = trim($row[6] ?? '');
                $branch   = trim($row[7] ?? '');
                $register = trim($row[8] ?? '');
                $expiry   = trim($row[9] ?? '');
                $user_code = trim($row[10] ?? '');

                // ? FORMAT EXPIRY (ADD HERE)
                $expiryFormatted = $expiry ? date('d M Y H:i:s', strtotime($expiry)) : null;

                if ($register != '') {
                    $timestamp = strtotime($register);
                    $register = $timestamp ? date('Y-m-d H:i:s', $timestamp) : date('Y-m-d H:i:s');
                } else {
                    $register = date('Y-m-d H:i:s');
                }

                if ($username == '' || $password == '') continue;

                // Prevent duplicate users
                $chk = $conn->prepare("SELECT id FROM customers WHERE username=?");
                if ($chk) { $chk->bind_param('s', $username); $chk->execute(); $chkRes = $chk->get_result(); $chk->close(); }
                if ($chkRes && $chkRes->num_rows > 0) continue;

                // plan speed
                $planData = null;
                $ps = $conn->prepare("SELECT speed FROM plans WHERE id=?");
                if ($ps) { $ps->bind_param('i', $package); $ps->execute(); $planData = $ps->get_result()->fetch_assoc(); $ps->close(); }
                $speed = $planData['speed'] ?? '';

                $status = 'active';
                $blocked = 0;

                if ($user_code == '') {
                    $rc = $conn->query("SELECT IFNULL(MAX(user_code), 89999) + 1 AS next_code FROM customers");
                    $user_code = $rc->fetch_assoc()['next_code'];
                }

                $branch_i = (int)$branch; $package_i = (int)$package; $user_code_i = (int)$user_code;
                $stmt = $conn->prepare("INSERT INTO customers
                    (full_name, username, password, phone, address, email, plan_id, branch_id, created_at, expiry, status, blocked, user_code)
                    VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)");
                if ($stmt) {
                    $stmt->bind_param('ssssssiisssii',
                        $name, $username, $password, $phone, $address, $email,
                        $package_i, $branch_i, $register, $expiry, $status, $blocked, $user_code_i);
                    $stmt->execute();
                    $stmt->close();
                }

                // Insert into radcheck (Cleartext-Password)
                $stmt = $conn->prepare("INSERT INTO radcheck (username, attribute, op, value) VALUES (?, 'Cleartext-Password', ':=', ?)");
                if ($stmt) { $stmt->bind_param('ss', $username, $password); $stmt->execute(); $stmt->close(); }

                // Simultaneous-Use from the saved setting
                $stmt = $conn->prepare("INSERT INTO radcheck (username, attribute, op, value) VALUES (?, 'Simultaneous-Use', ':=', ?)");
                if ($stmt) { $stmt->bind_param('ss', $username, $sim_s); $stmt->execute(); $stmt->close(); }

                // INSERT EXPIRY INTO RADCHECK
                if ($expiryFormatted) {
                    $stmt = $conn->prepare("REPLACE INTO radcheck (username, attribute, op, value) VALUES (?, 'Expiration', ':=', ?)");
                    if ($stmt) { $stmt->bind_param('ss', $username, $expiryFormatted); $stmt->execute(); $stmt->close(); }
                }

                $stmt = $conn->prepare("INSERT INTO radreply (username, attribute, op, value) VALUES (?, 'Mikrotik-Rate-Limit', ':=', ?)");
                if ($stmt) { $stmt->bind_param('ss', $username, $speed); $stmt->execute(); $stmt->close(); }

                // assign plan group
                $pkg_str = (string)$package;
                $stmt = $conn->prepare("INSERT INTO radusergroup (username, groupname, priority) VALUES (?, ?, 1)");
                if ($stmt) { $stmt->bind_param('ss', $username, $pkg_str); $stmt->execute(); $stmt->close(); }

                $count++;
            }

            $msg = "<div class='alert alert-success'>
                        $count customers imported successfully!
                    </div>";

        } catch (Exception $e) {
            $msg = "<div class='alert alert-danger'>
                        Error: " . htmlspecialchars($e->getMessage()) . "
                    </div>";
        }
    } else {
        $msg = "<div class='alert alert-warning'>Please select an Excel file.</div>";
    }
}
?>
<!-- (UI form below unchanged) -->
<div class="main" role="main">
<div class="table-box">
    <h3>Import Customers (Excel)</h3>
<br><br>
<a href="download_template.php" class="btn" style="margin-bottom:10px;">
    <i class="fa fa-download"></i> Download Template
</a>
<br><br>
    <?= $msg ?>

    <form method="post" enctype="multipart/form-data">
        <input type="file" name="excel" accept=".xlsx,.xls,.csv" required>
        <br><br>
        <button type="submit" class="btn" name="import"> <i class="fa fa-upload"></i> Import</button>
    <?php echo csrf_field(); ?>
</form>
</div>
</div>
<?php include 'includes/footer.php'; ?>