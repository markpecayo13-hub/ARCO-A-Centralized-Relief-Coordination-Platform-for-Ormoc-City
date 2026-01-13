<?php
require_once __DIR__.'/includes/session.php';
require_once __DIR__.'/includes/db_utils.php';
include '../dbconnect.php';
include_once '../includes/csrf.php';
include_once '../includes/audit.php';
// Use admin requests helper to ensure canonical table exists
@include_once __DIR__ . '/../admin/includes/requests.php';
if (function_exists('ensure_barangay_requests_schema')) { ensure_barangay_requests_schema($conn); }
liga_require_login();

$username = $_SESSION['brgyliga_username'];

// Get barangay name from brgyliga table
$barangay_name = '';
if ($stmt = $conn->prepare('SELECT barangay_name FROM brgyliga WHERE username = ?')) {
    $stmt->bind_param('s', $username);
    $stmt->execute();
    $stmt->bind_result($barangay_name);
    $stmt->fetch();
    $stmt->close();
}

// Handle submission: create a barangay request for relief packs/goods
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['request_desc'], $_POST['packs_requested'])) {
    if (!csrf_validate($_POST['csrf_token'] ?? '')) { http_response_code(400); die('Invalid CSRF token'); }
    $request_desc = trim($_POST['request_desc'] ?? '');
    $packs_requested = max(0, (int)($_POST['packs_requested'] ?? 0));
    $remarks = trim($_POST['remarks'] ?? '');

    // Insert into canonical barangay_requests
    $req_type = 'Relief Pack Request';
    $status = 'Pending';
    // Detect barangay column in barangay_requests
    $brCol = 'barangay';
    if ($r = $conn->query("SHOW COLUMNS FROM barangay_requests LIKE 'barangay'")) { if ($r->num_rows === 0) { $brCol = 'barangay_name'; } $r->close(); }
    $sql = "INSERT INTO barangay_requests (`{$brCol}`, request_type, message, packs_requested, status, username, created_by, category, severity, submitted_at) VALUES (?,?,?,?,? , NULL, ?, 'Relief', NULL, NOW())";
    if ($stmt = $conn->prepare($sql)) {
        $msg = $request_desc . ($remarks ? ("\n\n".$remarks) : '');
        $stmt->bind_param('sssiss', $barangay_name, $req_type, $msg, $packs_requested, $status, $username);
        $ok = $stmt->execute();
        $stmt->close();
        if ($ok) {
            audit_log($conn, 'liga_submit_relief_request', 'Barangay: '.$barangay_name.' | Packs: '.$packs_requested.' | Desc: '.substr($request_desc,0,120), 'brgy_liga', $username);
            $_SESSION['success'] = 'Relief request submitted successfully.'; header('Location: barangay_relief_goods.php'); exit(); }
        else { $error = 'Failed to submit relief request.'; }
    } else {
        $error = 'Submission unavailable (schema mismatch). Please contact admin.';
    }
}

// Fetch recent distributions to this barangay (align with admin distributions)
$distLogs = null; $hasDist = false;
if ($res = $conn->query("SHOW TABLES LIKE 'distributions'")) { $hasDist = $res->num_rows > 0; $res->close(); }
if ($hasDist) {
    $sql = "SELECT d.created_at AS ts, d.quantity, d.status, IFNULL(rp.pack_name,'(Pack #'+CAST(d.pack_id AS CHAR)+')') AS pack_name, IFNULL(rc.name,'Center #'+CAST(d.center_id AS CHAR)) AS center_name
            FROM distributions d
            LEFT JOIN relief_packs rp ON rp.id = d.pack_id
            LEFT JOIN relief_centers rc ON rc.id = d.center_id
            WHERE d.barangay = ?
            ORDER BY d.created_at DESC
            LIMIT 50";
    if ($stmt = $conn->prepare($sql)) { $stmt->bind_param('s', $barangay_name); $stmt->execute(); $distLogs = $stmt->get_result(); }
}

// Fetch recent relief-related requests for this barangay
// Fetch available relief packs to sync with admin packs (optional helper)
$packOptions = null;
if (table_exists_cached($conn, 'relief_packs')) {
    if ($st = $conn->prepare('SELECT id, pack_name FROM relief_packs ORDER BY pack_name ASC')) {
        $st->execute();
        $packOptions = $st->get_result();
    }
}
 
