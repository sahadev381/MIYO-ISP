<?php
/**
 * api_keys.php — Settings -> Payment API Keys (superadmin only)
 *
 * Merchant / API credentials used by the CUSTOMER RENEWAL form's online
 * payment options. Every secret is encrypted at rest (see
 * includes/payment_gateways.php) and is never rendered back into the page:
 * the field is blank with a masked "last 4" hint, and leaving it blank keeps
 * the stored value. Only a superadmin can reach this page.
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
         <p style="color:var(--ds-ink-3);">Payment API keys are available to super administrators only.</p>
         <a href="dashboard.php" style="color:var(--ds-brand);text-decoration:none;">Back to dashboard</a>
         </div></body></html>');
}

require_once __DIR__ . '/includes/payment_gateways.php';

$page_title = 'Payment API Keys';
$active     = 'settings';

$actor = (string)($_SESSION['username'] ?? 'admin');

/* ── Flash (post/redirect/get) ── */
$flash      = $_SESSION['ak_msg']      ?? '';
$flash_type = $_SESSION['ak_msg_type'] ?? 'success';
unset($_SESSION['ak_msg'], $_SESSION['ak_msg_type']);

/* ── POST actions ── */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $gw = (string)($_POST['gateway'] ?? '');
    $r  = ['ok' => false, 'msg' => 'Unknown action.'];

    if (!isset(pg_registry()[$gw])) {
        $_SESSION['ak_msg']      = 'Unknown gateway.';
        $_SESSION['ak_msg_type'] = 'danger';
        header('Location: api_keys.php');
        exit;
    }

    if (isset($_POST['clear_gateway'])) {
        $r = pg_clear($conn, $gw, $actor);
    } elseif (isset($_POST['validate_gateway'])) {
        $v = pg_validate($conn, $gw);
        $r = $v['ok']
            ? ['ok' => true,  'msg' => $v['label'] . ' is fully configured and enabled. The renewal form can offer it.']
            : ['ok' => false, 'msg' => $v['label'] . ': ' . implode(' ', $v['issues'])];
    } elseif (isset($_POST['save_gateway'])) {
        $patch = [
            'enabled'     => $_POST['enabled']     ?? '',
            'environment' => $_POST['environment'] ?? 'sandbox',
        ];
        foreach (array_keys(pg_registry()[$gw]['fields'] ?? []) as $field) {
            $patch[$field] = $_POST['field'][$field] ?? '';
        }
        $r = pg_save($conn, $gw, $patch, $actor);
    }

    $_SESSION['ak_msg']      = $r['msg'];
    $_SESSION['ak_msg_type'] = $r['ok'] ? 'success' : 'danger';
    header('Location: api_keys.php#gw-' . urlencode($gw));
    exit;
}

/* ── Current state ── */
$registry   = pg_registry();
$stored     = pg_load($conn);
$urls       = pg_callback_urls();
$active_gws = pg_active($conn);
$ready_cnt  = count($active_gws);

/** Small helper: build a design-system alert. */
function ak_notice(string $kind, string $title, string $text): string
{
    $icons = ['success' => 'fa-circle-check', 'danger' => 'fa-circle-exclamation', 'info' => 'fa-circle-info'];
    return '<div class="ds-alert ds-alert--' . $kind . '" role="status" style="margin-bottom:var(--ds-space-4)">'
         . '<i class="fa ' . ($icons[$kind] ?? 'fa-circle-info') . ' ds-alert__icon"></i>'
         . '<div class="ds-alert__body"><div class="ds-alert__title">' . htmlspecialchars($title) . '</div>'
         . htmlspecialchars($text) . '</div></div>';
}

include 'includes/header.php';
include 'includes/topbar.php';
include 'includes/sidebar.php';
?>

