<?php
session_start();
if (!isset($_SESSION['customer_id'])) {
    header("Location: ../customer/login.php");
    exit;
}

/* Load customer data for sidebar */
if (!isset($conn)) include_once __DIR__ . '/../user-config.php';

/* Gateway helpers are shared by the customer portal pages. */
require_once __DIR__ . '/../includes/payment_gateways.php';

$_cu = $conn->query("
    SELECT c.*,p.name AS plan_name,p.speed,p.price,b.name AS branch_name
    FROM customers c
    LEFT JOIN plans p ON c.plan_id = p.id
    LEFT JOIN branches b ON c.branch_id = b.id
    WHERE c.id = " . (int)$_SESSION['customer_id']
)->fetch_assoc();

$_cu_username = $_cu['username']     ?? 'Customer';
$_cu_name     = $_cu['full_name']    ?? $_cu_username;
$_cu_plan     = $_cu['plan_name']    ?? 'No Plan';
$_cu_expiry   = $_cu['expiry']       ?? '';
$_cu_status   = $_cu['status']       ?? 'inactive';
$_cu_init     = strtoupper(substr($_cu_name, 0, 1));

$_open_tickets = (int)$conn->query("SELECT COUNT(*) c FROM tickets WHERE customer_id=" . (int)$_SESSION['customer_id'] . " AND status='Open'")->fetch_assoc()['c'];

$_exp_days = 0;
if ($_cu_expiry) {
    $_exp_days = (int)ceil((strtotime($_cu_expiry) - time()) / 86400);
}
$_exp_pct   = min(100, max(0, $_cu['validity'] ?? 30 > 0 ? round($_exp_days / ($_cu['validity'] ?? 30) * 100) : 0));
$_exp_class = $_exp_days > 10 ? 'exp-good' : ($_exp_days > 3 ? 'exp-warn' : 'exp-danger');

/* Current page for active nav */
$_cp = basename($_SERVER['PHP_SELF']);

