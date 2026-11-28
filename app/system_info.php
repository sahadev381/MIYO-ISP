<?php

require_once 'license/license.php';
require_once 'config.php';               // runs check_license() — the gate
require_once 'includes/auth.php';
require_once __DIR__ . '/includes/csrf.php';
csrf_verify();
requireView('system_info');
$page_title = "System Info";

/* config.php's gate deliberately lets this page render even when the license
   is expired or unreadable, so an administrator can reactivate from the UI.
   Never assume a decoded license array is available. */
$license     = get_license_data();
$has_license = is_array($license);
$key_file    = __DIR__ . '/license/license.key';

/** Build a notice using the app's real design-system alert component. */
function si_notice($kind, $title, $text) {
    $icons = [
        'success' => 'fa-circle-check',
        'danger'  => 'fa-circle-exclamation',
        'warning' => 'fa-triangle-exclamation',
        'info'    => 'fa-circle-info',
    ];
    $icon = $icons[$kind] ?? 'fa-circle-info';
    return '<div class="ds-alert ds-alert--' . $kind . '" role="status" style="margin-bottom:var(--ds-space-4)">'
         . '<i class="fa ' . $icon . ' ds-alert__icon"></i>'
         . '<div class="ds-alert__body">'
         . '<div class="ds-alert__title">' . htmlspecialchars($title) . '</div>'
         . htmlspecialchars($text)
         . '</div></div>';
}

$message         = '';    /* page-level notices (ISP profile save) */
$license_message = '';    /* notices shown INSIDE the license popup */
$license_open    = false; /* reopen the popup after an activation POST */

/* =====================================================================
   1) ACTIVATE / RENEW LICENSE KEY
   Allowed by check_license() even in expired read-only mode. The pasted key
   is validated with the same decoder the gate uses, written with LOCK_EX,
   re-read, and rolled back if anything does not match. Nothing can brick the
   install: on any failure the previous key is restored.
   ===================================================================== */
if (isset($_POST['activate_license'])) {
    /* The form lives in a popup, so reopen it for every result. Otherwise the
       success / error notice would be rendered inside a hidden dialog. */
    $license_open = true;
    $raw = trim($_POST['license_key'] ?? '');

    if ($raw === '') {
        $license_message = si_notice('danger', 'No key provided',
            'Paste the full license key issued by your vendor into the field below, then choose Activate License.');
    } else {
        $candidate   = decode_license_key($raw, false);
        $cand_expire = is_array($candidate) ? strtotime($candidate['expire'] ?? '') : false;

        if (!$candidate || !$cand_expire) {
            $license_message = si_notice('danger', 'Invalid license key',
                'This key could not be verified for this installation. Check that you copied the entire key and that it was issued for this server.');
        } else {
            $backup  = file_exists($key_file) ? file_get_contents($key_file) : null;
            $written = @file_put_contents($key_file, $raw . "\n", LOCK_EX);
            $verify  = get_license_data();

            if ($written === false || !$verify || ($verify['expire'] ?? null) !== ($candidate['expire'] ?? null)) {
                if ($backup !== null) {
                    @file_put_contents($key_file, $backup, LOCK_EX);
                } else {
                    @unlink($key_file);
                }
                $license_message = si_notice('danger', 'Activation failed',
                    'The key could not be written to the license store. Nothing was changed. Check that license/license.key is writable by the web server.');
            } else {
                $license     = $verify;
                $has_license = true;
                if (time() > $cand_expire) {
                    $license_message = si_notice('warning', 'Key installed, but it is expired',
                        'The key was accepted, but its expiry date (' . $candidate['expire'] . ') is in the past. Ask your vendor for a current key.');
                } else {
                    $license_message = si_notice('success', 'License activated',
                        'The new key is active and valid until ' . $candidate['expire'] . '. Full access has been restored.');
                }
            }
        }
    }
}

/* =====================================================================
   2) UPDATE SYSTEM INFO
   Persists into the encrypted license store (license.key). The previous
   build wrote license.json, which get_license_data() never reads, so edits
   were silently lost. Verify-and-rollback guards against a bad re-encrypt.
   ===================================================================== */
