<?php
require_once '../dbconnect.php';

$item_name = 'Debug Item ' . rand(1000,9999);
$category = 'Food';
$quantity = 5;
$unit = 'pcs';
$expiry_date = null; // or '2026-12-31'
$minimum_stock = 2;

echo "<pre>Attempting INSERT into relief_goods...\n";

$stmt = $conn->prepare("INSERT INTO relief_goods (item_name, category, quantity, unit, expiry_date, minimum_stock, status) VALUES (?, ?, ?, ?, ?, ?, ?)");
if (!$stmt) {
    echo "Prepare failed: " . $conn->error . "\n";
    exit;
}

$status = ($quantity <= 0) ? 'Out of Stock' : (($quantity <= $minimum_stock) ? 'Low Stock' : 'Available');

// Bind parameters (expiry_date may be null)
$bind = $stmt->bind_param("ssissis", $item_name, $category, $quantity, $unit, $expiry_date, $minimum_stock, $status);
if (!$bind) {
    echo "bind_param failed: " . $stmt->error . "\n";
}

$exec = $stmt->execute();
if (!$exec) {
    echo "Execute failed: " . $stmt->error . "\n";
    echo "Conn error: " . $conn->error . "\n";
} else {
    echo "Execute success\n";
    echo "Affected rows: " . $stmt->affected_rows . "\n";
    echo "Insert ID: " . $stmt->insert_id . "\n";
}

// Show table columns
$cols = $conn->query("SHOW COLUMNS FROM relief_goods");
if ($cols) {
    echo "\nrelief_goods columns:\n";
    while ($r = $cols->fetch_assoc()) {
        echo $r['Field'] . " - " . $r['Type'] . "\n";
    }
}

// Count rows
$res = $conn->query("SELECT COUNT(*) as c FROM relief_goods");
if ($res) {
    echo "\nTotal items: " . $res->fetch_assoc()['c'] . "\n";
}

echo "</pre>";
?>