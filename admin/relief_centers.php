<?php
require_once __DIR__ . '/session.php';
admin_require_login();
require_once __DIR__ . '/../dbconnect.php';
require_once __DIR__ . '/includes/centers.php';

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

// Ensure schema ready
ensure_relief_centers_schema($conn);

function require_csrf_or_redirect_simple() {
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $tok = isset($_POST['csrf_token']) ? $_POST['csrf_token'] : '';
        if (!csrf_validate($tok)) {
            header('Location: relief_centers.php?e=csrf');
            exit();
        }
    }
}

function s($v) { return trim($v ?? ''); }

// Handle actions
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf_or_redirect_simple();
    $action = $_POST['action'] ?? '';
    if ($action === 'create') {
        $name = s($_POST['name']);
        $location = s($_POST['location']);
        $barangay = s($_POST['barangay']);
        $status = s($_POST['status']);
        $capacity = (int)($_POST['capacity'] ?? 0);
    $name_key = normalize_center_key($name);
        if ($name !== '' && $location !== '' && in_array($status, ['Open','Closed'], true)) {
      try {
        $stmt = $conn->prepare('INSERT INTO relief_centers (name, location, barangay, status, capacity) VALUES (?,?,?,?,?)');
        $stmt->bind_param('ssssi', $name, $location, $barangay, $status, $capacity);
            } catch (Throwable $e) {
                // Fallback without capacity if column missing
                $stmt = $conn->prepare('INSERT INTO relief_centers (name, location, barangay, status) VALUES (?,?,?,?)');
                $stmt->bind_param('ssss', $name, $location, $barangay, $status);
            }
            $stmt->execute();
      // Ensure normalized key is populated even if column added later
      try { $st2 = $conn->prepare('UPDATE relief_centers SET name_key=? WHERE id=LAST_INSERT_ID()'); $st2->bind_param('s', $name_key); $st2->execute(); } catch (Throwable $e) { /* noop */ }
            header('Location: relief_centers.php?ok=1');
            exit();
        } else { header('Location: relief_centers.php?err=badinput'); exit(); }
    }
    if ($action === 'update') {
        $id = (int)($_POST['id'] ?? 0);
        $name = s($_POST['name']);
        $location = s($_POST['location']);
        $barangay = s($_POST['barangay']);
        $status = s($_POST['status']);
        $capacity = (int)($_POST['capacity'] ?? 0);
    $name_key = normalize_center_key($name);
        if ($id>0 && $name !== '' && $location !== '' && in_array($status, ['Open','Closed'], true)) {
            try {
                $stmt = $conn->prepare('UPDATE relief_centers SET name=?, location=?, barangay=?, status=?, capacity=? WHERE id=?');
                $stmt->bind_param('ssssii', $name, $location, $barangay, $status, $capacity, $id);
            } catch (Throwable $e) {
                $stmt = $conn->prepare('UPDATE relief_centers SET name=?, location=?, barangay=?, status=? WHERE id=?');
                $stmt->bind_param('ssssi', $name, $location, $barangay, $status, $id);
            }
            $stmt->execute();
      try { $st2 = $conn->prepare('UPDATE relief_centers SET name_key=? WHERE id=?'); $st2->bind_param('si', $name_key, $id); $st2->execute(); } catch (Throwable $e) { /* noop */ }
            header('Location: relief_centers.php?ok=1');
            exit();
        } else { header('Location: relief_centers.php?err=badinput'); exit(); }
    }
    if ($action === 'delete') {
        $id = (int)($_POST['id'] ?? 0);
        if ($id > 0) {
            $stmt = $conn->prepare('DELETE FROM relief_centers WHERE id=?');
            $stmt->bind_param('i', $id);
            $stmt->execute();
            header('Location: relief_centers.php?ok=1');
            exit();
        }
        header('Location: relief_centers.php?err=badid');
        exit();
    }
}