if (isset($_POST['save_system_info']) && $has_license) {

    $isp_name  = trim($_POST['isp_name']  ?? '');
    $domain    = trim($_POST['domain']    ?? '');
    $address   = trim($_POST['address']   ?? '');
    $server_ip = trim($_POST['server_ip'] ?? '');
    $mail_id   = trim($_POST['mail_id']   ?? '');

    $mail_ok = ($mail_id === '') || filter_var($mail_id, FILTER_VALIDATE_EMAIL);

    if ($isp_name === '' || $domain === '') {
        $message = si_notice('danger', 'Missing required fields', 'ISP Name and Domain are required.');
    } elseif (!$mail_ok) {
        $message = si_notice('danger', 'Invalid Mail ID', 'Please enter a valid Mail ID (email address).');
    } else {
        $license['isp_name']  = $isp_name;
        $license['domain']    = $domain;
        $license['address']   = $address;
        $license['server_ip'] = $server_ip;
        $license['mail_id']   = $mail_id;

        $backup  = file_exists($key_file) ? file_get_contents($key_file) : null;
        $enc     = generate_license($license['expire'], $license);
        $written = @file_put_contents($key_file, $enc, LOCK_EX);

        $verify = get_license_data();
        if ($written === false || !$verify || ($verify['isp_name'] ?? null) !== $isp_name) {
            if ($backup !== null) { @file_put_contents($key_file, $backup, LOCK_EX); }
            $message = si_notice('danger', 'Could not save changes',
                'The license store was not updated. No changes were made.');
        } else {
            $license = $verify;
            $message = si_notice('success', 'System information updated',
                'The ISP profile was saved successfully.');
        }
    }
}

/* =====================================================================
   Derived state — recomputed after any POST so the page reflects the new key
   ===================================================================== */
if ($has_license) {
    $expire     = strtotime($license['expire'] ?? '0');
    $status     = (time() > $expire) ? 'Expired' : 'Active';
    $days_left  = max(0, floor(($expire - time()) / 86400));
    $status_mod = ($status === 'Active') ? 'success' : 'danger';
} else {
    $expire     = 0;
    $status     = 'Not activated';
    $days_left  = 0;
    $status_mod = 'danger';
}

/* Editing ISP info is disabled while read-only (expired / no license). */
$read_only = (!$has_license || $status === 'Expired');

/* Show which key is installed without dumping the whole blob into the page. */
$raw_key = file_exists($key_file) ? trim(file_get_contents($key_file)) : '';
$key_len = strlen($raw_key);
$key_fp  = ($key_len > 28)
    ? substr($raw_key, 0, 12) . '  ...  ' . substr($raw_key, -12)
    : ($key_len ? str_repeat('•', min($key_len, 28)) : '—');

include "includes/header.php";
include "includes/topbar.php";
include "includes/sidebar.php";
?>

<style>
/* Scoped helpers — built only from design-system tokens so the page matches
   the rest of the app. No bespoke gradients or colours. */
.si-grid{
    display:grid;
    grid-template-columns:repeat(auto-fit,minmax(320px,1fr));
    gap:var(--ds-space-4);
    align-items:start;
}
.si-row{
    display:flex;
    align-items:center;
    justify-content:space-between;
    gap:16px;
    padding:13px 0;
    border-bottom:1px solid var(--ds-line-soft);
}
.si-row:last-child{ border-bottom:0; }
.si-key{
    display:flex;
    align-items:center;
    gap:10px;
    color:var(--ds-ink-2);
    font-size:var(--ds-text-sm);
    font-weight:var(--ds-weight-medium);
}
.si-key i{
    width:32px;height:32px;border-radius:9px;
    display:inline-flex;align-items:center;justify-content:center;
    background:var(--ds-brand-soft);color:var(--ds-brand);flex-shrink:0;
}
.si-val{
    text-align:right;
    font-weight:var(--ds-weight-bold);
    color:var(--ds-ink);
    max-width:62%;
    word-break:break-word;
}

/* License Key popup — built on the app's native .ds-modal component.
   Slightly wider than the 560px default so the base64 key is readable. */
.si-modal__panel{ width:min(640px,100%); }
body.si-modal-open{ overflow:hidden; }
.si-modal__head-text{ min-width:0; }

