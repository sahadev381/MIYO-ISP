<?php
$company  = getCompany($conn);
$adm_bal  = (float)($conn->query("SELECT balance FROM admins WHERE username='"
    .$conn->real_escape_string($_SESSION['admin'])."' LIMIT 1")->fetch_assoc()['balance'] ?? 0);
$cur_page = basename($_SERVER['PHP_SELF']);
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>CashDesk — <?= htmlspecialchars($company) ?></title>
<link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css">
<script>
/* Apply the saved theme before the first paint — a cashier at a counter in
   a bright room should not get a white flash before the dark theme lands.
   The cashdesk's own tokens all resolve from --ds-*, so setting this one
   attribute on <html> re-themes the whole screen. */
(function () {
    try {
        if (localStorage.getItem('theme') === 'dark')
            document.documentElement.setAttribute('data-ds-theme', 'dark');
    } catch (e) {}
})();
</script>
<!-- The design system. The cashdesk keeps its own layout and density, but its
     colours come from the same tokens as the admin shell and the customer
     portal, so the product has one brand and the Design-System editor
     reaches this screen too. -->
<link rel="stylesheet" href="../assets/css/ds/tokens.css">
<link rel="stylesheet" href="../assets/css/ds/base.css">
<link rel="stylesheet" href="../assets/css/ds/classic.css?v=2">
<?php
require_once __DIR__ . '/../includes/design_system.php';
if (function_exists('ds_render_custom_css')) {
    echo '<style id="ds-custom">' . ds_render_custom_css() . '</style>';
}
require_once __DIR__ . '/../includes/design_extra.php';
if (function_exists('dsx_render_css')) {
    echo '<style id="dsx-custom">' . dsx_render_css() . '</style>';
}
?>
<style>
*{box-sizing:border-box;margin:0;padding:0}

/* The cashdesk keeps its own token names — a counter screen has its own
   density — but every value now comes from the design system, so the
   product has one brand and the Design-System editor reaches this screen
   too. */
