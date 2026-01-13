<?php
require_once __DIR__.'/includes/session.php';
include '../dbconnect.php';
include_once '../includes/csrf.php';
include_once '../includes/audit.php';
require_once __DIR__.'/includes/db_utils.php';
liga_require_login();

$brgy_user = $_SESSION['brgyliga_username'];

// Get assigned barangay name (prepared)
$barangay_name = '';
if ($stmt = $conn->prepare('SELECT barangay_name FROM brgyliga WHERE username = ?')) {
    $stmt->bind_param('s', $brgy_user);
    $stmt->execute();
    $stmt->bind_result($barangay_name);
    $stmt->fetch();
    $stmt->close();
}

// Handle remarks submission (resident_requests only)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['submit_remarks'])) {
    // CSRF validation
    if (!csrf_validate(isset($_POST['csrf_token']) ? $_POST['csrf_token'] : '')) {
        http_response_code(400);
        die('Invalid CSRF token');
    }

    $request_id = isset($_POST['request_id']) ? (int)$_POST['request_id'] : 0;
    $remarks = isset($_POST['remarks']) ? trim($_POST['remarks']) : '';
    $remarks_by = $brgy_user; // Or a label like 'Barangay LIGA'

    // Only attempt update if resident_requests table exists
    $hasResidentRequests = false;
    if ($res = $conn->query("SHOW TABLES LIKE 'resident_requests'")) { $hasResidentRequests = $res->num_rows > 0; $res->close(); }
    if ($hasResidentRequests && $request_id > 0) {
        if ($stmt = $conn->prepare('UPDATE resident_requests SET remarks = ?, remarks_by = ? WHERE id = ?')) {
            $stmt->bind_param('ssi', $remarks, $remarks_by, $request_id);
            if ($stmt->execute()) {
                audit_log($conn, 'liga_request_remarks', 'resident_requests ID '.$request_id.' | by '.$remarks_by, 'brgy_liga', $brgy_user);
            }
            $stmt->close();
        }
    }

    $_SESSION['success'] = 'Remarks successfully submitted!';
    header('Location: barangay_resident_requests.php');
    exit();
}

// Handle barangay_requests moderation (status/remarks)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['submit_br_update'])) {
    if (!csrf_validate(isset($_POST['csrf_token']) ? $_POST['csrf_token'] : '')) {
        http_response_code(400);
        die('Invalid CSRF token');
    }

    $id = isset($_POST['br_request_id']) ? (int)$_POST['br_request_id'] : 0;
    $new_status = isset($_POST['new_status']) ? trim($_POST['new_status']) : '';
    $new_remarks = isset($_POST['new_remarks']) ? trim($_POST['new_remarks']) : '';

    $allowed = ['Pending','In Progress','Completed','Rejected','Cancelled'];
    if (!in_array($new_status, $allowed, true)) { $new_status = 'Pending'; }

    if ($id > 0 && table_exists_cached($conn, 'barangay_requests')) {
        $brCol = detect_requests_barangay_col($conn);

        // Verify request belongs to this barangay
        $okBelongs = false;
        if ($st = $conn->prepare("SELECT id FROM barangay_requests WHERE id = ? AND `{$brCol}` = ? LIMIT 1")) {
            $st->bind_param('is', $id, $barangay_name);
            $st->execute();
            $st->store_result();
            $okBelongs = $st->num_rows === 1;
            $st->close();
        }

        if ($okBelongs) {
            $sets = ['status = ?'];
            $types = 's';
            $params = [$new_status];

            // Optional remarks column(s)
            $remarksCol = null;
            foreach (['remarks','notes'] as $rc) { if (column_exists_cached($conn, 'barangay_requests', $rc)) { $remarksCol = $rc; break; } }
            if ($remarksCol && $new_remarks !== '') { $sets[] = "`{$remarksCol}` = ?"; $types .= 's'; $params[] = $new_remarks; }

            // Actor column if present
            $actorCol = null;
            foreach (['remarks_by','updated_by','handled_by','moderated_by'] as $ac) { if (column_exists_cached($conn, 'barangay_requests', $ac)) { $actorCol = $ac; break; } }
            if ($actorCol) { $sets[] = "`{$actorCol}` = ?"; $types .= 's'; $params[] = $brgy_user.' (LIGA)'; }

            // Timestamp if present
            $tsCol = null;
            foreach (['updated_at','modified_at'] as $tc) { if (column_exists_cached($conn, 'barangay_requests', $tc)) { $tsCol = $tc; break; } }
            if ($tsCol) { $sets[] = "`{$tsCol}` = NOW()"; }

            $sql = "UPDATE barangay_requests SET ".implode(', ', $sets)." WHERE id = ? AND `{$brCol}` = ?";

            if ($stmt = $conn->prepare($sql)) {
                // Build bind params dynamically
                $typesFull = $types . 'is';
                $bind = [$typesFull];
                foreach ($params as $i => $p) { $bind[] = &$params[$i]; }
                $bind[] = &$id;
                $bind[] = &$barangay_name;
                call_user_func_array([$stmt,'bind_param'], $bind);
                if ($stmt->execute()) {
                    audit_log($conn, 'liga_update_br_request_status', 'barangay_requests ID '.$id.' -> '.$new_status.( $new_remarks!=='' ? ' | remarks set' : '' ), 'brgy_liga', $brgy_user);
                    $_SESSION['success'] = 'Request updated.';
                }
                $stmt->close();
            }
        }
    }

    header('Location: barangay_resident_requests.php');
    exit();
}

