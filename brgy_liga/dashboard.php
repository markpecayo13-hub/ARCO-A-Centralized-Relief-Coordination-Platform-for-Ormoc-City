<?php
require_once __DIR__ . '/includes/session.php';
require_once __DIR__ . '/../dbconnect.php';
require_once __DIR__ . '/includes/db_utils.php';
require_once __DIR__ . '/../admin/includes/communications.php';
require_once __DIR__ . '/../includes/csrf.php';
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

// Ensure notification schemas (safe idempotent)
ensure_liga_notifications_schema($conn);
ensure_resident_code_requests_schema($conn);

// Helpers to detect schema
$residentsBrgyCol = detect_residents_barangay_col($conn);

$residentCount = 0;
if ($stmt = $conn->prepare("SELECT COUNT(*) FROM residents WHERE `{$residentsBrgyCol}` = ?")) {
  $stmt->bind_param('s', $barangay);
  $stmt->execute();
  $stmt->bind_result($residentCount);
  $stmt->fetch();
  $stmt->close();
}

$openRequests = 0;
// Prefer canonical barangay_requests; fallback to resident_requests
$hasBarangayRequests = table_exists_cached($conn, 'barangay_requests');
if ($hasBarangayRequests) {
  $brReqBrgyCol = detect_requests_barangay_col($conn);
  $sql = "SELECT COUNT(*) FROM barangay_requests WHERE `{$brReqBrgyCol}` = ? AND status IN ('Pending','In Progress')";
  if ($stmt = $conn->prepare($sql)) {
    $stmt->bind_param('s', $barangay);
    $stmt->execute();
    $stmt->bind_result($openRequests);
    $stmt->fetch();
    $stmt->close();
  }
} else {
  $sql = "SELECT COUNT(*) FROM resident_requests rr JOIN residents r ON rr.username=r.username WHERE r.`{$residentsBrgyCol}`=? AND rr.status IN ('Pending','In Progress')";
  if ($stmt = $conn->prepare($sql)) {
    $stmt->bind_param('s', $barangay);
    $stmt->execute();
    $stmt->bind_result($openRequests);
    $stmt->fetch();
    $stmt->close();
  }
}

$latestAlert = null;
if ($res = $conn->query("SELECT alert_type, description, timestamp FROM disaster_alerts ORDER BY timestamp DESC LIMIT 1")) {
  $latestAlert = $res->fetch_assoc();
  $res->close();
}

// Unread communications for this barangay (admin -> liga)
$unreadCommLiga = 0;
if ($res = $conn->query("SHOW TABLES LIKE 'cswd_communications'")) {
  if ($res->num_rows > 0) {
    $res->close();
    if ($st = $conn->prepare("SELECT COUNT(*) FROM cswd_communications WHERE barangay=? AND sender_role='admin' AND liga_read=0")) {
      $st->bind_param('s', $barangay); $st->execute(); $st->bind_result($unreadCommLiga); $st->fetch(); $st->close();
    }
  } else { $res->close(); }
}

