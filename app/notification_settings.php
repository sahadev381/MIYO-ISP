<?php
/**
 * notification_settings.php — Settings → Notifications
 *
 * Configures how the system reaches customers (email + SMS) and which events
 * fire. The sending logic lives in includes/notify.php; this page is only the
 * form, the test buttons and the recent-send log.
 *
 * Test buttons save the form first, then send — otherwise you would be testing
 * the previous configuration and wondering why nothing arrived.
 */

include 'config.php';
include 'includes/auth.php';
require_once __DIR__ . '/includes/csrf.php';
csrf_verify();
require_once __DIR__ . '/includes/notify.php';

$page_title = 'Notifications';
$active     = 'settings';

requireView('settings');

$EVENTS   = notify_events();
$PROVIDERS = notify_sms_providers();
$defaults = notify_defaults();
$s        = notify_settings(true);

/* ── Save helper ─────────────────────────────────────────────────────────── */
/* Returns the list of keys that failed to write. Anything longer than the
   column allows used to vanish without a word — that is how the message bodies
   and the gateway URL were being lost. */
function ns_save_all(array $defaults, array $events): array
{
    $failed = [];
    $put = function (string $k, string $v) use (&$failed) {
        if (!notify_set($k, $v)) $failed[] = $k;
    };

    /* Plain text fields */
    $text = [
        'notify_smtp_host', 'notify_smtp_port', 'notify_smtp_secure', 'notify_smtp_user',
        'notify_from_email', 'notify_from_name',
        'notify_twilio_sid', 'notify_twilio_from',
        'notify_http_method', 'notify_http_url', 'notify_http_body', 'notify_http_headers',
        'notify_http_user', 'notify_http_expect', 'notify_sms_prefix',
        'notify_sms_sender', 'notify_sms_url_override',
        'notify_expiry_days',
    ];
    foreach ($text as $k) {
        if (array_key_exists($k, $_POST)) {
            $put($k, trim((string)$_POST[$k]));
        }
    }

    /* Secrets — blank means "keep what is stored" */
    foreach (['notify_smtp_pass', 'notify_twilio_token', 'notify_http_pass', 'notify_sms_token'] as $k) {
        $v = (string)($_POST[$k] ?? '');
        if ($v !== '') $put($k, $v);
    }

    /* Enums with a fixed set of values */
    if (isset($_POST['notify_email_mode'])) {
        $put('notify_email_mode', $_POST['notify_email_mode'] === 'mail' ? 'mail' : 'smtp');
    }
    if (isset($_POST['notify_sms_provider'])) {
        $providers = notify_sms_providers();
        $want = (string)$_POST['notify_sms_provider'];
        $put('notify_sms_provider', isset($providers[$want]) ? $want : 'http');
    }
    if (isset($_POST['notify_smtp_port'])) {
        $put('notify_smtp_port', (string)max(1, (int)$_POST['notify_smtp_port']));
    }
    if (isset($_POST['notify_expiry_days'])) {
        $put('notify_expiry_days', (string)max(1, min(60, (int)$_POST['notify_expiry_days'])));
    }

    /* Booleans */
    $bools = [
        'notify_enabled'    => 'notify_enabled',
        'notify_email_on'   => 'notify_email_on',
        'notify_sms_on'     => 'notify_sms_on',
        'notify_sms_strip0' => 'notify_sms_strip0',
    ];
    foreach ($bools as $post => $key) {
        $put($key, !empty($_POST[$post]) ? '1' : '0');
    }

    /* Per-event toggle, channels and templates */
    foreach (array_keys($events) as $ev) {
        $put('notify_ev_' . $ev . '_on', !empty($_POST['ev_' . $ev . '_on']) ? '1' : '0');

        $ch = [];
        if (!empty($_POST['ev_' . $ev . '_ch_email'])) $ch[] = 'email';
        if (!empty($_POST['ev_' . $ev . '_ch_sms']))   $ch[] = 'sms';
        $put('notify_ev_' . $ev . '_ch', implode(',', $ch));

        foreach (['subject', 'body'] as $part) {
            $k = 'notify_tpl_' . $ev . '_' . $part;
            if (array_key_exists('tpl_' . $ev . '_' . $part, $_POST)) {
                $put($k, (string)$_POST['tpl_' . $ev . '_' . $part]);
            }
        }
    }

    return $failed;
}

/* ── Flash ── */
$flash      = $_SESSION['notify_msg']      ?? '';
$flash_type = $_SESSION['notify_msg_type'] ?? 'success';
unset($_SESSION['notify_msg'], $_SESSION['notify_msg_type']);

$test_result = null;