/* Apply saved theme */
$_theme_class = '';
if (isset($_COOKIE['cp_theme']) && $_COOKIE['cp_theme'] === 'dark') $_theme_class = 'dark';
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= htmlspecialchars($page_title ?? 'Customer Portal') ?> — ISP Portal</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css">
    <!-- The design system. The portal resolves its colours from the same
         tokens as the admin shell, so the product has one brand and the
         Design-System editor changes both. classic.css is the theme layer
         and carries the light and dark token sets; user-theme.css comes
         after it because it owns the portal's own components. -->
    <link rel="stylesheet" href="../assets/css/ds/tokens.css">
    <link rel="stylesheet" href="../assets/css/ds/base.css">
    <link rel="stylesheet" href="../assets/css/ds/classic.css?v=2">
    <link rel="stylesheet" href="../assets/css/user-theme.css">
    <?php
    /* Whatever a superadmin saved in the Design-System editor has to reach
       the portal too — otherwise the editor would only restyle the admin
       and the two halves of the product would drift apart again. */
    require_once __DIR__ . '/design_system.php';
    if (function_exists('ds_render_custom_css')) {
        echo '<style id="ds-custom">' . ds_render_custom_css() . '</style>';
    }
    /* The editor's extra options — table layout, spacing — reach the
       customer portal too, so the portal's tables follow the same choices
       the administrator made for the admin shell. */
    require_once __DIR__ . '/design_extra.php';
    if (function_exists('dsx_render_css')) {
        echo '<style id="dsx-custom">' . dsx_render_css() . '</style>';
    }

    /* ── The AI Assistant switch ───────────────────────────────────────────
       Settings -> AI Assistant can turn the assistant off. It used to have
       no effect at all: the button was rendered on every portal page and
       the chat endpoint answered regardless, so an administrator who
       switched it off saw no change. Read the setting once and honour it
       in both places — the button here and the endpoint. */
    $ai_cfg = [];
    $ai_row = $conn->query("SELECT config_key,config_value FROM system_config
                            WHERE config_key IN ('ai_enabled','ai_greeting') LIMIT 2");
    if ($ai_row) while ($r = $ai_row->fetch_assoc()) $ai_cfg[$r['config_key']] = $r['config_value'];
    $ai_on    = ($ai_cfg['ai_enabled'] ?? '1') === '1';
    $ai_greet = trim((string)($ai_cfg['ai_greeting'] ?? ''));
    if ($ai_greet === '') {
        $ai_greet = 'Hi! I am your ISP Assistant. How can I help you?';
    }
    ?>
    <?php if ($ai_on): ?>
    <script src="../assets/js/chat.js" defer></script>
    <script>
        /* The greeting the administrator wrote in Settings -> AI Assistant. */
        window.AI_GREETING = <?= json_encode($ai_greet) ?>;
    </script>
    <?php endif; ?>
    <script>
        /* Apply theme instantly before paint */
        (function(){
            var t = document.cookie.split(';').find(c=>c.trim().startsWith('cp_theme='));
            if (t && t.split('=')[1].trim()==='dark') document.documentElement.className='dark-pre';
    else if (!t && window.matchMedia && window.matchMedia('(prefers-color-scheme: dark)').matches) document.documentElement.className='dark-pre';
        })();
    </script>
</head>
<body class="<?= $_theme_class ?>">

<!-- ── Sidebar ── -->
<aside class="cp-sidebar" id="cpSidebar">

    <!-- Logo -->
    <div class="cp-logo">
        <div class="cp-logo-icon"><i class="fa fa-tower-broadcast"></i></div>
        <div>
            <div class="cp-logo-text">ISP Portal</div>
            <div class="cp-logo-sub">Customer Panel</div>
        </div>
    </div>

    <!-- User card -->
    <div style="padding:10px 10px 0;">
        <div class="cp-user-card">
            <div class="cp-user-av"><?= $_cu_init ?></div>
            <div style="min-width:0;">
                <div class="cp-user-name" style="white-space:nowrap;overflow:hidden;text-overflow:ellipsis;">
                    <?= htmlspecialchars($_cu_name) ?>
                </div>
                <div class="cp-user-plan"><?= htmlspecialchars($_cu_plan) ?></div>
            </div>
        </div>
    </div>

    <!-- Nav -->
    <nav class="cp-nav">
        <div class="cp-nav-label">Main</div>
        <a href="dashboard.php" class="cp-nav-link <?= $_cp==='dashboard.php'?'active':'' ?>">
            <i class="fa fa-gauge-high"></i> Dashboard
        </a>
        <a href="usage.php" class="cp-nav-link <?= $_cp==='usage.php'?'active':'' ?>">
            <i class="fa fa-chart-bar"></i> Usage
        </a>
        <a href="invoices.php" class="cp-nav-link <?= $_cp==='invoices.php'?'active':'' ?>">
            <i class="fa fa-file-invoice"></i> Invoices
        </a>
        <a href="renew.php" class="cp-nav-link <?= $_cp==='renew.php'?'active':'' ?>">
            <i class="fa fa-rotate-right"></i> Renew Plan
        </a>
        <a href="plan.php" class="cp-nav-link <?= $_cp==='plan.php'?'active':'' ?>">
            <i class="fa fa-arrows-rotate"></i> Change Plan
        </a>

        <div class="cp-nav-label">Support</div>
        <a href="tickets.php" class="cp-nav-link <?= $_cp==='tickets.php'||$_cp==='ticket_view.php'?'active':'' ?>">
            <i class="fa fa-headset"></i> Support Tickets
            <?php if ($_open_tickets > 0): ?>
            <span style="background:var(--ds-danger);color:var(--ds-ink-inverse);border-radius:20px;padding:1px 6px;font-size:10px;font-weight:700;margin-left:auto;">
                <?= $_open_tickets ?>
            </span>
            <?php endif; ?>
        </a>
        <a href="ticket_new.php" class="cp-nav-link <?= $_cp==='ticket_new.php'?'active':'' ?>">
            <i class="fa fa-plus-circle"></i> New Ticket
        </a>

        <a href="router.php" class="cp-nav-link <?= $_cp==='router.php'?'active':'' ?>">
            <i class="fa fa-router"></i> My Router
        </a>

        <div class="cp-nav-label">Account</div>
        <a href="profile.php" class="cp-nav-link <?= $_cp==='profile.php'?'active':'' ?>">
            <i class="fa fa-user-gear"></i> Profile
        </a>
        <a href="change_password.php" class="cp-nav-link <?= $_cp==='change_password.php'?'active':'' ?>">
            <i class="fa fa-key"></i> Change Password
        </a>

        <div style="border-top:1px solid rgba(255,255,255,0.07);margin:10px 4px;"></div>
        <a href="logout.php" class="cp-nav-link danger">
            <i class="fa fa-right-from-bracket"></i> Logout
        </a>
    </nav>

</aside>

<!-- ── Topbar ── -->
<div class="cp-topbar" id="cpTopbar">
    <div style="display:flex;align-items:center;gap:10px;">
        <button class="cp-icon-btn" id="sidebarToggle" title="Menu">
            <i class="fa fa-bars"></i>
        </button>
        <span class="cp-topbar-title"><?= htmlspecialchars($page_title ?? 'Customer Portal') ?></span>
    </div>
    <div class="cp-topbar-right">
        <!-- Expiry info in topbar -->
        <?php if ($_cu_expiry): ?>
        <div style="font-size:12px;color:<?= $_exp_days <= 3 ? 'var(--ds-danger)' : ($_exp_days <= 7 ? 'var(--ds-warning)' : 'var(--ds-ink-3)') ?>;">
            <i class="fa fa-calendar" style="margin-right:4px;"></i>
            <?= $_exp_days > 0 ? $_exp_days . 'd left' : 'Expired' ?>
        </div>
        <?php endif; ?>
        <!-- Language switcher -->
        <div style="display:inline-flex;align-items:center;gap:4px;margin-right:6px;">
            <a href="?lang=en" style="font-size:11px;font-weight:700;padding:3px 7px;border-radius:6px;text-decoration:none;color:var(--ds-ink-3);<?= lang_locale()==='en'?'background:var(--ds-brand-soft);color:var(--ds-brand);':'' ?>">EN</a>
            <a href="?lang=ne" style="font-size:11px;font-weight:700;padding:3px 7px;border-radius:6px;text-decoration:none;color:var(--ds-ink-3);<?= lang_locale()==='ne'?'background:var(--ds-brand-soft);color:var(--ds-brand);':'' ?>">NE</a>
        </div>
        <!-- Theme toggle -->
        <button class="cp-icon-btn" id="themeToggle" title="Toggle theme">
            <i class="fa fa-<?= $_theme_class === 'dark' ? 'sun' : 'moon' ?>" id="themeIcon"></i>
        </button>
    </div>
</div>

<!-- ── Main content wrapper ── -->
<main class="cp-main" id="cpMain">

<script>
/* Sidebar toggle */
document.getElementById('sidebarToggle').addEventListener('click', function(){
    document.getElementById('cpSidebar').classList.toggle('open');
});
/* Theme toggle */
document.getElementById('themeToggle').addEventListener('click', function(){
    var isDark = document.body.classList.toggle('dark');
    document.getElementById('themeIcon').className = isDark ? 'fa fa-sun' : 'fa fa-moon';
    document.cookie = 'cp_theme=' + (isDark ? 'dark' : 'light') + '; path=/; max-age=31536000';
});
/* Close sidebar on outside click (mobile) */
document.addEventListener('click', function(e){
    var sb = document.getElementById('cpSidebar');
    if (sb.classList.contains('open') && !sb.contains(e.target) && !document.getElementById('sidebarToggle').contains(e.target))
        sb.classList.remove('open');
});
</script>

<!-- ══════════════════════════════════════════════
     AI ASSISTANT CHATBOT WIDGET
══════════════════════════════════════════════ -->
<style>
/* ── Floating button ── */
#aiChatBtn {
    position:fixed;
    bottom:24px; right:24px;
    width:54px; height:54px;
    border-radius:50%;
    background:linear-gradient(135deg, var(--ds-brand), var(--ds-violet));
    color:var(--ds-ink-inverse);
    border:none; cursor:pointer;
    box-shadow:0 4px 20px color-mix(in srgb, var(--ds-brand) 45%, transparent);
    display:flex; align-items:center; justify-content:center;
    font-size:22px;
    z-index:9000;
    transition:transform 0.2s, box-shadow 0.2s;
    font-family:inherit;
}
#aiChatBtn:hover { transform:scale(1.1); box-shadow:0 6px 28px color-mix(in srgb, var(--ds-brand) 55%, transparent); }
#aiChatBtn .ai-badge {
    position:absolute; top:-3px; right:-3px;
    width:18px; height:18px; border-radius:50%;
    background:var(--ds-danger); color:var(--ds-ink-inverse);
    font-size:10px; font-weight:700;
    display:none; align-items:center; justify-content:center;
    border:2px solid var(--ds-ink-inverse);
}
#aiChatBtn .ai-badge.show { display:flex; }

