<?php
require_once __DIR__ . '/includes/session.php';
require_once __DIR__ . '/../dbconnect.php';
require_once __DIR__ . '/../includes/csrf.php';
include_once __DIR__ . '/../includes/audit.php';
liga_require_login();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_validate(isset($_POST['csrf_token']) ? $_POST['csrf_token'] : '')) { http_response_code(400); die('Invalid CSRF token'); }
    $id = isset($_POST['resident_id']) ? (int)$_POST['resident_id'] : 0;
    $status = isset($_POST['evacuation_status']) ? trim($_POST['evacuation_status']) : '';
    $center = isset($_POST['assigned_evacuation_center']) ? trim($_POST['assigned_evacuation_center']) : '';

    if ($id > 0 && ($stmt = $conn->prepare('UPDATE residents SET evacuation_status = ?, assigned_evacuation_center = ? WHERE id = ?'))) {
        $stmt->bind_param('ssi', $status, $center, $id);
        $stmt->execute();
        $stmt->close();
    }
}

header('Location: barangay_resident_status.php?ok=1');
exit();