/* ── POST ── */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    if (!isSuperAdmin() && !canEdit('settings')) {
        $flash = 'You do not have permission to change notification settings.';
        $flash_type = 'danger';
    } else {
        $save_failed = ns_save_all($defaults, $EVENTS);
        if ($save_failed) {
            $flash = 'These settings could not be saved: ' . implode(', ', $save_failed)
                   . '. The system_config column may be too small — run notification_migration.sql.';
            $flash_type = 'danger';
        }

        if (isset($_POST['test_email']) || isset($_POST['test_sms'])) {
            $channel = isset($_POST['test_email']) ? 'email' : 'sms';
            $to = trim((string)($_POST[$channel === 'email' ? 'test_to_email' : 'test_to_sms'] ?? ''));
            if ($to === '') {
                $test_result = ['channel' => $channel, 'ok' => false, 'detail' => 'Enter a destination first.'];
            } else {
                $r = notify_test($channel, $to);
                $test_result = ['channel' => $channel, 'ok' => $r['ok'], 'detail' => $r['detail']];
                if ($r['ok']) {
                    notify_log_write([
                        'username' => '(test)', 'event' => 'test', 'channel' => $channel,
                        'recipient' => $to, 'subject' => 'Test notification', 'body' => '—',
                        'status' => 'sent', 'detail' => $r['detail'], 'period_key' => null,
                    ]);
                }
            }
        } else {
            $_SESSION['notify_msg']      = $flash ?: 'Notification settings saved.';
            $_SESSION['notify_msg_type'] = $flash ? 'danger' : 'success';
            header('Location: notification_settings.php');
            exit;
        }
    }

    $s = notify_settings(true);
}

