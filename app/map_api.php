<?php

include 'config.php';
include 'includes/auth.php';
requireView('map');

header('Content-Type: application/json');

$action = $_GET['action'] ?? '';

if ($action == 'add_node') {
    $name = $_POST['name'];
    $type = $_POST['type'];
    $lat = $_POST['lat'];
    $lng = $_POST['lng'];
    $capacity = $_POST['capacity'] ?? 0;
    $metadata = $_POST['metadata'] ?? '{}';
    
    $stmt = $conn->prepare("INSERT INTO ftth_nodes (name, type, lat, lng, capacity, metadata) VALUES (?, ?, ?, ?, ?, ?)");
    $stmt->bind_param("ssddis", $name, $type, $lat, $lng, $capacity, $metadata);
    if($stmt->execute()) {
        $node_id = $conn->insert_id;
        if ($capacity > 0) {
            for ($i = 1; $i <= $capacity; $i++) {
                $conn->query("INSERT INTO port_assignments (node_id, port_number) VALUES ($node_id, $i)");
            }
        }
        echo json_encode(['status' => 'success', 'id' => $node_id]);
    }
}

if ($action == 'update_port') {
    $node_id = $_POST['node_id'];
    $port_no = $_POST['port_number'];
    $user    = $_POST['username'] ?? '';
    $linked_node = !empty($_POST['linked_node_id']) ? $_POST['linked_node_id'] : null;
    $in_color = $_POST['in_color'] ?? null;
    $out_color = $_POST['out_color'] ?? null;
    $port_name = $_POST['port_name'] ?? null;
    
    $status = (!empty($user) || !empty($linked_node)) ? 'occupied' : 'empty';
    
    $stmt = $conn->prepare("UPDATE port_assignments SET customer_username = ?, linked_node_id = ?, in_color = ?, out_color = ?, port_name = ?, status = ? WHERE node_id = ? AND port_number = ?");
    $stmt->bind_param("sissssii", $user, $linked_node, $in_color, $out_color, $port_name, $status, $node_id, $port_no);
    $stmt->execute();
    echo json_encode(['status' => 'success']);
}

if ($action == 'get_node_details') {
    $id = $_GET['id'];
    $node = $conn->query("SELECT * FROM ftth_nodes WHERE id = $id")->fetch_assoc();
    $ports = $conn->query("
        SELECT p.*, n.name as linked_node_name 
        FROM port_assignments p 
        LEFT JOIN ftth_nodes n ON p.linked_node_id = n.id 
        WHERE p.node_id = $id
    ")->fetch_all(MYSQLI_ASSOC);
    echo json_encode(['node' => $node, 'ports' => $ports]);
}

if ($action == 'get_data') {
    $nodes1 = $conn->query("SELECT * FROM ftth_nodes")->fetch_all(MYSQLI_ASSOC);

$nodes2 = $conn->query("
    SELECT 
        id,
        name,
        'OLT' AS type,
        latitude AS lat,
        longitude AS lng
    FROM olts
    WHERE latitude IS NOT NULL AND longitude IS NOT NULL
")->fetch_all(MYSQLI_ASSOC);

$nodes = array_merge($nodes1, $nodes2);
    $routes = $conn->query("SELECT * FROM fiber_routes")->fetch_all(MYSQLI_ASSOC);
    $customers = $conn->query("SELECT username, full_name, latitude AS lat, longitude AS lng, status, blocked, expiry 
FROM customers 
WHERE latitude IS NOT NULL AND longitude IS NOT NULL")->fetch_all(MYSQLI_ASSOC);
    echo json_encode(['nodes' => $nodes, 'routes' => $routes, 'customers' => $customers]);
}

if ($action == 'update_node_pos') {
    $id = $_POST['id']; $lat = $_POST['lat']; $lng = $_POST['lng'];
    $stmt = $conn->prepare("UPDATE ftth_nodes SET lat = ?, lng = ? WHERE id = ?");
    $stmt->bind_param("ddi", $lat, $lng, $id); $stmt->execute();
    echo json_encode(['status' => 'success']);
}

if ($action == 'update_node_data') {
    $id = $_POST['id']; $name = $_POST['name']; $capacity = $_POST['capacity']; $metadata = $_POST['metadata'];
    $stmt = $conn->prepare("UPDATE ftth_nodes SET name = ?, capacity = ?, metadata = ? WHERE id = ?");
    $stmt->bind_param("sisi", $name, $capacity, $metadata, $id); $stmt->execute();
    echo json_encode(['status' => 'success']);
}

if ($action == 'delete_node') {
    $id = $_POST['id']; $conn->query("DELETE FROM ftth_nodes WHERE id = $id"); echo json_encode(['status' => 'success']);
}

if ($action == 'save_route') {
    $name = $_POST['name']; $path = $_POST['path'];
    $stmt = $conn->prepare("INSERT INTO fiber_routes (name, path_data) VALUES (?, ?)");
    $stmt->bind_param("ss", $name, $path); $stmt->execute();
    echo json_encode(['status' => 'success']);
}
?>
