<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/auth.php';

/* Was unauthenticated: anyone could trigger a mass expiry sweep. */
requireEdit('settings');

require_once __DIR__ . '/api/routeros_api.class.php';

$API = new RouterosAPI();
$API->debug = false;

try {

    // 1. Get users + calculate new status
    $result = $conn->query("
        SELECT username, expiry_status,
        (STR_TO_DATE(value, '%d %b %Y %H:%i:%s') < NOW()) AS new_status
        FROM radcheck
        WHERE attribute='Expiration'
    ");

    $changedUsers = [];

    while ($row = $result->fetch_assoc()) {

        $username = $row['username'];
        $old = (int)$row['expiry_status'];
        $new = $row['new_status'] ? 1 : 0;

        // If status changed (expired OR renewed)
        if ($old !== $new) {

            $changedUsers[] = $username;

            // Update DB
            $stmt = $conn->prepare("
                UPDATE radcheck
                SET expiry_status = ?
                WHERE username = ?
                AND attribute = 'Expiration'
            ");
            $stmt->bind_param("is", $new, $username);
            $stmt->execute();
        }
    }

    // If nothing changed ? stop
    if (empty($changedUsers)) {
        echo date('Y-m-d H:i:s') . " - No changes\n";
        exit;
    }

    // 2. Get active NAS
    $nasList = $conn->query("SELECT * FROM nas");

while ($nas = $nasList->fetch_assoc()) {

    if ($API->connect($nas['nasname'], $nas['api_user'], $nas['api_pass'], $nas['api_port'])) {

        foreach ($changedUsers as $username) {

            $API->write('/ppp/active/print', false);
            $API->write('?name=' . $username);
            $active = $API->read();

            if (!empty($active)) {

                echo date('Y-m-d H:i:s') . " - Disconnecting $username from {$nas['shortname']}\n";

                foreach ($active as $a) {
                    $API->write('/ppp/active/remove', false);
                    $API->write('=.id=' . $a['.id']);
                    $API->read();
                }
            }
        }

        $API->disconnect();
    }
}

    echo date('Y-m-d H:i:s') . " - Done\n";

} catch (Exception $e) {
    echo "Error: " . $e->getMessage() . "\n";
}
