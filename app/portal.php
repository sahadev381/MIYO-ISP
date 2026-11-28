<?php
/**
 * portal.php — Settings → Portal & Domains (superadmin only)
 *
 * Configure a domain per portal (Admin / CashDesk / Customer), choose how the
 * software may be reached for each (IP, domain, or both), toggle Force HTTPS,
 * and generate + install a self-signed SSL certificate. All of it is stored as
 * one JSON blob in system_config and enforced by includes/portal.php on every
 * request. Reset restores the permissive defaults.
 */

include 'config.php';
include 'includes/auth.php';
require_once __DIR__ . '/includes/csrf.php';
csrf_verify();

if (!isSuperAdmin()) {
    http_response_code(403);
    die('<!DOCTYPE html><html><head><title>Access denied</title></head>
         <body style="font-family:sans-serif;display:flex;align-items:center;justify-content:center;height:100vh;margin:0;background:var(--ds-surface-2);">
         <div style="text-align:center;background:var(--ds-ink-inverse);padding:40px;border-radius:12px;box-shadow:0 2px 10px rgba(0,0,0,0.1);">
         <h2 style="color:var(--ds-danger);">Access denied</h2>
         <p style="color:var(--ds-ink-3);">Portal &amp; Domains is available to super administrators only.</p>
         <a href="dashboard.php" style="color:var(--ds-brand);text-decoration:none;">Back to dashboard</a>
         </div></body></html>');
}

require_once __DIR__ . '/includes/portal.php';

$msg = '';
$msg_type = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (isset($_POST['reset'])) {
        $r = portal_reset();
    } elseif (isset($_POST['generate_ssl'])) {
        $r = portal_install_letsencrypt();
    } else {
        $r = portal_save($_POST);
    }
    $msg = $r['msg'] ?? 'Done.';
    $msg_type = ($r['ok'] ?? false) ? 'success' : 'error';
}

$cfg = portal_get();

$active = 'settings';
$page_title = 'Portal & Domains';

$serverIp = portal_server_ip();
$curHost  = portal_current_host();
$isHttps  = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off');

$portals = [
    'admin'    => ['label' => 'Admin Portal',    'icon' => 'fa-user-shield',  'desc' => 'The main ISP admin console (this panel).'],
    'cashdesk' => ['label' => 'CashDesk Portal', 'icon' => 'fa-cash-register', 'desc' => 'Walk-in payments & renewals.'],
    'customer' => ['label' => 'Customer Portal', 'icon' => 'fa-users',         'desc' => 'Subscriber self-service login.'],
    'acs'      => ['label' => 'ACS Portal',      'icon' => 'fa-server',         'desc' => 'Auto-Configuration / device provisioning portal.'],
];
$modeOpts = [
    'both'   => 'IP & Domain (both)',
    'ip'     => 'IP address only',
    'domain' => 'Domain only',
];

include 'includes/header.php';
include 'includes/sidebar.php';
include 'includes/topbar.php';
?>
<style>
.pt-wrap { margin:0 auto; }
.pt-head { margin-bottom:18px; }
.pt-head h2 { margin:0; font-size:19px; color:var(--ds-ink); display:flex; align-items:center; gap:10px; }
.pt-head p { margin:5px 0 0; font-size:12.5px; color:var(--ds-ink-3); }

.pt-info { display:flex; flex-wrap:wrap; gap:10px; margin-bottom:18px; }
.pt-info .chip { background:var(--ds-surface); border:1px solid var(--ds-line); border-radius:10px; padding:9px 13px; font-size:12px; color:var(--ds-ink-2); }
.pt-info .chip b { color:var(--ds-ink); font-weight:700; }
.pt-info .chip .ok { color:var(--ds-success); } .pt-info .chip .bad { color:var(--ds-danger); }

.pt-cards { display:grid; grid-template-columns:repeat(3, 1fr); gap:16px; }
@media (max-width: 880px) { .pt-cards { grid-template-columns:1fr; } }
.pt-card { background:var(--ds-surface); border:1px solid var(--ds-line); border-radius:14px; padding:16px 18px; box-shadow:var(--ds-shadow-sm); }
.pt-card-h { font-size:14px; font-weight:700; color:var(--ds-ink); margin-bottom:4px; display:flex; align-items:center; gap:8px; }
.pt-card-h i { color:var(--ds-brand, var(--ds-brand)); }
.pt-card small { display:block; color:var(--ds-ink-3); font-size:11px; margin-bottom:12px; }
.pt-field { display:flex; flex-direction:column; gap:5px; margin-bottom:12px; }
.pt-field label { font-size:11.5px; font-weight:600; color:var(--ds-ink-2); }
.pt-field input, .pt-field select { padding:9px 10px; border-radius:9px; border:1.5px solid var(--ds-line-strong); background:var(--ds-surface-2); color:var(--ds-ink); font-size:13px; outline:none; box-sizing:border-box; width:100%; font-family:inherit; }

