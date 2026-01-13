<?php
session_start();
require_once __DIR__ . '/../dbconnect.php';

function ensure_registration_requests_schema($conn) {
    $conn->query("CREATE TABLE IF NOT EXISTS resident_registration_requests (
        id INT AUTO_INCREMENT PRIMARY KEY,
        full_name VARCHAR(255) NOT NULL,
        email VARCHAR(255),
        contact_number VARCHAR(100),
        address TEXT,
        barangay VARCHAR(255) NOT NULL,
        residency_type VARCHAR(50),
        status ENUM('pending','approved','rejected') DEFAULT 'pending',
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}

function ensure_residents_residency_type($conn) {
    $res = $conn->query("SHOW COLUMNS FROM residents LIKE 'residency_type'");
    if ($res && $res->num_rows === 0) {
        $conn->query("ALTER TABLE residents ADD COLUMN residency_type VARCHAR(50) NULL");
    }
}

ensure_registration_requests_schema($conn);
ensure_residents_residency_type($conn);

// Ensure date columns exist gracefully (best-effort; ignore failures)
try {
    $c = $conn->query("SHOW COLUMNS FROM resident_registration_requests LIKE 'created_at'");
    if ($c && $c->num_rows===0) {
        $conn->query("ALTER TABLE resident_registration_requests ADD COLUMN created_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP AFTER status");
    }
    if ($c) $c->close();
    $u = $conn->query("SHOW COLUMNS FROM resident_registration_requests LIKE 'updated_at'");
    if ($u && $u->num_rows===0) {
        $conn->query("ALTER TABLE resident_registration_requests ADD COLUMN updated_at TIMESTAMP NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP AFTER created_at");
    }
    if ($u) $u->close();
} catch (Throwable $e) { /* non-fatal if ALTER fails */ }

$status = isset($_GET['status']) ? $_GET['status'] : '';
$barangayFilter = isset($_GET['barangay']) ? trim($_GET['barangay']) : '';
$q = isset($_GET['q']) ? trim($_GET['q']) : '';

$where = [];
$params = [];
// Discover columns early for WHERE building
$colMapEarly = [];
$colsAllEarly = $conn->query("SHOW COLUMNS FROM resident_registration_requests");
if ($colsAllEarly) { while ($c = $colsAllEarly->fetch_assoc()) { $colMapEarly[strtolower($c['Field'])] = $c['Field']; } $colsAllEarly->close(); }
$hasFirstEarly = isset($colMapEarly['first_name']);
$hasLastEarly = isset($colMapEarly['last_name']);
$nameColEarly = $colMapEarly['full_name'] ?? ($colMapEarly['applicant_name'] ?? ($colMapEarly['name'] ?? ($colMapEarly['resident_name'] ?? ($colMapEarly['username'] ?? null))));
$emailColEarly = $colMapEarly['email'] ?? ($colMapEarly['email_address'] ?? ($colMapEarly['contact_email'] ?? null));
$contactColEarly = $colMapEarly['contact_number'] ?? ($colMapEarly['phone'] ?? ($colMapEarly['phone_number'] ?? ($colMapEarly['mobile'] ?? ($colMapEarly['contact'] ?? null))));
$statusColEarly = $colMapEarly['status'] ?? ($colMapEarly['request_status'] ?? ($colMapEarly['approval_status'] ?? ($colMapEarly['state'] ?? ($colMapEarly['current_status'] ?? null))));
if ($statusColEarly && in_array($status, ['pending','approved','rejected'])) {
    $where[] = "LOWER(`$statusColEarly`) = ?";
    $params[] = $status;
}
$requestsBarangayCol = null;
// detect available barangay-like column in registration requests table
$colsRes = $conn->query("SHOW COLUMNS FROM resident_registration_requests");
if ($colsRes) {
    $have = [];
    while ($c = $colsRes->fetch_assoc()) { $have[strtolower($c['Field'])] = true; }
    foreach (['barangay','barangay_name','brgy','barangay_id'] as $cand) {
        if (!empty($have[$cand])) { $requestsBarangayCol = $cand; break; }
    }
}
if ($barangayFilter !== '' && $requestsBarangayCol) {
    $where[] = "$requestsBarangayCol = ?";
    $params[] = $barangayFilter;
}
if ($q !== '') {
    $likeParts = [];
    $qLike = "%$q%";
    if ($hasFirstEarly && $hasLastEarly) {
        $likeParts[] = "CONCAT_WS(' ', IFNULL(`".$colMapEarly['first_name']."`,''), IFNULL(`".$colMapEarly['last_name']."`,'')) LIKE ?"; $params[] = $qLike;
    } elseif ($hasFirstEarly) {
        $likeParts[] = "`".$colMapEarly['first_name']."` LIKE ?"; $params[] = $qLike;
    } elseif ($hasLastEarly) {
        $likeParts[] = "`".$colMapEarly['last_name']."` LIKE ?"; $params[] = $qLike;
    }
    elseif ($nameColEarly) { $likeParts[] = "`$nameColEarly` LIKE ?"; $params[] = $qLike; }
    if ($emailColEarly) { $likeParts[] = "`$emailColEarly` LIKE ?"; $params[] = $qLike; }
    if ($contactColEarly) { $likeParts[] = "`$contactColEarly` LIKE ?"; $params[] = $qLike; }
    if ($likeParts) { $where[] = '('.implode(' OR ', $likeParts).')'; }
}

$whereSql = count($where) ? ('WHERE ' . implode(' AND ', $where)) : '';

// Fetch distinct barangays for filter dropdown (prefer authoritative list; fall back safely)
$barangays = [];
// Try brgyliga Active list if available
$tblCheck = $conn->query("SHOW TABLES LIKE 'brgyliga'");
if ($tblCheck && $tblCheck->num_rows) {
    // Use barangay_name as canonical column name based on existing admin pages
    $r2 = $conn->query("SELECT barangay_name AS name FROM brgyliga WHERE status='Active' ORDER BY barangay_name ASC");
    if ($r2) { while ($row = $r2->fetch_assoc()) $barangays[] = $row['name']; }
}
// If no brgyliga or empty, try distinct from requests table using detected column
if (!$barangays && $requestsBarangayCol) {
    $r3 = $conn->query("SELECT DISTINCT `$requestsBarangayCol` AS name FROM resident_registration_requests ORDER BY name ASC");
    if ($r3) { while ($row = $r3->fetch_assoc()) { if ($row['name']!=='') $barangays[] = $row['name']; } }
}

// Pagination
$page = max(1, intval($_GET['page'] ?? 1));
$perPage = 20;
$offset = ($page - 1) * $perPage;

// Count total
$countSql = "SELECT COUNT(*) as cnt FROM resident_registration_requests $whereSql";
$stmt = $conn->prepare($countSql);
if ($params) {
    $types = str_repeat('s', count($params));
    $bind = [];
    $bind[] = &$types;
    foreach ($params as $k => $v) { $params[$k] = (string)$v; $bind[] = &$params[$k]; }
    call_user_func_array([$stmt, 'bind_param'], $bind);
}
$stmt->execute();
$total = 0;
$rs = $stmt->get_result();
if ($rs) { $row = $rs->fetch_assoc(); $total = intval($row['cnt'] ?? 0); }
$stmt->close();

// Fetch page
$orderCol = 'id';
$colsForOrder = $conn->query("SHOW COLUMNS FROM resident_registration_requests");
if ($colsForOrder) {
    $map = [];
    while ($c = $colsForOrder->fetch_assoc()) { $map[strtolower($c['Field'])] = $c['Field']; }
    foreach(['created_at','submitted_at','date_created','request_date','timestamp','createdon','createdtime','created'] as $cand){
        if (isset($map[$cand])) { $orderCol = $map[$cand]; break; }
    }
    $colsForOrder->close();
}
$sql = "SELECT * FROM resident_registration_requests $whereSql ORDER BY `$orderCol` DESC LIMIT ? OFFSET ?";
$stmt = $conn->prepare($sql);
$types = ($params ? str_repeat('s', count($params)) : '') . 'ii';
$bind = [];
$bind[] = &$types;
if ($params) {
    foreach ($params as $k => $v) { $params[$k] = (string)$v; $bind[] = &$params[$k]; }
}
$bind[] = &$perPage;
$bind[] = &$offset;
call_user_func_array([$stmt, 'bind_param'], $bind);
$stmt->execute();
$rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$stmt->close();

// Helper for safe output
function h($s){ return htmlspecialchars($s ?? '', ENT_QUOTES, 'UTF-8'); }

// Discover available columns for flexible rendering
$colMap = [];
$colsAll = $conn->query("SHOW COLUMNS FROM resident_registration_requests");
if ($colsAll) { while ($c = $colsAll->fetch_assoc()) { $colMap[strtolower($c['Field'])] = $c['Field']; } $colsAll->close(); }

$hasFirst = isset($colMap['first_name']);
$hasLast = isset($colMap['last_name']);
$nameCol = $colMap['full_name'] ?? ($colMap['applicant_name'] ?? ($colMap['name'] ?? ($colMap['resident_name'] ?? ($colMap['username'] ?? null))));
$emailCol = $colMap['email'] ?? ($colMap['email_address'] ?? ($colMap['contact_email'] ?? null));
$contactCol = $colMap['contact_number'] ?? ($colMap['phone'] ?? ($colMap['phone_number'] ?? ($colMap['mobile'] ?? ($colMap['contact'] ?? null))));
$statusCol = $colMap['status'] ?? ($colMap['request_status'] ?? ($colMap['approval_status'] ?? ($colMap['state'] ?? ($colMap['current_status'] ?? null))));
$reviewedByCol = $colMap['reviewed_by'] ?? ($colMap['approved_by'] ?? null);
$approvedBrgyCol = $colMap['approved_by_barangay'] ?? ($colMap['approved_by_barangay_name'] ?? null);

// Build reviewer -> barangay map if needed
$reviewerBrgy = [];
if ($reviewedByCol) {
    $usernames = [];
    foreach ($rows as $r) { $u = trim((string)($r[$reviewedByCol] ?? '')); if ($u!=='') $usernames[$u] = true; }
    if ($usernames) {
        $in = implode(',', array_fill(0, count($usernames), '?'));
        $sqlRB = "SELECT username, barangay_name FROM brgyliga WHERE username IN ($in)";
        if ($stRB = $conn->prepare($sqlRB)) {
            // bind dynamic IN list
            $types = str_repeat('s', count($usernames));
            $bind = []; $bind[] = &$types; $vals = array_keys($usernames);
            foreach ($vals as $k => $v) { $vals[$k] = (string)$v; $bind[] = &$vals[$k]; }
            call_user_func_array([$stRB,'bind_param'], $bind);
            $stRB->execute(); $resRB = $stRB->get_result();
            while ($row = $resRB->fetch_assoc()) { $reviewerBrgy[$row['username']] = $row['barangay_name']; }
            $stRB->close();
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Registration Requests - Admin</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css" rel="stylesheet">
</head>
<body>
<?php include __DIR__ . '/includes/header.php'; ?>
<div class="container py-4">
    <div class="d-flex align-items-center mb-3">
        <h3 class="mb-0"><i class="fa-solid fa-user-check me-2"></i>Registration Requests</h3>
    </div>
    <form class="row g-2 align-items-end mb-3" method="get">
        <div class="col-sm-3">
            <label class="form-label">Status</label>
            <select name="status" class="form-select">
                <option value="">All</option>
                <option value="pending" <?= $status==='pending'?'selected':'' ?>>Pending</option>
                <option value="approved" <?= $status==='approved'?'selected':'' ?>>Approved</option>
                <option value="rejected" <?= $status==='rejected'?'selected':'' ?>>Rejected</option>
            </select>
        </div>
        <div class="col-sm-3">
            <label class="form-label">Barangay</label>
            <select name="barangay" class="form-select" <?= $requestsBarangayCol? '':'disabled' ?> >
                <option value="">All</option>
                <?php foreach($barangays as $b): ?>
                    <option value="<?= h($b) ?>" <?= $barangayFilter===$b?'selected':'' ?>><?= h($b) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="col-sm-4">
            <label class="form-label">Search</label>
            <input type="text" class="form-control" name="q" value="<?= h($q) ?>" placeholder="Name, email or contact...">
        </div>
        <div class="col-sm-2">
            <button class="btn btn-primary w-100" type="submit"><i class="fa-solid fa-magnifying-glass me-1"></i>Filter</button>
        </div>
    </form>

    <div class="table-responsive">
        <table class="table table-striped table-bordered align-middle">
            <thead class="table-light">
                <tr>
                    <th>#</th>
                    <th>Submitted</th>
                    <th>Full Name</th>
                    <th>Barangay</th>
                    <th>Residency</th>
                    <th>Email</th>
                    <th>Contact</th>
                    <th>Status</th>
                    <th>Approved By</th>
                </tr>
            </thead>
            <tbody>
                <?php if (!$rows): ?>
                    <tr><td colspan="9" class="text-center text-muted">No requests found.</td></tr>
                <?php else: ?>
                    <?php foreach($rows as $i => $r): ?>
                        <tr>
                            <td><?= $offset + $i + 1 ?></td>
                            <td><?= h(($orderCol!=='id') ? ($r[$orderCol] ?? '') : '-') ?></td>
                            <td>
                                <?php
                                $dispName = '';
                                if ($hasFirst || $hasLast) {
                                    $dispName = trim(($r[$colMap['first_name'] ?? ''] ?? '').' '.($r[$colMap['last_name'] ?? ''] ?? ''));
                                }
                                if ($dispName==='') { $dispName = (string)($nameCol ? ($r[$nameCol] ?? '') : ''); }
                                echo h($dispName);
                                ?>
                            </td>
                            <td><?= h($requestsBarangayCol ? ($r[$requestsBarangayCol] ?? '') : '-') ?></td>
                            <td><?= h($r['residency_type'] ?? '') ?></td>
                            <td><?= h($emailCol ? ($r[$emailCol] ?? '') : '') ?></td>
                            <td><?= h($contactCol ? ($r[$contactCol] ?? '') : '') ?></td>
                            <td>
                                <?php
                                    $rawStatus = (string)($statusCol ? ($r[$statusCol] ?? '') : '');
                                    $s = strtolower(trim($rawStatus));
                                    $norm = 'Pending';
                                    if (in_array($s, ['approved','approve','confirmed','confirm','accepted','ok','active'], true)) $norm='Approved';
                                    elseif (in_array($s, ['rejected','reject','declined','denied','disapproved'], true)) $norm='Rejected';
                                ?>
                                <span class="badge <?php echo $norm==='Approved'?'bg-success':($norm==='Rejected'?'bg-secondary':'bg-warning text-dark'); ?>"><?php echo h($norm); ?></span>
                            </td>
                            <td>
                                <?php
                                  $appr = '';
                                  if ($approvedBrgyCol) { $appr = (string)($r[$approvedBrgyCol] ?? ''); }
                                  if ($appr==='') {
                                      if ($reviewedByCol) {
                                          $rv = (string)($r[$reviewedByCol] ?? '');
                                          $appr = $rv && isset($reviewerBrgy[$rv]) ? $reviewerBrgy[$rv] : '';
                                      }
                                  }
                                  echo h($appr !== '' ? $appr : '-');
                                ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>

    <?php if ($total > $perPage):
        $totalPages = (int)ceil($total / $perPage);
    ?>
    <nav>
        <ul class="pagination">
            <?php for($p=1;$p<=$totalPages;$p++):
                $qs = $_GET; $qs['page']=$p; $href = '?' . http_build_query($qs);
            ?>
                <li class="page-item <?= $p===$page?'active':'' ?>">
                    <a class="page-link" href="<?= h($href) ?>"><?= $p ?></a>
                </li>
            <?php endfor; ?>
        </ul>
    </nav>
    <?php endif; ?>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>
<?php // EOF