/* ── Reachability, so the page can tell the truth about who can be reached ── */
$cov = ['total' => 0, 'email' => 0, 'phone' => 0];
if ($r = @$conn->query("SELECT COUNT(*) t, SUM(email IS NOT NULL AND email<>'') e,
                               SUM(phone IS NOT NULL AND phone<>'') p FROM customers")) {
    if ($row = $r->fetch_assoc()) {
        $cov = ['total' => (int)$row['t'], 'email' => (int)$row['e'], 'phone' => (int)$row['p']];
    }
}

/* ── Recent sends ── */
$recent = [];
if ($r = @$conn->query("SELECT * FROM notification_log ORDER BY id DESC LIMIT 15")) {
    while ($row = $r->fetch_assoc()) $recent[] = $row;
}
$log_missing = ($conn->query("SHOW TABLES LIKE 'notification_log'")->num_rows === 0);

$configured = (($s['notify_enabled'] ?? '0') === '1')
           && ((($s['notify_email_on'] ?? '0') === '1' && $s['notify_from_email'] !== '')
            || (($s['notify_sms_on'] ?? '0') === '1'));

include 'includes/header.php';
include 'includes/sidebar.php';
include 'includes/topbar.php';
?>

<style>

.ns-head { display:flex; align-items:flex-start; justify-content:space-between;
           flex-wrap:wrap; gap:14px; margin-bottom:20px; }
.ns-title { margin:0; font-size:19px; color:var(--ds-ink); display:flex; align-items:center; gap:10px; }
.ns-sub { margin:5px 0 0; font-size:12.5px; color:var(--ds-ink-3); line-height:1.55; max-width:620px; }

.ns-alert { display:flex; align-items:flex-start; gap:11px; padding:13px 16px;
            border-radius:var(--ds-radius); margin-bottom:16px; font-size:13px;
            line-height:1.55; border:1px solid; }
.ns-alert i { font-size:15px; margin-top:1px; flex-shrink:0; }
.ns-alert--ok   { background:color-mix(in srgb, var(--ds-success) 8%, transparent); border-color:color-mix(in srgb, var(--ds-success) 28%, transparent); color:var(--ds-success); }
.ns-alert--warn { background:color-mix(in srgb, var(--ds-warning) 9%, transparent); border-color:color-mix(in srgb, var(--ds-warning) 30%, transparent);  color:var(--ds-warning); }
.ns-alert--err  { background:color-mix(in srgb, var(--ds-danger) 8%, transparent);  border-color:color-mix(in srgb, var(--ds-danger) 26%, transparent);  color:var(--ds-danger); }
.ns-alert--info { background:color-mix(in srgb, var(--ds-brand) 6%, transparent);  border-color:color-mix(in srgb, var(--ds-brand) 18%, transparent);  color:var(--ds-brand-active); }

.ns-section { background:var(--ds-surface); border:1px solid var(--ds-line);
              border-radius:var(--ds-radius-lg); margin-bottom:16px; overflow:hidden;
              box-shadow:var(--ds-shadow-xs); }
.ns-section-head { display:flex; align-items:center; gap:10px; padding:13px 18px;
                   border-bottom:1px solid var(--ds-line); font-size:14px; font-weight:700;
                   color:var(--ds-ink); background:linear-gradient(90deg, color-mix(in srgb, var(--ds-brand) 4%, transparent), transparent); }
.ns-section-head .ns-tag { margin-left:auto; font-size:10.5px; font-weight:700; letter-spacing:.4px;
                           text-transform:uppercase; padding:2px 7px; border-radius:5px;
                           background:var(--ds-surface-3); color:var(--ds-ink-3); border:1px solid var(--ds-line); }

.ns-grid { display:grid; grid-template-columns:repeat(auto-fit, minmax(230px,1fr));
           gap:14px; padding:16px 18px; }
.ns-field { display:flex; flex-direction:column; gap:5px; }
.ns-label { font-size:11px; font-weight:700; letter-spacing:.4px; text-transform:uppercase;
            color:var(--ds-ink-3); display:flex; align-items:center; gap:6px; }
.ns-input, .ns-select, .ns-textarea {
    padding:9px 12px; border-radius:var(--ds-radius-sm);
    border:1.5px solid var(--ds-line-strong); background:var(--ds-surface-2);
    color:var(--ds-ink); font-size:13px; font-family:inherit; outline:none; width:100%;
    box-sizing:border-box; transition:border-color .15s, box-shadow .15s;
}
.ns-input:focus, .ns-select:focus, .ns-textarea:focus {
    border-color:var(--ds-brand); box-shadow:var(--ds-ring); background:var(--ds-surface);
}
.ns-textarea { min-height:76px; resize:vertical; line-height:1.55; }
.ns-hint { font-size:11px; color:var(--ds-ink-3); line-height:1.5; }
.ns-hint code { background:var(--ds-surface-3); padding:1px 4px; border-radius:4px;
                font-family:var(--ds-font-data); font-size:10.5px; }

.ns-ev { border:1px solid var(--ds-line); border-radius:var(--ds-radius);
         padding:14px 16px; margin:0 18px 14px; background:var(--ds-surface); }
.ns-ev:last-child { margin-bottom:18px; }
.ns-ev-head { display:flex; align-items:center; gap:10px; flex-wrap:wrap; margin-bottom:10px; }
.ns-ev-icon { width:34px; height:34px; border-radius:10px; display:flex; align-items:center;
              justify-content:center; font-size:14px; flex-shrink:0; }
.ns-ev-name { font-size:13.5px; font-weight:700; color:var(--ds-ink); }
.ns-ev-when { font-size:11.5px; color:var(--ds-ink-3); margin-top:1px; }
.ns-ev-switch { margin-left:auto; display:flex; align-items:center; gap:14px; flex-wrap:wrap; }
.ns-ch { display:inline-flex; align-items:center; gap:5px; font-size:12px; color:var(--ds-ink-2);
         cursor:pointer; }
.ns-ch input { accent-color:var(--ds-brand); width:14px; height:14px; cursor:pointer; }
.ns-chips { display:flex; flex-wrap:wrap; gap:4px; margin-top:6px; }
.ns-chip { font-family:var(--ds-font-data); font-size:10px; padding:1px 6px; border-radius:4px;
           background:var(--ds-surface-3); color:var(--ds-ink-2); border:1px solid var(--ds-line); }

.ns-footer { display:flex; align-items:center; gap:10px; flex-wrap:wrap;
             padding:15px 18px; border-radius:var(--ds-radius-lg);
             background:var(--ds-surface); border:1px solid var(--ds-line);
             box-shadow:var(--ds-shadow-xs); }
.ns-btn { display:inline-flex; align-items:center; gap:8px; padding:10px 20px;
          border-radius:var(--ds-radius-sm); font-size:13px; font-weight:700; cursor:pointer;
          font-family:inherit; border:1px solid transparent; text-decoration:none;
          transition:filter .15s, background .15s; }
.ns-btn--primary { background:var(--ds-brand); color:var(--ds-brand-ink); border-color:var(--ds-brand); }
.ns-btn--primary:hover { filter:brightness(1.06); }
.ns-btn--ghost { background:var(--ds-surface); color:var(--ds-ink-2); border-color:var(--ds-line-strong); }
.ns-btn--ghost:hover { background:var(--ds-surface-2); }

.ns-test { display:flex; align-items:flex-end; gap:8px; padding:0 18px 16px; flex-wrap:wrap; }
.ns-test .ns-field { flex:1; min-width:200px; }

.ns-table { width:100%; border-collapse:collapse; font-size:12px; }
.ns-table th { text-align:left; padding:9px 14px; font-size:10.5px; letter-spacing:.4px;
               text-transform:uppercase; color:var(--ds-ink-3); border-bottom:1px solid var(--ds-line);
               background:var(--ds-surface-2); font-weight:700; }
.ns-table td { padding:9px 14px; border-bottom:1px solid var(--ds-line); color:var(--ds-ink-2);
               vertical-align:top; }
.ns-table tr:last-child td { border-bottom:none; }
.ns-pill { display:inline-flex; align-items:center; gap:4px; padding:2px 8px; border-radius:20px;
           font-size:10.5px; font-weight:700; text-transform:uppercase; letter-spacing:.3px; }
.ns-pill--sent   { background:color-mix(in srgb, var(--ds-success) 10%, transparent); color:var(--ds-success); }
.ns-pill--failed { background:color-mix(in srgb, var(--ds-danger) 10%, transparent);  color:var(--ds-danger); }
.ns-pill--skipped{ background:var(--ds-surface-3); color:var(--ds-ink-3); }
.ns-mono { font-family:var(--ds-font-data); font-size:11px; }

@media (max-width:620px) {
    .ns-wrap { max-width:100%; }
    .ns-ev-switch { margin-left:0; width:100%; }
}
</style>

<div class="main" role="main">
<div class="ns-wrap">

    <div class="ns-head">
        <div>
            <h2 class="ns-title"><i class="fa fa-bell" style="color:var(--ds-brand);"></i> Notifications</h2>
            <p class="ns-sub">
                Reach customers automatically — welcome message on signup, expiry reminders,
                expired notices and support-ticket confirmations, over email or SMS.
            </p>
        </div>
        <div style="display:inline-flex;align-items:center;gap:7px;padding:6px 13px;border-radius:20px;
            font-size:12px;font-weight:600;
            <?= $configured
                ? 'background:color-mix(in srgb, var(--ds-success) 10%, transparent);border:1px solid color-mix(in srgb, var(--ds-success) 25%, transparent);color:var(--ds-success);'
                : 'background:color-mix(in srgb, var(--ds-warning) 10%, transparent);border:1px solid color-mix(in srgb, var(--ds-warning) 28%, transparent);color:var(--ds-warning);' ?>">
            <i class="fa <?= $configured ? 'fa-circle-check' : 'fa-circle-exclamation' ?>" style="font-size:11px;"></i>
            <?= $configured ? 'Notifications active' : 'Not configured' ?>
        </div>
    </div>

    <?php if ($flash): ?>
    <div class="ns-alert ns-alert--<?= $flash_type === 'danger' ? 'err' : 'ok' ?>">
        <i class="fa <?= $flash_type === 'danger' ? 'fa-circle-exclamation' : 'fa-check-circle' ?>"></i>
        <div><?= htmlspecialchars($flash) ?></div>
    </div>
    <?php endif; ?>

    <?php if ($test_result): ?>
    <div class="ns-alert ns-alert--<?= $test_result['ok'] ? 'ok' : 'err' ?>">
        <i class="fa <?= $test_result['ok'] ? 'fa-circle-check' : 'fa-circle-xmark' ?>"></i>
        <div>
            <strong>Test <?= htmlspecialchars($test_result['channel']) ?>:</strong>
            <?= $test_result['ok'] ? 'sent successfully' : 'failed' ?> —
            <span class="ns-mono"><?= htmlspecialchars($test_result['detail']) ?></span>
        </div>
    </div>
    <?php endif; ?>

    <?php if ($cov['email'] === 0): ?>
    <div class="ns-alert ns-alert--warn">
        <i class="fa fa-triangle-exclamation"></i>
        <div>
            <strong>None of your <?= number_format($cov['total']) ?> customers has an email address.</strong>
            Email will reach nobody until addresses are added. SMS reaches
            <?= number_format($cov['phone']) ?> of them, so keep SMS switched on for now.
        </div>
    </div>
    <?php endif; ?>

    <?php if ($log_missing): ?>
    <div class="ns-alert ns-alert--err">
        <i class="fa fa-database"></i>
        <div>The <span class="ns-mono">notification_log</span> table is missing. Run
            <span class="ns-mono">notification_migration.sql</span> on the database — sends still
            work, but nothing is recorded and reminders cannot be de-duplicated.</div>
    </div>
    <?php endif; ?>

    <form method="post" id="nsForm">

    <!-- ══ Master ══ -->
    <div class="ns-section">
        <div class="ns-section-head">
            <i class="fa fa-power-off" style="color:var(--ds-success);"></i> Master switch
        </div>
        <div style="padding:16px 18px;display:flex;align-items:center;gap:14px;flex-wrap:wrap;">
            <label class="ds-switch">
                <input type="checkbox" name="notify_enabled" value="1"
                       <?= ($s['notify_enabled'] === '1') ? 'checked' : '' ?>>
                <span style="font-size:12.5px;font-weight:600;color:var(--ds-ink);">
                    Send notifications
                </span>
            </label>
            <span class="ns-hint" style="margin-left:auto;">
                Off stops every channel and every event. Nothing is deleted.
            </span>
        </div>
    </div>

    <!-- ══ Email ══ -->
    <div class="ns-section">
        <div class="ns-section-head">
            <i class="fa fa-envelope" style="color:var(--ds-brand);"></i> Email
            <span class="ns-tag"><?= ($s['notify_email_on'] === '1') ? 'on' : 'off' ?></span>
        </div>

        <div style="padding:14px 18px 0;">
            <label class="ds-switch">
                <input type="checkbox" name="notify_email_on" value="1"
                       <?= ($s['notify_email_on'] === '1') ? 'checked' : '' ?>>
                <span style="font-size:12.5px;font-weight:600;color:var(--ds-ink);">Enable email</span>
            </label>
        </div>

        <div class="ns-grid">
            <div class="ns-field">
                <label class="ns-label"><i class="fa fa-truck-fast"></i> Delivery method</label>
                <select name="notify_email_mode" class="ns-select">
                    <option value="smtp" <?= $s['notify_email_mode'] === 'smtp' ? 'selected' : '' ?>>SMTP server</option>
                    <option value="mail" <?= $s['notify_email_mode'] === 'mail' ? 'selected' : '' ?>>PHP mail() — needs a local MTA</option>
                </select>
            </div>
            <div class="ns-field">
                <label class="ns-label"><i class="fa fa-server"></i> SMTP host</label>
                <input type="text" name="notify_smtp_host" class="ns-input"
                       value="<?= htmlspecialchars($s['notify_smtp_host']) ?>" placeholder="smtp.gmail.com">
            </div>
            <div class="ns-field">
                <label class="ns-label"><i class="fa fa-hashtag"></i> Port</label>
                <input type="number" name="notify_smtp_port" class="ns-input"
                       value="<?= htmlspecialchars($s['notify_smtp_port']) ?>" min="1" max="65535">
            </div>
            <div class="ns-field">
                <label class="ns-label"><i class="fa fa-lock"></i> Encryption</label>
                <select name="notify_smtp_secure" class="ns-select">
                    <option value="tls"  <?= $s['notify_smtp_secure'] === 'tls'  ? 'selected' : '' ?>>STARTTLS (587)</option>
                    <option value="ssl"  <?= $s['notify_smtp_secure'] === 'ssl'  ? 'selected' : '' ?>>SSL (465)</option>
                    <option value="none" <?= $s['notify_smtp_secure'] === 'none' ? 'selected' : '' ?>>None (25)</option>
                </select>
            </div>
            <div class="ns-field">
                <label class="ns-label"><i class="fa fa-user"></i> SMTP username</label>
                <input type="text" name="notify_smtp_user" class="ns-input"
                       value="<?= htmlspecialchars($s['notify_smtp_user']) ?>" autocomplete="off">
            </div>
            <div class="ns-field">
                <label class="ns-label"><i class="fa fa-key"></i> SMTP password</label>
                <input type="password" name="notify_smtp_pass" class="ns-input"
                       value="" autocomplete="new-password"
                       placeholder="<?= $s['notify_smtp_pass'] !== '' ? '(saved — leave blank to keep)' : 'Enter password' ?>">
            </div>
            <div class="ns-field">
                <label class="ns-label"><i class="fa fa-at"></i> From address</label>
                <input type="email" name="notify_from_email" class="ns-input"
                       value="<?= htmlspecialchars($s['notify_from_email']) ?>" placeholder="no-reply@yourisp.com">
            </div>
            <div class="ns-field">
                <label class="ns-label"><i class="fa fa-signature"></i> From name</label>
                <input type="text" name="notify_from_name" class="ns-input"
                       value="<?= htmlspecialchars($s['notify_from_name']) ?>"
                       placeholder="<?= htmlspecialchars(notify_company()) ?>">
            </div>
        </div>

        <div class="ns-test">
            <div class="ns-field">
                <label class="ns-label"><i class="fa fa-paper-plane"></i> Send a test email to</label>
                <input type="email" name="test_to_email" class="ns-input" value="" placeholder="you@example.com">
            </div>
            <button type="submit" name="test_email" value="1" class="ns-btn ns-btn--ghost">
                <i class="fa fa-flask"></i> Save &amp; send test
            </button>
        </div>
    </div>

    <!-- ══ SMS ══ -->
    <div class="ns-section">
        <div class="ns-section-head">
            <i class="fa fa-comment-sms" style="color:var(--ds-warning);"></i> SMS
            <span class="ns-tag"><?= ($s['notify_sms_on'] === '1') ? 'on' : 'off' ?></span>
        </div>

        <div style="padding:14px 18px 0;">
            <label class="ds-switch">
                <input type="checkbox" name="notify_sms_on" value="1"
                       <?= ($s['notify_sms_on'] === '1') ? 'checked' : '' ?>>
                <span style="font-size:12.5px;font-weight:600;color:var(--ds-ink);">Enable SMS</span>
            </label>
        </div>

        <div class="ns-grid">
            <div class="ns-field">
                <label class="ns-label"><i class="fa fa-tower-broadcast"></i> Provider</label>
                <select name="notify_sms_provider" class="ns-select" id="nsProvider">
                    <?php foreach ($PROVIDERS as $pk => $pv): ?>
                    <option value="<?= htmlspecialchars($pk) ?>"
                            <?= $s['notify_sms_provider'] === $pk ? 'selected' : '' ?>>
                        <?= htmlspecialchars($pv['label']) ?>
                    </option>
                    <?php endforeach; ?>
                </select>
                <?php if (!empty($PROVIDERS[$s['notify_sms_provider']]['docs'])): ?>
                <span class="ns-hint">
                    <a href="<?= htmlspecialchars($PROVIDERS[$s['notify_sms_provider']]['docs']) ?>"
                       target="_blank" rel="noopener" style="color:var(--ds-brand);">
                        <i class="fa fa-up-right-from-square"></i> API documentation
                    </a>
                </span>
                <?php endif; ?>
            </div>
            <div class="ns-field">
                <label class="ns-label"><i class="fa fa-globe"></i> Country prefix</label>
                <input type="text" name="notify_sms_prefix" class="ns-input"
                       value="<?= htmlspecialchars($s['notify_sms_prefix']) ?>" placeholder="977">
                <span class="ns-hint">Added when the number doesn't already start with it.</span>
            </div>
            <div class="ns-field">
                <label class="ns-label"><i class="fa fa-0"></i> Phone cleanup</label>
                <label class="ns-ch" style="margin-top:8px;">
                    <input type="checkbox" name="notify_sms_strip0" value="1"
                           <?= ($s['notify_sms_strip0'] === '1') ? 'checked' : '' ?>>
                    Strip leading zero
                </label>
                <span class="ns-hint"><code>9856060283</code> → <code>9779856060283</code></span>
            </div>
        </div>

        <?php
        /* Named Nepali gateways (Sparrow, Akash) share one credential panel:
           only one provider is live at a time, so there is no reason to keep a
           separate pair of keys per provider. */
        $cur_prov    = $PROVIDERS[$s['notify_sms_provider']] ?? null;
        $cur_fields  = $cur_prov['fields'] ?? [];
        $is_named    = in_array('token', $cur_fields, true) && !in_array('sid', $cur_fields, true);
        $needs_sender = in_array('sender', $cur_fields, true);
        ?>
        <div id="nsNamed" style="display:<?= $is_named ? 'block' : 'none' ?>;">
            <div class="ns-grid">
                <div class="ns-field" style="grid-column:1/-1;">
                    <span class="ns-hint" id="nsNamedHint" style="font-size:12px;">
                        <?= htmlspecialchars($cur_prov['hint'] ?? '') ?>
                    </span>
                </div>
                <div class="ns-field">
                    <label class="ns-label"><i class="fa fa-key"></i> API token</label>
                    <input type="password" name="notify_sms_token" class="ns-input" value=""
                           autocomplete="new-password"
                           placeholder="<?= $s['notify_sms_token'] !== '' ? '(saved — leave blank to keep)' : 'Paste the token from your dashboard' ?>">
                    <span class="ns-hint">Stored in the database, never shown again.</span>
                </div>
                <div class="ns-field" id="nsSenderWrap" style="display:<?= $needs_sender ? 'block' : 'none' ?>;">
                    <label class="ns-label"><i class="fa fa-tag"></i> Sender identity</label>
                    <input type="text" name="notify_sms_sender" class="ns-input"
                           value="<?= htmlspecialchars($s['notify_sms_sender']) ?>"
                           placeholder="ULTRANET" maxlength="11">
                    <span class="ns-hint">The <code>from</code> value registered with the provider.</span>
                </div>
                <div class="ns-field" style="grid-column:1/-1;">
                    <label class="ns-label"><i class="fa fa-link"></i> Endpoint override (advanced)</label>
                    <input type="text" name="notify_sms_url_override" class="ns-input"
                           value="<?= htmlspecialchars($s['notify_sms_url_override']) ?>"
                           placeholder="<?= htmlspecialchars($cur_prov['url'] ?? '') ?>">
                    <span class="ns-hint">Leave blank to use the provider default above. Providers move their endpoints.</span>
                </div>
            </div>
        </div>

        <div id="nsTwilio" style="display:<?= $s['notify_sms_provider'] === 'twilio' ? 'block' : 'none' ?>;">
            <div class="ns-grid">
                <div class="ns-field">
                    <label class="ns-label"><i class="fa fa-id-badge"></i> Account SID</label>
                    <input type="text" name="notify_twilio_sid" class="ns-input"
                           value="<?= htmlspecialchars($s['notify_twilio_sid']) ?>" placeholder="ACxxxxxxxx">
                </div>
                <div class="ns-field">
                    <label class="ns-label"><i class="fa fa-key"></i> Auth token</label>
                    <input type="password" name="notify_twilio_token" class="ns-input" value=""
                           autocomplete="new-password"
                           placeholder="<?= $s['notify_twilio_token'] !== '' ? '(saved — leave blank to keep)' : 'Auth token' ?>">
                </div>
                <div class="ns-field">
                    <label class="ns-label"><i class="fa fa-phone"></i> From number</label>
                    <input type="text" name="notify_twilio_from" class="ns-input"
                           value="<?= htmlspecialchars($s['notify_twilio_from']) ?>" placeholder="+15551234567">
                </div>
            </div>
        </div>

        <div id="nsHttp" style="display:<?= $s['notify_sms_provider'] === 'http' ? 'block' : 'none' ?>;">
            <div class="ns-grid">
                <div class="ns-field">
                    <label class="ns-label"><i class="fa fa-arrow-right-arrow-left"></i> Method</label>
                    <select name="notify_http_method" class="ns-select">
                        <option value="GET"  <?= $s['notify_http_method'] === 'GET'  ? 'selected' : '' ?>>GET</option>
                        <option value="POST" <?= $s['notify_http_method'] === 'POST' ? 'selected' : '' ?>>POST</option>
                    </select>
                </div>
                <div class="ns-field" style="grid-column:span 2;">
                    <label class="ns-label"><i class="fa fa-link"></i> Gateway URL</label>
                    <input type="text" name="notify_http_url" class="ns-input"
                           value="<?= htmlspecialchars($s['notify_http_url']) ?>"
                           placeholder="https://gateway.example.com/send?to={to_url}&text={message_url}">
                    <span class="ns-hint">
                        Placeholders: <code>{to}</code> <code>{message}</code>
                        <code>{to_url}</code> <code>{message_url}</code> (URL-encoded).
                    </span>
                </div>
                <div class="ns-field" style="grid-column:1/-1;">
                    <label class="ns-label"><i class="fa fa-file-code"></i> POST body</label>
                    <input type="text" name="notify_http_body" class="ns-input"
                           value="<?= htmlspecialchars($s['notify_http_body']) ?>"
                           placeholder="user=myuser&pass=mypass&to={to}&msg={message_url}">
                    <span class="ns-hint">Only used for POST. Same placeholders.</span>
                </div>
                <div class="ns-field">
                    <label class="ns-label"><i class="fa fa-table-list"></i> Extra headers</label>
                    <textarea name="notify_http_headers" class="ns-textarea"
                              placeholder="Authorization: Bearer xxx&#10;Content-Type: application/json"><?= htmlspecialchars($s['notify_http_headers']) ?></textarea>
                </div>
                <div class="ns-field">
                    <label class="ns-label"><i class="fa fa-user-lock"></i> Basic auth (optional)</label>
                    <input type="text" name="notify_http_user" class="ns-input"
                           value="<?= htmlspecialchars($s['notify_http_user']) ?>" placeholder="username">
                    <input type="password" name="notify_http_pass" class="ns-input" value=""
                           autocomplete="new-password" style="margin-top:6px;"
                           placeholder="<?= $s['notify_http_pass'] !== '' ? '(saved — leave blank to keep)' : 'password' ?>">
                </div>
                <div class="ns-field">
                    <label class="ns-label"><i class="fa fa-check-double"></i> Success marker</label>
                    <input type="text" name="notify_http_expect" class="ns-input"
                           value="<?= htmlspecialchars($s['notify_http_expect']) ?>" placeholder="success">
                    <span class="ns-hint">Optional text the response must contain. Blank = any 2xx passes.</span>
                </div>
            </div>
        </div>

        <div class="ns-test">
            <div class="ns-field">
                <label class="ns-label"><i class="fa fa-paper-plane"></i> Send a test SMS to</label>
                <input type="text" name="test_to_sms" class="ns-input" value="" placeholder="9856060283">
            </div>
            <button type="submit" name="test_sms" value="1" class="ns-btn ns-btn--ghost">
                <i class="fa fa-flask"></i> Save &amp; send test
            </button>
        </div>
    </div>

    <!-- ══ Events ══ -->
    <div class="ns-section">
        <div class="ns-section-head">
            <i class="fa fa-calendar-check" style="color:var(--ds-violet);"></i> Events &amp; message templates
        </div>

        <div style="padding:14px 18px 4px;">
            <div class="ns-field" style="max-width:260px;">
                <label class="ns-label"><i class="fa fa-clock"></i> Remind this many days before expiry</label>
                <input type="number" name="notify_expiry_days" class="ns-input"
                       value="<?= htmlspecialchars($s['notify_expiry_days']) ?>" min="1" max="60">
            </div>
        </div>

        <?php foreach ($EVENTS as $ev => $meta):
            $on  = ($s['notify_ev_' . $ev . '_on'] ?? '0') === '1';
            $ch  = array_map('trim', explode(',', (string)($s['notify_ev_' . $ev . '_ch'] ?? ''))); ?>
        <div class="ns-ev">
            <div class="ns-ev-head">
                <div class="ns-ev-icon"
                     style="background:<?= $meta['color'] ?>18;color:<?= $meta['color'] ?>;">
                    <i class="fa <?= $meta['icon'] ?>"></i>
                </div>
                <div>
                    <div class="ns-ev-name"><?= htmlspecialchars($meta['label']) ?></div>
                    <div class="ns-ev-when"><?= htmlspecialchars($meta['when']) ?></div>
                </div>
                <div class="ns-ev-switch">
                    <label class="ns-ch">
                        <input type="checkbox" name="ev_<?= $ev ?>_ch_email" value="1"
                               <?= in_array('email', $ch, true) ? 'checked' : '' ?>> Email
                    </label>
                    <label class="ns-ch">
                        <input type="checkbox" name="ev_<?= $ev ?>_ch_sms" value="1"
                               <?= in_array('sms', $ch, true) ? 'checked' : '' ?>> SMS
                    </label>
                    <label class="ds-switch">
                        <input type="checkbox" name="ev_<?= $ev ?>_on" value="1"
                               <?= $on ? 'checked' : '' ?>>
                        <span style="font-size:11.5px;font-weight:700;color:<?= $on ? 'var(--ds-success)' : 'var(--ds-ink-3)' ?>;">
                            <?= $on ? 'On' : 'Off' ?>
                        </span>
                    </label>
                </div>
            </div>

            <div class="ns-grid" style="padding:0;gap:10px;">
                <div class="ns-field" style="grid-column:1/-1;">
                    <label class="ns-label"><i class="fa fa-tag"></i> Email subject</label>
                    <input type="text" name="tpl_<?= $ev ?>_subject" class="ns-input"
                           value="<?= htmlspecialchars($s['notify_tpl_' . $ev . '_subject']) ?>">
                </div>
                <div class="ns-field" style="grid-column:1/-1;">
                    <label class="ns-label"><i class="fa fa-message"></i> Message body (used for both channels)</label>
                    <textarea name="tpl_<?= $ev ?>_body" class="ns-textarea"><?= htmlspecialchars($s['notify_tpl_' . $ev . '_body']) ?></textarea>
                    <div class="ns-chips">
                        <?php foreach ($meta['vars'] as $v): ?>
                        <span class="ns-chip">{<?= htmlspecialchars($v) ?>}</span>
                        <?php endforeach; ?>
                    </div>
                </div>
            </div>
        </div>
        <?php endforeach; ?>
    </div>

    <div class="ns-footer">
        <button type="submit" name="save" value="1" class="ns-btn ns-btn--primary">
            <i class="fa fa-floppy-disk"></i> Save notification settings
        </button>
        <span class="ns-hint">
            <i class="fa fa-shield-halved" style="color:var(--ds-success);"></i>
            Sends happen in the background of normal page loads — a failing gateway never blocks a save.
        </span>
    </div>

    <?php echo csrf_field(); ?>
    </form>

    <!-- ══ Log ══ -->
    <div class="ns-section" style="margin-top:16px;">
        <div class="ns-section-head">
            <i class="fa fa-clock-rotate-left" style="color:var(--ds-ink-3);"></i> Recent sends
            <span class="ns-tag"><?= count($recent) ?> shown</span>
        </div>

        <?php if (!$recent): ?>
        <div style="padding:26px 18px;text-align:center;font-size:12.5px;color:var(--ds-ink-3);">
            Nothing sent yet. Configure a channel above and use a test button.
        </div>
        <?php else: ?>
        <div style="overflow-x:auto;">
        <table class="ns-table">
            <thead>
                <tr>
                    <th>When</th><th>Event</th><th>Channel</th><th>To</th>
                    <th>Status</th><th>Detail</th>
                </tr>
            </thead>
            <tbody>
            <?php foreach ($recent as $row): ?>
                <tr>
                    <td class="ns-mono" style="white-space:nowrap;">
                        <?= htmlspecialchars(date('d M H:i', strtotime($row['created_at']))) ?>
                    </td>
                    <td><?= htmlspecialchars($row['event']) ?></td>
                    <td><?= htmlspecialchars($row['channel']) ?></td>
                    <td class="ns-mono"><?= htmlspecialchars($row['recipient']) ?></td>
                    <td>
                        <span class="ns-pill ns-pill--<?= htmlspecialchars($row['status']) ?>">
                            <?= htmlspecialchars($row['status']) ?>
                        </span>
                    </td>
                    <td style="max-width:320px;"><?= htmlspecialchars((string)$row['detail']) ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        </div>
        <?php endif; ?>
    </div>

</div>
</div>

<script>
/* Show only the provider block that is selected, and only the fields that
   provider actually uses. The field lists come from notify_sms_providers(), so
   adding a provider in PHP needs no change here. */
(function () {
    var sel = document.getElementById('nsProvider');
    if (!sel) return;

    var meta = <?= json_encode(array_map(function ($p) {
        return [
            'fields' => $p['fields'],
            'hint'   => $p['hint'],
            'url'    => $p['url'],
        ];
    }, $PROVIDERS), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?>;

    var named  = document.getElementById('nsNamed');
    var twilio = document.getElementById('nsTwilio');
    var http   = document.getElementById('nsHttp');
    var sender = document.getElementById('nsSenderWrap');
    var hint   = document.getElementById('nsNamedHint');
    var urlOv  = document.querySelector('input[name="notify_sms_url_override"]');

    function sync() {
        var m = meta[sel.value] || { fields: [], hint: '', url: '' };
        var f = m.fields || [];

        // A named provider has a token but no SID; Twilio has a SID.
        var isNamed = f.indexOf('token') !== -1 && f.indexOf('sid') === -1;

        named.style.display  = isNamed ? 'block' : 'none';
        twilio.style.display = sel.value === 'twilio' ? 'block' : 'none';
        http.style.display   = sel.value === 'http' ? 'block' : 'none';

        if (sender) sender.style.display = f.indexOf('sender') !== -1 ? 'block' : 'none';
        if (hint)   hint.textContent = m.hint || '';
        if (urlOv)  urlOv.placeholder = m.url || '';
    }

    sel.addEventListener('change', sync);
    sync();
})();
</script>

<?php include 'includes/footer.php'; ?>
