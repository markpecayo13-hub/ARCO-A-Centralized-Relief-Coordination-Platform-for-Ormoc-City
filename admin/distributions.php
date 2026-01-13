<?php
require_once __DIR__ . '/session.php';
admin_require_login();
require_once __DIR__ . '/../dbconnect.php';
require_once __DIR__ . '/includes/packs.php';
require_once __DIR__ . '/includes/distributions.php';

// Ensure necessary tables
ensure_pack_tables($conn);
ensure_distributions_schema($conn);

// Flash helpers
function set_flash_d($t,$m){ $_SESSION['flash_distributions']=['t'=>$t,'m'=>$m]; }
function get_flash_d(){ $f=$_SESSION['flash_distributions']??null; unset($_SESSION['flash_distributions']); return $f; }

// Handle POST actions
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_validate($_POST['csrf_token'] ?? '')) { set_flash_d('danger','Security check failed'); header('Location: distributions.php'); exit; }
    $act = $_POST['action'] ?? '';
    try {
        if ($act === 'save_distribution') {
            $center = (int)($_POST['center_id'] ?? 0);
            $pack   = (int)($_POST['pack_id'] ?? 0);
            $qty    = max(1, (int)($_POST['quantity'] ?? 1));
            $status = in_array(($_POST['status'] ?? 'Distributed'), ['Pending','Distributed'], true) ? $_POST['status'] : 'Distributed';
            $barangay = trim((string)($_POST['barangay'] ?? '')) ?: null;
            $resident_id = null; // reserved for future enhancement
            $notes  = trim((string)($_POST['notes'] ?? ''));
            $admin  = get_admin_info()['username'] ?? 'admin';
            if ($center <= 0 || $pack <= 0 || $qty <= 0) {
                set_flash_d('danger','Please select a center, pack, and enter a valid quantity.'); header('Location: distributions.php?new=1'); exit;
            }
            if (!create_distribution($conn, $center, $pack, $qty, $admin, $notes, $barangay, $resident_id, $status)) {
                set_flash_d('danger','Distribution failed (insufficient stock or error).');
            } else {
                set_flash_d('success','Distribution recorded successfully.');
            }
            header('Location: distributions.php'); exit;
        }
        if ($act === 'cancel_distribution') {
            $id = (int)($_POST['id'] ?? 0);
            $restock = isset($_POST['restock']) ? (bool)$_POST['restock'] : true;
            $by = get_admin_info()['username'] ?? 'admin';
            if ($id <= 0) { set_flash_d('danger','Invalid distribution id'); header('Location: distributions.php'); exit; }
            if (!cancel_distribution($conn, $id, $by, $restock)) {
                set_flash_d('danger','Cancel failed');
            } else {
                set_flash_d('success','Distribution cancelled');
            }
            header('Location: distributions.php'); exit;
        }
        if ($act === 'mark_distributed') {
            $id = (int)($_POST['id'] ?? 0);
            if ($id <= 0) { set_flash_d('danger','Invalid distribution id'); header('Location: distributions.php'); exit; }
            $st = $conn->prepare("UPDATE distributions SET status='Distributed' WHERE id=?");
            $st->bind_param('i',$id); $st->execute();
            set_flash_d('success','Marked as distributed');
            header('Location: distributions.php?view='.$id); exit;
        }
        set_flash_d('danger','Unknown action'); header('Location: distributions.php'); exit;
    } catch (Throwable $e) {
        set_flash_d('danger','Server error: '.$e->getMessage()); header('Location: distributions.php'); exit;
    }
}

// Load filters
$q = trim((string)($_GET['q'] ?? ''));
$centerF = (int)($_GET['center'] ?? 0);
$packF = (int)($_GET['pack'] ?? 0);
$statusF = ($_GET['status'] ?? '');
$dateFrom = trim((string)($_GET['from'] ?? ''));
$dateTo = trim((string)($_GET['to'] ?? ''));
$export = isset($_GET['export']);

// Prefill parameters for offcanvas (convert from request)
$prefCenter = (int)($_GET['center_id'] ?? 0);
$prefPack = (int)($_GET['pack_id'] ?? 0);
$prefBarangay = trim((string)($_GET['brgy'] ?? ''));
$prefQty = max(0, (int)($_GET['qty'] ?? 0));
$prefStatus = in_array(($_GET['status'] ?? ''), ['Pending','Distributed'], true) ? $_GET['status'] : 'Distributed';

