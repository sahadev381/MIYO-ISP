<?php
/**
 * module_settings.php — Settings → Modules
 *
 * System-wide on/off switches for whole product areas. Unlike Role Templates
 * (which grant one admin access to one area), these switches decide whether the
 * area exists for anybody at all — nav item, page access and dashboard tiles
 * all follow the flag.
 *
 * Deliberately reachable by every admin with the Settings permission, and
 * deliberately the only page that ignores the flags it manages. If it obeyed
 * them, switching a module off would be a one-way door.
 */

include 'config.php';
include 'includes/auth.php';
require_once __DIR__ . '/includes/csrf.php';
csrf_verify();
require_once __DIR__ . '/includes/modules.php';

$page_title = 'Modules';
$active     = 'settings';

requireView('settings');

/* Changing a global switch is a superadmin act; everyone else may look. */
$readonly = !isSuperAdmin();

$MODULES = isp_modules();

/* ── Flash ── */
$flash      = $_SESSION['mod_msg']      ?? '';
$flash_type = $_SESSION['mod_msg_type'] ?? 'success';
unset($_SESSION['mod_msg'], $_SESSION['mod_msg_type']);

/* ── Save ── */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && !$readonly) {

    $changed = [];

    if (isset($_POST['enable_all'])) {

        foreach (array_keys($MODULES) as $key) {
            if (!moduleEnabled($key)) {
                module_set($key, true);
                $changed[] = $MODULES[$key]['label'] . ' on';
            }
        }
        $msg = $changed
            ? 'Re-enabled: ' . implode(', ', $changed) . '.'
            : 'Every module was already enabled.';

    } else {

        foreach ($MODULES as $key => $mod) {
            $want = !empty($_POST['modules'][$key]);
            if ($want !== moduleEnabled($key)) {
                module_set($key, $want);
                $changed[] = $mod['label'] . ($want ? ' on' : ' off');
            }
        }
        $msg = $changed
            ? 'Saved — ' . implode(', ', $changed) . '.'
            : 'No changes — module states were already as shown.';
    }

    $_SESSION['mod_msg']      = $msg;
    $_SESSION['mod_msg_type'] = 'success';
    header('Location: module_settings.php');
    exit;
}

/* ── Current state ── */
$flags    = module_flags(true);
$off      = [];
foreach ($MODULES as $key => $mod) {
    if (!$flags[$key]) $off[] = $mod['label'];
}
$off_count = count($off);

include 'includes/header.php';
include 'includes/sidebar.php';
include 'includes/topbar.php';
?>

<style>

.ms-head {
    display:flex; align-items:flex-start; justify-content:space-between;
    flex-wrap:wrap; gap:14px; margin-bottom:20px;
}
.ms-title {
    margin:0; font-size:19px; color:var(--ds-ink);
    display:flex; align-items:center; gap:10px;
}
.ms-sub { margin:5px 0 0; font-size:12.5px; color:var(--ds-ink-3); line-height:1.55; }

.ms-alert {
    display:flex; align-items:flex-start; gap:11px;
    padding:13px 16px; border-radius:var(--ds-radius);
    margin-bottom:18px; font-size:13px; line-height:1.55;
    border:1px solid;
}
.ms-alert i { font-size:15px; margin-top:1px; flex-shrink:0; }
.ms-alert--ok   { background:color-mix(in srgb, var(--ds-success) 8%, transparent);  border-color:color-mix(in srgb, var(--ds-success) 28%, transparent); color:var(--ds-success); }
.ms-alert--warn { background:color-mix(in srgb, var(--ds-warning) 9%, transparent);  border-color:color-mix(in srgb, var(--ds-warning) 30%, transparent);  color:var(--ds-warning); }
.ms-alert--info { background:color-mix(in srgb, var(--ds-brand) 6%, transparent);   border-color:color-mix(in srgb, var(--ds-brand) 18%, transparent);  color:var(--ds-brand-active); }

.ms-grid {
    display:grid;
    grid-template-columns:repeat(2, minmax(0, 1fr));
    gap:14px; margin-bottom:18px;
}
@media (max-width: 900px) { .ms-grid { grid-template-columns:1fr; } }

.ms-card {
    background:var(--ds-surface);
    border:1px solid var(--ds-line);
    border-radius:var(--ds-radius-lg);
    padding:16px 18px;
    box-shadow:var(--ds-shadow-xs);
    display:flex; flex-direction:column; gap:12px;
    transition:border-color .16s var(--ds-ease), box-shadow .16s var(--ds-ease);
}
.ms-card:hover { border-color:var(--ds-line-strong); box-shadow:var(--ds-shadow-sm); }
.ms-card--off  { background:var(--ds-surface-2); border-style:dashed; }

.ms-card-top { display:flex; align-items:flex-start; gap:12px; }

