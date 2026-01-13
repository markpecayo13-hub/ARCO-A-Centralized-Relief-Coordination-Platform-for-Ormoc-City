<?php
include("../dbconnect.php");
require_once __DIR__ . '/../includes/session_user.php';
require_resident();
@include_once __DIR__ . '/../admin/includes/requests.php';

if (!isset($_SESSION['resident_username'])) { header("Location: ../Main Page/arco_userLogin.php"); exit(); }
$username = $_SESSION['resident_username'];

// Ensure schema exists when helper available
if (function_exists('ensure_barangay_requests_schema')) { ensure_barangay_requests_schema($conn); }

$requests = [];
$useCanonical = false;
$probe = $conn->query("SHOW TABLES LIKE 'barangay_requests'");
if ($probe && $probe->num_rows > 0) { $useCanonical = true; }

if ($useCanonical) {
        $sql = "SELECT request_type, message, status, submitted_at FROM barangay_requests WHERE username = ? ORDER BY submitted_at DESC";
} else {
        $sql = "SELECT request_type, message, status, submitted_at FROM resident_requests WHERE username = ? ORDER BY submitted_at DESC";
}
if ($stmt = $conn->prepare($sql)) { $stmt->bind_param('s', $username); $stmt->execute(); $res = $stmt->get_result(); if ($res) { $requests = $res->fetch_all(MYSQLI_ASSOC); } }
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>My Requests History - ARCO</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css" rel="stylesheet">
    <link href="../assets/css/app.css" rel="stylesheet">
</head>
<body>
    <nav class="navbar navbar-expand-lg sticky-top navbar-light bg-white shadow-sm">
        <div class="container">
            <a class="navbar-brand" href="resident_dashboard.php"><i class="fas fa-list me-2"></i>My Requests</a>
            <button class="navbar-toggler" type="button" data-bs-toggle="collapse" data-bs-target="#historyNav" aria-controls="historyNav" aria-expanded="false" aria-label="Toggle navigation">
                <span class="navbar-toggler-icon"></span>
            </button>
            <div class="collapse navbar-collapse" id="historyNav">
                <div class="ms-auto d-flex flex-column flex-lg-row gap-2 mt-3 mt-lg-0">
                    <a href="resident_dashboard.php" class="btn btn-outline-primary"><i class="fas fa-columns me-1"></i> Dashboard</a>
                    <a href="../Main Page/index.php" class="btn btn-outline-secondary"><i class="fas fa-home me-1"></i> Home</a>
                    <a href="../Main Page/arco_userLogout.php" class="btn btn-outline-danger"><i class="fas fa-sign-out-alt me-1"></i> Logout</a>
                </div>
            </div>
        </div>
    </nav>

    <div class="container py-4">
        <?php if (!empty($requests)): ?>
        <div class="card shadow-sm">
            <div class="card-body">
                <div class="d-flex justify-content-between align-items-center mb-3">
                    <h5 class="mb-0">Submitted Requests</h5>
                    <a href="submit_request.php" class="btn btn-sm btn-success"><i class="fas fa-paper-plane me-1"></i> New Request</a>
                </div>
                <div class="table-responsive">
                    <table class="table table-striped align-middle">
                        <thead>
                            <tr>
                                <th>Request Type</th>
                                <th>Message</th>
                                <th>Status</th>
                                <th>Submitted At</th>
                            </tr>
                        </thead>
                        <tbody>
                        <?php foreach ($requests as $req): ?>
                            <tr>
                                <td><?php echo htmlspecialchars($req['request_type']); ?></td>
                                <td class="small text-muted"><?php echo nl2br(htmlspecialchars($req['message'])); ?></td>
                                <td>
                                    <?php $st=$req['status']; $badge = ($st==='Completed'?'success':($st==='Pending'?'warning':($st==='Cancelled'?'secondary':'info'))); ?>
                                    <span class="badge text-bg-<?php echo $badge; ?>"><?php echo htmlspecialchars($st); ?></span>
                                </td>
                                <td><?php echo date('M d, Y h:i A', strtotime($req['submitted_at'])); ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
        <?php else: ?>
            <div class="alert alert-secondary">You haven't submitted any requests yet.</div>
        <?php endif; ?>
    </div>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>
