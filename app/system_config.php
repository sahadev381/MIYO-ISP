<?php
include 'config.php';
include 'includes/auth.php';

$page_title = "System Configuration";
$active     = "settings";

requireView('settings');

/* -- Upload paths — absolute so nothing breaks regardless of working dir -- */
define('UPLOAD_DIR', __DIR__ . '/uploads/');
define('UPLOAD_URL', '/isp-system/uploads/');

/* Ensure uploads dir exists */
if (!is_dir(UPLOAD_DIR)) mkdir(UPLOAD_DIR, 0755, true);

/* -- Fetch the original settings row (theme, login_timeout) -- */
/* Must use WHERE logo IS NOT NULL OR config_key IS NULL to get the right row */
$config = $conn->query("SELECT * FROM system_config WHERE config_key IS NULL LIMIT 1")->fetch_assoc();
if (!$config) {
    /* Fallback: first row */
    $config = $conn->query("SELECT * FROM system_config LIMIT 1")->fetch_assoc();
}
$config_id = (int)($config['id'] ?? 0);

/* -- KV pairs (expire_block_time, simultaneous_use, etc.) -- */
function kv_get($conn, $key, $default = '') {
    $k   = $conn->real_escape_string($key);
    $res = $conn->query("SELECT config_value FROM system_config WHERE config_key='$k' LIMIT 1");
    $row = $res ? $res->fetch_assoc() : null;
    return ($row && $row['config_value'] !== null) ? $row['config_value'] : $default;
}

