<?php
require_once 'config.php';
require_once 'includes/auth.php';
requireModule('tr069');
requireView('tr069');
require_once __DIR__ . '/includes/csrf.php';
csrf_verify();
require_once 'includes/genieacs_api.php';
require_once 'includes/tr069_pppoe.php';

/* ── Helpers ─────────────────────────────────────────────────── */

/** Deep-get from nested array, return $default if any key missing */
function dget($arr, $keys, $default = null) {
    foreach ((array)$keys as $k) {
        if (!is_array($arr) || !array_key_exists($k, $arr)) return $default;
        $arr = $arr[$k];
    }
    return $arr ?? $default;
}

/** Get the _value from a GenieACS parameter node */
function gval($arr, $keys, $default = 'N/A') {
    $keys_with_val = array_merge((array)$keys, ['_value']);
    $v = dget($arr, $keys_with_val);
    return ($v !== null && $v !== '') ? $v : $default;
}

/** Format bytes */
function fmtBytes($b) {
    $b = (float)$b;
    if (!$b)            return '0 B';
    if ($b >= 1073741824) return round($b/1073741824,2) . ' GB';
    if ($b >= 1048576)    return round($b/1048576,2)    . ' MB';
    if ($b >= 1024)       return round($b/1024,2)       . ' KB';
    return $b . ' B';
}

/** Format uptime seconds */
function fmtUptime($s) {
    $s = (int)$s;
    if (!$s) return 'N/A';
    $d = floor($s/86400); $h = floor(($s%86400)/3600);
    $m = floor(($s%3600)/60);
    if ($d) return "{$d}d {$h}h {$m}m";
    if ($h) return "{$h}h {$m}m";
    return "{$m}m";
}

/** RX power colour */
function rxColor($rx) {
    if (!is_numeric($rx)) return '#94a3b8';
    if ($rx > -20)  return '#16a34a';
    if ($rx > -25)  return '#10b981';
    if ($rx > -28)  return '#f59e0b';
    if ($rx > -30)  return '#ef4444';
    return '#7f1d1d';
}

/* ── Load user ──────────────────────────────────────────────── */
if (!isset($username)) $username = $_GET['user'] ?? '';
$u_safe = $conn->real_escape_string($username);
$user   = $conn->query("SELECT * FROM customers WHERE username='$u_safe'")->fetch_assoc();
if (!$user) { echo '<p style="color:#ef4444;padding:20px;">User not found.</p>'; return; }

/* ── Find GenieACS device ───────────────────────────────────── */
$device        = null;
$genieData     = null;
$device_id     = trim($user['tr069_device_id'] ?? '');
$target_serial = strtoupper(preg_replace('/[\s\-]/','',$user['onu_serial'] ?? ''));
$link_msg      = '';

/* 1. If we have a stored device_id — fetch directly */
if ($device_id) {
    $raw = genieacs_request("/devices/" . rawurlencode($device_id), "GET");
    if (isset($raw['_id'])) {
        $genieData = $raw;
        $device    = $raw;
    }
}

/* 2. Fallback: search all devices by serial number */
if (!$genieData && $target_serial) {
    $all = genieacs_request("/devices?_limit=2000&_sort=-_lastInform", "GET");
    if (is_array($all)) {
        foreach ($all as $d) {
            /* GenieACS stores serial in _deviceId._SerialNumber */
            $ds = strtoupper(preg_replace('/[\s\-]/','', $d['_deviceId']['_SerialNumber'] ?? ''));
            if ($ds === $target_serial) {
                $device_id = $d['_id'];
                $genieData = $d;
                $device    = $d;
                /* Cache device_id */
                $did_esc = $conn->real_escape_string($device_id);
                $conn->query("UPDATE customers SET tr069_device_id='$did_esc' WHERE username='$u_safe'");
                $user['tr069_device_id'] = $device_id;
                $link_msg = 'Device auto-linked by serial number.';
                break;
            }
        }
    }
}

/* ── If device found, refresh important params ──────────────── */
if ($device_id && $genieData) {
    /* Trigger refresh of DeviceInfo + WAN + LAN from CPE */
    genieacs_request("/devices/$device_id/tasks", "POST", [
        "name"       => "refreshObject",
        "objectName" => "InternetGatewayDevice.DeviceInfo"
    ]);
    genieacs_request("/devices/$device_id/tasks", "POST", [
        "name"       => "refreshObject",
        "objectName" => "InternetGatewayDevice.WANDevice"
    ]);
    genieacs_request("/devices/$device_id/tasks", "POST", [
        "name"       => "refreshObject",
        "objectName" => "InternetGatewayDevice.LANDevice"
    ]);
}

/* ── Extract common device fields ───────────────────────────── */
$igd = $genieData['InternetGatewayDevice'] ?? [];

/* Device info */
$d_serial       = gval($igd, ['DeviceInfo','SerialNumber']);
$d_manufacturer = gval($igd, ['DeviceInfo','Manufacturer']);
$d_model        = gval($igd, ['DeviceInfo','ProductClass']);
$d_firmware     = gval($igd, ['DeviceInfo','SoftwareVersion']);
$d_hw_version   = gval($igd, ['DeviceInfo','HardwareVersion']);
$d_uptime       = gval($igd, ['DeviceInfo','UpTime'], 0);
$d_description  = gval($igd, ['DeviceInfo','Description']);
$d_oui          = $genieData['_deviceId']['_OUI'] ?? 'N/A';

/* Last inform time */
$last_inform_raw = $genieData['_lastInform'] ?? null;
$last_inform_ts  = $last_inform_raw ? strtotime($last_inform_raw) : 0;
$is_online       = ($last_inform_ts && (time() - $last_inform_ts) < 360);
$last_seen_str   = $last_inform_ts ? date('d M Y H:i:s', $last_inform_ts) : 'Never';

/* RX power — multiple vendor paths */
$rx_power = null;
$rx_paths = [
    ['WANDevice','1','X_CT-COM_EponInterfaceConfig','RXPower'],
    ['WANDevice','1','X_HW_EponInterfaceConfig','RXPower'],
    ['WANDevice','1','X_HW_GponInterfaceConfig','RXPower'],
    ['WANDevice','1','X_HW_OpticalInterface','RXPower'],
    ['WANDevice','1','X_ZTE-COM_GponInterfaceConfig','Rx_Level'],
    ['WANDevice','1','X_CMCC_GponInterfaceConfig','RxPower'],
];
foreach ($rx_paths as $rp) {
    $try = dget($igd, array_merge($rp, ['_value']));
    if ($try !== null) { $rx_power = $try; break; }
}

/* TX power */
$tx_power = null;
$tx_paths = [
    ['WANDevice','1','X_HW_GponInterfaceConfig','TXPower'],
    ['WANDevice','1','X_HW_EponInterfaceConfig','TXPower'],
    ['WANDevice','1','X_HW_OpticalInterface','TXPower'],
];
foreach ($tx_paths as $tp) {
    $try = dget($igd, array_merge($tp, ['_value']));
    if ($try !== null) { $tx_power = $try; break; }
}

