<?php
require_once __DIR__ . '/../includes/session.php';
liga_require_login();
require_once __DIR__ . '/../../dbconnect.php';
header('Content-Type: application/json');
$barangay = $_SESSION['brgyliga_barangay_name'] ?? '';
if ($barangay === '') {
  // Fallback resolve via username
  $username = $_SESSION['brgyliga_username'] ?? '';
  if ($username !== '' && $conn->query("SHOW TABLES LIKE 'brgyliga'")) {
    if ($st = $conn->prepare("SELECT barangay_name FROM brgyliga WHERE username=? LIMIT 1")) {
      $st->bind_param('s',$username); $st->execute(); $res=$st->get_result(); if ($r=$res->fetch_assoc()) $barangay = (string)$r['barangay_name']; $st->close();
    }
  }
}
if ($barangay === '') { echo json_encode(['ok'=>false,'error'=>'Barangay not resolved']); exit; }
$conn->query("CREATE TABLE IF NOT EXISTS barangay_boundaries (\n  id INT AUTO_INCREMENT PRIMARY KEY,\n  barangay_name VARCHAR(150) NOT NULL UNIQUE,\n  geojson MEDIUMTEXT NULL,\n  updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,\n  INDEX idx_barangay_name (barangay_name)\n) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");
$geo = null;
if ($st = $conn->prepare("SELECT geojson FROM barangay_boundaries WHERE barangay_name=? LIMIT 1")) {
  $st->bind_param('s',$barangay); $st->execute(); $st->bind_result($geo); $st->fetch(); $st->close();
}
echo json_encode(['ok'=>true,'barangay'=>$barangay,'geojson'=>$geo]);
