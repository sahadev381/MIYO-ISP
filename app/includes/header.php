<?php
/* ── Apply theme class instantly before any HTML renders ── */
$saved_theme = '';

$favicon = 'default.ico';

/* Read favicon from the key/value table.
   NOTE: system_config has no `favicon` column — only config_key/config_value.
   The old fallback query below threw "Unknown column 'favicon' in 'field list'"
   on every page that included this header. */
try {
    $config_query = $conn->query("SELECT config_value AS favicon FROM system_config WHERE config_key='favicon' AND config_value!='' LIMIT 1");

    if ($config_query && $config_query->num_rows > 0) {
        $row = $config_query->fetch_assoc();

        if (
            !empty($row['favicon']) &&
            file_exists(__DIR__ . '/../uploads/' . $row['favicon'])
        ) {
            $favicon = 'uploads/' . $row['favicon'];
        }
    }
} catch (Throwable $e) {
    error_log('header.php: favicon lookup failed — ' . $e->getMessage());
}

?><!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title><?= htmlspecialchars($page_title ?? 'ISP System') ?></title>
<meta name="description" content="ISP System — customer, billing, network and support management.">
<meta name="robots" content="noindex, nofollow">

<!-- ── Prevent flash of wrong theme + sidebar state ── -->
<script>
(function(){
    try {
        var t  = localStorage.getItem('theme');
        var sb = localStorage.getItem('sb_state');
        /* default=light: only mark dark when saved as 'dark'.
           Set on <html> so tokens.css can paint before <body> exists. */
        if (t === 'dark') document.documentElement.setAttribute('data-ds-theme', 'dark');
        else if (t === null && window.matchMedia && window.matchMedia('(prefers-color-scheme: dark)').matches)
            document.documentElement.setAttribute('data-ds-theme', 'dark');
        if (sb === 'icons') document.documentElement.classList.add('sb-pre-icons');
    } catch(e){}
})();
</script>
<link rel="icon" type="image/png" href="/isp-system/<?= htmlspecialchars($favicon) ?>">
<!-- ── Fonts ── -->
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&family=JetBrains+Mono:wght@400;500;600&family=Inter:wght@300;400;500;600;700&display=swap" rel="stylesheet">

<!-- ── Icons ── -->
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css">
<link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.0/font/bootstrap-icons.css">

<!-- ── Bootstrap ── -->
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet">

<!-- ── Map libs ── -->
<link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css">
<link rel="stylesheet" href="https://unpkg.com/leaflet-draw/dist/leaflet.draw.css">

<!-- ── System stylesheets (legacy first, design system second) ──
     Order matters: the DS layer re-skins the legacy shell class names by
     winning the cascade, so it must come after theme.css / forms.css. -->
<link rel="stylesheet" href="/isp-system/assets/css/theme.css">
<link rel="stylesheet" href="/isp-system/assets/css/forms.css">
<link rel="stylesheet" href="/isp-system/assets/css/media.css">

<link rel="stylesheet" href="/isp-system/assets/css/ds/tokens.css">
<link rel="stylesheet" href="/isp-system/assets/css/ds/base.css">
<link rel="stylesheet" href="/isp-system/assets/css/ds/shell.css?v=1">
<link rel="stylesheet" href="/isp-system/assets/css/ds/layout.css">
<link rel="stylesheet" href="/isp-system/assets/css/ds/components.css">
<link rel="stylesheet" href="/isp-system/assets/css/ds/utilities.css">
<!-- skin.css is the decorative layer (gradient, glass, glow) and must stay
     after the other design-system files so it wins that cascade.
     classic.css is loaded AFTER it: the unified classic theme flattens those
     decorations and is the single source of truth for colour and shape.
     Removing this one link rolls the whole classic theme back. -->
<link rel="stylesheet" href="/isp-system/assets/css/ds/skin.css">
<link rel="stylesheet" href="/isp-system/assets/css/ds/classic.css?v=2">

<!-- ── Runtime Design-System overrides ──
     Injected AFTER classic.css so saved customisations win the cascade. The
     helper falls back to the shipped defaults when nothing is stored, so this
     can never break the base theme. -->
<?php
require_once __DIR__ . '/design_system.php';
if (function_exists('ds_render_custom_css')) {
    echo '<style id="ds-custom">' . ds_render_custom_css() . '</style>';
}
/* Extra Design-System options (sidebar + table layout) are stored separately in
   system_config.ds_extra and rendered by dsx_render_css(). They were previously
   only visible in the admin preview because header.php never injected them —
   so saved sidebar / table customisations never reached live pages. */
require_once __DIR__ . '/design_extra.php';
if (function_exists('dsx_render_css')) {
    echo '<style id="dsx-custom">' . dsx_render_css() . '</style>';
}
?>

