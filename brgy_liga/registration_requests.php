<?php
require_once __DIR__ . '/includes/session.php';
require_once __DIR__ . '/../dbconnect.php';
require_once __DIR__ . '/includes/db_utils.php';
require_once __DIR__ . '/../includes/audit.php';
require_once __DIR__ . '/../includes/csrf.php';
liga_require_login();
$username = $_SESSION['brgyliga_username'];
$barangay=''; if ($st=$conn->prepare('SELECT barangay_name FROM brgyliga WHERE username=?')){ $st->bind_param('s',$username); $st->execute(); $st->bind_result($barangay); $st->fetch(); $st->close(); }
ensure_resident_registration_schema($conn);

$flash=''; $error='';

if ($_SERVER['REQUEST_METHOD']==='POST') {
    $action = $_POST['action'] ?? '';
    $id = (int)($_POST['id'] ?? 0);
    $remarks = trim($_POST['remarks'] ?? '');
    if (!function_exists('csrf_verify') || csrf_verify($_POST['csrf_token'] ?? '')) {
        // Load request and ensure it's for this barangay
        $req = null; if ($st=$conn->prepare('SELECT * FROM resident_registration_requests WHERE id=? AND barangay_name=? LIMIT 1')){ $st->bind_param('is',$id,$barangay); $st->execute(); $res=$st->get_result(); $req=$res->fetch_assoc(); $st->close(); }
        if ($req) {
            if ($action==='approve') {
                // Insert into residents
              // Ensure residents has residency_type column
              $colChk = $conn->query("SHOW COLUMNS FROM `residents` LIKE 'residency_type'");
              if (!$colChk || $colChk->num_rows===0) { $conn->query("ALTER TABLE `residents` ADD COLUMN `residency_type` ENUM('Owner','Renter') NULL AFTER `special_needs`"); }
              if ($colChk) $colChk->close();
              // Detect correct barangay column on residents
              $residentsBrgyCol = 'barangay';
              if ($chkCol = $conn->query("SHOW COLUMNS FROM `residents` LIKE 'barangay_name'")) { if ($chkCol->num_rows>0) { $residentsBrgyCol = 'barangay_name'; } if ($chkCol instanceof mysqli_result) $chkCol->close(); }
              // Ensure new columns exist in residents
              try {
                 // Ensure new columns (including legacy rename) exist in residents
                 $hasMN = $conn->query("SHOW COLUMNS FROM `residents` LIKE 'middle_name'");
                 $hasMI = $conn->query("SHOW COLUMNS FROM `residents` LIKE 'middle_initial'");
                 if ($hasMN && $hasMN->num_rows===0 && $hasMI && $hasMI->num_rows>0) { try { $conn->query("ALTER TABLE `residents` CHANGE `middle_initial` `middle_name` VARCHAR(50) NULL"); } catch(Throwable $e){} }
                 if ($hasMN) $hasMN->close(); if ($hasMI) $hasMI->close();
                 $newCols=[["middle_name","VARCHAR(50) NULL AFTER `first_name`"],["age","INT NULL AFTER `residency_type`"],["gender","VARCHAR(20) NULL AFTER `age`"],["landlord_name","VARCHAR(150) NULL AFTER `gender`"],["purok_name","VARCHAR(150) NULL AFTER `".$residentsBrgyCol."`"]];
                foreach($newCols as [$c,$ddl]){ $chk=$conn->query("SHOW COLUMNS FROM `residents` LIKE '$c'"); if(!$chk||$chk->num_rows===0){ $conn->query("ALTER TABLE `residents` ADD COLUMN `$c` $ddl"); } if($chk) $chk->close(); }
              } catch(Throwable $e){}
              $sqlIns = "INSERT INTO residents (first_name,middle_name,last_name,username,password,contact_number,address,`$residentsBrgyCol`,purok_name,family_members,special_needs,residency_type,age,gender,landlord_name,status) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)";
              $ins = $conn->prepare($sqlIns);
              $fn=$req['first_name']; $mi=$req['middle_name']??($req['middle_initial']??''); $ln=$req['last_name']; $un=$req['username']; $pw=$req['password_hash']; $cn=$req['contact_number']; $ad=$req['address']; $br=$req['barangay_name']; $pr=$req['purok_name']??''; $fm_s=(string)(int)$req['family_members']; $sn=$req['special_needs']; $rt=$req['residency_type']; $age=(int)($req['age']??0); $gender=$req['gender']??''; $landlord=$req['landlord_name']??''; $st='Active';
              if ($ins && $ins->bind_param('ssssssssssssisss',$fn,$mi,$ln,$un,$pw,$cn,$ad,$br,$pr,$fm_s,$sn,$rt,$age,$gender,$landlord,$st) && $ins->execute()) {
                    // Update request status + approver barangay
                    // ensure optional column exists gracefully
                    if ($chk = $conn->query("SHOW COLUMNS FROM resident_registration_requests LIKE 'approved_by_barangay_name'")) {
                      $hasCol = $chk->num_rows > 0; $chk->close();
                    } else { $hasCol = false; }
                    if ($hasCol) {
                      if ($u=$conn->prepare("UPDATE resident_registration_requests SET status='Approved', reviewed_by=?, reviewed_at=NOW(), approved_by_barangay_name=?, remarks=? WHERE id=?")) { $u->bind_param('sssi',$username,$barangay,$remarks,$id); $u->execute(); $u->close(); }
                    } else {
                      if ($u=$conn->prepare("UPDATE resident_registration_requests SET status='Approved', reviewed_by=?, reviewed_at=NOW(), remarks=? WHERE id=?")) { $u->bind_param('ssi',$username,$remarks,$id); $u->execute(); $u->close(); }
                    }
                    audit_log($conn,'liga_approve_resident','Approved registration for '.$un.' ('.$br.')','brgy_liga',$username);
                    $flash='Approved and added to residents.';
                } else {
                  $error = $ins ? ('Failed to create resident account.') : ('Failed to prepare insert: '.$conn->error);
                }
            } elseif ($action==='reject') {
                if ($u=$conn->prepare("UPDATE resident_registration_requests SET status='Rejected', reviewed_by=?, reviewed_at=NOW(), remarks=? WHERE id=?")) { $u->bind_param('ssi',$username,$remarks,$id); $u->execute(); $u->close(); }
                audit_log($conn,'liga_reject_resident','Rejected registration ID '.$id,'brgy_liga',$username);
                $flash='Request rejected.';
            }
        } else { $error='Request not found or not for your barangay.'; }
    } else { $error='Invalid CSRF token.'; }
}

