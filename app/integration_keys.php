<?php
/**
 * integration_keys.php — Settings -> Integration Keys (superadmin only)
 *
 * Generic API-key vault for mobile-app / partner integrations (e.g. your own
 * customer app, "KHALTI-API", "Esewa In-App Payment", "Prabhu Pay"). Each key
 * can be locked to an IP allowlist, carries a usage "Hits" counter, and can be
 * enabled/disabled. The plaintext key is shown ONLY once at creation / rotation;
 * afterwards only a masked value is displayed and only the hash is stored.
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
         <p style="color:var(--ds-ink-3);">Integration Keys are available to super administrators only.</p>
         <a href="dashboard.php" style="color:var(--ds-brand);text-decoration:none;">Back to dashboard</a>
         </div></body></html>');
}

require_once __DIR__ . '/includes/integration_keys.php';

$page_title = 'Integration Keys';
$active     = 'settings';
$actor      = (string)($_SESSION['username'] ?? 'admin');

/* ── Flash (post/redirect/get) ── */
$flash      = $_SESSION['ik_msg']      ?? '';
$flash_type = $_SESSION['ik_msg_type'] ?? 'success';
unset($_SESSION['ik_msg'], $_SESSION['ik_msg_type']);

/* One-time plaintext reveal (creation / rotation). */
$reveal = $_SESSION['ik_reveal'] ?? null;
unset($_SESSION['ik_reveal']);

/* ── POST actions ── */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (isset($_POST['add'])) {
        $r = ik_create($conn, (string)($_POST['title'] ?? ''), (string)($_POST['allowed_ips'] ?? ''),
                              (string)($_POST['remarks'] ?? ''), $actor);
        if ($r['ok']) {
            $_SESSION['ik_reveal'] = ['key' => $r['key'], 'title' => (string)($_POST['title'] ?? '')];
        }
    } elseif (isset($_POST['edit'])) {
        $r = ik_update($conn, (int)($_POST['id'] ?? 0), (string)($_POST['title'] ?? ''),
                             (string)($_POST['allowed_ips'] ?? ''), (string)($_POST['remarks'] ?? ''),
                             (int)($_POST['status'] ?? 1));
    } elseif (isset($_POST['rotate'])) {
        $r = ik_rotate($conn, (int)($_POST['id'] ?? 0), $actor);
        if ($r['ok']) {
            $_SESSION['ik_reveal'] = ['key' => $r['key'], 'title' => 'Rotated key'];
        }
    } elseif (isset($_POST['delete'])) {
        $r = ik_delete($conn, (int)($_POST['id'] ?? 0));
    } else {
        $r = ['ok' => false, 'msg' => 'Unknown action.'];
    }
    $_SESSION['ik_msg']      = $r['msg'] ?? 'Done.';
    $_SESSION['ik_msg_type'] = ($r['ok'] ?? false) ? 'success' : 'error';
    header('Location: integration_keys.php');
    exit;
}

$keys = ik_list_all($conn);

include 'includes/header.php';
include 'includes/topbar.php';
include 'includes/sidebar.php';
?>

<style>
.ik-table{ width:100%; border-collapse:collapse; font-size:var(--ds-text-sm); }
.ik-table th{ text-align:left; padding:10px 12px; color:var(--ds-ink-3); font-weight:600;
    border-bottom:1px solid var(--ds-line); white-space:nowrap; }
.ik-table td{ padding:11px 12px; border-bottom:1px solid var(--ds-line-soft); vertical-align:middle; }
.ik-table tr:hover td{ background:var(--ds-surface-2); }
.ik-mono{ font-family:var(--ds-font-data); font-size:var(--ds-text-xs); color:var(--ds-ink-2); }
.ik-ips{ font-family:var(--ds-font-data); font-size:var(--ds-text-xs); color:var(--ds-ink-2);
    max-width:220px; word-break:break-all; }
.ik-actions{ display:flex; gap:6px; flex-wrap:wrap; }
.ik-actions .ds-btn{ padding:5px 10px; }
.ik-reveal code{ font-family:var(--ds-font-data); font-size:var(--ds-text-lg); font-weight:800;
    color:var(--ds-ink); word-break:break-all; }
.ik-field{ margin-bottom:var(--ds-space-3); }
.ik-field label{ display:block; font-size:var(--ds-text-sm); font-weight:600; color:var(--ds-ink-2);
    margin-bottom:6px; }
.ik-field .ik-in{ width:100%; }
.ik-hint{ font-size:var(--ds-text-2xs); color:var(--ds-ink-3); margin:4px 0 0; line-height:var(--ds-leading); }
@media (max-width:760px){ .ik-table thead{ display:none; }
    .ik-table, .ik-table tbody, .ik-table tr, .ik-table td{ display:block; width:100%; }
    .ik-table tr{ border:1px solid var(--ds-line); border-radius:var(--ds-radius); margin-bottom:10px; }
    .ik-table td{ border-bottom:1px solid var(--ds-line-soft); display:flex; justify-content:space-between; gap:12px; }
    .ik-table td::before{ content:attr(data-label); font-weight:600; color:var(--ds-ink-3); } }