/* WAN info — walk WANConnectionDevice to find active PPP connection */
$wan_ip    = 'N/A'; $wan_mask = 'N/A'; $wan_gw = 'N/A';
$dns1      = 'N/A'; $dns2     = 'N/A';
$ppp_user  = 'N/A'; $wan_dl = 0; $wan_ul = 0;
$wan_mac   = 'N/A'; $wan_type = 'N/A';

$wan_devices = $igd['WANDevice']['1']['WANConnectionDevice'] ?? [];
foreach ($wan_devices as $wdKey => $wanDev) {
    /* Check WANIPConnection */
    $ipConns = $wanDev['WANIPConnection'] ?? [];
    foreach ($ipConns as $conn_data) {
        if (strtolower(dget($conn_data, ['ConnectionStatus','_value'], '')) === 'connected') {
            $wan_ip   = gval($conn_data, ['ExternalIPAddress']);
            $wan_mask = gval($conn_data, ['SubnetMask']);
            $wan_gw   = gval($conn_data, ['DefaultGateway']);
            $dns1     = gval($conn_data, ['DNSServers']);
            $wan_dl   = dget($conn_data, ['Stats','EthernetBytesReceived','_value'], 0);
            $wan_ul   = dget($conn_data, ['Stats','EthernetBytesSent','_value'], 0);
            $wan_type = 'IPoE';
        }
    }
    /* Check WANPPPConnection */
    $pppConns = $wanDev['WANPPPConnection'] ?? [];
    foreach ($pppConns as $conn_data) {
        if (strtolower(dget($conn_data, ['ConnectionStatus','_value'], '')) === 'connected') {
            $wan_ip   = gval($conn_data, ['ExternalIPAddress']);
            $wan_gw   = gval($conn_data, ['DefaultGateway']);
            $dns1     = gval($conn_data, ['DNSServers']);
            $ppp_user = gval($conn_data, ['Username']);
            $wan_dl   = dget($conn_data, ['Stats','EthernetBytesReceived','_value'], 0);
            $wan_ul   = dget($conn_data, ['Stats','EthernetBytesSent','_value'], 0);
            $wan_type = 'PPPoE';
        }
    }
}

/* LAN / WiFi */
$lan_ip    = gval($igd, ['LANDevice','1','LANHostConfigManagement','IPInterface','1','IPInterfaceIPAddress'], 'N/A');
$lan_mask  = gval($igd, ['LANDevice','1','LANHostConfigManagement','IPInterface','1','IPInterfaceSubnetMask'], 'N/A');
$dhcp_start= gval($igd, ['LANDevice','1','LANHostConfigManagement','MinAddress']);
$dhcp_end  = gval($igd, ['LANDevice','1','LANHostConfigManagement','MaxAddress']);

/* Connected clients */
$hosts  = $igd['LANDevice']['1']['Hosts']['Host'] ?? [];
$host_count = is_array($hosts) ? count($hosts) : 0;

/* WiFi bands */
$wlans = $igd['LANDevice']['1']['WLANConfiguration'] ?? [];
$wifi_bands = [];
foreach ($wlans as $slot => $wlan) {
    if (!is_array($wlan)) continue;
    $ssid    = dget($wlan, ['SSID','_value']);
    $channel = dget($wlan, ['Channel','_value']);
    $band    = dget($wlan, ['OperatingFrequencyBand','_value']) ??
               ($channel && $channel <= 14 ? '2.4GHz' : '5GHz');
    $enabled = dget($wlan, ['Enable','_value'], true);
    $security= dget($wlan, ['BeaconType','_value'], 'WPA2');
    $passkey = dget($wlan, ['PreSharedKey','1','KeyPassphrase','_value'])
            ?? dget($wlan, ['KeyPassphrase','_value'], '');
    if ($ssid) {
        $wifi_bands[] = [
            'slot'     => $slot,
            'ssid'     => $ssid,
            'password' => $passkey,
            'channel'  => $channel ?? 'Auto',
            'band'     => $band ?? 'Unknown',
            'enabled'  => $enabled,
            'security' => $security,
        ];
    }
}