<style>
/* Scoped helpers — built only from design-system tokens, matching system_info.php. */
.ak-grid{
    display:grid;
    grid-template-columns:repeat(auto-fit,minmax(330px,1fr));
    gap:var(--ds-space-4);
    align-items:start;
}
.ak-form-grid{
    display:grid;
    grid-template-columns:repeat(2,minmax(0,1fr));
    gap:var(--ds-space-3) var(--ds-space-4);
}
@media (max-width:720px){ .ak-form-grid{ grid-template-columns:1fr; } }
.ak-span-2{ grid-column:1 / -1; }
.ak-hint{
    font-size:var(--ds-text-2xs);
    color:var(--ds-ink-3);
    line-height:var(--ds-leading);
    margin:0;
}
.ak-saved{
    display:inline-flex;align-items:center;gap:6px;
    font-family:var(--ds-font-data);font-size:var(--ds-text-2xs);
    color:var(--ds-ink-2);
    background:var(--ds-surface-2);
    border:1px solid var(--ds-line);
    border-radius:var(--ds-radius-sm);
    padding:2px 7px;margin-top:5px;width:max-content;max-width:100%;
    word-break:break-all;
}
.ak-switchrow{
    display:flex;align-items:center;gap:10px;
    min-height:var(--ds-field-h);
}
.ak-switchrow span{ font-size:var(--ds-text-sm); color:var(--ds-ink-2); }
.ak-urlrow{
    display:flex;align-items:center;justify-content:space-between;gap:12px;
    padding:9px 0;border-bottom:1px solid var(--ds-line-soft);
}
.ak-urlrow:last-child{ border-bottom:0; }
.ak-urlrow code{
    font-family:var(--ds-font-data);font-size:var(--ds-text-xs);
    color:var(--ds-ink);word-break:break-all;
}
.ak-urlrow .ak-url-label{ font-size:var(--ds-text-xs);color:var(--ds-ink-3);display:block;margin-bottom:3px; }
.ak-meta{ font-size:var(--ds-text-2xs);color:var(--ds-ink-3);margin-top:var(--ds-space-3);line-height:var(--ds-leading); }
.ak-gw-icon{
    width:34px;height:34px;border-radius:10px;flex-shrink:0;
    display:inline-flex;align-items:center;justify-content:center;
    background:var(--ds-brand-soft);color:var(--ds-brand);font-size:15px;
}
.ak-gw-head{ display:flex;align-items:center;gap:11px;min-width:0; }
.ak-gw-head h2{ font-size:var(--ds-text-base);margin:0; }
.ak-foot{
    display:flex;align-items:center;justify-content:space-between;
    flex-wrap:wrap;gap:10px;width:100%;
}
.ak-foot__actions{ display:flex;align-items:center;gap:8px;flex-wrap:wrap; }
</style>

