<?php
/* Legacy URL — editing a NAS device now happens in the popup on nas.php. */
include 'config.php';
include 'includes/auth.php';
require_once __DIR__ . '/includes/csrf.php';

requireEdit('nas');

$id = (int)($_GET['id'] ?? $_GET['edit'] ?? 0);
header('Location: nas.php' . ($id > 0 ? '?edit=' . $id : ''));
exit;
