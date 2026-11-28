<?php
include 'config.php';
include 'includes/auth.php';
require_once __DIR__ . '/includes/csrf.php';
csrf_verify();
requireView('admin_users');

$page_title = "Edit Admin";
$active = "admin";

/* =========================
   GET ADMIN DATA
========================= */
$id = (int)($_GET['id'] ?? 0);
$admin = $conn->query("SELECT * FROM admins WHERE id=$id")->fetch_assoc();
if (!$admin) die("Admin not found");

/* =========================
   FETCH BRANCHES
========================= */
$branches = $conn->query("SELECT * FROM branches WHERE status='active'");

/* =========================
   HANDLE FORM SUBMIT
========================= */
$msg = '';

if (isset($_POST['update'])) {
    requireEdit('admin_users');
    $username  = trim($_POST['username']);
    $role      = strtolower($_POST['role'] ?? 'support');
    $branch_id = $_POST['branch_id'] ?: null;

    // Validate ENUM role
    $allowed_roles = ['manager','support'];
    if (!in_array($role, $allowed_roles)) {
        die("Invalid role selected!");
    }

    /* ?? ADD CALL CENTER LOGIC HERE */
    $call_center_enabled = isset($_POST['call_center_enabled']) ? 1 : 0;
$sip_ext = trim($_POST['sip_ext'] ?? '');

/* validation */
if(!$call_center_enabled){
    $sip_ext = NULL;
}

if($call_center_enabled && empty($sip_ext)){
    die("SIP Extension required when Call Center is enabled");
}

/* FIX branch NULL issue */
$branch_id = $_POST['branch_id'] ?: null;

$stmt = $conn->prepare("
    UPDATE admins 
    SET username=?, role=?, branch_id=?, call_center_enabled=?, sip_ext=? 
    WHERE id=?
");

$stmt->bind_param(
    "ssissi",
    $username,
    $role,
    $branch_id,
    $call_center_enabled,
    $sip_ext,
    $id
);
    if ($stmt->execute()) {
        $msg = "Admin updated successfully!";
        // Refresh data
        $admin = $conn->query("SELECT * FROM admins WHERE id=$id")->fetch_assoc();
    } else {
        $msg = "Error: " . $stmt->error;
    }
}

/* =========================
   HANDLE PASSWORD CHANGE
========================= */
if (isset($_POST['change_password'])) {
    requireEdit('admin_users');
    $new_password = password_hash(trim($_POST['new_password']), PASSWORD_DEFAULT);
    $conn->query("UPDATE admins SET password='$new_password' WHERE id=$id");
    $msg = "Password changed successfully!";
}

include 'includes/header.php';
include 'includes/sidebar.php';
include 'includes/topbar.php';
?>

<div class="main" role="main">

<?php if($msg){ ?>
<div style="background:var(--ds-success);color:var(--ds-ink-inverse);padding:10px;border-radius:10px;margin-bottom:15px;">
    <?= htmlspecialchars($msg) ?>
</div>
<?php } ?>

<div class="table-box">
<form method="post">
<table>
<tr>
    <td>Username</td>
    <td><input class="input" name="username" value="<?= htmlspecialchars($admin['username']) ?>" required></td>
</tr>

<tr>
    <td>Role</td>
    <td>
        <select class="input" name="role" required>
            <?php
            $roles = ['superadmin','manager','support'];
            foreach ($roles as $r) {
                $sel = ($admin['role'] === $r) ? 'selected' : '';
                echo "<option value='$r' $sel>" . strtoupper($r) . "</option>";
            }
            ?>
        </select>
    </td>
</tr>

<tr>
    <td>Branch</td>
    <td>
        <select class="input" name="branch_id">
            <option value="">All</option>
            <?php while($b=$branches->fetch_assoc()) {
                $sel = ($admin['branch_id'] == $b['id']) ? 'selected' : '';
                echo "<option value='{$b['id']}' $sel>{$b['name']}</option>";
            } ?>
        </select>
    </td>
</tr>

<tr>
    <td>Enable Call Center</td>
    <td>
        <input type="checkbox" id="cc_enable" name="call_center_enabled" value="1"
        <?= !empty($admin['call_center_enabled']) ? 'checked' : '' ?>>
    </td>
</tr>

<tr id="sip_row" style="display:none;">
    <td>SIP Extension</td>
    <td>
        <input type="text" name="sip_ext" id="sip_ext"
        value="<?= $admin['sip_ext'] ?? '' ?>" placeholder="e.g. 1001">
    </td>
</tr>

<tr>
    <td></td>
    <td><button class="btn" name="update">
        <i class="fa fa-save"></i> Update Admin
    </button></td>
</tr>
</table>
<?php echo csrf_field(); ?>
</form>
</div>

<!-- Change Password Form -->
<div class="table-box" style="margin-top:20px;">
<h3>Change Password</h3>
<form method="post">
<table>
<tr>
    <td>New Password</td>
    <td><input class="input" type="password" name="new_password" required></td>
</tr>
<tr>
    <td></td>
    <td><button class="btn" name="change_password">
        <i class="fa fa-key"></i> Change Password
    </button></td>
</tr>
</table>
<?php echo csrf_field(); ?>
</form>
</div>

</div>

<?php include 'includes/footer.php'; ?>
<script>
function toggleSIPField(){
    let enabled = document.getElementById('cc_enable').checked;
    let sipRow = document.getElementById('sip_row');

    sipRow.style.display = enabled ? 'table-row' : 'none';
}

// run on page load
document.addEventListener("DOMContentLoaded", function(){
    toggleSIPField();
    document.getElementById('cc_enable').addEventListener('change', toggleSIPField);
});
</script>
