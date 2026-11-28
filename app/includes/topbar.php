<?php
/* topbar.php
   Safe to include from any page — report/ subdirectory pages or root pages.
   auth.php functions (canEdit, isSuperAdmin etc.) are loaded only if not already loaded.
*/
if (session_status() === PHP_SESSION_NONE) session_start();

if (!isset($conn)) {
    $base = dirname(__DIR__); // works from both /isp-system/ and /isp-system/report/
    include_once $base . '/config.php';
}

/* Load auth only if functions not already defined */
if (!function_exists('isSuperAdmin')) {
    $auth_path = dirname(__DIR__) . '/includes/auth.php';
    if (file_exists($auth_path)) include_once $auth_path;
}

/* Safe wrappers — in case auth.php never loaded */
if (!function_exists('isSuperAdmin')) {
    function isSuperAdmin() {
        return isset($_SESSION['role']) && $_SESSION['role'] === 'superadmin';
    }
}
if (!function_exists('canEdit')) {
    function canEdit($module) { return isSuperAdmin(); }
}
if (!function_exists('canView')) {
    function canView($module) { return isSuperAdmin(); }
}
if (!function_exists('canAdd')) {
    function canAdd($module)    { return isSuperAdmin(); }
    function canDelete($module) { return isSuperAdmin(); }
    function canExport($module) { return isSuperAdmin(); }
    function canTab($tab)       { return isSuperAdmin(); }
    function canAction($action) { return isSuperAdmin(); }
}

/* Ticket count — branch-aware */
$openTickets = 0;
if (isset($conn)) {
    if (isSuperAdmin()) {
        $tq = $conn->query("SELECT COUNT(*) c FROM tickets WHERE status='Open'");
    } else {
        $bid = (int)($_SESSION['branch_id'] ?? 0);
        $tq  = $conn->query("SELECT COUNT(*) c FROM tickets WHERE status='Open' AND branch_id=$bid");
    }
    if ($tq) $openTickets = (int)$tq->fetch_assoc()['c'];
}

$page_label = $page_title ?? 'ISP Management';
$uname      = htmlspecialchars($_SESSION['username'] ?? 'Admin');
$role_label = strtoupper($_SESSION['role'] ?? 'USER');
$branch_str = isSuperAdmin() ? 'All Branches' : 'Branch #' . ($_SESSION['branch_id'] ?? '?');
?>

