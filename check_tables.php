<?php
require_once 'dbconnect.php';

echo "<h2>Database Table Check</h2>";

// Check if admin_users table exists
$result = $conn->query('SHOW TABLES LIKE "admin_users"');
if ($result->num_rows > 0) {
    echo "<p>✓ admin_users table exists</p>";
    $admin_check = $conn->query('SELECT id, username, role FROM admin_users');
    echo "<p>Admin users count: " . $admin_check->num_rows . "</p>";
    echo "<ul>";
    while ($row = $admin_check->fetch_assoc()) {
        echo "<li>ID: " . $row['id'] . ", Username: " . $row['username'] . ", Role: " . $row['role'] . "</li>";
    }
    echo "</ul>";
} else {
    echo "<p>✗ admin_users table missing</p>";
}

// Check if active_sessions table exists
$result = $conn->query('SHOW TABLES LIKE "active_sessions"');
if ($result->num_rows > 0) {
    echo "<p>✓ active_sessions table exists</p>";
} else {
    echo "<p>✗ active_sessions table missing</p>";
}

// Check if audit_log table exists
$result = $conn->query('SHOW TABLES LIKE "audit_log"');
if ($result->num_rows > 0) {
    echo "<p>✓ audit_log table exists</p>";
} else {
    echo "<p>✗ audit_log table missing</p>";
}

// Check current session
session_start();
echo "<h3>Current Session Info</h3>";
echo "<pre>";
print_r($_SESSION);
echo "</pre>";
?>