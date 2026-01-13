<?php
// Simple test to check admin directory access
echo "<h2>Admin Directory Test</h2>";

// Test database connection
require_once '../dbconnect.php';
if ($conn->connect_error) {
    echo "<p style='color: red;'>❌ Database connection failed: " . $conn->connect_error . "</p>";
} else {
    echo "<p style='color: green;'>✅ Database connection successful</p>";
}

// Test session management
require_once 'session.php';
echo "<p>Session status: " . (session_status() === PHP_SESSION_ACTIVE ? "✅ Active" : "❌ Inactive") . "</p>";

// Test admin login status
if (is_admin_logged_in()) {
    echo "<p style='color: green;'>✅ Admin is logged in</p>";
    $admin_info = get_admin_info();
    echo "<p>Admin info: " . print_r($admin_info, true) . "</p>";
} else {
    echo "<p style='color: orange;'>ℹ️ Admin is not logged in</p>";
}

// Test admin users table
try {
    $stmt = $conn->prepare("SELECT COUNT(*) as count FROM admin_users");
    $stmt->execute();
    $result = $stmt->get_result();
    $row = $result->fetch_assoc();
    echo "<p style='color: green;'>✅ Admin users table exists with " . $row['count'] . " users</p>";
    $stmt->close();
} catch (Exception $e) {
    echo "<p style='color: red;'>❌ Error accessing admin_users table: " . $e->getMessage() . "</p>";
}

echo "<hr>";
echo "<p><a href='login.php'>Go to Login</a> | <a href='../'>Back to Directory</a></p>";
?>