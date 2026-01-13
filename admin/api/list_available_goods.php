<?php
require_once __DIR__ . '/../session.php';
admin_require_login();
require_once __DIR__ . '/../../dbconnect.php';
require_once __DIR__ . '/../includes/inventory.php';
header('Content-Type: application/json');

$exclude = $_GET['exclude'] ?? '';
$excludeIds = array_filter(array_map('intval', explode(',', $exclude)));
$excludeSet = $excludeIds ? implode(',', $excludeIds) : '';

$sql = "SELECT id, item_name, inv_category, inv_subcategory, quantity, unit, unit_size, price_per_unit FROM relief_goods";
$sql .= " WHERE quantity > 0"; // only goods with stock
if ($excludeSet !== '') { $sql .= " AND id NOT IN ($excludeSet)"; }
$sql .= " ORDER BY item_name";

$rows = [];
if ($res = $conn->query($sql)) { while($r=$res->fetch_assoc()) $rows[]=$r; }

echo json_encode(['ok'=>true,'items'=>$rows]);
