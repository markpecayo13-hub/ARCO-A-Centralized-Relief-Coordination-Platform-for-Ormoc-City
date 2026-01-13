<?php
require_once __DIR__ . '/../includes/session.php';
liga_require_login();
// Correct path to project root dbconnect (was ../../../ which overshot)
require_once __DIR__ . '/../../dbconnect.php';
require_once __DIR__ . '/../includes/puroks.php';
header('Content-Type: application/json');
try {
	$barangay = get_liga_barangay_name();
	if ($barangay === '') { echo json_encode(['ok'=>false,'error'=>'Barangay not resolved']); exit; }
	$rows = list_puroks($conn,$barangay);
	$total = array_sum(array_map(fn($r)=> (int)$r['households_count'], $rows));
	echo json_encode(['ok'=>true,'barangay'=>$barangay,'total_households'=>$total,'puroks'=>$rows]);
} catch (Throwable $e) {
	http_response_code(500);
	echo json_encode(['ok'=>false,'error'=>'Server error','detail'=>$e->getMessage()]);
}