/* ── Chat window ── */
#aiChatWin {
    position:fixed;
    bottom:88px; right:24px;
    width:360px;
    max-height:520px;
    background:var(--bg-card, var(--ds-surface));
    border:1px solid var(--border, var(--ds-line));
    border-radius:18px;
    box-shadow:0 16px 48px rgba(0,0,0,0.18);
    z-index:8999;
    display:none;
    flex-direction:column;
    overflow:hidden;
    animation:chatSlideIn 0.2s ease;
    font-family:'Inter', sans-serif;
}
#aiChatWin.open { display:flex; }

@keyframes chatSlideIn {
    from { opacity:0; transform:translateY(16px) scale(0.97); }
    to   { opacity:1; transform:translateY(0) scale(1); }
}

/* ── Header ── */
.ai-head {
    background:linear-gradient(135deg, var(--ds-brand), var(--ds-violet));
    padding:14px 16px;
    display:flex; align-items:center; gap:10px;
    flex-shrink:0;
}
.ai-head-av {
    width:36px; height:36px; border-radius:50%;
    background:rgba(255,255,255,0.2);
    display:flex; align-items:center; justify-content:center;
    font-size:17px; color:var(--ds-ink-inverse); flex-shrink:0;
}
.ai-head-info { flex:1; }
.ai-head-name { font-size:14px; font-weight:700; color:var(--ds-ink-inverse); }
.ai-head-status { font-size:11px; color:rgba(255,255,255,0.75); display:flex; align-items:center; gap:4px; margin-top:1px; }
.ai-head-dot { width:7px; height:7px; border-radius:50%; background:var(--ds-success); }
.ai-close-btn { background:rgba(255,255,255,0.15); border:none; border-radius:8px; width:30px; height:30px; cursor:pointer; color:var(--ds-ink-inverse); font-size:14px; display:flex; align-items:center; justify-content:center; flex-shrink:0; transition:background 0.15s; }
.ai-close-btn:hover { background:rgba(255,255,255,0.25); }

