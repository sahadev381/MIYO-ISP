<?php
include 'config.php';
include 'includes/auth.php';
require_once __DIR__ . '/includes/radius_renew.php';
requireView('customers');
$page_title = "Customer Expiry";

/* All request handling runs BEFORE any HTML is emitted. Previously
   sidebar/topbar/header were included up here, so csrf_verify() tried to
   set a 403 after headers were already sent — the guard did stop the write,
   but the response still looked like a normal 200 page. */
if (!isset($_GET['user']) || empty($_GET['user'])) die("No customer username provided");

$username_raw = (string)$_GET['user'];
$username     = $conn->real_escape_string($username_raw); /* escaped, used in SQL below */

/* Fetch current expiry + connection type */
$row = $conn->query("
    SELECT expiry, connection_type, static_ip, router_nas_id, blocked
    FROM customers WHERE username='$username' LIMIT 1
")->fetch_assoc();

if (!$row) die("User not found");

$conn_type = $row['connection_type'] ?? 'pppoe';
$static_ip = trim($row['static_ip'] ?? '');

/* ── Handle Form Submit ──
 * This file is also included as the 'enddate' tab of user_view.php, so it can
 * be present during an unrelated POST to the parent page. Only act on our own
 * form (save_expiry marker) and verify its CSRF token. */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_expiry'])) {
    csrf_verify();
    if (empty($_POST['expiry'])) die("Missing expiry date");

    $expiry_raw = trim((string)$_POST['expiry']);
    $timestamp  = strtotime($expiry_raw . ' 23:59:59');
    if (!$timestamp) die("Invalid expiry format");
    $expiry = date('Y-m-d', $timestamp); /* validated + normalised, safe for SQL */

    /* Update customers */
    $conn->query("
        UPDATE customers
        SET expiry='$expiry', status='active', blocked=0
        WHERE username='$username'
    ");

    /* Shared RADIUS write-through: future Expiration + clear hold/inactive
       Auth-Type=Reject. This tab keeps its 23:59:59 end-of-day cut-off. */
    $radius_state = radius_apply_renewal($conn, $username_raw, $expiry_raw, '23:59:59');
    if (!$radius_state['ok']) {
        error_log('user_expiry.php: RADIUS renewal write failed for '
                . $username_raw . ' — ' . ($radius_state['error'] ?? 'unknown'));
    }

    /* ── Static user: move from blacklist to whitelist ── */
    if ($conn_type === 'static' && $static_ip) {
        require_once 'api/routeros_api.class.php';

        $nas_id   = $row['router_nas_id'] ?? null;
        $nas_list = $nas_id
            ? $conn->query("SELECT ip_address,api_user,api_pass,api_port FROM nas WHERE id=$nas_id AND status=1")->fetch_all(MYSQLI_ASSOC)
            : $conn->query("SELECT ip_address,api_user,api_pass,api_port FROM nas WHERE status=1 ORDER BY id")->fetch_all(MYSQLI_ASSOC);

        foreach ($nas_list as $nas) {
            try {
                $API = new RouterosAPI();
                $API->port = (int)($nas['api_port'] ?? 8728);
                if (!@$API->connect($nas['ip_address'], $nas['api_user'], $nas['api_pass'])) continue;

                /* Remove from blacklist */
                $bl = $API->comm('/ip/firewall/address-list/print', [
                    '?address' => $static_ip,
                    '?list'    => 'isp_blacklist',
                ]);
                foreach ($bl as $e)
                    if (!empty($e['.id']))
                        $API->comm('/ip/firewall/address-list/remove', ['.id' => $e['.id']]);

                /* Add to whitelist if not already there */
                $wl = $API->comm('/ip/firewall/address-list/print', [
                    '?address' => $static_ip,
                    '?list'    => 'isp_whitelist',
                ]);
                if (empty($wl)) {
                    $API->comm('/ip/firewall/address-list/add', [
                        'address' => $static_ip,
                        'list'    => 'isp_whitelist',
                        'comment' => $username,
                    ]);
                }

                $API->disconnect();
                break; /* Stop after first successful NAS */

            } catch (Exception $e) {
                @$API->disconnect();
            }
        }

        /* Also use mikrotik_static.php if available */
        if (file_exists(__DIR__ . '/includes/mikrotik_static.php')) {
            require_once 'includes/mikrotik_static.php';
            mikrotik_whitelist_add($conn, $username, $static_ip);
        }
    }

    echo "<script>
        alert('Expiry updated successfully!');
        window.location='user_view.php?user=$username';
    </script>";
    exit;
}

/* Reset block if visiting page (PPPoE only — static handled on POST) */
if ($conn_type !== 'static') {
    $conn->query("UPDATE customers SET blocked=0, status='active' WHERE username='$username'");
}

/* Page chrome comes last, after every possible 403 / redirect. */
include 'includes/sidebar.php';
include 'includes/topbar.php';
include 'includes/header.php';
?>
<div class="main" role="main">
    <h2>Update Expiry Date for <strong><?= htmlspecialchars($username) ?></strong>:</h2>
    <?php if ($conn_type === 'static' && $static_ip): ?>
    <div style="padding:10px 14px;background:var(--ds-brand-soft);border:1px solid var(--ds-accent);border-radius:8px;margin-bottom:14px;font-size:13px;color:var(--ds-brand-active);">
        <i class="fa fa-ethernet"></i>
        <strong>Static IP User</strong> — IP <code><?= htmlspecialchars($static_ip) ?></code> will be moved from
        <strong>isp_blacklist</strong> → <strong>isp_whitelist</strong> on MikroTik when expiry is saved.
    </div>
    <?php endif; ?>
    <form method="POST">
        <input type="hidden" name="save_expiry" value="1">
        <br>
        <input type="date" name="expiry" required value="<?= htmlspecialchars($row['expiry']) ?>">
        <br><br>
        <button type="submit" class="btn btn-success btn-sm">Update</button>
    <?php echo csrf_field(); ?>
</form>
</div>
<?php include 'includes/footer.php'; ?>