<?php
include("../dbconnect.php");

// Check for table existence first to avoid fatal errors
$tbl = $conn->query("SHOW TABLES LIKE 'disaster_alerts'");
if (!$tbl || $tbl->num_rows === 0) {
    echo '<li>No current alerts.</li>';
    exit;
}

// Determine time and content columns
$timeCol = 'timestamp';
$chkTime = $conn->query("SHOW COLUMNS FROM disaster_alerts LIKE 'created_at'");
if ($chkTime && $chkTime->num_rows) { $timeCol = 'created_at'; }

$typeCol = 'alert_type';
if (!($conn->query("SHOW COLUMNS FROM disaster_alerts LIKE 'alert_type'") && $conn->affected_rows !== -1)) {
    $typeCol = 'title'; // fallback if schema uses title
}

$descCol = 'description';
if (!($conn->query("SHOW COLUMNS FROM disaster_alerts LIKE 'description'") && $conn->affected_rows !== -1)) {
    $descCol = 'message';
}

$alertQuery = "SELECT `$typeCol` AS t, `$descCol` AS d, `$timeCol` AS ts FROM disaster_alerts ORDER BY `".$timeCol."` DESC LIMIT 5";
$alertResult = $conn->query($alertQuery);

if ($alertResult && $alertResult->num_rows > 0) {
    while ($alert = $alertResult->fetch_assoc()) {
        echo '<li>';
        echo '<strong>' . htmlspecialchars($alert['t'] ?? 'Alert') . ':</strong> ';
        echo htmlspecialchars($alert['d'] ?? '');
        $ts = isset($alert['ts']) ? $alert['ts'] : 'now';
        echo '<div class="text-xs text-gray-500">' . date('M d, Y H:i', strtotime($ts)) . '</div>';
        echo '</li>';
    }
} else {
    echo '<li>No current alerts.</li>';
}
?>
