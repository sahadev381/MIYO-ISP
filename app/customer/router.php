<?php
$page_title = 'My Router';
include '../user-config.php';
require_once dirname(__DIR__) . '/includes/csrf.php';
csrf_verify();
include '../includes/customer.php';
include '../includes/user-header.php';

/* ── Load customer & device ── */
$cid  = (int)$_SESSION['customer_id'];
$cu   = $conn->query("SELECT * FROM customers WHERE id=$cid")->fetch_assoc();
$u    = $conn->real_escape_string($cu['username'] ?? '');

/* ── Helpers (same as routerinfo.php) ── */
if (!function_exists('dget')) {
    function dget($arr, $keys, $default = null) {
        foreach ((array)$keys as $k) {
            if (!is_array($arr) || !array_key_exists($k, $arr)) return $default;
            $arr = $arr[$k];
        }
        return $arr ?? $default;
    }
}
if (!function_exists('gval')) {
    function gval($arr, $keys, $default = 'N/A') {
        $v = dget($arr, array_merge((array)$keys, ['_value']));
        return ($v !== null && $v !== '') ? $v : $default;
    }
}
if (!function_exists('fmtBytes')) {
    function fmtBytes($b) {
        $b = (float)$b;
        if (!$b)              return '0 B';
        if ($b >= 1073741824) return round($b/1073741824,2).' GB';
        if ($b >= 1048576)    return round($b/1048576,2).' MB';
        if ($b >= 1024)       return round($b/1024,2).' KB';
        return $b.' B';
    }
}
if (!function_exists('fmtUptime')) {
    function fmtUptime($s) {
        $s=(int)$s; if(!$s) return 'N/A';
        $d=floor($s/86400);$h=floor(($s%86400)/3600);$m=floor(($s%3600)/60);
        if($d) return "{$d}d {$h}h {$m}m"; if($h) return "{$h}h {$m}m"; return "{$m}m";
    }
}
if (!function_exists('rxColor')) {
    function rxColor($rx) {
        if (!is_numeric($rx)) return '#94a3b8';
        if ($rx > -20) return '#16a34a'; if ($rx > -25) return '#10b981';
        if ($rx > -28) return '#f59e0b'; if ($rx > -30) return '#ef4444';
        return '#7f1d1d';
    }
}

require_once '../includes/genieacs_api.php';

/* ── Find GenieACS device (same logic as routerinfo.php) ── */
$genieData     = null;
$device_id     = trim($cu['tr069_device_id'] ?? '');
$target_serial = strtoupper(preg_replace('/[\s\-]/','', $cu['onu_serial'] ?? ''));
$action_msg    = ''; $action_type = 'success';

/* 1. Fetch by stored device_id */
if ($device_id) {
    $raw = genieacs_request("/devices/".rawurlencode($device_id),"GET");
    if (isset($raw['_id'])) $genieData = $raw;
}

/* 2. Fallback: search by ONU serial */
if (!$genieData && $target_serial) {
    $all = genieacs_request("/devices?_limit=2000&_sort=-_lastInform","GET");
    if (is_array($all)) {
        foreach ($all as $d) {
            $ds = strtoupper(preg_replace('/[\s\-]/','', $d['_deviceId']['_SerialNumber'] ?? ''));
            if ($ds === $target_serial) {
                $device_id = $d['_id'];
                $genieData = $d;
                $conn->query("UPDATE customers SET tr069_device_id='".$conn->real_escape_string($device_id)."' WHERE id=$cid");
                break;
            }
        }
    }
}

