<?php
include("../dbconnect.php");
require_once __DIR__ . '/../includes/session_user.php';
require_resident();

// session_user already enforces login

$username = $_SESSION['resident_username'];
if ($st = $conn->prepare("SELECT * FROM residents WHERE username = ? LIMIT 1")) {
    $st->bind_param('s', $username);
    $st->execute();
    $result = $st->get_result();
    $resident = $result ? $result->fetch_assoc() : null;
} else {
    $resident = null;
}

$full_name = (isset($resident['first_name']) ? $resident['first_name'] : '') . ' ' . (isset($resident['last_name']) ? $resident['last_name'] : '');
// Prefer canonical columns if present, else fallback to legacy/blank
$evac_status = isset($resident['evacuation_status']) ? $resident['evacuation_status'] : (isset($resident['evac_status']) ? $resident['evac_status'] : 'Not Evacuated');
$assigned_center = isset($resident['assigned_evacuation_center']) ? $resident['assigned_evacuation_center'] : (isset($resident['assigned_center']) ? $resident['assigned_center'] : '');

// Lightweight schema cache helpers to reduce repeated SHOW queries
$__table_cache = [];
$__column_cache = [];
function table_exists_cached(mysqli $conn, string $table): bool {
    global $__table_cache; if (isset($__table_cache[$table])) return $__table_cache[$table];
    $res = $conn->query("SHOW TABLES LIKE '".$conn->real_escape_string($table)."'");
    $__table_cache[$table] = (bool)($res && $res->num_rows > 0); return $__table_cache[$table];
}
function column_exists_cached(mysqli $conn, string $table, string $col): bool {
    global $__column_cache; $key = $table.'|'.$col; if (isset($__column_cache[$key])) return $__column_cache[$key];
    $res = $conn->query("SHOW COLUMNS FROM `".$conn->real_escape_string($table)."` LIKE '".$conn->real_escape_string($col)."'");
    $__column_cache[$key] = (bool)($res && $res->num_rows > 0); return $__column_cache[$key];
}

$announcements = [];
// Prefer showing barangay_announcements (from LIGA) if available; fallback to legacy resident_announcements
if (table_exists_cached($conn, 'barangay_announcements')) {
    // Determine resident barangay (supports residents.barangay or residents.barangay_name)
    $brColRes = column_exists_cached($conn, 'residents', 'barangay') ? 'barangay' : (column_exists_cached($conn, 'residents', 'barangay_name') ? 'barangay_name' : null);
    $brgyVal = '';
    if ($brColRes) {
        if ($q = $conn->prepare("SELECT `$brColRes` AS b FROM residents WHERE username=? LIMIT 1")) {
            $q->bind_param('s', $username);
            $q->execute();
            $rs = $q->get_result();
            if ($rs && ($r=$rs->fetch_assoc())) { $brgyVal = (string)$r['b']; }
        }
    }
    // Fetch last 5 announcements for this barangay
    if ($brgyVal !== '' && ($stA = $conn->prepare("SELECT title, message, posted_at FROM barangay_announcements WHERE barangay_name=? ORDER BY posted_at DESC LIMIT 5"))) {
        $stA->bind_param('s', $brgyVal);
        $stA->execute();
        $resA = $stA->get_result();
        while ($resA && ($row = $resA->fetch_assoc())) {
            $announcements[] = [
                'title' => $row['title'] ?? 'Announcement',
                'content' => $row['message'] ?? '',
                'created_at' => $row['posted_at'] ?? null,
            ];
        }
    }
} else {
    // Legacy resident_announcements fallback
    $timeCol = column_exists_cached($conn, 'resident_announcements', 'created_at') ? 'created_at' : 'timestamp';
    $barangayCol = 'barangay';
    $hasBarangay = column_exists_cached($conn, 'resident_announcements', 'barangay');
    $filterBrgy = '';
    $brgyVal = '';
    if ($hasBarangay) {
        $brColRes = column_exists_cached($conn, 'residents', 'barangay') ? 'barangay' : (column_exists_cached($conn, 'residents', 'barangay_name') ? 'barangay_name' : null);
        if ($brColRes) {
            $q = $conn->prepare("SELECT `$brColRes` AS b FROM residents WHERE username=? LIMIT 1");
            if ($q) { $q->bind_param('s', $username); $q->execute(); $rs = $q->get_result(); if ($rs && ($r=$rs->fetch_assoc())) { $brgyVal = $r['b']; } }
        }
        if ($brgyVal !== '') { $filterBrgy = " WHERE `$barangayCol` = ?"; }
    }
    if ($filterBrgy !== '' && $brgyVal !== '') {
        $sqlA = "SELECT *, `$timeCol` AS tcol FROM resident_announcements WHERE `$barangayCol` = ? ORDER BY `".$timeCol."` DESC LIMIT 5";
        if ($stA = $conn->prepare($sqlA)) {
            $stA->bind_param('s', $brgyVal);
            $stA->execute();
            $resA = $stA->get_result();
            if ($resA) { while ($row = $resA->fetch_assoc()) { $announcements[] = $row; } }
        }
    } else {
        $sqlA = "SELECT *, `$timeCol` AS tcol FROM resident_announcements ORDER BY `".$timeCol."` DESC LIMIT 5";
        if ($resA = $conn->query($sqlA)) { while ($row = $resA->fetch_assoc()) { $announcements[] = $row; } }
    }
}

