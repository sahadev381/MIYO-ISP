<?php
/**
 * restore_customer.php — restore one customers row from a mysqldump file,
 * preserving columns that legitimately changed after the dump (mac_address,
 * mac_lock).
 *
 *   php restore_customer.php <dump.sql> <username>           # dry run, show diff
 *   php restore_customer.php <dump.sql> <username> --apply   # write it
 */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit("CLI only\n"); }
require_once __DIR__ . '/../config.php';

$dump = $argv[1] ?? '';
$user = $argv[2] ?? '';
$apply = in_array('--apply', $argv, true);

if (!$dump || !$user || !is_file($dump)) {
    fwrite(STDERR, "usage: php restore_customer.php <dump.sql> <username> [--apply]\n");
    exit(1);
}

/** Split "a, b, c" into raw SQL tokens, respecting quotes and escapes. */
function split_tuples($s) {
    $out = []; $cur = ''; $depth = 0; $inStr = false; $esc = false;
    $len = strlen($s);
    for ($i = 0; $i < $len; $i++) {
        $ch = $s[$i];
        if ($inStr) {
            $cur .= $ch;
            if ($esc) { $esc = false; continue; }
            if ($ch === '\\') { $esc = true; continue; }
            if ($ch === "'") { $inStr = false; }
            continue;
        }
        if ($ch === "'") { $inStr = true; $cur .= $ch; continue; }
        if ($ch === '(') { $depth++; if ($depth === 1) { $cur = ''; continue; } }
        if ($ch === ')') {
            $depth--;
            if ($depth === 0) { $out[] = $cur; $cur = ''; continue; }
        }
        if ($depth > 0) { $cur .= $ch; }
    }
    return $out;
}

/** Split one tuple body into raw values, respecting quotes. */
function split_values($body) {
    $vals = []; $cur = ''; $inStr = false; $esc = false;
    $len = strlen($body);
    for ($i = 0; $i < $len; $i++) {
        $ch = $body[$i];
        if ($inStr) {
            $cur .= $ch;
            if ($esc) { $esc = false; continue; }
            if ($ch === '\\') { $esc = true; continue; }
            if ($ch === "'") { $inStr = false; }
            continue;
        }
        if ($ch === "'") { $inStr = true; $cur .= $ch; continue; }
        if ($ch === ',') { $vals[] = trim($cur); $cur = ''; continue; }
        $cur .= $ch;
    }
    $vals[] = trim($cur);
    return $vals;
}

/* ── locate the row in the dump ─────────────────────────────────────────── */
$fh = fopen($dump, 'r');
$found = null;
while (($line = fgets($fh)) !== false) {
    if (strncmp($line, 'INSERT INTO `customers` VALUES ', 30) !== 0) continue;
    $body = substr($line, 30);
    foreach (split_tuples($body) as $tuple) {
        $vals = split_values($tuple);
        if (isset($vals[0]) && trim($vals[0], "'") === $user) { $found = $vals; break 2; }
    }
}
fclose($fh);

if ($found === null) { fwrite(STDERR, "row for '$user' not found in dump\n"); exit(1); }

/* ── column order as stored in the table (= dump order) ─────────────────── */
$cols = [];
$r = $conn->query("SHOW COLUMNS FROM customers");
while ($c = $r->fetch_assoc()) $cols[] = $c['Field'];

if (count($cols) !== count($found)) {
    fwrite(STDERR, "column count mismatch: table=" . count($cols) . " dump=" . count($found) . "\n");
    exit(1);
}
$backup = array_combine($cols, $found);

/* ── current row ────────────────────────────────────────────────────────── */
$st = $conn->prepare("SELECT * FROM customers WHERE username=?");
$st->bind_param('s', $user);
$st->execute();
$current = $st->get_result()->fetch_assoc();
$st->close();
if (!$current) { fwrite(STDERR, "customer '$user' not found in DB\n"); exit(1); }

/* Never roll these back — they changed legitimately after the dump. */
$protect = ['username', 'mac_address', 'mac_lock', 'last_seen'];

$sets = []; $params = []; $types = ''; $diffs = [];
foreach ($backup as $col => $raw) {
    if (in_array($col, $protect, true)) continue;
    $val = ($raw === 'NULL') ? null : trim($raw, "'");
    if ($raw !== 'NULL' && str_starts_with($raw, "'")) {
        /* un-escape mysqldump quoting */
        $val = str_replace(["\\'", '\\\\'], ["'", '\\'], $val);
    }
    $cur = $current[$col];
    if ((string)$cur === (string)$val) continue;
    $diffs[] = sprintf("  %-16s %-32s -> %s", $col,
        $cur === null ? '(NULL)' : substr((string)$cur, 0, 32),
        $val === null ? '(NULL)' : substr((string)$val, 0, 32));
    $sets[] = "`$col`=?";
    $params[] = $val;
    $types .= 's';
}

if (!$diffs) { echo "No differences — nothing to restore.\n"; exit(0); }

echo "Differences for $user:\n" . implode("\n", $diffs) . "\n";
echo "\nProtected (kept as-is): " . implode(', ', $protect) . "\n";

if (!$apply) { echo "\nDry run. Re-run with --apply to restore.\n"; exit(0); }

$params[] = $user;
$types .= 's';
$sql = "UPDATE customers SET " . implode(', ', $sets) . " WHERE username=?";
$st = $conn->prepare($sql);
if ($st === false) { fwrite(STDERR, "prepare failed: " . $conn->error . "\n"); exit(1); }
$st->bind_param($types, ...$params);
if ($st->execute() === false) { fwrite(STDERR, "update failed: " . $st->error . "\n"); exit(1); }
echo "\nRestored " . count($sets) . " column(s); affected_rows=" . $st->affected_rows . "\n";
$st->close();