/* ── Customer-allowed POST actions (WiFi change + Reboot only) ── */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $device_id && $genieData) {

    /* Change WiFi SSID / Password */
    if (isset($_POST['set_wifi'])) {
        $params   = [];
        $new_ssid = trim($_POST['new_ssid'] ?? '');
        $new_pass = trim($_POST['new_pass'] ?? '');
        $slot     = (int)($_POST['wifi_slot'] ?? 1);

        if (strlen($new_pass) > 0 && strlen($new_pass) < 8) {
            $action_msg  = 'WiFi password must be at least 8 characters.';
            $action_type = 'danger';
        } else {
            if ($new_ssid) $params[] = ["InternetGatewayDevice.LANDevice.1.WLANConfiguration.$slot.SSID", $new_ssid, "xsd:string"];
            if ($new_pass) $params[] = ["InternetGatewayDevice.LANDevice.1.WLANConfiguration.$slot.PreSharedKey.1.KeyPassphrase", $new_pass, "xsd:string"];

            if ($params) {
                $r = genieacs_request("/devices/$device_id/tasks","POST",[
                    "name"=>"setParameterValues","parameterValues"=>$params
                ]);
                /* Save to DB for display */
                if ($new_ssid) $conn->query("UPDATE customers SET wifi_ssid='".$conn->real_escape_string($new_ssid)."' WHERE id=$cid");
                if ($new_pass) $conn->query("UPDATE customers SET wifi_password='".$conn->real_escape_string($new_pass)."' WHERE id=$cid");

                if (isset($_POST['wifi_reboot']))
                    genieacs_request("/devices/$device_id/tasks","POST",["name"=>"reboot"]);

                $action_msg  = isset($r['error']) ? 'WiFi update failed: '.$r['error'] : '✅ WiFi settings updated successfully.';
                $action_type = isset($r['error']) ? 'danger' : 'success';
            } else {
                $action_msg = 'No changes to apply.'; $action_type = 'warning';
            }
        }
    }

    /* Reboot (customer-initiated) */
    if (isset($_POST['reboot'])) {
        $r = genieacs_request("/devices/$device_id/tasks","POST",["name"=>"reboot"]);
        $action_msg  = isset($r['error']) ? 'Reboot failed: '.$r['error'] : '✅ Reboot command sent. Your router will restart in about 30 seconds.';
        $action_type = isset($r['error']) ? 'danger' : 'success';
    }

    /* Refresh data */
    if (isset($_POST['refresh_device'])) {
        foreach (['InternetGatewayDevice.DeviceInfo','InternetGatewayDevice.WANDevice','InternetGatewayDevice.LANDevice'] as $obj)
            genieacs_request("/devices/$device_id/tasks","POST",["name"=>"refreshObject","objectName"=>$obj]);
        $action_msg = '✅ Refresh triggered. Please wait a few seconds and reload.';
    }
}

/* ── Extract device data ── */
$igd  = $genieData['InternetGatewayDevice'] ?? [];

$d_manufacturer = gval($igd, ['DeviceInfo','Manufacturer']);
$d_model        = gval($igd, ['DeviceInfo','ProductClass']);
$d_firmware     = gval($igd, ['DeviceInfo','SoftwareVersion']);
$d_hw           = gval($igd, ['DeviceInfo','HardwareVersion']);
$d_uptime       = gval($igd, ['DeviceInfo','UpTime'], 0);
$d_serial       = gval($igd, ['DeviceInfo','SerialNumber']);

$last_inform_ts = $genieData ? strtotime($genieData['_lastInform'] ?? '') : 0;
$is_online      = ($last_inform_ts && (time() - $last_inform_ts) < 360);
$last_seen      = $last_inform_ts ? date('d M Y H:i', $last_inform_ts) : 'Never';

/* RX / TX power */
$rx_power = null;
foreach ([
    ['WANDevice','1','X_CT-COM_EponInterfaceConfig','RXPower'],
    ['WANDevice','1','X_HW_EponInterfaceConfig','RXPower'],
    ['WANDevice','1','X_HW_GponInterfaceConfig','RXPower'],
    ['WANDevice','1','X_HW_OpticalInterface','RXPower'],
    ['WANDevice','1','X_ZTE-COM_GponInterfaceConfig','Rx_Level'],
] as $rp) {
    $try = dget($igd, array_merge($rp,['_value']));
    if ($try !== null) { $rx_power = $try; break; }
}

/* WAN */
$wan_ip='N/A'; $wan_gw='N/A'; $dns='N/A'; $wan_type='N/A'; $wan_dl=0; $wan_ul=0;
foreach ($igd['WANDevice']['1']['WANConnectionDevice'] ?? [] as $wdev) {
    foreach ($wdev['WANPPPConnection'] ?? [] as $ppp) {
        if (strtolower(dget($ppp,['ConnectionStatus','_value'],'')) === 'connected') {
            $wan_ip   = gval($ppp,['ExternalIPAddress']);
            $wan_gw   = gval($ppp,['DefaultGateway']);
            $dns      = gval($ppp,['DNSServers']);
            $wan_type = 'PPPoE'; $wan_dl=dget($ppp,['Stats','EthernetBytesReceived','_value'],0);
            $wan_ul   = dget($ppp,['Stats','EthernetBytesSent','_value'],0);
        }
    }
    foreach ($wdev['WANIPConnection'] ?? [] as $ipc) {
        if (strtolower(dget($ipc,['ConnectionStatus','_value'],'')) === 'connected') {
            $wan_ip   = gval($ipc,['ExternalIPAddress']);
            $wan_gw   = gval($ipc,['DefaultGateway']);
            $dns      = gval($ipc,['DNSServers']);
            $wan_type = 'IPoE'; $wan_dl=dget($ipc,['Stats','EthernetBytesReceived','_value'],0);
            $wan_ul   = dget($ipc,['Stats','EthernetBytesSent','_value'],0);
        }
    }
}

