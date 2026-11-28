<?php
/* Legacy URL — editing a splitter now happens in the popup on splitters.php. */
include 'config.php';
include 'includes/auth.php';
require_once __DIR__ . '/includes/csrf.php';

requireEdit('splitters');

$id = (int)($_GET['id'] ?? $_GET['edit'] ?? 0);
header('Location: splitters.php' . ($id > 0 ? '?edit=' . $id : ''));
exit;
