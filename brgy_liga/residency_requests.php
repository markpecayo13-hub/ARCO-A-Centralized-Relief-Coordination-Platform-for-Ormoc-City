<?php
require_once __DIR__ . '/includes/session.php';
require_once __DIR__ . '/../dbconnect.php';
require_once __DIR__ . '/includes/db_utils.php';
require_once __DIR__ . '/../includes/audit.php';
require_once __DIR__ . '/../includes/csrf.php';
liga_require_login();

$username = $_SESSION['brgyliga_username'];
$barangay=''; if ($st=$conn->prepare('SELECT barangay_name FROM brgyliga WHERE username=?')){ $st->bind_param('s',$username); $st->execute(); $st->bind_result($barangay); $st->fetch(); $st->close(); }

ensure_residency_update_requests_schema($conn);

$flash=''; $error='';

if ($_SERVER['REQUEST_METHOD']==='POST'){
  if (!function_exists('csrf_verify') || csrf_verify($_POST['csrf_token'] ?? '')) {
    $act = $_POST['action'] ?? ''; $id = (int)($_POST['id'] ?? 0); $remarks = trim($_POST['remarks'] ?? '');
    // Load request
    $req=null; if ($st=$conn->prepare('SELECT * FROM resident_residency_update_requests WHERE id=? AND barangay_name=? LIMIT 1')){ $st->bind_param('is',$id,$barangay); $st->execute(); $r=$st->get_result(); $req=$r?$r->fetch_assoc():null; $st->close(); }
    if ($req){
      if ($act==='approve'){
            // Update resident's residency_type (detect proper barangay column)
            $brgyCol = 'barangay';
            if ($chk = $conn->query("SHOW COLUMNS FROM `residents` LIKE 'barangay_name'")) { if ($chk->num_rows>0) { $brgyCol='barangay_name'; } if ($chk instanceof mysqli_result) $chk->close(); }
            $sqlU = "UPDATE residents SET residency_type=? WHERE username=? AND `".$brgyCol."`=?";
            if ($st=$conn->prepare($sqlU)){
              $st->bind_param('sss',$req['requested_type'],$req['username'],$barangay); $st->execute(); $st->close();
            }
        // Mark request approved
        if ($u=$conn->prepare("UPDATE resident_residency_update_requests SET status='Approved', reviewed_by=?, reviewed_at=NOW(), remarks=? WHERE id=?")){
          $u->bind_param('ssi',$username,$remarks,$id); $u->execute(); $u->close();
        }
        // Notify resident about approval
        $conn->query("CREATE TABLE IF NOT EXISTS `resident_notifications` (
            `id` INT AUTO_INCREMENT PRIMARY KEY,
            `recipient_username` VARCHAR(100) NOT NULL,
            `title` VARCHAR(120) NOT NULL,
            `message` TEXT NOT NULL,
            `type` VARCHAR(40) NULL,
            `is_read` TINYINT(1) NOT NULL DEFAULT 0,
            `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            INDEX (`recipient_username`), INDEX (`type`), INDEX (`is_read`), INDEX (`created_at`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        if ($n=$conn->prepare("INSERT INTO resident_notifications (recipient_username, title, message, type) VALUES (?,?,?,?)")){
          $title='Residency Update Approved';
          $msg='Your residency type change to '.($req['requested_type']).' has been approved by '.($barangay).'.';
          $type='residency_update_result';
          $n->bind_param('ssss',$req['username'],$title,$msg,$type); $n->execute(); $n->close();
        }
        audit_log($conn,'liga_approve_residency','Approved residency change for '.$req['username'].' to '.$req['requested_type'],'brgy_liga',$username);
        $flash='Request approved and residency updated.';
      } elseif ($act==='reject'){
        if ($u=$conn->prepare("UPDATE resident_residency_update_requests SET status='Rejected', reviewed_by=?, reviewed_at=NOW(), remarks=? WHERE id=?")){
          $u->bind_param('ssi',$username,$remarks,$id); $u->execute(); $u->close();
        }
        // Notify resident about rejection
        $conn->query("CREATE TABLE IF NOT EXISTS `resident_notifications` (
            `id` INT AUTO_INCREMENT PRIMARY KEY,
            `recipient_username` VARCHAR(100) NOT NULL,
            `title` VARCHAR(120) NOT NULL,
            `message` TEXT NOT NULL,
            `type` VARCHAR(40) NULL,
            `is_read` TINYINT(1) NOT NULL DEFAULT 0,
            `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            INDEX (`recipient_username`), INDEX (`type`), INDEX (`is_read`), INDEX (`created_at`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        if ($n=$conn->prepare("INSERT INTO resident_notifications (recipient_username, title, message, type) VALUES (?,?,?,?)")){
          $title='Residency Update Rejected';
          $msg='Your residency type change request to '.($req['requested_type']).' was rejected by '.($barangay).($remarks?(' — Remarks: '.$remarks):'.');
          $type='residency_update_result';
          $n->bind_param('ssss',$req['username'],$title,$msg,$type); $n->execute(); $n->close();
        }
        audit_log($conn,'liga_reject_residency','Rejected residency change for '.$req['username'],'brgy_liga',$username);
        $flash='Request rejected.';
      }
    } else { $error='Request not found for your barangay.'; }
  } else { $error='Invalid CSRF token.'; }
}

// Load pending requests
$pending=[]; if ($st=$conn->prepare("SELECT id, username, current_type, requested_type, DATE_FORMAT(submitted_at,'%Y-%m-%d %H:%i') AS submitted_at FROM resident_residency_update_requests WHERE barangay_name=? AND status='Pending' ORDER BY submitted_at DESC")){
  $st->bind_param('s',$barangay); $st->execute(); $r=$st->get_result(); while($row=$r->fetch_assoc()) $pending[]=$row; $st->close();
}
// Load recent decisions
$recent=[]; if ($st=$conn->prepare("SELECT id, username, requested_type, status, DATE_FORMAT(reviewed_at,'%Y-%m-%d %H:%i') AS reviewed_at FROM resident_residency_update_requests WHERE barangay_name=? AND status<>'Pending' ORDER BY reviewed_at DESC LIMIT 10")){
  $st->bind_param('s',$barangay); $st->execute(); $r=$st->get_result(); while($row=$r->fetch_assoc()) $recent[]=$row; $st->close();
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8" />
  <title>Residency Update Requests</title>
  <meta name="viewport" content="width=device-width, initial-scale=1" />
  <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet" />
  <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css" rel="stylesheet" />
  <link href="../assets/css/app.css" rel="stylesheet" />
  <style>
    .navbar-gradient { background: linear-gradient(135deg, #667eea 0%, #764ba2 100%); }
  </style>
</head>
<body class="bg-light">
<nav class="navbar navbar-expand-lg navbar-dark navbar-gradient">
  <div class="container-fluid">
    <a class="navbar-brand" href="#"><i class="fa fa-id-card me-2"></i>Residency Requests</a>
    <button class="navbar-toggler" type="button" data-bs-toggle="collapse" data-bs-target="#ligaResNav" aria-controls="ligaResNav" aria-expanded="false" aria-label="Toggle navigation">
      <span class="navbar-toggler-icon"></span>
    </button>
    <div class="collapse navbar-collapse" id="ligaResNav">
      <div class="ms-auto d-flex align-items-center gap-3 mt-3 mt-lg-0">
        <span class="text-white-50 small">Signed in as <?= htmlspecialchars($username) ?></span>
        <a class="btn btn-sm btn-outline-light" href="logout.php"><i class="fa fa-right-from-bracket me-1"></i>Logout</a>
      </div>
    </div>
  </div>
</nav>
<div class="container my-4">
  <div class="d-flex flex-column flex-lg-row justify-content-between align-items-start align-items-lg-center gap-2 mb-3">
    <h3 class="mb-0"><i class="fa fa-id-card me-2"></i>Residency Update Requests — <?= htmlspecialchars($barangay) ?></h3>
    <a href="dashboard.php" class="btn btn-sm btn-outline-secondary"><i class="fa fa-arrow-left me-1"></i>Back</a>
  </div>
  <?php if ($flash): ?><div class="alert alert-success"><?= htmlspecialchars($flash) ?></div><?php endif; ?>
  <?php if ($error): ?><div class="alert alert-danger"><?= htmlspecialchars($error) ?></div><?php endif; ?>

  <div class="card mb-4">
    <div class="card-header"><strong>Pending</strong></div>
    <div class="card-body p-0">
      <div class="table-responsive">
        <table class="table table-striped mb-0">
          <thead class="table-light"><tr><th>ID</th><th>Username</th><th>Current</th><th>Requested</th><th>Submitted</th><th>Actions</th></tr></thead>
          <tbody>
            <?php if (!$pending): ?>
              <tr><td colspan="6" class="text-center text-muted p-3">No pending requests.</td></tr>
            <?php else: foreach($pending as $p): ?>
              <tr>
                <td><?= (int)$p['id'] ?></td>
                <td><?= htmlspecialchars($p['username']) ?></td>
                <td><?= htmlspecialchars($p['current_type'] ?: 'Unspecified') ?></td>
                <td><span class="badge bg-<?= $p['requested_type']==='Owner'?'primary':'info text-dark' ?>"><?= htmlspecialchars($p['requested_type']) ?></span></td>
                <td><?= htmlspecialchars($p['submitted_at']) ?></td>
                <td>
                  <form method="post" class="d-flex gap-1">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(function_exists('csrf_token') ? csrf_token() : '') ?>" />
                    <input type="hidden" name="id" value="<?= (int)$p['id'] ?>" />
                    <input type="text" class="form-control form-control-sm" name="remarks" placeholder="Remarks" />
                    <button name="action" value="approve" class="btn btn-sm btn-success"><i class="fa fa-check"></i></button>
                    <button name="action" value="reject" class="btn btn-sm btn-outline-danger"><i class="fa fa-xmark"></i></button>
                  </form>
                </td>
              </tr>
            <?php endforeach; endif; ?>
          </tbody>
        </table>
      </div>
    </div>
  </div>

  <div class="card">
    <div class="card-header"><strong>Recent Decisions</strong></div>
    <div class="card-body p-0">
      <div class="table-responsive">
        <table class="table table-striped mb-0">
          <thead class="table-light"><tr><th>ID</th><th>Username</th><th>Requested</th><th>Status</th><th>Reviewed</th></tr></thead>
          <tbody>
            <?php if (!$recent): ?>
              <tr><td colspan="5" class="text-center text-muted p-3">No recent decisions.</td></tr>
            <?php else: foreach($recent as $r): ?>
              <tr>
                <td><?= (int)$r['id'] ?></td>
                <td><?= htmlspecialchars($r['username']) ?></td>
                <td><?= htmlspecialchars($r['requested_type']) ?></td>
                <td><span class="badge bg-<?= $r['status']==='Approved'?'success':'secondary' ?>"><?= htmlspecialchars($r['status']) ?></span></td>
                <td><?= htmlspecialchars($r['reviewed_at']) ?></td>
              </tr>
            <?php endforeach; endif; ?>
          </tbody>
        </table>
      </div>
    </div>
  </div>
</div>
</body>
</html>