.pt-sec { background:var(--ds-surface); border:1px solid var(--ds-line); border-radius:14px; padding:18px; box-shadow:var(--ds-shadow-sm); margin-top:18px; }
.pt-sec-h { font-size:14px; font-weight:700; color:var(--ds-ink); margin:0 0 4px; display:flex; align-items:center; gap:8px; }
.pt-sec-h i { color:var(--ds-brand, var(--ds-brand)); }
.pt-sec small { color:var(--ds-ink-3); font-size:11.5px; }

.pt-toggle { display:flex; align-items:center; gap:12px; margin-top:14px; padding:12px 14px; background:var(--ds-surface-2); border:1px solid var(--ds-line); border-radius:10px; }
.pt-toggle .sw { position:relative; width:44px; height:24px; flex:0 0 auto; }
.pt-toggle .sw input { opacity:0; width:0; height:0; }
.pt-toggle .sw span { position:absolute; inset:0; background:var(--ds-line-strong); border-radius:999px; transition:.2s; cursor:pointer; }
.pt-toggle .sw span::before { content:""; position:absolute; height:18px; width:18px; left:3px; top:3px; background:var(--ds-surface); border-radius:50%; transition:.2s; }
.pt-toggle .sw input:checked + span { background:var(--ds-brand, var(--ds-brand)); }
.pt-toggle .sw input:checked + span::before { transform:translateX(20px); }
.pt-toggle .lbl { font-size:13px; color:var(--ds-ink); font-weight:600; }

.pt-ssl-state { margin-top:12px; font-size:12.5px; }
.pt-ssl-state table { width:100%; border-collapse:collapse; }
.pt-ssl-state td { padding:6px 8px; border-bottom:1px solid var(--ds-line); vertical-align:top; }
.pt-ssl-state td:first-child { color:var(--ds-ink-3); width:140px; font-weight:600; }
.pt-ssl-state code { background:var(--ds-surface-2); padding:1px 6px; border-radius:5px; font-size:11.5px; word-break:break-all; }

.pt-actions { display:flex; gap:10px; align-items:center; margin:18px 0; flex-wrap:wrap; }
.pt-btn { display:inline-flex; align-items:center; gap:7px; padding:10px 20px; border-radius:9px; border:none; font-size:13px; font-weight:700; cursor:pointer; font-family:inherit; }
.pt-btn-primary { background:var(--ds-brand, var(--ds-brand)); color:var(--ds-ink-inverse); }
.pt-btn-ghost { background:transparent; color:var(--ds-ink-2); border:1.5px solid var(--ds-line); }
.pt-btn-ssl { background:var(--ds-success); color:var(--ds-ink-inverse); }
</style>