// Pagination
$page = max(1, (int)($_GET['p'] ?? 1));
$perPage = 10;
$offset = ($page - 1) * $perPage;

// Centers and packs
$centers=[]; $res=$conn->query('SELECT id, name FROM relief_centers ORDER BY name'); while($r=$res->fetch_assoc()) $centers[]=$r;
$packs=[]; $res=$conn->query('SELECT id, pack_name FROM relief_packs ORDER BY pack_name'); while($r=$res->fetch_assoc()) $packs[]=$r;

// Barangay suggestions from residents
// Barangay options: prefer Barangay Liga registry; fall back to residents list
$barangays = [];
if ($res = $conn->query("SELECT DISTINCT barangay_name AS b FROM brgyliga WHERE barangay_name IS NOT NULL AND barangay_name<>'' ORDER BY b")) {
  while($r = $res->fetch_assoc()) { $barangays[] = $r['b']; }
}
if (empty($barangays)) {
  if ($res = $conn->query("SELECT DISTINCT barangay AS b FROM residents WHERE barangay IS NOT NULL AND barangay<>'' ORDER BY b")) {
    while($r = $res->fetch_assoc()) { $barangays[] = $r['b']; }
  }
}

// Build list query
$where = [];
$params = [];
$types = '';
if ($q !== '') { $where[] = "(d.notes LIKE CONCAT('%',?,'%') OR d.barangay LIKE CONCAT('%',?,'%') OR d.created_by LIKE CONCAT('%',?,'%'))"; $types.='sss'; $params[]=$q; $params[]=$q; $params[]=$q; }
if ($centerF > 0) { $where[] = 'd.center_id = ?'; $types.='i'; $params[]=$centerF; }
if ($packF > 0) { $where[] = 'd.pack_id = ?'; $types.='i'; $params[]=$packF; }
if (in_array($statusF, ['Pending','Distributed','Cancelled'], true)) { $where[] = 'd.status = ?'; $types.='s'; $params[]=$statusF; }
if ($dateFrom !== '') { $where[] = 'DATE(d.created_at) >= ?'; $types.='s'; $params[]=$dateFrom; }
if ($dateTo !== '') { $where[] = 'DATE(d.created_at) <= ?'; $types.='s'; $params[]=$dateTo; }
$whereSql = $where ? ('WHERE '.implode(' AND ', $where)) : '';

// Count total
$sqlCount = "SELECT COUNT(*) AS cnt FROM distributions d $whereSql";
$stmtC = $conn->prepare($sqlCount);
if ($types !== '') { $stmtC->bind_param($types, ...$params); }
$stmtC->execute(); $total = (int)($stmtC->get_result()->fetch_assoc()['cnt'] ?? 0);
$pages = max(1, (int)ceil($total / $perPage));
if ($page > $pages) { $page = $pages; $offset = ($page - 1) * $perPage; }

// CSV export
if ($export) {
    $sql = "SELECT d.id, d.created_at, rc.name AS center, rp.pack_name AS pack, d.quantity, d.status, COALESCE(d.barangay,'') AS barangay, d.created_by, COALESCE(d.notes,'') AS notes
            FROM distributions d
            JOIN relief_centers rc ON rc.id=d.center_id
            JOIN relief_packs rp ON rp.id=d.pack_id
            $whereSql
            ORDER BY d.created_at DESC";
    $stmt = $conn->prepare($sql);
    if ($types !== '') { $stmt->bind_param($types, ...$params); }
    $stmt->execute(); $res = $stmt->get_result();
    header('Content-Type: text/csv');
    header('Content-Disposition: attachment; filename="distributions.csv"');
    $out = fopen('php://output','w');
    fputcsv($out, ['ID','Date','Center','Pack','Qty','Status','Barangay','Created By','Notes']);
    while($row = $res->fetch_assoc()){
        fputcsv($out, [$row['id'],$row['created_at'],$row['center'],$row['pack'],$row['quantity'],$row['status'],$row['barangay'],$row['created_by'],$row['notes']]);
    }
    fclose($out); exit;
}

