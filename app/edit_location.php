<?php
include "config.php";
require_once __DIR__ . '/includes/csrf.php';
csrf_verify();

$id = $_GET['id'];

$query = $conn->query("SELECT latitude, longitude FROM customers WHERE id='$id'");
$row = $query->fetch_assoc();
?>

<form method="POST">
    <label>Latitude</label>
    <input type="text" name="latitude" value="<?php echo $row['latitude']; ?>" required>

    <label>Longitude</label>
    <input type="text" name="longitude" value="<?php echo $row['longitude']; ?>" required>

    <button type="submit" name="update">Update Location</button>
<?php echo csrf_field(); ?>
</form>

<?php
if(isset($_POST['update'])){
    $lat = $_POST['latitude'];
    $lng = $_POST['longitude'];

    $conn->query("UPDATE customers SET latitude='$lat', longitude='$lng' WHERE id='$id'");

    echo "Location Updated";
}
?>