$lan_ip = gval($igd,['LANDevice','1','LANHostConfigManagement','IPInterface','1','IPInterfaceIPAddress']);

/* WiFi bands */
$wifi_bands = [];
foreach ($igd['LANDevice']['1']['WLANConfiguration'] ?? [] as $slot => $wlan) {
    if (!is_array($wlan)) continue;
    $ssid    = dget($wlan,['SSID','_value']);
    $channel = dget($wlan,['Channel','_value']);
    $band    = dget($wlan,['OperatingFrequencyBand','_value'])
             ?? ($channel && $channel <= 14 ? '2.4 GHz' : '5 GHz');
    $passkey = dget($wlan,['PreSharedKey','1','KeyPassphrase','_value'])
            ?? dget($wlan,['KeyPassphrase','_value'],'');
    $enabled = dget($wlan,['Enable','_value'],true);
    if ($ssid) $wifi_bands[] = compact('slot','ssid','passkey','channel','band','enabled');
}

/* Connected hosts */
$hosts      = $igd['LANDevice']['1']['Hosts']['Host'] ?? [];
$host_count = is_array($hosts) ? count($hosts) : 0;
?>

<!-- ── Styles ── -->
<style>
.cr-card {
    background:var(--bg-card);
    border:1px solid var(--border);
    border-radius:var(--radius-lg);
    overflow:hidden;
    margin-bottom:16px;
    box-shadow:var(--shadow-sm);
}
.cr-head {
    display:flex; align-items:center; justify-content:space-between;
    padding:13px 18px;
    border-bottom:1px solid var(--border);
    font-size:14px; font-weight:700; color:var(--text-primary);
    border-left:4px solid transparent;
}
.cr-row {
    display:flex; align-items:center;
    padding:9px 18px; border-bottom:1px solid var(--border);
    font-size:13px; gap:10px; min-height:38px;
}
.cr-row:last-child { border-bottom:none; }
.cr-lbl {
    min-width:140px; color:var(--text-muted);
    font-size:12.5px; font-weight:500;
    display:flex; align-items:center; gap:6px; flex-shrink:0;
}
.cr-lbl i { width:14px; text-align:center; font-size:12px; }
.cr-val { font-weight:600; color:var(--text-primary); flex:1; word-break:break-all; }
.cr-val code {
    background:color-mix(in srgb, var(--ds-brand) 8%, transparent); color:var(--ds-brand);
    padding:1px 7px; border-radius:5px; font-size:12px;
    font-family:'JetBrains Mono', monospace;
}

/* Stat chips */
.cr-stats {
    display:grid;
    grid-template-columns:repeat(auto-fit, minmax(140px,1fr));
    gap:12px; margin-bottom:18px;
}
.cr-stat {
    background:var(--bg-card);
    border:1px solid var(--border);
    border-radius:var(--radius-lg);
    padding:14px 16px;
    display:flex; align-items:center; gap:11px;
    box-shadow:var(--shadow-sm);
}
.cr-stat-icon { width:38px;height:38px;border-radius:9px;display:flex;align-items:center;justify-content:center;font-size:15px;flex-shrink:0; }
.cr-stat-val { font-size:16px;font-weight:800;color:var(--text-primary);line-height:1.1; }
.cr-stat-lbl { font-size:10.5px;font-weight:600;color:var(--text-muted);text-transform:uppercase;letter-spacing:0.4px;margin-top:3px; }

/* WiFi band */
.cr-wifi-band { padding:14px 18px; border-bottom:1px solid var(--border); }
.cr-wifi-band:last-child { border-bottom:none; }
.cr-wifi-head { display:flex;align-items:center;justify-content:space-between;margin-bottom:12px; }
.cr-wifi-title { font-size:13px;font-weight:700;color:var(--text-primary);display:flex;align-items:center;gap:7px; }
.cr-wifi-form { display:flex;gap:8px;align-items:center;flex-wrap:wrap;margin-top:10px; }
.cr-input {
    padding:7px 11px;border-radius:8px;
    border:1.5px solid var(--border-input);
    background:var(--bg-input);color:var(--text-primary);
    font-size:12.5px;font-family:var(--font);outline:none;
    transition:border-color .15s;flex:1;min-width:140px;
}
.cr-input:focus { border-color:var(--ds-brand);box-shadow:0 0 0 3px color-mix(in srgb, var(--ds-brand) 13%, transparent); }