// Load page list
$sql = "SELECT d.id, d.created_at, rc.name AS center, rp.pack_name AS pack, d.quantity, d.status, COALESCE(d.barangay,'') AS barangay
        FROM distributions d
        JOIN relief_centers rc ON rc.id=d.center_id
        JOIN relief_packs rp ON rp.id=d.pack_id
        $whereSql
        ORDER BY d.created_at DESC
        LIMIT ? OFFSET ?";
$stmt = $conn->prepare($sql);
if ($types !== '') {
    $bindTypes = $types.'ii';
    $bindParams = array_merge($params, [$perPage, $offset]);
    $stmt->bind_param($bindTypes, ...$bindParams);
} else {
    $stmt->bind_param('ii', $perPage, $offset);
}
$stmt->execute(); $list = $stmt->get_result();

// Details view
$view = null; $viewPacksAtCenter = [];
if (isset($_GET['view'])) {
    $vid = (int)$_GET['view'];
    $st = $conn->prepare("SELECT d.*, rc.name AS center_name, rp.pack_name FROM distributions d JOIN relief_centers rc ON rc.id=d.center_id JOIN relief_packs rp ON rp.id=d.pack_id WHERE d.id=?");
    $st->bind_param('i',$vid); $st->execute(); $view = $st->get_result()->fetch_assoc() ?: null;
}

require_once __DIR__ . '/includes/header.php';
?>

<div class="pt-3 pb-2 mb-3 border-bottom d-flex justify-content-between align-items-center">
  <h1 class="h2 text-primary-custom mb-0"><i class="fas fa-truck me-2"></i>Distributions</h1>
  <div class="d-flex gap-2">
    <a class="btn btn-outline-secondary" href="?<?php echo http_build_query(array_merge($_GET,['export'=>1])); ?>"><i class="fas fa-file-csv me-1"></i>Export CSV</a>
    <button class="btn btn-primary-custom" data-bs-toggle="offcanvas" data-bs-target="#distOffcanvas"><i class="fas fa-plus me-1"></i>New Distribution</button>
  </div>
  </div>

<?php if ($f=get_flash_d()): ?>
<div class="alert alert-<?php echo $f['t']==='success'?'success':'danger'; ?>"><?php echo htmlspecialchars($f['m']); ?></div>
<?php endif; ?>

