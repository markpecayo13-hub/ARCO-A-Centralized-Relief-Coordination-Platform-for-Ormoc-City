<?php
require_once __DIR__.'/includes/session.php';
require_once __DIR__.'/includes/db_utils.php';
include '../dbconnect.php';
include_once '../includes/csrf.php';
include_once '../includes/audit.php';
liga_require_login();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_validate(isset($_POST['csrf_token']) ? $_POST['csrf_token'] : '')) { http_response_code(400); die('Invalid CSRF token'); }
    $barangay_name = isset($_POST['barangay_name']) ? trim($_POST['barangay_name']) : '';
    $evac_center = isset($_POST['evacuation_center']) ? trim($_POST['evacuation_center']) : '';
    $num_families = isset($_POST['num_families']) ? (int)$_POST['num_families'] : 0;
    $remarks = isset($_POST['remarks']) ? trim($_POST['remarks']) : '';
    $submitted_by = $_SESSION['brgyliga_username'];

    // Ensure schema exists
    ensure_evacuee_reports_schema($conn);

    if ($stmt = $conn->prepare('INSERT INTO evacuee_reports (barangay_name, evacuation_center, num_families, remarks, submitted_by) VALUES (?,?,?,?,?)')) {
        $stmt->bind_param('ssiss', $barangay_name, $evac_center, $num_families, $remarks, $submitted_by);
        $ok = $stmt->execute();
        $stmt->close();
        if ($ok) {
            audit_log($conn, 'liga_submit_evacuee_report', 'Barangay: '.$barangay_name.' | Center: '.$evac_center.' | Families: '.$num_families, 'brgy_liga', $submitted_by);
        }
        $_SESSION['success'] = $ok ? 'Evacuee report submitted successfully!' : 'Error submitting report.';
    }

    header("Location: dashboard.php#evacuee-report");
    exit();
}
?>