/* Alert */
.cr-alert {
    display:flex;align-items:center;gap:10px;
    padding:11px 16px;border-radius:10px;margin-bottom:16px;
    font-size:13px;border:1px solid;
}
.cra-success { background:color-mix(in srgb, var(--ds-success) 10%, transparent);color:var(--ds-success);border-color:color-mix(in srgb, var(--ds-success) 25%, transparent); }
.cra-danger  { background:color-mix(in srgb, var(--ds-danger) 10%, transparent); color:var(--ds-danger);border-color:color-mix(in srgb, var(--ds-danger) 25%, transparent); }
.cra-warning { background:color-mix(in srgb, var(--ds-warning) 10%, transparent);color:var(--ds-warning);border-color:color-mix(in srgb, var(--ds-warning) 25%, transparent); }

/* RX bar */
.rx-bar { height:8px;border-radius:20px;background:var(--border);overflow:hidden;margin-top:5px; }
.rx-fill { height:100%;border-radius:20px;transition:width .6s; }

/* Pass blur */
.pass-blur { filter:blur(4px);cursor:pointer;transition:filter .2s; }
.pass-blur:hover { filter:none; }

/* Host table */
.cr-hosts-table { width:100%;border-collapse:collapse;font-size:12.5px; }
.cr-hosts-table th { padding:8px 12px;background-color:transparent;background-image:var(--ds-grad-table-head);color:var(--ds-brand-active);text-align:left;font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:.4px; }
.cr-hosts-table td { padding:8px 12px;border-bottom:1px solid var(--border);color:var(--text-primary);background:var(--bg-card); }
.cr-hosts-table tbody tr:hover td { background:color-mix(in srgb, var(--ds-brand) 4%, transparent); }
.cr-hosts-table tr:last-child td { border-bottom:none; }
</style>

<div class="cp-page-header">
    <h2><i class="fa fa-router" style="color:var(--ds-brand);margin-right:8px;"></i>My Router</h2>
    <p>View router status, WiFi settings, and connected devices</p>
</div>

<?php if ($action_msg): ?>
<div class="cr-alert cra-<?= $action_type ?>">
    <i class="fa fa-<?= $action_type==='success'?'check-circle':($action_type==='danger'?'circle-exclamation':'triangle-exclamation') ?>"></i>
    <?= htmlspecialchars($action_msg) ?>
</div>
<?php endif; ?>

<?php if (!$genieData): ?>
<!-- ── No device linked ── -->
<div class="cr-card">
    <div style="text-align:center;padding:50px 20px;color:var(--text-muted);">
        <i class="fa fa-router" style="font-size:48px;display:block;margin-bottom:14px;color:var(--ds-line-strong);"></i>
        <strong style="font-size:16px;display:block;margin-bottom:8px;color:var(--text-primary);">
            No Router Found
        </strong>
        <p style="font-size:13px;max-width:380px;margin:0 auto 16px;">
            <?php if ($cu['onu_serial']): ?>
            Your ONT serial
            <code style="background:color-mix(in srgb, var(--ds-brand) 10%, transparent);color:var(--ds-brand);padding:2px 8px;border-radius:5px;">
                <?= htmlspecialchars($cu['onu_serial']) ?>
            </code>
            was not found on the network management system. Please contact support if your router is online.
            <?php else: ?>
            No router has been associated with your account. Please contact support.
            <?php endif; ?>
        </p>
        <a href="ticket_new.php" class="cp-btn cp-btn-primary" style="display:inline-flex;">
            <i class="fa fa-headset"></i> Contact Support
        </a>
    </div>
</div>

<?php else: ?>

<!-- ── Status bar ── -->
<div class="cr-card" style="margin-bottom:16px;">
    <div style="display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:10px;padding:12px 18px;">
        <!-- Online badge -->
        <div style="display:flex;align-items:center;gap:12px;flex-wrap:wrap;">
            <span style="display:inline-flex;align-items:center;gap:6px;
                background:<?= $is_online?'var(--ds-success-soft)':'var(--ds-danger-soft)' ?>;
                color:<?= $is_online?'var(--ds-success)':'var(--ds-danger)' ?>;
                border:1px solid <?= $is_online?'color-mix(in srgb, var(--ds-success) 30%, transparent)':'color-mix(in srgb, var(--ds-danger) 30%, transparent)' ?>;
                padding:5px 14px;border-radius:20px;font-size:12.5px;font-weight:700;">
                <i class="fa fa-circle" style="font-size:7px;"></i>
                <?= $is_online ? 'Router Online' : 'Router Offline' ?>
            </span>
            <span style="font-size:12px;color:var(--text-muted);">
                <i class="fa fa-clock" style="margin-right:4px;"></i>
                Last seen: <strong style="color:var(--text-primary);"><?= $last_seen ?></strong>
            </span>
        </div>
        <!-- Action buttons (customer-safe only) -->
        <div style="display:flex;gap:8px;flex-wrap:wrap;">
            <form method="post" style="margin:0;">
                <button name="refresh_device" class="cp-btn cp-btn-gray cp-btn-sm" title="Refresh data from router">
                    <i class="fa fa-rotate-right"></i> Refresh
                </button>
            <?php echo csrf_field(); ?>
