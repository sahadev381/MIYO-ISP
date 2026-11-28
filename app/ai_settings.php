<?php
include 'config.php';
include 'includes/auth.php';
require_once __DIR__ . '/includes/csrf.php';
csrf_verify();
requireView('settings');

$page_title = 'AI Assistant Settings';
$active     = 'settings';

$msg = ''; $msg_type = '';

if (isset($_POST['save'])) {
    $enabled  = isset($_POST['ai_enabled'])  ? '1' : '0';
    $greeting = $conn->real_escape_string(trim($_POST['ai_greeting'] ?? 'Hi! I am your ISP Assistant. How can I help you?'));

    foreach (['ai_enabled' => $enabled, 'ai_greeting' => $greeting] as $k => $v) {
        $conn->query("INSERT INTO system_config (config_key, config_value)
            VALUES ('$k','$v')
            ON DUPLICATE KEY UPDATE config_value='$v'");
    }
    $msg = 'AI Assistant settings saved successfully.'; $msg_type = 'success';
}

$res = $conn->query("SELECT config_key,config_value FROM system_config WHERE config_key IN ('ai_enabled','ai_greeting')");
$cfg = [];
if ($res) while ($r = $res->fetch_assoc()) $cfg[$r['config_key']] = $r['config_value'];

$enabled  = ($cfg['ai_enabled']  ?? '1') === '1';
$greeting = $cfg['ai_greeting']  ?? 'Hi! I am your ISP Assistant. How can I help you?';

include 'includes/header.php';
include 'includes/sidebar.php';
include 'includes/topbar.php';
?>

<div class="main" role="main">
<div>

<div style="margin-bottom:20px;">
    <h2 style="margin:0;font-size:19px;color:var(--text-primary);display:flex;align-items:center;gap:10px;">
        <i class="fa fa-robot" style="color:var(--ds-violet);"></i> AI Assistant Settings
    </h2>
    <p style="margin:4px 0 0;font-size:12.5px;color:var(--text-muted);">
        Smart customer support chatbot — no API key needed, works instantly
    </p>
</div>

<?php if ($msg): ?>
<div style="padding:11px 16px;border-radius:10px;margin-bottom:16px;display:flex;align-items:center;gap:10px;font-size:13px;
    background:color-mix(in srgb, var(--ds-success) 10%, transparent);border:1px solid color-mix(in srgb, var(--ds-success) 25%, transparent);color:var(--ds-success);">
    <i class="fa fa-check-circle"></i> <?= htmlspecialchars($msg) ?>
</div>
<?php endif; ?>

<!-- How it works -->
<div style="background:color-mix(in srgb, var(--ds-violet) 7%, transparent);border:1px solid color-mix(in srgb, var(--ds-violet) 20%, transparent);border-radius:12px;padding:16px 18px;margin-bottom:16px;">
    <div style="font-size:13.5px;font-weight:700;color:var(--ds-violet);margin-bottom:10px;">
        <i class="fa fa-robot"></i> How the AI Assistant works
    </div>
    <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(200px,1fr));gap:10px;">
        <?php foreach ([
            ['fa-database',    '#2563eb', 'Uses your DB',       'Reads customer plan, expiry, usage, billing in real-time'],
            ['fa-bolt',        '#f59e0b', 'Instant responses',  'No external API — responds in milliseconds'],
            ['fa-lock',        '#16a34a', '100% Free',          'No API key, no billing, no rate limits ever'],
            ['fa-shield-halved','#8b5cf6','Private & secure',   'Customer data never leaves your server'],
        ] as [$ico,$col,$title,$desc]): ?>
        <div style="background:var(--bg-card);border:1px solid var(--border-color);border-radius:9px;padding:12px;">
            <div style="display:flex;align-items:center;gap:7px;margin-bottom:5px;">
                <i class="fa <?= $ico ?>" style="color:<?= $col ?>;"></i>
                <strong style="font-size:12.5px;color:var(--text-primary);"><?= $title ?></strong>
            </div>
            <div style="font-size:11.5px;color:var(--text-muted);"><?= $desc ?></div>
        </div>
        <?php endforeach; ?>
    </div>
</div>

<form method="post">

