<?php
include 'config.php';
include 'includes/auth.php';
require_once __DIR__ . '/includes/csrf.php';
csrf_verify();
header('Content-Type: application/json');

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

    $conn->begin_transaction();

    // Lock admin row
    $stmt = $conn->prepare("SELECT balance FROM admins WHERE id=? FOR UPDATE");
    $stmt->bind_param("i",$adminId);
    $stmt->execute();
    $admin = $stmt->get_result()->fetch_assoc();
    if(!$admin) throw new Exception('Admin not found');

    if($amount > $admin['balance']){
        throw new Exception('Cannot deduct more than current balance');
    }

    $newBalance = $admin['balance'] - $amount;

    // Update balance
    $stmt = $conn->prepare("UPDATE admins SET balance=? WHERE id=?");
    $stmt->bind_param("di",$newBalance,$adminId);
    $stmt->execute();

    $conn->commit();

    echo json_encode(['status'=>'success','new_balance'=>$newBalance]);
    exit;

} catch(Exception $e){
    if($conn->errno) $conn->rollback();
    echo json_encode(['status'=>'error','message'=>$e->getMessage()]);
    exit;
}