</form>
            <form method="post" style="margin:0;">
                <button name="reboot" class="cp-btn cp-btn-sm" style="background:var(--ds-warning-soft);color:var(--ds-warning);"
                    onclick="return confirm('Restart your router now? You will lose internet for about 30-60 seconds.')">
                    <i class="fa fa-power-off"></i> Restart Router
                </button>
            <?php echo csrf_field(); ?>
</form>
        </div>
    </div>
</div>

<!-- ── Quick stat chips ── -->
<div class="cr-stats">
    <div class="cr-stat">
        <div class="cr-stat-icon" style="background:var(--ds-brand-soft);color:var(--ds-brand-active);"><i class="fa fa-microchip"></i></div>
        <div>
            <div class="cr-stat-val" style="font-size:14px;"><?= htmlspecialchars($d_model !== 'N/A' ? $d_model : $d_manufacturer) ?></div>
            <div class="cr-stat-lbl">Device Model</div>
        </div>
    </div>
    <div class="cr-stat">
        <div class="cr-stat-icon" style="background:var(--ds-success-soft);color:var(--ds-success);"><i class="fa fa-clock"></i></div>
        <div>
            <div class="cr-stat-val"><?= fmtUptime($d_uptime) ?></div>
            <div class="cr-stat-lbl">Uptime</div>
        </div>
    </div>
    <div class="cr-stat">
        <div class="cr-stat-icon" style="background:<?= $wan_ip!=='N/A'?'var(--ds-success-soft)':'var(--ds-surface-2)' ?>;color:<?= $wan_ip!=='N/A'?'var(--ds-success)':'var(--ds-ink-3)' ?>;"><i class="fa fa-globe"></i></div>
        <div>
            <div class="cr-stat-val" style="font-size:13px;"><?= htmlspecialchars($wan_ip) ?></div>
            <div class="cr-stat-lbl">WAN IP</div>
        </div>
    </div>
    <?php if ($rx_power !== null): ?>
    <div class="cr-stat">
        <div class="cr-stat-icon" style="background:var(--ds-warning-soft);color:var(--ds-warning);"><i class="fa fa-signal"></i></div>
        <div>
            <div class="cr-stat-val" style="color:<?= rxColor($rx_power) ?>;"><?= $rx_power ?> dBm</div>
            <div class="cr-stat-lbl">Signal (RX)</div>
        </div>
    </div>
    <?php endif; ?>
    <div class="cr-stat">
        <div class="cr-stat-icon" style="background:var(--ds-violet-soft);color:var(--ds-violet);"><i class="fa fa-wifi"></i></div>
        <div>
            <div class="cr-stat-val"><?= count($wifi_bands) ?></div>
            <div class="cr-stat-lbl">WiFi Bands</div>
        </div>
    </div>
    <div class="cr-stat">
        <div class="cr-stat-icon" style="background:var(--ds-info-soft);color:var(--ds-info);"><i class="fa fa-laptop"></i></div>
        <div>
            <div class="cr-stat-val"><?= $host_count ?></div>
            <div class="cr-stat-lbl">Devices Connected</div>
        </div>
    </div>
</div>

<div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(300px,1fr));gap:16px;margin-bottom:16px;">

<!-- ── Device Info ── -->
<div class="cr-card">
    <div class="cr-head" style="border-left-color:var(--ds-brand);">
        <span><i class="fa fa-microchip" style="color:var(--ds-brand);margin-right:8px;"></i>Device Information</span>
    </div>
    <div class="cr-row"><span class="cr-lbl"><i class="fa fa-tag"></i> Manufacturer</span><span class="cr-val"><?= htmlspecialchars($d_manufacturer) ?></span></div>
    <div class="cr-row"><span class="cr-lbl"><i class="fa fa-cube"></i> Model</span><span class="cr-val"><?= htmlspecialchars($d_model) ?></span></div>
    <div class="cr-row"><span class="cr-lbl"><i class="fa fa-barcode"></i> Serial</span><span class="cr-val"><code><?= htmlspecialchars($d_serial) ?></code></span></div>
    <div class="cr-row"><span class="cr-lbl"><i class="fa fa-code-branch"></i> Firmware</span><span class="cr-val"><?= htmlspecialchars($d_firmware) ?></span></div>
    <div class="cr-row"><span class="cr-lbl"><i class="fa fa-microchip"></i> Hardware</span><span class="cr-val"><?= htmlspecialchars($d_hw) ?></span></div>
    <div class="cr-row"><span class="cr-lbl"><i class="fa fa-clock"></i> Uptime</span><span class="cr-val" style="color:var(--ds-success);font-weight:700;"><?= fmtUptime($d_uptime) ?></span></div>
    <div class="cr-row"><span class="cr-lbl"><i class="fa fa-satellite-dish"></i> Last Seen</span><span class="cr-val" style="font-size:12px;"><?= $last_seen ?></span></div>