<!-- TOPBAR -->
<div class="maintopbar" id="mainTopbar">

    <!-- Left: hamburger + the name of the page you are on -->
    <div class="maintopbar-left">
        <button type="button" id="sidebarToggle" class="icon-btn"
                aria-label="Toggle navigation" aria-expanded="true" aria-controls="sidebar1">
            <i class="fa fa-bars" aria-hidden="true"></i>
        </button>
        <!-- The page name used to live in its own 34px strip below the topbar,
             set in 11px grey. On pages with no heading of their own (the
             customer list, for one) that strip was the only thing naming the
             page. It is now part of the chrome, at a size you can read. -->
        <div class="pt-block">
            <div class="pt-title"><?= htmlspecialchars($page_label) ?></div>
        </div>
    </div>

    <!-- Center: search -->
    <div class="maintopbar-center">
        <div class="topbar-search" id="topbarSearchWrap">
            <i class="fa fa-magnifying-glass topbar-search-icon" aria-hidden="true"></i>
            <input id="topbarQ" type="search" class="topbar-search-input"
                placeholder="Search customer by name, phone, username…"
                autocomplete="off" spellcheck="false" aria-label="Search customers">
            <div class="search-results" id="searchDrop" role="listbox" aria-label="Search results"></div>
        </div>
    </div>

    <!-- Right -->
    <div class="maintopbar-right">
        <!-- Primary action. This used to be an unlabelled person-plus icon
             wedged next to the hamburger, where it read as a second menu
             button. It is now a button that says what it does. -->
        <?php if (canEdit('customers')): ?>
        <a href="/isp-system/user_add.php" class="btn btn-primary topbar-cta">
            <i class="fa fa-user-plus" aria-hidden="true"></i>
            <span class="topbar-cta-label">New customer</span>
        </a>
        <?php endif; ?>

        <!-- Quick actions (Splynx-style) -->
        <?php if (canEdit('customers')): ?>
        <a href="/isp-system/renew.php" class="btn btn-secondary topbar-cta" style="padding:6px 12px;font-size:12.5px;" title="Renew a customer">
            <i class="fa fa-bolt" aria-hidden="true"></i>
            <span class="topbar-cta-label">Renew</span>
        </a>
        <?php endif; ?>
        <?php if (canView('tickets')): ?>
        <a href="/isp-system/ticket_new.php" class="btn btn-secondary topbar-cta" style="padding:6px 12px;font-size:12.5px;" title="Open a new ticket">
            <i class="fa fa-headset" aria-hidden="true"></i>
            <span class="topbar-cta-label">New ticket</span>
        </a>
        <?php endif; ?>

        <!-- Bell -->
        <a href="/isp-system/tickets.php"
           class="ticket-bell <?= $openTickets > 0 ? 'has-ticket' : '' ?>"
           title="<?= $openTickets > 0 ? "$openTickets open tickets" : 'Tickets' ?>"
           aria-label="<?= $openTickets > 0 ? "$openTickets open tickets" : 'Tickets' ?>">
            <i class="fa fa-bell" aria-hidden="true"></i>
            <?php if ($openTickets > 0): ?>
            <span class="badge"><?= $openTickets ?></span>
            <?php endif; ?>
        </a>

        <!-- Theme toggle -->
        <button type="button" id="themeBtn" class="icon-btn" title="Toggle theme" aria-label="Toggle dark mode">
            <i class="fa fa-moon" id="themeIcon" aria-hidden="true"></i>
        </button>

        <!-- Language switcher -->
        <div class="lang-switch" style="display:inline-flex;align-items:center;gap:4px;margin-right:8px;">
            <a href="?lang=en" style="font-size:11px;font-weight:700;padding:4px 8px;border-radius:6px;text-decoration:none;color:var(--text-secondary);<?= lang_locale()==='en'?'background:var(--ds-brand-soft);color:var(--ds-brand);':'' ?>">EN</a>
            <a href="?lang=ne" style="font-size:11px;font-weight:700;padding:4px 8px;border-radius:6px;text-decoration:none;color:var(--text-secondary);<?= lang_locale()==='ne'?'background:var(--ds-brand-soft);color:var(--ds-brand);':'' ?>">NE</a>
        </div>

        <!-- Profile. No aria-label: the visible user name is the accessible
             name, which is what a screen reader should announce. aria-haspopup
             and aria-expanded already say that it opens a menu. An
             aria-label that did not lead with the visible text ("Account
             menu" against "admin") was flagged as a mismatch. -->
        <div class="profile-container" id="profileBtn" role="button" tabindex="0"
             aria-haspopup="menu" aria-expanded="false">
            <div class="profile-avatar"><?= strtoupper(substr($_SESSION['username'] ?? 'A', 0, 1)) ?></div>
            <span class="profile-name"><?= $uname ?></span>
            <i class="fa fa-chevron-down profile-chevron" aria-hidden="true"></i>
            <div class="profile-dropdown" id="profileMenu" role="menu">
                <div class="pd-header">
                    <div class="pd-name"><?= $uname ?></div>
                    <div class="pd-role"><?= $role_label ?> · <?= $branch_str ?></div>
                </div>
                <a href="/isp-system/change_password.php" role="menuitem">
                    <i class="fa fa-key" style="color:var(--ds-violet);width:15px;" aria-hidden="true"></i> Change password
                </a>
                <?php if (isSuperAdmin()): ?>
                <a href="/isp-system/system_config.php" role="menuitem">
                    <i class="fa fa-sliders" style="color:var(--ds-brand);width:15px;" aria-hidden="true"></i> Settings
                </a>
                <a href="/isp-system/backup_restore.php" role="menuitem">
                    <i class="fa fa-database" style="color:var(--ds-success);width:15px;" aria-hidden="true"></i> Backup &amp; restore
                </a>
                <?php endif; ?>
                <div class="pd-divider"></div>
                <a href="/isp-system/logout.php" class="pd-danger" role="menuitem">
                    <i class="fa fa-right-from-bracket" style="width:15px;" aria-hidden="true"></i> Sign out
                </a>
            </div>
        </div>
    </div>
</div>

<script>
/* ── Theme toggle ──
   Default is light (no class). body.dark = dark.
   The icon shows the mode you will switch *to*, which is the convention users
   expect: a moon while light, a sun while dark. */
(function () {
    var btn  = document.getElementById('themeBtn');
    var icon = document.getElementById('themeIcon');
    if (!btn || !icon) return;

    function applyTheme(isDark) {
        document.body.classList.toggle('dark', isDark);
        icon.className = isDark ? 'fa fa-sun' : 'fa fa-moon';
        btn.title      = isDark ? 'Switch to light mode' : 'Switch to dark mode';
        btn.setAttribute('aria-label', btn.title);
        btn.setAttribute('aria-pressed', isDark ? 'true' : 'false');
    }

    try { applyTheme(localStorage.getItem('theme') === 'dark'); } catch (e) {}

    btn.addEventListener('click', function () {
        var isDark = !document.body.classList.contains('dark');
        applyTheme(isDark);
        try { localStorage.setItem('theme', isDark ? 'dark' : 'light'); } catch (e) {}
    });
})();

/* ── Profile dropdown ── */
(function () {
    var p = document.getElementById('profileBtn');
    if (!p) return;

    function setOpen(open) {
        p.classList.toggle('open', open);
        p.setAttribute('aria-expanded', open ? 'true' : 'false');
    }

    p.addEventListener('click', function (e) {
        e.stopPropagation();
        setOpen(!p.classList.contains('open'));
    });
    document.addEventListener('click', function () { setOpen(false); });
    p.addEventListener('keydown', function (e) {
        if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); p.click(); }
    });
})();