/* ── Handle POST actions ────────────────────────────────────── */
$action_msg = '';
$action_type = 'success';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $device_id) {

    /* Reboot */
    if (isset($_POST['reboot'])) {
        $r = genieacs_request("/devices/$device_id/tasks", "POST", ["name" => "reboot"]);
        $action_msg  = isset($r['error']) ? '❌ Reboot failed: '.$r['error'] : '✅ Reboot command sent to device.';
        $action_type = isset($r['error']) ? 'danger' : 'success';
    }

    /* Factory Reset */
    if (isset($_POST['factory_reset'])) {
        $r = genieacs_request("/devices/$device_id/tasks", "POST", ["name" => "factoryReset"]);
        $action_msg  = isset($r['error']) ? '❌ Factory reset failed.' : '⚠️ Factory reset initiated. Device will reboot.';
        $action_type = isset($r['error']) ? 'danger' : 'warning';
    }

    /* Refresh from device */
    if (isset($_POST['refresh_device'])) {
        foreach (['InternetGatewayDevice.DeviceInfo','InternetGatewayDevice.WANDevice','InternetGatewayDevice.LANDevice'] as $obj) {
            genieacs_request("/devices/$device_id/tasks", "POST", ["name"=>"refreshObject","objectName"=>$obj]);
        }
        $action_msg = '✅ Refresh triggered. Data will update in a few seconds.';
    }

    /* Set WiFi */
    if (isset($_POST['set_wifi'])) {
        $params = [];
        $new_ssid = trim($_POST['new_ssid'] ?? '');
        $new_pass = trim($_POST['new_pass'] ?? '');
        $slot     = (int)($_POST['wifi_slot'] ?? 1);

        if ($new_ssid) $params[] = ["InternetGatewayDevice.LANDevice.1.WLANConfiguration.$slot.SSID", $new_ssid, "xsd:string"];
        if ($new_pass) $params[] = ["InternetGatewayDevice.LANDevice.1.WLANConfiguration.$slot.PreSharedKey.1.KeyPassphrase", $new_pass, "xsd:string"];

        if ($params) {
            $r = genieacs_request("/devices/$device_id/tasks", "POST", [
                "name" => "setParameterValues",
                "parameterValues" => $params
            ]);
            if (isset($_POST['wifi_reboot'])) {
                genieacs_request("/devices/$device_id/tasks", "POST", ["name" => "reboot"]);
            }
            /* Update DB */
            if ($new_ssid || $new_pass) {
                $s = $conn->prepare("UPDATE customers SET wifi_ssid=?, wifi_password=? WHERE username=?");
                $s->bind_param("sss", $new_ssid, $new_pass, $username);
                $s->execute();
            }
            $action_msg = isset($r['error']) ? '❌ WiFi update failed: '.$r['error'] : '✅ WiFi settings updated.';
        } else {
            $action_msg = '⚠️ No changes to apply.'; $action_type = 'warning';
        }
    }

    /* Push PPPoE */
    if (isset($_POST['push_pppoe'])) {
        $pp_user        = trim($_POST['pppoe_user'] ?? $username);
        $pp_pass        = trim($_POST['pppoe_pass'] ?? '');
        $pp_vlan_enable = isset($_POST['vlan_enabled']);
        $pp_vlan_id     = (int)($_POST['vlan_id']  ?? 0);
        $pp_vlan_prio   = (int)($_POST['vlan_prio'] ?? 0);

        if ($pp_user && $pp_pass) {
            $wan_path = "InternetGatewayDevice.WANDevice.1.WANConnectionDevice.1.WANPPPConnection.1";

            /* Base PPPoE params */
            $params = [
                ["$wan_path.Username",       $pp_user,         "xsd:string"],
                ["$wan_path.Password",       $pp_pass,         "xsd:string"],
                ["$wan_path.Enable",         "true",           "xsd:boolean"],
                ["$wan_path.ConnectionType", "PPPoE_Bridged",  "xsd:string"],
            ];

            /* VLAN params — if enabled */
            if ($pp_vlan_enable && $pp_vlan_id > 0) {
                $eth_path = "InternetGatewayDevice.WANDevice.1.WANConnectionDevice.1";
                $params[] = ["$eth_path.WANEthernetInterfaceConfig.Enable", "true",  "xsd:boolean"];
                /* Common VLAN paths (Huawei/ZTE/TP-Link style) */
                $vlan_paths = [
                    "InternetGatewayDevice.WANDevice.1.WANConnectionDevice.1.WANEthernetInterfaceConfig.X_HW_VLAN.VLANEnable",
                    "InternetGatewayDevice.WANDevice.1.WANConnectionDevice.1.WANEthernetInterfaceConfig.X_ZTE-COM_VLAN.VLANEnable",
                    "InternetGatewayDevice.WANDevice.1.X_CT-COM_VLANID",
                ];
                /* Push VLAN ID */
                $vlan_id_paths = [
                    "InternetGatewayDevice.WANDevice.1.WANConnectionDevice.1.WANEthernetInterfaceConfig.X_HW_VLAN.VLANID",
                    "InternetGatewayDevice.WANDevice.1.WANConnectionDevice.1.WANEthernetInterfaceConfig.X_ZTE-COM_VLAN.VLANID",
                ];
                foreach ($vlan_paths    as $vp) $params[] = [$vp, "true", "xsd:boolean"];
                foreach ($vlan_id_paths as $vp) $params[] = [$vp, (string)$pp_vlan_id, "xsd:unsignedInt"];
                if ($pp_vlan_prio > 0) {
                    $params[] = ["InternetGatewayDevice.WANDevice.1.WANConnectionDevice.1.WANEthernetInterfaceConfig.X_HW_VLAN.VLANPriority", (string)$pp_vlan_prio, "xsd:unsignedInt"];
                }
                /* Save VLAN ID to customer record */
                $conn->query("UPDATE customers SET vlan='$pp_vlan_id' WHERE username='$u_safe'");
            } else {
                /* VLAN disabled — clear VLAN params */
                $params[] = ["InternetGatewayDevice.WANDevice.1.WANConnectionDevice.1.WANEthernetInterfaceConfig.X_HW_VLAN.VLANEnable",     "false", "xsd:boolean"];
                $params[] = ["InternetGatewayDevice.WANDevice.1.WANConnectionDevice.1.WANEthernetInterfaceConfig.X_ZTE-COM_VLAN.VLANEnable", "false", "xsd:boolean"];
            }

            $r = genieacs_request("/devices/$device_id/tasks", "POST", [
                "name"            => "setParameterValues",
                "parameterValues" => $params,
            ]);
            genieacs_request("/devices/$device_id/tasks", "POST", ["name" => "reboot"]);
            $vlan_note = ($pp_vlan_enable && $pp_vlan_id > 0) ? " VLAN $pp_vlan_id applied." : " No VLAN.";
            $action_msg  = isset($r['error']) ? '❌ PPPoE push failed: '.$r['error'] : "✅ PPPoE credentials pushed.$vlan_note Device rebooting.";
            $action_type = isset($r['error']) ? 'danger' : 'success';
        } else {
            $action_msg = '⚠️ PPPoE username and password required.'; $action_type = 'warning';
        }
    }

    /* Link device manually */
    if (isset($_POST['link_device'])) {
        $new_did = trim($_POST['manual_device_id'] ?? '');
        if ($new_did) {
            $ned = $conn->real_escape_string($new_did);
            $conn->query("UPDATE customers SET tr069_device_id='$ned' WHERE username='$u_safe'");
            $device_id = $new_did;
            $action_msg = '✅ Device linked. Reload to refresh data.';
        }
    }

    /* Unlink device */
    if (isset($_POST['unlink_device'])) {
        $conn->query("UPDATE customers SET tr069_device_id='' WHERE username='$u_safe'");
        $device_id = '';
        $genieData = null;
        $action_msg = '✅ Device unlinked.';
        $action_type = 'warning';
    }
}
?>

<style>
/* ── Router Info page — matches user_view overview style ── */

.ri-wrap { font-family: var(--font-sans, 'Inter', sans-serif); }