</div>

<!-- ── Internet / WAN ── -->
<div class="cr-card">
    <div class="cr-head" style="border-left-color:var(--ds-success);">
        <span><i class="fa fa-globe" style="color:var(--ds-success);margin-right:8px;"></i>Internet Connection</span>
        <?php if ($wan_type !== 'N/A'): ?>
        <span class="cp-badge <?= $wan_type==='PPPoE'?'cb-blue':'cb-green' ?>"><?= $wan_type ?></span>
        <?php endif; ?>
    </div>
    <div class="cr-row"><span class="cr-lbl"><i class="fa fa-globe"></i> WAN IP</span><span class="cr-val"><code><?= htmlspecialchars($wan_ip) ?></code></span></div>
    <div class="cr-row"><span class="cr-lbl"><i class="fa fa-network-wired"></i> Gateway</span><span class="cr-val"><code><?= htmlspecialchars($wan_gw) ?></code></span></div>
    <div class="cr-row"><span class="cr-lbl"><i class="fa fa-server"></i> DNS</span><span class="cr-val"><code><?= htmlspecialchars($dns) ?></code></span></div>
    <div class="cr-row"><span class="cr-lbl"><i class="fa fa-house"></i> LAN IP</span><span class="cr-val"><code><?= htmlspecialchars($lan_ip) ?></code></span></div>
    <div class="cr-row"><span class="cr-lbl"><i class="fa fa-arrow-down" style="color:var(--ds-accent);"></i> Downloaded</span><span class="cr-val" style="color:var(--ds-brand);"><?= fmtBytes($wan_dl) ?></span></div>
    <div class="cr-row"><span class="cr-lbl"><i class="fa fa-arrow-up" style="color:var(--ds-success);"></i> Uploaded</span><span class="cr-val" style="color:var(--ds-success);"><?= fmtBytes($wan_ul) ?></span></div>
    <?php if ($rx_power !== null): ?>
    <div class="cr-row">
        <span class="cr-lbl"><i class="fa fa-signal"></i> Signal (RX)</span>
        <span class="cr-val">
            <span style="color:<?= rxColor($rx_power) ?>;font-weight:700;font-size:15px;"><?= $rx_power ?> dBm</span>
            &nbsp;
            <span style="font-size:11px;color:var(--text-muted);">
                <?php
                $rn=(float)$rx_power;
                if($rn>-20) echo '(Excellent)'; elseif($rn>-25) echo '(Good)';
                elseif($rn>-28) echo '(Fair)';  elseif($rn>-30) echo '(Weak)';
                else echo '(Critical)';
                ?>
            </span>
            <?php
            /* Signal bar: map -10 to -40 dBm → 100% to 0% */
            $pct = min(100,max(0,round(($rx_power+40)/30*100)));
            $bar_col = rxColor($rx_power);
            ?>
            <div class="rx-bar"><div class="rx-fill" style="width:<?=$pct?>%;background:<?=$bar_col?>;"></div></div>
        </span>
    </div>
    <?php endif; ?>
</div>

</div><!-- /grid -->