/* Single column inside the popup */
.si-lic{ display:grid; gap:var(--ds-space-4); }

.si-lic__label{
    font-size:var(--ds-text-sm);
    font-weight:var(--ds-weight-medium);
    color:var(--ds-ink-2);
    margin-bottom:var(--ds-space-2);
}
.si-lic__fp{
    font-family:var(--ds-font-data);
    font-size:var(--ds-text-xs);
    color:var(--ds-ink);
    background:var(--ds-surface-2);
    border:1px solid var(--ds-line);
    border-radius:var(--ds-radius-sm);
    padding:var(--ds-space-2) var(--ds-space-3);
    word-break:break-all;
    line-height:var(--ds-leading);
}
.si-lic__meta{
    font-size:var(--ds-text-xs);
    color:var(--ds-ink-3);
    margin-top:var(--ds-space-2);
    line-height:var(--ds-leading);
}
.si-lic__meta code{ font-family:var(--ds-font-data); font-size:var(--ds-text-2xs); }
.si-lic__note{
    font-size:var(--ds-text-xs);
    color:var(--ds-ink-2);
    line-height:var(--ds-leading);
    margin:0;
    max-width:62ch;
}
.si-lic__input{
    min-height:110px;
    font-family:var(--ds-font-data);
    font-size:var(--ds-text-xs);
    word-break:break-all;
}
/* Form actions live in .ds-modal__foot */
</style>

