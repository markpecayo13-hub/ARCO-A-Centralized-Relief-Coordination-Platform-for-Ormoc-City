<?php
require_once __DIR__ . '/../session.php';
admin_require_login();
require_once __DIR__ . '/../../dbconnect.php';
header('Content-Type: application/json');

$barangay = trim($_GET['barangay'] ?? '');
if ($barangay === '') { echo json_encode(['ok'=>false,'error'=>'Missing barangay']); exit; }

$rows = [];
// Heuristic: extract 'Purok X' prefix in address for residents of this barangay
if ($st = $conn->prepare("SELECT address FROM residents WHERE barangay = ? AND address IS NOT NULL AND address <> ''")) {
  $st->bind_param('s', $barangay);
  if ($st->execute()) {
    $res = $st->get_result();
    $counts = [];
    while ($r = $res->fetch_assoc()) {
      $addr = $r['address'];
      if (preg_match('/(Purok\s+[A-Za-z0-9\-]+)/i', $addr, $m)) {
        $pk = trim($m[1]);
        $counts[$pk] = ($counts[$pk] ?? 0) + 1;
      }
    }
    foreach ($counts as $name=>$cnt) { $rows[] = ['purok'=>$name,'resident_count'=>$cnt]; }
  }
  $st->close();
}

echo json_encode(['ok'=>true,'puroks'=>$rows]);