:root{--bg:var(--ds-canvas);--card:var(--ds-surface);--border:var(--ds-line);
      --text:var(--ds-ink);--muted:var(--ds-ink-3);
      --blue:var(--ds-brand);--green:var(--ds-success);--red:var(--ds-danger);
      --amber:var(--ds-warning);
      /* The top bar is always dark, so its own text colours cannot come
         from --ds-ink: that flips with the theme and would vanish. */
      --on-dark:#ffffff;--on-dark-muted:#94a3b8;
      --on-dark-danger:color-mix(in srgb, var(--ds-danger) 45%, #ffffff);}

body{font-family:'Inter',sans-serif;background:var(--bg);color:var(--text);min-height:100vh;}

/* Topbar */
.cd-top{background:linear-gradient(135deg,#0f172a,color-mix(in srgb, var(--ds-brand) 55%, #0f172a));
        height:56px;padding:0 20px;
        display:flex;align-items:center;justify-content:space-between;position:sticky;top:0;z-index:100;
        box-shadow:0 2px 8px rgba(0,0,0,.25);border-bottom:1px solid rgba(255,255,255,.08);}
.cd-brand{color:var(--on-dark);font-size:16px;font-weight:700;text-decoration:none;display:flex;align-items:center;gap:8px;}
.cd-nav{display:flex;gap:3px;}
.cd-nav a{display:inline-flex;align-items:center;gap:6px;padding:7px 13px;border-radius:8px;
          color:var(--on-dark-muted);font-size:12.5px;font-weight:600;text-decoration:none;transition:all .15s;}
.cd-nav a:hover,.cd-nav a.on{background:rgba(255,255,255,.1);color:var(--on-dark);}
.cd-right{display:flex;align-items:center;gap:10px;}
/* Theme toggle — same convention as the admin shell: localStorage['theme'],
   and the icon shows the mode you will switch *to*. */
.cd-icon-btn{width:32px;height:32px;display:inline-flex;align-items:center;justify-content:center;
             border:none;border-radius:8px;background:transparent;color:var(--on-dark-muted);
             font-size:14px;cursor:pointer;transition:all .15s;}
.cd-icon-btn:hover{background:rgba(255,255,255,.1);color:var(--on-dark);}
.cd-bal{display:flex;align-items:center;gap:6px;padding:6px 13px;border-radius:20px;
        background:rgba(255,255,255,.1);color:var(--on-dark);font-size:13px;font-weight:700;}
.cd-bal.low{background:rgba(239,68,68,.2);color:var(--on-dark-danger);}
.cd-out{display:inline-flex;align-items:center;gap:5px;padding:6px 12px;border-radius:8px;
        background:rgba(239,68,68,.15);color:var(--on-dark-danger);font-size:12px;font-weight:600;text-decoration:none;}
.cd-out:hover{background:rgba(239,68,68,.3);color:var(--on-dark);}

/* Wrap */
.cd-wrap{max-width:1100px;margin:0 auto;padding:20px 16px;}

/* Cards */
.cd-card{background:var(--card);border:1px solid var(--border);border-radius:13px;
         overflow:hidden;box-shadow:var(--ds-shadow-sm);margin-bottom:16px;}
.cd-head{padding:12px 18px;border-bottom:1px solid var(--border);font-size:14px;font-weight:700;
         display:flex;align-items:center;gap:8px;
         background:linear-gradient(90deg,color-mix(in srgb, var(--ds-brand) 5%, transparent),transparent);}
.cd-body{padding:16px 18px;}

/* Form */
.cd-inp{width:100%;padding:9px 12px;border-radius:var(--ds-radius-sm);border:1px solid var(--border);
        background:var(--ds-surface-2);color:var(--text);font-size:13px;font-family:inherit;outline:none;
        transition:border-color .15s;box-sizing:border-box;}
.cd-inp:focus{border-color:var(--ds-brand);box-shadow:0 0 0 3px color-mix(in srgb, var(--ds-brand) 10%, transparent);background:var(--ds-surface);}
.cd-lbl{display:block;font-size:10.5px;font-weight:700;text-transform:uppercase;
        letter-spacing:.4px;color:var(--muted);margin-bottom:5px;}
.cd-field{margin-bottom:13px;}

/* Search */
.cd-results{border:1px solid var(--border);border-radius:8px;margin-top:4px;overflow:hidden;max-height:260px;overflow-y:auto;}
.cd-result{padding:10px 13px;cursor:pointer;border-bottom:1px solid var(--border);transition:background .12s;}
.cd-result:last-child{border-bottom:none;}
.cd-result:hover{background:color-mix(in srgb, var(--ds-brand) 5%, transparent);}
.cd-rn{font-size:13px;font-weight:600;color:var(--text);}
.cd-rm{font-size:11.5px;color:var(--muted);margin-top:2px;}
.s-active{color:var(--ds-success);font-weight:700;}
.s-blocked,.s-expired{color:var(--ds-danger);font-weight:700;}

/* Customer info */
.cd-cust{background:color-mix(in srgb, var(--ds-brand) 4%, transparent);
         border:1px solid color-mix(in srgb, var(--ds-brand) 15%, transparent);
         border-radius:10px;padding:13px;margin-top:10px;}
.cd-crow{display:flex;justify-content:space-between;font-size:12.5px;padding:3px 0;}
.cd-crow span:first-child{color:var(--muted);}
.cd-crow span:last-child{font-weight:600;}

/* Periods */
.cd-periods{display:grid;grid-template-columns:repeat(5,1fr);gap:5px;}
.cd-per{padding:8px 4px;border-radius:8px;border:1px solid var(--border);background:var(--ds-surface-2);
        color:var(--muted);font-size:11.5px;font-weight:600;cursor:pointer;font-family:inherit;
        transition:all .15s;text-align:center;}
.cd-per:hover{border-color:var(--ds-brand);color:var(--ds-brand);}
.cd-per.on{background:var(--ds-brand);color:var(--ds-brand-ink);border-color:var(--ds-brand);}

/* Amount */
.cd-amtbox{background:color-mix(in srgb, var(--ds-success) 6%, transparent);
           border:1px solid color-mix(in srgb, var(--ds-success) 20%, transparent);
           border-radius:10px;padding:13px 16px;text-align:center;margin-bottom:12px;}

/* Methods / Status */
.cd-methods,.cd-statuses{display:flex;gap:6px;flex-wrap:wrap;}
.cd-m,.cd-s{padding:7px 12px;border-radius:8px;border:1px solid var(--border);background:var(--ds-surface-2);
            color:var(--muted);font-size:12px;font-weight:600;cursor:pointer;font-family:inherit;transition:all .15s;}
.cd-m:hover,.cd-s:hover{border-color:var(--ds-brand);color:var(--ds-brand);}
.cd-m.on,.cd-s.on{background:var(--ds-brand);color:var(--ds-brand-ink);border-color:var(--ds-brand);}
.cd-statuses .cd-s{flex:1;text-align:center;}

/* Warn */
.cd-warn{display:flex;align-items:center;gap:8px;padding:10px 13px;
         background:color-mix(in srgb, var(--ds-danger) 8%, transparent);
         border:1px solid color-mix(in srgb, var(--ds-danger) 20%, transparent);
         border-radius:8px;font-size:12.5px;color:var(--ds-danger);margin-bottom:10px;}

/* Renew btn */
.cd-btn{width:100%;padding:13px;border:none;border-radius:10px;
        background:var(--ds-success);color:var(--ds-ink-inverse);font-size:15px;font-weight:700;
        cursor:pointer;font-family:inherit;display:flex;align-items:center;justify-content:center;gap:8px;transition:all .15s;}
.cd-btn:disabled{opacity:.45;cursor:not-allowed;}
.cd-btn:not(:disabled):hover{filter:brightness(.92);}

/* Table */
.cd-t{width:100%;border-collapse:collapse;font-size:12.5px;}
.cd-t th{padding:9px 14px;background:var(--ds-table-head-bg);color:var(--ds-table-head-ink);text-align:left;
         font-size:12px;font-weight:700;text-transform:uppercase;letter-spacing:.04em;white-space:nowrap;}
.cd-t td{padding:9px 14px;border-bottom:1px solid var(--border);vertical-align:middle;}
.cd-t tr:last-child td{border-bottom:none;}
.cd-t tbody tr:hover td{background:var(--ds-table-hover);}
.cd-badge{display:inline-flex;align-items:center;gap:3px;padding:2px 9px;border-radius:20px;font-size:10.5px;font-weight:700;}
.cdb-b{background:var(--ds-brand-soft);color:var(--ds-brand-active);}
.cdb-g{background:var(--ds-success-soft);color:var(--ds-success);}
.cdb-gr{background:var(--ds-surface-3);color:var(--ds-ink-2);border:1px solid var(--border);}

</style>
</head>
<body>
<nav class="cd-top">
  <a href="index.php" class="cd-brand"><i class="fa fa-cash-register"></i> CashDesk</a>
  <div class="cd-nav">
    <a href="index.php"  class="<?= $cur_page==='index.php'  ?'on':'' ?>"><i class="fa fa-money-bill-transfer"></i> Renew</a>
    <a href="report.php" class="<?= $cur_page==='report.php' ?'on':'' ?>"><i class="fa fa-chart-line"></i> Report</a>
    <?php if (isSuperAdmin()): ?>
    <a href="balance.php" class="<?= $cur_page==='balance.php' ?'on':'' ?>"><i class="fa fa-wallet"></i> Balances</a>
    <?php endif; ?>
  </div>
  <div class="cd-right">
    <button type="button" id="cdThemeBtn" class="cd-icon-btn" title="Toggle theme" aria-label="Toggle dark mode">
      <i class="fa fa-moon" id="cdThemeIcon" aria-hidden="true"></i>
    </button>
    <div class="cd-bal <?= $adm_bal<2000?'low':'' ?>"><i class="fa fa-wallet"></i> Rs <?= number_format($adm_bal) ?></div>
    <a href="logout.php" class="cd-out"><i class="fa fa-right-from-bracket"></i> Logout</a>
  </div>
</nav>

<script>
/* Theme toggle. The admin shell keeps this preference in localStorage under
   the same key, so a cashier who works both screens does not get two
   different themes. */
(function () {
    var btn  = document.getElementById('cdThemeBtn');
    var icon = document.getElementById('cdThemeIcon');
    if (!btn || !icon) return;

    function isDark() { return document.documentElement.getAttribute('data-ds-theme') === 'dark'; }

    function apply(dark) {
        if (dark) document.documentElement.setAttribute('data-ds-theme', 'dark');
        else      document.documentElement.removeAttribute('data-ds-theme');
        icon.className = dark ? 'fa fa-sun' : 'fa fa-moon';
        btn.title = dark ? 'Switch to light mode' : 'Switch to dark mode';
        btn.setAttribute('aria-label', btn.title);
        btn.setAttribute('aria-pressed', dark ? 'true' : 'false');
    }

    try { apply(localStorage.getItem('theme') === 'dark'); } catch (e) {}

    btn.addEventListener('click', function () {
        var dark = !isDark();
        apply(dark);
        try { localStorage.setItem('theme', dark ? 'dark' : 'light'); } catch (e) {}
    });
})();
</script>
