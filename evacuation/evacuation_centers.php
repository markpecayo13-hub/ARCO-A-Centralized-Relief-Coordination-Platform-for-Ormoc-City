<?php
include("../dbconnect.php");
require_once __DIR__ . '/../includes/session_user.php';
require_resident();

// Helpers to check table/column existence
function table_exists(mysqli $conn, string $table): bool {
  // Some MariaDB/MySQL versions don't support placeholders in SHOW statements
  $t = $conn->real_escape_string($table);
  $res = $conn->query("SHOW TABLES LIKE '".$t."'");
  return ($res && $res->num_rows > 0);
}
function column_exists(mysqli $conn, string $table, string $col): bool {
  $t = $conn->real_escape_string($table);
  $c = $conn->real_escape_string($col);
  $rs = $conn->query("SHOW COLUMNS FROM `{$t}` LIKE '{$c}'");
  return ($rs && $rs->num_rows > 0);
}

// Schema-aware column mapping for relief centers
$hasCenters = table_exists($conn, 'relief_centers');
$nameCol = 'name'; $locCol = 'location'; $statusCol = 'status';
if ($hasCenters) {
  $nameCol = column_exists($conn, 'relief_centers', 'name') ? 'name' : (column_exists($conn, 'relief_centers', 'center_name') ? 'center_name' : 'name');
  $locCol  = column_exists($conn, 'relief_centers', 'location') ? 'location' : (column_exists($conn, 'relief_centers', 'address') ? 'address' : 'location');
  if (column_exists($conn, 'relief_centers', 'status')) { $statusCol = 'status'; }
  elseif (column_exists($conn, 'relief_centers', 'is_open')) { $statusCol = 'is_open'; }
}

// Filters
$search = isset($_GET['q']) ? trim($_GET['q']) : '';
$fstatus = isset($_GET['status']) ? trim($_GET['status']) : '';

// Ensure variable defined for template even if table missing
$centers = [];

if ($hasCenters) {
  $where = [];
  if ($search !== '') {
    $s = "%".$conn->real_escape_string($search)."%";
    $where[] = "(`$nameCol` LIKE '$s' OR `$locCol` LIKE '$s')";
  }
  if ($fstatus !== '') {
    if ($statusCol === 'is_open') {
      $v = ($fstatus === 'Open') ? 1 : 0; $where[] = "`is_open` = ".$v;
    } else { $where[] = "`status` = '".$conn->real_escape_string($fstatus)."'"; }
  }
  // Avoid duplicates on some installations by selecting DISTINCT
  $sql = "SELECT DISTINCT `".$nameCol."` AS name, `".$locCol."` AS location" . ($statusCol ? ", `".$statusCol."` AS st" : "") .
       " FROM `relief_centers`" . (count($where)? (" WHERE ".implode(" AND ", $where)) : "") .
       " ORDER BY name ASC";
  if ($rs = $conn->query($sql)) {
    while ($r = $rs->fetch_assoc()) {
      $statusText = 'Unknown';
      if ($statusCol) {
        if ($statusCol === 'is_open') { $statusText = ((int)($r['st'] ?? 0) === 1) ? 'Open' : 'Closed'; }
        else { $statusText = ($r['st'] === 'Open' ? 'Open' : ($r['st'] === 'Closed' ? 'Closed' : 'Unknown')); }
      }
      $centers[] = [
        'name' => $r['name'] ?? 'Center',
        'location' => $r['location'] ?? '',
        'status' => $statusText
      ];
    }
  }
}

?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Evacuation Centers - ARCO</title>
  <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
  <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css" rel="stylesheet">
</head>
<body>
<nav class="navbar navbar-expand-lg sticky-top bg-white shadow-sm">
  <div class="container">
    <a class="navbar-brand fw-semibold" href="../residents/resident_dashboard.php"><i class="fas fa-building me-2"></i>Evacuation Centers</a>
    <div class="ms-auto d-flex gap-2">
      <a href="../residents/resident_dashboard.php" class="btn btn-outline-primary"><i class="fas fa-columns me-1"></i> Dashboard</a>
      <a href="../Main Page/index.php" class="btn btn-outline-secondary"><i class="fas fa-home me-1"></i> Home</a>
      <a href="../Main Page/arco_userLogout.php" class="btn btn-outline-danger"><i class="fas fa-sign-out-alt me-1"></i> Logout</a>
    </div>
  </div>
</nav>

<div class="container py-4">
  <form class="row g-2 mb-3" method="get">
    <div class="col-md-6">
      <input type="text" name="q" value="<?php echo htmlspecialchars($search); ?>" class="form-control" placeholder="Search by name or location">
    </div>
    <div class="col-md-3">
      <select name="status" class="form-select">
        <option value="">All Status</option>
        <option value="Open" <?php echo ($fstatus==='Open'?'selected':''); ?>>Open</option>
        <option value="Closed" <?php echo ($fstatus==='Closed'?'selected':''); ?>>Closed</option>
      </select>
    </div>
    <div class="col-md-3 d-grid">
      <button class="btn btn-primary" type="submit"><i class="fas fa-search me-1"></i> Filter</button>
    </div>
  </form>

  <?php if (!empty($centers)): ?>
    <div class="row g-3">
      <?php foreach ($centers as $c): ?>
        <div class="col-md-6 col-lg-4">
          <div class="card h-100">
            <div class="card-body">
              <div class="d-flex justify-content-between align-items-start">
                <h5 class="card-title mb-1"><?php echo htmlspecialchars($c['name']); ?></h5>
                <span class="badge <?php echo ($c['status']==='Open'?'text-bg-success':'text-bg-secondary'); ?>"><?php echo htmlspecialchars($c['status']); ?></span>
              </div>
              <div class="text-muted small mb-2"><i class="fas fa-map-marker-alt me-1"></i><?php echo htmlspecialchars($c['location']); ?></div>
              <div class="d-flex justify-content-end">
                <a href="https://www.google.com/maps/search/?api=1&query=<?php echo urlencode($c['location']); ?>" target="_blank" class="btn btn-sm btn-outline-primary">
                  <i class="fas fa-directions me-1"></i> Directions
                </a>
              </div>
            </div>
          </div>
        </div>
      <?php endforeach; ?>
    </div>
  <?php else: ?>
    <div class="alert alert-secondary">No centers found or centers table is not available.</div>
  <?php endif; ?>

</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>