<div class="main" role="main">
<div class="ds-page">

    <div class="ds-page-head">
        <div class="ds-page-head__text">
            <h1 class="ds-page-title">
                <i class="fa fa-key" style="color:var(--ds-brand)"></i>
                Payment API Keys
            </h1>
            <p class="ds-page-sub">Online payment credentials for the customer renewal form</p>
        </div>
    </div>

    <?php if ($flash !== ''): ?>
        <?= ak_notice($flash_type, $flash_type === 'success' ? 'Saved' : 'Could not complete the request', $flash) ?>
    <?php endif; ?>

    <!-- ============ Overview ============ -->
    <section class="ds-card" style="margin-bottom:var(--ds-space-4)">
        <div class="ds-card__body">
            <div class="ds-alert ds-alert--info" style="margin:0">
                <i class="fa fa-shield-halved ds-alert__icon"></i>
                <div class="ds-alert__body">
                    <div class="ds-alert__title">These keys power "Pay online" on the renewal form</div>
                    <div>
                        <?= $ready_cnt > 0
                            ? $ready_cnt . ' gateway' . ($ready_cnt === 1 ? ' is' : 's are') . ' ready and will appear as online payment options when a customer renews: '
                              . htmlspecialchars(implode(', ', array_map(fn($g) => $g['label'], $active_gws))) . '.'
                            : 'No gateway is enabled yet. Enable one below and fill in every required field — only fully configured gateways are offered to customers.' ?>
                    </div>
                </div>
            </div>
            <p class="ak-meta">
                Secrets are encrypted with AES-256-CBC + HMAC-SHA256 before being written to
                <code>system_config</code>, using a key derived from <code>LICENSE_SECRET_KEY</code>
                (stored outside the web root). Secret fields are never printed back into this page —
                leave one blank to keep its saved value. If a field is blank in storage, the legacy
                environment variable is used as a fallback.
            </p>
        </div>
    </section>

    <!-- ============ Gateway cards ============ -->
    <div class="ak-grid">

        <?php foreach ($registry as $key => $gw):
            $cfg    = pg_credentials($conn, $key);
            $status = pg_status($conn, $key);
            $saved  = $stored[$key]['values'] ?? [];
            $anchor = 'gw-' . htmlspecialchars($key, ENT_QUOTES);
        ?>
        <section class="ds-card" id="<?= $anchor ?>">
            <header class="ds-card__head">
                <div class="ak-gw-head">
                    <span class="ak-gw-icon"><i class="fa <?= $gw['icon'] ?>"></i></span>
                    <div style="min-width:0">
                        <h2 class="ds-card__title"><?= htmlspecialchars($cfg['label']) ?></h2>
                        <p class="ds-card__sub"><?= htmlspecialchars($gw['tagline']) ?></p>
                    </div>
                </div>
                <div class="ds-card__actions">
                    <span class="ds-badge ds-badge--<?= $status['mod'] ?>">
                        <span class="ds-badge__dot"></span><?= htmlspecialchars($status['label']) ?>
                    </span>
                </div>
            </header>

            <form method="post" autocomplete="off">
                <?= csrf_field() ?>
                <input type="hidden" name="gateway" value="<?= htmlspecialchars($key, ENT_QUOTES) ?>">

                <div class="ds-card__body">
                    <div class="ak-form-grid">

                        <div class="ds-field">
                            <label class="ds-label">Enable on renewal form</label>
                            <div class="ak-switchrow">
                                <label class="ds-switch">
                                    <input type="checkbox" name="enabled" value="1" <?= $cfg['enabled'] ? 'checked' : '' ?>>
                                </label>
                                <span><?= $cfg['enabled'] ? 'Enabled' : 'Disabled' ?></span>
                            </div>
                        </div>

                        <div class="ds-field">
                            <label class="ds-label" for="ak-env-<?= $key ?>">Environment</label>
                            <select class="ds-select" id="ak-env-<?= $key ?>" name="environment">
                                <option value="sandbox" <?= $cfg['environment'] === 'sandbox' ? 'selected' : '' ?>>Sandbox / Test</option>
                                <option value="live"    <?= $cfg['environment'] === 'live'    ? 'selected' : '' ?>>Live / Production</option>
                            </select>
                            <p class="ak-hint">Use Sandbox until you have completed a real test payment.</p>
                        </div>

                        <?php foreach ($gw['fields'] as $field => $def):
                            $resolved  = (string)($cfg['values'][$field] ?? '');
                            $hasStored = isset($saved[$field]) && (string)$saved[$field] !== '';
                            $isSecret  = !empty($def['secret']);
                            $id        = 'ak-' . $key . '-' . $field;
                        ?>
                        <div class="ds-field <?= $isSecret ? 'ak-span-2' : '' ?>">
                            <label class="ds-label" for="<?= $id ?>">
                                <?= htmlspecialchars($def['label']) ?>
                                <?php if (!empty($def['required'])): ?><span class="ds-req">*</span><?php endif; ?>
                            </label>
                            <?php if (($def['type'] ?? '') === 'select'): ?>
                                <select class="ds-select" id="<?= $id ?>"
                                        name="field[<?= htmlspecialchars($field, ENT_QUOTES) ?>]">
                                    <?php foreach (($def['options'] ?? []) as $val => $lbl): ?>
                                    <option value="<?= htmlspecialchars((string)$val, ENT_QUOTES) ?>"
                                        <?= $resolved === (string)$val ? 'selected' : '' ?>><?= htmlspecialchars($lbl) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            <?php elseif ($isSecret): ?>
                                <input class="ds-input" type="password" id="<?= $id ?>"
                                       name="field[<?= htmlspecialchars($field, ENT_QUOTES) ?>]"
                                       value="" autocomplete="new-password"
                                       placeholder="<?= $hasStored ? 'Saved — leave blank to keep' : htmlspecialchars($def['placeholder'] ?? '') ?>">
                                <?php if ($hasStored): ?>
                                    <span class="ak-saved"><i class="fa fa-lock"></i><?= htmlspecialchars(pg_mask((string)$saved[$field])) ?></span>
                                <?php elseif ($resolved !== ''): ?>
                                    <span class="ak-saved"><i class="fa fa-gear"></i>from environment variable</span>
                                <?php endif; ?>
                            <?php else: ?>
                                <input class="ds-input" type="text" id="<?= $id ?>"
                                       name="field[<?= htmlspecialchars($field, ENT_QUOTES) ?>]"
                                       value="<?= htmlspecialchars($resolved, ENT_QUOTES) ?>"
                                       autocomplete="off"
                                       placeholder="<?= htmlspecialchars($def['placeholder'] ?? '') ?>">
                            <?php endif; ?>
                            <p class="ak-hint"><?= htmlspecialchars($def['hint']) ?></p>
                        </div>
                        <?php endforeach; ?>

                    </div>

                    <p class="ak-meta">
                        <?php if ($stored[$key]['updated_at'] ?? null): ?>
                            Last updated <?= htmlspecialchars((string)$stored[$key]['updated_at']) ?>
                            <?php if ($stored[$key]['updated_by'] ?? null): ?>by <?= htmlspecialchars((string)$stored[$key]['updated_by']) ?><?php endif; ?>.
                        <?php else: ?>
                            Not configured yet.
                        <?php endif; ?>
                        <?php if (empty($gw['adapter'])): ?>
                            <br><strong>Keys only:</strong> credentials are stored safely, but the checkout
                            adapter for this provider is not installed yet, so it will not appear on the
                            renewal form until the integration is added.
                        <?php endif; ?>
                        <?php if ($gw['docs'] !== ''): ?>
                            <a href="<?= htmlspecialchars($gw['docs'], ENT_QUOTES) ?>" target="_blank" rel="noopener noreferrer">Gateway docs <i class="fa fa-arrow-up-right-from-square"></i></a>
                        <?php endif; ?>
                    </p>
                </div>

                <div class="ds-card__foot">
                    <div class="ak-foot">
                        <div class="ak-foot__actions">
                            <button type="submit" name="save_gateway" value="1" class="ds-btn ds-btn--primary ds-btn--sm">
                                <i class="fa fa-floppy-disk"></i> Save
                            </button>
                            <button type="submit" name="validate_gateway" value="1" class="ds-btn ds-btn--soft ds-btn--sm">
                                <i class="fa fa-circle-check"></i> Check
                            </button>
                        </div>
                        <button type="submit" name="clear_gateway" value="1" class="ds-btn ds-btn--danger-ghost ds-btn--sm"
                                onclick="return confirm('Remove every saved API key for <?= htmlspecialchars($gw['label'], ENT_QUOTES) ?> and disable it?');">
                            <i class="fa fa-trash-can"></i> Remove keys
                        </button>
                    </div>
                </div>
            </form>
        </section>
        <?php endforeach; ?>

        <!-- ============ Callback URLs ============ -->
        <section class="ds-card">
            <header class="ds-card__head">
                <div>
                    <h2 class="ds-card__title"><i class="fa fa-link" style="color:var(--ds-brand)"></i> Callback URLs</h2>
                    <p class="ds-card__sub">Paste these into your gateway's merchant dashboard</p>
                </div>
            </header>
            <div class="ds-card__body">
                <?php
                $rows = [
                    'Renewal success'   => $urls['renew_success'],
                    'Renewal failure'   => $urls['renew_failure'],
                    'Gateway return'    => $urls['renew_return'],
                    'eSewa legacy'      => $urls['esewa_success'],
                    'Khalti verify'     => $urls['khalti_verify'],
                ];
                foreach ($rows as $label => $url): ?>
                <div class="ak-urlrow">
                    <div style="min-width:0">
                        <span class="ak-url-label"><?= htmlspecialchars($label) ?></span>
                        <code id="url-<?= md5($label) ?>"><?= htmlspecialchars($url) ?></code>
                    </div>
                    <button type="button" class="ds-btn ds-btn--ghost ds-btn--sm"
                            onclick="akCopy('url-<?= md5($label) ?>', this)" title="Copy URL">
                        <i class="fa fa-copy"></i>
                    </button>
                </div>
                <?php endforeach; ?>
                <p class="ak-meta">
                    URLs are generated from the domain you are currently using. If customers renew
                    on a different portal domain, open this page from that domain and copy the URLs
                    shown there.
                    These are browser redirects used by the ePay / Khalti checkout flows.
                </p>
            </div>
        </section>

    </div>

</div>
</div>

<script>
function akCopy(id, btn) {
    var el = document.getElementById(id);
    if (!el) return;
    var text = el.textContent.trim();
    var done = function () {
        var old = btn.innerHTML;
        btn.innerHTML = '<i class="fa fa-check"></i>';
        setTimeout(function () { btn.innerHTML = old; }, 1400);
    };
    if (navigator.clipboard && navigator.clipboard.writeText) {
        navigator.clipboard.writeText(text).then(done, function () { akFallback(text, done); });
    } else {
        akFallback(text, done);
    }
}
function akFallback(text, done) {
    var t = document.createElement('textarea');
    t.value = text; t.style.position = 'fixed'; t.style.opacity = '0';
    document.body.appendChild(t); t.select();
    try { document.execCommand('copy'); done(); } catch (e) {}
    document.body.removeChild(t);
}
</script>
