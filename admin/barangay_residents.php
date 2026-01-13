<?php
require_once __DIR__ . '/session.php';
admin_require_login();
require_once __DIR__ . '/../dbconnect.php';
require_once __DIR__ . '/includes/residents.php';

ensure_residents_household_schema($conn);

// Filters
$barangay = trim($_GET['barangay'] ?? '');
$q = trim($_GET['q'] ?? '');

// Barangay options - prefer canonical list from brgyliga, fallback to residents
$barangays = [];
if ($rs = $conn->query("SHOW TABLES LIKE 'brgyliga'")) {
  if ($rs->num_rows>0) {
    $rs->close();
    if ($r2 = $conn->query("SELECT barangay_name AS b FROM brgyliga ORDER BY barangay_name")) {
      while($r=$r2->fetch_assoc()) $barangays[]=$r['b'];
      $r2->close();
    }
  } else { $rs->close(); }
}
if (empty($barangays)) {
  if ($rs = $conn->query("SELECT DISTINCT barangay AS b FROM residents WHERE barangay IS NOT NULL AND barangay<>'' ORDER BY barangay")) {
    while($r=$rs->fetch_assoc()) $barangays[]=$r['b'];
  }
}

// Summary stats (specific to selected barangay, normalized compare)
$stats = ['total'=>0,'heads'=>0,'members'=>0,'active_cnt'=>0,'inactive_cnt'=>0];
if ($barangay!==''){
  if ($st=$conn->prepare("SELECT COUNT(*) total,
      SUM(household_role='Head') heads,
      SUM(household_role='Member') members,
      SUM(status='Active') active_cnt,
      SUM(status='Inactive') inactive_cnt
    FROM residents WHERE TRIM(LOWER(barangay))=TRIM(LOWER(?))")){
    $st->bind_param('s',$barangay); $st->execute(); $r=$st->get_result()->fetch_assoc(); if($r) $stats=array_map('intval',$r); $st->close();
  }
}
<?php header('Location: residents.php'); exit; ?>
// Load residents for selected barangay
