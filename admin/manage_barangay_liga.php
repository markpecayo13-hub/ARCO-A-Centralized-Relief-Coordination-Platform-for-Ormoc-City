<?php
require_once __DIR__ . '/session.php';
admin_require_login();
require_once __DIR__ . '/../dbconnect.php';

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

function require_csrf_or_redirect_simple() {
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $tok = isset($_POST['csrf_token']) ? $_POST['csrf_token'] : '';
        if (!csrf_validate($tok)) {
            header('Location: manage_barangay_liga.php?e=csrf');
            exit();
        }
    }
}

// Helpers
function sanitize($s) { return trim($s ?? ''); }
function admin_table_exists(mysqli $conn, string $table): bool {
  $esc = $conn->real_escape_string($table);
  $res = $conn->query("SHOW TABLES LIKE '".$esc."'");
  $ok = $res && $res->num_rows > 0; if ($res) $res->close();
  return $ok;
}

function ensure_announcements_schema(mysqli $conn): bool {
  // Create table if missing; add minimal helpful index
  if (!admin_table_exists($conn, 'barangay_announcements')) {
    $sql = "CREATE TABLE `barangay_announcements` (\n".
         "  `id` INT AUTO_INCREMENT PRIMARY KEY,\n".
         "  `barangay_name` VARCHAR(100) NOT NULL,\n".
         "  `title` VARCHAR(255) NOT NULL,\n".
         "  `message` TEXT NOT NULL,\n".
         "  `posted_by` VARCHAR(100) NOT NULL,\n".
         "  `posted_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,\n".
         "  INDEX `idx_brg_posted` (`barangay_name`, `posted_at`)\n".
         ") ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";
    if (!$conn->query($sql)) { return false; }
  }
  return true;
}

// Handle POST actions
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf_or_redirect_simple();
    $action = isset($_POST['action']) ? $_POST['action'] : '';

  if ($action === 'create') {
        $barangay_name = sanitize($_POST['barangay_name']);
        $full_name = sanitize($_POST['full_name']);
        $username = sanitize($_POST['username']);
        $password = sanitize($_POST['password']);
        $contact_number = sanitize($_POST['contact_number']);
        $email = sanitize($_POST['email']);
        $status = sanitize($_POST['status']);
        if ($barangay_name !== '' && $full_name !== '' && $username !== '' && $password !== '') {
            // Use password_hash for better security
            $hash = password_hash($password, PASSWORD_BCRYPT);
      try {
        $stmt = $conn->prepare('INSERT INTO brgyliga (barangay_name, full_name, username, password, contact_number, email, status) VALUES (?,?,?,?,?,?,?)');
        $stmt->bind_param('sssssss', $barangay_name, $full_name, $username, $hash, $contact_number, $email, $status);
        $stmt->execute();
        header('Location: manage_barangay_liga.php?ok=1');
      } catch (mysqli_sql_exception $e) {
        $code = (int)$e->getCode(); $msg = $e->getMessage();
        if ($code === 1062) {
          $err = (stripos($msg, "username") !== false) ? 'duplicate_username' : ((stripos($msg, "barangay") !== false) ? 'duplicate_barangay' : 'duplicate');
          header('Location: manage_barangay_liga.php?err='.$err);
        } else {
          header('Location: manage_barangay_liga.php?err=db');
        }
      }
            exit();
        } else {
            header('Location: manage_barangay_liga.php?err=missing');
            exit();
        }
    }
    if ($action === 'update') {
        $id = (int)($_POST['id'] ?? 0);
        $barangay_name = sanitize($_POST['barangay_name']);
        $full_name = sanitize($_POST['full_name']);
        $username = sanitize($_POST['username']);
        $password = sanitize($_POST['password']);
        $contact_number = sanitize($_POST['contact_number']);
        $email = sanitize($_POST['email']);
        $status = sanitize($_POST['status']);
        if ($id > 0 && $barangay_name !== '' && $full_name !== '' && $username !== '') {
      try {
        if ($password !== '') {
          $hash = password_hash($password, PASSWORD_BCRYPT);
          $stmt = $conn->prepare('UPDATE brgyliga SET barangay_name=?, full_name=?, username=?, password=?, contact_number=?, email=?, status=? WHERE id=?');
          $stmt->bind_param('sssssssi', $barangay_name, $full_name, $username, $hash, $contact_number, $email, $status, $id);
        } else {
          $stmt = $conn->prepare('UPDATE brgyliga SET barangay_name=?, full_name=?, username=?, contact_number=?, email=?, status=? WHERE id=?');
          $stmt->bind_param('ssssssi', $barangay_name, $full_name, $username, $contact_number, $email, $status, $id);
        }
        $stmt->execute();
        header('Location: manage_barangay_liga.php?ok=1');
      } catch (mysqli_sql_exception $e) {
        $code = (int)$e->getCode(); $msg = $e->getMessage();
        if ($code === 1062) {
          $err = (stripos($msg, "username") !== false) ? 'duplicate_username' : ((stripos($msg, "barangay") !== false) ? 'duplicate_barangay' : 'duplicate');
          header('Location: manage_barangay_liga.php?err='.$err);
        } else {
          header('Location: manage_barangay_liga.php?err=db');
        }
      }
            exit();
        } else {
            header('Location: manage_barangay_liga.php?err=badinput');
            exit();
        }
    }
    if ($action === 'delete') {
        $id = (int)($_POST['id'] ?? 0);
        if ($id > 0) {
            $stmt = $conn->prepare('DELETE FROM brgyliga WHERE id=?');
            $stmt->bind_param('i', $id);
            $stmt->execute();
            header('Location: manage_barangay_liga.php?ok=1');
            exit();
        }
        header('Location: manage_barangay_liga.php?err=badid');
        exit();
    }
  if ($action === 'enable_announcements') {
    try {
      $ok = ensure_announcements_schema($conn);
      header('Location: manage_barangay_liga.php?feature=announcements&'.($ok?'ok=1':'err=db'));
    } catch (Throwable $e) {
      header('Location: manage_barangay_liga.php?feature=announcements&err=db');
    }
    exit();
  }
}

