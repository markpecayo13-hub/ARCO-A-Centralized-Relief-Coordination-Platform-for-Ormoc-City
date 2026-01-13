<?php
require_once __DIR__ . '/includes/session.php';
require_once __DIR__ . '/../dbconnect.php';
require_once __DIR__ . '/includes/db_utils.php';
liga_require_login();

$username = $_SESSION['brgyliga_username'];
$barangay = '';
if ($stmt = $conn->prepare('SELECT barangay_name FROM brgyliga WHERE username = ?')) {
  $stmt->bind_param('s', $username);
  $stmt->execute();
  $stmt->bind_result($barangay);
  $stmt->fetch();
  $stmt->close();
}

// Guard: ensure distributions table exists
$hasDist = false;
if ($res = $conn->query("SHOW TABLES LIKE 'distributions'")) { $hasDist = $res->num_rows > 0; $res->close(); }

// Filters (scoped to this barangay)
$q = trim((string)($_GET['q'] ?? ''));
$statusF = ($_GET['status'] ?? '');
$dateFrom = trim((string)($_GET['from'] ?? ''));
$dateTo = trim((string)($_GET['to'] ?? ''));
$centerF = (int)($_GET['center'] ?? 0);
$packF = (int)($_GET['pack'] ?? 0);
$export = isset($_GET['export']);

// Pagination
$page = max(1, (int)($_GET['p'] ?? 1));
$perPage = 10;
$offset = ($page - 1) * $perPage;

// Load centers and packs (for filter dropdowns)
$centers = [];
if ($res = $conn->query('SELECT id, name FROM relief_centers ORDER BY name')) { while($r=$res->fetch_assoc()) $centers[]=$r; }
$packs = [];
if ($res = $conn->query('SELECT id, pack_name FROM relief_packs ORDER BY pack_name')) { while($r=$res->fetch_assoc()) $packs[]=$r; }

// Build where with barangay scope
$where = ['d.barangay = ?'];
$types = 's';
$params = [$barangay];
if ($q !== '') { $where[] = "(d.notes LIKE CONCAT('%',?,'%') OR d.created_by LIKE CONCAT('%',?,'%'))"; $types.='ss'; $params[]=$q; $params[]=$q; }
if (in_array($statusF, ['Pending','Distributed','Cancelled'], true)) { $where[]='d.status=?'; $types.='s'; $params[]=$statusF; }
if ($dateFrom !== '') { $where[]='DATE(d.created_at) >= ?'; $types.='s'; $params[]=$dateFrom; }
if ($dateTo !== '') { $where[]='DATE(d.created_at) <= ?'; $types.='s'; $params[]=$dateTo; }
if ($centerF > 0) { $where[]='d.center_id = ?'; $types.='i'; $params[]=$centerF; }
if ($packF > 0) { $where[]='d.pack_id = ?'; $types.='i'; $params[]=$packF; }
$whereSql = $where ? ('WHERE '.implode(' AND ', $where)) : '';

// Count
$total = 0; $pages = 1;
if ($hasDist) {
  $sqlCount = "SELECT COUNT(*) AS cnt FROM distributions d $whereSql";
  $stmtC = $conn->prepare($sqlCount);
  if ($types !== '') { $stmtC->bind_param($types, ...$params); }
  $stmtC->execute(); $total = (int)($stmtC->get_result()->fetch_assoc()['cnt'] ?? 0);
  $pages = max(1, (int)ceil($total / $perPage));
  if ($page > $pages) { $page = $pages; $offset = ($page - 1) * $perPage; }
}

// CSV export
if ($hasDist && $export) {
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
  header('Content-Disposition: attachment; filename="barangay_distributions.csv"');
  $out = fopen('php://output','w');
  fputcsv($out, ['ID','Date','Center','Pack','Qty','Status','Barangay','Created By','Notes']);
  while($row = $res->fetch_assoc()){
      fputcsv($out, [$row['id'],$row['created_at'],$row['center'],$row['pack'],$row['quantity'],$row['status'],$row['barangay'],$row['created_by'],$row['notes']]);
  }
  fclose($out); exit;
}