<div class="main" role="main">
<div class="ds-page">

    <div class="ds-page-head">
        <div class="ds-page-head__text">
            <h1 class="ds-page-title">
                <i class="fa fa-server" style="color:var(--ds-brand)"></i>
                System Information
            </h1>
            <p class="ds-page-sub">License details and server configuration</p>
        </div>
    </div>

    <?= $message ?>

    <?php if ($read_only): ?>
    <div class="ds-alert ds-alert--danger" role="alert" style="margin-bottom:var(--ds-space-4)">
        <i class="fa fa-triangle-exclamation ds-alert__icon"></i>
        <div class="ds-alert__body">
            <div class="ds-alert__title"><?= $has_license ? 'License expired' : 'No valid license installed' ?></div>
            <div><?= $has_license
                ? 'This installation is running in read-only mode. Enter a renewed key to restore full access.'
                : 'The license file is missing or could not be verified. Enter a valid key to activate this installation.' ?></div>
            <button type="button" class="ds-btn ds-btn--danger ds-btn--sm"
                    data-license-open style="margin-top:var(--ds-space-3);">
                <i class="fa fa-key"></i>
                <?= $has_license ? 'Renew license key' : 'Activate license key' ?>
            </button>
        </div>
    </div>
    <?php endif; ?>

    <div class="si-grid">

        <!-- ============ ISP INFORMATION (view + separate Edit button) ============ -->
        <section class="ds-card">
            <header class="ds-card__head">
                <div>
                    <h2 class="ds-card__title">
                        <i class="fa fa-building-wifi" style="color:var(--ds-brand)"></i>
                        ISP Information
                    </h2>
                    <p class="ds-card__sub">Company profile and contact</p>
                </div>
                <div class="ds-card__actions">
                    <?php if ($read_only): ?>
                        <span class="ds-badge ds-badge--warning"><span class="ds-badge__dot"></span> Read only</span>
                    <?php else: ?>
                        <button type="button" class="ds-btn ds-btn--soft ds-btn--sm" data-editbtn
                                onclick="document.getElementById('siEdit').hidden=false;document.getElementById('siView').hidden=true;this.hidden=true;">
                            <i class="fa fa-pen"></i> Edit
                        </button>
                    <?php endif; ?>
                </div>
            </header>

            <?php if (!$has_license): ?>
            <div class="ds-card__body">
                <div class="ds-alert ds-alert--info">
                    <i class="fa fa-circle-info ds-alert__icon"></i>
                    <div class="ds-alert__body">Use the Update button on License Status to enter a license key and unlock ISP information.</div>
                </div>
            </div>
            <?php else: ?>

            <!-- VIEW MODE -->
            <div class="ds-card__body" id="siView">
                <div class="si-row">
                    <span class="si-key"><i class="fa fa-building"></i> ISP Name</span>
                    <span class="si-val"><?= htmlspecialchars($license['isp_name'] ?? '') ?></span>
                </div>
                <div class="si-row">
                    <span class="si-key"><i class="fa fa-location-dot"></i> Address</span>
                    <span class="si-val"><?= htmlspecialchars($license['address'] ?? '—') ?></span>
                </div>
                <div class="si-row">
                    <span class="si-key"><i class="fa fa-globe"></i> Domain</span>
                    <span class="si-val"><?= htmlspecialchars($license['domain'] ?? '') ?></span>
                </div>
                <div class="si-row">
                    <span class="si-key"><i class="fa fa-envelope"></i> Mail ID</span>
                    <span class="si-val"><?= htmlspecialchars($license['mail_id'] ?? '—') ?></span>
                </div>
                <div class="si-row">
                    <span class="si-key"><i class="fa fa-network-wired"></i> Server IP</span>
                    <span class="si-val"><?= htmlspecialchars($license['server_ip'] ?? $_SERVER['SERVER_ADDR'] ?? '—') ?></span>
                </div>
            </div>

            <?php if (!$read_only): ?>
            <!-- EDIT MODE -->
            <form class="ds-card__body" id="siEdit" method="post" hidden>
                <div class="ds-field" style="margin-bottom:var(--ds-space-3);">
                    <label class="ds-label" for="isp_name">ISP Name <span class="ds-req">*</span></label>
                    <input type="text" id="isp_name" name="isp_name" class="ds-input"
                           value="<?= htmlspecialchars($license['isp_name'] ?? '') ?>">
                </div>
                <div class="ds-field" style="margin-bottom:var(--ds-space-3);">
                    <label class="ds-label" for="address">Address</label>
                    <input type="text" id="address" name="address" class="ds-input"
                           value="<?= htmlspecialchars($license['address'] ?? '') ?>">
                </div>
                <div class="ds-field" style="margin-bottom:var(--ds-space-3);">
                    <label class="ds-label" for="domain">Domain <span class="ds-req">*</span></label>
                    <input type="text" id="domain" name="domain" class="ds-input"
                           value="<?= htmlspecialchars($license['domain'] ?? '') ?>">
                </div>
                <div class="ds-field" style="margin-bottom:var(--ds-space-3);">
                    <label class="ds-label" for="mail_id">Mail ID</label>
                    <input type="email" id="mail_id" name="mail_id" class="ds-input"
                           placeholder="support@yourisp.com"
                           value="<?= htmlspecialchars($license['mail_id'] ?? '') ?>">
                </div>
                <div class="ds-field" style="margin-bottom:var(--ds-space-4);">
                    <label class="ds-label" for="server_ip">Server IP</label>
                    <input type="text" id="server_ip" name="server_ip" class="ds-input"
                           value="<?= htmlspecialchars($license['server_ip'] ?? $_SERVER['SERVER_ADDR'] ?? '') ?>">
                </div>

                <div style="display:flex;gap:var(--ds-space-2);">
                    <button type="submit" name="save_system_info" class="ds-btn ds-btn--primary" style="flex:1;">
                        <i class="fa fa-floppy-disk"></i> Save Changes
                    </button>
                    <button type="button" class="ds-btn ds-btn--ghost"
                            onclick="document.getElementById('siEdit').hidden=true;document.getElementById('siView').hidden=false;var b=document.querySelector('[data-editbtn]');if(b)b.hidden=false;">
                        Cancel
                    </button>
                </div>
                <?= csrf_field() ?>
            </form>
            <?php endif; /* !$read_only — no edit form in read-only mode */ ?>
            <?php endif; ?>
        </section>

        <!-- ============ LICENSE STATUS ============ -->
        <section class="ds-card">
            <header class="ds-card__head">
                <div>
                    <h2 class="ds-card__title">
                        <i class="fa fa-shield-halved" style="color:var(--ds-brand)"></i>
                        License Status
                    </h2>
                    <p class="ds-card__sub">Activation information</p>
                </div>
                <div class="ds-card__actions">
                    <span class="ds-badge ds-badge--<?= $status_mod ?>">
                        <span class="ds-badge__dot"></span>
                        <?= htmlspecialchars($status) ?>
                    </span>
                    <button type="button" class="ds-btn ds-btn--primary ds-btn--sm"
                            data-license-open title="Update license key"
                            aria-haspopup="dialog" aria-controls="siLicenseModal">
                        <i class="fa fa-key"></i> Update
                    </button>
                </div>
            </header>

            <div class="ds-card__body">
                <div class="si-row">
                    <span class="si-key"><i class="fa fa-calendar-days"></i> Expiry Date</span>
                    <span class="si-val"><?= $has_license ? htmlspecialchars($license['expire']) : '—' ?></span>
                </div>
                <div class="si-row">
                    <span class="si-key"><i class="fa fa-clock"></i> Days Remaining</span>
                    <span class="si-val"><?= $has_license ? $days_left . ' days' : '—' ?></span>
                </div>
                <div class="si-row">
                    <span class="si-key"><i class="fa fa-circle-check"></i> Status</span>
                    <span class="si-val">
                        <span class="ds-badge ds-badge--<?= $status_mod ?>">
                            <span class="ds-badge__dot"></span>
                            <?= htmlspecialchars($status) ?>
                        </span>
                    </span>
                </div>
            </div>
        </section>

    </div>

