<?php
// Legacy endpoint — deletes now only happen through the CSRF-protected POST
// form in branches.php (which also refuses to remove a branch still in use).
include 'config.php';
include 'includes/auth.php';
require_once __DIR__ . '/includes/csrf.php';

requireDelete('branches');

$id = (int)($_GET['id'] ?? 0);
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    $id = (int)($_POST['id'] ?? $id);
}

header('Location: branches.php' . ($id > 0 ? '?edit=' . $id : ''));
exit;