<div class="row">
  <div class="col-lg-6">
    <div class="card mb-4">
      <div class="card-header"><strong>Distributions</strong></div>
      <div class="card-body">
        <form class="row g-2 mb-3" method="GET">
          <div class="col-md-4"><input class="form-control" name="q" placeholder="Search notes/barangay/user" value="<?php echo htmlspecialchars($q); ?>"></div>
          <div class="col-md-3">
            <select class="form-select" name="center">
              <option value="0">All Centers</option>
              <?php foreach($centers as $c): ?><option value="<?php echo (int)$c['id']; ?>" <?php echo $centerF===(int)$c['id']?'selected':''; ?>><?php echo htmlspecialchars($c['name']); ?></option><?php endforeach; ?>
            </select>
          </div>
          <div class="col-md-3">
            <select class="form-select" name="pack">
              <option value="0">All Packs</option>
              <?php foreach($packs as $p): ?><option value="<?php echo (int)$p['id']; ?>" <?php echo $packF===(int)$p['id']?'selected':''; ?>><?php echo htmlspecialchars($p['pack_name']); ?></option><?php endforeach; ?>
            </select>
          </div>
          <div class="col-md-2">
            <select class="form-select" name="status">
              <option value="">Any Status</option>
              <?php foreach(['Pending','Distributed','Cancelled'] as $s): ?>
                <option value="<?php echo $s; ?>" <?php echo $statusF===$s?'selected':''; ?>><?php echo $s; ?></option>
              <?php endforeach; ?>
            </select>
          </div>
          <div class="col-md-3"><input type="date" class="form-control" name="from" value="<?php echo htmlspecialchars($dateFrom); ?>" placeholder="From"></div>
          <div class="col-md-3"><input type="date" class="form-control" name="to" value="<?php echo htmlspecialchars($dateTo); ?>" placeholder="To"></div>
          <div class="col-md-3"><button class="btn btn-outline-primary w-100" type="submit"><i class="fas fa-filter me-1"></i>Filter</button></div>
          <div class="col-md-3"><a class="btn btn-outline-secondary w-100" href="distributions.php">Reset</a></div>
        </form>
        <div class="table-responsive">
          <table class="table table-hover mb-0">
            <thead class="table-light"><tr><th>Date</th><th>Center</th><th>Barangay</th><th>Pack</th><th>Qty</th><th>Status</th></tr></thead>
            <tbody>
              <?php if ($list->num_rows === 0): ?>
                <tr><td colspan="6" class="text-muted text-center p-3">No distributions found.</td></tr>
              <?php else: while($row=$list->fetch_assoc()): ?>
                <tr class="table-row-click" data-href="distributions.php?view=<?php echo (int)$row['id']; ?>" style="cursor:pointer;">
                  <td><?php echo htmlspecialchars($row['created_at']); ?></td>
                  <td><?php echo htmlspecialchars($row['center']); ?></td>
                  <td><?php echo htmlspecialchars($row['barangay']); ?></td>
                  <td><?php echo htmlspecialchars($row['pack']); ?></td>
                  <td><?php echo (int)$row['quantity']; ?></td>
                  <td><span class="badge bg-<?php echo $row['status']==='Distributed'?'success':($row['status']==='Pending'?'warning text-dark':'secondary'); ?>"><?php echo htmlspecialchars($row['status']); ?></span></td>
                </tr>
              <?php endwhile; endif; ?>
            </tbody>
          </table>
        </div>
        <?php if ($pages>1): ?>
        <nav class="mt-3">
          <ul class="pagination pagination-sm mb-0">
            <?php for($i=1;$i<=$pages;$i++): $qs = $_GET; $qs['p']=$i; ?>
              <li class="page-item <?php echo $i===$page?'active':''; ?>">
                <a class="page-link" href="?<?php echo http_build_query($qs); ?>"><?php echo $i; ?></a>
              </li>
            <?php endfor; ?>
          </ul>
        </nav>
        <?php endif; ?>
      </div>
    </div>
  </div>
  <div class="col-lg-6">
    <div class="card">
      <div class="card-header"><strong>Details</strong></div>
      <div class="card-body">
        <?php if (!$view): ?>
          <div class="text-muted">Select a distribution to view details and actions.</div>
        <?php else: ?>
          <div class="mb-2 small text-muted">ID #<?php echo (int)$view['id']; ?> • <?php echo htmlspecialchars($view['created_at']); ?> • by <?php echo htmlspecialchars($view['created_by']); ?></div>
          <h5 class="mb-1"><?php echo htmlspecialchars($view['center_name']); ?></h5>
          <div class="mb-2">Pack: <strong><?php echo htmlspecialchars($view['pack_name']); ?></strong> &times; <?php echo (int)$view['quantity']; ?></div>
          <div class="mb-2">Barangay: <?php echo htmlspecialchars((string)($view['barangay'] ?? '—')); ?></div>
          <div class="mb-2">Status: <span class="badge bg-<?php echo $view['status']==='Distributed'?'success':($view['status']==='Pending'?'warning text-dark':'secondary'); ?>"><?php echo htmlspecialchars($view['status']); ?></span></div>
          <?php if (!empty($view['notes'])): ?><div class="mb-3"><em>Notes:</em> <?php echo nl2br(htmlspecialchars($view['notes'])); ?></div><?php endif; ?>
          <div class="d-flex gap-2">
            <?php if ($view['status'] === 'Pending'): ?>
              <form method="POST" class="d-inline">
                <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(csrf_token()); ?>">
                <input type="hidden" name="action" value="mark_distributed">
                <input type="hidden" name="id" value="<?php echo (int)$view['id']; ?>">
                <button class="btn btn-success btn-sm" type="submit"><i class="fas fa-check me-1"></i>Mark Distributed</button>
              </form>
            <?php endif; ?>
            <?php if ($view['status'] !== 'Cancelled'): ?>
              <form method="POST" class="d-inline" onsubmit="return confirm('Cancel this distribution? This may restock the center.');">
                <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(csrf_token()); ?>">
                <input type="hidden" name="action" value="cancel_distribution">
                <input type="hidden" name="id" value="<?php echo (int)$view['id']; ?>">
                <input type="hidden" name="restock" value="1">
                <button class="btn btn-outline-danger btn-sm" type="submit"><i class="fas fa-times me-1"></i>Cancel</button>
              </form>
            <?php endif; ?>
          </div>
        <?php endif; ?>
      </div>
    </div>
  </div>