<!-- ── WiFi Settings (customer can change SSID / Password) ── -->
<div class="cr-card" style="margin-bottom:16px;">
    <div class="cr-head" style="border-left-color:var(--ds-violet);">
        <span><i class="fa fa-wifi" style="color:var(--ds-violet);margin-right:8px;"></i>WiFi Settings</span>
        <span style="font-size:12px;color:var(--text-muted);font-weight:400;"><?= count($wifi_bands) ?> band<?= count($wifi_bands)!==1?'s':'' ?></span>
    </div>
    <?php if (empty($wifi_bands)): ?>
    <div style="padding:30px;text-align:center;color:var(--text-muted);">
        <i class="fa fa-wifi-exclamation" style="font-size:28px;display:block;margin-bottom:8px;color:var(--ds-line-strong);"></i>
        No WiFi data available. Try refreshing.
    </div>
    <?php else: ?>
    <?php foreach ($wifi_bands as $band): ?>
    <div class="cr-wifi-band">
        <div class="cr-wifi-head">
            <div class="cr-wifi-title">
                <i class="fa fa-wifi" style="color:<?= str_contains((string)$band['band'],'5')?'var(--ds-warning)':'var(--ds-accent)' ?>;"></i>
                <?= htmlspecialchars($band['band']) ?> &nbsp;
                <span class="cp-badge cb-purple" style="font-size:9px;">Ch <?= htmlspecialchars($band['channel']) ?></span>
                <?php if (!$band['enabled']): ?>
                <span class="cp-badge cb-gray" style="font-size:9px;">Disabled</span>
                <?php endif; ?>
            </div>
            <span style="font-size:11.5px;color:var(--text-muted);">Slot <?= $band['slot'] ?></span>
        </div>

        <!-- Current WiFi info -->
        <div style="display:flex;gap:24px;margin-bottom:12px;flex-wrap:wrap;">
            <div>
                <div style="font-size:10.5px;font-weight:700;text-transform:uppercase;letter-spacing:.4px;color:var(--text-muted);margin-bottom:3px;">Network Name (SSID)</div>
                <div style="font-weight:700;color:var(--text-primary);font-size:14px;"><?= htmlspecialchars($band['ssid']) ?></div>
            </div>
            <div>
                <div style="font-size:10.5px;font-weight:700;text-transform:uppercase;letter-spacing:.4px;color:var(--text-muted);margin-bottom:3px;">Password</div>
                <div class="pass-blur" style="font-weight:600;font-family:monospace;font-size:14px;" title="Click to show/hide">
                    <?= htmlspecialchars($band['passkey'] ?: '(not available)') ?>
                </div>
                <div style="font-size:10px;color:var(--text-muted);margin-top:2px;">Click to reveal</div>
            </div>
        </div>

        <!-- Change WiFi form -->
        <div style="background:var(--bg-input);border:1px solid var(--border);border-radius:10px;padding:14px;">
            <div style="font-size:11.5px;font-weight:700;color:var(--text-muted);text-transform:uppercase;letter-spacing:.4px;margin-bottom:10px;">
                <i class="fa fa-pen" style="color:var(--ds-violet);"></i> Change WiFi Settings
            </div>
            <form method="post">
                <input type="hidden" name="wifi_slot" value="<?= $band['slot'] ?>">
                <div class="cr-wifi-form">
                    <div style="display:flex;flex-direction:column;gap:4px;flex:1;min-width:160px;">
                        <label style="font-size:11px;font-weight:600;color:var(--text-muted);text-transform:uppercase;letter-spacing:.4px;">New SSID</label>
                        <input type="text" name="new_ssid" class="cr-input"
                            value="<?= htmlspecialchars($band['ssid']) ?>"
                            placeholder="WiFi network name" maxlength="32">
                    </div>
                    <div style="display:flex;flex-direction:column;gap:4px;flex:1;min-width:160px;">
                        <label style="font-size:11px;font-weight:600;color:var(--text-muted);text-transform:uppercase;letter-spacing:.4px;">New Password (min 8 chars)</label>
                        <input type="text" name="new_pass" class="cr-input"
                            value="<?= htmlspecialchars($band['passkey']) ?>"
                            placeholder="WiFi password" minlength="8" maxlength="63">
                    </div>
                    <div style="display:flex;flex-direction:column;gap:4px;">
                        <label style="font-size:11px;font-weight:600;color:var(--text-muted);text-transform:uppercase;letter-spacing:.4px;">&nbsp;</label>
                        <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;">
                            <label style="display:flex;align-items:center;gap:5px;font-size:12px;color:var(--text-muted);cursor:pointer;">
                                <input type="checkbox" name="wifi_reboot" value="1" style="cursor:pointer;">
                                Restart after
                            </label>
                            <button type="submit" name="set_wifi" class="cp-btn cp-btn-primary cp-btn-sm"
                                onclick="return confirm('Apply new WiFi settings? Your devices will need to reconnect.')">
                                <i class="fa fa-floppy-disk"></i> Apply
                            </button>
                        </div>
                    </div>
                </div>
                <div style="font-size:11px;color:var(--text-muted);margin-top:8px;">
                    <i class="fa fa-circle-info" style="margin-right:4px;"></i>
                    After applying, all devices (phones, TVs, etc.) will need to reconnect with the new WiFi name/password.
                </div>
            <?php echo csrf_field(); ?>
</form>
        </div>
    </div>
    <?php endforeach; ?>
    <?php endif; ?>
