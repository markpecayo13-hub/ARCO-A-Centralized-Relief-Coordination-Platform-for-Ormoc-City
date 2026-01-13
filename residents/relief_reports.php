<?php
require_once __DIR__ . '/../dbconnect.php';
require_once __DIR__ . '/../includes/session_user.php';
require_once __DIR__ . '/../includes/csrf.php';
require_once __DIR__ . '/../brgy_liga/includes/db_utils.php';
require_resident();

$username = $_SESSION['resident_username'];
ensure_resident_relief_reports_schema($conn);
ensure_resident_relief_tokens_schema($conn);
ensure_resident_code_requests_schema($conn);
ensure_liga_notifications_schema($conn);

// Determine resident barangay safely
$brCol = detect_residents_barangay_col($conn);
$barangay = '';
if ($st = $conn->prepare("SELECT `{$brCol}` AS brgy FROM residents WHERE username=? LIMIT 1")) {
  $st->bind_param('s', $username); $st->execute(); $st->bind_result($barangay); $st->fetch(); $st->close();
}

// Flash helpers
function rr_set_flash($t,$m){ $_SESSION['rr_flash']=['t'=>$t,'m'=>$m]; }
function rr_get_flash(){ $f=$_SESSION['rr_flash']??null; unset($_SESSION['rr_flash']); return $f; }

// Handle submission
if ($_SERVER['REQUEST_METHOD']==='POST') {
  if (!csrf_validate($_POST['csrf_token'] ?? '')) { rr_set_flash('danger','Security check failed.'); header('Location: relief_reports.php'); exit; }
  // Request a verification code
  if (isset($_POST['request_code'])) {
    // Prevent excessive requests: block if a pending request in last 6 hours
    $recentPending = false;
    if ($st=$conn->prepare("SELECT 1 FROM resident_code_requests WHERE username=? AND barangay_name=? AND status='Pending' AND requested_at >= DATE_SUB(NOW(), INTERVAL 6 HOUR) LIMIT 1")){
      $st->bind_param('ss',$username,$barangay); $st->execute(); $st->store_result(); $recentPending = $st->num_rows>0; $st->close();
    }
    if ($recentPending){ rr_set_flash('warning','You already requested a code recently. Please wait before requesting again.'); header('Location: relief_reports.php'); exit; }
    if ($st=$conn->prepare('INSERT INTO resident_code_requests (username, barangay_name) VALUES (?,?)')){ $st->bind_param('ss',$username,$barangay); $st->execute(); $st->close(); }
    // LIGA notification
    $title='Code Request'; $msg='Resident '.$username.' requested a verification code.';
    if ($nt=$conn->prepare('INSERT INTO liga_notifications (barangay_name, username, title, message) VALUES (?,?,?,?)')){ $nt->bind_param('ssss',$barangay,$username,$title,$msg); $nt->execute(); $nt->close(); }
    rr_set_flash('success','Code request sent. You will receive a notification once the Barangay issues your code.'); header('Location: relief_reports.php'); exit;
  }
  $type = strtoupper(trim((string)($_POST['report_type'] ?? '')));
  if (!in_array($type, ['RECEIVED','NOT_RECEIVED'], true)) { rr_set_flash('danger','Invalid report type.'); header('Location: relief_reports.php'); exit; }
  $desc = trim((string)($_POST['description'] ?? ''));
  $clientIp = $_SERVER['REMOTE_ADDR'] ?? '';
  $userAgent = substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255);

  // If RECEIVED, require a valid one-time verification code
  $verification_token_id = null; $verified_at = null; $status = 'Submitted';
  if ($type === 'RECEIVED') {
    $code = trim((string)($_POST['verify_code'] ?? ''));
    if ($code === '') { rr_set_flash('danger','Verification code is required to confirm receipt.'); header('Location: relief_reports.php'); exit; }
    // Basic rate limit: forbid multiple RECEIVED within 24h
    if ($st=$conn->prepare("SELECT 1 FROM resident_relief_reports WHERE username=? AND report_type='RECEIVED' AND created_at >= DATE_SUB(NOW(), INTERVAL 1 DAY) LIMIT 1")){
      $st->bind_param('s',$username); $st->execute(); $st->store_result(); if ($st->num_rows>0){ rr_set_flash('danger','You have already submitted a receipt confirmation within the last 24 hours.'); header('Location: relief_reports.php'); exit; }
    }
    // Validate token (match hash, not expired, not used)
    $ok=false; $tid=null; $sha=hash('sha256',$code);
    if ($st=$conn->prepare("SELECT id FROM resident_relief_tokens WHERE username=? AND barangay_name=? AND token_hash=? AND used_at IS NULL AND expires_at >= NOW() ORDER BY id DESC LIMIT 1")){
      $st->bind_param('sss',$username,$barangay,$sha); $st->execute(); $st->bind_result($tid); if($st->fetch()){ $ok=true; } $st->close();
    }
    if (!$ok) { rr_set_flash('danger','Invalid or expired verification code.'); header('Location: relief_reports.php'); exit; }
    $verification_token_id = $tid; $verified_at = date('Y-m-d H:i:s'); $status = 'Verified';
  }

  // Photo upload (optional)
  $photoPath = null;
  if (isset($_FILES['photo']) && is_uploaded_file($_FILES['photo']['tmp_name'])) {
    $f = $_FILES['photo'];
    $allowed = ['image/jpeg'=>'jpg','image/png'=>'png','image/webp'=>'webp','image/gif'=>'gif'];
    $mime = mime_content_type($f['tmp_name']);
    if (!isset($allowed[$mime])) { rr_set_flash('danger','Invalid image type. Allowed: JPG, PNG, WEBP, GIF.'); header('Location: relief_reports.php'); exit; }
    if ($f['size'] > 5*1024*1024) { rr_set_flash('danger','Image too large (max 5MB).'); header('Location: relief_reports.php'); exit; }
    $ext = $allowed[$mime];
    $safeUser = preg_replace('/[^A-Za-z0-9_.-]/','_', $username);
    $dir = __DIR__ . '/../images/resident_reports';
    if (!is_dir($dir)) { @mkdir($dir, 0777, true); }
    $fname = $safeUser . '_' . date('Ymd_His') . '_' . bin2hex(random_bytes(4)) . '.' . $ext;
    $target = $dir . DIRECTORY_SEPARATOR . $fname;
    if (!move_uploaded_file($f['tmp_name'], $target)) { rr_set_flash('danger','Failed to save uploaded image.'); header('Location: relief_reports.php'); exit; }
    $photoPath = 'images/resident_reports/' . $fname; // web path relative to ARCO root
  }

  $st = $conn->prepare('INSERT INTO resident_relief_reports (username, barangay_name, report_type, description, photo_path, verification_token_id, verified_at, status, client_ip, user_agent) VALUES (?,?,?,?,?,?,?,?,?,?)');
  $st->bind_param('sssssisiss', $username, $barangay, $type, $desc, $photoPath, $verification_token_id, $verified_at, $status, $clientIp, $userAgent);
  $ok = $st->execute(); $st->close();
  // If verified via token, mark token as used
  if ($ok && $verification_token_id) { $conn->query('UPDATE resident_relief_tokens SET used_at=NOW() WHERE id='.(int)$verification_token_id); }
  rr_set_flash($ok?'success':'danger', $ok?'Report submitted.':'Failed to submit report.');
  header('Location: relief_reports.php'); exit;
}

