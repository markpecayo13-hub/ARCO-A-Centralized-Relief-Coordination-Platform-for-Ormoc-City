<?php
require_once __DIR__ . '/includes/session.php';
require_once __DIR__ . '/../dbconnect.php';
require_once __DIR__ . '/includes/db_utils.php';
require_once __DIR__ . '/../includes/csrf.php';
liga_require_login();

// Resolve barangay for this LIGA user
$username = $_SESSION['brgyliga_username'];
$barangay = '';
if ($st = $conn->prepare('SELECT barangay_name FROM brgyliga WHERE username=?')) { $st->bind_param('s',$username); $st->execute(); $st->bind_result($barangay); $st->fetch(); $st->close(); }

ensure_resident_relief_reports_schema($conn);
ensure_resident_relief_tokens_schema($conn);
ensure_resident_code_requests_schema($conn);
ensure_liga_notifications_schema($conn);

// Flash helpers
function set_flash($t,$m){ $_SESSION['liga_rr_flash']=['t'=>$t,'m'=>$m]; }
function get_flash(){ $f=$_SESSION['liga_rr_flash']??null; unset($_SESSION['liga_rr_flash']); return $f; }

// Handle response/update
if ($_SERVER['REQUEST_METHOD']==='POST') {
  if (!csrf_validate($_POST['csrf_token'] ?? '')) { set_flash('danger','Security check failed.'); header('Location: resident_relief_reports.php'); exit; }
  // Fulfill resident code request
  if (isset($_POST['fulfill_request_id'])) {
    $reqId = (int)$_POST['fulfill_request_id'];
    $reqOk = false; $reqUsername='';
    if ($st=$conn->prepare('SELECT id, username FROM resident_code_requests WHERE id=? AND barangay_name=? AND status="Pending"')){ $st->bind_param('is',$reqId,$barangay); $st->execute(); $st->bind_result($rid,$reqUsername); if($st->fetch()){ $reqOk=true; } $st->close(); }
    if ($reqOk && $reqUsername!=='') {
      $code = str_pad((string)random_int(0,999999), 6, '0', STR_PAD_LEFT);
      $hash = hash('sha256',$code);
      $exp = date('Y-m-d H:i:s', time()+7*24*3600);
      if ($ins=$conn->prepare('INSERT INTO resident_relief_tokens (username, barangay_name, token_hash, expires_at, created_by) VALUES (?,?,?,?,?)')){
        $ins->bind_param('sssss',$reqUsername,$barangay,$hash,$exp,$username); $ins->execute(); $tokenId=$conn->insert_id; $ins->close();
        if ($up=$conn->prepare('UPDATE resident_code_requests SET status="Fulfilled", fulfilled_token_id=?, fulfilled_at=NOW() WHERE id=?')){ $up->bind_param('ii',$tokenId,$reqId); $up->execute(); $up->close(); }
        // Mark LIGA notification read (if any)
        if ($mk=$conn->prepare('UPDATE liga_notifications SET is_read=1 WHERE barangay_name=? AND username=? AND title="Code Request" AND is_read=0')){ $mk->bind_param('ss',$barangay,$reqUsername); $mk->execute(); $mk->close(); }
        // Push resident notification
        if ($res = $conn->query("SHOW TABLES LIKE 'resident_notifications'")) {
          if ($res->num_rows > 0) { $res->close(); $title='Relief Goods Verification Code'; $msg='Your requested verification code is: '.$code."\nExpires in 7 days. Use it to confirm receipt."; if ($rn=$conn->prepare('INSERT INTO resident_notifications (recipient_username, title, message, type, is_read) VALUES (?,?,?,?,0)')){ $type='message'; $rn->bind_param('ssss',$reqUsername,$title,$msg,$type); $rn->execute(); $rn->close(); } }
          else { $res->close(); }
        }
        set_flash('success','Fulfilled code request for '.$reqUsername.' with code '.$code.'.');
      }
    } else { set_flash('danger','Request not found or already fulfilled.'); }
    header('Location: resident_relief_reports.php'); exit;
  }
  // Issue token action
  if (isset($_POST['issue_token_username'])) {
    $u = trim((string)$_POST['issue_token_username']);
    if ($u !== '') {
      // Generate a 6-digit code
      $code = str_pad((string)random_int(0,999999), 6, '0', STR_PAD_LEFT);
      $hash = hash('sha256',$code);
      if ($st=$conn->prepare('INSERT INTO resident_relief_tokens (username, barangay_name, token_hash, expires_at, created_by) VALUES (?,?,?,?,?)')){
        $exp = date('Y-m-d H:i:s', time()+7*24*3600);
        $st->bind_param('sssss', $u, $barangay, $hash, $exp, $username); $st->execute(); $st->close();
        set_flash('success','Issued code '.$code.' for '.$u.' (expires in 7 days).');
        // Also push a resident notification if table exists
        if ($res = $conn->query("SHOW TABLES LIKE 'resident_notifications'")) {
          if ($res->num_rows > 0) {
            $res->close();
            $title = 'Relief Goods Verification Code';
            $msg = 'Your verification code is: '.$code."\nThis code expires in 7 days. Use it in Relief Reports to confirm you received your goods.";
            // Insert without explicit timestamp column to support variant schemas
            if ($ins=$conn->prepare('INSERT INTO resident_notifications (recipient_username, title, message, type, is_read) VALUES (?,?,?,?,0)')){
              $type = 'message';
              $ins->bind_param('ssss', $u, $title, $msg, $type); $ins->execute(); $ins->close();
            }
          } else { $res->close(); }
        }
      }
    }
    header('Location: resident_relief_reports.php'); exit;
  }
  // Respond/update action
  $id = (int)($_POST['id'] ?? 0);
  $newStatus = trim((string)($_POST['status'] ?? ''));
  $respMsg = trim((string)($_POST['response_message'] ?? ''));
  $allowed = ['Submitted','Acknowledged','Resolved','Rejected','Verified']; if (!in_array($newStatus, $allowed, true)) $newStatus='Acknowledged';
  $ok=false; if ($chk=$conn->prepare('SELECT id FROM resident_relief_reports WHERE id=? AND barangay_name=?')){ $chk->bind_param('is',$id,$barangay); $chk->execute(); $chk->store_result(); $ok = $chk->num_rows>0; $chk->close(); }
  if ($ok && $id>0) {
    if ($st=$conn->prepare('UPDATE resident_relief_reports SET status=?, response_message=?, responded_by=?, responded_at=NOW() WHERE id=?')){
      $st->bind_param('sssi', $newStatus, $respMsg, $username, $id); $st->execute(); $st->close(); set_flash('success','Response saved.');
    }
  }
  header('Location: resident_relief_reports.php'); exit;
}