.ms-chip {
    width:40px; height:40px; flex-shrink:0;
    border-radius:12px; display:flex; align-items:center; justify-content:center;
    font-size:16px;
}

.ms-card-title {
    font-size:14.5px; font-weight:700; color:var(--ds-ink);
    display:flex; align-items:center; gap:7px; margin:0 0 3px;
}
.ms-core {
    font-size:9.5px; font-weight:700; letter-spacing:.4px; text-transform:uppercase;
    padding:2px 6px; border-radius:5px;
    background:color-mix(in srgb, var(--ds-brand) 10%, transparent); color:var(--ds-brand-active); border:1px solid color-mix(in srgb, var(--ds-brand) 18%, transparent);
}
.ms-card-desc { font-size:12px; color:var(--ds-ink-2); line-height:1.55; margin:0; }

.ms-switch-row {
    display:flex; align-items:center; justify-content:space-between;
    flex-wrap:wrap; gap:8px;
    margin-top:auto;                 /* pin to the bottom so rows line up */
    padding-top:11px; border-top:1px solid var(--ds-line);
}
.ms-state { font-size:11.5px; font-weight:700; letter-spacing:.3px; text-transform:uppercase; }
.ms-state--on  { color:var(--ds-success); }
.ms-state--off { color:var(--ds-danger); }

.ms-pages { display:flex; flex-wrap:wrap; gap:5px; }
.ms-page {
    font-family:var(--ds-font-data);
    font-size:10.5px; padding:2px 7px; border-radius:5px;
    background:var(--ds-surface-3); color:var(--ds-ink-2);
    border:1px solid var(--ds-line);
}

.ms-footer {
    display:flex; align-items:center; gap:10px; flex-wrap:wrap;
    padding:15px 18px; border-radius:var(--ds-radius-lg);
    background:var(--ds-surface); border:1px solid var(--ds-line);
    box-shadow:var(--ds-shadow-xs);
}
.ms-note { font-size:11.5px; color:var(--ds-ink-3); display:flex; align-items:center; gap:6px; }

.ms-btn {
    display:inline-flex; align-items:center; gap:8px;
    padding:10px 20px; border-radius:var(--ds-radius-sm);
    font-size:13px; font-weight:700; cursor:pointer;
    font-family:inherit; border:1px solid transparent; text-decoration:none;
    transition:filter .15s var(--ds-ease), background .15s var(--ds-ease);
}
.ms-btn--primary { background:var(--ds-brand); color:var(--ds-brand-ink); border-color:var(--ds-brand); }
.ms-btn--primary:hover { filter:brightness(1.06); }
.ms-btn--ghost {
    background:var(--ds-surface); color:var(--ds-ink-2);
    border-color:var(--ds-line-strong);
}
.ms-btn--ghost:hover { background:var(--ds-surface-2); }
.ms-btn:disabled { opacity:.5; cursor:not-allowed; }

@media (max-width: 620px) {
    .ms-grid { grid-template-columns:1fr; }
    .ms-wrap { max-width:100%; }
}
</style>