// Filters and pagination
$q = isset($_GET['q']) ? trim($_GET['q']) : '';
$f_status = isset($_GET['status']) ? trim($_GET['status']) : '';
$page = max(1, (int)($_GET['page'] ?? 1));
$perPage = max(5, min(50, (int)($_GET['per'] ?? 10)));
$offset = ($page-1)*$perPage;

// Barangay list for datalist (from brgyliga if available)
$barangayOptions = [];
if ($rs = $conn->query("SHOW TABLES LIKE 'brgyliga'")) {
    if ($rs->num_rows > 0) {
        if ($lg = $conn->query("SELECT DISTINCT barangay_name FROM brgyliga ORDER BY barangay_name")) {
            while ($o = $lg->fetch_assoc()) { if (($o['barangay_name'] ?? '') !== '') $barangayOptions[] = $o['barangay_name']; }
        }
    } else {
        // fallback to residents
        if ($resOpt = $conn->query("SELECT DISTINCT barangay FROM residents WHERE barangay IS NOT NULL AND barangay<>'' ORDER BY barangay")) {
            while ($o = $resOpt->fetch_assoc()) { $barangayOptions[] = $o['barangay']; }
        }
    }
}

// Build WHERE
$where = [];
$params = [];
$types = '';
if ($q !== '') {
    $where[] = "(name LIKE CONCAT('%', ?, '%') OR location LIKE CONCAT('%', ?, '%') OR barangay LIKE CONCAT('%', ?, '%'))";
    $params = array_merge($params, [$q, $q, $q]); $types .= 'sss';
}
if ($f_status !== '') { $where[] = "status = ?"; $params[] = $f_status; $types .= 's'; }
$whereSql = empty($where) ? '' : ('WHERE '.implode(' AND ', $where));

// Count
$stmtC = $conn->prepare("SELECT COUNT(*) cnt FROM relief_centers $whereSql");
if (!empty($params)) { $stmtC->bind_param($types, ...$params); }
$stmtC->execute(); $rc = $stmtC->get_result(); $total = (int)($rc && ($x=$rc->fetch_assoc()) ? $x['cnt'] : 0);

// Fetch list
$stmtL = $conn->prepare("SELECT id, name, location, barangay, status, capacity, lat, lng, created_at FROM relief_centers $whereSql ORDER BY name LIMIT ? OFFSET ?");
if (!empty($params)) {
    $typesL = $types.'ii';
    $bindValues = $params; $bindValues[] = $perPage; $bindValues[] = $offset;
    $bindParams = array_merge(array($typesL), $bindValues);
    $refs = [];
    foreach ($bindParams as $k => $v) { $refs[$k] = &$bindParams[$k]; }
    call_user_func_array(array($stmtL, 'bind_param'), $refs);
} else { $stmtL->bind_param('ii', $perPage, $offset); }
$stmtL->execute(); $res = $stmtL->get_result();
$rows = []; while ($res && ($r = $res->fetch_assoc())) { $rows[] = $r; }
$pages = max(1, (int)ceil($total / $perPage)); if ($page > $pages) { $page = $pages; }

// CSV export
if (isset($_GET['export']) && $_GET['export'] === 'centers') {
    $stmtE = $conn->prepare("SELECT name, location, barangay, status, capacity, created_at FROM relief_centers $whereSql ORDER BY name");
    if (!empty($params)) {
        $bindParams = array_merge(array($types), $params);
        $refs = [];
        foreach ($bindParams as $k => $v) { $refs[$k] = &$bindParams[$k]; }
        call_user_func_array(array($stmtE, 'bind_param'), $refs);
    }
    $stmtE->execute(); $resE = $stmtE->get_result();
    header('Content-Type: text/csv'); header('Content-Disposition: attachment; filename=relief_centers.csv');
    $out = fopen('php://output','w'); fputcsv($out, array('Name','Location','Barangay','Status','Capacity','Created'));
    while ($resE && ($r = $resE->fetch_assoc())) { fputcsv($out, array($r['name'],$r['location'],$r['barangay'],$r['status'],$r['capacity'],$r['created_at'])); }
    fclose($out); exit();
}

require_once __DIR__ . '/includes/header.php';
?>