</div>
</div>

<!-- ============ LICENSE KEY POPUP ============
     Native .ds-modal component. Hidden until "Update" on License Status (or
     the read-only recovery banner) is clicked, and reopened automatically
     after an activation POST so the success / error notice is visible. -->
<div class="ds-modal" id="siLicenseModal" role="dialog" aria-modal="true"
     aria-labelledby="siLicenseTitle" aria-hidden="true"
     data-open-on-load="<?= $license_open ? '1' : '0' ?>">
    <div class="ds-modal__panel si-modal__panel">

        <div class="ds-modal__head">
            <div class="si-modal__head-text">
                <h2 class="ds-modal__title" id="siLicenseTitle">
                    <i class="fa fa-key" style="color:var(--ds-brand)"></i>
                    License Key
                </h2>
                <p class="ds-card__sub">Activate or renew this installation</p>
            </div>
            <button type="button" class="ds-btn ds-btn--ghost ds-btn--sm"
                    data-license-close aria-label="Close dialog" title="Close">
                <i class="fa fa-xmark"></i>
            </button>
        </div>

        <div class="ds-modal__body">

            <?= $license_message ?>

            <div class="si-lic">

                <!-- Currently installed key -->
                <div class="si-lic__info">
                    <div class="si-lic__label">Currently installed key</div>
                    <?php if ($key_len): ?>
                        <div class="si-lic__fp"><?= htmlspecialchars($key_fp) ?></div>
                        <div class="si-lic__meta">
                            <?= $key_len ?> characters &middot; AES-256-CBC &middot; stored at
                            <code>license/license.key</code>
                        </div>
                        <button type="button" class="ds-btn ds-btn--soft ds-btn--sm"
                                id="siCopyKey" style="margin-top:var(--ds-space-3);">
                            <i class="fa fa-copy"></i> Copy current key
                        </button>
                        <textarea id="siKeyRaw" hidden readonly><?= htmlspecialchars($raw_key) ?></textarea>
                    <?php else: ?>
                        <div class="si-lic__fp">&mdash;</div>
                        <div class="si-lic__meta">No license key file found on this server.</div>
                    <?php endif; ?>
                </div>

                <!-- Activation form (submit button is in .ds-modal__foot,
                     associated with this form via the HTML5 `form` attribute) -->
                <form id="siLicenseForm" method="post" autocomplete="off">
                    <div class="ds-field">
                        <label class="ds-label" for="license_key">
                            New license key <span class="ds-req">*</span>
                        </label>
                        <textarea id="license_key" name="license_key"
                                  class="ds-textarea si-lic__input"
                                  spellcheck="false" autocapitalize="off" autocomplete="off"
                                  placeholder="Paste the full license key here"></textarea>
                        <span class="ds-hint">A long base64 string. Whitespace around the key is ignored.</span>
                    </div>
                    <?= csrf_field() ?>
                </form>

                <p class="si-lic__note">
                    Paste the full key supplied by your vendor. It is validated against this
                    server before the current key is replaced, and the previous key is
                    restored automatically if the new one cannot be verified.
                </p>
            </div>
        </div>

        <div class="ds-modal__foot">
            <button type="button" class="ds-btn ds-btn--ghost" data-license-close>
                Cancel
            </button>
            <button type="button" class="ds-btn ds-btn--soft" id="siClearKey">
                <i class="fa fa-eraser"></i> Clear
            </button>
            <button type="submit" form="siLicenseForm" name="activate_license" value="1"
                    class="ds-btn ds-btn--primary">
                <i class="fa fa-key"></i> Activate License
            </button>
        </div>

    </div>
