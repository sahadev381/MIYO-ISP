<?php

require_once 'config.php';
require_once 'includes/auth.php';
requireModule('customers');
requireEdit('customers');
require_once __DIR__ . '/includes/csrf.php';
csrf_verify();

$page_title = "Edit Customer";
$active = "users";

/* =========================
   HELPER: SEND TO GENIEACS
========================= */
function sendToACS($deviceId, $data) {
    $ch = curl_init("http://127.0.0.1:7558/devices/$deviceId/tasks");
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type: application/json']);
    curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($data));
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_exec($ch);
    curl_close($ch);
}

/* =========================
   FETCH USER
========================= */
$username = $_GET['user'] ?? '';
if (!$username) die("No user specified.");

$stmt = $conn->prepare("SELECT * FROM customers WHERE username=? LIMIT 1");
$stmt->bind_param("s", $username);
$stmt->execute();
$result = $stmt->get_result();
if ($result->num_rows === 0) die("User not found.");

$user = $result->fetch_assoc();

// Fetch current cleartext password from radcheck (prepared statement)
$stmt_rad = $conn->prepare("SELECT value FROM radcheck WHERE username=? AND attribute='Cleartext-Password' LIMIT 1");
$stmt_rad->bind_param("s", $username);
$stmt_rad->execute();
$rad_pass_res = $stmt_rad->get_result();
$current_rad_pass = ($rad_pass_res && $rad_pass_res->num_rows > 0) ? $rad_pass_res->fetch_assoc()['value'] : 'N/A';

/* =========================
   FETCH PLANS & BRANCHES
========================= */
$plans_list = $conn->query("SELECT * FROM plans")->fetch_all(MYSQLI_ASSOC);
$branches_list = $conn->query("SELECT * FROM branches WHERE status='active'")->fetch_all(MYSQLI_ASSOC);

/* Customer types — include the customer's own type even if it is inactive,
   otherwise the select would silently drop their current value. */
