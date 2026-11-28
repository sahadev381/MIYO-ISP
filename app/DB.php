<?php
/**
 * DB Helper Class — provides automatic branch filtering for multi-branch isolation.
 * Non-superadmin queries are automatically scoped to their branch_id.
 */

class DB {
    private $conn;

    public function __construct($conn) {
        $this->conn = $conn;
    }

    /**
     * Automatic SELECT with branch filtering.
     * @param string $sql  SQL query (may contain ? placeholders)
     * @param array $params  Bind parameters for placeholders
     * @return array  Result rows as associative array
     */
    public function select($sql, $params = []) {
        list($sql, $params) = $this->applyBranchFilter($sql, $params);

        $stmt = $this->conn->prepare($sql);
        if (!$stmt) {
            error_log("SQL Error: " . $this->conn->error . " - Query: " . $sql);
            die("Database error. Please contact administrator.");
        }

        if ($params) {
            $types = str_repeat('s', count($params));
            $stmt->bind_param($types, ...array_values($params));
        }

        $stmt->execute();
        $result = $stmt->get_result();
        return $result ? $result->fetch_all(MYSQLI_ASSOC) : [];
    }

    /**
     * Automatic INSERT with branch_id for non-superadmin.
     */
    public function insert($table, $data) {
        if (!isSuperAdmin()) {
            $data['branch_id'] = $_SESSION['branch_id'];
        }

        $columns = implode(", ", array_keys($data));
        $placeholders = implode(", ", array_fill(0, count($data), "?"));
        $sql = "INSERT INTO $table ($columns) VALUES ($placeholders)";

        $stmt = $this->conn->prepare($sql);
        if (!$stmt) {
            error_log("SQL Error: " . $this->conn->error . " - Query: " . $sql);
            die("Database error. Please contact administrator.");
        }

        $types = str_repeat('s', count($data));
        $stmt->bind_param($types, ...array_values($data));
        $stmt->execute();

        return $this->conn->insert_id;
    }

    /**
     * Automatic UPDATE with branch_id restriction for non-superadmin.
     */
    public function update($table, $data, $where, $whereParams = []) {
        $set = [];
        foreach ($data as $col => $val) $set[] = "$col = ?";
        $sql = "UPDATE $table SET " . implode(", ", $set) . " WHERE $where";

        if (!isSuperAdmin()) {
            $sql .= " AND branch_id = ?";
            $whereParams[] = $_SESSION['branch_id'];
        }

        $stmt = $this->conn->prepare($sql);
        if (!$stmt) {
            error_log("SQL Error: " . $this->conn->error . " - Query: " . $sql);
            die("Database error. Please contact administrator.");
        }

        $types = str_repeat('s', count($data) + count($whereParams));
        $stmt->bind_param($types, ...array_merge(array_values($data), $whereParams));
        return $stmt->execute();
    }

    /**
     * Automatic DELETE with branch_id restriction for non-superadmin.
     */
    public function delete($table, $where, $params = []) {
        $sql = "DELETE FROM $table WHERE $where";

        if (!isSuperAdmin()) {
            $sql .= " AND branch_id = ?";
            $params[] = $_SESSION['branch_id'];
        }

        $stmt = $this->conn->prepare($sql);
        if (!$stmt) {
            error_log("SQL Error: " . $this->conn->error . " - Query: " . $sql);
            die("Database error. Please contact administrator.");
        }

        if ($params) {
            $types = str_repeat('s', count($params));
            $stmt->bind_param($types, ...$params);
        }

        return $stmt->execute();
    }

    /**
     * Internal branch filter for SELECT queries.
     * Safely appends branch_id condition using regex word boundary matching.
     * Handles existing WHERE clauses properly.
     */
    private function applyBranchFilter($sql, $params) {
        if (!isSuperAdmin()) {
            $branch_id = $_SESSION['branch_id'] ?? null;
            if ($branch_id === null) {
                return [$sql, $params];
            }

            // Use regex with word boundaries for reliable WHERE detection
            if (preg_match('/\bWHERE\b/i', $sql)) {
                $sql .= " AND branch_id = ?";
            } else {
                $sql .= " WHERE branch_id = ?";
            }
            $params[] = $branch_id;
        }
        return [$sql, $params];
    }
}
