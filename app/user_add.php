<?php

include 'config.php';
include 'includes/auth.php';
require_once __DIR__ . '/includes/csrf.php';
csrf_verify();
include 'includes/logger.php';
Logger::setDB($conn);

requireView('customers');
requireModule('customers');
requireAdd('customers');

$page_title = "Add Customer";
$active = "users";

/* Branch-aware plan & branch fetch */
$plans    = $conn->query("SELECT * FROM plans ORDER BY name");
$branches = $conn->query("SELECT * FROM branches WHERE status='active' ORDER BY name");

/* Customer types (only when the table exists — keeps older installs working) */
$has_ctype = $conn->query("SHOW TABLES LIKE 'customer_types'")->num_rows > 0;
/* Self-heal the column so the INSERT below can never fail on a stale schema. */
if ($has_ctype && $conn->query("SHOW COLUMNS FROM customers LIKE 'customer_type_id'")->num_rows === 0) {
    $conn->query("ALTER TABLE customers ADD COLUMN customer_type_id INT DEFAULT NULL");
}
$customer_types = [];
if ($has_ctype) {
    $r = $conn->query("SELECT id, name, color FROM customer_types WHERE status='active' ORDER BY sort_order, name");
    if ($r) while ($x = $r->fetch_assoc()) $customer_types[] = $x;
}

$msg = '';
$msg_type = '';