function kv_set($conn, $key, $val) {
    $k = $conn->real_escape_string($key);
    $v = $conn->real_escape_string($val);
    $conn->query("INSERT INTO system_config (config_key, config_value)
        VALUES ('$k','$v')
        ON DUPLICATE KEY UPDATE config_value='$v'");
}

$block_time   = kv_get($conn, 'expire_block_time', '08:00');
$sim_use      = kv_get($conn, 'simultaneous_use',  '1');
$company_name = kv_get($conn, 'company_name',      '');
$support_email= kv_get($conn, 'support_email',     '');
$support_phone= kv_get($conn, 'support_phone',     '');
$grace_def    = kv_get($conn, 'grace_default_days', '3');
$ami_host     = kv_get($conn, 'ami_host',     '');
$ami_port     = kv_get($conn, 'ami_port',     '5038');
$ami_user     = kv_get($conn, 'ami_user',     'admin');
$ami_secret   = kv_get($conn, 'ami_secret',   '');
$ami_context  = kv_get($conn, 'ami_context',  'from-internal');

$sec_max = 5; $sec_lock = 15;
$sr = $conn->query("SELECT setting_key, setting_value FROM system_settings
                      WHERE setting_key IN ('max_login_attempts','lockout_duration')");
if ($sr) while ($rr = $sr->fetch_assoc()) {
    if ($rr['setting_key'] === 'max_login_attempts') $sec_max = max(1, (int)$rr['setting_value']);
    if ($rr['setting_key'] === 'lockout_duration')   $sec_lock = max(1, (int)$rr['setting_value']);
}

/* -- Time zone (NEW) -- */
$tz_saved = kv_get($conn, 'timezone', 'Asia/Kathmandu');
if (!in_array($tz_saved, timezone_identifiers_list(), true)) $tz_saved = 'Asia/Kathmandu';

/* -- Flash -- */
$flash      = $_SESSION['cfg_msg']      ?? '';
$flash_type = $_SESSION['cfg_msg_type'] ?? 'success';
unset($_SESSION['cfg_msg'], $_SESSION['cfg_msg_type']);

/* -- Remove logo -- */
if (isset($_GET['remove_logo'])) {
    if (!empty($config['logo']) && file_exists(UPLOAD_DIR.$config['logo']))
        @unlink(UPLOAD_DIR.$config['logo']);
    $conn->query("UPDATE system_config SET logo=NULL WHERE config_key IS NULL LIMIT 1");
    kv_set($conn, 'logo', '');
    $_SESSION['cfg_msg']      = 'Logo removed.';
    $_SESSION['cfg_msg_type'] = 'success';
    header('Location: system_config.php'); exit;
}

/* -- Remove favicon -- */
if (isset($_GET['remove_favicon'])) {
    if (!empty($config['favicon']) && file_exists(UPLOAD_DIR.$config['favicon']))
        @unlink(UPLOAD_DIR.$config['favicon']);
    /* system_config has no `favicon` column — kv_set() below clears the
       config_key='favicon' row, which is the real storage. */
    kv_set($conn, 'favicon', '');
    $_SESSION['cfg_msg']      = 'Favicon removed.';
    $_SESSION['cfg_msg_type'] = 'success';
    header('Location: system_config.php'); exit;
}

/* -- Sync MySQL time zone (NEW) -- */
if (isset($_POST['sync_mysql'])) {
    $z = $_POST['timezone'] ?? '';
    if (!in_array($z, timezone_identifiers_list(), true)) $z = $tz_saved;
    $off = (new DateTime('now', new DateTimeZone($z)))->format('P');   /* e.g. +05:45 */
    kv_set($conn, 'timezone', $z);                                      /* config.php uses this per connection */

    try { $conn->query("SET time_zone = '$off'"); } catch (Throwable $e) {}   /* this connection, right now */

    $ok = false; $err = '';
    try { $ok = (bool)$conn->query("SET GLOBAL time_zone = '$off'"); if (!$ok) $err = $conn->error; }
    catch (Throwable $e) { $err = $e->getMessage(); }

    if ($ok) {
        $_SESSION['cfg_msg'] = 'MySQL time zone synced to ' . htmlspecialchars($z) . ' (' . $off . ') — all new connections use it now. '
            . 'To keep it after a MySQL restart, add <code>default-time-zone = \'' . $off . '\'</code> under [mysqld] in my.cnf.';
        $_SESSION['cfg_msg_type'] = 'success';
    } else {
        $_SESSION['cfg_msg'] = 'Time zone saved as ' . htmlspecialchars($z) . ' and applied to the panel\'s own connection, '
            . 'but the MySQL server default could not be changed (' . htmlspecialchars($err) . '). '
            . 'This DB user needs the SUPER (or SYSTEM_VARIABLES_ADMIN) privilege. Other apps on this MySQL, such as FreeRADIUS, keep the old zone until you run: '
            . '<code>SET GLOBAL time_zone = \'' . $off . '\';</code> as root.';
        $_SESSION['cfg_msg_type'] = 'danger';
    }
    header('Location: system_config.php'); exit;
}

/* -- Save -- */
if (isset($_POST['save'])) {
    $errors = [];

    /* -- Diagnose upload environment -- */
    $up_dir_ok  = is_dir(UPLOAD_DIR);
    $up_dir_wrt = is_writable(UPLOAD_DIR);

    /* If $_FILES is completely empty but a file was sent, post_max_size was exceeded */
    if (empty($_FILES) && !empty($_SERVER['CONTENT_LENGTH']) && (int)$_SERVER['CONTENT_LENGTH'] > 0) {
        $errors[] = 'Upload failed: PHP post_max_size (' . ini_get('post_max_size') . ') is too small. '
                  . 'Request size: ' . round($_SERVER['CONTENT_LENGTH']/1024/1024, 2) . ' MB.';
    }

    /* Check uploads directory */
    if (!$up_dir_ok) {
        /* Try to create it */
        @mkdir(UPLOAD_DIR, 0755, true);
        $up_dir_ok  = is_dir(UPLOAD_DIR);
        $up_dir_wrt = is_writable(UPLOAD_DIR);
    }

    /* Logo upload */
    if (isset($_FILES['logo']) && $_FILES['logo']['error'] === 0) {
        $ext = strtolower(pathinfo($_FILES['logo']['name'], PATHINFO_EXTENSION));
        if (!in_array($ext, ['png','jpg','jpeg','gif','webp'])) {
            $errors[] = 'Logo: only PNG/JPG/GIF/WEBP allowed.';
        } elseif ($_FILES['logo']['size'] > 2097152) {
            $errors[] = 'Logo: must be under 2 MB.';
        } else {
            $fname = 'logo.' . $ext;
            $target = UPLOAD_DIR . $fname;
            if (move_uploaded_file($_FILES['logo']['tmp_name'], $target)) {
                kv_set($conn, 'logo', $fname);
                $conn->query("UPDATE system_config SET logo='$fname' WHERE config_key IS NULL LIMIT 1");
            } else {
                $errors[] = 'Logo upload failed.'
                    . ' Target: ' . $target
                    . ' | Dir exists: ' . (is_dir(UPLOAD_DIR) ? 'YES' : 'NO')
                    . ' | Dir writable: ' . (is_writable(UPLOAD_DIR) ? 'YES' : 'NO')
                    . ' | upload_max_filesize: ' . ini_get('upload_max_filesize')
                    . ' | PHP owner: ' . get_current_user();
            }
        }
    } elseif (isset($_FILES['logo']) && $_FILES['logo']['error'] !== 4) {
        /* error 4 = no file selected, other errors are real problems */
        $php_errors = [1=>'File too large (php.ini)',2=>'File too large (form)',3=>'Partial upload',6=>'No tmp folder',7=>'Cannot write to disk',8=>'Extension stopped upload'];
        $errors[] = 'Logo upload error: ' . ($php_errors[$_FILES['logo']['error']] ?? 'Code '.$_FILES['logo']['error']);
    }

    /* Favicon upload */
    if (isset($_FILES['favicon']) && $_FILES['favicon']['error'] === 0) {
        $ext = strtolower(pathinfo($_FILES['favicon']['name'], PATHINFO_EXTENSION));
        if (!in_array($ext, ['png','ico','jpg'])) {
            $errors[] = 'Favicon: only PNG/ICO allowed.';
        } else {
            $fname = 'favicon.' . $ext;
            $target = UPLOAD_DIR . $fname;
            if (move_uploaded_file($_FILES['favicon']['tmp_name'], $target)) {
                kv_set($conn, 'favicon', $fname);
                $conn->query("UPDATE system_config SET favicon='$fname' WHERE config_key IS NULL LIMIT 1");
            } else {
                $errors[] = 'Favicon upload failed. Writable: ' . (is_writable(UPLOAD_DIR) ? 'YES' : 'NO');
            }
        }
    } elseif (isset($_FILES['favicon']) && $_FILES['favicon']['error'] !== 4) {
        $php_errors = [1=>'File too large (php.ini)',2=>'File too large (form)',3=>'Partial upload',6=>'No tmp folder',7=>'Cannot write to disk'];
        $errors[] = 'Favicon error: ' . ($php_errors[$_FILES['favicon']['error']] ?? 'Code '.$_FILES['favicon']['error']);
    }

    /* Theme & timeout — same as original */
    $theme   = $conn->real_escape_string($_POST['theme']   ?? 'Theme 1');
    $timeout = max(1, (int)($_POST['timeout'] ?? 30));
    $conn->query("UPDATE system_config SET theme='$theme', login_timeout='$timeout' WHERE id=$config_id");

/* Login security policy (stored in system_settings, consumed by Security) */
$max_attempts = max(1, (int)($_POST['max_login_attempts'] ?? 5));
$lockout_dur  = max(1, (int)($_POST['lockout_duration']  ?? 15));
$conn->query("INSERT INTO system_settings (setting_key,setting_value) VALUES ('max_login_attempts','$max_attempts') ON DUPLICATE KEY UPDATE setting_value='$max_attempts'");
$conn->query("INSERT INTO system_settings (setting_key,setting_value) VALUES ('lockout_duration','$lockout_dur') ON DUPLICATE KEY UPDATE setting_value='$lockout_dur'");

    /* KV settings */
    $sim_use_new = max(1, (int)($_POST['simultaneous_use'] ?? 1));
    kv_set($conn, 'simultaneous_use', $sim_use_new);

    /* Simultaneous-Use: replace, not append. The DELETE below used to be
       commented out, so every save added another copy of the attribute per
       user and the rows piled up. Deleting first makes saving idempotent. */
    $conn->query("DELETE FROM radcheck WHERE attribute='Simultaneous-Use'");
    $conn->query("INSERT INTO radcheck (username,attribute,op,value)
        SELECT DISTINCT username,'Simultaneous-Use',':=','$sim_use_new'
        FROM radcheck WHERE attribute='Cleartext-Password'");

    kv_set($conn, 'expire_block_time',  $conn->real_escape_string($_POST['expire_block_time'] ?? '08:00'));
    kv_set($conn, 'company_name',       $conn->real_escape_string(trim($_POST['company_name']       ?? '')));
    kv_set($conn, 'support_email',      $conn->real_escape_string(trim($_POST['support_email']      ?? '')));
    kv_set($conn, 'support_phone',      $conn->real_escape_string(trim($_POST['support_phone']      ?? '')));
    kv_set($conn, 'grace_default_days', max(1, min(30, (int)($_POST['grace_default_days'] ?? 3))));
    kv_set($conn, 'ami_host',    $conn->real_escape_string(trim($_POST['ami_host']    ?? '')));
    kv_set($conn, 'ami_port',    max(1, (int)($_POST['ami_port']    ?? 5038)));
    kv_set($conn, 'ami_user',    $conn->real_escape_string(trim($_POST['ami_user']    ?? 'admin')));
    if (!empty($_POST['ami_secret']))
        kv_set($conn, 'ami_secret', $conn->real_escape_string(trim($_POST['ami_secret'])));
    kv_set($conn, 'ami_context', $conn->real_escape_string(trim($_POST['ami_context'] ?? 'from-internal')));

    /* Time zone (NEW) — only real IANA names are accepted */
    $tz_new = $_POST['timezone'] ?? '';
    if (in_array($tz_new, timezone_identifiers_list(), true)) kv_set($conn, 'timezone', $tz_new);
    else $errors[] = 'Invalid time zone.';

    if ($errors) {
        $_SESSION['cfg_msg']      = implode('<br>', $errors);
        $_SESSION['cfg_msg_type'] = 'danger';
    } else {
        $_SESSION['cfg_msg']      = 'Settings saved successfully.';
        $_SESSION['cfg_msg_type'] = 'success';
    }
    header('Location: system_config.php'); exit;
}

/* Reload KV after potential save */
$block_time   = kv_get($conn, 'expire_block_time', '08:00');
$sim_use      = kv_get($conn, 'simultaneous_use',  '1');
$company_name = kv_get($conn, 'company_name',      '');
$support_email= kv_get($conn, 'support_email',     '');
$support_phone= kv_get($conn, 'support_phone',     '');
$grace_def    = kv_get($conn, 'grace_default_days', '3');
$ami_host     = kv_get($conn, 'ami_host',     '');
$ami_port     = kv_get($conn, 'ami_port',     '5038');
$ami_user     = kv_get($conn, 'ami_user',     'admin');
$ami_secret   = kv_get($conn, 'ami_secret',   '');
$ami_context  = kv_get($conn, 'ami_context',  'from-internal');

$sec_max = 5; $sec_lock = 15;
$sr = $conn->query("SELECT setting_key, setting_value FROM system_settings
                      WHERE setting_key IN ('max_login_attempts','lockout_duration')");
if ($sr) while ($rr = $sr->fetch_assoc()) {
    if ($rr['setting_key'] === 'max_login_attempts') $sec_max = max(1, (int)$rr['setting_value']);
    if ($rr['setting_key'] === 'lockout_duration')   $sec_lock = max(1, (int)$rr['setting_value']);
}

/* Time zone info for the new section (NEW) */
$tz_saved = kv_get($conn, 'timezone', 'Asia/Kathmandu');
if (!in_array($tz_saved, timezone_identifiers_list(), true)) $tz_saved = 'Asia/Kathmandu';
$now_tz  = new DateTime('now', new DateTimeZone(date_default_timezone_get()));
$db_row  = $conn->query("SELECT NOW() n, @@session.time_zone s, @@global.time_zone g, @@system_time_zone y")->fetch_assoc();
$drift   = abs(strtotime($db_row['n']) - time());
$tz_opts = [];
foreach (timezone_identifiers_list() as $z) {
    $grp = explode('/', $z)[0];
    $off = (new DateTime('now', new DateTimeZone($z)))->format('P');
    $tz_opts[$grp][] = [$z, "$z (UTC$off)"];
}

include 'includes/header.php';
include 'includes/sidebar.php';
include 'includes/topbar.php';
?>

<style>

.sc-section {
    background:var(--ds-surface);
    border:1px solid var(--ds-line);
    border-radius:14px;
    overflow:hidden;
    margin-bottom:18px;
    box-shadow:var(--ds-shadow-sm);
}

.sc-section-head {
    display:flex; align-items:center; gap:10px;
    padding:13px 20px;
    border-bottom:1px solid var(--ds-line);
    font-size:14px; font-weight:700;
    color:var(--ds-ink);
    border-left:4px solid transparent;
    background:linear-gradient(90deg, color-mix(in srgb, var(--ds-brand) 5%, transparent), transparent);
}

.sc-grid {
    display:grid;
    grid-template-columns:repeat(auto-fit, minmax(240px, 1fr));
    gap:16px;
    padding:18px 20px;
}

.sc-field { display:flex; flex-direction:column; gap:5px; }

.sc-label {
    font-size:11.5px; font-weight:700;
    color:var(--ds-ink-2);
    text-transform:uppercase; letter-spacing:0.4px;
    display:flex; align-items:center; gap:6px;
}
.sc-label i { font-size:11px; color:var(--ds-ink-3); width:13px; text-align:center; }

.sc-input, .sc-select {
    padding:9px 12px;
    border-radius:8px;
    border:1.5px solid var(--border-input, var(--ds-line-strong));
    background:var(--bg-input, var(--ds-surface-2));
    color:var(--ds-ink);
    font-size:13px;
    font-family:var(--font-sans, 'Inter', sans-serif);
    outline:none;
    transition:border-color 0.15s, box-shadow 0.15s;
    width:100%; box-sizing:border-box;
}
.sc-input:focus, .sc-select:focus {
    border-color:var(--ds-accent);
    box-shadow:0 0 0 3px color-mix(in srgb, var(--ds-accent) 13%, transparent);
    background:var(--bg-input-focus, var(--ds-surface));
}

.sc-hint {
    font-size:11px; color:var(--ds-ink-3);
    margin-top:3px; display:flex; align-items:center; gap:4px;
}

.sc-upload-wrap {
    padding:14px 20px;
    display:flex; align-items:center; gap:16px; flex-wrap:wrap;
    border-bottom:1px solid var(--ds-line);
}
.sc-upload-wrap:last-child { border-bottom:none; }

.sc-upload-preview {
    width:90px; height:65px;
    border-radius:10px;
    border:1.5px solid var(--ds-line);
    display:flex; align-items:center; justify-content:center;
    background:var(--bg-input, var(--ds-surface-2));
    overflow:hidden; flex-shrink:0;
}
.sc-upload-preview img { max-width:100%; max-height:100%; object-fit:contain; }
.sc-upload-preview i   { font-size:26px; color:var(--ds-line-strong); }

.sc-upload-info  { flex:1; min-width:160px; }
.sc-upload-title { font-size:13px; font-weight:700; color:var(--ds-ink); margin-bottom:4px; display:flex; align-items:center; gap:7px; }
.sc-upload-sub   { font-size:11.5px; color:var(--ds-ink-3); margin-bottom:8px; }

.sc-file-lbl {
    display:inline-flex; align-items:center; gap:6px;
    padding:7px 13px; border-radius:8px;
    border:1.5px solid var(--ds-line);
    background:var(--ds-surface); color:var(--ds-ink);
    font-size:12px; font-weight:600; cursor:pointer;
    transition:all 0.15s;
}
.sc-file-lbl:hover { border-color:var(--ds-accent); color:var(--ds-brand); background:var(--ds-brand-soft); }

.sc-remove {
    display:inline-flex; align-items:center; gap:5px;
    padding:5px 10px; border-radius:7px;
    font-size:11.5px; font-weight:600;
    color:var(--ds-danger); background:var(--ds-danger-soft);
    border:1px solid var(--ds-danger-line); text-decoration:none;
    margin-left:8px; transition:all 0.15s;
}
.sc-remove:hover { background:var(--ds-danger-line); text-decoration:none; }

.sc-alert {
    padding:12px 18px; border-radius:10px;
    margin-bottom:18px; font-size:13px;
    display:flex; align-items:flex-start; gap:10px;
    border:1px solid;
}
.sca-success { background:color-mix(in srgb, var(--ds-success) 8%, transparent); color:var(--ds-success); border-color:color-mix(in srgb, var(--ds-success) 25%, transparent); }
.sca-danger  { background:color-mix(in srgb, var(--ds-danger) 8%, transparent);  color:var(--ds-danger);  border-color:color-mix(in srgb, var(--ds-danger) 25%, transparent); }

.sc-footer {
    padding:16px 20px;
    border-top:1px solid var(--ds-line);
    background:var(--bg-table-row-alt, var(--ds-surface-2));
    display:flex; align-items:center; gap:12px; flex-wrap:wrap;
}

.sc-info-card {
    background:color-mix(in srgb, var(--ds-accent) 6%, transparent);
    border:1px solid color-mix(in srgb, var(--ds-accent) 15%, transparent);
    border-radius:10px; padding:12px 16px;
    font-size:12.5px; color:var(--ds-ink-2);
    display:flex; align-items:flex-start; gap:9px;
    margin:0 20px 16px;
}
.sc-info-card i { color:var(--ds-accent); font-size:14px; margin-top:1px; flex-shrink:0; }
</style>

<div class="main" role="main">
<div class="sc-wrap">

<div style="display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:12px;margin-bottom:20px;">
    <div>
        <h2 style="margin:0;font-size:19px;color:var(--text-primary);display:flex;align-items:center;gap:10px;">
            <i class="fa fa-sliders" style="color:var(--ds-brand);"></i> System Configuration
        </h2>
        <p style="margin:4px 0 0;font-size:12.5px;color:var(--text-muted);">
            Manage branding, RADIUS, billing and portal settings
        </p>
    </div>
    <span style="display:inline-flex;align-items:center;gap:5px;background:color-mix(in srgb, var(--ds-success) 10%, transparent);color:var(--ds-success);border:1px solid color-mix(in srgb, var(--ds-success) 20%, transparent);padding:4px 12px;border-radius:20px;font-size:12px;font-weight:600;">
        <i class="fa fa-circle" style="font-size:7px;"></i> RADIUS Connected
    </span>
</div>

<?php if ($flash): ?>
<div class="sc-alert sca-<?= $flash_type ?>">
    <i class="fa fa-<?= $flash_type==='success'?'check-circle':'circle-exclamation' ?>" style="font-size:15px;flex-shrink:0;margin-top:1px;"></i>
    <span><?= $flash ?></span>
</div>
<?php endif; ?>

<form method="post" enctype="multipart/form-data">

<!-- -- SECTION 1: Branding -- -->
<div class="sc-section">
    <div class="sc-section-head" style="border-left-color:var(--ds-brand);">
        <i class="fa fa-palette" style="color:var(--ds-brand);"></i> Branding & Identity
    </div>

    <div class="sc-grid" style="border-bottom:1px solid var(--border-color);">
        <div class="sc-field" style="grid-column:1/-1;">
            <label class="sc-label"><i class="fa fa-building"></i> Company / ISP Name</label>
            <input type="text" name="company_name" class="sc-input"
                value="<?= htmlspecialchars($company_name) ?>"
                placeholder="Your ISP name — shown in customer portal">
            <span class="sc-hint"><i class="fa fa-circle-info"></i> Shown on customer portal login page</span>
        </div>
    </div>

    <!-- Logo -->
    <div class="sc-upload-wrap">
        <div class="sc-upload-preview">
            <?php $disp_logo = kv_get($conn,'logo') ?: ($config['logo'] ?? '');
              if (!empty($disp_logo) && file_exists(UPLOAD_DIR.$disp_logo)): ?>
            <img src="<?= UPLOAD_URL . htmlspecialchars($disp_logo) ?>?t=<?= time() ?>" alt="Logo">
            <?php else: ?>
            <i class="fa fa-image"></i>
            <?php endif; ?>
        </div>
        <div class="sc-upload-info">
            <div class="sc-upload-title"><i class="fa fa-image" style="color:var(--ds-brand);"></i> Site Logo</div>
            <div class="sc-upload-sub">Shown in sidebar header. PNG/JPG/GIF/WEBP — max 2 MB</div>
            <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;">
                <label class="sc-file-lbl" for="logoInput">
                    <i class="fa fa-upload"></i>
                    <span id="logoLabelText">Choose Logo</span>
                </label>
                <input type="file" name="logo" id="logoInput" accept="image/*" style="display:none;"
                    onchange="document.getElementById('logoLabelText').textContent=this.files[0].name">
                <?php if (!empty($disp_logo) && file_exists(UPLOAD_DIR.$disp_logo)): ?>
                <a href="?remove_logo=1" class="sc-remove"
                   onclick="return confirm('Remove the current logo?')">
                    <i class="fa fa-trash"></i> Remove
                </a>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <!-- Favicon -->
    <div class="sc-upload-wrap">
        <div class="sc-upload-preview">
            <?php $disp_favi = kv_get($conn,'favicon') ?: ($config['favicon'] ?? '');
              if (!empty($disp_favi) && file_exists(UPLOAD_DIR.$disp_favi)): ?>
            <img src="<?= UPLOAD_URL . htmlspecialchars($disp_favi) ?>?t=<?= time() ?>" alt="Favicon" style="max-height:36px;">
            <?php else: ?>
            <i class="fa fa-star"></i>
            <?php endif; ?>
        </div>
        <div class="sc-upload-info">
            <div class="sc-upload-title"><i class="fa fa-star" style="color:var(--ds-warning);"></i> Favicon / Browser Icon</div>
            <div class="sc-upload-sub">Small icon shown in browser tab. PNG or ICO — ideally 32×32 px</div>
            <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;">
                <label class="sc-file-lbl" for="faviInput">
                    <i class="fa fa-upload"></i>
                    <span id="faviLabelText">Choose Favicon</span>
                </label>
                <input type="file" name="favicon" id="faviInput" accept=".png,.ico,.jpg" style="display:none;"
                    onchange="document.getElementById('faviLabelText').textContent=this.files[0].name">
                <?php if (!empty($disp_favi) && file_exists(UPLOAD_DIR.$disp_favi)): ?>
                <a href="?remove_favicon=1" class="sc-remove"
                   onclick="return confirm('Remove the current favicon?')">
                    <i class="fa fa-trash"></i> Remove
                </a>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>

<!-- -- SECTION 2: Portal & Session -- -->
<div class="sc-section">
    <div class="sc-section-head" style="border-left-color:var(--ds-success);">
        <i class="fa fa-gear" style="color:var(--ds-success);"></i> Portal & Session Settings
    </div>
    <div class="sc-grid">
        <div class="sc-field">
            <label class="sc-label"><i class="fa fa-palette"></i> Default Theme</label>
            <select name="theme" class="sc-select">
                <option value="Theme 1" <?= ($config['theme'] ?? '')==='Theme 1'?'selected':'' ?>>Theme 1</option>
                <option value="Theme 2" <?= ($config['theme'] ?? '')==='Theme 2'?'selected':'' ?>>Theme 2</option>
                <option value="Theme 3" <?= ($config['theme'] ?? '')==='Theme 3'?'selected':'' ?>>Theme 3</option>
            </select>
        </div>
        <div class="sc-field">
            <label class="sc-label"><i class="fa fa-clock"></i> Session Timeout (minutes)</label>
            <input type="number" name="timeout" class="sc-input"
                value="<?= htmlspecialchars($config['login_timeout'] ?? 30) ?>" min="1" max="1440">
            <span class="sc-hint"><i class="fa fa-circle-info"></i> Admins auto-logged out after this idle time</span>
        </div>
        <div class="sc-field">
            <label class="sc-label"><i class="fa fa-shield-halved"></i> Login Security Policy</label>
            <div style="display:grid;grid-template-columns:1fr 1fr;gap:10px;">
                <div>
                    <label style="font-size:11px;color:var(--ds-ink-3);display:block;margin-bottom:4px;">Max failed attempts before lockout</label>
                    <input type="number" name="max_login_attempts" class="sc-input" value="<?= (int)$sec_max ?>" min="1" max="20">
                </div>
                <div>
                    <label style="font-size:11px;color:var(--ds-ink-3);display:block;margin-bottom:4px;">Lockout duration (minutes)</label>
                    <input type="number" name="lockout_duration" class="sc-input" value="<?= (int)$sec_lock ?>" min="1" max="1440">
                </div>
            </div>
            <span class="sc-hint"><i class="fa fa-circle-info"></i> Brute-force protection on the admin login screen</span>
        </div>
        <div class="sc-field">
            <label class="sc-label"><i class="fa fa-clock-rotate-left"></i> Expired User Block Time</label>
            <input type="time" name="expire_block_time" class="sc-input"
                value="<?= htmlspecialchars($block_time) ?>">
            <span class="sc-hint"><i class="fa fa-circle-info"></i> Time when expired accounts get disconnected daily</span>
        </div>
    </div>
</div>

<!-- -- SECTION 2b: Server Date & Time (NEW) -- -->
<div class="sc-section">
    <div class="sc-section-head" style="border-left-color:var(--ds-info);">
        <i class="fa fa-earth-asia" style="color:var(--ds-info);"></i> Server Date &amp; Time
    </div>
    <div class="sc-grid">
        <div class="sc-field" style="grid-column:1/-1;">
            <div style="display:flex;align-items:baseline;gap:14px;flex-wrap:wrap;">
                <span id="clkTime" style="font-size:34px;font-weight:800;font-variant-numeric:tabular-nums;color:var(--text-primary);">--:--:--</span>
                <span id="clkDate" style="font-size:14px;color:var(--text-secondary);font-weight:600;"></span>
            </div>
            <span class="sc-hint"><i class="fa fa-circle-info"></i> Live clock for the selected time zone, started from the server's time</span>
        </div>
        <div class="sc-field">
            <label class="sc-label"><i class="fa fa-globe"></i> Time Zone</label>
            <select name="timezone" id="tzSel" class="sc-select" onchange="tickClock()">
                <?php foreach ($tz_opts as $grp => $zs): ?>
                <optgroup label="<?= htmlspecialchars($grp) ?>">
                    <?php foreach ($zs as [$z, $label]): ?>
                    <option value="<?= htmlspecialchars($z) ?>" <?= $z === $tz_saved ? 'selected' : '' ?>><?= htmlspecialchars($label) ?></option>
                    <?php endforeach; ?>
                </optgroup>
                <?php endforeach; ?>
            </select>
            <span class="sc-hint"><i class="fa fa-circle-info"></i> Applies to the panel, invoices, expiry dates and reports after saving</span>
        </div>
        <div class="sc-field">
            <label class="sc-label"><i class="fa fa-server"></i> Currently Active</label>
            <div style="font-size:12.5px;line-height:1.9;color:var(--text-secondary);">
                PHP: <strong><?= htmlspecialchars(date_default_timezone_get()) ?></strong> (UTC<?= $now_tz->format('P') ?>)<br>
                MySQL now: <strong><?= htmlspecialchars($db_row['n']) ?></strong><br>
                MySQL session: <strong><?= htmlspecialchars($db_row['s'] === 'SYSTEM' ? 'SYSTEM ? ' . $db_row['y'] : $db_row['s']) ?></strong>
                · global: <strong><?= htmlspecialchars($db_row['g'] === 'SYSTEM' ? 'SYSTEM ? ' . $db_row['y'] : $db_row['g']) ?></strong><br>
                <?php if ($drift > 60): ?>
                <span style="color:var(--ds-danger);font-weight:700;"><i class="fa fa-triangle-exclamation"></i> PHP and MySQL differ by <?= $drift ?>s</span>
                <?php else: ?>
                <span style="color:var(--ds-success);font-weight:700;"><i class="fa fa-circle-check"></i> PHP and MySQL clocks agree</span>
                <?php endif; ?>
            </div>
            <button type="submit" name="sync_mysql" value="1" formnovalidate
                onclick="return confirm('Set MySQL to the selected time zone?\n\nNew records will use it. Existing created_at values are NOT converted.');"
                style="margin-top:8px;align-self:flex-start;display:inline-flex;align-items:center;gap:7px;padding:8px 14px;border-radius:8px;
                       border:1.5px solid var(--ds-info);background:rgba(14,165,233,.08);color:var(--ds-info);font-size:12.5px;font-weight:700;cursor:pointer;font-family:inherit;">
                <i class="fa fa-rotate"></i> Sync MySQL to selected zone
            </button>
            <span class="sc-hint"><i class="fa fa-circle-info"></i> Pick the zone above first, then click. Doesn't need Save.</span>
        </div>
    </div>
</div>

<!-- -- SECTION 3: RADIUS -- -->
<div class="sc-section">
    <div class="sc-section-head" style="border-left-color:var(--ds-violet);">
        <i class="fa fa-tower-broadcast" style="color:var(--ds-violet);"></i> RADIUS Network Settings
    </div>
    <div class="sc-info-card">
        <i class="fa fa-circle-info"></i>
        <div>Simultaneous-Use controls how many devices can be connected per PPPoE account at once.
        Saving this will <strong>apply to all existing users</strong> in radcheck immediately.</div>
    </div>
    <div class="sc-grid">
        <div class="sc-field">
            <label class="sc-label"><i class="fa fa-users"></i> Simultaneous User Limit</label>
            <input type="number" name="simultaneous_use" class="sc-input"
                value="<?= htmlspecialchars($sim_use) ?>" min="1" max="10">
            <span class="sc-hint"><i class="fa fa-circle-info"></i> Max concurrent sessions per PPPoE account</span>
        </div>
    </div>
</div>

<!-- -- SECTION 4: Billing & Grace -- -->
<div class="sc-section">
    <div class="sc-section-head" style="border-left-color:var(--ds-warning);">
        <i class="fa fa-clock" style="color:var(--ds-warning);"></i> Billing & Grace Settings
    </div>
    <div class="sc-grid">
        <div class="sc-field">
            <label class="sc-label"><i class="fa fa-shield-halved"></i> Default Grace Days</label>
            <input type="number" name="grace_default_days" class="sc-input"
                value="<?= htmlspecialchars($grace_def) ?>" min="1" max="30">
            <span class="sc-hint"><i class="fa fa-circle-info"></i> Pre-filled when granting grace to a customer</span>
        </div>
    </div>
</div>

<!-- -- SECTION 5: Support Contact -- -->
<div class="sc-section">
    <div class="sc-section-head" style="border-left-color:var(--ds-info);">
        <i class="fa fa-headset" style="color:var(--ds-info);"></i> Support Contact Info
    </div>
    <div class="sc-grid">
        <div class="sc-field">
            <label class="sc-label"><i class="fa fa-envelope"></i> Support Email</label>
            <input type="email" name="support_email" class="sc-input"
                value="<?= htmlspecialchars($support_email) ?>"
                placeholder="support@yourisp.com">
            <span class="sc-hint"><i class="fa fa-circle-info"></i> Shown to customers in the portal</span>
        </div>
        <div class="sc-field">
            <label class="sc-label"><i class="fa fa-phone"></i> Support Phone</label>
            <input type="text" name="support_phone" class="sc-input"
                value="<?= htmlspecialchars($support_phone) ?>"
                placeholder="+977-XXXXXXXXXX">
            <span class="sc-hint"><i class="fa fa-circle-info"></i> Shown to customers in the portal</span>
        </div>
    </div>
</div>

<!-- -- SECTION 6: Call Center / AMI -- -->
<div class="sc-section">
    <div class="sc-section-head" style="border-left-color:var(--ds-success);">
        <i class="fa fa-phone-volume" style="color:var(--ds-success);"></i> Call Center — Asterisk AMI
    </div>
    <div class="sc-info-card">
        <i class="fa fa-circle-info"></i>
        <div>
            Configure the Asterisk AMI connection for click-to-call from the Call Center panel.
            Admins with <strong>Call Center Enabled</strong> and an assigned SIP extension can call customers directly.
        </div>
    </div>
    <div class="sc-grid">
        <div class="sc-field">
            <label class="sc-label"><i class="fa fa-server"></i> AMI Host (IP)</label>
            <input type="text" name="ami_host" class="sc-input"
                value="<?= htmlspecialchars($ami_host) ?>"
                placeholder="127.0.0.1">
            <span class="sc-hint"><i class="fa fa-circle-info"></i> IP address of your Asterisk server</span>
        </div>
        <div class="sc-field">
            <label class="sc-label"><i class="fa fa-hashtag"></i> AMI Port</label>
            <input type="number" name="ami_port" class="sc-input"
                value="<?= htmlspecialchars($ami_port) ?>"
                placeholder="5038" min="1" max="65535">
            <span class="sc-hint"><i class="fa fa-circle-info"></i> Default: 5038</span>
        </div>
        <div class="sc-field">
            <label class="sc-label"><i class="fa fa-user"></i> AMI Username</label>
            <input type="text" name="ami_user" class="sc-input"
                value="<?= htmlspecialchars($ami_user) ?>"
                placeholder="admin">
        </div>
        <div class="sc-field">
            <label class="sc-label"><i class="fa fa-key"></i> AMI Secret / Password</label>
            <input type="password" name="ami_secret" class="sc-input"
                value=""
                placeholder="<?= $ami_secret ? '(saved — leave blank to keep)' : 'Enter AMI password' ?>"
                onfocus="this.type='text'" onblur="this.type='password'">
            <span class="sc-hint"><i class="fa fa-circle-info"></i> Leave blank to keep current password</span>
        </div>
        <div class="sc-field">
            <label class="sc-label"><i class="fa fa-network-wired"></i> Dial Context</label>
            <input type="text" name="ami_context" class="sc-input"
                value="<?= htmlspecialchars($ami_context) ?>"
                placeholder="from-internal">
            <span class="sc-hint"><i class="fa fa-circle-info"></i> Asterisk dialplan context (usually from-internal)</span>
        </div>
        <div class="sc-field" style="justify-content:flex-end;">
            <label class="sc-label">&nbsp;</label>
            <?php if ($ami_host): ?>
            <div style="display:inline-flex;align-items:center;gap:6px;padding:7px 12px;
                border-radius:8px;background:color-mix(in srgb, var(--ds-success) 8%, transparent);border:1px solid color-mix(in srgb, var(--ds-success) 20%, transparent);
                font-size:12.5px;color:var(--ds-success);">
                <i class="fa fa-circle" style="font-size:8px;"></i>
                AMI configured: <?= htmlspecialchars($ami_host) ?>:<?= htmlspecialchars($ami_port) ?>
            </div>
            <?php else: ?>
            <div style="display:inline-flex;align-items:center;gap:6px;padding:7px 12px;
                border-radius:8px;background:color-mix(in srgb, var(--ds-warning) 8%, transparent);border:1px solid color-mix(in srgb, var(--ds-warning) 20%, transparent);
                font-size:12.5px;color:var(--ds-warning);">
                <i class="fa fa-triangle-exclamation" style="font-size:10px;"></i>
                AMI not configured yet
            </div>
            <?php endif; ?>
        </div>
    </div>
</div>

<!-- Save -->
<div class="sc-footer">
    <button type="submit" name="save"
        style="display:inline-flex;align-items:center;gap:8px;padding:10px 24px;
               border-radius:9px;border:none;background:var(--ds-brand);color:var(--ds-ink-inverse);
               font-size:13.5px;font-weight:700;cursor:pointer;font-family:inherit;">
        <i class="fa fa-floppy-disk"></i> Save All Settings
    </button>
    <span style="font-size:12px;color:var(--text-muted);">
        <i class="fa fa-shield-halved" style="margin-right:3px;color:var(--ds-success);"></i>
        Simultaneous-Use change applies to all RADIUS users immediately
    </span>
</div>

<?php echo csrf_field(); ?>
</form>
</div>
</div>

<script>
/* Live clock (NEW): starts from the server's time, so a wrong PC clock doesn't matter */
const SRV_MS = <?= time() * 1000 ?>, SKEW = SRV_MS - Date.now();
function tickClock(){
  const tz = document.getElementById('tzSel').value, d = new Date(Date.now() + SKEW);
  document.getElementById('clkTime').textContent = new Intl.DateTimeFormat('en-GB',
    {timeZone: tz, hour12: false, hour: '2-digit', minute: '2-digit', second: '2-digit'}).format(d);
  document.getElementById('clkDate').textContent = new Intl.DateTimeFormat('en-GB',
    {timeZone: tz, dateStyle: 'full'}).format(d);
}
tickClock(); setInterval(tickClock, 1000);
</script>

<?php include 'includes/footer.php'; ?>