</style>

<div class="ds-page">
    <div class="ds-page-head">
        <div class="ds-page-head__text">
            <h1 class="ds-page-title"><i class="fa fa-key" style="color:var(--ds-brand)"></i> Integration Keys</h1>
            <p class="ds-page-sub">Mint and manage API keys for your mobile app and partner integrations</p>
        </div>
        <div class="ds-page-head__actions">
            <button type="button" class="ds-btn ds-btn--primary" data-ik-open="add">
                <i class="fa fa-plus"></i> Add Key
            </button>
        </div>
    </div>

    <?php if ($flash): ?>
        <div class="ds-alert ds-alert--<?= $flash_type === 'success' ? 'success' : 'danger' ?>" role="status" style="margin-bottom:var(--ds-space-4)">
            <i class="fa <?= $flash_type === 'success' ? 'fa-circle-check' : 'fa-circle-exclamation' ?> ds-alert__icon"></i>
            <div class="ds-alert__body"><div class="ds-alert__title"><?= htmlspecialchars($flash) ?></div></div>
        </div>
    <?php endif; ?>

    <?php if ($reveal): ?>
        <section class="ds-card" style="margin-bottom:var(--ds-space-4); border-color:var(--ds-success)">
            <header class="ds-card__head">
                <div>
                    <h2 class="ds-card__title"><i class="fa fa-key" style="color:var(--ds-success)"></i> Copy this key now</h2>
                    <p class="ds-card__sub">Generated for "<?= htmlspecialchars((string)($reveal['title'] ?? 'key')) ?>" · shown once, never stored in plaintext</p>
                </div>
            </header>
            <div class="ds-card__body ik-reveal">
                <code id="ikRevealKey"><?= htmlspecialchars((string)($reveal['key'] ?? '')) ?></code>
                <div style="margin-top:12px; display:flex; gap:8px; flex-wrap:wrap;">
                    <button type="button" class="ds-btn ds-btn--soft ds-btn--sm" onclick="ikCopy('ikRevealKey', this)">
                        <i class="fa fa-copy"></i> Copy key
                    </button>
                    <span class="ds-badge ds-badge--warning"><span class="ds-badge__dot"></span>You will not see the full key again</span>
                </div>
                <p class="ik-hint" style="margin-top:10px">
                    Send this key to the integration owner. Verify it from their server with
                    <code>GET /isp-system/api/verify_key.php?api_key=KEY</code> or an
                    <code>Authorization: Bearer KEY</code> header. Lock it down with Allowed IPs so only their server can use it.
                </p>
            </div>
        </section>
    <?php endif; ?>

    <section class="ds-card">
        <header class="ds-card__head">
            <div>
                <h2 class="ds-card__title">API Keys</h2>
                <p class="ds-card__sub"><?= count($keys) ?> key<?= count($keys) === 1 ? '' : 's' ?> issued</p>
            </div>
        </header>
        <div class="ds-card__body" style="padding:0; overflow-x:auto;">
            <table class="ik-table">
                <thead>
                    <tr>
                        <th style="width:48px">#</th>
                        <th>Title</th>
                        <th>API Key</th>
                        <th>Allowed IPs</th>
                        <th style="width:70px">Hits</th>
                        <th>Remarks</th>
                        <th style="width:90px">Status</th>
                        <th style="width:200px">Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($keys)): ?>
                        <tr><td colspan="8" style="text-align:center; color:var(--ds-ink-3); padding:26px">
                            No keys yet. Click <strong>Add Key</strong> to issue your first integration key.
                        </td></tr>
                    <?php endif; ?>
                    <?php foreach ($keys as $i => $k): ?>
                        <tr>
                            <td data-label="#"><?= $i + 1 ?></td>
                            <td data-label="Title"><strong><?= htmlspecialchars($k['title']) ?></strong>
                                <?php if ($k['created_by']): ?><div class="ik-hint">by <?= htmlspecialchars($k['created_by']) ?></div><?php endif; ?>
                            </td>
                            <td data-label="API Key"><span class="ik-mono"><?= htmlspecialchars($k['masked']) ?></span></td>
                            <td data-label="Allowed IPs"><span class="ik-ips"><?= htmlspecialchars($k['allowed_ips'] === '' ? '*' : $k['allowed_ips']) ?></span></td>
                            <td data-label="Hits"><?= number_format($k['hits']) ?></td>
                            <td data-label="Remarks"><?= htmlspecialchars($k['remarks']) ?: '<span style="color:var(--ds-ink-3)">—</span>' ?></td>
                            <td data-label="Status">
                                <?php if ($k['status'] == 1): ?>
                                    <span class="ds-badge ds-badge--success"><span class="ds-badge__dot"></span>Active</span>
                                <?php else: ?>
                                    <span class="ds-badge ds-badge--muted"><span class="ds-badge__dot"></span>Inactive</span>
                                <?php endif; ?>
                            </td>
                            <td data-label="Actions">
                                <div class="ik-actions">
                                    <button type="button" class="ds-btn ds-btn--ghost ds-btn--sm"
                                        data-ik-open="edit"
                                        data-id="<?= $k['id'] ?>"
                                        data-title="<?= htmlspecialchars($k['title'], ENT_QUOTES) ?>"
                                        data-ips="<?= htmlspecialchars($k['allowed_ips'], ENT_QUOTES) ?>"
                                        data-remarks="<?= htmlspecialchars($k['remarks'], ENT_QUOTES) ?>"
                                        data-status="<?= $k['status'] ?>">
                                        <i class="fa fa-pen"></i> Edit
                                    </button>
                                    <form method="post" style="display:inline" onsubmit="return confirm('Rotate this key? The current key stops working immediately and a new one is shown once.');">
                                        <?= csrf_field() ?>
                                        <input type="hidden" name="id" value="<?= $k['id'] ?>">
                                        <button type="submit" name="rotate" value="1" class="ds-btn ds-btn--soft ds-btn--sm">
                                            <i class="fa fa-rotate"></i> Rotate
                                        </button>
                                    </form>
                                    <form method="post" style="display:inline" onsubmit="return confirm('Delete this key? Integrations using it will stop working.');">
                                        <?= csrf_field() ?>
                                        <input type="hidden" name="id" value="<?= $k['id'] ?>">
                                        <button type="submit" name="delete" value="1" class="ds-btn ds-btn--danger-ghost ds-btn--sm">
                                            <i class="fa fa-trash"></i> Delete
                                        </button>
                                    </form>
                                </div>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </section>
