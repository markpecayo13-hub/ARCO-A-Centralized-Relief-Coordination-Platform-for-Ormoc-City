<?php
require_once __DIR__ . '/../includes/session.php';
liga_require_login();
require_once __DIR__ . '/../includes/puroks.php';
require_once __DIR__ . '/../../dbconnect.php';
header('Content-Type: application/json');
$barangay = get_liga_barangay_name();
if ($barangay === '') { echo json_encode(['ok'=>false,'error'=>'Barangay not resolved']); exit; }
$conn->query("CREATE TABLE IF NOT EXISTS barangay_boundaries (\n  id INT AUTO_INCREMENT PRIMARY KEY,\n  barangay_name VARCHAR(150) NOT NULL UNIQUE,\n  geojson MEDIUMTEXT NULL,\n  updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,\n  INDEX idx_barangay_name (barangay_name)\n) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");
$geojson = trim($_POST['geojson'] ?? '');
if ($geojson === '') { echo json_encode(['ok'=>false,'error'=>'No geojson provided']); exit; }
// Basic validation of JSON shape
$decoded = json_decode($geojson,true);
if (!$decoded) { echo json_encode(['ok'=>false,'error'=>'Invalid JSON']); exit; }
$exists = false;
if ($st = $conn->prepare("SELECT id FROM barangay_boundaries WHERE barangay_name=? LIMIT 1")) {
  $st->bind_param('s',$barangay); $st->execute(); $res=$st->get_result(); $exists = (bool)$res->fetch_assoc(); $st->close();
}
if ($exists) {
  if ($st = $conn->prepare("UPDATE barangay_boundaries SET geojson=? WHERE barangay_name=?")) {
    $st->bind_param('ss',$geojson,$barangay); if(!$st->execute()){ $err=$conn->error; $st->close(); echo json_encode(['ok'=>false,'error'=>$err]); exit; } $st->close();
  } else { echo json_encode(['ok'=>false,'error'=>'Update prepare failed']); exit; }
  echo json_encode(['ok'=>true,'mode'=>'updated']);
} else {
  if ($st = $conn->prepare("INSERT INTO barangay_boundaries (barangay_name,geojson) VALUES (?,?)")) {
    $st->bind_param('ss',$barangay,$geojson); if(!$st->execute()){ $err=$conn->error; $st->close(); echo json_encode(['ok'=>false,'error'=>$err]); exit; } $st->close();
  } else { echo json_encode(['ok'=>false,'error'=>'Insert prepare failed']); exit; }
  echo json_encode(['ok'=>true,'mode'=>'created']);
}