/* ── Customer search ── */
(function () {
    var input = document.getElementById('topbarQ');
    var drop  = document.getElementById('searchDrop');
    var wrap  = document.getElementById('topbarSearchWrap');
    if (!input || !drop) return;

    var timer = null, lastQ = '';

    function esc(s) {
        return String(s||'').replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;');
    }
    function show() { drop.classList.add('show'); }
    function hide() { drop.classList.remove('show'); drop.innerHTML = ''; }

    input.addEventListener('input', function () {
        var q = this.value.trim();
        if (q === lastQ) return;
        lastQ = q;
        clearTimeout(timer);
        if (q.length < 2) { hide(); return; }
        drop.innerHTML = '<div class="search-loading"><i class="fa fa-spinner fa-spin"></i> Searching…</div>';
        show();
        timer = setTimeout(function () {
            fetch('/isp-system/search_customers.php?q=' + encodeURIComponent(q))
                .then(function(r) { return r.json(); })
                .then(function(data) { render(data, q); })
                .catch(function() { drop.innerHTML = '<div class="search-empty"><i class="fa fa-circle-exclamation"></i> Search unavailable</div>'; });
        }, 260);
    });

    function render(rows, q) {
        if (!rows || !rows.length) {
            drop.innerHTML = '<div class="search-empty"><i class="fa fa-user-slash"></i> No customers found for <strong>' + esc(q) + '</strong></div>';
            return;
        }
        var html = '<div class="search-result-header"><i class="fa fa-users"></i> ' + rows.length + ' result' + (rows.length!==1?'s':'') + '</div>';        rows.forEach(function(u) {
            var init    = (u.full_name||u.username||'?').charAt(0).toUpperCase();
            var online  = u.is_online == 1;
            var expired = u.status === 'expired';
            var sBadge  = online
                ? '<span class="sri-badge srb-online"><i class="fa fa-circle" style="font-size:6px;"></i> Online</span>'
                : '<span class="sri-badge srb-offline">Offline</span>';
            var aBadge  = expired
                ? '<span class="sri-badge srb-expired">Expired</span>'
                : '<span class="sri-badge srb-active">Active</span>';
            html += '<a class="search-result-item" href="/isp-system/user_view.php?user=' + encodeURIComponent(u.username) + '" tabindex="0" role="option">'
                + '<div class="sri-avatar' + (online?'':' offline') + '">' + init + '</div>'
                + '<div class="sri-info">'
                + '<div class="sri-name">' + esc(u.full_name||u.username) + '</div>'
                + '<div class="sri-meta">'
                + '<span><i class="fa fa-at" style="font-size:9px;"></i> ' + esc(u.username) + '</span>'
                + (u.phone ? '<span><i class="fa fa-phone" style="font-size:9px;"></i> ' + esc(u.phone) + '</span>' : '')
                + (u.branch_name ? '<span><i class="fa fa-sitemap" style="font-size:9px;"></i> ' + esc(u.branch_name) + '</span>' : '')
                + (u.plan_name   ? '<span style="color:var(--ds-violet);"><i class="fa fa-wifi" style="font-size:9px;"></i> ' + esc(u.plan_name) + '</span>' : '')
                + '</div></div>'
                + '<div class="sri-badges">' + sBadge + aBadge + '</div></a>';
        });
        html += '<a class="search-result-footer" href="/isp-system/users.php?q=' + encodeURIComponent(q) + '">'
            + '<span><i class="fa fa-list-ul" style="margin-right:6px;"></i>View all matches for &ldquo;' + esc(q) + '&rdquo;</span>'
            + '<span class="srf-count">Enter &crarr;</span></a>';
        drop.innerHTML = html;
        show();
    }

    document.addEventListener('click', function(e) {
        if (wrap && !wrap.contains(e.target)) hide();
    });

    input.addEventListener('keydown', function(e) {
        var items   = drop.querySelectorAll('.search-result-item');
        var focused = drop.querySelector('.search-result-item:focus');

        if (e.key === 'Escape') { hide(); this.blur(); return; }

        /* Enter → open the highlighted result, or fall through to the full
           Customers list filtered by whatever is typed. Without this the
           search box was a dead end: it previewed matches but there was no
           way to reach the filtered list. */
        if (e.key === 'Enter') {
            e.preventDefault();
            if (focused && focused.href) { window.location.href = focused.href; return; }
            var qEnter = this.value.trim();
            if (!qEnter) return;
            hide();
            window.location.href = '/isp-system/users.php?q=' + encodeURIComponent(qEnter);
            return;
        }

        var idx = Array.from(items).indexOf(focused);
        if (!items.length) return;
        if (e.key === 'ArrowDown') { e.preventDefault(); (idx < 0 || idx >= items.length-1) ? items[0].focus() : items[idx+1].focus(); }
        if (e.key === 'ArrowUp')   { e.preventDefault(); idx > 0 ? items[idx-1].focus() : this.focus(); }
    });

    drop.addEventListener('click', function() { setTimeout(hide, 100); });
})();
</script>