</div>

<!-- ── Add modal ── -->
<div class="ds-modal" id="ikAddModal" role="dialog" aria-modal="true" aria-labelledby="ikAddTitle" aria-hidden="true">
    <div class="ds-modal__panel">
        <div class="ds-modal__head">
            <div>
                <h2 class="ds-modal__title" id="ikAddTitle">Add Integration Key</h2>
                <p class="ds-card__sub">Give the key a name and optional IP restriction</p>
            </div>
            <button type="button" class="ds-btn ds-btn--ghost ds-btn--sm" data-ik-close aria-label="Close">✕</button>
        </div>
        <form method="post" class="ds-modal__body">
            <?= csrf_field() ?>
            <div class="ik-field">
                <label for="ikAddTitle2">Title</label>
                <input id="ikAddTitle2" name="title" class="ds-input ik-in" maxlength="120" required
                       placeholder="e.g. Customer App, KHALTI-API, Esewa In-App Payment">
            </div>
            <div class="ik-field">
                <label for="ikAddIps">Allowed IPs</label>
                <textarea id="ikAddIps" name="allowed_ips" class="ds-textarea ik-in" rows="2"
                          placeholder="* (any) or 1.2.3.4, 10.0.0.0/24"></textarea>
                <p class="ik-hint">Use <code>*</code> to allow any IP, or list exact IPs / CIDRs separated by commas or newlines.</p>
            </div>
            <div class="ik-field">
                <label for="ikAddRemarks">Remarks</label>
                <input id="ikAddRemarks" name="remarks" class="ds-input ik-in" maxlength="255"
                       placeholder="optional note">
            </div>
            <div class="ds-modal__foot">
                <button type="button" class="ds-btn ds-btn--ghost" data-ik-close>Cancel</button>
                <button type="submit" name="add" value="1" class="ds-btn ds-btn--primary">Generate Key</button>
            </div>
        </form>
    </div>
</div>

