<?php
require 'config.php';
require_once __DIR__ . '/includes/auth.php';

/* Had CSRF but no authentication or permission check. */
requireAction('ip_pool');

require_once __DIR__ . '/includes/csrf.php';
csrf_verify();

$username = $_POST['username'];


// =======================
// DELETE POOL
// =======================
if (isset($_POST['delete_pool'])) {

    $stmt = $conn->prepare("DELETE FROM radreply WHERE username=? AND attribute='Framed-Pool'");
    $stmt->bind_param("s", $username);
    $stmt->execute();
}


// =======================
// SAVE POOL
// =======================
if (isset($_POST['save_pool'])) {

    $pool = trim($_POST['pool']);

    if (!empty($pool)) {

        // check exists
        $stmt = $conn->prepare("SELECT * FROM radreply WHERE username=? AND attribute='Framed-Pool'");
        $stmt->bind_param("s", $username);
        $stmt->execute();
        $exists = $stmt->get_result()->num_rows > 0;

        if ($exists) {
            $stmt = $conn->prepare("UPDATE radreply SET value=? WHERE username=? AND attribute='Framed-Pool'");
            $stmt->bind_param("ss", $pool, $username);
            $stmt->execute();
        } else {
            $stmt = $conn->prepare("INSERT INTO radreply (username, attribute, op, value)
                                    VALUES (?, 'Framed-Pool', ':=', ?)");
            $stmt->bind_param("ss", $username, $pool);
            $stmt->execute();
        }
    }
}

// back to same user page
header("Location: user_view.php?user=" . urlencode($username));
exit;
?>