$has_ctype = $conn->query("SHOW TABLES LIKE 'customer_types'")->num_rows > 0;
if ($has_ctype && $conn->query("SHOW COLUMNS FROM customers LIKE 'customer_type_id'")->num_rows === 0) {
    $conn->query("ALTER TABLE customers ADD COLUMN customer_type_id INT DEFAULT NULL");
}
$customer_types = [];
if ($has_ctype) {
    $r = $conn->query("SELECT id, name, color, status FROM customer_types
                       WHERE status='active'
                          OR id = " . (int)($user['customer_type_id'] ?? 0) . "
                       ORDER BY sort_order, name");
    if ($r) while ($x = $r->fetch_assoc()) $customer_types[] = $x;
}

/* =========================
   HANDLE FORM SUBMIT
========================= */
$msg = '';
$msg_type = '';

//if (isset($_POST['save_user'])) {
if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $username_new = trim($_POST['username']);
    $full_name    = trim($_POST['full_name']);
    $phone        = trim($_POST['phone']);
    $address      = trim($_POST['address']);

    /* email — only overwrite when the field was actually submitted.
       A partial POST (or a client that omits the input) must not wipe data. */
    $email = array_key_exists('email', $_POST)
        ? trim($_POST['email'])
        : (string)($user['email'] ?? '');

    /* Expiry is intentionally NOT editable here — it is driven by Renew /
       invoices. Leaving it out of the UPDATE makes the page structurally
       incapable of changing it, even if a crafted POST sends expiry=... */
    $latitude     = !empty($_POST['latitude']) ? $_POST['latitude'] : NULL;
    $longitude    = !empty($_POST['longitude']) ? $_POST['longitude'] : NULL;
    $plan_id      = $_POST['plan_id'] ?: null;
    /* branch_id is INT NOT NULL with no DEFAULT, and the server runs
       STRICT_TRANS_TABLES — binding NULL aborts the whole UPDATE with
       "Column 'branch_id' cannot be null", so one blank dropdown killed the
       entire save. Resolve to a real branch: posted value -> the customer's
       current branch -> the operator's own branch. Never NULL. */
    $posted_branch = isset($_POST['branch_id']) ? (int)$_POST['branch_id'] : 0;
    if ($posted_branch > 0) {
        $branch_id = $posted_branch;
    } elseif ((int)($user['branch_id'] ?? 0) > 0) {
        $branch_id = (int)$user['branch_id'];
    } else {
        $branch_id = (int)($_SESSION['branch_id'] ?? 0);
    }
    if ($branch_id <= 0) {
        /* Unreachable in practice (branch_id is NOT NULL and never 0), but keep
           a backstop; it is raised inside the transaction below so the page
           shows the normal red error instead of a fatal. */
        $branch_guard_error = true;
    } else {
        $branch_guard_error = false;
    }

    /* Customer type — keep the stored value when the field was not submitted,
       so a partial POST can never wipe it. */
    if (array_key_exists('customer_type_id', $_POST)) {
        $ct_raw = trim((string)$_POST['customer_type_id']);
        $customer_type_id = ($ct_raw !== '' && (int)$ct_raw > 0) ? (int)$ct_raw : null;
    } else {
        $customer_type_id = isset($user['customer_type_id']) && $user['customer_type_id'] !== null
            ? (int)$user['customer_type_id'] : null;
    }

    $password     = $_POST['password'] ?? '';
    $onu_serial      = trim($_POST['onu_serial']);
    $conn_type       = in_array($_POST['connection_type']??'pppoe',['pppoe','static']) ? $_POST['connection_type'] : 'pppoe';
    $static_ip_val   = trim($_POST['static_ip'] ?? '');
    $router_nas_id   = ($_POST['router_nas_id']??'') !== '' ? (int)$_POST['router_nas_id'] : null;
    $vlan         = trim($_POST['vlan']);
    
    // FTTH Fields
    $olt        = trim($_POST['olt']);
    $olt_port   = (int)$_POST['olt_port'];
    $master_box = trim($_POST['master_box']);
    $db_box     = trim($_POST['db_box']);
    $db_port    = (int)$_POST['db_port'];

    $wifi_ssid     = $username_new;
    $wifi_password = $password ?: $user['wifi_password'];

    $conn->begin_transaction();

    try {
        if ($branch_guard_error) {
            throw new Exception("A branch is required — branch_id cannot be empty.");
        }

        /* ===== Validate ===== */
        if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new Exception("Invalid email address: " . $email);
        }

        /* ===== Update Customer Table ===== */
        if (!empty($password)) {
            $hashed = password_hash($password, PASSWORD_DEFAULT);

            $stmt = $conn->prepare("
                UPDATE customers
                SET username=?, full_name=?, phone=?, address=?, latitude=?, longitude=?,
                    plan_id=?, branch_id=?, customer_type_id=?, password=?,
                    onu_serial=?, vlan=?, wifi_ssid=?, wifi_password=?,
                    olt=?, olt_port=?, master_box=?, db_box=?, db_port=?,
                    email=?
                WHERE username=?
            ");
            if ($stmt === false) {
                throw new Exception("prepare failed: " . $conn->error);
            }
            /* 21 placeholders / 21 vars:
               user s, name s, phone s, addr s, lat d, lon d, plan i, branch i,
               ctype i, pass s, onu s, vlan s, ssid s, wifipass s, olt s, oltport i,
               mbox s, dbox s, dbport i, email s, where-user s */
            $stmt->bind_param(
                "ssssddiiissssssississ",
                $username_new, $full_name, $phone, $address, $latitude, $longitude,
                $plan_id, $branch_id, $customer_type_id, $hashed,
                $onu_serial, $vlan, $wifi_ssid, $wifi_password,
                $olt, $olt_port, $master_box, $db_box, $db_port,
                $email,
                $username
            );
        } else {
            $stmt = $conn->prepare("
                UPDATE customers
                SET username=?, full_name=?, phone=?, address=?, latitude=?, longitude=?,
                    plan_id=?, branch_id=?, customer_type_id=?,
                    onu_serial=?, vlan=?, wifi_ssid=?,
                    olt=?, olt_port=?, master_box=?, db_box=?, db_port=?,
                    email=?
                WHERE username=?
            ");
            if ($stmt === false) {
                throw new Exception("prepare failed: " . $conn->error);
            }
            /* 19 placeholders / 19 vars:
               user s, name s, phone s, addr s, lat d, lon d, plan i, branch i,
               ctype i, onu s, vlan s, ssid s, olt s, oltport i, mbox s, dbox s,
               dbport i, email s, where-user s */
            $stmt->bind_param(
                "ssssddiiissssississ",
                $username_new, $full_name, $phone, $address, $latitude, $longitude,
                $plan_id, $branch_id, $customer_type_id,
                $onu_serial, $vlan, $wifi_ssid,
                $olt, $olt_port, $master_box, $db_box, $db_port,
                $email,
                $username
            );
        }

        if ($stmt->execute() === false) {
            throw new Exception("Could not update customer: " . $stmt->error);
        }

        /* ── Update connection-type columns (prepared statement) ── */
        $has_ct = $conn->query("SHOW COLUMNS FROM customers LIKE 'connection_type'")->num_rows;
        if ($has_ct) {
            $stmt_ct = $conn->prepare("UPDATE customers SET connection_type=?, static_ip=?, router_nas_id=? WHERE username=?");
            $stmt_ct->bind_param("ssis", $conn_type, $static_ip_val, $router_nas_id, $username_new);
            $stmt_ct->execute();

            /* Update radreply Framed-IP-Address for static users */
            $stmt_del_fip = $conn->prepare("DELETE FROM radreply WHERE username=? AND attribute='Framed-IP-Address'");
            $stmt_del_fip->bind_param("s", $username_new);
            $stmt_del_fip->execute();
            if ($conn_type === 'static' && $static_ip_val) {
                $stmt_fip = $conn->prepare("INSERT INTO radreply (username,attribute,op,value) VALUES (?, 'Framed-IP-Address', ':=', ?)");
                $stmt_fip->bind_param("ss", $username_new, $static_ip_val);
                $stmt_fip->execute();
            }

            /* ── NAS restriction via radcheck NAS-IP-Address ── */
            $stmt_del_nas = $conn->prepare("DELETE FROM radcheck WHERE username=? AND attribute='NAS-IP-Address'");
            $stmt_del_nas->bind_param("s", $username_new);
            $stmt_del_nas->execute();
            if ($router_nas_id) {
                $nas_row = $conn->query("SELECT nasname,ip_address FROM nas WHERE id=$router_nas_id LIMIT 1")->fetch_assoc();
                $nas_ip  = $nas_row['ip_address'] ?: $nas_row['nasname'];
                if ($nas_ip) {
                    $stmt_nas = $conn->prepare("INSERT INTO radcheck (username,attribute,op,value) VALUES (?, 'NAS-IP-Address', '==', ?)");
                    $stmt_nas->bind_param("ss", $username_new, $nas_ip);
                    $stmt_nas->execute();
                }
            }

            /* ── Sync to MikroTik (queue + whitelist/blacklist) ── */
            if (file_exists(__DIR__ . '/includes/mikrotik_static.php')) {
                require_once 'includes/mikrotik_static.php';
                if ($conn_type === 'static' && $static_ip_val) {
                    /* Get old static IP to remove old queue/lists if IP changed */
                    $stmt_old = $conn->prepare("SELECT static_ip, status, expiry FROM customers WHERE username=? LIMIT 1");
                    $stmt_old->bind_param("s", $username_new);
                    $stmt_old->execute();
                    $old_cust = $stmt_old->get_result()->fetch_assoc();
                    $old_ip   = $old_cust['static_ip'] ?? '';
                    if ($old_ip && $old_ip !== $static_ip_val) {
                        /* IP changed — clean up old IP from MikroTik */
                        mikrotik_remove_all($conn, $username_new, $old_ip);
                    }
                    /* Add new IP to whitelist + create/update queue */
                    mikrotik_whitelist_add($conn, $username_new, $static_ip_val);
                } elseif ($conn_type === 'pppoe') {
                    /* Changed from static to PPPoE → remove from lists + delete queue */
                    mikrotik_remove_all($conn, $username_new);
                }
            }
        }

        /* ===== Update RADIUS (PPP) ===== */
        if (!empty($password)) {
            // Use prepared statement — ON DUPLICATE KEY UPDATE
            $stmt_rad = $conn->prepare("
                INSERT INTO radcheck (username, attribute, op, value)
                VALUES (?, 'Cleartext-Password', ':=', ?)
                ON DUPLICATE KEY UPDATE value=VALUES(value), username=VALUES(username)
            ");
            $stmt_rad->bind_param("ss", $username_new, $password);
            $stmt_rad->execute();
        }

        if ($username !== $username_new) {
            // Update username in RADIUS tables (prepared statements)
            $stmt_rc = $conn->prepare("UPDATE radcheck SET username=? WHERE username=?");
            $stmt_rc->bind_param("ss", $username_new, $username);
            $stmt_rc->execute();

            $stmt_rr = $conn->prepare("UPDATE radreply SET username=? WHERE username=?");
            $stmt_rr->bind_param("ss", $username_new, $username);
            $stmt_rr->execute();

            $stmt_rg = $conn->prepare("UPDATE radusergroup SET username=? WHERE username=?");
            $stmt_rg->bind_param("ss", $username_new, $username);
            $stmt_rg->execute();
        }

        /* ===== TR-069 DEVICE UPDATE ===== */
        $deviceId = $user['tr069_device_id'];

        if ($deviceId) {
            // Update PPPoE & WiFi on physical device
            sendToACS($deviceId, [
                "name" => "setParameterValues",
                "parameterValues" => [
                    ["InternetGatewayDevice.WANDevice.1.WANConnectionDevice.1.WANPPPConnection.1.Username", $username_new, "xsd:string"],
                    ["InternetGatewayDevice.WANDevice.1.WANConnectionDevice.1.Password", $wifi_password, "xsd:string"],
                    ["InternetGatewayDevice.LANDevice.1.WLANConfiguration.1.SSID", $wifi_ssid, "xsd:string"],
                    ["InternetGatewayDevice.LANDevice.1.WLANConfiguration.1.PreSharedKey.1.KeyPassphrase", $wifi_password, "xsd:string"]
                ]
            ]);
        }

        $conn->commit();
        $msg = "Customer updated successfully!";
        $msg_type = "success";

        // Reload user
        $stmt = $conn->prepare("SELECT * FROM customers WHERE username=? LIMIT 1");
        $stmt->bind_param("s", $username_new);
        $stmt->execute();
        $user = $stmt->get_result()->fetch_assoc();

    } catch (\Throwable $e) {
        $conn->rollback();
        $msg = "Error: " . $e->getMessage();
        $msg_type = "error";
    }
}

//include 'includes/header.php';
//include 'includes/sidebar.php';
//include 'includes/topbar.php';
?>

<style>
    .edit-container { margin:0 auto; }
    .form-card { background:var(--ds-surface); border-radius:15px; box-shadow:0 4px 20px rgba(0,0,0,0.05); border:1px solid var(--ds-surface-2); overflow:hidden; margin-bottom:30px; }
    .card-header { padding:20px 25px; border-bottom:1px solid var(--ds-surface-2); display:flex; align-items:center; gap:10px; background:var(--ds-surface-2); }
    .card-header i { color:var(--ds-accent); font-size:20px; }
    .card-header h2 { margin:0; font-size:18px; color:var(--ds-ink); font-weight:600; }
    
    .card-body { padding:30px; }
    
    .form-section { margin-bottom:35px; }
    .section-title { font-size:14px; font-weight:700; color:var(--ds-ink-3); text-transform:uppercase; letter-spacing:0.5px; margin-bottom:20px; display:flex; align-items:center; gap:10px; border-bottom:1px solid var(--ds-surface-2); padding-bottom:10px; }
    
    .form-grid { display:grid; grid-template-columns:repeat(2, 1fr); gap:20px; }
    .form-group { margin-bottom:20px; }
    .form-group label { display:block; margin-bottom:8px; font-weight:600; color:var(--ds-ink-2); font-size:13px; }
    .form-control { width:100%; padding:12px 15px; border:1px solid var(--ds-line); border-radius:10px; font-size:14px; transition:all 0.2s; outline:none; background:var(--ds-surface-2); }
    .form-control:focus { border-color:var(--ds-accent); background:var(--ds-surface); box-shadow:0 0 0 4px color-mix(in srgb, var(--ds-accent) 10%, transparent); }
    
    .input-wrapper { position:relative; }
    .input-wrapper i { position:absolute; left:15px; top:50%; transform:translateY(-50%); color:var(--ds-ink-3); }
    .input-wrapper .form-control { padding-left:45px; }
    
    .btn-submit { background:var(--ds-accent); color:var(--ds-ink-inverse); padding:12px 30px; border-radius:10px; border:none; font-weight:600; font-size:14px; cursor:pointer; transition:all 0.2s; display:inline-flex; align-items:center; gap:10px; }
    .btn-submit:hover { background:var(--ds-brand); transform:translateY(-1px); box-shadow:0 4px 12px color-mix(in srgb, var(--ds-accent) 20%, transparent); }
    
    .btn-cancel { background:var(--ds-surface-2); color:var(--ds-ink-2); padding:12px 30px; border-radius:10px; text-decoration:none; font-weight:600; font-size:14px; display:inline-flex; align-items:center; gap:10px; }
    .btn-cancel:hover { background:var(--ds-line); }

    .alert { padding:15px 20px; border-radius:12px; margin-bottom:25px; font-weight:500; display:flex; align-items:center; gap:12px; }
    .alert-success { background:var(--ds-success-soft); color:var(--ds-success); border:1px solid var(--ds-success-line); }
    .alert-error { background:var(--ds-danger-soft); color:var(--ds-danger); border:1px solid var(--ds-danger-line); }

    @media (max-width: 768px) { .form-grid { grid-template-columns:1fr; } }
</style>

<div class="edit-container">
    
    <?php if($msg): ?>
        <div class="alert alert-<?= $msg_type ?>">
            <i class="fa <?= $msg_type == 'success' ? 'fa-check-circle' : 'fa-exclamation-circle' ?>"></i>
            <?= htmlspecialchars($msg) ?>
        </div>
    <?php endif; ?>

    <div class="form-card">
        <div class="card-header">
            <i class="fa fa-user-edit"></i>
            <h2>Modify Customer Details</h2>
        </div>
        
        <div class="card-body">
   <!-- <form method="post" action="user_edit.php?user=<?= urlencode($user['username']) ?>"> -->
<form method="post" id="editForm">

                <!-- Section 1: Identity -->
                <div class="form-section">
                    <div class="section-title"><i class="fa fa-id-card"></i> Basic Information</div>
                    <div class="form-grid">
                        <div class="form-group">
                            <label>Username (System ID)</label>
                            <div class="input-wrapper">
                                <i class="fa fa-user"></i>
                                <input type="text" name="username" class="form-control" value="<?= htmlspecialchars($user['username']) ?>" required>
                            </div>
                        </div>
                        <div class="form-group">
                            <label>Full Name</label>
                            <div class="input-wrapper">
                                <i class="fa fa-tag"></i>
                                <input type="text" name="full_name" class="form-control" value="<?= htmlspecialchars($user['full_name']) ?>">
                            </div>
                        </div>
                        <div class="form-group">
                            <label>Phone Number</label>
                            <div class="input-wrapper">
                                <i class="fa fa-phone"></i>
                                <input type="text" name="phone" class="form-control" value="<?= htmlspecialchars($user['phone'] ?? '') ?>">
                            </div>
                        </div>
                        <div class="form-group">
                            <label>Email Address</label>
                            <div class="input-wrapper">
                                <i class="fa fa-envelope"></i>
                                <input type="email" name="email" class="form-control"
                                       value="<?= htmlspecialchars($user['email'] ?? '') ?>"
                                       placeholder="customer@email.com" autocomplete="off">
                            </div>
                        </div>
                        <div class="form-group">
                            <label>Installation Address</label>
                            <div class="input-wrapper">
                                <i class="fa fa-map-marker-alt"></i>
                                <input type="text" name="address" class="form-control" value="<?= htmlspecialchars($user['address'] ?? '') ?>">
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Section 2: Location & Mapping -->
                <div class="form-section">
                    <div class="section-title"><i class="fa fa-globe"></i> Geo Location Data</div>
                    <div style="display: grid; grid-template-columns: 1fr 1fr auto; gap: 15px; align-items: flex-end;">
                        <div class="form-group" style="margin-bottom:0;">
                            <label>Latitude</label>
                            <input type="text" name="latitude" id="latitude" class="form-control" value="<?= htmlspecialchars($user['latitude'] ?? '') ?>" placeholder="e.g. 27.7172">
                        </div>
                        <div class="form-group" style="margin-bottom:0;">
                            <label>Longitude</label>
                            <input type="text" name="longitude" id="longitude" class="form-control" value="<?= htmlspecialchars($user['longitude'] ?? '') ?>" placeholder="e.g. 85.3240">
                        </div>
                        <button type="button" onclick="getLocation()" class="btn-submit" style="padding: 12px 15px; background: var(--ds-ink-3);">
                            <i class="fa fa-crosshairs"></i> Get Current
                        </button>
                    </div>
                </div>

                <!-- Section 3: FTTH & Network Inventory -->
                <div class="form-section" style="margin-top:35px;">
                    <div class="section-title"><i class="fa fa-network-wired"></i> FTTH & Network Inventory</div>
                    <div class="form-grid">
                        <div class="form-group">
                            <label>OLT Name/ID</label>
                            <div class="input-wrapper">
                                <i class="fa fa-server"></i>
                                <input type="text" name="olt" class="form-control" value="<?= htmlspecialchars($user['olt'] ?? '') ?>">
                            </div>
                        </div>
                        <div class="form-group">
                            <label>OLT Port</label>
                            <div class="input-wrapper">
                                <i class="fa fa-plug"></i>
                                <input type="number" name="olt_port" class="form-control" value="<?= htmlspecialchars($user['olt_port'] ?? 0) ?>">
                            </div>
                        </div>
                        <div class="form-group">
                            <label>Master Box</label>
                            <div class="input-wrapper">
                                <i class="fa fa-box"></i>
                                <input type="text" name="master_box" class="form-control" value="<?= htmlspecialchars($user['master_box'] ?? '') ?>">
                            </div>
                        </div>
                        <div class="form-group">
                            <label>Distribution Box (DB)</label>
                            <div class="input-wrapper">
                                <i class="fa fa-boxes"></i>
                                <input type="text" name="db_box" class="form-control" value="<?= htmlspecialchars($user['db_box'] ?? '') ?>">
                            </div>
                        </div>
                        <div class="form-group">
                            <label>DB Port</label>
                            <div class="input-wrapper">
                                <i class="fa fa-sign-in-alt"></i>
                                <input type="number" name="db_port" class="form-control" value="<?= htmlspecialchars($user['db_port'] ?? 0) ?>">
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Section 4: Service Configuration -->
                <div class="form-section">
                    <div class="section-title"><i class="fa fa-wifi"></i> Service Configuration</div>
                    <div class="form-grid">
                        <div class="form-group">
                            <label>ONU Serial Number</label>
                            <div class="input-wrapper">
                                <i class="fa fa-microchip"></i>
                                <input type="text" name="onu_serial" class="form-control" value="<?= htmlspecialchars($user['onu_serial']) ?>">
                            </div>
                        </div>
                        <div class="form-group">
                            <label>VLAN ID</label>
                            <div class="input-wrapper">
                                <i class="fa fa-sitemap"></i>
                                <input type="number" name="vlan" class="form-control" value="<?= htmlspecialchars($user['vlan'] ?? 0) ?>">
                            </div>
                        </div>
                        <div class="form-group">
                            <label>Internet Plan</label>
                            <select name="plan_id" class="form-control">
                                <?php foreach($plans_list as $p): ?>
                                    <option value="<?= $p['id'] ?>" <?= ($user['plan_id']==$p['id'])?'selected':'' ?>>
                                        <?= htmlspecialchars($p['name']) ?> (<?= $p['speed'] ?>)
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="form-group">
                            <label>Assigned Branch</label>
                            <select name="branch_id" class="form-control" required>
                                <?php foreach($branches_list as $b): ?>
                                    <option value="<?= $b['id'] ?>" <?= ($user['branch_id']==$b['id'])?'selected':'' ?>>
                                        <?= htmlspecialchars($b['name']) ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <?php if ($has_ctype): ?>
                        <div class="form-group">
                            <label>Customer Type</label>
                            <select name="customer_type_id" class="form-control">
                                <option value="">— Not set —</option>
                                <?php foreach ($customer_types as $ct): ?>
                                    <option value="<?= (int)$ct['id'] ?>"
                                        <?= (int)($user['customer_type_id'] ?? 0) === (int)$ct['id'] ? 'selected' : '' ?>>
                                        <?= htmlspecialchars($ct['name']) ?><?= $ct['status'] === 'inactive' ? ' (inactive)' : '' ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <?php endif; ?>
                    </div>
                </div>

                <!-- Section 4b: Connection Type -->
                <?php
                $ct_val   = $user['connection_type'] ?? 'pppoe';
                $si_val   = $user['static_ip']        ?? '';
                $rn_val   = $user['router_nas_id']    ?? '';
                $nas_edit = $conn->query("SELECT id,shortname,ip_address FROM nas WHERE status=1 ORDER BY shortname");
                $ct_cols  = $conn->query("SHOW COLUMNS FROM customers LIKE 'connection_type'")->num_rows;
                ?>
                <?php if ($ct_cols): ?>
                <div class="form-section">
                    <div class="section-title"><i class="fa fa-plug"></i> Connection Type</div>
                    <div class="form-grid">
                        <div class="form-group">
                            <label>Connection Type</label>
                            <select name="connection_type" class="form-input" id="editConnType"
                                onchange="toggleStaticEdit(this.value)">
                                <option value="pppoe"  <?= $ct_val==='pppoe' ?'selected':'' ?>>PPPoE (Dial-up Auth)</option>
                                <option value="static" <?= $ct_val==='static'?'selected':'' ?>>Static IP (No PPPoE)</option>
                            </select>
                        </div>
                        <div class="form-group" id="edit_static_ip_wrap" style="<?= $ct_val!=='static'?'display:none':'' ?>">
                            <label>Static IP Address</label>
                            <div class="input-wrapper">
                                <i class="fa fa-globe"></i>
                                <input type="text" name="static_ip" class="form-control"
                                    value="<?= htmlspecialchars($si_val) ?>"
                                    placeholder="e.g. 192.168.10.50">
                            </div>
                        </div>
                        <div class="form-group" id="edit_router_nas_wrap" style="<?= $ct_val!=='static'?'display:none':'' ?>">
                            <label>Router / NAS</label>
                            <select name="router_nas_id" class="form-input">
                                <option value="">— Any / All NAS (no restriction) —</option>
                                <?php if ($nas_edit) while ($n=$nas_edit->fetch_assoc()): ?>
                                <option value="<?=$n['id']?>" <?= $rn_val==$n['id']?'selected':'' ?>>
                                    <?=htmlspecialchars($n['shortname'])?> (<?=htmlspecialchars($n['ip_address'])?>)
                                </option>
                                <?php endwhile; ?>
                            </select>
                            <small style="color:var(--text-muted);">Leave blank = allow from any router</small>
                        </div>
                    </div>
                </div>
                <?php endif; ?>

                <!-- Section 5: Security -->
                <div class="form-section">
                    <div class="section-title"><i class="fa fa-shield-alt"></i> Account Security</div>
                    <div class="form-grid">
                        <div class="form-group">
                            <label>Current PPPoE Password</label>
                            <div style="padding: 12px; background: var(--ds-surface-2); border-radius: 10px; font-family: monospace; font-weight: bold; color: var(--ds-ink); border: 1px solid var(--ds-line);">
                                <?= htmlspecialchars($current_rad_pass) ?>
                            </div>
                        </div>
                        <div class="form-group">
                            <label>Set New Password <small style="color: var(--ds-ink-3); font-weight: normal;">(Leave empty to keep current)</small></label>
                            <div class="input-wrapper">
                                <i class="fa fa-key"></i>
                                <input type="password" name="password" id="new_pass" class="form-control" placeholder="••••••••">
                                <i class="fa fa-eye" id="togglePass" style="left: auto; right: 15px; cursor: pointer; pointer-events: auto;"></i>
                            </div>
                        </div>
                    </div>
                </div>

                <div style="display: flex; gap: 15px; margin-top: 40px; border-top: 1px solid var(--ds-surface-2); padding-top: 30px;">
                    <button type="submit" name="save_user" class="btn-submit">
                        <i class="fa fa-save"></i> Commit Changes
                    </button>
                    <a href="users.php" class="btn-cancel">
                        <i class="fa fa-times"></i> Cancel
                    </a>      
</div>

            <?php echo csrf_field(); ?>
</form>
        </div>
    </div>
</div>

<script>
function getLocation() {
    if (navigator.geolocation) {
        navigator.geolocation.getCurrentPosition(showPosition, showError);
    } else { 
        alert("Geolocation is not supported by this browser.");
    }
}

function showPosition(position) {
    document.getElementById("latitude").value = position.coords.latitude;
    document.getElementById("longitude").value = position.coords.longitude;
}

function showError(error) {
    let msg = "";
    switch(error.code) {
        case error.PERMISSION_DENIED: msg = "User denied the request for Geolocation."; break;
        case error.POSITION_UNAVAILABLE: msg = "Location information is unavailable."; break;
        case error.TIMEOUT: msg = "The request to get user location timed out."; break;
        case error.UNKNOWN_ERROR: msg = "An unknown error occurred."; break;
    }
    alert(msg);
}

// Password Toggle
document.getElementById('togglePass').addEventListener('click', function() {
    const passInput = document.getElementById('new_pass');
    const type = passInput.getAttribute('type') === 'password' ? 'text' : 'password';
    passInput.setAttribute('type', type);
    this.classList.toggle('fa-eye-slash');
});
</script>

<script>
function submitEditForm(e) {
    e.preventDefault(); // ?? stop redirect

    let form = document.getElementById("editForm");
    let formData = new FormData(form);

    fetch("user_edit.php?user=<?= $user['username'] ?>", {
        method: "POST",
        body: formData
    })
    .then(res => res.text())
    .then(data => {
        document.getElementById("dynamic-content").innerHTML = data;
    })
    .catch(err => {
        alert("Error saving");
    });

    return false; // ?? DOUBLE safety (prevents redirect)
}

function toggleStaticEdit(val) {
    var show = val === 'static';
    var si = document.getElementById('edit_static_ip_wrap');
    var rn = document.getElementById('edit_router_nas_wrap');
    if (si) si.style.display = show ? 'block' : 'none';
    if (rn) rn.style.display = show ? 'block' : 'none';
}
</script>