<div class="d-flex justify-content-between flex-wrap flex-md-nowrap align-items-center pt-3 pb-2 mb-3 border-bottom">
  <h1 class="h2 text-primary-custom"><i class="fas fa-building me-2"></i>Relief Centers</h1>
  <div class="small text-muted">Covered courts and facilities used as evacuation/relief centers</div>
</div>

<?php if (isset($_GET['ok'])) { ?>
  <div class="alert alert-success">Changes saved successfully.</div>
<?php } else if (isset($_GET['err'])) { $err = $_GET['err']; $msg = 'Action failed.';
  if ($err==='badinput') $msg = 'Invalid input. Please review and try again.';
  else if ($err==='badid') $msg = 'Record not found or invalid ID.';
  else if ($err==='db') $msg = 'Database error. Please try again.';
?>
  <div class="alert alert-warning mb-3"><?php echo htmlspecialchars($msg); ?></div>
<?php } ?>

<div class="card">
  <div class="card-header d-flex flex-wrap gap-2 justify-content-between align-items-center">
    <strong>Relief Centers</strong>
    <form class="d-flex gap-2" method="GET">
      <input type="text" class="form-control form-control-sm" name="q" placeholder="Search name/location/barangay" value="<?php echo htmlspecialchars($q); ?>" style="min-width: 280px;">
      <select class="form-select form-select-sm" name="status" style="max-width: 160px;">
        <option value="">All Statuses</option>
        <option value="Open" <?php echo ($f_status==='Open')?'selected':''; ?>>Open</option>
        <option value="Closed" <?php echo ($f_status==='Closed')?'selected':''; ?>>Closed</option>
      </select>
      <button class="btn btn-outline-primary btn-sm" type="submit"><i class="fas fa-search"></i></button>
      <?php $qe = $_GET; $qe['export']='centers'; unset($qe['page']); $exportUrl = 'relief_centers.php?'.http_build_query($qe); ?>
      <a class="btn btn-outline-secondary btn-sm" href="<?php echo htmlspecialchars($exportUrl); ?>"><i class="fas fa-file-csv me-1"></i>Export CSV</a>
      <a class="btn btn-secondary btn-sm" href="relief_centers.php"><i class="fas fa-undo me-1"></i>Reset</a>
    </form>
    <button class="btn btn-primary btn-sm" data-bs-toggle="modal" data-bs-target="#addCenterModal"><i class="fas fa-plus me-1"></i>Add Center</button>
  </div>
  <div class="table-responsive">
    <table class="table table-hover mb-0">
      <thead class="table-light">
        <tr>
          <th>Name</th>
          <th>Location</th>
          <th>Barangay</th>
          <th>Status</th>
          <th>Capacity</th>
          <th>Coords</th>
          <th>Created</th>
          <th class="text-end">Actions</th>
        </tr>
      </thead>
      <tbody>
        <?php if (empty($rows)) { ?>
          <tr><td colspan="7" class="text-center text-muted p-3">No relief centers</td></tr>
        <?php } else { foreach ($rows as $r) { ?>
          <tr>
            <td class="fw-semibold"><?php echo htmlspecialchars($r['name']); ?></td>
            <td><?php echo htmlspecialchars($r['location']); ?></td>
            <td><?php echo htmlspecialchars($r['barangay'] ?? ''); ?></td>
            <td><span class="badge <?php echo ($r['status']==='Open')?'bg-success':'bg-secondary'; ?>"><?php echo htmlspecialchars($r['status']); ?></span></td>
            <td><?php echo htmlspecialchars($r['capacity'] ?? ''); ?></td>
            <td>
              <?php if (!empty($r['lat']) && !empty($r['lng'])): ?>
                <span class="badge bg-info text-dark"><?= htmlspecialchars($r['lat']) ?>, <?= htmlspecialchars($r['lng']) ?></span>
                <button type="button" class="btn btn-sm btn-outline-info ms-1 view-center-map" data-center-lat="<?= htmlspecialchars($r['lat']) ?>" data-center-lng="<?= htmlspecialchars($r['lng']) ?>" data-center-name="<?= htmlspecialchars($r['name']) ?>" title="View on Map"><i class="fas fa-map-marker-alt"></i></button>
              <?php else: ?>
                <span class="text-muted small">—</span>
              <?php endif; ?>
            </td>
            <td class="small text-muted text-nowrap"><?php echo htmlspecialchars($r['created_at']); ?></td>
            <td class="text-end">
              <button class="btn btn-sm btn-outline-primary" data-bs-toggle="modal" data-bs-target="#editCenterModal-<?php echo (int)$r['id']; ?>"><i class="fas fa-edit"></i></button>
              <form method="POST" class="d-inline" onsubmit="return confirm('Delete this center?');">
                <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(csrf_token()); ?>">
                <input type="hidden" name="action" value="delete">
                <input type="hidden" name="id" value="<?php echo (int)$r['id']; ?>">
                <button class="btn btn-sm btn-outline-danger"><i class="fas fa-trash"></i></button>
              </form>
            </td>
          </tr>
          <!-- Edit Modal -->
          <div class="modal fade" id="editCenterModal-<?php echo (int)$r['id']; ?>" tabindex="-1" aria-hidden="true">
            <div class="modal-dialog modal-lg modal-dialog-centered">
              <div class="modal-content">
                <div class="modal-header">
                  <h5 class="modal-title"><i class="fas fa-edit me-2"></i>Edit Center</h5>
                  <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <form method="POST">
                  <div class="modal-body">
                    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(csrf_token()); ?>">
                    <input type="hidden" name="action" value="update">
                    <input type="hidden" name="id" value="<?php echo (int)$r['id']; ?>">
                    <div class="row g-3">
                      <div class="col-md-6">
                        <label class="form-label">Name</label>
                        <input type="text" class="form-control" name="name" value="<?php echo htmlspecialchars($r['name']); ?>" required>
                      </div>
                      <div class="col-md-6">
                        <label class="form-label">Barangay</label>
                        <input list="barangayOptions" class="form-control" name="barangay" value="<?php echo htmlspecialchars($r['barangay'] ?? ''); ?>">
                      </div>
                      <div class="col-md-8">
                        <label class="form-label">Location</label>
                        <input type="text" class="form-control" name="location" value="<?php echo htmlspecialchars($r['location']); ?>" required>
                      </div>
                      <div class="col-md-4">
                        <label class="form-label">Status</label>
                        <select class="form-select" name="status">
                          <option value="Open" <?php echo ($r['status']==='Open')?'selected':''; ?>>Open</option>
                          <option value="Closed" <?php echo ($r['status']==='Closed')?'selected':''; ?>>Closed</option>
                        </select>
                      </div>
                      <div class="col-md-4">
                        <label class="form-label">Capacity</label>
                        <input type="number" class="form-control" name="capacity" min="0" value="<?php echo htmlspecialchars((string)($r['capacity'] ?? '')); ?>">
                      </div>
                      <div class="col-md-4">
                        <label class="form-label">Latitude</label>
                        <input type="text" class="form-control center-lat" name="lat" value="<?= htmlspecialchars((string)($r['lat'] ?? '')) ?>" placeholder="e.g., 11.1234567" pattern="^-?\d{1,2}\.\d{4,7}$">
                      </div>
                      <div class="col-md-4">
                        <label class="form-label">Longitude</label>
                        <input type="text" class="form-control center-lng" name="lng" value="<?= htmlspecialchars((string)($r['lng'] ?? '')) ?>" placeholder="e.g., 124.9876543" pattern="^-?\d{1,3}\.\d{4,7}$">
                      </div>
                      <div class="col-12">
                        <button type="button" class="btn btn-outline-info btn-sm open-map-picker" data-target-modal="editCenterModal-<?= (int)$r['id'] ?>"><i class="fas fa-map-location-dot me-1"></i>Open Map Picker</button>
                        <div class="form-text">Pick exact covered court: click map to set marker. You may also copy coordinates from Google Maps and paste here.</div>
                      </div>
                    </div>
                  </div>
                  <div class="modal-footer">
                    <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-success"><i class="fas fa-save me-1"></i>Save</button>
                  </div>
                </form>
              </div>
            </div>
          </div>
        <?php } } ?>
      </tbody>
    </table>
  </div>
  <?php if ($pages > 1) { ?>
  <div class="card-footer">
    <nav>
      <ul class="pagination pagination-sm mb-0">
        <?php $base = $_GET; unset($base['page']); $baseUrl = 'relief_centers.php?'.http_build_query($base); ?>
        <?php $prev = max(1,$page-1); $next = min($pages,$page+1); ?>
        <li class="page-item <?php echo ($page<=1)?'disabled':''; ?>"><a class="page-link" href="<?php echo htmlspecialchars($baseUrl.'&page='.$prev); ?>">&laquo;</a></li>
        <?php for ($p=1; $p<=$pages; $p++) { ?>
          <li class="page-item <?php echo ($p===$page)?'active':''; ?>"><a class="page-link" href="<?php echo htmlspecialchars($baseUrl.'&page='.$p); ?>"><?php echo $p; ?></a></li>
        <?php } ?>
        <li class="page-item <?php echo ($page>=$pages)?'disabled':''; ?>"><a class="page-link" href="<?php echo htmlspecialchars($baseUrl.'&page='.$next); ?>">&raquo;</a></li>
      </ul>
    </nav>
  </div>
  <?php } ?>
