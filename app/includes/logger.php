<?php
class Logger {

    private static $db;

    public static function setDB($conn) {
        self::$db = $conn;
    }

    /** Auth event (login / logout / failed) */
    public static function auth($userId, $username, $event, $status) {
        if (!self::$db) return;
        try {
            $ip     = $_SERVER['REMOTE_ADDR']     ?? '';
            $device = $_SERVER['HTTP_USER_AGENT'] ?? '';
            $stmt   = self::$db->prepare(
                "INSERT INTO auth_logs (user_id,username,event,status,ip_address,device) VALUES (?,?,?,?,?,?)"
            );
            if (!$stmt) return;
            $stmt->bind_param("isssss", $userId, $username, $event, $status, $ip, $device);
            $stmt->execute();
            $stmt->close();
        } catch (\Throwable $e) { /* never crash the page */ }
    }

    /**
     * Activity log — records any admin action.
     *
     * @param int    $userId      Admin user_id
     * @param string $username    Admin username
     * @param string $module      Customer | Invoice | Plan | NAS | Admin | Auth …
     * @param string $action      CREATE | UPDATE | DELETE | RENEW | GRACE | STATUS | REBOOT | WIFI …
     * @param string $recordId    Target identifier — username, plan name, any string (VARCHAR in DB)
     * @param string $description Human-readable summary
     * @param array  $oldData     Optional before-values
     * @param array  $newData     Optional after-values
     */
    public static function activity(
        $userId, $username, $module, $action, $recordId, $description,
        $oldData = [], $newData = []
    ) {
        if (!self::$db) return;
        try {
            $ip       = $_SERVER['REMOTE_ADDR']     ?? '';
            $device   = $_SERVER['HTTP_USER_AGENT'] ?? '';
            $old_json = $oldData ? json_encode($oldData) : null;
            $new_json = $newData ? json_encode($newData) : null;

            /* record_id is VARCHAR(100) after running fix_record_id.sql */
            $recordId = (string)$recordId;

            $stmt = self::$db->prepare("
                INSERT INTO activity_logs
                    (user_id, username, module, action, record_id, description,
                     old_data, new_data, ip_address, user_agent)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ");
            if (!$stmt) return;

            $stmt->bind_param(
                "isssssssss",
                $userId, $username, $module, $action, $recordId,
                $description, $old_json, $new_json, $ip, $device
            );
            $stmt->execute();
            $stmt->close();
        } catch (\Throwable $e) {
            /* A log failure must NEVER crash the actual page. Silently swallow. */
        }
    }

    /**
     * Shortcut — reads session automatically.
     * Usage: Logger::log('Customer', 'UPDATE', $username, 'Phone changed');
     */
    public static function log($module, $action, $recordId, $description, $old = [], $new = []) {
        self::activity(
            $_SESSION['user_id']  ?? 0,
            $_SESSION['username'] ?? 'system',
            $module, $action, (string)$recordId, $description, $old, $new
        );
    }

    /** System-level log */
    public static function system($level, $service, $message) {
        if (!self::$db) return;
        try {
            $stmt = self::$db->prepare("INSERT INTO system_logs (level,service,message) VALUES (?,?,?)");
            if (!$stmt) return;
            $stmt->bind_param("sss", $level, $service, $message);
            $stmt->execute();
            $stmt->close();
        } catch (\Throwable $e) {}
    }
}