/* ── Messages area ── */
#aiMessages {
    flex:1;
    overflow-y:auto;
    padding:14px 14px 8px;
    display:flex;
    flex-direction:column;
    gap:10px;
    scrollbar-width:thin;
    scrollbar-color:var(--ds-line) transparent;
    max-height:340px;
}

.ai-msg {
    display:flex;
    align-items:flex-end;
    gap:7px;
    animation:msgFade 0.2s ease;
}
@keyframes msgFade { from { opacity:0; transform:translateY(6px); } to { opacity:1; transform:translateY(0); } }

.ai-msg.user { flex-direction:row-reverse; }

.ai-msg-av {
    width:28px; height:28px; border-radius:50%;
    display:flex; align-items:center; justify-content:center;
    font-size:12px; font-weight:700; flex-shrink:0;
}
.ai-msg.bot  .ai-msg-av { background:linear-gradient(135deg,var(--ds-brand),var(--ds-violet)); color:var(--ds-ink-inverse); }
.ai-msg.user .ai-msg-av { background:var(--ds-line); color:var(--ds-ink-2); }

.ai-msg-bubble {
    max-width:80%;
    padding:9px 13px;
    border-radius:14px;
    font-size:13px;
    line-height:1.55;
    word-break:break-word;
}
.ai-msg.bot  .ai-msg-bubble { background:var(--bg-input, var(--ds-surface-2)); color:var(--text-primary, var(--ds-ink)); border-radius:14px 14px 14px 3px; border:1px solid var(--border, var(--ds-line)); }
.ai-msg.user .ai-msg-bubble { background:linear-gradient(135deg,var(--ds-brand),var(--ds-accent)); color:var(--ds-ink-inverse); border-radius:14px 14px 3px 14px; }

/* Typing indicator */
.ai-typing .ai-msg-bubble { padding:11px 16px; }
.ai-dots { display:flex; gap:4px; align-items:center; }
.ai-dot { width:7px; height:7px; border-radius:50%; background:var(--ds-ink-3); animation:dotBounce 1.2s infinite; }
.ai-dot:nth-child(2) { animation-delay:0.2s; }
.ai-dot:nth-child(3) { animation-delay:0.4s; }
@keyframes dotBounce { 0%,80%,100% { transform:translateY(0); } 40% { transform:translateY(-6px); } }