<!-- ── Anti-FOUC: collapse the rail before the shell paints ──
     Only the one rule is needed now; the shell is a grid whose column width
     is a single variable, so there is no longer a set of fixed-pane offsets
     to keep in sync. -->
<style>
html.sb-pre-icons .layout { --ds-shell-nav: var(--ds-sidebar-w-collapsed); }
html.sb-pre-icons .sb-label,
html.sb-pre-icons .sb-chevron,
html.sb-pre-icons .sb-section-label { display: none !important; }
html.sb-pre-icons .sb-logo { justify-content: center; padding-inline: 0; }
body { transition: background-color 0.25s ease, color 0.25s ease; }
</style>

<!-- ── Shell behaviour: drawer, icon rail, submenu accordion ──
     Loaded here rather than from footer.php because 25 pages never include the
     footer, which silently left them with no working hamburger and no sidebar
     accordion at all (tickets.php, import_customers.php and
     report/call_report.php are all in the sidebar). `defer` means it still runs
     after the document is parsed, so querying the nav here is safe. -->
<script src="/isp-system/assets/js/ds/shell.js" defer></script>

<!-- ── JS libraries ── -->
<script src="https://d3js.org/d3.v7.min.js"></script>
<script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js"></script>
<script src="https://unpkg.com/leaflet-draw/dist/leaflet.draw.js"></script>
<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.0/dist/chart.umd.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/raphael@2.3.0/raphael.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/justgage@1.3.5/justgage.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/js/bootstrap.bundle.min.js"></script>

</head>
<body>

<!-- ── Hand the pre-paint state over to <body> ── -->
<script>
(function(){
    try {
        /* Default=light. Add dark only if the user chose it. */
        var _t = localStorage.getItem('theme');
        if (_t === 'dark' || (_t === null && window.matchMedia && window.matchMedia('(prefers-color-scheme: dark)').matches)) document.body.classList.add('dark');
        if (localStorage.getItem('sb_state') === 'icons') document.body.classList.add('sb-icons');
        /* Hand-off complete — drop the <html> markers so nothing double-applies */
        document.documentElement.removeAttribute('data-ds-theme');
        document.documentElement.classList.remove('sb-pre-icons');
    } catch(e){}
})();
</script>

<!-- ── Mobile drawer scrim ── -->
<div class="ds-backdrop" aria-hidden="true"></div>

<!-- ── Inbound call popup ── -->
<?php if (function_exists('moduleEnabled') && moduleEnabled('call_center')): ?>
<div id="inboundPopup" class="ds-card" hidden role="alertdialog" aria-labelledby="inboundTitle"
     style="position:fixed;top:var(--ds-space-4);right:var(--ds-space-4);z-index:var(--ds-z-toast);
            min-width:270px;max-width:calc(100vw - 2rem);padding:var(--ds-space-4);
            box-shadow:var(--ds-shadow-lg);border-color:var(--ds-brand);">
    <div id="inboundTitle" style="display:flex;align-items:center;gap:var(--ds-space-2);
                font-size:var(--ds-text-sm);font-weight:var(--ds-weight-bold);
                color:var(--ds-ink);margin-bottom:var(--ds-space-2);">
        <i class="fa fa-phone-volume" style="color:var(--ds-brand);"></i> Incoming call
    </div>
    <p id="callerNumber" class="ds-num"
       style="margin:0 0 var(--ds-space-3);font-size:var(--ds-text-md);color:var(--ds-ink-2);"></p>
    <div style="display:flex;gap:var(--ds-space-2);">
        <button type="button" onclick="openCustomer()" class="ds-btn ds-btn--primary ds-btn--sm">
            <i class="fa fa-user"></i> Open customer
        </button>
        <button type="button" onclick="closePopup()" class="ds-btn ds-btn--ghost ds-btn--sm">
            <i class="fa fa-xmark"></i> Dismiss
        </button>
    </div>
</div>

<script>
function checkInboundCalls(){
    fetch("call_center/get_inbound_call.php")
        .then(r => r.json())
        .then(data => {
            if (data.status === "ringing") openInboundPopup(data.number, data.username);
        })
        .catch(()=>{});
}
function openInboundPopup(number, username){
    document.getElementById("callerNumber").textContent = "Caller: " + number;
    document.getElementById("inboundPopup").hidden = false;
    window.incomingUser = username;
}
function openCustomer(){
    if (!window.incomingUser) { alert("Customer not found"); return; }
    window.location.href = "call_center/profile.php?user=" + window.incomingUser;
}
function closePopup(){
    document.getElementById("inboundPopup").hidden = true;
}
setInterval(checkInboundCalls, 5000);
</script>
<?php endif; /* call_center module */ ?>

<div class="layout">
