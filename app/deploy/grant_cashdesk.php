<?php
/** grant_cashdesk.php — give a test admin the cashdesk permission + float. CLI only. */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit("CLI only\n"); }
require_once dirname(__DIR__) . '/config.php';

$name = $argv[1] ?? 'renewtest';
$bal  = (float)($argv[2] ?? 100000);

$st = $conn->prepare("UPDATE admins SET permissions = ?, balance = ? WHERE username = ?");
$perms = json_encode(['cashdesk' => true]);
$st->bind_param('sds', $perms, $bal, $name);
$st->execute();
printf("updated %d row(s): %s permissions=%s balance=%s\n", $st->affected_rows, $name, $perms, number_format($bal));
$st->close();
