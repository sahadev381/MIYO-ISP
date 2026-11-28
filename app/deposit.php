<?php
include 'config.php';
include 'includes/auth.php';
require_once __DIR__ . '/includes/csrf.php';
csrf_verify();
header('Content-Type: application/json');

// Only superadmin can deposit
if ($_SESSION['role'] !== 'superadmin') {
    echo json_encode(['status'=>'error','message'=>'Access denied']);
    exit;
}

try {
    $adminId = (int)($_POST['admin_id'] ?? 0);
    $amount  = (float)($_POST['amount'] ?? 0);

    if ($adminId <= 0 || $amount <= 0) {
        throw new Exception('Invalid input');
    }

    // Start transaction
    $conn->begin_transaction();

    // Lock the admin row to prevent race conditions
    $stmt = $conn->prepare("SELECT balance FROM admins WHERE id=? FOR UPDATE");
    $stmt->bind_param("i", $adminId);
    $stmt->execute();
    $admin = $stmt->get_result()->fetch_assoc();
    if (!$admin) {
        $conn->rollback();
        throw new Exception('Admin not found');
    }

    // Calculate new balance
    $newBalance = $admin['balance'] + $amount;

    // Update balance
    $stmt = $conn->prepare("UPDATE admins SET balance=? WHERE id=?");
    $stmt->bind_param("di", $newBalance, $adminId);
    $stmt->execute();

    // Commit transaction
    $conn->commit();

    echo json_encode([
        'status' => 'success',
        'new_balance' => $newBalance
    ]);
    exit;

} catch (Exception $e) {
    if ($conn->errno) $conn->rollback();
    echo json_encode([
        'status' => 'error',
        'message' => $e->getMessage()
    ]);
    exit;
}