// Filters
$q = trim((string)($_GET['q'] ?? ''));
$typeF = trim((string)($_GET['type'] ?? ''));
$statusF = trim((string)($_GET['status'] ?? ''));
$from = trim((string)($_GET['from'] ?? ''));
$to = trim((string)($_GET['to'] ?? ''));

$where = ['barangay_name=?']; $types='s'; $params=[&$barangay];
if ($q!==''){ $like='%'.$q.'%'; $where[]='(username LIKE ? OR description LIKE ?)'; $types.='ss'; $params[]=&$like; $params[]=&$like; }
if (in_array($typeF,['RECEIVED','NOT_RECEIVED'],true)){ $where[]='report_type=?'; $types.='s'; $params[]=&$typeF; }
if (in_array($statusF,['Submitted','Acknowledged','Resolved','Rejected'],true)){ $where[]='status=?'; $types.='s'; $params[]=&$statusF; }
if ($from!==''){ $where[]='DATE(created_at) >= ?'; $types.='s'; $params[]=&$from; }
if ($to!==''){ $where[]='DATE(created_at) <= ?'; $types.='s'; $params[]=&$to; }
$whereSql = 'WHERE '.implode(' AND ',$where);

$rows=[]; if ($st=$conn->prepare("SELECT id, username, report_type, status, description, photo_path, DATE_FORMAT(created_at,'%Y-%m-%d %H:%i') AS created_at, response_message, responded_by, responded_at FROM resident_relief_reports $whereSql ORDER BY created_at DESC LIMIT 300")){
  $st->bind_param($types, ...$params); $st->execute(); $res=$st->get_result(); while($r=$res->fetch_assoc()) $rows[]=$r; $st->close();
}
// Pending code requests
$pendingRequests=[]; if ($pr=$conn->prepare('SELECT id, username, DATE_FORMAT(requested_at, "%Y-%m-%d %H:%i") AS requested_at FROM resident_code_requests WHERE barangay_name=? AND status="Pending" ORDER BY requested_at ASC LIMIT 200')){ $pr->bind_param('s',$barangay); $pr->execute(); $rs=$pr->get_result(); while($r=$rs->fetch_assoc()) $pendingRequests[]=$r; $pr->close(); }
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>Relief Reports</title>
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
        .relief-card {
            box-shadow: 0 4px 24px rgba(102,126,234,0.08), 0 1.5px 6px rgba(118,75,162,0.06);
            border-radius: 18px;
            border: none;
            background: #fff;
        }
        .relief-header {
            background: linear-gradient(90deg, #667eea 0%, #764ba2 100%);
            color: #fff;
            border-radius: 18px 18px 0 0;
            padding: 1rem 1.5rem;
            margin-bottom: 0;
        }
        .relief-table th {
            background: #eef2ff;
            color: #4f46e5;
            font-weight: 600;
            border-top: none;
        }
        .relief-table td {
            vertical-align: middle;
        }
        .relief-table tr:hover {
            background: #f3f4f6;
        }
    </style>
</head>
<body class="bg-light">
  <div class="container py-4">
    <div class="d-flex justify-content-between align-items-center mb-3">
      <div class="d-flex align-items-center gap-2">
        <a href="dashboard.php" class="btn btn-outline-secondary"><i class="fa fa-arrow-left me-1"></i>Back to Dashboard</a>
        <h3 class="mb-0"><i class="fa fa-handshake-angle me-2 text-primary"></i>Resident Relief Reports — <?= htmlspecialchars($barangay) ?></h3>
      </div>
      <form method="POST" class="d-flex align-items-center gap-2">
        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrf_token()) ?>">
        <input class="form-control form-control-sm" name="issue_token_username" placeholder="Username to issue code" required>
        <button class="btn btn-sm btn-outline-primary" type="submit"><i class="fa fa-key me-1"></i>Issue Code</button>
      </form>
    </div>

    <?php if($f=get_flash()): ?><div class="alert alert-<?= $f['t']==='success'?'success':'danger' ?>"><?= htmlspecialchars($f['m']) ?></div><?php endif; ?>

    <div class="card mb-4 relief-card">
      <div class="card-header d-flex justify-content-between align-items-center relief-header">
        <strong>Pending Verification Code Requests</strong>
        <span class="badge bg-secondary"><?= count($pendingRequests) ?></span>
      </div>
      <div class="table-responsive">
        <table class="table table-sm table-hover mb-0 relief-table">
          <thead class="table-light"><tr><th>Requested At</th><th>Username</th><th>Action</th></tr></thead>
          <tbody>
          <?php if(empty($pendingRequests)): ?>
            <tr><td colspan="3" class="text-center text-muted">No pending requests.</td></tr>
          <?php else: foreach($pendingRequests as $p): ?>
            <tr>
              <td><?= htmlspecialchars($p['requested_at']) ?></td>
              <td><?= htmlspecialchars($p['username']) ?></td>
              <td>
                <form method="POST" class="d-inline">
                  <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrf_token()) ?>">
                  <input type="hidden" name="fulfill_request_id" value="<?= (int)$p['id'] ?>">
                  <button class="btn btn-sm btn-outline-success"><i class="fa fa-check me-1"></i>Issue & Fulfill</button>
                </form>
              </td>
            </tr>
          <?php endforeach; endif; ?>
          </tbody>
        </table>
      </div>
    </div>

    <form class="card card-body mb-3" method="GET">
      <div class="row g-2 align-items-end">
        <div class="col-md-3"><label class="form-label">Search</label><input class="form-control" name="q" value="<?= htmlspecialchars($q) ?>" placeholder="Username or details"></div>
        <div class="col-md-2"><label class="form-label">Type</label><select name="type" class="form-select"><option value="">Any</option><option value="RECEIVED" <?= $typeF==='RECEIVED'?'selected':'' ?>>Received</option><option value="NOT_RECEIVED" <?= $typeF==='NOT_RECEIVED'?'selected':'' ?>>Not Received</option></select></div>
        <div class="col-md-2"><label class="form-label">Status</label><select name="status" class="form-select"><option value="">Any</option><?php foreach(['Submitted','Acknowledged','Resolved','Rejected'] as $s): ?><option value="<?= $s ?>" <?= $statusF===$s?'selected':'' ?>><?= $s ?></option><?php endforeach; ?></select></div>
        <div class="col-md-2"><label class="form-label">From</label><input type="date" name="from" class="form-control" value="<?= htmlspecialchars($from) ?>"></div>
        <div class="col-md-2"><label class="form-label">To</label><input type="date" name="to" class="form-control" value="<?= htmlspecialchars($to) ?>"></div>
        <div class="col-md-1"><button class="btn btn-outline-primary w-100"><i class="fa fa-filter me-1"></i>Go</button></div>
      </div>
    </form>

    <div class="card relief-card">
      <div class="card-header relief-header"><strong>Reports</strong></div>
      <div class="table-responsive">
        <table class="table table-hover mb-0 relief-table">
          <thead class="table-light"><tr><th>Date</th><th>User</th><th>Type</th><th>Status</th><th>Details</th><th>Photo</th><th>Respond</th></tr></thead>
          <tbody>
            <?php if (empty($rows)): ?>
            <tr><td colspan="7" class="text-center text-muted p-3">No reports.</td></tr>
            <?php else: foreach($rows as $r): ?>
            <tr>
              <td><?= htmlspecialchars($r['created_at']) ?></td>
              <td><?= htmlspecialchars($r['username']) ?></td>
              <td><span class="badge bg-<?= ($r['report_type']==='RECEIVED'?'success':'warning text-dark') ?>"><?= htmlspecialchars($r['report_type']) ?></span></td>
              <td><span class="badge bg-<?= ($r['status']==='Resolved'?'success':($r['status']==='Acknowledged'?'info':($r['status']==='Rejected'?'secondary':'warning text-dark'))) ?>"><?= htmlspecialchars($r['status']) ?></span></td>
              <td class="text-wrap" style="max-width: 300px; white-space: pre-line;"><?= nl2br(htmlspecialchars($r['description'] ?? '')) ?><?php if(!empty($r['response_message'])): ?><div class="small text-muted mt-1">Reply: <?= nl2br(htmlspecialchars($r['response_message'])) ?><?= $r['responded_by']?(' — '.htmlspecialchars($r['responded_by'])):'' ?></div><?php endif; ?></td>
              <td><?php if(!empty($r['photo_path'])): ?><a class="btn btn-sm btn-outline-secondary" target="_blank" href="../<?= htmlspecialchars($r['photo_path']) ?>"><i class="fa fa-image me-1"></i>View</a><?php endif; ?></td>
              <td>
                <button class="btn btn-sm btn-primary" data-bs-toggle="modal" data-bs-target="#resp<?= (int)$r['id'] ?>"><i class="fa fa-reply me-1"></i>Respond</button>
                <div class="modal fade" id="resp<?= (int)$r['id'] ?>" tabindex="-1">
                  <div class="modal-dialog modal-dialog-scrollable">
                    <div class="modal-content">
                      <form method="POST">
                        <div class="modal-header"><h5 class="modal-title">Respond to Report #<?= (int)$r['id'] ?></h5><button class="btn-close" data-bs-dismiss="modal"></button></div>
                        <div class="modal-body">
                          <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrf_token()) ?>">
                          <input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
                          <div class="mb-3"><label class="form-label">Status</label><select name="status" class="form-select"><?php foreach(['Acknowledged','Resolved','Rejected'] as $s): ?><option value="<?= $s ?>" <?= ($r['status']===$s?'selected':'') ?>><?= $s ?></option><?php endforeach; ?></select></div>
                          <div class="mb-3"><label class="form-label">Message to resident</label><textarea class="form-control" name="response_message" rows="4" placeholder="Write your response..."><?= htmlspecialchars($r['response_message'] ?? '') ?></textarea></div>
                        </div>
                        <div class="modal-footer"><button class="btn btn-primary" type="submit"><i class="fa fa-save me-1"></i>Save</button></div>
                      </form>
                    </div>
                  </div>
                </div>
              </td>
            </tr>
            <?php endforeach; endif; ?>
          </tbody>
        </table>
      </div>
    </div>
  </div>
  <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>