// Filters and pagination
$q = isset($_GET['q']) ? trim($_GET['q']) : '';
$f_status = isset($_GET['status']) ? trim($_GET['status']) : '';
$page = max(1, (int)($_GET['page'] ?? 1));
$perPage = max(5, min(50, (int)($_GET['per'] ?? 10)));
$offset = ($page-1)*$perPage;

// Barangay list for datalist (from residents)
$barangayOptions = [];
$resOpt = $conn->query("SELECT DISTINCT barangay FROM residents WHERE barangay IS NOT NULL AND barangay<>'' ORDER BY barangay");
if ($resOpt) { while ($o = $resOpt->fetch_assoc()) { $barangayOptions[] = $o['barangay']; } }

// Build WHERE
$where = [];
$params = [];
$types = '';
if ($q !== '') {
  $where[] = "(barangay_name LIKE CONCAT('%', ?, '%') OR full_name LIKE CONCAT('%', ?, '%') OR username LIKE CONCAT('%', ?, '%') OR email LIKE CONCAT('%', ?, '%'))";
  $params = array_merge($params, [$q, $q, $q, $q]); $types .= 'ssss';
}
if ($f_status !== '') { $where[] = "status = ?"; $params[] = $f_status; $types .= 's'; }
$whereSql = empty($where) ? '' : ('WHERE '.implode(' AND ', $where));

// Count
$stmtC = $conn->prepare("SELECT COUNT(*) cnt FROM brgyliga $whereSql");
if (!empty($params)) { $stmtC->bind_param($types, ...$params); }
$stmtC->execute(); $rc = $stmtC->get_result(); $total = (int)($rc && ($x=$rc->fetch_assoc()) ? $x['cnt'] : 0);

// Fetch list
$stmtL = $conn->prepare("SELECT id, barangay_name, full_name, username, contact_number, email, status, created_at FROM brgyliga $whereSql ORDER BY barangay_name, username LIMIT ? OFFSET ?");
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

// CSV export respecting current filters (must be before any HTML output)
if (isset($_GET['export']) && $_GET['export'] === 'liga') {
  $stmtE = $conn->prepare("SELECT barangay_name, full_name, username, contact_number, email, status, created_at FROM brgyliga $whereSql ORDER BY barangay_name, username");
  if (!empty($params)) {
    $bindParams = array_merge(array($types), $params);
    $refs = [];
    foreach ($bindParams as $k => $v) { $refs[$k] = &$bindParams[$k]; }
    call_user_func_array(array($stmtE, 'bind_param'), $refs);
  }
  $stmtE->execute(); $resE = $stmtE->get_result();
  header('Content-Type: text/csv'); header('Content-Disposition: attachment; filename=barangay_liga_accounts.csv');
  $out = fopen('php://output','w'); fputcsv($out, array('Barangay','Representative','Username','Contact','Email','Status','Created'));
  while ($resE && ($r = $resE->fetch_assoc())) { fputcsv($out, array($r['barangay_name'],$r['full_name'],$r['username'],$r['contact_number'],$r['email'],$r['status'],$r['created_at'])); }
  fclose($out); exit();
}

