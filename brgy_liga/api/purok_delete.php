<?php
require_once __DIR__ . '/../includes/session.php';
if (!liga_logged_in()) {
	header('Content-Type: application/json');
	http_response_code(401);
	echo json_encode(['ok'=>false,'error'=>'Not logged in']);
	exit;
}
liga_require_login();
require_once __DIR__ . '/../../dbconnect.php';
require_once __DIR__ . '/../includes/puroks.php';
header('Content-Type: application/json');
try {
	$barangay = get_liga_barangay_name();
	if ($barangay === '') { echo json_encode(['ok'=>false,'error'=>'Barangay not resolved']); exit; }
	$id = (int)($_POST['id'] ?? 0);
	$res = delete_purok($conn,$barangay,$id);
	if ($res['ok']) { $rows = list_puroks($conn,$barangay); $res['puroks']=$rows; $res['total_households']=array_sum(array_map(fn($r)=> (int)$r['households_count'],$rows)); }
	echo json_encode($res);
} catch (Throwable $e) {
	http_response_code(500);
	echo json_encode(['ok'=>false,'error'=>'Server error','detail'=>$e->getMessage()]);
}
