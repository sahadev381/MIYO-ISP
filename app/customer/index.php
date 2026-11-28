<?php
/**
 * index.php — Customer portal entry point.
 *
 * Apache returns 403 for a bare /isp-system/customer/ request when there is
 * no DirectoryIndex file. This shim sends the visitor to the right place:
 *   - already logged in  -> dashboard.php
 *   - not logged in      -> login.php
 */
session_start();
if (isset($_SESSION['customer_id'])) {
    header('Location: dashboard.php');
} else {
    header('Location: login.php');
}
exit;