<!-- Enable/Disable -->
<div style="background:var(--bg-card);border:1px solid var(--border-color);border-radius:14px;overflow:hidden;margin-bottom:14px;box-shadow:var(--shadow-sm);">
    <div style="padding:13px 18px;border-bottom:1px solid var(--border-color);font-size:14px;font-weight:700;color:var(--text-primary);border-left:4px solid var(--ds-violet);">
        <i class="fa fa-toggle-on" style="color:var(--ds-violet);margin-right:8px;"></i> Status
    </div>
    <div style="padding:16px 18px;">
        <label style="display:flex;align-items:center;gap:12px;cursor:pointer;padding:12px;border-radius:10px;border:1.5px solid <?= $enabled?'var(--ds-violet)':'var(--border-color)' ?>;background:<?= $enabled?'color-mix(in srgb, var(--ds-violet) 6%, transparent)':'var(--bg-card)' ?>;">
            <input type="checkbox" name="ai_enabled" value="1" <?= $enabled?'checked':'' ?> style="width:18px;height:18px;cursor:pointer;accent-color:var(--ds-violet);">
            <div>
                <div style="font-weight:700;font-size:13.5px;color:var(--text-primary);">Enable AI Assistant chatbot</div>
                <div style="font-size:12px;color:var(--text-muted);margin-top:2px;">Shows floating chat button on all customer portal pages</div>
            </div>
            <span style="margin-left:auto;background:<?= $enabled?'var(--ds-success-soft)':'var(--ds-surface-2)' ?>;color:<?= $enabled?'var(--ds-success)':'var(--ds-ink-3)' ?>;padding:2px 10px;border-radius:20px;font-size:11px;font-weight:700;">
                <?= $enabled ? 'Enabled' : 'Disabled' ?>
            </span>
        </label>
    </div>
</div>

<!-- Greeting message -->
<div style="background:var(--bg-card);border:1px solid var(--border-color);border-radius:14px;overflow:hidden;margin-bottom:14px;box-shadow:var(--shadow-sm);">
    <div style="padding:13px 18px;border-bottom:1px solid var(--border-color);font-size:14px;font-weight:700;color:var(--text-primary);border-left:4px solid var(--ds-success);">
        <i class="fa fa-comment" style="color:var(--ds-success);margin-right:8px;"></i> Welcome Message
    </div>
    <div style="padding:16px 18px;">
        <label style="font-size:11.5px;font-weight:600;color:var(--text-secondary);text-transform:uppercase;letter-spacing:.4px;display:block;margin-bottom:6px;">
            First message shown when customer opens the chat
        </label>
        <textarea name="ai_greeting" rows="2"
            style="width:100%;padding:9px 12px;border-radius:8px;border:1.5px solid var(--border-input);background:var(--bg-input);color:var(--text-primary);font-size:13px;font-family:inherit;outline:none;resize:vertical;box-sizing:border-box;"><?= htmlspecialchars($greeting) ?></textarea>
    </div>
</div>

<!-- What it can answer -->
<div style="background:var(--bg-card);border:1px solid var(--border-color);border-radius:14px;overflow:hidden;margin-bottom:16px;box-shadow:var(--shadow-sm);">
    <div style="padding:13px 18px;border-bottom:1px solid var(--border-color);font-size:14px;font-weight:700;color:var(--text-primary);border-left:4px solid var(--ds-brand);">
        <i class="fa fa-list-check" style="color:var(--ds-brand);margin-right:8px;"></i> Topics it can answer
    </div>
    <div style="padding:14px 18px;display:grid;grid-template-columns:repeat(auto-fit,minmax(180px,1fr));gap:5px 16px;">
        <?php foreach ([
            ['fa-wifi',            'Plan & speed details'],
            ['fa-calendar-days',   'Expiry & renewal info'],
            ['fa-signal',          'Connection status (live)'],
            ['fa-chart-bar',       'Monthly data usage'],
            ['fa-file-invoice',    'Invoice & billing history'],
            ['fa-tachometer-alt',  'Slow internet troubleshooting'],
            ['fa-wifi',            'WiFi name & password help'],
            ['fa-router',          'Router restart guide'],
            ['fa-headset',         'Support ticket help'],
            ['fa-user',            'Profile & contact info'],
            ['fa-wallet',          'Wallet balance'],
            ['fa-clock',           'Grace period info'],
        ] as [$ico,$lbl]): ?>
        <div style="display:flex;align-items:center;gap:7px;padding:5px 0;font-size:12.5px;color:var(--text-secondary);">
            <i class="fa <?= $ico ?>" style="color:var(--ds-ink-3);width:14px;text-align:center;font-size:11px;"></i>
            <?= $lbl ?>
        </div>
        <?php endforeach; ?>
    </div>
</div>

<button type="submit" name="save" style="display:inline-flex;align-items:center;gap:7px;padding:10px 22px;border-radius:9px;border:none;background:var(--ds-brand);color:var(--ds-ink-inverse);font-size:13px;font-weight:700;cursor:pointer;font-family:inherit;">
    <i class="fa fa-floppy-disk"></i> Save Settings
</button>

<?php echo csrf_field(); ?>
</form>
</div>
</div>

<?php include 'includes/footer.php'; ?>