<!-- ── Edit modal ── -->
<div class="ds-modal" id="ikEditModal" role="dialog" aria-modal="true" aria-labelledby="ikEditTitle" aria-hidden="true">
    <div class="ds-modal__panel">
        <div class="ds-modal__head">
            <div>
                <h2 class="ds-modal__title" id="ikEditTitle">Edit Integration Key</h2>
                <p class="ds-card__sub">Update metadata — the key value cannot be viewed, only rotated</p>
            </div>
            <button type="button" class="ds-btn ds-btn--ghost ds-btn--sm" data-ik-close aria-label="Close">✕</button>
        </div>
        <form method="post" class="ds-modal__body">
            <?= csrf_field() ?>
            <input type="hidden" name="id" id="ikEditId">
            <div class="ik-field">
                <label for="ikEditTitle2">Title</label>
                <input id="ikEditTitle2" name="title" class="ds-input ik-in" maxlength="120" required>
            </div>
            <div class="ik-field">
                <label for="ikEditIps">Allowed IPs</label>
                <textarea id="ikEditIps" name="allowed_ips" class="ds-textarea ik-in" rows="2"></textarea>
                <p class="ik-hint"><code>*</code> = any IP; otherwise exact IPs / CIDRs, comma or newline separated.</p>
            </div>
            <div class="ik-field">
                <label for="ikEditRemarks">Remarks</label>
                <input id="ikEditRemarks" name="remarks" class="ds-input ik-in" maxlength="255">
            </div>
            <div class="ik-field">
                <label>Status</label>
                <select name="status" class="ds-select ik-in">
                    <option value="1">Active</option>
                    <option value="0">Inactive</option>
                </select>
            </div>
            <div class="ds-modal__foot">
                <button type="button" class="ds-btn ds-btn--ghost" data-ik-close>Cancel</button>
                <button type="submit" name="edit" value="1" class="ds-btn ds-btn--primary">Save Changes</button>
            </div>
        </form>
    </div>
</div>

<script>
(function () {
    function copyText(el, btn) {
        var done = function () {
            var prev = btn.innerHTML;
            btn.innerHTML = '<i class="fa fa-check"></i> Copied';
            setTimeout(function () { btn.innerHTML = prev; }, 1600);
        };
        if (navigator.clipboard && window.isSecureContext) {
            navigator.clipboard.writeText(el.textContent.trim()).then(done, function () {});
        } else {
            var t = document.createElement('textarea');
            t.value = el.textContent.trim();
            document.body.appendChild(t); t.select();
            try { document.execCommand('copy'); done(); } catch (e) {}
            document.body.removeChild(t);
        }
    }
    window.ikCopy = copyText;

    var addModal  = document.getElementById('ikAddModal');
    var editModal = document.getElementById('ikEditModal');
    var lastFocus = null;

    function open(modal) {
        if (!modal) return;
        lastFocus = document.activeElement;
        modal.classList.add('is-open');
        modal.setAttribute('aria-hidden', 'false');
        document.body.style.overflow = 'hidden';
        var f = modal.querySelector('input,textarea,select,button');
        if (f) setTimeout(function () { f.focus(); }, 80);
    }
    function close(modal) {
        if (!modal) return;
        modal.classList.remove('is-open');
        modal.setAttribute('aria-hidden', 'true');
        document.body.style.overflow = '';
        if (lastFocus && typeof lastFocus.focus === 'function') lastFocus.focus();
    }

    Array.prototype.forEach.call(document.querySelectorAll('[data-ik-open="add"]'), function (b) {
        b.addEventListener('click', function () { open(addModal); });
    });
    Array.prototype.forEach.call(document.querySelectorAll('[data-ik-open="edit"]'), function (b) {
        b.addEventListener('click', function () {
            document.getElementById('ikEditId').value     = b.getAttribute('data-id');
            document.getElementById('ikEditTitle2').value  = b.getAttribute('data-title') || '';
            document.getElementById('ikEditIps').value     = b.getAttribute('data-ips') || '';
            document.getElementById('ikEditRemarks').value = b.getAttribute('data-remarks') || '';
            document.querySelector('#ikEditModal select[name="status"]').value = b.getAttribute('data-status') || '1';
            open(editModal);
        });
    });
    Array.prototype.forEach.call(document.querySelectorAll('[data-ik-close]'), function (b) {
        b.addEventListener('click', function () {
            close(addModal); close(editModal);
        });
    });
    [addModal, editModal].forEach(function (m) {
        if (!m) return;
        m.addEventListener('click', function (e) { if (e.target === m) close(m); });
    });
    document.addEventListener('keydown', function (e) {
        var m = document.activeElement && document.activeElement.closest
            ? document.activeElement.closest('.ds-modal.is-open') : null;
        if (!m) return;
        if (e.key === 'Escape') { e.preventDefault(); close(m); return; }
        if (e.key !== 'Tab') return;
        var nodes = m.querySelectorAll('button:not([disabled]),[href],input:not([disabled]),select:not([disabled]),textarea:not([disabled]),[tabindex]:not([tabindex="-1"])');
        var list = Array.prototype.filter.call(nodes, function (n) { return n.offsetParent !== null; });
        if (!list.length) return;
        var first = list[0], last = list[list.length - 1];
        if (e.shiftKey && document.activeElement === first) { e.preventDefault(); last.focus(); }
        else if (!e.shiftKey && document.activeElement === last) { e.preventDefault(); first.focus(); }
    });
})();
</script>

<?php include 'includes/footer.php'; ?>