$recent_requests = [];
$probeReq = table_exists_cached($conn, 'barangay_requests');
if ($probeReq) {
    if ($st = $conn->prepare("SELECT request_type, message, status, submitted_at FROM barangay_requests WHERE username = ? ORDER BY submitted_at DESC LIMIT 5")) {
        $st->bind_param('s', $username);
        $st->execute();
        $rs = $st->get_result();
        if ($rs) { $recent_requests = $rs->fetch_all(MYSQLI_ASSOC); }
    }
} else {
    if ($st = $conn->prepare("SELECT request_type, message, status, submitted_at FROM resident_requests WHERE username = ? ORDER BY submitted_at DESC LIMIT 5")) {
        $st->bind_param('s', $username);
        $st->execute();
        $rs = $st->get_result();
        if ($rs) { $recent_requests = $rs->fetch_all(MYSQLI_ASSOC); }
    }
}

// Relief centers snapshot with schema guards
$centers = [];
$centersOpen = 0;
$centersTotal = 0;
$hasCenters = table_exists_cached($conn, 'relief_centers');
if ($hasCenters) {
    // Determine column names
    $nameCol = column_exists_cached($conn, 'relief_centers', 'name') ? 'name' : 'center_name';
    $locCol = column_exists_cached($conn, 'relief_centers', 'location') ? 'location' : 'address';
    $statusCol = column_exists_cached($conn, 'relief_centers', 'status') ? 'status' : (column_exists_cached($conn, 'relief_centers', 'is_open') ? 'is_open' : null);

    $sql = "SELECT `".$nameCol."` AS name, `".$locCol."` AS location" . ($statusCol ? ", `".$statusCol."` AS st" : "") . " FROM relief_centers ORDER BY name ASC LIMIT 5";
    if ($rs = $conn->query($sql)) {
        while ($r = $rs->fetch_assoc()) {
            $statusText = 'Unknown';
            if ($statusCol) {
                if ($statusCol === 'is_open') { $statusText = ((int)$r['st'] === 1) ? 'Open' : 'Closed'; }
                else { $statusText = ($r['st'] === 'Open' ? 'Open' : ($r['st'] === 'Closed' ? 'Closed' : 'Unknown')); }
            }
            $centers[] = [
                'name' => $r['name'] ?? 'Center',
                'location' => $r['location'] ?? '',
                'status' => $statusText
            ];
        }
    }
    // Compute counts
    $centersTotal = count($centers);
    $centersOpen = 0; foreach ($centers as $c) { if ($c['status'] === 'Open') $centersOpen++; }
}

