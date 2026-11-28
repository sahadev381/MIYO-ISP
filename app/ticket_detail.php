<?php
/**
 * ticket_detail.php — retired duplicate ticket page.
 *
 * This legacy file referenced columns that no longer exist (tickets.username,
 * tickets.description, ticket_replies.reply_text/admin) and could silently
 * render the wrong ticket. All links now go to the maintained detail page.
 */
include 'config.php';
include 'includes/auth.php';
requireView('tickets');

$id = (int)($_GET['id'] ?? 0);

if ($id <= 0 && isset($_GET['username']) && trim((string)$_GET['username']) !== '') {
    $username = trim((string)$_GET['username']);
    $stmt = $conn->prepare(
        'SELECT t.id FROM tickets t
           JOIN customers c ON c.id = t.customer_id
          WHERE c.username = ?
          ORDER BY t.id DESC LIMIT 1'
    );
    if ($stmt) {
        $stmt->bind_param('s', $username);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if ($row) $id = (int)$row['id'];
    }
}

header('Location: ' . ($id > 0 ? 'ticket_view.php?id=' . $id : 'tickets.php'));
exit;