<div class="main" role="main">
<div class="ms-wrap">

    <div class="ms-head">
        <div>
            <h2 class="ms-title"><i class="fa fa-cubes" style="color:var(--ds-brand);"></i> Modules</h2>
            <p class="ms-sub">
                Switch whole product areas on or off. A disabled module disappears from every
                sidebar and its pages stop responding — for every admin, including super admin.
            </p>
        </div>
        <div style="display:inline-flex;align-items:center;gap:7px;padding:6px 13px;border-radius:20px;
            font-size:12px;font-weight:600;
            <?= $off_count
                ? 'background:color-mix(in srgb, var(--ds-warning) 10%, transparent);border:1px solid color-mix(in srgb, var(--ds-warning) 28%, transparent);color:var(--ds-warning);'
                : 'background:color-mix(in srgb, var(--ds-success) 10%, transparent);border:1px solid color-mix(in srgb, var(--ds-success) 25%, transparent);color:var(--ds-success);' ?>">
            <i class="fa <?= $off_count ? 'fa-circle-exclamation' : 'fa-circle-check' ?>" style="font-size:11px;"></i>
            <?= $off_count
                ? $off_count . ' module' . ($off_count === 1 ? '' : 's') . ' disabled'
                : 'All modules enabled' ?>
        </div>
    </div>

    <?php if ($flash): ?>
    <div class="ms-alert ms-alert--ok">
        <i class="fa fa-check-circle"></i>
        <div><?= htmlspecialchars($flash) ?></div>
    </div>
    <?php endif; ?>

    <?php if ($off_count): ?>
    <div class="ms-alert ms-alert--warn">
        <i class="fa fa-triangle-exclamation"></i>
        <div>
            <strong>Currently off:</strong> <?= htmlspecialchars(implode(', ', $off)) ?>.
            Anyone opening those URLs gets a “module switched off” page. Nothing is deleted —
            customer records, cashdesk transactions and ACS devices are all still there and
            come back the moment you re-enable the module.
        </div>
    </div>
    <?php endif; ?>

    <?php if ($readonly): ?>
    <div class="ms-alert ms-alert--info">
        <i class="fa fa-lock"></i>
        <div>Only a <strong>super admin</strong> can change module visibility. You can review the
            current state below.</div>
    </div>
    <?php endif; ?>

    <form method="post" id="msForm">

    <div class="ms-grid">
        <?php foreach ($MODULES as $key => $mod):
            $on = !empty($flags[$key]); ?>
        <div class="ms-card<?= $on ? '' : ' ms-card--off' ?>" data-card="<?= htmlspecialchars($key) ?>">
            <div class="ms-card-top">
                <div class="ms-chip"
                     style="background:<?= htmlspecialchars($mod['color']) ?>18;
                            color:<?= htmlspecialchars($mod['color']) ?>;">
                    <i class="fa <?= htmlspecialchars($mod['icon']) ?>"></i>
                </div>
                <div style="min-width:0;">
                    <h3 class="ms-card-title">
                        <?= htmlspecialchars($mod['label']) ?>
                        <?php if (!empty($mod['core'])): ?><span class="ms-core">Core</span><?php endif; ?>
                    </h3>
                    <p class="ms-card-desc"><?= htmlspecialchars($mod['desc']) ?></p>
                </div>
            </div>

            <div class="ms-pages">
                <?php foreach ($mod['pages'] as $p): ?>
                <span class="ms-page"><?= htmlspecialchars($p) ?></span>
                <?php endforeach; ?>
            </div>

            <div class="ms-switch-row">
                <label class="ds-switch" style="<?= $readonly ? 'cursor:not-allowed;' : '' ?>">
                    <input type="checkbox"
                           name="modules[<?= htmlspecialchars($key) ?>]"
                           value="1"
                           data-ms-toggle="<?= htmlspecialchars($key) ?>"
                           <?= $on ? 'checked' : '' ?>
                           <?= $readonly ? 'disabled' : '' ?>>
                    <span class="ms-state <?= $on ? 'ms-state--on' : 'ms-state--off' ?>"
                          data-ms-state="<?= htmlspecialchars($key) ?>">
                        <?= $on ? 'Enabled' : 'Disabled' ?>
                    </span>
                </label>
                <?php if (!empty($mod['core'])): ?>
                <span style="font-size:11px;color:var(--ds-ink-3);">
                    <i class="fa fa-circle-info"></i> Needed for customer pages
                </span>
                <?php endif; ?>
            </div>
        </div>
        <?php endforeach; ?>
    </div>

    <?php if (!$readonly): ?>
    <div class="ms-footer">
        <button type="submit" name="save_modules" value="1" class="ms-btn ms-btn--primary">
            <i class="fa fa-floppy-disk"></i> Save module settings
        </button>
        <?php if ($off_count): ?>
        <button type="submit" name="enable_all" value="1" class="ms-btn ms-btn--ghost"
                onclick="return confirm('Re-enable every module?');">
            <i class="fa fa-rotate-left"></i> Enable all
        </button>
        <?php endif; ?>
        <span class="ms-note">
            <i class="fa fa-shield-halved" style="color:var(--ds-success);"></i>
            Takes effect immediately — no logout needed
        </span>
    </div>
    <?php endif; ?>

    <?php echo csrf_field(); ?>
    </form>

    <div class="ms-alert ms-alert--info" style="margin-top:18px;">
        <i class="fa fa-circle-info"></i>
        <div>
            <strong>Modules vs. Role Templates.</strong> Modules decide whether an area exists at all.
            Role Templates (<a href="roles.php" style="color:var(--ds-brand-active);font-weight:600;">Settings → Role Templates</a>)
            decide which admin may open it once it exists. Both must be on for someone to get in.
        </div>
    </div>

</div>
</div>

<script>
/* Keep the Enabled/Disabled pill and card styling in sync as switches are flipped,
   so the page tells the truth before the form is submitted. */
document.querySelectorAll('[data-ms-toggle]').forEach(function (input) {
    input.addEventListener('change', function () {
        var key   = input.dataset.msToggle;
        var label = document.querySelector('[data-ms-state="' + key + '"]');
        var card  = document.querySelector('[data-card="' + key + '"]');
        if (label) {
            label.textContent = input.checked ? 'Enabled' : 'Disabled';
            label.classList.toggle('ms-state--on',  input.checked);
            label.classList.toggle('ms-state--off', !input.checked);
        }
        if (card) card.classList.toggle('ms-card--off', !input.checked);
    });
});
</script>

<?php include 'includes/footer.php'; ?>