// Resident id (for entitlements)
$resident_id = isset($resident['id']) ? (int)$resident['id'] : 0;
if ($resident_id <= 0) {
    if ($st = $conn->prepare("SELECT id FROM residents WHERE username=? LIMIT 1")) {
        $st->bind_param('s', $username);
        $st->execute();
        $rs = $st->get_result();
        if ($rs && ($row = $rs->fetch_assoc())) { $resident_id = (int)$row['id']; }
    }
}

// Active request (latest Pending/In Progress)
$active_req = null; $req_timeline = [];
$hasBrgyReq = table_exists_cached($conn, 'barangay_requests');
if ($hasBrgyReq) {
    if ($st = $conn->prepare("SELECT id, barangay, request_type, message, status, submitted_at, updated_at FROM barangay_requests WHERE username = ? AND status IN ('Pending','In Progress') ORDER BY submitted_at DESC LIMIT 1")) {
        $st->bind_param('s', $username);
        $st->execute();
        $rs = $st->get_result();
        if ($rs) { $active_req = $rs->fetch_assoc() ?: null; }
    }
    if ($active_req) {
        // Seed timeline with submit and last update
        $req_timeline[] = [
            'label' => 'Submitted',
            'note' => 'Request created',
            'time' => $active_req['submitted_at']
        ];
        if (isset($active_req['updated_at']) && $active_req['updated_at'] && strtotime($active_req['updated_at']) > strtotime($active_req['submitted_at'])) {
            $req_timeline[] = [
                'label' => 'Status: ' . $active_req['status'],
                'note' => 'Latest status update',
                'time' => $active_req['updated_at']
            ];
        }
        // Optional: append detailed updates if a request_updates table exists
        $hasUpdates = table_exists_cached($conn, 'request_updates');
        if ($hasUpdates) {
            // Determine id column
            $idCol = column_exists_cached($conn, 'request_updates', 'barangay_request_id') ? 'barangay_request_id' : 'request_id';
            // Determine time and note columns
            $timeCol = column_exists_cached($conn, 'request_updates', 'created_at') ? 'created_at' : (column_exists_cached($conn, 'request_updates', 'timestamp') ? 'timestamp' : 'updated_at');
            $noteCol = column_exists_cached($conn, 'request_updates', 'update_note') ? 'update_note' : (column_exists_cached($conn, 'request_updates', 'note') ? 'note' : 'message');
            $byCol = column_exists_cached($conn, 'request_updates', 'updated_by') ? 'updated_by' : null;
            $sql = "SELECT `".$noteCol."` AS note, `".$timeCol."` AS t" . ($byCol?", `".$byCol."` AS byu":"") . " FROM request_updates WHERE `".$idCol."` = ? ORDER BY `".$timeCol."` ASC";
            if ($st = $conn->prepare($sql)) {
                $rid = (int)$active_req['id'];
                $st->bind_param('i', $rid);
                if ($st->execute()) {
                    $rs = $st->get_result();
                    while ($rs && ($row = $rs->fetch_assoc())) {
                        $label = isset($row['byu']) && $row['byu'] !== '' ? ('Update by '.$row['byu']) : 'Update';
                        $req_timeline[] = [ 'label' => $label, 'note' => $row['note'] ?? '', 'time' => $row['t'] ?? '' ];
                    }
                }
            }
        }
    }
}

