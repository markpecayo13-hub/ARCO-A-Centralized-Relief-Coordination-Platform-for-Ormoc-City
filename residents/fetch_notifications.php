<?php
session_start();
include("../dbconnect.php");

if (!isset($_SESSION['resident_username'])) {
    http_response_code(403);
    exit("Unauthorized");
}

$username = $_SESSION['resident_username'];

// Determine time column for ordering and alias to `timestamp` for compatibility
$timeCol = 'timestamp';
$hasTime = false;
if ($res = $conn->query("SHOW COLUMNS FROM resident_notifications LIKE 'timestamp'")) { $hasTime = $res->num_rows>0; $res->close(); }
if (!$hasTime) {
    if ($res = $conn->query("SHOW COLUMNS FROM resident_notifications LIKE 'created_at'")) { if ($res->num_rows>0) { $timeCol='created_at'; $hasTime=true; } $res->close(); }
}
if (!$hasTime) {
    if ($res = $conn->query("SHOW COLUMNS FROM resident_notifications LIKE 'createdAt'")) { if ($res->num_rows>0) { $timeCol='createdAt'; $hasTime=true; } $res->close(); }
}

$sql = "SELECT id, recipient_username, title, message, type, is_read, `{$timeCol}` AS timestamp FROM resident_notifications WHERE recipient_username = ? ORDER BY `{$timeCol}` DESC LIMIT 5";
$stmt = $conn->prepare($sql);
$stmt->bind_param("s", $username);
$stmt->execute();
$result = $stmt->get_result();

$notifications = [];
while ($row = $result->fetch_assoc()) {
    $notifications[] = $row;
}

header('Content-Type: application/json');
echo json_encode($notifications);
?>
