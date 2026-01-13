<?php
require_once __DIR__ . '/../session.php';
admin_require_login();
require_once __DIR__ . '/../../dbconnect.php';
require_once __DIR__ . '/../includes/distribution.php';

header('Content-Type: application/json');

$families = (int)($_POST['families'] ?? $_GET['families'] ?? 0);
$barangayName = trim($_POST['barangay_name'] ?? $_GET['barangay_name'] ?? '');
$autoScale = (int)($_POST['auto_scale_inventory'] ?? $_GET['auto_scale_inventory'] ?? 0) === 1;
// If barangay selected and families not provided, derive from residents table
if ($families <= 0 && $barangayName !== '') {
    $stmt = $conn->prepare("SELECT COUNT(*) AS resident_count FROM residents WHERE barangay = ?");
    if ($stmt) {
        $stmt->bind_param('s', $barangayName);
        if ($stmt->execute()) {
            $res = $stmt->get_result();
            if ($row = $res->fetch_assoc()) {
                $families = (int)$row['resident_count']; // treat each resident record as one family unit for planning
            }
        }
        $stmt->close();
    }
}
$rawOverrides = $_POST['overrides'] ?? $_GET['overrides'] ?? [];
$rawItemRations = $_POST['item_rations'] ?? $_GET['item_rations'] ?? [];
if (is_string($rawOverrides)) {
    // Accept JSON string overrides
    $decoded = json_decode($rawOverrides, true);
    if (is_array($decoded)) $rawOverrides = $decoded; else $rawOverrides = [];
}
if (!is_array($rawOverrides)) $rawOverrides = [];
if (is_string($rawItemRations)) {
    $dec2 = json_decode($rawItemRations, true);
    if (is_array($dec2)) $rawItemRations = $dec2; else $rawItemRations = [];
}
if (!is_array($rawItemRations)) $rawItemRations = [];

$result = compute_distribution_plan($conn, $families, $rawOverrides, $rawItemRations, $autoScale);
$result['barangay_name'] = $barangayName;

// Include derived families info if barangay used
if ($barangayName !== '' && $families > 0) {
    $result['families_source'] = 'barangay_residents';
}

echo json_encode($result);