/* Status bar */
.ri-status-bar {
    display: flex;
    align-items: center;
    gap: 12px;
    padding: 12px 18px;
    background: var(--bg-card, #fff);
    border: 1px solid var(--border-color, #e2e8f0);
    border-radius: 12px;
    margin-bottom: 16px;
    flex-wrap: wrap;
    box-shadow: var(--shadow-sm, 0 1px 4px rgba(0,0,0,.07));
}

/* Info cards grid */
.ri-grid {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(320px, 1fr));
    gap: 16px;
    margin-bottom: 16px;
}

.ri-grid-3 {
    grid-template-columns: repeat(auto-fit, minmax(200px, 1fr));
}

/* Card */
.ri-card {
    background: var(--bg-card, #fff);
    border: 1px solid var(--border-color, #e2e8f0);
    border-radius: 14px;
    overflow: hidden;
    box-shadow: var(--shadow-sm, 0 1px 4px rgba(0,0,0,.07));
}

.ri-card-head {
    display: flex;
    align-items: center;
    justify-content: space-between;
    padding: 13px 18px;
    border-bottom: 1px solid var(--border-color, #e2e8f0);
    font-weight: 700;
    font-size: 13.5px;
    color: var(--text-primary, #1e293b);
}

.ri-card-head i { margin-right: 8px; }
.ri-card-head-actions { display: flex; gap: 6px; }

/* Info row */
.ri-row {
    display: flex;
    align-items: center;
    padding: 9px 18px;
    border-bottom: 1px solid var(--border-color, #f1f5f9);
    gap: 10px;
    font-size: 13px;
    min-height: 38px;
}
.ri-row:last-child { border-bottom: none; }

.ri-label {
    color: var(--text-muted, #94a3b8);
    font-weight: 500;
    min-width: 130px;
    display: flex;
    align-items: center;
    gap: 6px;
    flex-shrink: 0;
    font-size: 12.5px;
}

.ri-label i { width: 14px; text-align: center; color: #94a3b8; font-size: 12px; }

.ri-value {
    color: var(--text-primary, #1e293b);
    font-weight: 600;
    flex: 1;
    word-break: break-all;
    font-size: 13px;
}

.ri-value code {
    background: rgba(59,130,246,0.08);
    color: #2563eb;
    padding: 1px 7px;
    border-radius: 5px;
    font-size: 12px;
    font-family: 'JetBrains Mono', monospace;
}

/* Stat mini cards */
.ri-stats {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(140px, 1fr));
    gap: 10px;
    padding: 14px 18px;
}

.ri-stat {
    background: var(--bg-table-row-alt, #f8fafc);
    border: 1px solid var(--border-color, #e2e8f0);
    border-radius: 10px;
    padding: 12px 14px;
    display: flex;
    align-items: center;
    gap: 10px;
}

.ri-stat-icon {
    width: 36px; height: 36px;
    border-radius: 9px;
    display: flex; align-items: center; justify-content: center;
    font-size: 15px; flex-shrink: 0;
}

.ri-stat-val { font-size: 16px; font-weight: 700; color: var(--text-primary, #1e293b); line-height: 1; }
.ri-stat-lbl { font-size: 10.5px; color: var(--text-muted, #94a3b8); font-weight: 600; text-transform: uppercase; letter-spacing: 0.4px; margin-top: 3px; }

/* Alert */
.ri-alert {
    padding: 10px 16px;
    border-radius: 10px;
    margin-bottom: 14px;
    font-size: 13px;
    display: flex;
    align-items: center;
    gap: 10px;
    border: 1px solid;
}
.ria-success { background: rgba(16,185,129,0.1); color: #10b981; border-color: rgba(16,185,129,0.25); }
.ria-danger  { background: rgba(239,68,68,0.1);  color: #ef4444; border-color: rgba(239,68,68,0.25); }
.ria-warning { background: rgba(245,158,11,0.1); color: #f59e0b; border-color: rgba(245,158,11,0.25); }
.ria-info    { background: rgba(59,130,246,0.1);  color: #3b82f6; border-color: rgba(59,130,246,0.25); }

/* Action button */
.ri-btn {
    display: inline-flex; align-items: center; gap: 6px;
    padding: 6px 13px;
    border-radius: 8px;
    font-size: 12px; font-weight: 600;
    border: none; cursor: pointer;
    text-decoration: none;
    transition: all 0.15s;
    font-family: inherit;
}
.rib-blue   { background: #dbeafe; color: #1d4ed8; }
.rib-green  { background: #dcfce7; color: #16a34a; }
.rib-red    { background: #fee2e2; color: #dc2626; }
.rib-orange { background: #ffedd5; color: #c2410c; }
.rib-gray   { background: var(--bg-table-row-alt,#f8fafc); color: var(--text-secondary,#64748b); border: 1px solid var(--border-color,#e2e8f0); }
.ri-btn:hover { filter: brightness(0.92); transform: translateY(-1px); text-decoration: none; }

/* WiFi band card */
.wifi-band {
    padding: 14px 18px;
    border-bottom: 1px solid var(--border-color, #f1f5f9);
}
.wifi-band:last-child { border-bottom: none; }
.wifi-band-head {
    display: flex; align-items: center; justify-content: space-between;
    margin-bottom: 10px;
}
.wifi-band-title { font-size: 13px; font-weight: 700; color: var(--text-primary); display: flex; align-items: center; gap: 7px; }
.wifi-form-row   { display: flex; gap: 8px; align-items: center; flex-wrap: wrap; margin-bottom: 8px; }
.wifi-input {
    flex: 1; min-width: 140px;
    padding: 7px 11px;
    border-radius: 8px;
    border: 1.5px solid var(--border-color, #e2e8f0);
    background: var(--bg-input, #f8fafc);
    color: var(--text-primary, #1e293b);
    font-size: 12.5px;
    font-family: inherit;
    outline: none;
}
.wifi-input:focus { border-color: #3b82f6; box-shadow: 0 0 0 3px rgba(59,130,246,0.13); }

/* Hosts table */
.hosts-table { width: 100%; border-collapse: collapse; font-size: 12px; }
.hosts-table th { padding: 8px 12px; text-align: left; background-color:transparent;background-image:var(--ds-grad-table-head); color:var(--ds-brand-active); font-size: 10.5px; text-transform: uppercase; letter-spacing: 0.4px; }
.hosts-table td { padding: 8px 12px; border-bottom: 1px solid var(--border-table, #f1f5f9); color: var(--text-table, #1e293b); background: var(--bg-table-row, #fff); }
.hosts-table tr:last-child td { border-bottom: none; }
.hosts-table tr:hover td { background: var(--bg-table-row-hover, #f0f7ff); }

/* Offline / no-device state */
.ri-empty {
    text-align: center;
    padding: 50px 20px;
    color: var(--text-muted, #94a3b8);
}
.ri-empty i { font-size: 48px; display: block; margin-bottom: 14px; color: #cbd5e1; }

/* Pass-reveal */
.pass-blur { filter: blur(4px); cursor: pointer; transition: filter 0.2s; display: inline; }
.pass-blur:hover { filter: none; }

@media (max-width: 768px) {
    .ri-grid { grid-template-columns: 1fr; }
}
</style>

<div class="ri-wrap">

<?php if ($action_msg): ?>
<div class="ri-alert ria-<?= $action_type ?>">
    <i class="fa fa-<?= $action_type==='success'?'check-circle':($action_type==='danger'?'circle-exclamation':'triangle-exclamation') ?>"></i>
    <?= htmlspecialchars($action_msg) ?>
</div>
<?php endif; ?>

<?php if ($link_msg): ?>
<div class="ri-alert ria-info"><i class="fa fa-link"></i> <?= htmlspecialchars($link_msg) ?></div>
<?php endif; ?>

<!-- ── Status bar ── -->
<div class="ri-status-bar">
    <!-- ONU/Device online status -->
    <div style="display:flex;align-items:center;gap:8px;">
        <?php if ($genieData && $is_online): ?>
        <span style="display:inline-flex;align-items:center;gap:5px;background:#dcfce7;color:#16a34a;
            padding:4px 12px;border-radius:20px;font-size:12px;font-weight:700;">
            <i class="fa fa-circle" style="font-size:7px;"></i> Device Online
        </span>
        <?php elseif ($genieData): ?>
        <span style="display:inline-flex;align-items:center;gap:5px;background:#fee2e2;color:#dc2626;
            padding:4px 12px;border-radius:20px;font-size:12px;font-weight:700;">
            <i class="fa fa-circle" style="font-size:7px;"></i> Device Offline
        </span>
        <?php else: ?>
        <span style="background:#f1f5f9;color:#64748b;padding:4px 12px;border-radius:20px;font-size:12px;font-weight:700;">
            <i class="fa fa-unlink" style="margin-right:4px;"></i> No Device Linked
        </span>
        <?php endif; ?>
    </div>

    <?php if ($genieData): ?>
    <div style="font-size:12px;color:var(--text-muted);">
        <i class="fa fa-clock" style="margin-right:4px;"></i>
        Last seen: <strong style="color:var(--text-primary);"><?= $last_seen_str ?></strong>
    </div>
    <div style="font-size:12px;color:var(--text-muted);">
        <i class="fa fa-fingerprint" style="margin-right:4px;"></i>
        <code style="font-size:11px;background:rgba(59,130,246,0.08);color:#2563eb;padding:1px 6px;border-radius:4px;"><?= htmlspecialchars($device_id) ?></code>
    </div>
    <?php endif; ?>

    <!-- Action buttons in status bar -->
    <div style="margin-left:auto;display:flex;gap:6px;flex-wrap:wrap;">
        <?php if ($genieData): ?>
        <form method="post" style="margin:0;">
            <button name="refresh_device" class="ri-btn rib-blue" title="Pull fresh data from device">
                <i class="fa fa-rotate-right"></i> Refresh
            </button>
        <?php echo csrf_field(); ?>
</form>
        <form method="post" style="margin:0;">
            <button name="reboot" class="ri-btn rib-orange"
                onclick="return confirm('Reboot the device now?')">
                <i class="fa fa-power-off"></i> Reboot
            </button>
        <?php echo csrf_field(); ?>
</form>
        <form method="post" style="margin:0;">
            <button name="unlink_device" class="ri-btn rib-gray"
                onclick="return confirm('Unlink this device from the customer?')">
                <i class="fa fa-unlink"></i> Unlink
            </button>
        <?php echo csrf_field(); ?>
</form>
        <form method="post" style="margin:0;">
            <button name="factory_reset" class="ri-btn rib-red"
                onclick="return confirm('⚠️ This will FACTORY RESET the device and erase all settings. Continue?')">
                <i class="fa fa-triangle-exclamation"></i> Factory Reset
            </button>
        <?php echo csrf_field(); ?>
</form>
        <?php else: ?>
        <!-- Manual link form -->
        <form method="post" style="display:flex;gap:6px;align-items:center;margin:0;">
            <input type="text" name="manual_device_id"
                placeholder="GenieACS device ID"
                style="padding:6px 11px;border-radius:8px;border:1.5px solid var(--border-color);
                       background:var(--bg-input);color:var(--text-primary);font-size:12px;
                       font-family:inherit;outline:none;min-width:240px;">
            <button name="link_device" class="ri-btn rib-blue">
                <i class="fa fa-link"></i> Link Device
            </button>
        <?php echo csrf_field(); ?>
</form>
        <?php endif; ?>
    </div>
</div>

<?php if (!$genieData): ?>
<!-- ── No device linked ── -->
<div class="ri-card">
    <div class="ri-empty">
        <i class="fa fa-router"></i>
        <strong style="font-size:16px;display:block;margin-bottom:8px;color:var(--text-primary);">No TR-069 Device Linked</strong>
        <p style="font-size:13px;max-width:400px;margin:0 auto;">
            <?php if ($target_serial): ?>
            ONU serial <code style="background:rgba(59,130,246,0.1);color:#2563eb;padding:2px 8px;border-radius:5px;"><?= htmlspecialchars($target_serial) ?></code>
            was not found in GenieACS.
            Make sure the ONT is online and connected to the ACS server
            (<code style="font-size:11px;">http://127.0.0.1:7557</code>).
            <?php else: ?>
            No ONU serial number is set for this customer. Set the ONU serial in the customer profile first, or manually enter the GenieACS device ID above.
            <?php endif; ?>
        </p>
    </div>
</div>

<?php else: ?>

<!-- ── Device found: show all info ── -->

<!-- Quick stat chips -->
<div class="ri-stats" style="background:var(--bg-card);border:1px solid var(--border-color);border-radius:14px;margin-bottom:16px;box-shadow:var(--shadow-sm);">
    <div class="ri-stat">
        <div class="ri-stat-icon" style="background:#dbeafe;color:#1d4ed8;"><i class="fa fa-microchip"></i></div>
        <div>
            <div class="ri-stat-val"><?= htmlspecialchars($d_model !== 'N/A' ? $d_model : $d_manufacturer) ?></div>
            <div class="ri-stat-lbl">Device Model</div>
        </div>
    </div>
    <div class="ri-stat">
        <div class="ri-stat-icon" style="background:#dcfce7;color:#16a34a;"><i class="fa fa-clock"></i></div>
        <div>
            <div class="ri-stat-val"><?= fmtUptime($d_uptime) ?></div>
            <div class="ri-stat-lbl">Uptime</div>
        </div>
    </div>
    <div class="ri-stat">
        <div class="ri-stat-icon" style="background:<?= $wan_ip !== 'N/A' ? '#dcfce7' : '#f1f5f9' ?>;color:<?= $wan_ip !== 'N/A' ? '#16a34a' : '#64748b' ?>;"><i class="fa fa-globe"></i></div>
        <div>
            <div class="ri-stat-val" style="font-size:13px;"><?= htmlspecialchars($wan_ip) ?></div>
            <div class="ri-stat-lbl">WAN IP</div>
        </div>
    </div>
    <?php if ($rx_power !== null): ?>
    <div class="ri-stat">
        <div class="ri-stat-icon" style="background:#fef9c3;color:#92400e;"><i class="fa fa-signal"></i></div>
        <div>
            <div class="ri-stat-val" style="color:<?= rxColor($rx_power) ?>;"><?= $rx_power ?> dBm</div>
            <div class="ri-stat-lbl">RX Power</div>
        </div>
    </div>
    <?php endif; ?>
    <div class="ri-stat">
        <div class="ri-stat-icon" style="background:#ede9fe;color:#6d28d9;"><i class="fa fa-wifi"></i></div>
        <div>
            <div class="ri-stat-val"><?= count($wifi_bands) ?></div>
            <div class="ri-stat-lbl">WiFi Bands</div>
        </div>
    </div>
    <div class="ri-stat">
        <div class="ri-stat-icon" style="background:#cffafe;color:#0e7490;"><i class="fa fa-laptop"></i></div>
        <div>
            <div class="ri-stat-val"><?= $host_count ?></div>
            <div class="ri-stat-lbl">Connected Clients</div>
        </div>
    </div>
</div>

<!-- Main 2-column grid -->
<div class="ri-grid">

<!-- ── Card 1: Device Info ── -->
<div class="ri-card">
    <div class="ri-card-head" style="border-left:4px solid #3b82f6;">
        <span><i class="fa fa-microchip" style="color:#3b82f6;"></i> Device Information</span>
    </div>
    <div>
        <div class="ri-row">
            <span class="ri-label"><i class="fa fa-tag"></i> Manufacturer</span>
            <span class="ri-value"><?= htmlspecialchars($d_manufacturer) ?></span>
        </div>
        <div class="ri-row">
            <span class="ri-label"><i class="fa fa-cube"></i> Model</span>
            <span class="ri-value"><?= htmlspecialchars($d_model) ?></span>
        </div>
        <div class="ri-row">
            <span class="ri-label"><i class="fa fa-barcode"></i> Serial Number</span>
            <span class="ri-value"><code><?= htmlspecialchars($d_serial) ?></code></span>
        </div>
        <div class="ri-row">
            <span class="ri-label"><i class="fa fa-code-branch"></i> Firmware</span>
            <span class="ri-value"><?= htmlspecialchars($d_firmware) ?></span>
        </div>
        <div class="ri-row">
            <span class="ri-label"><i class="fa fa-microchip"></i> Hardware Rev.</span>
            <span class="ri-value"><?= htmlspecialchars($d_hw_version) ?></span>
        </div>
        <div class="ri-row">
            <span class="ri-label"><i class="fa fa-clock"></i> Uptime</span>
            <span class="ri-value" style="color:#10b981;"><?= fmtUptime($d_uptime) ?></span>
        </div>
        <div class="ri-row">
            <span class="ri-label"><i class="fa fa-fingerprint"></i> OUI</span>
            <span class="ri-value"><?= htmlspecialchars($d_oui) ?></span>
        </div>
        <div class="ri-row">
            <span class="ri-label"><i class="fa fa-satellite-dish"></i> Last Inform</span>
            <span class="ri-value" style="font-size:12px;"><?= $last_seen_str ?></span>
        </div>
    </div>
</div>

<!-- ── Card 2: WAN / Network ── -->
<div class="ri-card">
    <div class="ri-card-head" style="border-left:4px solid #10b981;">
        <span><i class="fa fa-globe" style="color:#10b981;"></i> WAN / Internet</span>
    </div>
    <div>
        <div class="ri-row">
            <span class="ri-label"><i class="fa fa-plug"></i> Connection Type</span>
            <span class="ri-value">
                <span style="background:<?= $wan_type==='PPPoE'?'#dbeafe':'#dcfce7' ?>;
                    color:<?= $wan_type==='PPPoE'?'#1d4ed8':'#16a34a' ?>;
                    padding:2px 9px;border-radius:10px;font-size:11px;font-weight:700;">
                    <?= htmlspecialchars($wan_type) ?>
                </span>
            </span>
        </div>
        <div class="ri-row">
            <span class="ri-label"><i class="fa fa-globe"></i> WAN IP</span>
            <span class="ri-value"><code><?= htmlspecialchars($wan_ip) ?></code></span>
        </div>
        <div class="ri-row">
            <span class="ri-label"><i class="fa fa-network-wired"></i> Gateway</span>
            <span class="ri-value"><code><?= htmlspecialchars($wan_gw) ?></code></span>
        </div>
        <div class="ri-row">
            <span class="ri-label"><i class="fa fa-server"></i> DNS Server</span>
            <span class="ri-value"><code><?= htmlspecialchars($dns1) ?></code></span>
        </div>
        <?php if ($ppp_user !== 'N/A'): ?>
        <div class="ri-row">
            <span class="ri-label"><i class="fa fa-user"></i> PPPoE User</span>
            <span class="ri-value"><?= htmlspecialchars($ppp_user) ?></span>
        </div>
        <?php endif; ?>
        <div class="ri-row">
            <span class="ri-label"><i class="fa fa-arrow-down" style="color:#3b82f6;"></i> Download</span>
            <span class="ri-value" style="color:#2563eb;"><?= fmtBytes($wan_dl) ?></span>
        </div>
        <div class="ri-row">
            <span class="ri-label"><i class="fa fa-arrow-up" style="color:#10b981;"></i> Upload</span>
            <span class="ri-value" style="color:#16a34a;"><?= fmtBytes($wan_ul) ?></span>
        </div>
        <div class="ri-row">
            <span class="ri-label"><i class="fa fa-house"></i> LAN IP</span>
            <span class="ri-value"><code><?= htmlspecialchars($lan_ip) ?></code></span>
        </div>
        <div class="ri-row">
            <span class="ri-label"><i class="fa fa-mask-face"></i> DHCP Range</span>
            <span class="ri-value" style="font-size:12px;">
                <code><?= htmlspecialchars($dhcp_start) ?></code>
                →
                <code><?= htmlspecialchars($dhcp_end) ?></code>
            </span>
        </div>
        <?php if ($rx_power !== null): ?>
        <div class="ri-row">
            <span class="ri-label"><i class="fa fa-signal"></i> RX Power</span>
            <span class="ri-value">
                <span style="color:<?= rxColor($rx_power) ?>;font-weight:700;font-size:14px;">
                    <?= $rx_power ?> dBm
                </span>
                <span style="font-size:11px;color:var(--text-muted);margin-left:6px;">
                    <?php
                    $rx_num = (float)$rx_power;
                    if ($rx_num > -20)    echo '(Excellent)';
                    elseif ($rx_num > -25) echo '(Good)';
                    elseif ($rx_num > -28) echo '(Fair)';
                    elseif ($rx_num > -30) echo '(Weak)';
                    else                   echo '(Critical)';
                    ?>
                </span>
            </span>
        </div>
        <?php endif; ?>
        <?php if ($tx_power !== null): ?>
        <div class="ri-row">
            <span class="ri-label"><i class="fa fa-broadcast-tower"></i> TX Power</span>
            <span class="ri-value" style="font-weight:700;"><?= $tx_power ?> dBm</span>
        </div>
        <?php endif; ?>
    </div>
</div>

</div><!-- /ri-grid -->

<!-- ── WiFi Bands Card ── -->
<div class="ri-card" style="margin-bottom:16px;">
    <div class="ri-card-head" style="border-left:4px solid #8b5cf6;">
        <span><i class="fa fa-wifi" style="color:#8b5cf6;"></i> WiFi Configuration</span>
        <span style="font-size:12px;color:var(--text-muted);font-weight:400;"><?= count($wifi_bands) ?> band<?= count($wifi_bands)!==1?'s':'' ?> detected</span>
    </div>
    <?php if (empty($wifi_bands)): ?>
    <div class="ri-row" style="justify-content:center;color:var(--text-muted);">
        <i class="fa fa-wifi-exclamation" style="margin-right:6px;"></i> No WiFi data available from device
    </div>
    <?php else: ?>
    <?php foreach ($wifi_bands as $band): ?>
    <div class="wifi-band">
        <div class="wifi-band-head">
            <div class="wifi-band-title">
                <i class="fa fa-wifi" style="color:<?= str_contains((string)$band['band'],'5')?'#f59e0b':'#3b82f6' ?>;"></i>
                <?= htmlspecialchars($band['band']) ?>
                <span style="background:rgba(139,92,246,0.1);color:#6d28d9;padding:1px 8px;border-radius:10px;font-size:10px;font-weight:700;">
                    Slot <?= $band['slot'] ?>
                </span>
                <?php if (!$band['enabled']): ?>
                <span style="background:#f1f5f9;color:#64748b;padding:1px 8px;border-radius:10px;font-size:10px;font-weight:700;">DISABLED</span>
                <?php endif; ?>
            </div>
            <div style="font-size:11.5px;color:var(--text-muted);">
                Ch. <?= htmlspecialchars($band['channel']) ?> · <?= htmlspecialchars($band['security']) ?>
            </div>
        </div>
        <!-- Current values -->
        <div style="display:flex;gap:20px;margin-bottom:10px;flex-wrap:wrap;">
            <div>
                <div style="font-size:10.5px;color:var(--text-muted);font-weight:600;text-transform:uppercase;letter-spacing:0.4px;margin-bottom:3px;">Current SSID</div>
                <div style="font-weight:700;color:var(--text-primary);"><?= htmlspecialchars($band['ssid']) ?></div>
            </div>
            <div>
                <div style="font-size:10.5px;color:var(--text-muted);font-weight:600;text-transform:uppercase;letter-spacing:0.4px;margin-bottom:3px;">Password</div>
                <div class="pass-blur" style="font-weight:600;font-family:monospace;" title="Click to reveal">
                    <?= htmlspecialchars($band['password'] ?: '••••••••') ?>
                </div>
            </div>
        </div>
        <!-- Edit form -->
        <form method="post">
            <input type="hidden" name="wifi_slot" value="<?= $band['slot'] ?>">
            <div class="wifi-form-row">
                <input type="text" name="new_ssid" class="wifi-input"
                    value="<?= htmlspecialchars($band['ssid']) ?>"
                    placeholder="New SSID">
                <input type="text" name="new_pass" class="wifi-input"
                    value="<?= htmlspecialchars($band['password']) ?>"
                    placeholder="New Password">
                <label style="display:flex;align-items:center;gap:5px;font-size:12px;color:var(--text-muted);white-space:nowrap;cursor:pointer;">
                    <input type="checkbox" name="wifi_reboot" value="1"> Reboot after
                </label>
                <button type="submit" name="set_wifi" class="ri-btn rib-blue">
                    <i class="fa fa-floppy-disk"></i> Apply
                </button>
            </div>
        <?php echo csrf_field(); ?>
</form>
    </div>
    <?php endforeach; ?>
    <?php endif; ?>
</div>

<!-- ── Push PPPoE Card ── -->
<div class="ri-card" style="margin-bottom:16px;">
    <div class="ri-card-head" style="border-left:4px solid #f59e0b;">
        <span><i class="fa fa-plug" style="color:#f59e0b;"></i> Push PPPoE to Device</span>
        <span style="font-size:12px;color:var(--text-muted);font-weight:400;">Pushes via TR-069 &amp; reboots</span>
    </div>
    <div style="padding:16px 18px;">
        <form method="post" id="pppoeForm">

            <!-- PPPoE credentials row -->
            <div style="display:grid;grid-template-columns:1fr 1fr;gap:12px;margin-bottom:16px;">
                <div>
                    <label class="ri-field-label">
                        <i class="fa fa-user" style="color:#64748b;"></i> PPPoE Username
                    </label>
                    <input type="text" name="pppoe_user" class="wifi-input" style="width:100%;"
                        value="<?= htmlspecialchars($username) ?>" placeholder="PPPoE username">
                </div>
                <div>
                    <label class="ri-field-label">
                        <i class="fa fa-key" style="color:#64748b;"></i> PPPoE Password
                    </label>
                    <input type="text" name="pppoe_pass" class="wifi-input" style="width:100%;"
                        placeholder="PPPoE password">
                </div>
            </div>

            <!-- VLAN toggle -->
            <div style="background:var(--bg-input,#f8fafc);border:1.5px solid var(--border-color);border-radius:10px;overflow:hidden;margin-bottom:14px;">

                <!-- Toggle header -->
                <div style="display:flex;align-items:center;justify-content:space-between;padding:12px 16px;cursor:pointer;"
                     onclick="toggleVlan()">
                    <div style="display:flex;align-items:center;gap:10px;">
                        <i class="fa fa-network-wired" style="color:#8b5cf6;font-size:15px;"></i>
                        <div>
                            <div style="font-size:13px;font-weight:700;color:var(--text-primary);">VLAN Configuration</div>
                            <div style="font-size:11.5px;color:var(--text-muted);">Enable to configure VLAN tagging on WAN interface</div>
                        </div>
                    </div>
                    <!-- Toggle switch -->
                    <label style="position:relative;display:inline-block;width:44px;height:24px;flex-shrink:0;" onclick="event.stopPropagation()">
                        <input type="checkbox" name="vlan_enabled" id="vlanToggle"
                            <?= !empty($user['vlan']) && (int)$user['vlan'] > 0 ? 'checked' : '' ?>
                            onchange="toggleVlan()" style="opacity:0;width:0;height:0;">
                        <span style="position:absolute;cursor:pointer;inset:0;background:var(--border-color);border-radius:24px;transition:.3s;"
                              id="vlanSlider">
                            <span style="position:absolute;content:'';height:18px;width:18px;left:3px;bottom:3px;background:#fff;border-radius:50%;transition:.3s;"></span>
                        </span>
                    </label>
                </div>

                <!-- VLAN config table — shown only when enabled -->
                <div id="vlanConfig" style="display:<?= (!empty($user['vlan']) && (int)$user['vlan'] > 0) ? 'block' : 'none' ?>;">
                    <div style="border-top:1px solid var(--border-color);padding:14px 16px;">
                        <table style="width:100%;border-collapse:collapse;font-size:13px;">
                            <thead>
                                <tr>
                                    <th style="padding:9px 12px;text-align:left;font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:.4px;border-radius:6px 0 0 0">
                                        <i class="fa fa-hashtag"></i> Parameter
                                    </th>
                                    <th style="padding:9px 12px;text-align:left;font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:.4px">
                                        <i class="fa fa-pen"></i> Value
                                    </th>
                                    <th style="padding:9px 12px;text-align:left;font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:.4px;border-radius:0 6px 0 0">
                                        <i class="fa fa-circle-info"></i> Description
                                    </th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr style="border-bottom:1px solid var(--border-color);">
                                    <td style="padding:10px 12px;font-weight:600;color:var(--text-primary);white-space:nowrap;">
                                        <i class="fa fa-tag" style="color:#8b5cf6;width:14px;"></i> VLAN ID
                                        <span style="color:#ef4444;">*</span>
                                    </td>
                                    <td style="padding:10px 12px;">
                                        <input type="number" name="vlan_id" class="wifi-input"
                                            style="width:100px;"
                                            value="<?= (int)($user['vlan'] ?? 0) ?>"
                                            min="1" max="4094"
                                            placeholder="e.g. 100"
                                            required>
                                    </td>
                                    <td style="padding:10px 12px;font-size:12px;color:var(--text-muted);">
                                        802.1Q VLAN tag ID (1–4094)
                                    </td>
                                </tr>
                                <tr style="border-bottom:1px solid var(--border-color);">
                                    <td style="padding:10px 12px;font-weight:600;color:var(--text-primary);white-space:nowrap;">
                                        <i class="fa fa-signal" style="color:#3b82f6;width:14px;"></i> VLAN Priority
                                    </td>
                                    <td style="padding:10px 12px;">
                                        <select name="vlan_prio" class="wifi-input" style="width:100px;">
                                            <?php for ($i=0;$i<=7;$i++): ?>
                                            <option value="<?=$i?>" <?=$i===0?'selected':''?>><?=$i?><?=$i===0?' (default)':($i===7?' (highest)':'')?></option>
                                            <?php endfor; ?>
                                        </select>
                                    </td>
                                    <td style="padding:10px 12px;font-size:12px;color:var(--text-muted);">
                                        802.1p CoS priority (0=best effort, 7=highest)
                                    </td>
                                </tr>
                                <tr>
                                    <td style="padding:10px 12px;font-weight:600;color:var(--text-primary);white-space:nowrap;">
                                        <i class="fa fa-toggle-on" style="color:#10b981;width:14px;"></i> VLAN Enable
                                    </td>
                                    <td style="padding:10px 12px;">
                                        <span style="background:#dcfce7;color:#16a34a;padding:3px 10px;border-radius:20px;font-size:11.5px;font-weight:700;">
                                            <i class="fa fa-check" style="font-size:9px;"></i> Enabled
                                        </span>
                                    </td>
                                    <td style="padding:10px 12px;font-size:12px;color:var(--text-muted);">
                                        Will be set to true on WAN interface
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                        <div style="margin-top:10px;padding:9px 12px;background:rgba(139,92,246,0.07);border:1px solid rgba(139,92,246,0.18);border-radius:8px;font-size:12px;color:var(--text-secondary);">
                            <i class="fa fa-circle-info" style="color:#8b5cf6;margin-right:5px;"></i>
                            VLAN settings are applied on the WAN interface. Supports Huawei, ZTE, and TP-Link ONTs.
                            The device will reboot after applying.
                        </div>
                    </div>
                </div>
            </div>

            <!-- Submit -->
            <div style="display:flex;align-items:center;gap:10px;">
                <button type="submit" name="push_pppoe" class="ri-btn rib-orange"
                    onclick="return confirm('Push PPPoE credentials to device? It will reboot.')">
                    <i class="fa fa-upload"></i> Push & Reboot
                </button>
                <span style="font-size:12px;color:var(--text-muted);">
                    <i class="fa fa-triangle-exclamation" style="color:#f59e0b;"></i>
                    Device will disconnect briefly during reboot
                </span>
            </div>

        <?php echo csrf_field(); ?>
</form>
    </div>
</div>

<style>
.ri-field-label {
    font-size:11px;font-weight:600;color:var(--text-muted);
    text-transform:uppercase;letter-spacing:0.4px;
    display:flex;align-items:center;gap:5px;
    margin-bottom:5px;
}
/* Toggle switch styling */
#vlanToggle:checked + #vlanSlider { background:#8b5cf6; }
#vlanToggle:checked + #vlanSlider span {
    transform: translateX(20px);
}
#vlanSlider span {
    display:block;position:absolute;
    height:18px;width:18px;left:3px;bottom:3px;
    background:#fff;border-radius:50%;transition:.3s;
}
</style>

<script>
function toggleVlan() {
    var cb  = document.getElementById('vlanToggle');
    var box = document.getElementById('vlanConfig');
    var sl  = document.getElementById('vlanSlider');
    if (cb.checked) {
        box.style.display = 'block';
        sl.style.background = '#8b5cf6';
    } else {
        box.style.display = 'none';
        sl.style.background = 'var(--border-color, #e2e8f0)';
    }
}
/* Init slider color on page load */
document.addEventListener('DOMContentLoaded', function() {
    var cb = document.getElementById('vlanToggle');
    var sl = document.getElementById('vlanSlider');
    if (cb && sl) sl.style.background = cb.checked ? '#8b5cf6' : 'var(--border-color, #e2e8f0)';
});
</script>

<!-- ── Connected Clients Card ── -->
<?php if ($host_count > 0): ?>
<div class="ri-card" style="margin-bottom:16px;">
    <div class="ri-card-head" style="border-left:4px solid #06b6d4;">
        <span><i class="fa fa-laptop" style="color:#06b6d4;"></i> Connected Clients</span>
        <span style="background:#cffafe;color:#0e7490;padding:2px 10px;border-radius:20px;font-size:11px;font-weight:700;">
            <?= $host_count ?> device<?= $host_count!==1?'s':'' ?>
        </span>
    </div>
    <div style="overflow-x:auto;">
    <table class="hosts-table">
        <thead>
        <tr>
            <th><i class="fa fa-ethernet" style="margin-right:4px;"></i> MAC</th>
            <th><i class="fa fa-globe" style="margin-right:4px;"></i> IP Address</th>
            <th><i class="fa fa-tag" style="margin-right:4px;"></i> Hostname</th>
            <th><i class="fa fa-wifi" style="margin-right:4px;"></i> Interface</th>
        </tr>
        </thead>
        <tbody>
        <?php foreach ((array)$hosts as $host): ?>
        <tr>
            <td style="font-family:monospace;font-size:11.5px;"><?= htmlspecialchars(dget($host, ['MACAddress','_value'], '—')) ?></td>
            <td><code style="font-size:11.5px;background:rgba(59,130,246,0.08);color:#2563eb;padding:1px 6px;border-radius:4px;"><?= htmlspecialchars(dget($host, ['IPAddress','_value'], '—')) ?></code></td>
            <td style="font-size:12px;"><?= htmlspecialchars(dget($host, ['HostName','_value'], '—')) ?></td>
            <td style="font-size:12px;color:var(--text-muted);"><?= htmlspecialchars(dget($host, ['InterfaceType','_value'], '—')) ?></td>
        </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    </div>
</div>
<?php endif; ?>

<?php endif; /* genieData */ ?>

</div><!-- /ri-wrap -->

<script>
/* Password blur/reveal */
document.querySelectorAll('.pass-blur').forEach(function(el) {
    el.addEventListener('click', function() {
        this.style.filter = this.style.filter === 'none' ? 'blur(4px)' : 'none';
    });
});
</script>