</div>

<!-- Add Modal -->
<div class="modal fade" id="addCenterModal" tabindex="-1" aria-hidden="true">
  <div class="modal-dialog modal-lg modal-dialog-centered">
    <div class="modal-content">
      <div class="modal-header">
        <h5 class="modal-title"><i class="fas fa-plus me-2"></i>Add Center</h5>
        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
      </div>
      <form method="POST">
        <div class="modal-body">
          <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(csrf_token()); ?>">
          <input type="hidden" name="action" value="create">
          <div class="row g-3">
            <div class="col-md-6">
              <label class="form-label">Name</label>
              <input type="text" class="form-control" name="name" placeholder="e.g., Liberty Covered Court" required>
            </div>
            <div class="col-md-6">
              <label class="form-label">Barangay</label>
              <input list="barangayOptions" class="form-control" name="barangay" placeholder="e.g., Liberty">
            </div>
            <div class="col-md-8">
              <label class="form-label">Location</label>
              <input type="text" class="form-control" name="location" placeholder="e.g., Liberty, Ormoc City, Leyte" required>
            </div>
            <div class="col-md-4">
              <label class="form-label">Status</label>
              <select class="form-select" name="status">
                <option value="Open">Open</option>
                <option value="Closed">Closed</option>
              </select>
            </div>
            <div class="col-md-4">
              <label class="form-label">Capacity</label>
              <input type="number" class="form-control" name="capacity" min="0" placeholder="e.g., 300">
            </div>
            <div class="col-md-4">
              <label class="form-label">Latitude</label>
              <input type="text" class="form-control center-lat" name="lat" placeholder="e.g., 11.1234567" pattern="^-?\d{1,2}\.\d{4,7}$">
            </div>
            <div class="col-md-4">
              <label class="form-label">Longitude</label>
              <input type="text" class="form-control center-lng" name="lng" placeholder="e.g., 124.9876543" pattern="^-?\d{1,3}\.\d{4,7}$">
            </div>
            <div class="col-12">
              <button type="button" class="btn btn-outline-info btn-sm open-map-picker" data-target-modal="addCenterModal"><i class="fas fa-map-location-dot me-1"></i>Open Map Picker</button>
              <div class="form-text">Optional: pick exact location via map. Improves distribution accuracy.</div>
            </div>
          </div>
        </div>
        <div class="modal-footer">
          <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
          <button type="submit" class="btn btn-primary"><i class="fas fa-plus me-1"></i>Add</button>
        </div>
      </form>
    </div>
  </div>
  