</div>

<!-- ── Connected Devices ── -->
<?php if ($host_count > 0): ?>
<div class="cr-card">
    <div class="cr-head" style="border-left-color:var(--ds-info);">
        <span><i class="fa fa-laptop" style="color:var(--ds-info);margin-right:8px;"></i>Connected Devices</span>
        <span class="cp-badge cb-blue"><?= $host_count ?> device<?= $host_count!==1?'s':'' ?></span>
    </div>
    <div style="overflow-x:auto;">
    <table class="cr-hosts-table">
        <thead><tr>
            <th><i class="fa fa-ethernet" style="margin-right:4px;"></i> MAC</th>
            <th><i class="fa fa-globe" style="margin-right:4px;"></i> IP Address</th>
            <th><i class="fa fa-tag" style="margin-right:4px;"></i> Hostname</th>
            <th><i class="fa fa-wifi" style="margin-right:4px;"></i> Type</th>
        </tr></thead>
        <tbody>
        <?php foreach ((array)$hosts as $host): ?>
        <tr>
            <td style="font-family:monospace;font-size:11.5px;"><?= htmlspecialchars(dget($host,['MACAddress','_value'],'—')) ?></td>
            <td><code style="font-size:11.5px;background:color-mix(in srgb, var(--ds-brand) 8%, transparent);color:var(--ds-brand);padding:1px 6px;border-radius:4px;"><?= htmlspecialchars(dget($host,['IPAddress','_value'],'—')) ?></code></td>
            <td style="font-size:12px;"><?= htmlspecialchars(dget($host,['HostName','_value'],'—')) ?></td>
            <td style="font-size:12px;color:var(--text-muted);"><?= htmlspecialchars(dget($host,['InterfaceType','_value'],'—')) ?></td>
        </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    </div>
</div>
<?php endif; ?>

<!-- ── Restart section ── -->
<div class="cr-card">
    <div class="cr-head" style="border-left-color:var(--ds-warning);">
        <span><i class="fa fa-power-off" style="color:var(--ds-warning);margin-right:8px;"></i>Router Controls</span>
    </div>
    <div style="padding:16px 18px;display:flex;flex-direction:column;gap:14px;">
        <div style="display:flex;align-items:flex-start;gap:14px;padding:14px;background:color-mix(in srgb, var(--ds-warning) 7%, transparent);border:1px solid color-mix(in srgb, var(--ds-warning) 20%, transparent);border-radius:10px;">
            <i class="fa fa-rotate-right" style="color:var(--ds-warning);font-size:20px;margin-top:2px;flex-shrink:0;"></i>
            <div style="flex:1;">
                <div style="font-weight:700;color:var(--text-primary);margin-bottom:3px;">Restart Router</div>
                <div style="font-size:12.5px;color:var(--text-muted);margin-bottom:10px;">
                    Restarting clears temporary issues and refreshes the connection. Internet will be unavailable for 30–60 seconds.
                </div>
                <form method="post" style="margin:0;">
                    <button name="reboot" class="cp-btn cp-btn-sm" style="background:var(--ds-warning);color:var(--ds-ink-inverse);"
                        onclick="return confirm('Restart your router? You will lose internet for about 60 seconds.')">
                        <i class="fa fa-power-off"></i> Restart Now
                    </button>
                <?php echo csrf_field(); ?>
</form>
            </div>
        </div>
        <div style="display:flex;align-items:flex-start;gap:14px;padding:14px;background:color-mix(in srgb, var(--ds-accent) 6%, transparent);border:1px solid color-mix(in srgb, var(--ds-accent) 15%, transparent);border-radius:10px;">
            <i class="fa fa-circle-info" style="color:var(--ds-accent);font-size:20px;margin-top:2px;flex-shrink:0;"></i>
            <div>
                <div style="font-weight:700;color:var(--text-primary);margin-bottom:3px;">Having Issues?</div>
                <div style="font-size:12.5px;color:var(--text-muted);margin-bottom:10px;">
                    If restarting doesn't help, please contact our support team and we'll resolve it remotely.
                </div>
                <a href="ticket_new.php" class="cp-btn cp-btn-primary cp-btn-sm">
                    <i class="fa fa-headset"></i> Contact Support
                </a>
            </div>
        </div>
    </div>
</div>

<?php endif; /* genieData */ ?>

<script>
/* Password reveal on click */
document.querySelectorAll('.pass-blur').forEach(function(el) {
    el.addEventListener('click', function(){
        this.style.filter = this.style.filter === 'none' ? 'blur(4px)' : 'none';
    });
});
</script>

</main></body></html>