require_once __DIR__ . '/includes/header.php';
?>

<div class="d-flex justify-content-between flex-wrap flex-md-nowrap align-items-center pt-3 pb-2 mb-3 border-bottom">
  <h1 class="h2 text-primary-custom"><i class="fas fa-users-cog me-2"></i>Manage Barangay Liga</h1>
  <div class="small text-muted">Barangay-centric accounts; emphasize the representative</div>
  
</div>


<?php if (isset($_GET['ok'])) { ?>
  <div class="alert alert-success">Changes saved successfully.</div>
<?php } else if (isset($_GET['err'])) { $err = $_GET['err']; $msg = 'Action failed.';
  if ($err==='duplicate_username') $msg = 'Username already exists. Please choose another.';
  else if ($err==='duplicate_barangay') $msg = 'A representative for this barangay already exists.';
  else if ($err==='missing') $msg = 'Please complete all required fields.';
  else if ($err==='badinput') $msg = 'Invalid input. Please review and try again.';
  else if ($err==='badid') $msg = 'Record not found or invalid ID.';
  else if ($err==='db') $msg = 'Database error. Please try again.';
?>
  <div class="alert alert-warning mb-3"><?php echo htmlspecialchars($msg); ?></div>
<?php } ?>

<div class="card">
  <div class="card-header d-flex flex-wrap gap-2 justify-content-between align-items-center">
    <strong>Barangay LIGA Accounts</strong>
    <form class="d-flex gap-2" method="GET">
      <input type="text" class="form-control form-control-sm" name="q" placeholder="Search barangay/representative/username/email" value="<?php echo htmlspecialchars($q); ?>" style="min-width: 280px;">
      <select class="form-select form-select-sm" name="status" style="max-width: 160px;">
        <option value="">All Statuses</option>
        <option value="Active" <?php echo ($f_status==='Active')?'selected':''; ?>>Active</option>
        <option value="Inactive" <?php echo ($f_status==='Inactive')?'selected':''; ?>>Inactive</option>
      </select>
      <button class="btn btn-outline-primary btn-sm" type="submit"><i class="fas fa-search"></i></button>
      <?php $qe = $_GET; $qe['export']='liga'; unset($qe['page']); $exportUrl = 'manage_barangay_liga.php?'.http_build_query($qe); ?>
      <a class="btn btn-outline-secondary btn-sm" href="<?php echo htmlspecialchars($exportUrl); ?>"><i class="fas fa-file-csv me-1"></i>Export CSV</a>
  <a class="btn btn-secondary btn-sm" href="manage_barangay_liga.php"><i class="fas fa-undo me-1"></i>Reset</a>
    </form>
  <button class="btn btn-primary btn-sm" data-bs-toggle="modal" data-bs-target="#addLigaModal"><i class="fas fa-plus me-1"></i>Add Barangay LIGA</button>
  </div>
  <div class="table-responsive">
    <table class="table table-hover mb-0">
      <thead class="table-light">
        <tr>
          <th>Barangay</th>
          <th>Barangay Representative</th>
          <th>Contact</th>
          <th>Email</th>
          <th>Status</th>
          <th>Created</th>
          <th class="text-end">Actions</th>
        </tr>
      </thead>
      <tbody>
        <?php if (empty($rows)) { ?>
          <tr><td colspan="7" class="text-center text-muted p-3">No Barangay LIGA accounts</td></tr>
        <?php } else { foreach ($rows as $r) { ?>
          <tr>
            <td><?php echo htmlspecialchars($r['barangay_name']); ?></td>
            <td>
              <div class="fw-semibold"><?php echo htmlspecialchars($r['full_name']); ?></div>
              <div class="small text-muted">@<?php echo htmlspecialchars($r['username']); ?></div>
            </td>
            <td><?php echo htmlspecialchars($r['contact_number'] ?? ''); ?></td>
            <td><?php echo htmlspecialchars($r['email'] ?? ''); ?></td>
            <td><span class="badge <?php echo ($r['status']==='Active')?'bg-success':'bg-secondary'; ?>"><?php echo htmlspecialchars($r['status']); ?></span></td>
            <td class="small text-muted text-nowrap"><?php echo htmlspecialchars($r['created_at']); ?></td>
            <td class="text-end">
              <button class="btn btn-sm btn-outline-primary" data-bs-toggle="modal" data-bs-target="#editLigaModal-<?php echo (int)$r['id']; ?>"><i class="fas fa-edit"></i></button>
              <form method="POST" class="d-inline" onsubmit="return confirm('Delete this account?');">
                <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(csrf_token()); ?>">
                <input type="hidden" name="action" value="delete">
                <input type="hidden" name="id" value="<?php echo (int)$r['id']; ?>">
                <button class="btn btn-sm btn-outline-danger"><i class="fas fa-trash"></i></button>
              </form>
            </td>
          </tr>
          <!-- Edit Modal -->
          <div class="modal fade" id="editLigaModal-<?php echo (int)$r['id']; ?>" tabindex="-1" aria-hidden="true">
            <div class="modal-dialog modal-lg modal-dialog-centered">
              <div class="modal-content">
                <div class="modal-header">
                  <h5 class="modal-title"><i class="fas fa-edit me-2"></i>Edit Barangay LIGA</h5>
                  <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <form method="POST">
                  <div class="modal-body">
                    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(csrf_token()); ?>">
                    <input type="hidden" name="action" value="update">
                    <input type="hidden" name="id" value="<?php echo (int)$r['id']; ?>">
                    <div class="row g-3">
                      <div class="col-md-4">
                        <label class="form-label">Barangay</label>
                        <input list="barangayOptions" class="form-control" name="barangay_name" value="<?php echo htmlspecialchars($r['barangay_name']); ?>" required>
                      </div>
                      <div class="col-md-4">
                        <label class="form-label">Barangay Representative</label>
                        <input type="text" class="form-control" name="full_name" value="<?php echo htmlspecialchars($r['full_name']); ?>" required>
                      </div>
                      <div class="col-md-4">
                        <label class="form-label">Account Username</label>
                        <input type="text" class="form-control" name="username" value="<?php echo htmlspecialchars($r['username']); ?>" required>
                      </div>
                      <div class="col-md-4">
                        <label class="form-label">New Password</label>
                        <input type="password" class="form-control" name="password" placeholder="Leave blank to keep">
                      </div>
                      <div class="col-md-4">
                        <label class="form-label">Contact Number</label>
                        <input type="text" class="form-control" name="contact_number" value="<?php echo htmlspecialchars($r['contact_number'] ?? ''); ?>">
                      </div>
                      <div class="col-md-4">
                        <label class="form-label">Email</label>
                        <input type="email" class="form-control" name="email" value="<?php echo htmlspecialchars($r['email'] ?? ''); ?>">
                      </div>
                      <div class="col-md-4">
                        <label class="form-label">Status</label>
                        <select class="form-select" name="status">
                          <option value="Active" <?php echo ($r['status']==='Active')?'selected':''; ?>>Active</option>
                          <option value="Inactive" <?php echo ($r['status']==='Inactive')?'selected':''; ?>>Inactive</option>
                        </select>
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
        <?php $base = $_GET; unset($base['page']); $baseUrl = 'manage_barangay_liga.php?'.http_build_query($base); ?>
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
<div class="modal fade" id="addLigaModal" tabindex="-1" aria-hidden="true">
  <div class="modal-dialog modal-lg modal-dialog-centered">
    <div class="modal-content">
      <div class="modal-header">
        <h5 class="modal-title"><i class="fas fa-plus me-2"></i>Add Barangay LIGA</h5>
        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
      </div>
      <form method="POST">
        <div class="modal-body">
          <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(csrf_token()); ?>">
          <input type="hidden" name="action" value="create">
          <div class="row g-3">
            <div class="col-md-4">
              <label class="form-label">Barangay</label>
              <input list="barangayOptions" class="form-control" name="barangay_name" placeholder="e.g., Liberty" required>
            </div>
            <div class="col-md-4">
              <label class="form-label">Barangay Representative</label>
              <input type="text" class="form-control" name="full_name" required>
            </div>
            <div class="col-md-4">
              <label class="form-label">Account Username</label>
              <input type="text" class="form-control" name="username" required>
            </div>
            <div class="col-md-4">
              <label class="form-label">Password</label>
              <input type="password" class="form-control" name="password" required>
            </div>
            <div class="col-md-4">
              <label class="form-label">Contact Number</label>
              <input type="text" class="form-control" name="contact_number">
            </div>
            <div class="col-md-4">
              <label class="form-label">Email</label>
              <input type="email" class="form-control" name="email">
            </div>
            <div class="col-md-4">
              <label class="form-label">Status</label>
              <select class="form-select" name="status">
                <option value="Active">Active</option>
                <option value="Inactive">Inactive</option>
              </select>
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

<datalist id="barangayOptions">
  <?php foreach ($barangayOptions as $b) { ?>
    <option value="<?php echo htmlspecialchars($b); ?>"></option>
  <?php } ?>
</datalist>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