$myReqs = null; $hasBR = false; if ($res = $conn->query("SHOW TABLES LIKE 'barangay_requests'")) { $hasBR = $res->num_rows > 0; $res->close(); }
if ($hasBR) {
    $brCol = 'barangay'; if ($res = $conn->query("SHOW COLUMNS FROM barangay_requests LIKE 'barangay'")) { if ($res->num_rows === 0) $brCol = 'barangay_name'; $res->close(); }
    $sql = "SELECT id, request_type, packs_requested, status, submitted_at FROM barangay_requests WHERE `{$brCol}` = ? AND request_type LIKE 'Relief%' ORDER BY submitted_at DESC LIMIT 20";
    if ($stmt = $conn->prepare($sql)) { $stmt->bind_param('s', $barangay_name); $stmt->execute(); $myReqs = $stmt->get_result(); }
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>Relief Goods - Barangay LIGA</title>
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
        .relief-header {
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
            <i class="fa fa-gift me-2"></i>Barangay LIGA
        </a>
        <button class="navbar-toggler" type="button" data-bs-toggle="collapse" data-bs-target="#ligaReliefNav" aria-controls="ligaReliefNav" aria-expanded="false" aria-label="Toggle navigation">
            <span class="navbar-toggler-icon"></span>
        </button>
        <div class="collapse navbar-collapse" id="ligaReliefNav">
            <div class="ms-auto d-flex gap-2 align-items-center mt-3 mt-lg-0">
                <span class="text-white-50 small"><?= htmlspecialchars($username); ?></span>
                <a href="logout.php" class="btn btn-outline-light btn-sm">Logout</a>
            </div>
        </div>
    </div>
</nav>

<div class="container my-4">
    <div class="d-flex flex-column flex-lg-row justify-content-between align-items-start align-items-lg-center gap-2 mb-3">
        <div class="d-flex align-items-center gap-2 flex-wrap">
            <a href="dashboard.php" class="btn btn-outline-secondary"><i class="fa fa-arrow-left me-1"></i>Back to Dashboard</a>
            <h3 class="mb-0">Relief Goods — <?= htmlspecialchars($barangay_name) ?></h3>
        </div>
    </div>
    <div class="card relief-card mb-4">
        <div class="card-body">
            <h5 class="card-title mb-3 relief-header">📦 Request Relief Packs</h5>
            <?php if (isset($error)): ?>
                    <div class="alert alert-danger"><?= $error ?></div>
            <?php elseif (isset($_SESSION['success'])): ?>
                    <div class="alert alert-success"><?= $_SESSION['success']; unset($_SESSION['success']); ?></div>
            <?php endif; ?>
            <form method="POST" class="row g-3">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrf_token()) ?>">
                <?php if ($packOptions && $packOptions->num_rows > 0): ?>
                <div class="col-md-6">
                    <label class="form-label">Choose a predefined pack</label>
                    <select id="pack_select" class="form-select" onchange="if(this.value){ const t=document.getElementById('req_desc'); if(!t.value||confirm('Replace description with selected pack name?')) t.value=this.options[this.selectedIndex].text; }">
                        <option value="">-- Select Pack (optional) --</option>
                        <?php while ($p = $packOptions->fetch_assoc()): ?>
                            <option value="<?= (int)$p['id'] ?>"><?= htmlspecialchars($p['pack_name']) ?></option>
                        <?php endwhile; ?>
                    </select>
                </div>
                <?php endif; ?>
                <div class="col-md-6">
                    <label class="form-label">Pack / Aid Description</label>
                    <input type="text" id="req_desc" name="request_desc" required class="form-control" placeholder="e.g., Family Food Packs">
                </div>
                <div class="col-md-3">
                    <label class="form-label">Packs Requested</label>
                    <input type="number" name="packs_requested" min="1" required class="form-control">
                </div>
                <div class="col-12">
                    <label class="form-label">Remarks (optional)</label>
                    <textarea name="remarks" rows="3" class="form-control" placeholder="Any additional details..."></textarea>
                </div>
                <div class="col-12">
                    <button type="submit" class="btn btn-success">Submit</button>
                </div>
            </form>
        </div>
    </div>

    <div class="card relief-card mb-4">
        <div class="card-body">
            <h5 class="card-title mb-3 relief-header">🚚 Recent Distributions to <?= htmlspecialchars($barangay_name) ?></h5>
            <?php if ($distLogs && $distLogs->num_rows > 0): ?>
                <div class="table-responsive">
                    <table class="table table-sm table-bordered align-middle relief-table">
                        <thead class="table-light">
                            <tr>
                                <th>Pack</th>
                                <th>Center</th>
                                <th>Quantity</th>
                                <th>Status</th>
                                <th>Submitted At</th>
                            </tr>
                        </thead>
                        <tbody>
                        <?php while ($row = $distLogs->fetch_assoc()): ?>
                            <tr>
                                <td><?= htmlspecialchars($row['pack_name'] ?? 'N/A') ?></td>
                                <td><?= htmlspecialchars($row['center_name'] ?? 'N/A') ?></td>
                                <td><?= (int)$row['quantity'] ?></td>
                                <td><?= htmlspecialchars($row['status']) ?></td>
                                <td><?= !empty($row['ts']) ? date("F j, Y g:i A", strtotime($row['ts'])) : '-' ?></td>
                            </tr>
                        <?php endwhile; ?>
                        </tbody>
                    </table>
                </div>
            <?php else: ?>
                <p class="text-muted mb-0">No distributions found for your barangay.</p>
            <?php endif; ?>
        </div>
    </div>

    <div class="card relief-card">
        <div class="card-body">
            <h5 class="card-title mb-3 relief-header">📝 Your Recent Relief Requests</h5>
            <?php if ($myReqs && $myReqs->num_rows > 0): ?>
                <div class="table-responsive">
                    <table class="table table-sm table-bordered align-middle relief-table">
                        <thead class="table-light">
                            <tr>
                                <th>Type</th>
                                <th>Packs</th>
                                <th>Status</th>
                                <th>Submitted</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php while ($row = $myReqs->fetch_assoc()): ?>
                                <tr>
                                    <td><?= htmlspecialchars($row['request_type']) ?></td>
                                    <td><?= (int)($row['packs_requested'] ?? 0) ?></td>
                                    <td><?= htmlspecialchars($row['status']) ?></td>
                                    <td><?= htmlspecialchars($row['submitted_at']) ?></td>
                                </tr>
                            <?php endwhile; ?>
                        </tbody>
                    </table>
                </div>
            <?php else: ?>
                <p class="text-muted mb-0">No recent relief requests.</p>
            <?php endif; ?>
        </div>
    </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>

</body>
</html>
