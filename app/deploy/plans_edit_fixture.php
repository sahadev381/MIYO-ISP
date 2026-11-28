<?php
/**
 * plans_edit_fixture.php — throwaway plan used to prove the Edit modal saves.
 *   php plans_edit_fixture.php create
 *   php plans_edit_fixture.php id
 *   php plans_edit_fixture.php show <id>
 *   php plans_edit_fixture.php delete <id>
 */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit("CLI only\n"); }
require_once __DIR__ . '/../config.php';

$mode = $argv[1] ?? '';

if ($mode === 'create') {
    $conn->query("DELETE FROM plans WHERE name LIKE 'ZZ Fixture Plan%'");
    $st = $conn->prepare("INSERT INTO plans
        (name, speed, price, validity, fup_reset, price_1m, price_3m, price_6m, price_12m,
         fup1_limit, fup1_speed, fup2_limit, fup2_speed, fup3_limit, fup3_speed)
        VALUES ('ZZ Fixture Plan','10M/10M',500,30,'monthly',500,NULL,NULL,NULL,0,'',0,'',0,'')");
    if ($st === false) { fwrite(STDERR, "prepare failed: " . $conn->error . "\n"); exit(1); }
    if ($st->execute() === false) { fwrite(STDERR, "insert failed: " . $st->error . "\n"); exit(1); }
    echo "created id=" . $st->insert_id . "\n";
    $st->close();
    exit(0);
}

if ($mode === 'id') {
    $r = $conn->query("SELECT id FROM plans WHERE name LIKE 'ZZ Fixture Plan%' ORDER BY id DESC LIMIT 1");
    echo ($r && $row = $r->fetch_row()) ? $row[0] : '';
    exit(0);
}

if ($mode === 'delete') {
    $id = (int)($argv[2] ?? 0);
    $conn->query("DELETE FROM plans WHERE id=$id AND name LIKE 'ZZ%'");
    echo "deleted id=$id rows=" . $conn->affected_rows . "\n";
    exit(0);
}

if ($mode === 'show') {
    $id = (int)($argv[2] ?? 0);
    $r = $conn->query("SELECT id,name,speed,validity,price,price_1m,price_3m,price_6m,price_12m,
                              fup_reset,fup1_limit,fup1_speed,fup2_limit,fup3_limit
                       FROM plans WHERE id=$id");
    $row = $r ? $r->fetch_assoc() : null;
    if (!$row) { echo "NOT FOUND\n"; exit(1); }
    foreach ($row as $k => $v) printf("%-12s %s\n", $k, $v === null ? '(NULL)' : $v);
    exit(0);
}

fwrite(STDERR, "usage: create|id|show <id>|delete <id>\n");