$pending=[]; if ($st=$conn->prepare('SELECT id, first_name, last_name, username, contact_number, address, family_members, special_needs, residency_type, DATE_FORMAT(submitted_at, "%Y-%m-%d %H:%i") AS submitted_at FROM resident_registration_requests WHERE barangay_name=? AND status="Pending" ORDER BY submitted_at DESC')){ $st->bind_param('s',$barangay); $st->execute(); $res=$st->get_result(); while($r=$res->fetch_assoc()) $pending[]=$r; $st->close(); }
$recent=[]; if ($st=$conn->prepare('SELECT id, username, status, residency_type, DATE_FORMAT(reviewed_at, "%Y-%m-%d %H:%i") AS reviewed_at FROM resident_registration_requests WHERE barangay_name=? AND status<>"Pending" ORDER BY reviewed_at DESC LIMIT 10')){ $st->bind_param('s',$barangay); $st->execute(); $res=$st->get_result(); while($r=$res->fetch_assoc()) $recent[]=$r; $st->close(); }
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>Registration Requests</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet" />
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css" rel="stylesheet" />
    <style>
        body {
            background: linear-gradient(120deg, #e0e7ff 0%, #f8fafc 100%);
            min-height: 100vh;
        }
        .navbar-gradient {
            background: linear-gradient(90deg, #4f46e5 0%, #764ba2 100%) !important;
        }
        .regreq-card {
            box-shadow: 0 4px 24px rgba(102,126,234,0.08), 0 1.5px 6px rgba(118,75,162,0.06);
            border-radius: 18px;
            border: none;
            background: #fff;
        }
        .regreq-table th {
            background: #eef2ff;
            color: #4f46e5;
            font-weight: 600;
            border-top: none;
        }
        .regreq-table td {
            vertical-align: middle;
        }
        .regreq-table tr:hover {
            background: #f3f4f6;
        }
        .regreq-header {
            background: linear-gradient(90deg, #667eea 0%, #764ba2 100%);
            color: #fff;
            border-radius: 18px 18px 0 0;
            padding: 1rem 1.5rem;
            margin-bottom: 0;
        }
    </style>
</head>
<body>
<nav class="navbar navbar-expand-lg navbar-dark navbar-gradient shadow-sm mb-4">
    <div class="container-fluid">
        <a class="navbar-brand fw-bold" href="#" style="font-size:1.5rem; letter-spacing:1px; color:#fff; text-shadow:0 2px 8px rgba(102,126,234,0.18);">
            <i class="fa fa-id-card me-2"></i>Barangay LIGA
        </a>
        <button class="navbar-toggler" type="button" data-bs-toggle="collapse" data-bs-target="#ligaRegNav" aria-controls="ligaRegNav" aria-expanded="false" aria-label="Toggle navigation">
            <span class="navbar-toggler-icon"></span>
        </button>
        <div class="collapse navbar-collapse" id="ligaRegNav">
            <div class="ms-auto d-flex gap-2 align-items-center mt-3 mt-lg-0">
                <span class="text-white-50 small"><?= htmlspecialchars($username); ?></span>
                <a href="logout.php" class="btn btn-outline-light btn-sm">Logout</a>
            </div>
        </div>
    </div>
</nav>
<div class="container my-4">
  <div class="d-flex flex-column flex-lg-row justify-content-between align-items-start align-items-lg-center gap-2 mb-3">
    <h3 class="mb-0 d-flex align-items-center gap-2"><i class="fa fa-user-check me-2"></i>Registration Requests — <?= htmlspecialchars($barangay) ?>
      <?php $pendingCount = count($pending); if ($pendingCount>0): ?>
        <span class="badge bg-danger">Pending: <?= (int)$pendingCount ?></span>
      <?php endif; ?>
    </h3>
    <a href="dashboard.php" class="btn btn-sm btn-outline-secondary"><i class="fa fa-arrow-left me-1"></i>Back</a>
  </div>
  <?php if ($flash): ?><div class="alert alert-success"><?= htmlspecialchars($flash) ?></div><?php endif; ?>
  <?php if ($error): ?><div class="alert alert-danger"><?= htmlspecialchars($error) ?></div><?php endif; ?>

  <div class="card mb-4 regreq-card">
    <div class="card-header regreq-header"><strong>Pending Requests</strong></div>
    <div class="card-body table-responsive">
      <table class="table table-sm align-middle regreq-table">
        <thead class="table-light"><tr><th>Name</th><th>Username</th><th>Contact</th><th>Residency</th><th>Address</th><th>Family</th><th>Special Needs</th><th>Submitted</th><th>Actions</th></tr></thead>
        <tbody>
        <?php if (!count($pending)): ?>
          <tr><td colspan="9" class="text-muted">No pending requests.</td></tr>
        <?php else: foreach ($pending as $p): ?>
          <tr>
            <td><?= htmlspecialchars($p['first_name'].' '.$p['last_name']) ?></td>
            <td><?= htmlspecialchars($p['username']) ?></td>
            <td><?= htmlspecialchars($p['contact_number']) ?></td>
            <td><span class="badge bg-secondary"><?= htmlspecialchars($p['residency_type']) ?></span></td>
            <td><?= htmlspecialchars($p['address']) ?></td>
            <td><?= (int)$p['family_members'] ?></td>
            <td><?= htmlspecialchars($p['special_needs']) ?></td>
            <td><?= htmlspecialchars($p['submitted_at']) ?></td>
            <td>
              <form method="post" class="d-flex gap-1">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(function_exists('csrf_token') ? csrf_token() : '') ?>" />
                <input type="hidden" name="id" value="<?= (int)$p['id'] ?>" />
                <input type="text" name="remarks" class="form-control form-control-sm" placeholder="Remarks (optional)" />
                <button name="action" value="approve" class="btn btn-sm btn-success" title="Approve"><i class="fa fa-check"></i></button>
                <button name="action" value="reject" class="btn btn-sm btn-outline-danger" title="Reject"><i class="fa fa-xmark"></i></button>
              </form>
            </td>
          </tr>
        <?php endforeach; endif; ?>
        </tbody>
      </table>
    </div>
  </div>

  <div class="card regreq-card">
    <div class="card-header regreq-header"><strong>Recent Decisions</strong></div>
    <div class="card-body table-responsive">
      <table class="table table-sm regreq-table">
        <thead class="table-light"><tr><th>ID</th><th>Username</th><th>Status</th><th>Residency</th><th>Reviewed</th></tr></thead>
        <tbody>
        <?php if (!count($recent)): ?>
          <tr><td colspan="5" class="text-muted">No recent items.</td></tr>
        <?php else: foreach ($recent as $r): ?>
          <tr>
            <td><?= (int)$r['id'] ?></td>
            <td><?= htmlspecialchars($r['username']) ?></td>
            <td><span class="badge <?= $r['status']==='Approved'?'bg-success':'bg-danger' ?>"><?= htmlspecialchars($r['status']) ?></span></td>
            <td><?= htmlspecialchars($r['residency_type']) ?></td>
            <td><?= htmlspecialchars($r['reviewed_at']) ?></td>
          </tr>
        <?php endforeach; endif; ?>
        </tbody>
      </table>
    </div>
  </div>
</div>
</body>
</html>
