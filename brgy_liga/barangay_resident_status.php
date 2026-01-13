<?php
require_once __DIR__.'/includes/session.php';
require_once __DIR__.'/includes/db_utils.php';
include '../dbconnect.php';
include_once '../includes/csrf.php';
liga_require_login();

$brgy_user = $_SESSION['brgyliga_username'];

// Get barangay safely
$barangay_name = '';
if ($stmt = $conn->prepare('SELECT barangay_name FROM brgyliga WHERE username = ?')) {
    $stmt->bind_param('s', $brgy_user);
    $stmt->execute();
    $stmt->bind_result($barangay_name);
    $stmt->fetch();
    $stmt->close();
}

// Detect barangay column in residents table
$residentsBrgyCol = detect_residents_barangay_col($conn);

// Fetch residents in this barangay
$res_result = null;
$sql = "SELECT id, first_name, last_name, contact_number, evacuation_status, assigned_evacuation_center FROM residents WHERE `{$residentsBrgyCol}` = ?";
if ($stmt = $conn->prepare($sql)) {
    $stmt->bind_param('s', $barangay_name);
    $stmt->execute();
    $res_result = $stmt->get_result();
}

// Fetch relief centers for dropdown (if available)
$centers = [];
if (table_exists_cached($conn, 'relief_centers')) {
    $nameCol = column_exists_cached($conn, 'relief_centers', 'name') ? 'name' : (column_exists_cached($conn, 'relief_centers', 'center_name') ? 'center_name' : 'name');
    $statusCol = null;
    if (column_exists_cached($conn, 'relief_centers', 'status')) { $statusCol = 'status'; }
    elseif (column_exists_cached($conn, 'relief_centers', 'is_open')) { $statusCol = 'is_open'; }
    $where = '';
    if ($statusCol) { $where = "WHERE `{$statusCol}` = 'Open' OR `{$statusCol}` = 1"; }
    $q = "SELECT `{$nameCol}` AS name FROM relief_centers {$where} ORDER BY name ASC";
    if ($rs = $conn->query($q)) { while ($r = $rs->fetch_assoc()) { if (!empty($r['name'])) $centers[] = $r['name']; } $rs->close(); }
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>Evacuation Status</title>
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
        .evac-card {
            box-shadow: 0 4px 24px rgba(102,126,234,0.08), 0 1.5px 6px rgba(118,75,162,0.06);
            border-radius: 18px;
            border: none;
            background: #fff;
        }
        .evac-header {
            background: linear-gradient(90deg, #667eea 0%, #764ba2 100%);
            color: #fff;
            border-radius: 18px 18px 0 0;
            padding: 1rem 1.5rem;
            margin-bottom: 0;
        }
        .evac-table th {
            background: #eef2ff;
            color: #4f46e5;
            font-weight: 600;
            border-top: none;
        }
        .evac-table td {
            vertical-align: middle;
        }
        .evac-table tr:hover {
            background: #f3f4f6;
        }
    </style>
</head>
<body>
    <nav class="navbar navbar-dark navbar-gradient">
        <div class="container-fluid">
            <span class="navbar-brand"><i class="fa fa-person-shelter me-2"></i>Update Evacuation Status</span>
        </div>
    </nav>

    <div class="container my-4">
        <div class="d-flex justify-content-between align-items-center mb-3">
            <div class="d-flex align-items-center gap-2">
                <a href="dashboard.php" class="btn btn-outline-secondary"><i class="fa fa-arrow-left me-1"></i>Back to Dashboard</a>
                <h3 class="mb-0">Update Evacuation Status — <?= htmlspecialchars($barangay_name) ?></h3>
            </div>
        </div>
        <div class="card evac-card">
            <div class="evac-header">
                <h5 class="mb-0">Residents List</h5>
            </div>
            <div class="card-body">
                <?php if (isset($_GET['ok'])): ?><div class="alert alert-success py-2">Status updated.</div><?php endif; ?>
                <div class="table-responsive">
                    <table class="table table-sm table-bordered align-middle text-center evac-table">
                        <thead>
                            <tr>
                                <th>Name</th>
                                <th>Contact</th>
                                <th>Evacuation Status</th>
                                <th>Evacuation Center</th>
                                <th>Action</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php while ($res = $res_result->fetch_assoc()): ?>
                            <tr>
                                <form action="update_resident_status.php" method="POST">
                                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrf_token()) ?>">
                                    <input type="hidden" name="resident_id" value="<?= $res['id'] ?>">
                                    <td><?= htmlspecialchars($res['first_name'] . ' ' . $res['last_name']) ?></td>
                                    <td><?= htmlspecialchars($res['contact_number']) ?></td>
                                    <td>
                                        <select name="evacuation_status" class="form-select form-select-sm">
                                            <option value="Not Evacuated" <?= $res['evacuation_status'] == 'Not Evacuated' ? 'selected' : '' ?>>Not Evacuated</option>
                                            <option value="Evacuated" <?= $res['evacuation_status'] == 'Evacuated' ? 'selected' : '' ?>>Evacuated</option>
                                            <option value="In Progress" <?= $res['evacuation_status'] == 'In Progress' ? 'selected' : '' ?>>In Progress</option>
                                        </select>
                                    </td>
                                    <td>
                                        <?php if (!empty($centers)): ?>
                                            <select name="assigned_evacuation_center" class="form-select form-select-sm">
                                                <option value="">-- Select Center --</option>
                                                <?php foreach ($centers as $c): ?>
                                                    <option value="<?= htmlspecialchars($c) ?>" <?= ($res['assigned_evacuation_center'] === $c ? 'selected' : '') ?>><?= htmlspecialchars($c) ?></option>
                                                <?php endforeach; ?>
                                            </select>
                                        <?php else: ?>
                                            <input type="text" name="assigned_evacuation_center" value="<?= htmlspecialchars($res['assigned_evacuation_center']) ?>" class="form-control form-control-sm">
                                        <?php endif; ?>
                                    </td>
                                    <td><button type="submit" class="btn btn-primary btn-sm">Update</button></td>
                                </form>
                            </tr>
                            <?php endwhile; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>