// Page list
$list = null;
if ($hasDist) {
  $sql = "SELECT d.id, d.created_at, rc.name AS center, rp.pack_name AS pack, d.quantity, d.status
          FROM distributions d
          JOIN relief_centers rc ON rc.id=d.center_id
          JOIN relief_packs rp ON rp.id=d.pack_id
          $whereSql
          ORDER BY d.created_at DESC
          LIMIT ? OFFSET ?";
  $stmt = $conn->prepare($sql);
  if ($types !== '') { $bindTypes = $types.'ii'; $bindParams = array_merge($params, [$perPage, $offset]); $stmt->bind_param($bindTypes, ...$bindParams); }
  else { $stmt->bind_param('ii', $perPage, $offset); }
  $stmt->execute(); $list = $stmt->get_result();
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1" />
  <title>Distributions — Barangay LIGA</title>
  <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet" />
  <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css" rel="stylesheet" />
  <style>
    body {
      background: linear-gradient(120deg, #e0e7ff 0%, #f8fafc 100%);
      min-height: 100vh;
      font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif;
    }
    .navbar-gradient {
      background: linear-gradient(90deg, #4f46e5 0%, #764ba2 100%) !important;
    }
    .dist-card {
      box-shadow: 0 4px 24px rgba(102,126,234,0.12), 0 1.5px 6px rgba(118,75,162,0.10);
      border-radius: 18px;
      border: 1px solid #e0e7ff;
      background: #fff;
      margin-bottom: 2rem;
    }
    .dist-header {
      background: linear-gradient(90deg, #667eea 0%, #764ba2 100%);
      color: #fff;
      border-radius: 18px 18px 0 0;
      padding: 1rem 1.5rem;
      margin-bottom: 0;
      border-bottom: none;
      font-size: 1.2rem;
      font-weight: 600;
      display: flex;
      justify-content: space-between;
      align-items: center;
    }
    .export-btn {
      background: #4f46e5;
      color: #fff !important;
      border: 1px solid #3b3fc4;
      border-radius: 6px;
      font-weight: 500;
      box-shadow: 0 1px 4px rgba(102,126,234,0.08);
      padding: 0.45rem 1.1rem;
      transition: background 0.2s, border 0.2s;
    }
    .export-btn:hover {
      background: #3b3fc4;
      color: #fff !important;
      border: 1px solid #2c2f8d;
    }
    .dist-table th {
      background: #eef2ff;
      color: #4f46e5;
      font-weight: 600;
      border-top: none;
    }
    .dist-table td {
      vertical-align: middle;
    }
    .dist-table tr:hover {
      background: #f3f4f6;
    }
  </style>
</head>
<body>
  <nav class="navbar navbar-expand-lg navbar-dark navbar-gradient">
    <div class="container-fluid">
      <a class="navbar-brand" href="#"><i class="fa fa-truck me-2"></i>Distributions</a>
      <div class="d-flex align-items-center gap-2">
        <span class="text-white-50 small d-none d-md-inline"><?=$barangay!==''?('Barangay: '.htmlspecialchars($barangay)):'&nbsp;'?></span>
      </div>
    </div>
  </nav>

  <div class="container my-4">
    <div class="d-flex justify-content-between align-items-center mb-3">
      <div class="d-flex align-items-center gap-2">
        <a href="dashboard.php" class="btn btn-outline-secondary"><i class="fa fa-arrow-left me-1"></i>Back to Dashboard</a>
        <h3 class="mb-0 text-primary-custom"><i class="fa fa-truck me-2"></i>Distributions — <?= htmlspecialchars($barangay) ?></h3>
      </div>
    </div>
    <?php if (!$hasDist): ?>
      <div class="alert alert-warning">Distributions feature is not available at the moment.</div>
    <?php else: ?>
      <div class="dist-card">
        <div class="dist-header">
          <span>View Distributions</span>
          <a class="export-btn" href="?<?=http_build_query(array_merge($_GET,['export'=>1]))?>"><i class="fas fa-file-csv me-1"></i>Export CSV</a>
        </div>
        <div class="card-body">
          <form class="row g-2 mb-3" method="GET">
            <div class="col-md-4">
              <input class="form-control" name="q" placeholder="Search notes/creator" value="<?=htmlspecialchars($q)?>">
            </div>
            <div class="col-md-2">
              <select class="form-select" name="status">
                <option value="">Any Status</option>
                <?php foreach(['Pending','Distributed','Cancelled'] as $s): ?>
                  <option value="<?=$s?>" <?=($statusF===$s)?'selected':''?>><?=$s?></option>
                <?php endforeach; ?>
              </select>
            </div>
            <div class="col-md-2">
              <select class="form-select" name="center">
                <option value="0">All Centers</option>
                <?php foreach($centers as $c): ?><option value="<?=$c['id']?>" <?=($centerF===(int)$c['id'])?'selected':''?>><?=htmlspecialchars($c['name'])?></option><?php endforeach; ?>
              </select>
            </div>
            <div class="col-md-2">
              <select class="form-select" name="pack">
                <option value="0">All Packs</option>
                <?php foreach($packs as $p): ?><option value="<?=$p['id']?>" <?=($packF===(int)$p['id'])?'selected':''?>><?=htmlspecialchars($p['pack_name'])?></option><?php endforeach; ?>
              </select>
            </div>
            <div class="col-md-2"><input type="date" class="form-control" name="from" value="<?=htmlspecialchars($dateFrom)?>"></div>
            <div class="col-md-2"><input type="date" class="form-control" name="to" value="<?=htmlspecialchars($dateTo)?>"></div>
            <div class="col-md-2"><button class="btn btn-outline-primary w-100" type="submit"><i class="fas fa-filter me-1"></i>Filter</button></div>
            <div class="col-md-2"><a class="btn btn-outline-secondary w-100" href="distributions.php">Reset</a></div>
          </form>

          <div class="table-responsive">
            <table class="table table-hover mb-0 dist-table">
              <thead class="table-light"><tr><th>Date</th><th>Center</th><th>Pack</th><th>Qty</th><th>Status</th></tr></thead>
              <tbody>
                <?php if (!$list || $list->num_rows === 0): ?>
                  <tr><td colspan="5" class="text-center text-muted p-3">No distributions found.</td></tr>
                <?php else: while($row=$list->fetch_assoc()): ?>
                  <tr>
                    <td><?=htmlspecialchars($row['created_at'])?></td>
                    <td><?=htmlspecialchars($row['center'])?></td>
                    <td><?=htmlspecialchars($row['pack'])?></td>
                    <td><?= (int)$row['quantity'] ?></td>
                    <td><span class="badge bg-<?=(($row['status']==='Distributed')?'primary':(($row['status']==='Pending')?'warning text-dark':'secondary'))?>"><?=(htmlspecialchars($row['status']))?></span></td>
                  </tr>
                <?php endwhile; endif; ?>
              </tbody>
            </table>
          </div>

          <?php if ($pages>1): ?>
          <nav class="mt-3">
            <ul class="pagination pagination-sm mb-0">
              <?php for($i=1;$i<=$pages;$i++): $qs = $_GET; $qs['p']=$i; ?>
                <li class="page-item <?=($i===$page)?'active':''?>"><a class="page-link" href="?<?=http_build_query($qs)?>"><?=$i?></a></li>
              <?php endfor; ?>
            </ul>
          </nav>
          <?php endif; ?>
        </div>
      </div>
    <?php endif; ?>
  </div>

  <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>