// My distribution entitlements
$entitlements = [];
$hasDist = table_exists_cached($conn, 'distributions');
if ($resident_id > 0 && $hasDist) {
    // Ensure index on resident_id to optimize this lookup
    $dbRes = $conn->query('SELECT DATABASE() db');
    $dbName = ($dbRes && ($r=$dbRes->fetch_assoc())) ? $r['db'] : '';
    if ($dbName !== '') {
        if ($st = $conn->prepare("SELECT 1 FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=? AND TABLE_NAME='distributions' AND INDEX_NAME='idx_resident_id' LIMIT 1")) {
            $st->bind_param('s', $dbName);
            $st->execute();
            $have = $st->get_result();
            $hasIndex = (bool)($have && $have->fetch_row());
            if (!$hasIndex) { $conn->query("CREATE INDEX idx_resident_id ON distributions (resident_id)"); }
        }
    }
    $sql = "SELECT d.id, d.quantity, d.status, d.created_at, rc.name AS center_name, rp.pack_name
            FROM distributions d
            JOIN relief_centers rc ON rc.id=d.center_id
            JOIN relief_packs rp ON rp.id=d.pack_id
            WHERE d.resident_id = ?
            ORDER BY d.created_at DESC LIMIT 5";
    if ($st = $conn->prepare($sql)) {
        $st->bind_param('i', $resident_id);
        $st->execute();
        $rs = $st->get_result();
        if ($rs) { while ($r = $rs->fetch_assoc()) { $entitlements[] = $r; } }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Resident Dashboard - ARCO</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://unpkg.com/leaflet/dist/leaflet.css" />
    <link href="../assets/css/app.css" rel="stylesheet">
    <script src="https://unpkg.com/leaflet/dist/leaflet.js" defer></script>
        <style>
        :root{ --primary:#667eea; --secondary:#764ba2; }
        body { background-color:#f8f9fc; }
        .navbar { background: rgba(255,255,255,.95); box-shadow: 0 2px 20px rgba(0,0,0,.08); }
        .brand-gradient { background: linear-gradient(135deg, var(--primary), var(--secondary)); -webkit-background-clip:text; -webkit-text-fill-color:transparent; }
        .card { border:none; border-radius:15px; box-shadow:0 0 15px rgba(0,0,0,.08); }
        .btn-primary-custom { background: linear-gradient(135deg, var(--primary), var(--secondary)); border:none; }
        .btn-primary-custom:hover { filter: brightness(0.95); }
        .status-badge { font-size:.75rem; padding:.25rem .5rem; border-radius:.5rem; }
                .map-container { height:300px; border-radius:10px; overflow:hidden; }

                /* Responsive adjustments */
                @media (max-width: 991.98px) {
                    .map-container { height: 240px; }
                    h4.mb-0 { font-size: 1.15rem; }
                }
                @media (max-width: 575.98px) {
                    .map-container { height: 200px; }
                    .navbar .btn { padding: .4rem .6rem; font-size: .875rem; }
                    .card-body { padding: 1rem; }
                    .status-badge { font-size:.7rem; }
                }
    </style>
    <script>
      // Small helper for Tailwind-based icons replacement kept as emojis in Bootstrap context
    </script>
  </head>
<body>
    <!-- Top Navbar -->
    <nav class="navbar navbar-expand-lg sticky-top navbar-light bg-white">
        <div class="container">
            <a class="navbar-brand fw-bold brand-gradient" href="#">
                <i class="fas fa-hands-helping me-2"></i>ARCO
            </a>
            <button class="navbar-toggler" type="button" data-bs-toggle="collapse" data-bs-target="#residentNav" aria-controls="residentNav" aria-expanded="false" aria-label="Toggle navigation">
              <span class="navbar-toggler-icon"></span>
            </button>
            <div class="collapse navbar-collapse" id="residentNav">
              <div class="ms-auto d-flex flex-column flex-lg-row gap-2 mt-3 mt-lg-0">
                  <a href="../Main Page/index.php" class="btn btn-outline-secondary"><i class="fas fa-home me-1"></i> Home</a>
                  <form action="../Main Page/arco_userLogout.php" method="GET" class="m-0">
                      <button class="btn btn-outline-danger w-100 w-lg-auto"><i class="fas fa-sign-out-alt me-1"></i>Logout</button>
                  </form>
              </div>
            </div>
        </div>
    </nav>

    <div class="container py-4">
        <!-- Greeting and quick summary -->
        <div class="d-flex flex-column flex-md-row justify-content-between align-items-start align-items-md-center gap-2 mb-3">
            <h4 class="mb-0">Welcome, <?php echo htmlspecialchars($full_name); ?>!</h4>
            <div class="text-muted small">Evacuation Status: <span class="fw-semibold <?php echo ($evac_status==='Evacuated'?'text-success':($evac_status==='In Progress'?'text-warning':'text-danger')); ?>"><?php echo htmlspecialchars($evac_status); ?></span></div>
        </div>

        <div class="row g-4">
            <!-- Map -->
            <div class="col-lg-8">
                <div class="card">
                    <div class="card-body">
                        <h5 class="card-title mb-3 text-center">Safe Route Map</h5>
                        <div id="map" class="map-container"></div>
                    </div>
                </div>
            </div>

            <!-- Status and quick links -->
            <div class="col-lg-4">
                <div class="card mb-3">
                    <div class="card-body">
                        <h5 class="card-title">My Evacuation Status</h5>
                        <p class="mb-1"><strong>Status:</strong> <span class="<?php echo ($evac_status==='Evacuated'?'text-success':($evac_status==='In Progress'?'text-warning':'text-danger')); ?>"><?php echo htmlspecialchars($evac_status); ?></span></p>
                        <p class="mb-3"><strong>Assigned Center:</strong> <?php echo htmlspecialchars($assigned_center) ?: 'None Assigned'; ?></p>
                        <button type="button" class="btn btn-primary-custom w-100" data-bs-toggle="modal" data-bs-target="#statusModal"><i class="fas fa-edit me-1"></i>Update My Status</button>
                    </div>
                </div>
                <div class="d-grid gap-2">
                    <a href="../evacuation/evacuation_centers.php" class="btn btn-outline-primary"><i class="fas fa-building me-1"></i> Evacuation Centers</a>
                    <a href="resident_profile.php" class="btn btn-outline-secondary"><i class="fas fa-user me-1"></i> My Profile</a>
                    <a href="resident_request_history.php" class="btn btn-outline-info"><i class="fas fa-list me-1"></i> My Requests History</a>
                    <a href="relief_reports.php" class="btn btn-outline-warning"><i class="fas fa-hand-holding-heart me-1"></i> Relief Reports</a>
                    <a href="submit_request.php" class="btn btn-success"><i class="fas fa-paper-plane me-1"></i> Submit a Request</a>
                </div>
            </div>

            <!-- My Recent Requests -->
            <div class="col-lg-6">
                <div class="card h-100">
                    <div class="card-body">
                        <div class="d-flex justify-content-between align-items-center mb-2">
                            <h5 class="card-title mb-0">My Recent Requests</h5>
                            <a href="resident_request_history.php" class="small">View all →</a>
                        </div>
                        <?php if (!empty($recent_requests)): ?>
                        <div class="list-group list-group-flush">
                            <?php foreach ($recent_requests as $req): ?>
                            <div class="list-group-item px-0">
                                <div class="d-flex justify-content-between">
                                    <div>
                                        <div class="fw-semibold"><?php echo htmlspecialchars($req['request_type']); ?></div>
                                        <div class="text-muted small"><?php echo nl2br(htmlspecialchars(isset($req['message']) ? $req['message'] : '')); ?></div>
                                    </div>
                                    <div class="text-end">
                                        <span class="status-badge <?php echo ($req['status']==='Completed'?'bg-success-subtle text-success':($req['status']==='Pending'?'bg-warning-subtle text-warning':'bg-secondary-subtle text-secondary')); ?>"><?php echo htmlspecialchars($req['status']); ?></span>
                                        <div class="text-muted small"><?php echo date('M d, Y h:i A', strtotime($req['submitted_at'])); ?></div>
                                    </div>
                                </div>
                            </div>
                            <?php endforeach; ?>
                        </div>
                        <?php else: ?>
                        <p class="text-muted mb-0">You have no requests yet. <a href="submit_request.php">Submit one now</a>.</p>
                        <?php endif; ?>
                    </div>
                </div>
            </div>

            <!-- Relief Centers Snapshot -->
            <div class="col-lg-6">
                <div class="card h-100">
                    <div class="card-body">
                        <div class="d-flex justify-content-between align-items-center mb-2">
                            <h5 class="card-title mb-0">Relief Centers</h5>
                            <span class="small text-muted"><?php echo (isset($centersTotal) && $centersTotal>0)? ("Open ".$centersOpen." / ".$centersTotal):'N/A'; ?></span>
                        </div>
                        <?php if (!empty($centers)): ?>
                        <div class="list-group list-group-flush">
                            <?php foreach ($centers as $c): ?>
                            <div class="list-group-item px-0 d-flex justify-content-between">
                                <div>
                                    <div class="fw-semibold"><?php echo htmlspecialchars($c['name']); ?></div>
                                    <div class="text-muted small"><?php echo htmlspecialchars($c['location']); ?></div>
                                </div>
                                <span class="status-badge <?php echo ($c['status']==='Open'?'bg-success-subtle text-success':'bg-secondary-subtle text-secondary'); ?>"><?php echo htmlspecialchars($c['status']); ?></span>
                            </div>
                            <?php endforeach; ?>
                        </div>
                        <div class="text-end mt-2"><a href="../evacuation/evacuation_centers.php" class="small">Explore centers →</a></div>
                        <?php else: ?>
                        <p class="text-muted mb-0">Relief centers info is not available at the moment.</p>
                        <?php endif; ?>
                    </div>
                </div>
            </div>

            <!-- Notifications -->
            <div class="col-lg-6">
                <div class="card h-100">
                    <div class="card-body">
                        <h5 class="card-title">Notifications</h5>
                        <ul id="notification-list" class="list-unstyled small mb-0">
                            <li class="text-muted">Loading notifications...</li>
                        </ul>
                    </div>
                </div>
            </div>

            <!-- Disaster Alerts -->
            <div class="col-lg-6">
                <div class="card h-100">
                    <div class="card-body">
                        <h5 class="card-title">Disaster Alerts</h5>
                        <ul id="alerts-container" class="list-unstyled small mb-0 text-danger">
                        </ul>
                    </div>
                </div>
            </div>

            <!-- Active Request + Timeline -->
            <div class="col-lg-6">
                <div class="card h-100">
                    <div class="card-body">
                        <h5 class="card-title">Active Request</h5>
                        <?php if ($active_req): ?>
                            <div class="mb-3">
                                <div class="d-flex justify-content-between align-items-center">
                                    <div>
                                        <div class="fw-semibold"><?php echo htmlspecialchars($active_req['request_type']); ?></div>
                                        <div class="text-muted small"><?php echo nl2br(htmlspecialchars($active_req['message'] ?? '')); ?></div>
                                    </div>
                                    <?php $stc = ($active_req['status']==='Completed'?'bg-success-subtle text-success':($active_req['status']==='Pending'?'bg-warning-subtle text-warning':'bg-info-subtle text-info')); ?>
                                    <span class="status-badge <?php echo $stc; ?>"><?php echo htmlspecialchars($active_req['status']); ?></span>
                                </div>
                                <div class="text-muted small mt-1">Submitted: <?php echo date('M d, Y h:i A', strtotime($active_req['submitted_at'])); ?></div>
                            </div>
                            <h6 class="mt-3">Timeline</h6>
                            <ul class="list-unstyled small mb-0">
                                <?php foreach ($req_timeline as $ev): ?>
                                    <li class="mb-2">
                                        <span class="fw-semibold"><?php echo htmlspecialchars($ev['label']); ?></span>
                                        <div><?php echo nl2br(htmlspecialchars($ev['note'] ?? '')); ?></div>
                                        <div class="text-muted"><?php echo $ev['time'] ? date('M d, Y h:i A', strtotime($ev['time'])) : ''; ?></div>
                                    </li>
                                <?php endforeach; ?>
                            </ul>
                        <?php else: ?>
                            <p class="text-muted mb-0">You have no active requests. <a href="submit_request.php">Create one</a>.</p>
                        <?php endif; ?>
                    </div>
                </div>
            </div>

            <!-- My Distribution Entitlements -->
            <div class="col-lg-6">
                <div class="card h-100">
                    <div class="card-body">
                        <div class="d-flex justify-content-between align-items-center mb-2">
                            <h5 class="card-title mb-0">My Distributions</h5>
                            <?php if (!empty($entitlements)): ?><span class="small text-muted"><?php echo count($entitlements); ?> recent</span><?php endif; ?>
                        </div>
                        <?php if (!empty($entitlements)): ?>
                            <div class="list-group list-group-flush">
                                <?php foreach ($entitlements as $e): ?>
                                    <div class="list-group-item px-0 d-flex justify-content-between align-items-start">
                                        <div>
                                            <div class="fw-semibold"><?php echo htmlspecialchars($e['pack_name']); ?> x<?php echo (int)$e['quantity']; ?></div>
                                            <div class="text-muted small"><?php echo htmlspecialchars($e['center_name']); ?></div>
                                        </div>
                                        <?php $tag = ($e['status']==='Distributed'?'bg-success-subtle text-success':($e['status']==='Pending'?'bg-warning-subtle text-warning':'bg-secondary-subtle text-secondary')); ?>
                                        <div class="text-end">
                                            <span class="status-badge <?php echo $tag; ?>"><?php echo htmlspecialchars($e['status']); ?></span>
                                            <div class="text-muted small"><?php echo date('M d, Y h:i A', strtotime($e['created_at'])); ?></div>
                                        </div>
                                    </div>
                                <?php endforeach; ?>
                            </div>
                        <?php else: ?>
                            <p class="text-muted mb-0">No distributions found for your account.</p>
                        <?php endif; ?>
                    </div>
                </div>
            </div>

            <!-- Announcements -->
            <div class="col-12">
                <div class="card">
                    <div class="card-body">
                        <h5 class="card-title">Announcements</h5>
                        <?php if (!empty($announcements)): ?>
                        <ul class="list-unstyled small mb-0">
                            <?php foreach ($announcements as $a): ?>
                                <li class="mb-2">
                                    <strong><?php echo htmlspecialchars($a['title']); ?></strong><br>
                                    <?php echo nl2br(htmlspecialchars($a['content'])); ?><br>
                                    <span class="text-muted"><?php echo date('M d, Y H:i', strtotime(isset($a['created_at']) ? $a['created_at'] : (isset($a['timestamp']) ? $a['timestamp'] : 'now'))); ?></span>
                                </li>
                            <?php endforeach; ?>
                        </ul>
                        <?php else: ?>
                        <p class="text-muted mb-0">No announcements at this time.</p>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
        </div>

        <footer class="text-center text-muted small mt-4 py-3">
            <div class="mb-1">&copy; <?php echo date('Y'); ?> ARCO Platform. All rights reserved.</div>
            <div>
                <a href="../Main Page/privacy_policy.php" class="text-decoration-none me-3">Privacy Policy</a>
                <a href="../Main Page/terms_conditions.php" class="text-decoration-none">Terms &amp; Conditions</a>
            </div>
        </footer>
    </div>

    <!-- Update Status Modal -->
    <div class="modal fade" id="statusModal" tabindex="-1">
      <div class="modal-dialog">
        <div class="modal-content">
          <div class="modal-header">
            <h5 class="modal-title">Update Evacuation Details</h5>
            <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
          </div>
          <form action="update_status.php" method="POST">
            <div class="modal-body">
              <div class="mb-3">
                <label for="evac_status" class="form-label">Evacuation Status</label>
                <select name="evac_status" id="evac_status" class="form-select" required onchange="localStorage.setItem('evac_status', this.value)">
                    <option value="Not Evacuated">Not Evacuated</option>
                    <option value="In Progress">In Progress</option>
                    <option value="Evacuated">Evacuated</option>
                </select>
              </div>
              <div class="mb-3">
                <label for="assigned_center" class="form-label">Assigned Center</label>
                <input type="text" name="assigned_center" id="assigned_center" class="form-control" placeholder="e.g., Brgy. 5 Hall" required oninput="localStorage.setItem('assigned_center', this.value)">
              </div>
            </div>
            <div class="modal-footer">
              <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
              <button type="submit" name="update_status_btn" class="btn btn-primary-custom">Save</button>
            </div>
          </form>
        </div>
      </div>
    </div>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
    <script>
      // Restore saved values when modal opens
      document.addEventListener('shown.bs.modal', function (e) {
        if (e.target && e.target.id === 'statusModal') {
          const savedCenter = localStorage.getItem('assigned_center');
          if (savedCenter) document.getElementById('assigned_center').value = savedCenter;
          const savedStatus = localStorage.getItem('evac_status');
          if (savedStatus) document.getElementById('evac_status').value = savedStatus;
        }
      });
    </script>
        <script>
            // Minimal toast helper
            function showToast(message, type = 'info') {
                const wrap = document.createElement('div');
                wrap.className = 'position-fixed bottom-0 end-0 p-3';
                wrap.style.zIndex = 1080;
                const toast = document.createElement('div');
                toast.className = 'toast align-items-center text-bg-' + (type === 'error' ? 'danger' : 'secondary') + ' border-0';
                toast.setAttribute('role', 'status'); toast.setAttribute('aria-live', 'polite'); toast.setAttribute('aria-atomic', 'true');
                toast.innerHTML = '<div class="d-flex"><div class="toast-body">' + message + '</div><button type="button" class="btn-close btn-close-white me-2 m-auto" data-bs-dismiss="toast" aria-label="Close"></button></div>';
                wrap.appendChild(toast); document.body.appendChild(wrap);
                const t = new bootstrap.Toast(toast, { delay: 3000 }); t.show();
                toast.addEventListener('hidden.bs.toast', () => wrap.remove());
            }

            // Map init
            document.addEventListener('DOMContentLoaded', function () {
                if (typeof L === 'undefined') { return; }
                const map = L.map('map').setView([11.0412, 124.6075], 13);
                L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
                        attribution: 'Map data © <a href="https://openstreetmap.org">OpenStreetMap</a> contributors'
                }).addTo(map);
                if (navigator.geolocation && navigator.geolocation.getCurrentPosition) {
                        navigator.geolocation.getCurrentPosition(function (pos) {
                                const lat = pos.coords.latitude, lon = pos.coords.longitude;
                                const m = L.marker([lat, lon]).addTo(map);
                                m.bindPopup('You are here').openPopup();
                                map.setView([lat, lon], 14);
                        }, function () {
                                // Non-blocking UX message
                                showToast('Location access unavailable. Showing default map view.', 'info');
                        }, { timeout: 8000 });
                }
            });
        </script>
    <script>
      // Notifications
      function fetchNotifications() {
        fetch('fetch_notifications.php')
          .then(res => res.json())
          .then(data => {
            const list = document.getElementById('notification-list');
            list.innerHTML = '';
            if (!Array.isArray(data) || data.length === 0) {
                list.innerHTML = '<li class="text-muted">No new notifications.</li>';
                return;
            }
            data.forEach(n => {
                const li = document.createElement('li');
                li.className = 'mb-1';
                const t = (n && n.title) ? n.title : '';
                const m = (n && n.message) ? n.message : '';
                li.innerHTML = `<strong>${t}</strong><br>${m}<br><span class="text-muted small">${new Date(n.timestamp).toLocaleString()}</span>`;
                list.appendChild(li);
            });
          })
          .catch(err => console.error('Notification fetch failed:', err));
      }
    fetchNotifications(); setInterval(fetchNotifications, 10000);
    </script>
    <script>
      // Alerts
      function loadAlerts() {
        fetch('fetch_alerts.php')
          .then(r => r.text())
          .then(html => { document.getElementById('alerts-container').innerHTML = html; })
          .catch(() => {});
      }
    loadAlerts(); setInterval(loadAlerts, 10000);
    </script>
</body>
</html>
