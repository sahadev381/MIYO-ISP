<?php
/**
 * fup_test.php — FUP tier simulator (preview only, no writes).
 *
 * Rebuilt with the app's shared design-token UI. The old page emitted a second
 * <!DOCTYPE html>/<html>/<head>/<body> inside the already-rendered shell, had
 * an unclosed `body{` CSS rule, hardcoded dark-slate/blue colors that broke in
 * dark mode, and interpolated plan values into innerHTML without escaping.
 *
 * Tier resolution now mirrors includes/fup.php::fup_target() exactly: the
 * HIGHEST reached threshold wins (checked FUP3 -> FUP2 -> FUP1).
 */
include 'config.php';
include 'includes/auth.php';
requireView('fup');

$page_title = 'FUP Tester';
$active     = 'fup';

$plans = [];
$res = $conn->query("
    SELECT id, name, speed, validity, fup_reset,
           fup1_limit, fup1_speed, fup2_limit, fup2_speed, fup3_limit, fup3_speed
    FROM plans ORDER BY name
");
if ($res) {
    while ($r = $res->fetch_assoc()) {
        $plans[] = [
            'id'         => (int)$r['id'],
            'name'       => (string)($r['name'] ?? ''),
            'speed'      => (string)($r['speed'] ?? ''),
            'validity'   => (int)($r['validity'] ?? 30),
            'fup_reset'  => (string)(($r['fup_reset'] ?? 'monthly') ?: 'monthly'),
            'fup1_limit' => (float)($r['fup1_limit'] ?? 0),
            'fup1_speed' => (string)($r['fup1_speed'] ?? ''),
            'fup2_limit' => (float)($r['fup2_limit'] ?? 0),
            'fup2_speed' => (string)($r['fup2_speed'] ?? ''),
            'fup3_limit' => (float)($r['fup3_limit'] ?? 0),
            'fup3_speed' => (string)($r['fup3_speed'] ?? ''),
        ];
    }
}
/* HEX flags keep a plan name containing </script> from terminating the inline JS. */
$plans_json = json_encode($plans, JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_TAG | JSON_HEX_AMP);
if ($plans_json === false) $plans_json = '[]';

/* Preselect a plan with actual FUP tiers so the page is useful on first load. */
$default_id = 0;
foreach ($plans as $p) {
    if ($p['fup1_limit'] > 0 || $p['fup2_limit'] > 0 || $p['fup3_limit'] > 0) {
        $default_id = $p['id'];
        break;
    }
}
$fup_plan_count = 0;
foreach ($plans as $p) {
    if ($p['fup1_limit'] > 0 || $p['fup2_limit'] > 0 || $p['fup3_limit'] > 0) $fup_plan_count++;
}

include 'includes/header.php';
include 'includes/sidebar.php';
include 'includes/topbar.php';
?>
<style>
.ft-wrap { max-width:1180px; }

.ft-head { display:flex; justify-content:space-between; align-items:flex-start; gap:16px; flex-wrap:wrap; margin-bottom:20px; }
.ft-head h2 { margin:0; font-size:20px; color:var(--ds-ink); display:flex; align-items:center; gap:10px; }
.ft-head p  { margin:5px 0 0; font-size:12.5px; color:var(--ds-ink-3); max-width:640px; line-height:1.5; }
.ft-head-acts { display:flex; gap:8px; flex-wrap:wrap; }

.ft-note { display:flex; align-items:flex-start; gap:10px; padding:11px 15px; border-radius:10px;
    background:color-mix(in srgb, var(--ds-brand) 7%, transparent); border:1px solid color-mix(in srgb, var(--ds-brand) 18%, transparent);
    color:var(--ds-ink-2); font-size:12px; line-height:1.5; margin-bottom:18px; }
.ft-note i { color:var(--ds-brand); margin-top:2px; flex-shrink:0; }

.ft-grid { display:grid; grid-template-columns:1.04fr .96fr; gap:18px; align-items:start; }
@media (max-width:940px) { .ft-grid { grid-template-columns:1fr; } }

.ft-card { background:var(--ds-surface); border:1px solid var(--ds-line); border-radius:14px;
    box-shadow:var(--ds-shadow-sm); overflow:hidden; }
.ft-card + .ft-card { margin-top:18px; }
.ft-card-head { display:flex; align-items:center; gap:10px; padding:13px 18px;
    border-bottom:1px solid var(--ds-line);
    background:linear-gradient(90deg,color-mix(in srgb, var(--ds-brand) 6%, transparent),transparent); }
.ft-card-head h3 { margin:0; font-size:14px; font-weight:700; color:var(--ds-ink);
    display:flex; align-items:center; gap:9px; }
.ft-card-head .spacer { margin-left:auto; }
.ft-card-body { padding:18px; }

.ft-field { margin-bottom:20px; }
.ft-field:last-child { margin-bottom:0; }
.ft-label { display:block; font-size:10.5px; font-weight:800; text-transform:uppercase;
    letter-spacing:.55px; color:var(--ds-ink-3); margin-bottom:7px; }
.ft-select, .ft-input { width:100%; padding:10px 12px; border-radius:9px;
    border:1.5px solid var(--border-input,var(--ds-line));
    background:var(--ds-surface-2); color:var(--ds-ink); font-size:13px;
    font-family:inherit; box-sizing:border-box; }
.ft-select:focus, .ft-input:focus { outline:none; border-color:var(--ds-brand);
    box-shadow:0 0 0 3px color-mix(in srgb, var(--ds-brand) 13%, transparent); }
.ft-select:disabled, .ft-input:disabled { opacity:.55; cursor:not-allowed; }

.ft-usage-row { display:flex; gap:10px; align-items:center; }
.ft-usage-row .ft-input { width:120px; flex-shrink:0; text-align:right;
    font-variant-numeric:tabular-nums; font-weight:700; }
.ft-unit { font-size:12px; font-weight:700; color:var(--ds-ink-3); }
.ft-reset-btn { margin-left:auto; }

.ft-range { -webkit-appearance:none; appearance:none; width:100%; height:9px; border-radius:20px;
    background:var(--bg-table-row-alt,var(--ds-surface-2)); outline:none; margin:16px 0 0; cursor:pointer; }
.ft-range:disabled { opacity:.5; cursor:not-allowed; }
.ft-range::-webkit-slider-thumb { -webkit-appearance:none; appearance:none; width:20px; height:20px;
    border-radius:50%; background:var(--ds-surface); border:3px solid var(--ft-accent,var(--ds-brand));
    box-shadow:0 2px 6px color-mix(in srgb, var(--ds-ink) 25%, transparent); cursor:grab; }
.ft-range::-moz-range-thumb { width:15px; height:15px; border-radius:50%; background:var(--ds-surface);
    border:3px solid var(--ft-accent,var(--ds-brand)); box-shadow:0 2px 6px color-mix(in srgb, var(--ds-ink) 25%, transparent); cursor:grab; }
.ft-range:focus-visible::-webkit-slider-thumb { box-shadow:0 0 0 4px color-mix(in srgb, var(--ds-brand) 22%, transparent); }

.ft-ticks { position:relative; height:22px; margin-top:7px; }
.ft-tick { position:absolute; transform:translateX(-50%); font-size:10px; font-weight:700;
    color:var(--ds-ink-3); white-space:nowrap; }
.ft-tick::before { content:""; display:block; width:1px; height:6px; margin:0 auto 2px;
    background:var(--ds-line); }

.ft-chips { display:flex; gap:7px; flex-wrap:wrap; }
.ft-chip { padding:5px 11px; border-radius:20px; border:1.5px solid var(--ds-line);
    background:var(--ds-surface); color:var(--ds-ink-2); font-size:11px; font-weight:700;
    cursor:pointer; font-family:inherit; transition:.13s; }
.ft-chip:hover { border-color:var(--ds-brand); color:var(--ds-brand); }
.ft-chip.active { background:color-mix(in srgb, var(--ds-brand) 12%, transparent); border-color:color-mix(in srgb, var(--ds-brand) 35%, transparent); color:var(--ds-brand); }
.ft-chip:disabled { opacity:.45; cursor:not-allowed; }

/* ── Result panel ── */
.ft-result { text-align:center; padding:8px 0 2px; }
.ft-result-empty { padding:34px 12px; color:var(--ds-ink-3); font-size:13px; }
.ft-result-empty i { font-size:34px; display:block; margin-bottom:12px; color:var(--ds-line-strong); }
.ft-tier-pill { display:inline-flex; align-items:center; gap:6px; padding:4px 12px; border-radius:20px;
    font-size:11px; font-weight:800; letter-spacing:.4px; text-transform:uppercase; }
.ft-speed { font-size:34px; font-weight:800; line-height:1.15; margin:12px 0 2px;
    color:var(--ds-ink); font-variant-numeric:tabular-nums; word-break:break-word; }
.ft-speed-label { font-size:11px; font-weight:700; text-transform:uppercase; letter-spacing:.6px;
    color:var(--ds-ink-3); }
.ft-base { font-size:12px; color:var(--ds-ink-3); margin-top:10px; }
.ft-base s { color:var(--ds-ink-3); }
.ft-next { margin-top:14px; padding:10px 13px; border-radius:9px; font-size:12px;
    background:var(--bg-table-row-alt,color-mix(in srgb, var(--ds-ink-3) 8%, transparent)); color:var(--ds-ink-2);
    display:flex; align-items:center; justify-content:center; gap:7px; }

.ft-meta { display:flex; gap:10px; flex-wrap:wrap; padding:14px 18px; border-top:1px solid var(--ds-line);
    background:var(--bg-table-row-alt,color-mix(in srgb, var(--ds-ink-3) 5%, transparent)); }
.ft-meta-item { display:flex; align-items:center; gap:7px; font-size:11.5px; color:var(--ds-ink-2); }
.ft-meta-item b { color:var(--ds-ink); font-weight:700; }
.ft-badge { display:inline-flex; align-items:center; gap:5px; padding:3px 9px; border-radius:20px;
    font-size:10.5px; font-weight:700; background:color-mix(in srgb, var(--ds-violet) 10%, transparent); color:var(--ds-violet); }

/* ── Tier table ── */
.ft-table { width:100%; border-collapse:collapse; font-size:12.5px; }
.ft-table thead th { text-align:left; padding:10px 18px; font-size:10.5px; font-weight:800;
    text-transform:uppercase; letter-spacing:.55px; color:var(--ds-ink-3);
    background:var(--bg-table-header,var(--ds-table-stripe)); border-bottom:1px solid var(--ds-line);
    white-space:nowrap; }
.ft-table tbody td { padding:12px 18px; border-bottom:1px solid var(--ds-line);
    color:var(--ds-ink); vertical-align:middle; }
.ft-table tbody tr:last-child td { border-bottom:none; }
.ft-table tbody tr.ft-active { background:color-mix(in srgb, var(--ds-brand) 6%, transparent); }
.ft-table tbody tr.ft-active td:first-child { box-shadow:inset 3px 0 0 var(--ft-row-color,var(--ds-brand)); }
.ft-tier-name { display:flex; align-items:center; gap:9px; font-weight:700; }
.ft-dot { width:9px; height:9px; border-radius:50%; flex-shrink:0; }
.ft-limit { font-variant-numeric:tabular-nums; font-weight:700; }
.ft-speed-cell { font-weight:700; font-variant-numeric:tabular-nums; }
.ft-muted { color:var(--ds-ink-3); font-weight:500; }
.ft-status { display:inline-flex; align-items:center; gap:5px; padding:3px 9px; border-radius:20px;
    font-size:10.5px; font-weight:700; white-space:nowrap; }
.ft-st-active   { background:color-mix(in srgb, var(--ds-success) 12%, transparent); color:var(--ds-success); }
.ft-st-reached  { background:color-mix(in srgb, var(--ds-ink-3) 12%, transparent); color:var(--ds-ink-3); }
.ft-st-upcoming { background:color-mix(in srgb, var(--ds-brand) 10%, transparent); color:var(--ds-brand); }
.ft-empty-row td { text-align:center; padding:30px 18px; color:var(--ds-ink-3); }
.ft-foot { padding:12px 18px; border-top:1px solid var(--ds-line); font-size:11.5px;
    color:var(--ds-ink-3); line-height:1.55; }
</style>

<div class="main" role="main">
<div class="table-box ft-wrap">

    <div class="ft-head">
        <div>
            <h2><i class="fa fa-vial" style="color:var(--ds-success);"></i> FUP Tester</h2>
            <p>Preview how a plan's Fair Usage Policy changes a customer's speed as usage grows
               within the plan's reset period. Nothing here modifies customers or RADIUS.</p>
        </div>
        <div class="ft-head-acts">
            <a href="plans.php" class="btn btn-secondary" style="text-decoration:none;">
                <i class="fa fa-arrow-left"></i> Back to Plans
            </a>
            <a href="fup_status.php" class="btn btn-secondary" style="text-decoration:none;">
                <i class="fa fa-gauge-high"></i> Live FUP Status
            </a>
        </div>
    </div>

    <div class="ft-note">
        <i class="fa fa-circle-info"></i>
        <span><b><?= count($plans) ?> plans</b> loaded, <b><?= $fup_plan_count ?></b> with FUP tiers configured.
        Tier resolution matches <code>includes/fup.php :: fup_target()</code> — checked FUP3 &rarr; FUP2 &rarr; FUP1,
        so the highest reached tier wins. Usage is counted per the plan's <b>reset period</b>
        (daily / weekly / monthly).</span>
    </div>

    <div class="ft-grid">

        <!-- ── Simulator ── -->
        <div class="ft-card">
            <div class="ft-card-head">
                <h3><i class="fa fa-sliders" style="color:var(--ds-brand);"></i> Simulator</h3>
            </div>
            <div class="ft-card-body">
                <div class="ft-field">
                    <label class="ft-label" for="ftPlan">Plan</label>
                    <select id="ftPlan" class="ft-select">
                        <option value="">— Select a plan —</option>
                        <?php foreach ($plans as $p): ?>
                        <option value="<?= (int)$p['id'] ?>" <?= $p['id'] === $default_id ? 'selected' : '' ?>>
                            <?= htmlspecialchars($p['name']) ?> (<?= htmlspecialchars($p['speed']) ?>)
                        </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="ft-field">
                    <label class="ft-label" for="ftUsageNum">Usage this period</label>
                    <div class="ft-usage-row">
                        <input type="number" id="ftUsageNum" class="ft-input" min="0" step="0.1" value="0" disabled>
                        <span class="ft-unit">GB</span>
                        <button type="button" id="ftReset" class="ft-chip ft-reset-btn" disabled>
                            <i class="fa fa-rotate-left"></i> Reset to 0
                        </button>
                    </div>
                    <input type="range" id="ftUsageRange" class="ft-range" min="0" max="100" step="0.1" value="0" disabled
                           aria-label="Usage in gigabytes">
                    <div class="ft-ticks" id="ftTicks"></div>
                </div>

                <div class="ft-field">
                    <label class="ft-label">Jump to a threshold</label>
                    <div class="ft-chips" id="ftChips">
                        <span class="ft-muted" style="font-size:12px;">Select a plan first.</span>
                    </div>
                </div>
            </div>
        </div>

        <!-- ── Result ── -->
        <div class="ft-card">
            <div class="ft-card-head">
                <h3><i class="fa fa-bolt" style="color:var(--ds-success);"></i> Resulting Speed</h3>
            </div>
            <div class="ft-card-body">
                <div class="ft-result" id="ftResult">
                    <div class="ft-result-empty">
                        <i class="fa fa-gauge-high"></i>
                        Select a plan and move the usage slider to preview its speed.
                    </div>
                </div>
            </div>
            <div class="ft-meta" id="ftMeta"></div>
        </div>

    </div><!-- /ft-grid -->

    <!-- ── Tier breakdown ── -->
    <div class="ft-card" style="margin-top:18px;">
        <div class="ft-card-head">
            <h3><i class="fa fa-layer-group" style="color:var(--ds-violet);"></i> FUP Tiers</h3>
            <span class="spacer ft-muted" style="font-size:11.5px;" id="ftTierCaption">Select a plan</span>
        </div>
        <div style="overflow-x:auto;">
        <table class="ft-table">
            <thead>
                <tr>
                    <th style="width:28%;">Tier</th>
                    <th style="width:22%;">Threshold</th>
                    <th style="width:26%;">Speed</th>
                    <th>Status</th>
                </tr>
            </thead>
            <tbody id="ftTierBody">
                <tr class="ft-empty-row"><td colspan="4">Select a plan to see its FUP tiers.</td></tr>
            </tbody>
        </table>
        </div>
        <div class="ft-foot" id="ftFoot">
            Speeds are the <code>Mikrotik-Rate-Limit</code> values the FUP engine writes to RADIUS.
            A blank speed means that tier has no override configured.
        </div>
    </div>

</div><!-- /ft-wrap -->
</div><!-- /main -->

<script>
const FT_PLANS = <?= $plans_json ?>;
const FT_COLORS = { Normal:'#2563eb', FUP1:'#0891b2', FUP2:'#d97706', FUP3:'#dc2626' };

const $ = id => document.getElementById(id);
const esc = v => String(v === null || v === undefined ? '' : v).replace(/[&<>"']/g,
    c => ({ '&':'&amp;', '<':'&lt;', '>':'&gt;', '"':'&quot;', "'":'&#39;' }[c]));
const gb = v => (Math.round(Number(v) * 10) / 10).toString();

const planSel = $('ftPlan'), numEl = $('ftUsageNum'), rangeEl = $('ftUsageRange');
const resultEl = $('ftResult'), metaEl = $('ftMeta'), tierBody = $('ftTierBody');
const ticksEl = $('ftTicks'), chipsEl = $('ftChips'), captionEl = $('ftTierCaption');
const resetBtn = $('ftReset');

let plan = null, sliderMax = 100;

/** Configured tiers only, in ascending threshold order. */
function tiers(p) {
    const out = [{ key:'Normal', label:'Normal Speed', limit:0, speed:p.speed }];
    [['FUP1','fup1'], ['FUP2','fup2'], ['FUP3','fup3']].forEach(([key, pre]) => {
        const lim = Number(p[pre + '_limit'] || 0);
        if (lim > 0) out.push({ key, label:key.replace('FUP', 'FUP '), limit:lim, speed:p[pre + '_speed'] || '—' });
    });
    return out;
}

/** Build quick-jump controls once per selected plan.
 *  Rebuilding them on every render detaches the button between pointerdown
 *  and mouseup when the number field blurs, which swallows the click event. */
function buildChips() {
    if (!plan) {
        chipsEl.innerHTML = '<span class="ft-muted" style="font-size:12px;">Select a plan first.</span>';
        return;
    }
    const jumps = [{ label:'0 GB', value:0 }].concat(
        tiers(plan).slice(1).map(t => ({ label:t.key + ' · ' + gb(t.limit) + ' GB', value:t.limit }))
    );
    chipsEl.innerHTML = '';
    jumps.forEach(j => {
        const b = document.createElement('button');
        b.type = 'button';
        b.className = 'ft-chip';
        b.dataset.value = String(j.value);
        b.textContent = j.label;
        chipsEl.appendChild(b);
    });
}

chipsEl.addEventListener('click', e => {
    const b = e.target.closest ? e.target.closest('.ft-chip[data-value]') : null;
    if (b && chipsEl.contains(b)) setUsage(Number(b.dataset.value));
});

/** Mirrors includes/fup.php :: fup_target() — highest reached threshold wins. */
function resolve(p, usage, list) {
    let active = list[0];
    for (let i = list.length - 1; i >= 1; i--) {
        if (usage >= list[i].limit) { active = list[i]; break; }
    }
    return active;
}

function setUsage(v) {
    const n = Math.max(0, Math.min(Number(v) || 0, sliderMax));
    numEl.value = gb(n);
    rangeEl.value = n;
    render();
}

function render() {
    if (!plan) {
        resultEl.innerHTML = '<div class="ft-result-empty"><i class="fa fa-gauge-high"></i>'
            + 'Select a plan and move the usage slider to preview its speed.</div>';
        metaEl.innerHTML = '';
        tierBody.innerHTML = '<tr class="ft-empty-row"><td colspan="4">Select a plan to see its FUP tiers.</td></tr>';
        captionEl.textContent = 'Select a plan';
        return;
    }

    const usage = Number(rangeEl.value) || 0;
    const list  = tiers(plan);
    const cfg   = list.slice(1);
    const cur   = resolve(plan, usage, list);
    const color = FT_COLORS[cur.key] || '#2563eb';
    const pct   = Math.min(usage / sliderMax * 100, 100);

    /* Slider fill + thumb color (inline gradient beats ::-webkit-slider-runnable-track drift). */
    rangeEl.style.background = 'linear-gradient(90deg,' + color + ' 0%,' + color + ' ' + pct + '%,'
        + 'var(--bg-table-row-alt,#e9eef5) ' + pct + '%,var(--bg-table-row-alt,#e9eef5) 100%)';
    rangeEl.style.setProperty('--ft-accent', color);

    /* ---- Result panel ---- */
    const throttled = cur.key !== 'Normal';
    const upcoming  = cfg.find(t => usage < t.limit);
    let nextHtml;
    if (upcoming) {
        nextHtml = '<i class="fa fa-arrow-trend-up"></i> Next tier <b>' + esc(upcoming.label)
            + '</b> at ' + gb(upcoming.limit) + ' GB &middot; <b>' + gb(upcoming.limit - usage) + ' GB</b> to go';
    } else if (cfg.length) {
        nextHtml = '<i class="fa fa-flag-checkered"></i> Highest configured tier reached';
    } else {
        nextHtml = '<i class="fa fa-circle-info"></i> This plan has no FUP thresholds — speed never changes';
    }

    resultEl.innerHTML =
        '<span class="ft-tier-pill" style="background:' + color + '1f;color:' + color + ';">'
            + '<i class="fa fa-circle" style="font-size:7px;"></i>' + esc(cur.label) + '</span>'
        + '<div class="ft-speed" style="color:' + color + ';">' + esc(cur.speed || '—') + '</div>'
        + '<div class="ft-speed-label">Effective rate limit at ' + gb(usage) + ' GB</div>'
        + (throttled ? '<div class="ft-base">Base speed <s>' + esc(plan.speed) + '</s> &rarr; throttled</div>'
                     : '<div class="ft-base">Full plan speed, no throttling applied</div>')
        + '<div class="ft-next">' + nextHtml + '</div>';

    metaEl.innerHTML =
        '<span class="ft-meta-item"><i class="fa fa-tag" style="color:var(--ds-brand);"></i><b>' + esc(plan.name) + '</b></span>'
      + '<span class="ft-meta-item"><i class="fa fa-gauge-high" style="color:var(--ds-info);"></i>Base <b>' + esc(plan.speed) + '</b></span>'
      + '<span class="ft-meta-item"><i class="fa fa-rotate" style="color:var(--ds-violet);"></i><span class="ft-badge">'
      + esc(plan.fup_reset.charAt(0).toUpperCase() + plan.fup_reset.slice(1)) + ' reset</span></span>'
      + '<span class="ft-meta-item"><i class="fa fa-layer-group" style="color:var(--ds-violet);"></i><b>' + cfg.length + '</b> tier(s)</span>';

    /* ---- Threshold ticks ---- */
    ticksEl.innerHTML =
        '<span class="ft-tick" style="left:0;transform:none;">0</span>'
      + '<span class="ft-tick" style="left:100%;transform:translateX(-100%);">' + gb(sliderMax) + ' GB</span>';
    cfg.forEach(t => {
        const left = Math.min(t.limit / sliderMax * 100, 100);
        ticksEl.insertAdjacentHTML('beforeend',
            '<span class="ft-tick" style="left:' + left + '%;color:' + FT_COLORS[t.key] + ';">'
            + esc(t.key) + ' &middot; ' + gb(t.limit) + '</span>');
    });

    /* ---- Quick-jump chips: update state only, never replace the nodes ---- */
    chipsEl.querySelectorAll('.ft-chip[data-value]').forEach(b => {
        b.classList.toggle('active', Math.abs(usage - Number(b.dataset.value)) < 0.05);
    });

    /* ---- Tier table ---- */
    captionEl.textContent = plan.name + ' · ' + gb(usage) + ' GB used';
    const activeIdx = list.indexOf(cur);
    tierBody.innerHTML = list.map((t, i) => {
        const c = FT_COLORS[t.key] || '#2563eb';
        const isActive = i === activeIdx;
        let st = '<span class="ft-status ft-st-upcoming">Upcoming</span>';
        if (isActive)      st = '<span class="ft-status ft-st-active"><i class="fa fa-check"></i> Active now</span>';
        else if (i < activeIdx) st = '<span class="ft-status ft-st-reached">Passed</span>';
        return '<tr class="' + (isActive ? 'ft-active' : '') + '" style="--ft-row-color:' + c + ';">'
            + '<td><span class="ft-tier-name"><span class="ft-dot" style="background:' + c + ';"></span>'
            + esc(t.label) + '</span></td>'
            + '<td class="ft-limit">' + (i === 0 ? '<span class="ft-muted">Always</span>' : gb(t.limit) + ' GB') + '</td>'
            + '<td class="ft-speed-cell">' + esc(t.speed || '—') + '</td>'
            + '<td>' + st + '</td></tr>';
    }).join('');
}

function selectPlan(id) {
    plan = FT_PLANS.find(p => String(p.id) === String(id)) || null;
    const on = !!plan;
    [numEl, rangeEl, resetBtn].forEach(el => { el.disabled = !on; });

    if (!plan) {
        sliderMax = 100;
        rangeEl.value = 0; numEl.value = '0';
        rangeEl.style.background = '';
        ticksEl.innerHTML = '';
        buildChips();
        $('ftFoot').textContent = 'Speeds are the Mikrotik-Rate-Limit values the FUP engine writes to RADIUS. '
            + 'A blank speed means that tier has no override configured.';
        render();
        return;
    }

    const limits = [plan.fup1_limit, plan.fup2_limit, plan.fup3_limit].map(Number).filter(n => n > 0);
    const highest = limits.length ? Math.max.apply(null, limits) : 50;
    sliderMax = Math.max(20, Math.ceil(highest * 1.35 / 10) * 10);
    rangeEl.max = sliderMax;
    numEl.max = sliderMax;
    buildChips();
    setUsage(0);
}

planSel.addEventListener('change', e => selectPlan(e.target.value));
rangeEl.addEventListener('input', () => { numEl.value = gb(rangeEl.value); render(); });
numEl.addEventListener('input', () => {
    const v = Number(numEl.value);
    if (!Number.isFinite(v)) return;
    rangeEl.value = Math.max(0, Math.min(v, sliderMax));
    render();
});
numEl.addEventListener('change', () => setUsage(numEl.value));
resetBtn.addEventListener('click', () => setUsage(0));

selectPlan(planSel.value);
</script>

<?php include 'includes/footer.php'; ?>