// Distributions KPIs for this barangay
$hasDist = false; $dist30 = 0; $dist7 = 0;
if ($res = $conn->query("SHOW TABLES LIKE 'distributions'")) { $hasDist = $res->num_rows > 0; $res->close(); }
if ($hasDist) {
  if ($st = $conn->prepare("SELECT COUNT(*) FROM distributions WHERE barangay = ? AND created_at >= DATE_SUB(CURDATE(), INTERVAL 30 DAY)")) {
    $st->bind_param('s', $barangay); $st->execute(); $st->bind_result($dist30); $st->fetch(); $st->close();
  }
  if ($st = $conn->prepare("SELECT COUNT(*) FROM distributions WHERE barangay = ? AND created_at >= DATE_SUB(CURDATE(), INTERVAL 7 DAY)")) {
    $st->bind_param('s', $barangay); $st->execute(); $st->bind_result($dist7); $st->fetch(); $st->close();
  }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8" />
  <title>Barangay LIGA Dashboard</title>
  <meta name="viewport" content="width=device-width, initial-scale=1" />
  <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet" />
  <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css" rel="stylesheet" />
  <link href="../assets/css/app.css" rel="stylesheet" />
  <style>
    body {
      background: linear-gradient(135deg, #e0e7ff 0%, #f8fafc 100%);
      font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif;
    }
    .navbar-gradient { background: linear-gradient(135deg, #667eea 0%, #764ba2 100%); }
    .welcome-banner {
      background: linear-gradient(90deg, #667eea 0%, #764ba2 100%);
      color: #fff;
      border-radius: 18px;
      box-shadow: 0 4px 18px rgba(102,126,234,0.08);
      padding: 1.5rem 2rem;
      margin-bottom: 2rem;
      display: flex;
      align-items: center;
      gap: 1.5rem;
    }
    .welcome-banner .fa {
      font-size: 2.5rem;
      opacity: 0.85;
    }
    .card-metric {
      border: none;
      border-radius: 15px;
      box-shadow: 0 0 15px rgba(0,0,0,0.08);
      background: #fff;
      position: relative;
      overflow: hidden;
      transition: box-shadow 0.2s;
    }
    .card-metric:hover {
      box-shadow: 0 8px 32px rgba(102,126,234,0.12);
    }
    .metric-icon {
      position: absolute;
      top: 18px;
      right: 18px;
      font-size: 2.2rem;
      color: #667eea33;
      pointer-events: none;
    }
    .metric-animate {
      animation: popMetric 0.7s cubic-bezier(.77,0,.18,1);
    }
    @keyframes popMetric {
      0% { transform: scale(0.7); opacity: 0.5; }
      60% { transform: scale(1.15); opacity: 1; }
      100% { transform: scale(1); opacity: 1; }
    }
    .tile-primary {
      display:flex; align-items:center; justify-content:center; gap:.6rem; padding:1.1rem 1rem; border-radius:14px; background:linear-gradient(135deg,#667eea,#764ba2); color:#fff; font-weight:500; text-decoration:none; min-height:82px; box-shadow:0 4px 14px rgba(0,0,0,0.12); transition:.18s ease;
    }
    .tile-primary i { color:#fff; font-size:1.2rem; }
    .tile-primary:hover { color:#fff; filter:brightness(1.05); box-shadow:0 6px 18px rgba(0,0,0,0.18); transform:translateY(-2px); }
    .action-grid .tile { display:flex; align-items:center; justify-content:center; gap:.5rem; padding:.9rem 1rem; border:1px solid #e5e7eb; border-radius:12px; background:#fff; color:#334155; text-decoration:none; width:100%; min-height:70px; transition:.15s ease; }
    .action-grid .tile:hover { background:#f8fafc; border-color:#cbd5e1; }
    .action-grid .tile i { color:#667eea; }
    .floating-help-btn {
      position: fixed;
      bottom: 28px;
      right: 28px;
      z-index: 1050;
      background: linear-gradient(135deg, #667eea, #764ba2);
      color: #fff;
      border-radius: 50%;
      width: 56px;
      height: 56px;
      display: flex;
      align-items: center;
      justify-content: center;
      font-size: 1.7rem;
      box-shadow: 0 4px 16px rgba(102,126,234,0.18);
      border: none;
      transition: background 0.2s, box-shadow 0.2s;
    }
    .floating-help-btn:hover, .floating-help-btn:focus {
      background: linear-gradient(135deg, #5a6fd8, #6a4190);
      color: #fff;
      box-shadow: 0 8px 32px rgba(102,126,234,0.24);
    }
  </style>
</head>
<body>
  <nav class="navbar navbar-expand-lg navbar-dark navbar-gradient shadow-sm">
    <div class="container-fluid">
      <a class="navbar-brand nav-brand" href="#"><i class="fa fa-landmark me-2"></i>Barangay LIGA</a>
      <button class="navbar-toggler" type="button" data-bs-toggle="collapse" data-bs-target="#ligaNav" aria-controls="ligaNav" aria-expanded="false" aria-label="Toggle navigation">
        <span class="navbar-toggler-icon"></span>
      </button>
      <div class="collapse navbar-collapse" id="ligaNav">
        <ul class="navbar-nav ms-auto align-items-lg-center mt-3 mt-lg-0 gap-2">
          <li class="nav-item">
            <a class="nav-link text-white" href="purok_monitor.php"><i class="fa fa-map me-1"></i>Purok Monitor</a>
          </li>
        </ul>
        <div class="ms-lg-3 d-flex align-items-center gap-3 mt-2 mt-lg-0">
          <div class="dropdown">
            <button id="ligaNotifBtn" class="btn btn-sm btn-outline-light position-relative dropdown-toggle" type="button" data-bs-toggle="dropdown" aria-expanded="false">
              <i class="fa fa-bell"></i>
              <span id="ligaNotifBadge" class="position-absolute top-0 start-100 translate-middle badge rounded-pill bg-danger d-none">0</span>
            </button>
            <div class="dropdown-menu dropdown-menu-end p-0" style="min-width: 340px; max-height: 420px; overflow-y: auto;">
              <div class="border-bottom px-3 py-2 d-flex justify-content-between align-items-center">
                <strong class="small">Notifications</strong>
                <div class="d-flex align-items-center gap-2">
                  <span id="pendingCodeReqs" class="badge bg-secondary"></span>
                  <button id="ligaMarkAllBtn" class="btn btn-sm btn-outline-secondary">Mark all read</button>
                </div>
              </div>
              <div id="ligaNotifList" class="list-group list-group-flush small">
                <div class="list-group-item text-muted">Loading...</div>
              </div>
            </div>
          </div>
          <span class="text-white-50 small">Signed in as <?= htmlspecialchars($username) ?></span>
          <a class="btn btn-sm btn-outline-light" href="logout.php"><i class="fa fa-right-from-bracket me-1"></i>Logout</a>
        </div>
      </div>
    </div>
  </nav>

  <div class="container my-4">
    <div class="welcome-banner mb-4">
      <i class="fa fa-handshake-angle"></i>
      <div>
        <h2 class="mb-1">Welcome, <?= htmlspecialchars($barangay) ?>!</h2>
        <div class="fs-5">Your Barangay LIGA dashboard is ready. Manage residents, monitor relief, and stay updated with alerts and requests.</div>
      </div>
    </div>

    <div class="row g-3 mb-4">
      <div class="col-sm-6 col-lg-3">
        <div class="card card-metric p-3 metric-animate">
          <div class="text-muted small">Registered Residents</div>
          <div class="fs-3 fw-bold text-primary-custom"><i class="fa fa-users metric-icon"></i><?= (int)$residentCount ?></div>
        </div>
      </div>
      <div class="col-sm-6 col-lg-3">
        <div class="card card-metric p-3 metric-animate">
          <div class="text-muted small">Open Requests</div>
          <div class="fs-3 fw-bold text-warning"><i class="fa fa-inbox metric-icon"></i><?= (int)$openRequests ?></div>
        </div>
      </div>
      <div class="col-sm-12 col-lg-6">
        <div class="card card-metric p-3 metric-animate">
          <div class="text-muted small">Latest Alert</div>
          <div class="fw-semibold"><i class="fa fa-bell metric-icon"></i>
            <?= $latestAlert ? (htmlspecialchars($latestAlert['alert_type']).': '.htmlspecialchars($latestAlert['description'])) : 'No alerts' ?>
          </div>
        </div>
      </div>
      <?php if ($hasDist): ?>
      <div class="col-sm-6 col-lg-3">
        <div class="card card-metric p-3 metric-animate">
          <div class="text-muted small">Distributions (30d)</div>
          <div class="fs-3 fw-bold text-success"><i class="fa fa-truck metric-icon"></i><?= (int)$dist30 ?></div>
          <div class="small text-muted">Last 7d: <?= (int)$dist7 ?></div>
        </div>
      </div>
      <?php endif; ?>
    </div>
  <!-- Floating Help Button -->
  <button class="floating-help-btn" title="Help & Tips" onclick="alert('Quick tips: Use the dashboard tiles to access key features. Hover for more info. For support, contact your admin.')">
    <i class="fa fa-question-circle"></i>
  </button>

    <div class="card mb-4">
      <div class="card-header"><strong>Primary Actions</strong></div>
      <div class="card-body">
        <div class="row g-3">
          <div class="col-md-4 col-lg-3"><a class="tile-primary" href="barangay_resident_management.php"><i class="fa fa-users"></i><span>Manage Residents</span></a></div>
          <div class="col-md-4 col-lg-3"><a class="tile-primary" href="evacuee_reporting.php"><i class="fa fa-people-roof"></i><span>Evacuee Live Reporting</span></a></div>
          <div class="col-md-4 col-lg-3"><a class="tile-primary" href="barangay_resident_requests.php"><i class="fa fa-inbox"></i><span>Resident Requests</span></a></div>
          <div class="col-md-4 col-lg-3"><a class="tile-primary" href="registration_requests.php"><i class="fa fa-user-check"></i><span>Registration Requests</span></a></div>
          <div class="col-md-4 col-lg-3"><a class="tile-primary" href="barangay_relief_goods.php"><i class="fa fa-gift"></i><span>Relief Goods</span></a></div>
          <div class="col-md-4 col-lg-3"><a class="tile-primary position-relative" href="ligacomms.php"><i class="fa fa-comments"></i><span>Messages</span><?php if ((int)$unreadCommLiga > 0): ?><span class="position-absolute top-0 start-100 translate-middle badge rounded-pill bg-danger"><?=(int)$unreadCommLiga?></span><?php endif; ?></a></div>
          <div class="col-md-4 col-lg-3"><a class="tile-primary" href="purok_monitor.php"><i class="fa fa-map"></i><span>Purok Monitor</span></a></div>
          <div class="col-md-4 col-lg-3"><a class="tile-primary" href="inventory_logs.php"><i class="fa fa-clipboard-list"></i><span>Inventory Logs</span></a></div>
        </div>
      </div>
    </div>
    <div class="card">
      <div class="card-header"><strong>Additional Tools & Logs</strong></div>
      <div class="card-body action-grid">
        <div class="row row-cols-2 row-cols-md-3 row-cols-xl-4 g-3">
          <div class="col"><a class="tile" href="barangay_resident_status.php"><i class="fa fa-person-shelter"></i><span>Evacuation Status</span></a></div>
          <div class="col"><a class="tile" href="resident_relief_reports.php"><i class="fa fa-handshake-angle"></i><span>Relief Reports</span></a></div>
          <div class="col"><a class="tile" href="relief_logs.php"><i class="fa fa-truck"></i><span>Relief Logs</span></a></div>
          <?php if ($hasDist): ?>
            <div class="col"><a class="tile" href="distributions.php"><i class="fa fa-truck-fast"></i><span>Distributions</span></a></div>
          <?php endif; ?>
          <div class="col"><a class="tile" href="evacuee_reports.php"><i class="fa fa-book"></i><span>View Evacuee Reports</span></a></div>
          <div class="col"><a class="tile" href="residency_requests.php"><i class="fa fa-id-card"></i><span>Residency Updates</span></a></div>
          <div class="col"><a class="tile" href="barangay_announcements.php"><i class="fa fa-bullhorn"></i><span>Announcements</span></a></div>
        </div>
      </div>
    </div>

    
  </div>

  <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
  <script>
  const CSRF_TOKEN = '<?= htmlspecialchars(function_exists('csrf_token') ? csrf_token() : '') ?>';
  async function fetchLigaNotifications(){
    try {
      const r = await fetch('fetch_liga_notifications.php');
      if(!r.ok) return;
      const data = await r.json();
      const badge = document.getElementById('ligaNotifBadge');
      const list = document.getElementById('ligaNotifList');
      const pendingSpan = document.getElementById('pendingCodeReqs');
      pendingSpan.textContent = 'Pending Code Requests: '+data.pending_code_requests;
      if(data.unread_count>0){ badge.textContent=data.unread_count; badge.classList.remove('d-none'); } else { badge.classList.add('d-none'); }
      list.innerHTML='';
      if(!data.notifications.length){ list.innerHTML='<div class="list-group-item text-muted">No notifications.</div>'; return; }
          data.notifications.forEach(n=>{
            const item=document.createElement('div'); item.className='list-group-item d-flex justify-content-between align-items-start gap-2';
            const link = notificationLinkForType(n.type);
            const actionBtns = [];
            if (!n.is_read) actionBtns.push('<button class="btn btn-sm btn-outline-primary" data-id="'+n.id+'">Mark Read</button>');
            if (link) actionBtns.push('<a class="btn btn-sm btn-secondary" href="'+link+'" title="Go to page"><i class="fa fa-arrow-right"></i></a>');
            if (n.is_read && !link) actionBtns.push('<span class="badge bg-success">Read</span>');
            item.innerHTML =
              '<div><div class="fw-semibold">'+escapeHtml(n.title)+'</div><div class="text-muted">'+escapeHtml(n.message)+'</div><div class="small text-secondary">'+escapeHtml(n.created_at)+'</div></div>'+
              '<div class="ms-2 d-flex flex-column flex-md-row gap-1">'+actionBtns.join('')+'</div>';
            list.appendChild(item);
          });
      list.querySelectorAll('button[data-id]').forEach(btn=>{
        btn.addEventListener('click', async ()=>{
          const id=btn.getAttribute('data-id');
          btn.disabled=true;
          const formData=new FormData(); formData.append('id',id); formData.append('csrf_token',CSRF_TOKEN);
          const resp=await fetch('mark_liga_notification_read.php',{method:'POST',body:formData});
          if(resp.ok){ fetchLigaNotifications(); }
        });
      });
    } catch(e){ console.error(e); }
  }
  document.getElementById('ligaMarkAllBtn').addEventListener('click', async ()=>{
    try{
      const fd=new FormData(); fd.append('csrf_token',CSRF_TOKEN);
      const r=await fetch('mark_all_liga_notifications_read.php',{method:'POST',body:fd});
      if (r.ok) fetchLigaNotifications();
    }catch(e){ console.error(e); }
  });
  function escapeHtml(s){ return s.replace(/[&<>"']/g, c=>({ '&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;','\'':'&#39;' }[c])); }
    function escapeHtml(s){ return (s||'').replace(/[&<>"']/g, c=>({ '&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;','\'':'&#39;' }[c])); }
    function notificationLinkForType(t){
      switch(t){
        case 'registration_request': return 'registration_requests.php';
        case 'resident_relief_report': return 'resident_relief_reports.php';
        case 'code_request': return 'barangay_resident_requests.php';
        case 'purok_change_request': return 'barangay_resident_management.php';
        default: return '';
      }
    }
  fetchLigaNotifications();
  setInterval(fetchLigaNotifications, 15000);
  </script>
</body>
</html>