</div>

<script>
(function () {
    var modal = document.getElementById('siLicenseModal');
    var field = document.getElementById('license_key');
    var clear = document.getElementById('siClearKey');
    var copy  = document.getElementById('siCopyKey');
    var raw   = document.getElementById('siKeyRaw');
    var lastFocus = null;

    /* ── Popup open / close ───────────────────────────────────────────── */
    function isOpen()  { return !!modal && modal.classList.contains('is-open'); }

    function openModal() {
        if (!modal) return;
        lastFocus = document.activeElement;
        modal.classList.add('is-open');
        modal.setAttribute('aria-hidden', 'false');
        document.body.classList.add('si-modal-open');
        /* Let the CSS transition start before moving focus. */
        window.setTimeout(function () { if (field) field.focus(); }, 80);
    }

    function closeModal() {
        if (!modal) return;
        modal.classList.remove('is-open');
        modal.setAttribute('aria-hidden', 'true');
        document.body.classList.remove('si-modal-open');
        if (lastFocus && typeof lastFocus.focus === 'function') lastFocus.focus();
    }

    function each(selector, handler) {
        Array.prototype.forEach.call(document.querySelectorAll(selector), function (el) {
            el.addEventListener('click', handler);
        });
    }

    each('[data-license-open]',  openModal);
    each('[data-license-close]', closeModal);

    /* Backdrop click closes the dialog (only when the backdrop itself is hit). */
    if (modal) {
        modal.addEventListener('click', function (e) {
            if (e.target === modal) closeModal();
        });
    }

    document.addEventListener('keydown', function (e) {
        if (!isOpen()) return;

        if (e.key === 'Escape') { e.preventDefault(); closeModal(); return; }
        if (e.key !== 'Tab') return;

        /* Keep keyboard focus inside the dialog while it is open. */
        var nodes = modal.querySelectorAll(
            'button:not([disabled]), [href], input:not([disabled]), ' +
            'select:not([disabled]), textarea:not([disabled]), ' +
            '[tabindex]:not([tabindex="-1"])'
        );
        var list = Array.prototype.filter.call(nodes, function (n) {
            return !n.hidden && n.offsetParent !== null;
        });
        if (!list.length) return;

        var first = list[0], last = list[list.length - 1];
        if (e.shiftKey && document.activeElement === first) {
            e.preventDefault(); last.focus();
        } else if (!e.shiftKey && document.activeElement === last) {
            e.preventDefault(); first.focus();
        }
    });

    /* After a POST the page re-renders with the dialog hidden. Reopen it so
       the activation result (or the validation error) is actually visible. */
    if (modal && modal.getAttribute('data-open-on-load') === '1') openModal();

    /* ── Clear / copy helpers ─────────────────────────────────────────── */
    if (clear && field) {
        clear.addEventListener('click', function () {
            field.value = '';
            field.focus();
        });
    }

    if (copy && raw) {
        copy.addEventListener('click', function () {
            var done = function () {
                var prev = copy.innerHTML;
                copy.innerHTML = '<i class="fa fa-check"></i> Copied';
                setTimeout(function () { copy.innerHTML = prev; }, 1600);
            };
            if (navigator.clipboard && window.isSecureContext) {
                navigator.clipboard.writeText(raw.value).then(done, function () {});
            } else {
                var t = document.createElement('textarea');
                t.value = raw.value;
                document.body.appendChild(t);
                t.select();
                try { document.execCommand('copy'); done(); } catch (err) {}
                document.body.removeChild(t);
            }
        });
    }
})();
</script>

<?php include "includes/footer.php"; ?>
