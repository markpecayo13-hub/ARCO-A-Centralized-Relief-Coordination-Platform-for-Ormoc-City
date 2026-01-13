<?php
require_once __DIR__ . '/../includes/session.php';
liga_require_login();
require_once __DIR__ . '/../../dbconnect.php';
require_once __DIR__ . '/../includes/puroks.php';
header('Content-Type: application/json');
try {
  $barangay = get_liga_barangay_name();
  if ($barangay === '') { echo json_encode(['ok'=>false,'error'=>'Barangay not resolved']); exit; }
  $purok = trim($_POST['purok_name'] ?? '');
  $households = (int)($_POST['households_count'] ?? 0);
  $color = trim($_POST['color_hex'] ?? '');
  $geojson = trim($_POST['geojson'] ?? '');
  $res = save_purok($conn,$barangay,$purok,$households,$color,$geojson);
  if ($res['ok']) {
    $rows = list_puroks($conn,$barangay); $total = array_sum(array_map(fn($r)=> (int)$r['households_count'], $rows));
    $res['total_households'] = $total; $res['puroks'] = $rows;
  }
  echo json_encode($res);
} catch (Throwable $e) {
  http_response_code(500);
  echo json_encode(['ok'=>false,'error'=>'Server error','detail'=>$e->getMessage()]);
}
