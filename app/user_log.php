<?php
require_once 'config.php';
require_once 'includes/auth.php';
requireView('logs');

$username = trim($_GET['user'] ?? '');
if (!$username) { header("Location: users.php"); exit; }

$u_safe = $conn->real_escape_string($username);

/* Fetch auth logs — join with radcheck to get stored MAC */
$logs = $conn->query("
    SELECT r.id, r.username, r.pass, r.reply, r.authdate, r.class
    FROM radpostauth r
    WHERE r.username = '$u_safe'
    ORDER BY r.authdate DESC
    LIMIT 50
")->fetch_all(MYSQLI_ASSOC);

/* Fetch customer MAC lock and expiry for context */
$cust = $conn->query("
    SELECT c.mac_address, c.expiry,
           rc.value AS locked_mac
    FROM customers c
    LEFT JOIN radcheck rc ON c.username=rc.username AND rc.attribute='Calling-Station-Id'
    WHERE c.username='$u_safe' LIMIT 1
")->fetch_assoc();

$locked_mac  = strtolower(str_replace(['-',':'],'', $cust['locked_mac'] ?? ''));
$expiry_date = $cust['expiry'] ?? '';

/*
 * Smart reason detector
 * radpostauth.pass contains:
 *   - The password attempt (for PPPoE auth failures)
 *   - The MAC address (for Calling-Station-Id checks)
 *   - Empty string
 */
function detect_reason($reply, $pass, $locked_mac, $expiry_date) {
    if ($reply === 'Access-Accept') return ['success', 'Logged in successfully', null];

    if ($reply !== 'Access-Reject') return ['unknown', 'Unknown result: '.$reply, null];

    /* Check if expired */
    if ($expiry_date && $expiry_date < date('Y-m-d')) {
        return ['expired', 'Account expired', null];
    }

    /* Check if pass looks like a MAC address */
    $pass_clean = strtolower(str_replace(['-',':','.'],'', $pass));
    if (preg_match('/^[0-9a-f]{12}$/', $pass_clean)) {
        /* It's a MAC address — compare to locked MAC */
        if ($locked_mac && $pass_clean !== $locked_mac) {
            return ['mac', 'MAC address mismatch', ['attempt' => $pass, 'locked' => $cust['locked_mac'] ?? '']];
        }
        return ['mac_unknown', 'MAC check failed', ['attempt' => $pass]];
    }

    /* Empty pass = no password sent */
    if ($pass === '' || $pass === null) {
        return ['no_pass', 'No password provided', null];
    }

    /* Otherwise it's a wrong password */
    return ['wrong_pass', 'Wrong password', null];
}

/* Format MAC with colons, highlighting differences */
function format_mac($mac) {
    $clean = strtoupper(str_replace(['-',':','.'], '', $mac));
    if (strlen($clean) !== 12) return htmlspecialchars($mac);
    return implode(':', str_split($clean, 2));
}

function highlight_mac_diff($attempt_mac, $locked_mac) {
    $a = strtoupper(str_replace(['-',':','.'], '', $attempt_mac));
    $l = strtoupper(str_replace(['-',':','.'], '', $locked_mac));
    $a_parts = str_split($a, 2);
    $l_parts = str_split($l, 2);
    $html = '';
    foreach ($a_parts as $i => $byte) {
        if ($i > 0) $html .= '<span style="color:#94a3b8;">:</span>';
        $match = isset($l_parts[$i]) && $l_parts[$i] === $byte;
        $html .= '<span style="font-weight:700;color:'.($match ? '#10b981' : '#ef4444').';'.($match ? '' : 'text-decoration:underline;').'">'.$byte.'</span>';
    }
    return $html;
}
?>
<style>
.ul-wrap { padding:2px; }
.ul-head { display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:10px;margin-bottom:14px; }
.ul-title { font-size:15px;font-weight:700;color:var(--text-primary);display:flex;align-items:center;gap:8px; }
.ul-count { font-size:11.5px;color:var(--text-muted);margin-top:2px; }

.ul-table-wrap { overflow-x:auto;border-radius:11px;border:1px solid var(--border-color);box-shadow:var(--shadow-sm); }
.ul-table { width:100%;border-collapse:collapse;font-size:12.5px; }
.ul-table th { padding:9px 13px;background-color:transparent;background-image:var(--ds-grad-table-head);color:var(--ds-brand-active);text-align:left;font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:.4px;white-space:nowrap; }
.ul-table td { padding:9px 13px;border-bottom:1px solid var(--border-color);vertical-align:middle; }
.ul-table tr:last-child td { border-bottom:none; }
.ul-table tr.row-success td { background:rgba(16,185,129,.03); }
.ul-table tr.row-fail    td { background:rgba(239,68,68,.03); }
.ul-table tr:hover td     { background:rgba(37,99,235,.04) !important; }

.ul-badge { display:inline-flex;align-items:center;gap:4px;padding:2px 9px;border-radius:20px;font-size:10.5px;font-weight:700;white-space:nowrap; }
.ub-success { background:#dcfce7;color:#16a34a; }
.ub-fail    { background:#fee2e2;color:#dc2626; }
.ub-mac     { background:#fee2e2;color:#dc2626; }
.ub-expired { background:#fef9c3;color:#92400e; }
.ub-unknown { background:#f1f5f9;color:#64748b; }

.ul-reason { display:inline-flex;align-items:center;gap:6px;font-size:12px; }
.ul-mac-box { margin-top:6px;padding:7px 10px;background:rgba(239,68,68,.07);border:1px solid rgba(239,68,68,.18);border-radius:7px;font-size:12px; }
.ul-mac-label { font-size:10px;font-weight:700;text-transform:uppercase;letter-spacing:.4px;color:var(--text-muted);margin-bottom:3px; }
.ul-mac-val { font-family:monospace;font-size:13px;letter-spacing:.5px; }

.ul-empty { text-align:center;padding:40px;color:var(--text-muted); }
.ul-empty i { font-size:36px;display:block;margin-bottom:10px;color:#cbd5e1; }
</style>

<div class="ul-wrap">
    <div class="ul-head">
        <div>
            <div class="ul-title">
                <i class="fa fa-list-check" style="color:#8b5cf6;"></i>
                PPPoE Authentication Log
            </div>
            <div class="ul-count"><?= count($logs) ?> recent attempts · <?= htmlspecialchars($username) ?></div>
        </div>
        <?php if ($expiry_date): ?>
        <div style="font-size:12px;color:<?= $expiry_date < date('Y-m-d') ? '#dc2626' : '#16a34a' ?>;font-weight:600;">
            <i class="fa fa-calendar" style="margin-right:4px;"></i>
            Expiry: <?= $expiry_date ?>
            <?= $expiry_date < date('Y-m-d') ? '<span style="background:#fee2e2;padding:1px 7px;border-radius:10px;margin-left:4px;">EXPIRED</span>' : '' ?>
        </div>
        <?php endif; ?>
    </div>

    <?php if (empty($logs)): ?>
    <div class="ul-empty">
        <i class="fa fa-list"></i>
        No authentication logs found for <strong><?= htmlspecialchars($username) ?></strong>
    </div>
    <?php else: ?>

    <div class="ul-table-wrap">
    <table class="ul-table">
        <thead><tr>
            <th>#</th>
            <th><i class="fa fa-clock"></i> Date &amp; Time</th>
            <th><i class="fa fa-circle-dot"></i> Status</th>
            <th><i class="fa fa-circle-info"></i> Reason</th>
            <th><i class="fa fa-key"></i> Auth Value</th>
        </tr></thead>
        <tbody>
        <?php
        $sn = 1;
        foreach ($logs as $row):
            [$type, $reason_text, $mac_data] = detect_reason(
                $row['reply'], $row['pass'], $locked_mac, $expiry_date
            );
            $success = ($type === 'success');
            $row_cls = $success ? 'row-success' : 'row-fail';

            /* Badge config per type */
            $badge = match($type) {
                'success'     => ['ub-success', 'fa-check-circle',      'Success'],
                'expired'     => ['ub-expired', 'fa-calendar-xmark',    'Expired'],
                'mac'         => ['ub-mac',     'fa-ethernet',           'MAC Mismatch'],
                'mac_unknown' => ['ub-mac',     'fa-ethernet',           'MAC Failed'],
                'wrong_pass'  => ['ub-fail',    'fa-circle-exclamation', 'Wrong Password'],
                'no_pass'     => ['ub-fail',    'fa-circle-minus',       'No Password'],
                default       => ['ub-unknown', 'fa-question',           'Unknown'],
            };
        ?>
        <tr class="<?= $row_cls ?>">
            <td style="color:var(--text-muted);font-size:11px;font-weight:700;"><?= $sn++ ?></td>
            <td style="white-space:nowrap;font-size:12px;">
                <?= date('d M Y', strtotime($row['authdate'])) ?>
                <div style="font-size:10.5px;color:var(--text-muted);"><?= date('H:i:s', strtotime($row['authdate'])) ?></div>
            </td>
            <td>
                <span class="ul-badge <?= $badge[0] ?>">
                    <i class="fa <?= $badge[1] ?>" style="font-size:9px;"></i>
                    <?= $badge[2] ?>
                </span>
            </td>
            <td>
                <span class="ul-reason">
                    <?php if ($type === 'success'): ?>
                    <i class="fa fa-check-circle" style="color:#16a34a;"></i>
                    <span style="color:#16a34a;font-weight:600;"><?= $reason_text ?></span>

                    <?php elseif ($type === 'expired'): ?>
                    <i class="fa fa-calendar-xmark" style="color:#f59e0b;"></i>
                    <span style="color:#f59e0b;font-weight:600;"><?= $reason_text ?></span>
                    <span style="font-size:10.5px;color:var(--text-muted);margin-left:4px;">since <?= $expiry_date ?></span>

                    <?php elseif ($type === 'wrong_pass'): ?>
                    <i class="fa fa-circle-exclamation" style="color:#ef4444;"></i>
                    <span style="color:#ef4444;font-weight:600;"><?= $reason_text ?></span>

                    <?php elseif ($type === 'no_pass'): ?>
                    <i class="fa fa-circle-minus" style="color:#f59e0b;"></i>
                    <span style="color:#f59e0b;font-weight:600;"><?= $reason_text ?></span>

                    <?php elseif (in_array($type, ['mac','mac_unknown'])): ?>
                    <i class="fa fa-ethernet" style="color:#ef4444;"></i>
                    <div>
                        <span style="color:#ef4444;font-weight:600;"><?= $reason_text ?></span>
                        <?php if ($type === 'mac' && $mac_data): ?>
                        <div class="ul-mac-box">
                            <div class="ul-mac-label">Attempted MAC</div>
                            <div class="ul-mac-val"><?= highlight_mac_diff($mac_data['attempt'], $mac_data['locked']) ?></div>
                            <div class="ul-mac-label" style="margin-top:5px;">Locked MAC</div>
                            <div class="ul-mac-val" style="font-family:monospace;color:#16a34a;font-weight:700;">
                                <?= htmlspecialchars(format_mac($mac_data['locked'])) ?>
                            </div>
                        </div>
                        <?php endif; ?>
                    </div>

                    <?php else: ?>
                    <i class="fa fa-question" style="color:#94a3b8;"></i>
                    <span style="color:var(--text-muted);"><?= htmlspecialchars($reason_text) ?></span>
                    <?php endif; ?>
                </span>
            </td>
            <td style="font-family:monospace;font-size:12px;color:var(--text-muted);">
                <?php if ($row['pass']): ?>
                <?= htmlspecialchars($row['pass']) ?>
                <?php else: ?>
                <span style="color:#cbd5e1;">—</span>
                <?php endif; ?>
            </td>
        </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    </div>
    <?php endif; ?>
</div>