if (isset($_POST['add'])) {
    requireEdit('customers');

    $username   = trim($_POST['username']);
    $password   = trim($_POST['password']);
    $full_name  = trim($_POST['full_name']);
    $phone      = trim($_POST['phone']);
    $email      = trim($_POST['email']);
    $address    = trim($_POST['address']);
    $plan_id    = (int)$_POST['plan_id'];
    $expiry     = $_POST['expiry'] ?? date('Y-m-d', strtotime('+1 month'));
    $onu_serial      = trim($_POST['onu_serial'] ?? '');
    $vlan            = (int)($_POST['vlan'] ?? 0);
    $conn_type       = in_array($_POST['connection_type']??'pppoe',['pppoe','static']) ? $_POST['connection_type'] : 'pppoe';
    $static_ip_val   = trim($_POST['static_ip'] ?? '');
    $router_nas_id   = ($_POST['router_nas_id']??0) ? (int)$_POST['router_nas_id'] : null;

    /* Branch: non-superadmin forced to own branch.
       branch_id is INT NOT NULL with no DEFAULT under STRICT_TRANS_TABLES, so a
       NULL bind aborts the INSERT — fail with a readable message instead. */
    if (isSuperAdmin()) {
        $branch_id = (int)($_POST['branch_id'] ?? 0);
        if ($branch_id <= 0) {
            $msg = "Please select a branch — it is required for every customer.";
            $msg_type = 'danger';
            goto SHOW_FORM;
        }
    } else {
        $branch_id = (int)$_SESSION['branch_id'];
        if ($branch_id <= 0) {
            $msg = "Your account has no branch assigned; ask an administrator to set one.";
            $msg_type = 'danger';
            goto SHOW_FORM;
        }
    }

    /* Customer type (optional) */
    $customer_type_id = ($_POST['customer_type_id'] ?? '') !== '' ? (int)$_POST['customer_type_id'] : null;
    if ($customer_type_id !== null && $customer_type_id <= 0) $customer_type_id = null;

    $plan = $conn->query("SELECT * FROM plans WHERE id=$plan_id")->fetch_assoc();
    if (!$plan) { $msg = "Invalid plan selected."; $msg_type = 'danger'; goto SHOW_FORM; }

    $plan_name = $plan['name'];
    $speed     = $plan['speed'];
    $wifi_ssid = "ISP_$username";
    $wifi_password = substr(md5($username . time()), 0, 10);

    $result = $conn->query("SELECT IFNULL(MAX(user_code), 89999) + 1 AS next_code FROM customers");
    $user_code = $result->fetch_assoc()['next_code'];

    $conn->begin_transaction();
    try {
        /* RADIUS — speed limit (prepared statement) */
        $stmt_speed = $conn->prepare("INSERT INTO radreply (username, attribute, op, value) VALUES (?, 'Mikrotik-Rate-Limit', ':=', ?)");
        $stmt_speed->bind_param("ss", $username, $speed);
        $stmt_speed->execute();

        if ($conn_type === 'static') {
            /* Static users: no PPPoE password, bind by IP instead */
            if ($static_ip_val) {
                $stmt_ip = $conn->prepare("INSERT INTO radreply (username, attribute, op, value) VALUES (?, 'Framed-IP-Address', ':=', ?)");
                $stmt_ip->bind_param("ss", $username, $static_ip_val);
                $stmt_ip->execute();
            }
            /* No Cleartext-Password, no Simultaneous-Use for static */
        } else {
            /* PPPoE users: standard auth */
            $stmt = $conn->prepare("INSERT INTO radcheck (username, attribute, op, value) VALUES (?, 'Cleartext-Password', ':=', ?)");
            $stmt->bind_param("ss", $username, $password);
            $stmt->execute();
            /* Simultaneous-Use follows the saved setting (Settings → System
               Configuration). The save there writes the attribute for every
               existing PPPoE user; this page used to skip it, so customers
               added AFTER the last save silently had no limit while everyone
               else did. FreeRADIUS enforces the attribute (session { sql }
               with a simul_count_query), and cron_clear_stale_sessions.php
               runs every minute so a stale radacct row cannot lock a
               reconnecting customer out. */
            $sim_q = @$conn->query("SELECT config_value FROM system_config WHERE config_key='simultaneous_use' LIMIT 1");
            $sim   = ($sim_q && $sim_q->num_rows) ? max(1, (int)$sim_q->fetch_assoc()['config_value']) : 1;
            $sim_s = (string)$sim;
            $stmt = $conn->prepare("INSERT INTO radcheck (username, attribute, op, value) VALUES (?, 'Simultaneous-Use', ':=', ?)");
            $stmt->bind_param("ss", $username, $sim_s);
            $stmt->execute();
        }
        $stmt = $conn->prepare("INSERT INTO radusergroup (username, groupname, priority) VALUES (?, ?, 1)");
        $stmt->bind_param("ss", $username, $plan_name);
        $stmt->execute();

        /* Customer — use prepared statement */
        $hashed        = password_hash($password, PASSWORD_DEFAULT);
        $stmt_cust = $conn->prepare("
            INSERT INTO customers
                (username, password, full_name, phone, email, address, plan_id, branch_id, customer_type_id,
                 expiry, status, onu_serial, vlan, wifi_ssid, wifi_password, user_code,
                 connection_type, static_ip, router_nas_id)
            VALUES
                (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'active', ?, ?, ?, ?, ?, ?, ?, ?)
        ");
        /* 18 placeholders / 18 vars — type string must be exactly 18 chars:
           user s, pass s, name s, phone s, email s, addr s, plan i, branch i, ctype i,
           expiry s, onu s, vlan i, ssid s, wifipass s, code i, type s, staticip s, nas i */
        $stmt_cust->bind_param(
            "ssssssiiissississi",
            $username, $hashed, $full_name, $phone, $email, $address,
            $plan_id, $branch_id, $customer_type_id, $expiry,
            $onu_serial, $vlan, $wifi_ssid, $wifi_password, $user_code,
            $conn_type, $static_ip_val, $router_nas_id
        );
        if ($stmt_cust->execute() === false) {
            throw new Exception("Could not save customer: " . $stmt_cust->error);
        }

        Logger::activity($_SESSION['user_id'] ?? 0, $_SESSION['username'] ?? 'Unknown', "Customer", "CREATE", $username, "Added customer $username");

        $conn->commit();

        /* ── Welcome notification (Settings → Notifications) ──
           After the commit, so a customer only ever gets greeted for an account
           that really exists. notify_event() returns immediately when the
           feature is off, and swallows its own network errors. */
        require_once __DIR__ . '/includes/notify.php';
        $plan_name = '';
        if ($plan_id) {
            $pr = $conn->query("SELECT name FROM plans WHERE id=" . (int)$plan_id . " LIMIT 1");
            if ($pr && ($prow = $pr->fetch_assoc())) $plan_name = $prow['name'];
        }
        notify_event('welcome', [
            'id'        => $conn->insert_id,
            'username'  => $username,
            'full_name' => $full_name,
            'phone'     => $phone,
            'email'     => $email,
            'expiry'    => $expiry,
            'plan_name' => $plan_name,
        ]);

        /* ── NAS restriction via radcheck NAS-IP-Address ── */
        if ($router_nas_id) {
            $nas_row = $conn->query("SELECT nasname,ip_address FROM nas WHERE id=$router_nas_id LIMIT 1")->fetch_assoc();
            $nas_ip  = $nas_row['ip_address'] ?: $nas_row['nasname'];
            if ($nas_ip) {
                $stmt_nas = $conn->prepare("INSERT INTO radcheck (username,attribute,op,value) VALUES (?, 'NAS-IP-Address', '==', ?)");
                $stmt_nas->bind_param("ss", $username, $nas_ip);
                $stmt_nas->execute();
            }
        }

        /* ── Static users: add to MikroTik whitelist ── */
        if ($conn_type === 'static' && $static_ip_val) {
            require_once 'includes/mikrotik_static.php';
            mikrotik_whitelist_add($conn, $username, $static_ip_val);
        }

        header("Location: users.php?msg=added");
        exit;
    } catch (\Throwable $e) {
        $conn->rollback();
        $msg = "Error: " . $e->getMessage();
        $msg_type = 'danger';
    }
}

SHOW_FORM:
include 'includes/header.php';
include 'includes/sidebar.php';
include 'includes/topbar.php';
?>

<div class="main" role="main">
<div class="form-page">

<?php if ($msg): ?>
<div class="alert alert-<?= $msg_type ?>" style="margin-bottom:20px;">
    <i class="fa fa-<?= $msg_type === 'danger' ? 'circle-exclamation' : 'check-circle' ?>"></i>
    <?= htmlspecialchars($msg) ?>
</div>
<?php endif; ?>

<!-- Page Header -->
<div class="form-page-header">
    <div>
        <h2><i class="fa fa-user-plus"></i> Add New Customer</h2>
        <p style="color:var(--text-muted);margin:4px 0 0;">Create a new PPPoE/radius customer account</p>
    </div>
    <a href="users.php" class="btn btn-secondary"><i class="fa fa-arrow-left"></i> Back to List</a>
</div>

<form method="post" class="styled-form">

<!-- Section: Account -->
<div class="form-card">
    <div class="form-card-header">
        <i class="fa fa-key" style="color:var(--ds-accent);"></i> Account Credentials
    </div>
    <div class="form-grid">
        <div class="form-field">
            <label><i class="fa fa-user"></i> Username <span class="req">*</span></label>
            <input type="text" name="username" class="finput" required placeholder="ppp_username" autocomplete="off">
            <small>This will be the PPPoE login username</small>
        </div>
        <div class="form-field">
            <label><i class="fa fa-lock"></i> Password <span class="req">*</span></label>
            <div class="pass-wrap">
                <input type="password" name="password" id="addPass" class="finput" required placeholder="••••••••" autocomplete="new-password">
                <button type="button" class="pass-eye" onclick="togglePass('addPass',this)"><i class="fa fa-eye"></i></button>
            </div>
        </div>
    </div>
</div>

<!-- Section: Personal Info -->
<div class="form-card">
    <div class="form-card-header">
        <i class="fa fa-id-card" style="color:var(--ds-success);"></i> Personal Information
    </div>
    <div class="form-grid">
        <div class="form-field">
            <label><i class="fa fa-person"></i> Full Name <span class="req">*</span></label>
            <input type="text" name="full_name" class="finput" required placeholder="Customer Full Name">
        </div>
        <div class="form-field">
            <label><i class="fa fa-phone"></i> Phone Number</label>
            <input type="text" name="phone" class="finput" placeholder="98XXXXXXXX">
        </div>
        <div class="form-field">
            <label><i class="fa fa-envelope"></i> Email Address</label>
            <input type="email" name="email" class="finput" placeholder="customer@email.com">
        </div>
        <div class="form-field">
            <label><i class="fa fa-location-dot"></i> Address</label>
            <input type="text" name="address" class="finput" placeholder="Street, City">
        </div>
    </div>
</div>

<!-- Section: Service -->
<div class="form-card">
    <div class="form-card-header">
        <i class="fa fa-wifi" style="color:var(--ds-warning);"></i> Service Settings
    </div>
    <div class="form-grid">
        <div class="form-field">
            <label><i class="fa fa-list-check"></i> Plan <span class="req">*</span></label>
            <select name="plan_id" class="finput" required>
                <option value="">— Select Plan —</option>
                <?php while ($p = $plans->fetch_assoc()): ?>
                <option value="<?= $p['id'] ?>"><?= htmlspecialchars($p['name']) ?> &nbsp;(<?= htmlspecialchars($p['speed']) ?>)</option>
                <?php endwhile; ?>
            </select>
        </div>
        <div class="form-field">
            <label><i class="fa fa-calendar-days"></i> Expiry Date <span class="req">*</span></label>
            <input type="date" name="expiry" class="finput" value="<?= date('Y-m-d', strtotime('+1 month')) ?>" required>
        </div>
        <?php if (isSuperAdmin()): ?>
        <div class="form-field">
            <label><i class="fa fa-sitemap"></i> Branch <span class="req">*</span></label>
            <select name="branch_id" class="finput" required>
                <option value="">— Select Branch —</option>
                <?php while ($b = $branches->fetch_assoc()): ?>
                <option value="<?= $b['id'] ?>"><?= htmlspecialchars($b['name']) ?></option>
                <?php endwhile; ?>
            </select>
        </div>
        <?php else: ?>
        <input type="hidden" name="branch_id" value="<?= (int)$_SESSION['branch_id'] ?>">
        <?php endif; ?>
        <?php if ($has_ctype): ?>
        <div class="form-field">
            <label><i class="fa fa-tags"></i> Customer Type</label>
            <select name="customer_type_id" class="finput">
                <option value="">— Not set —</option>
                <?php foreach ($customer_types as $ct): ?>
                <option value="<?= (int)$ct['id'] ?>" <?= (string)($_POST['customer_type_id'] ?? '') === (string)$ct['id'] ? 'selected' : '' ?>>
                    <?= htmlspecialchars($ct['name']) ?>
                </option>
                <?php endforeach; ?>
            </select>
        </div>
        <?php endif; ?>
        <div class="form-field">
            <label><i class="fa fa-barcode"></i> ONU Serial Number</label>
            <input type="text" name="onu_serial" class="finput" placeholder="Leave blank if none">
        </div>
        <div class="form-field">
            <label><i class="fa fa-network-wired"></i> VLAN ID</label>
            <input type="number" name="vlan" class="finput" value="0" min="0">
        </div>
    </div>
</div>

<!-- Section: Connection Type -->
<div class="form-card">
    <div class="form-card-header">
        <i class="fa fa-plug" style="color:var(--ds-violet);"></i> Connection Type
    </div>
    <div class="form-grid">
        <div class="form-field">
            <label><i class="fa fa-plug"></i> Connection Type <span class="req">*</span></label>
            <select name="connection_type" class="finput" id="addConnType" onchange="toggleStaticAdd(this.value)">
                <option value="pppoe">PPPoE (Dial-up Auth)</option>
                <option value="static">Static IP (No PPPoE)</option>
            </select>
            <small>PPPoE = username/password dial-up. Static = fixed IP routing, no auth needed.</small>
        </div>
        <div class="form-field" id="add_static_ip_wrap" style="display:none;">
            <label><i class="fa fa-globe"></i> Static IP Address</label>
            <input type="text" name="static_ip" class="finput" placeholder="e.g. 192.168.10.50">
            <small>Fixed IP assigned to this customer on the router</small>
        </div>
        <div class="form-field" id="add_router_nas_wrap" style="display:none;">
            <label><i class="fa fa-server"></i> Router / NAS</label>
            <select name="router_nas_id" class="finput">
                <option value="">— Any / All NAS (no restriction) —</option>
                <?php
                $nas_opts = $conn->query("SELECT id, shortname, ip_address FROM nas WHERE status=1 ORDER BY shortname");
                if ($nas_opts) while ($n = $nas_opts->fetch_assoc()):
                ?>
                <option value="<?= $n['id'] ?>"><?= htmlspecialchars($n['shortname']) ?> (<?= htmlspecialchars($n['ip_address']) ?>)</option>
                <?php endwhile; ?>
            </select>
            <small>Leave blank to allow from any router. Select specific router to restrict.</small>
        </div>
    </div>
</div>

<!-- Submit -->
<div class="form-actions">
    <button type="submit" name="add" class="btn btn-primary btn-lg">
        <i class="fa fa-user-plus"></i> Add Customer
    </button>
    <a href="users.php" class="btn btn-secondary btn-lg">
        <i class="fa fa-xmark"></i> Cancel
    </a>
</div>

<?php echo csrf_field(); ?>
</form>
</div>
</div>

<?php include 'includes/footer.php'; ?>
<script>
function toggleStaticAdd(val) {
    var show = val === 'static';
    document.getElementById('add_static_ip_wrap').style.display   = show ? 'block' : 'none';
    document.getElementById('add_router_nas_wrap').style.display   = show ? 'block' : 'none';
}

function togglePass(id, btn) {
    const f = document.getElementById(id);
    f.type = f.type === 'password' ? 'text' : 'password';
    btn.innerHTML = f.type === 'password' ? '<i class="fa fa-eye"></i>' : '<i class="fa fa-eye-slash"></i>';
}
</script>
