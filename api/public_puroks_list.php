<?php
// Public endpoint to list puroks for a given barangay (no auth required)
require_once __DIR__ . '/../dbconnect.php';
header('Content-Type: application/json');
$barangay = isset($_GET['barangay']) ? trim($_GET['barangay']) : '';
if ($barangay === '') { echo json_encode(['ok'=>true,'puroks'=>[]]); exit; }
try {
    $safe = $conn->real_escape_string($barangay);
    $tbl = $conn->query("SHOW TABLES LIKE 'barangay_puroks'");
    if(!$tbl || $tbl->num_rows===0){ if($tbl) $tbl->close(); echo json_encode(['ok'=>true,'puroks'=>[]]); exit; }
    if($tbl) $tbl->close();
    $puroks = [];
    if ($st = $conn->prepare("SELECT DISTINCT purok_name FROM barangay_puroks WHERE barangay_name=? ORDER BY purok_name")) {
        $st->bind_param('s',$barangay); $st->execute(); $res=$st->get_result();
        while($row=$res->fetch_assoc()){ $name=trim((string)$row['purok_name']); if($name!=='') $puroks[]=$name; }
        $st->close();
    }
    echo json_encode(['ok'=>true,'puroks'=>$puroks]);
} catch(Throwable $e){ echo json_encode(['ok'=>false,'error'=>'Server error']); }
