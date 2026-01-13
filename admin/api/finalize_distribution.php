<?php
require_once __DIR__ . '/../session.php';
admin_require_login();
require_once __DIR__ . '/../../dbconnect.php';
require_once __DIR__ . '/../includes/distribution.php';
header('Content-Type: application/json');

ensure_distribution_schema($conn);

$families = (int)($_POST['families'] ?? 0);
$barangayName = trim($_POST['barangay_name'] ?? '');
$purokName = trim($_POST['purok_name'] ?? '');
$deduct = (int)($_POST['deduct'] ?? 0) === 1;
$overridesRaw = $_POST['overrides'] ?? '{}';
$rowsRaw = $_POST['rows'] ?? '[]';

$overrides = is_string($overridesRaw) ? (json_decode($overridesRaw, true) ?: []) : (is_array($overridesRaw)?$overridesRaw:[]);
$rows = is_string($rowsRaw) ? (json_decode($rowsRaw, true) ?: []) : (is_array($rowsRaw)?$rowsRaw:[]);

if ($families <= 0) { echo json_encode(['ok'=>false,'error'=>'Invalid families']); exit; }
if (!$rows) { echo json_encode(['ok'=>false,'error'=>'No rows to finalize']); exit; }

$admin = get_admin_info();
$createdBy = (int)($admin['id'] ?? 0);
$notes = json_encode([
  'overrides' => $overrides,
  'barangay_name' => $barangayName,
  'purok_name' => $purokName,
  'deduct' => $deduct
]);

// Map barangay name to brgyliga.id if possible
$barangayId = null;
if ($barangayName !== '') {
  if ($st = $conn->prepare("SELECT id FROM brgyliga WHERE barangay_name = ? LIMIT 1")) {
    $st->bind_param('s', $barangayName);
    if ($st->execute()) { $res=$st->get_result(); if ($r=$res->fetch_assoc()) { $barangayId = (int)$r['id']; } }
    $st->close();
  }
}

$conn->begin_transaction();
try {
  // Insert event
  $mode = $deduct ? 'actual' : 'plan';
  $sql = "INSERT INTO distribution_events (event_date, barangay_id, families_target, mode, notes, created_by) VALUES (CURDATE(), ?, ?, ?, ?, ?)";
  if (!$st = $conn->prepare($sql)) { throw new Exception('Prepare event failed'); }
  $bid = $barangayId; $fam = $families; $md = $mode; $nt = $notes; $cb = $createdBy;
  $st->bind_param('iissi', $bid, $fam, $md, $nt, $cb);
  if (!$st->execute()) { throw new Exception('Insert event failed'); }
  $eventId = (int)$st->insert_id; $st->close();

  // Insert items + optionally deduct
  $totalAllocated = 0.0;
  foreach ($rows as $row) {
    $goodId = (int)($row['relief_good_id'] ?? 0);
    if ($goodId <= 0) continue;
    $rationPerFamily = (float)($row['ration_per_family'] ?? 0);
    $needed = (float)($row['needed_units'] ?? 0);
    $allocatedUnits = (float)($row['allocated_units'] ?? 0);
    // Deduct using whole units only
    $deductUnits = $deduct ? (int)floor($allocatedUnits) : 0;
    $shortfall = max(0.0, $needed - $allocatedUnits);
    $unit = (string)($row['unit'] ?? '');
    $unitSize = (string)($row['unit_size'] ?? '');
    $price = (float)($row['price_per_unit'] ?? 0);
    $packing = (string)($row['packing_type'] ?? '');

    $isql = "INSERT INTO distribution_event_items (event_id, relief_good_id, ration_per_family, total_needed, total_allocated, shortfall, unit_snapshot, unit_size_snapshot, price_snapshot, packing_type_snapshot) VALUES (?,?,?,?,?,?,?,?,?,?)";
    if (!$ist = $conn->prepare($isql)) { throw new Exception('Prepare item failed'); }
    $totAllocSnapshot = $allocatedUnits; // keep the computed allocated for analytics
    $ist->bind_param('iiiddssdds', $eventId, $goodId, $rationPerFamily, $needed, $totAllocSnapshot, $shortfall, $unit, $unitSize, $price, $packing);
    if (!$ist->execute()) { throw new Exception('Insert item failed'); }
    $ist->close();

    if ($deduct && $deductUnits > 0) {
      // Deduct from relief_goods
      if (!$upd = $conn->prepare("UPDATE relief_goods SET quantity = GREATEST(0, quantity - ?) WHERE id = ?")) { throw new Exception('Prepare deduct failed'); }
      $upd->bind_param('ii', $deductUnits, $goodId);
      if (!$upd->execute()) { throw new Exception('Deduct failed'); }
      $upd->close();
      $totalAllocated += ($deductUnits * $price);
    }
  }

  // Audit log
  $username = $_SESSION['admin_username'] ?? 'admin';
  $role = $_SESSION['admin_role'] ?? 'admin';
  $sess = session_id();
  $detail = 'Event #' . $eventId . ' families=' . $families . ' barangay=' . $barangayName . ' purok=' . $purokName . ' deducted=' . ($deduct?1:0);
  if ($conn->query("SHOW TABLES LIKE 'audit_log'")) {
    if ($st = $conn->prepare("INSERT INTO audit_log (action, username, role, session_id, details) VALUES ('Finalize Distribution', ?, ?, ?, ?)")) {
      $st->bind_param('ssss', $username, $role, $sess, $detail);
      $st->execute(); $st->close();
    }
  }

  $conn->commit();
  echo json_encode(['ok'=>true,'event_id'=>$eventId]);
} catch (Throwable $e) {
  $conn->rollback();
  echo json_encode(['ok'=>false,'error'=>$e->getMessage()]);
}