</div>

<!-- Offcanvas: New Distribution -->
<div class="offcanvas offcanvas-end" tabindex="-1" id="distOffcanvas">
  <div class="offcanvas-header">
    <h5 class="offcanvas-title">New Distribution</h5>
    <button class="btn-close" data-bs-dismiss="offcanvas"></button>
  </div>
  <div class="offcanvas-body">
    <form method="POST" action="">
      <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(csrf_token()); ?>">
      <input type="hidden" name="action" value="save_distribution">
      <div class="mb-3">
        <label class="form-label">Center *</label>
        <select class="form-select" name="center_id" required>
          <option value="">Select center</option>
          <?php foreach($centers as $c): ?>
            <option value="<?php echo (int)$c['id']; ?>" <?php echo ($prefCenter === (int)$c['id']) ? 'selected' : ''; ?>><?php echo htmlspecialchars($c['name']); ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="mb-3">
        <label class="form-label">Pack *</label>
        <select class="form-select" name="pack_id" required>
          <option value="">Select pack</option>
          <?php foreach($packs as $p): ?>
            <option value="<?php echo (int)$p['id']; ?>" <?php echo ($prefPack === (int)$p['id']) ? 'selected' : ''; ?>><?php echo htmlspecialchars($p['pack_name']); ?></option>
          <?php endforeach; ?>
        </select>
        <div class="form-text">Availability at center is verified on submit.</div>
      </div>
      <div class="row">
        <div class="col-md-6">
          <div class="mb-3">
            <label class="form-label">Quantity *</label>
            <input type="number" min="1" class="form-control" name="quantity" value="<?php echo ($prefQty>0)?$prefQty:1; ?>" required>
          </div>
        </div>
        <div class="col-md-6">
          <div class="mb-3">
            <label class="form-label">Status</label>
            <select class="form-select" name="status">
              <option value="Distributed" <?php echo ($prefStatus==='Distributed')?'selected':''; ?>>Distributed</option>
              <option value="Pending" <?php echo ($prefStatus==='Pending')?'selected':''; ?>>Pending</option>
            </select>
          </div>
        </div>
      </div>
      <div class="mb-3">
        <label class="form-label">Barangay (optional)</label>
        <select class="form-select" name="barangay">
          <option value="">Select barangay</option>
          <?php foreach($barangays as $b): ?>
            <option value="<?php echo htmlspecialchars($b); ?>" <?php echo ($prefBarangay!=='' && $prefBarangay===$b)?'selected':''; ?>><?php echo htmlspecialchars($b); ?></option>
          <?php endforeach; ?>
        </select>
        <?php if (empty($barangays)): ?>
          <div class="form-text">No barangays found. Add entries in Manage Barangay Liga or ensure residents have a barangay set.</div>
        <?php endif; ?>
      </div>
      <div class="mb-3">
        <label class="form-label">Notes</label>
        <textarea class="form-control" name="notes" rows="3" placeholder="Optional notes"></textarea>
      </div>
      <div class="d-flex gap-2">
        <button class="btn btn-primary-custom" type="submit"><i class="fas fa-save me-1"></i>Save</button>
        <button class="btn btn-secondary" type="button" data-bs-dismiss="offcanvas">Cancel</button>
      </div>
    </form>
  </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', ()=>{
  const params = new URLSearchParams(location.search);
  if (params.has('new')) {
    const el = document.getElementById('distOffcanvas');
    if (el) new bootstrap.Offcanvas(el).show();
  }
  // row navigation
  document.querySelectorAll('tr.table-row-click[data-href]').forEach(tr => {
    tr.addEventListener('click', (e) => {
      if (e.target.closest('a,button,form,input,select,textarea,label')) return;
      const href = tr.getAttribute('data-href');
      if (href) window.location.href = href;
    });
  });
});
</script>

<?php require_once __DIR__ . '/includes/footer.php'; ?>