// Fetch resident requests for the barangay (prefer barangay_requests if available)
$requests = null;
$hasBarangayRequests = table_exists_cached($conn, 'barangay_requests');
$hasResidentRequests = table_exists_cached($conn, 'resident_requests');

// Detect residents barangay column
$residentsBrgyCol = detect_residents_barangay_col($conn);

if ($hasBarangayRequests) {
    // Detect barangay column in barangay_requests
    $brReqBrgyCol = detect_requests_barangay_col($conn);
    $sql = "SELECT id, request_type, message, status, submitted_at, username FROM barangay_requests WHERE `{$brReqBrgyCol}` = ? ORDER BY submitted_at DESC";
    if ($stmt = $conn->prepare($sql)) { $stmt->bind_param('s', $barangay_name); $stmt->execute(); $requests = $stmt->get_result(); }
} elseif ($hasResidentRequests) {
    $sql = "SELECT rr.id, rr.request_type, rr.message, rr.status, rr.submitted_at, rr.remarks, r.first_name, r.last_name, r.`{$residentsBrgyCol}` AS barangay_name, rr.username FROM resident_requests rr JOIN residents r ON rr.username = r.username WHERE r.`{$residentsBrgyCol}` = ? ORDER BY rr.submitted_at DESC";
    if ($stmt = $conn->prepare($sql)) { $stmt->bind_param('s', $barangay_name); $stmt->execute(); $requests = $stmt->get_result(); }
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>Resident Requests</title>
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
        .requests-card {
            box-shadow: 0 4px 24px rgba(102,126,234,0.08), 0 1.5px 6px rgba(118,75,162,0.06);
            border-radius: 18px;
            border: none;
            background: #fff;
        }
        .requests-table th {
            background: #eef2ff;
            color: #4f46e5;
            font-weight: 600;
            border-top: none;
        }
        .requests-table td {
            vertical-align: middle;
        }
        .requests-table tr:hover {
            background: #f3f4f6;
        }
        .requests-header {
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
            <i class="fa fa-inbox me-2"></i>Barangay LIGA
        </a>
        <button class="navbar-toggler" type="button" data-bs-toggle="collapse" data-bs-target="#ligaReqNav" aria-controls="ligaReqNav" aria-expanded="false" aria-label="Toggle navigation">
            <span class="navbar-toggler-icon"></span>
        </button>
        <div class="collapse navbar-collapse" id="ligaReqNav">
            <div class="ms-auto d-flex gap-2 align-items-center mt-3 mt-lg-0">
                <span class="text-white-50 small"><?= htmlspecialchars($brgy_user); ?></span>
                <a href="logout.php" class="btn btn-outline-light btn-sm">Logout</a>
            </div>
        </div>
    </div>
</nav>
<div class="container my-4">
    <div class="row mb-3">
        <div class="col-lg-8 d-flex align-items-center gap-2 flex-wrap">
            <a href="dashboard.php" class="btn btn-outline-secondary"><i class="fa fa-arrow-left me-1"></i>Back to Dashboard</a>
            <h3 class="mb-0 fw-bold text-primary"><i class="fa fa-inbox me-2"></i>Resident Requests — <?= htmlspecialchars($barangay_name) ?></h3>
        </div>
    </div>
    <div class="requests-card card mb-4">
        <div class="requests-header d-flex justify-content-between align-items-center">
            <h5 class="mb-0"><i class="fa fa-inbox me-2"></i>Resident Requests</h5>
        </div>
        <div class="card-body">
            <?php if (!empty($_SESSION['success'])): ?>
                <div class="alert alert-success alert-dismissible fade show" role="alert">
                    <?= htmlspecialchars($_SESSION['success']); unset($_SESSION['success']); ?>
                    <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
                </div>
            <?php endif; ?>
            <?php if ($requests && $requests->num_rows > 0): ?>
                <div class="table-responsive">
                    <table class="requests-table table table-hover align-middle text-center mb-0">
                        <thead>
                            <tr>
                                <?php if ($hasResidentRequests): ?><th>Resident</th><?php endif; ?>
                                <th>Request Type</th>
                                <th>Message</th>
                                <th>Status</th>
                                <th>Submitted At</th>
                                <th>Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php while ($row = $requests->fetch_assoc()): ?>
                            <tr>
                                <?php if ($hasResidentRequests): ?><td><?= htmlspecialchars(($row['first_name'] ?? '') . ' ' . ($row['last_name'] ?? '')) ?></td><?php endif; ?>
                                <td><?= htmlspecialchars($row['request_type']) ?></td>
                                <td class="text-start"><?= nl2br(htmlspecialchars($row['message'])) ?></td>
                                <td><span class="badge bg-<?php echo ($row['status']==='Pending'?'warning':($row['status']==='In Progress'?'info':'success')); ?>"><?= htmlspecialchars($row['status']) ?></span></td>
                                <td><?= htmlspecialchars($row['submitted_at']) ?></td>
                                <td>
                                    <?php if ($hasResidentRequests): ?>
                                        <form method="POST" class="d-grid gap-2">
                                            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrf_token()) ?>">
                                            <input type="hidden" name="request_id" value="<?= (int)$row['id'] ?>">
                                            <textarea name="remarks" rows="2" class="form-control form-control-sm" placeholder="Enter remarks here"><?= htmlspecialchars($row['remarks'] ?? '') ?></textarea>
                                            <button type="submit" name="submit_remarks" class="btn btn-primary btn-sm">Send Remarks</button>
                                        </form>
                                    <?php else: ?>
                                        <form method="POST" class="d-grid gap-2">
                                            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrf_token()) ?>">
                                            <input type="hidden" name="br_request_id" value="<?= (int)$row['id'] ?>">
                                            <select name="new_status" class="form-select form-select-sm">
                                                <?php $statuses = ['Pending','In Progress','Completed','Rejected','Cancelled']; foreach ($statuses as $s): ?>
                                                    <option value="<?= htmlspecialchars($s) ?>" <?= ($row['status'] === $s ? 'selected' : '') ?>><?= htmlspecialchars($s) ?></option>
                                                <?php endforeach; ?>
                                            </select>
                                            <input type="text" name="new_remarks" class="form-control form-control-sm" placeholder="Remarks (optional)">
                                            <button type="submit" name="submit_br_update" class="btn btn-primary btn-sm">Update</button>
                                        </form>
                                    <?php endif; ?>
                                </td>
                            </tr>
                            <?php endwhile; ?>
                        </tbody>
                    </table>
                </div>
            <?php else: ?>
                <p class="text-muted mb-0">No resident requests available for this barangay.</p>
            <?php endif; ?>
        </div>
    </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>