</div>

<!-- Map Picker Modal -->
<div class="modal fade" id="centerMapPickerModal" tabindex="-1" aria-hidden="true">
  <div class="modal-dialog modal-lg modal-dialog-centered">
    <div class="modal-content">
      <div class="modal-header">
        <h5 class="modal-title"><i class="fas fa-map-location-dot me-2"></i>Select Center Location</h5>
        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
      </div>
      <div class="modal-body">
        <div id="centerMapPickerMap" style="height:400px;border-radius:8px;"></div>
        <div class="small text-muted mt-2">Click map to place marker. Drag to refine. Coordinates will populate the form automatically.</div>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Done</button>
      </div>
    </div>
  </div>
</div>

<datalist id="barangayOptions">
  <?php foreach ($barangayOptions as $b) { ?>
    <option value="<?php echo htmlspecialchars($b); ?>"></option>
  <?php } ?>
</datalist>

<link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css" integrity="sha256-sA+e2atTHkJzP3oYpHcCkQoH5QWgkS1Yy4ZEt3f0Xpo=" crossorigin=""/>
<script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js" integrity="sha256-o9N1j7kGStGv7v8g+GkGS6kGmQzG4qkG4JbP3S0i7hU=" crossorigin=""></script>
<script>
document.addEventListener('DOMContentLoaded', function(){
  const mapModalEl = document.getElementById('centerMapPickerModal');
  let mapInstance = null; let marker = null; let activeModalId = null;

  function initMap(lat, lng){
    const mapEl = document.getElementById('centerMapPickerMap');
    if(!mapInstance){
      mapInstance = L.map(mapEl).setView([lat,lng], 14);
      L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', { maxZoom: 19, attribution: '© OpenStreetMap' }).addTo(mapInstance);
      mapInstance.on('click', function(e){ placeMarker(e.latlng.lat, e.latlng.lng); });
    } else {
      mapInstance.setView([lat,lng], 14);
    }
    placeMarker(lat,lng);
  }
  function placeMarker(lat,lng){
    if(!mapInstance) return;
    if(!marker){ marker = L.marker([lat,lng], {draggable:true}).addTo(mapInstance); marker.on('dragend', function(ev){ const ll = ev.target.getLatLng(); updateActiveFields(ll.lat,ll.lng); }); }
    marker.setLatLng([lat,lng]);
    updateActiveFields(lat,lng);
  }
  function updateActiveFields(lat,lng){
    if(!activeModalId) return;
    const modal = document.getElementById(activeModalId);
    if(!modal) return;
    const latInput = modal.querySelector('input.center-lat');
    const lngInput = modal.querySelector('input.center-lng');
    if(latInput) latInput.value = lat.toFixed(7);
    if(lngInput) lngInput.value = lng.toFixed(7);
  }

  document.querySelectorAll('.open-map-picker').forEach(btn => {
    btn.addEventListener('click', function(){
      activeModalId = this.dataset.targetModal;
      const modal = document.getElementById(activeModalId);
      let lat = 11.0, lng = 124.0; // Default central reference (Leyte region)
      if(modal){
        const latInput = modal.querySelector('input.center-lat');
        const lngInput = modal.querySelector('input.center-lng');
        if(latInput && latInput.value.match(/^-?\d+\.\d+/)) lat = parseFloat(latInput.value);
        if(lngInput && lngInput.value.match(/^-?\d+\.\d+/)) lng = parseFloat(lngInput.value);
      }
      const bsModal = new bootstrap.Modal(mapModalEl);
      bsModal.show();
      setTimeout(()=>initMap(lat,lng), 200); // ensure modal rendered
    });
  });

  // View map buttons (read-only)
  document.querySelectorAll('.view-center-map').forEach(btn => {
    btn.addEventListener('click', function(){
      activeModalId = null; // just viewing
      const lat = parseFloat(this.dataset.centerLat);
      const lng = parseFloat(this.dataset.centerLng);
      const bsModal = new bootstrap.Modal(mapModalEl);
      bsModal.show();
      setTimeout(()=>initMap(lat,lng), 200);
    });
  });
});
</script>
<?php require_once __DIR__ . '/includes/footer.php'; ?>