<div class="main" role="main">
<div class="pt-wrap">

  <div class="pt-head">
    <h2><i class="fa fa-earth-asia" style="color:var(--ds-brand,var(--ds-brand));"></i> Portal &amp; Domains</h2>
    <p>Point each portal at its own domain, decide whether the software is reached by IP, domain, or both, and enable HTTPS with one click. Changes apply immediately and globally. <em>Reset</em> restores the permissive defaults (reachable by both, no HTTPS redirect).</p>
  </div>

  <div class="pt-info">
    <div class="chip">Server IP: <b><?= htmlspecialchars($serverIp) ?></b></div>
    <div class="chip">Current host: <b><?= htmlspecialchars($curHost) ?></b></div>
    <div class="chip">Connection: <b class="<?= $isHttps ? 'ok' : 'bad' ?>"><?= $isHttps ? 'HTTPS' : 'HTTP' ?></b></div>
  </div>

  <?php if ($msg): ?>
  <div style="padding:11px 16px;border-radius:10px;margin-bottom:16px;display:flex;align-items:center;gap:10px;font-size:13px;
       background:<?= $msg_type === 'success' ? 'color-mix(in srgb, var(--ds-success) 10%, transparent)' : 'color-mix(in srgb, var(--ds-danger) 10%, transparent)' ?>;
       border:1px solid <?= $msg_type === 'success' ? 'color-mix(in srgb, var(--ds-success) 25%, transparent)' : 'color-mix(in srgb, var(--ds-danger) 25%, transparent)' ?>;
       color:<?= $msg_type === 'success' ? 'var(--ds-success)' : 'var(--ds-danger)' ?>;">
    <i class="fa fa-<?= $msg_type === 'success' ? 'check-circle' : 'circle-exclamation' ?>"></i>
    <?= htmlspecialchars($msg) ?>
  </div>
  <?php endif; ?>

  <form method="post" id="ptForm">
    <div class="pt-cards">
      <?php foreach ($portals as $key => $p): ?>
      <div class="pt-card">
        <div class="pt-card-h"><i class="fa <?= $p['icon'] ?>"></i> <?= htmlspecialchars($p['label']) ?></div>
        <small><?= htmlspecialchars($p['desc']) ?></small>
        <div class="pt-field">
          <label>Domain</label>
          <input type="text" name="<?= $key ?>[domain]" value="<?= htmlspecialchars($cfg[$key]['domain']) ?>"
                 placeholder="e.g. <?= $key ?>.yourisp.com" autocomplete="off" spellcheck="false">
        </div>
        <div class="pt-field">
          <label>Accessible via</label>
          <select name="<?= $key ?>[mode]">
            <?php foreach ($modeOpts as $mv => $ml): ?>
              <option value="<?= $mv ?>"<?= ($cfg[$key]['mode'] === $mv) ? ' selected' : '' ?>><?= htmlspecialchars($ml) ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="pt-field">
          <label>Access location (docroot)</label>
          <input type="text" name="<?= $key ?>[location]" value="<?= htmlspecialchars($cfg[$key]['location'] ?? '') ?>"
                 placeholder="/var/www/html/isp-system/<?= $key ?>" autocomplete="off" spellcheck="false">
        </div>
      </div>
      <?php endforeach; ?>
    </div>

    <div class="pt-sec">
      <div class="pt-sec-h"><i class="fa fa-lock"></i> HTTPS &amp; Let's Encrypt SSL</div>
      <small>Force every request to HTTPS (only effective once a certificate is installed), then install a free, trusted Let's Encrypt certificate covering every configured domain that resolves to this server.</small>
      <small style="display:block;margin-top:6px;color:var(--ds-ink-3);">The ACME challenge is served from the web-server root (<code>/var/www/html</code>); each portal's <em>Access location</em> above records where that portal's files live on disk.</small>

      <div class="pt-toggle">
        <label class="sw">
          <input type="checkbox" name="force_https" value="1"<?= !empty($cfg['force_https']) ? ' checked' : '' ?>>
          <span></span>
        </label>
        <span class="lbl">Force HTTPS (redirect HTTP → HTTPS)</span>
      </div>

      <div class="pt-ssl-state">
        <table>
          <tr><td>Status</td><td>
            <?php if (!empty($cfg['ssl']['installed'])): ?>
              <span style="color:var(--ds-success);font-weight:700;">Installed &amp; active</span>
            <?php elseif (!empty($cfg['ssl']['cn'])): ?>
              <span style="color:var(--ds-warning);font-weight:700;">Certificate generated — not yet applied</span>
            <?php else: ?>
              <span style="color:var(--ds-ink-3);">No certificate yet</span>
            <?php endif; ?>
          </td></tr>
          <?php if (!empty($cfg['ssl']['cn'])): ?>
          <tr><td>Common name</td><td><code><?= htmlspecialchars($cfg['ssl']['cn']) ?></code></td></tr>
          <tr><td>Subject Alt Names</td><td><code><?= htmlspecialchars($cfg['ssl']['san']) ?></code></td></tr>
          <tr><td>Issued</td><td><?= htmlspecialchars($cfg['ssl']['issued']) ?></td></tr>
          <tr><td>Expires</td><td><?= htmlspecialchars($cfg['ssl']['expires']) ?></td></tr>
          <tr><td>Certificate</td><td><code><?= htmlspecialchars($cfg['ssl']['cert']) ?></code></td></tr>
          <?php endif; ?>
        </table>
      </div>
    </div>

    <div class="pt-actions">
      <button type="submit" name="save" class="pt-btn pt-btn-primary"><i class="fa fa-floppy-disk"></i> Save changes</button>
      <button type="submit" name="generate_ssl" class="pt-btn pt-btn-ssl" onclick="return confirm('Install a Let\'s Encrypt SSL certificate for every configured domain that resolves to this server?');">
        <i class="fa fa-shield-halved"></i> Install Let's Encrypt SSL
      </button>
      <button type="submit" name="reset" class="pt-btn pt-btn-ghost" onclick="return confirm('Reset all portal & domain settings to defaults?');">
        <i class="fa fa-rotate-left"></i> Reset
      </button>
    </div>

    <?= csrf_field() ?>
  </form>

</div>
</div>

<?php include 'includes/footer.php'; ?>