// Load my reports
$rows = [];
if ($st = $conn->prepare("SELECT id, report_type, description, photo_path, status, response_message, responded_by, DATE_FORMAT(COALESCE(responded_at, created_at), '%Y-%m-%d %H:%i') AS tstamp, created_at FROM resident_relief_reports WHERE username=? ORDER BY created_at DESC LIMIT 200")){
  $st->bind_param('s', $username); $st->execute(); $res=$st->get_result(); while($r=$res->fetch_assoc()) $rows[]=$r; $st->close();
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8" />
  <title>Relief Reports</title>
  <meta name="viewport" content="width=device-width, initial-scale=1" />
  <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet" />
  <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css" rel="stylesheet" />
  <link href="../assets/css/app.css" rel="stylesheet" />
</head>
<body class="bg-light">
  <nav class="navbar navbar-expand-lg sticky-top navbar-light bg-white shadow-sm">
    <div class="container">
      <a class="navbar-brand" href="resident_dashboard.php"><i class="fa fa-hand-holding-heart me-2 text-primary"></i>Relief Reports</a>
      <button class="navbar-toggler" type="button" data-bs-toggle="collapse" data-bs-target="#reliefNav" aria-controls="reliefNav" aria-expanded="false" aria-label="Toggle navigation">
        <span class="navbar-toggler-icon"></span>
      </button>
      <div class="collapse navbar-collapse" id="reliefNav">
        <div class="ms-auto d-flex flex-column flex-lg-row gap-2 mt-3 mt-lg-0">
          <a href="resident_dashboard.php" class="btn btn-outline-primary"><i class="fa fa-columns me-1"></i> Dashboard</a>
          <a href="../Main Page/index.php" class="btn btn-outline-secondary"><i class="fa fa-home me-1"></i> Home</a>
          <a href="../Main Page/arco_userLogout.php" class="btn btn-outline-danger"><i class="fa fa-sign-out-alt me-1"></i> Logout</a>
        </div>
      </div>
    </div>
  </nav>

  <div class="container py-4">

    <?php if($f=rr_get_flash()): ?><div class="alert alert-<?= $f['t']==='success'?'success':'danger' ?>"><?= htmlspecialchars($f['m']) ?></div><?php endif; ?>

    <div class="card shadow-sm mb-4">
      <div class="card-header"><strong>Submit a Report</strong></div>
      <div class="card-body">
        <form method="POST" enctype="multipart/form-data" class="row g-3">
          <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrf_token()) ?>" />
          <div class="col-md-4">
            <label class="form-label">Report Type</label>
            <select name="report_type" id="rr-type" class="form-select" required>
              <option value="RECEIVED">I have received my relief goods</option>
              <option value="NOT_RECEIVED">I have not received my relief goods</option>
            </select>
          </div>
          <div class="col-md-4" id="verify-wrap">
            <label class="form-label">Verification Code</label>
            <input type="text" name="verify_code" class="form-control" placeholder="Enter the 6-digit code from LIGA" />
            <div class="form-text">Required for confirming you received the goods.</div>
          </div>
          <div class="col-12">
            <label class="form-label">Details (optional)</label>
            <textarea name="description" class="form-control" rows="3" placeholder="Add any important details..."></textarea>
          </div>
          <div class="col-md-6">
            <label class="form-label">Photo (optional)</label>
            <input type="file" name="photo" accept="image/*" class="form-control" />
            <div class="form-text">JPG, PNG, WEBP, GIF up to 5MB.</div>
          </div>
          <div class="col-12">
            <button class="btn btn-primary"><i class="fa fa-paper-plane me-1"></i>Submit Report</button>
          </div>
        </form>
        <hr class="my-4" />
        <form method="POST" class="d-flex align-items-center gap-2 flex-wrap">
          <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrf_token()) ?>" />
          <input type="hidden" name="request_code" value="1" />
          <button class="btn btn-outline-warning"><i class="fa fa-key me-1"></i>Request Verification Code</button>
          <span class="small text-muted">Use this if you need a code to confirm receipt.</span>
        </form>
      </div>
    </div>

    <div class="card shadow-sm">
      <div class="card-header"><strong>My Reports</strong></div>
      <div class="table-responsive">
        <table class="table table-hover mb-0">
          <thead class="table-light"><tr><th>Date</th><th>Type</th><th>Status</th><th>Details</th><th>Response</th><th>Photo</th></tr></thead>
          <tbody>
            <?php if (empty($rows)): ?>
            <tr><td colspan="6" class="text-center text-muted p-3">No reports submitted yet.</td></tr>
            <?php else: foreach($rows as $r): ?>
            <tr>
              <td><?= htmlspecialchars($r['tstamp']) ?></td>
              <td><span class="badge bg-<?= ($r['report_type']==='RECEIVED'?'success':'warning text-dark') ?>"><?= htmlspecialchars($r['report_type']) ?></span></td>
              <td><span class="badge bg-<?= ($r['status']==='Resolved'?'success':($r['status']==='Acknowledged'?'info':($r['status']==='Rejected'?'secondary':'warning text-dark'))) ?>"><?= htmlspecialchars($r['status']) ?></span></td>
              <td class="text-wrap" style="max-width: 280px; white-space: pre-line;"><?= nl2br(htmlspecialchars($r['description'] ?? '')) ?></td>
              <td class="text-wrap" style="max-width: 280px; white-space: pre-line;"><?= nl2br(htmlspecialchars($r['response_message'] ?? '')) ?><?= $r['responded_by']?('<div class="small text-muted mt-1">By '.htmlspecialchars($r['responded_by']).'</div>'):'' ?></td>
              <td>
                <?php if (!empty($r['photo_path'])): ?>
                  <a class="btn btn-sm btn-outline-secondary" href="../<?= htmlspecialchars($r['photo_path']) ?>" target="_blank"><i class="fa fa-image me-1"></i>View</a>
                <?php endif; ?>
              </td>
            </tr>
            <?php endforeach; endif; ?>
          </tbody>
        </table>
      </div>
    </div>
  </div>

  <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
  <script>
    (function(){
      const typeSel=document.getElementById('rr-type');
      const wrap=document.getElementById('verify-wrap');
      function sync(){ if(!typeSel||!wrap) return; wrap.style.display = (typeSel.value==='RECEIVED')?'block':'none'; }
      if(typeSel){ typeSel.addEventListener('change', sync); sync(); }
    })();
  </script>
</body>
</html>