/* ── Quick replies ── */
.ai-quick-btns {
    display:flex; gap:6px; flex-wrap:wrap;
    padding:0 14px 8px;
}
.ai-qbtn {
    padding:5px 11px;
    border-radius:20px;
    border:1.5px solid var(--border, var(--ds-line));
    background:var(--bg-card, var(--ds-surface));
    color:var(--ds-brand);
    font-size:11.5px; font-weight:600;
    cursor:pointer;
    transition:all 0.15s;
    font-family:inherit;
    white-space:nowrap;
}
.ai-qbtn:hover { background:var(--ds-brand-soft); border-color:var(--ds-accent); }

/* ── Input bar ── */
.ai-input-bar {
    display:flex; align-items:center; gap:8px;
    padding:10px 12px;
    border-top:1px solid var(--border, var(--ds-line));
    flex-shrink:0;
    background:var(--bg-card, var(--ds-surface));
}
#aiInput {
    flex:1;
    border:1.5px solid var(--border, var(--ds-line));
    border-radius:20px;
    padding:8px 14px;
    font-size:13px;
    outline:none;
    background:var(--bg-input, var(--ds-surface-2));
    color:var(--text-primary, var(--ds-ink));
    font-family:inherit;
    resize:none;
    max-height:80px;
    transition:border-color 0.15s;
}
#aiInput:focus { border-color:var(--ds-brand); }
#aiInput::placeholder { color:var(--ds-ink-3); }
#aiSendBtn {
    width:36px; height:36px;
    border-radius:50%;
    background:linear-gradient(135deg,var(--ds-brand),var(--ds-violet));
    border:none; cursor:pointer; color:var(--ds-ink-inverse);
    font-size:14px;
    display:flex; align-items:center; justify-content:center;
    flex-shrink:0;
    transition:opacity 0.15s, transform 0.15s;
}
#aiSendBtn:hover { opacity:0.88; transform:scale(1.05); }
#aiSendBtn:disabled { opacity:0.4; cursor:not-allowed; transform:none; }

/* Mobile */
@media (max-width: 480px) {
    #aiChatWin { width:calc(100vw - 16px); right:8px; bottom:80px; }
    #aiChatBtn { bottom:16px; right:16px; }
}
</style>

<?php if ($ai_on): ?>
<!-- Floating button -->
<button id="aiChatBtn" title="AI Assistant" onclick="toggleChat()">
    <i class="fa fa-robot" id="aiChatIcon"></i>
    <span class="ai-badge" id="aiBadge"></span>
</button>

<!-- Chat window -->
<div id="aiChatWin" style="display:none;">
    <!-- Header -->
    <div class="ai-head">
        <div class="ai-head-av"><i class="fa fa-robot"></i></div>
        <div class="ai-head-info">
            <div class="ai-head-name">ISP Assistant</div>
            <div class="ai-head-status">
                <span class="ai-dot"></span> Always available
            </div>
        </div>
        <button class="ai-close-btn" onclick="toggleChat()"><i class="fa fa-xmark"></i></button>
    </div>

    <!-- Messages -->
    <div id="aiMessages">
        <!-- Welcome message injected by JS -->
    </div>

    <!-- Quick reply buttons -->
    <div class="ai-quick-btns" id="aiQuickBtns">
        <button class="ai-qbtn" onclick="sendQuick('What is my plan?')">My plan</button>
        <button class="ai-qbtn" onclick="sendQuick('When does my account expire?')">Expiry</button>
        <button class="ai-qbtn" onclick="sendQuick('My internet is slow, what can I do?')">Slow internet</button>
        <button class="ai-qbtn" onclick="sendQuick('How do I change my WiFi password?')">WiFi help</button>
    </div>

    <!-- Input -->
    <div class="ai-input-bar">
        <textarea id="aiInput" placeholder="Ask anything about your account…" rows="1" onkeydown="if(event.key==='Enter'&&!event.shiftKey){event.preventDefault();sendMessage();}"></textarea>
        <button id="aiSendBtn" onclick="sendMessage()" title="Send">
            <i class="fa fa-paper-plane"></i>
        </button>
    </div>
</div>
<?php endif; ?>

