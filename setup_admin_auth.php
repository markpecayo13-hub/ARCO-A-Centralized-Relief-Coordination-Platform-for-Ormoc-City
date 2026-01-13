<?php
require_once 'dbconnect.php';

echo "<h2>Setting up Admin Authentication System</h2>";

// Create admin_users table
$admin_users_sql = "
CREATE TABLE IF NOT EXISTS admin_users (
    id INT AUTO_INCREMENT PRIMARY KEY,
    username VARCHAR(50) UNIQUE NOT NULL,
    password VARCHAR(255) NOT NULL,
    role ENUM('admin', 'super_admin') DEFAULT 'admin',
    email VARCHAR(100),
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    is_active BOOLEAN DEFAULT TRUE
)";

if ($conn->query($admin_users_sql) === TRUE) {
    echo "<p>✓ admin_users table created/verified</p>";
} else {
    echo "<p>✗ Error creating admin_users table: " . $conn->error . "</p>";
}

// Create active_sessions table
$active_sessions_sql = "
CREATE TABLE IF NOT EXISTS active_sessions (
    id INT AUTO_INCREMENT PRIMARY KEY,
    session_id VARCHAR(128) NOT NULL,
    username VARCHAR(50) NOT NULL,
    role VARCHAR(20) NOT NULL,
    last_active TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    ip_address VARCHAR(45),
    user_agent TEXT,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_session_id (session_id),
    INDEX idx_username (username)
)";

if ($conn->query($active_sessions_sql) === TRUE) {
    echo "<p>✓ active_sessions table created/verified</p>";
} else {
    echo "<p>✗ Error creating active_sessions table: " . $conn->error . "</p>";
}

// Create audit_log table
$audit_log_sql = "
CREATE TABLE IF NOT EXISTS audit_log (
    id INT AUTO_INCREMENT PRIMARY KEY,
    admin_user_id INT,
    action VARCHAR(100) NOT NULL,
    description TEXT,
    ip_address VARCHAR(45),
    user_agent TEXT,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (admin_user_id) REFERENCES admin_users(id) ON DELETE SET NULL
)";

if ($conn->query($audit_log_sql) === TRUE) {
    echo "<p>✓ audit_log table created/verified</p>";
} else {
    echo "<p>✗ Error creating audit_log table: " . $conn->error . "</p>";
}

// Check if admin user exists, create if not
$check_admin = $conn->query("SELECT id FROM admin_users WHERE username = 'admin'");
if ($check_admin->num_rows == 0) {
    $admin_password = password_hash('admin123', PASSWORD_DEFAULT);
    $insert_admin = $conn->prepare("INSERT INTO admin_users (username, password, role, email) VALUES (?, ?, ?, ?)");
    $username = 'admin';
    $role = 'super_admin';
    $email = 'admin@arco.com';
    $insert_admin->bind_param("ssss", $username, $admin_password, $role, $email);
    
    if ($insert_admin->execute()) {
        echo "<p>✓ Default admin user created (username: admin, password: admin123)</p>";
    } else {
        echo "<p>✗ Error creating admin user: " . $conn->error . "</p>";
    }
} else {
    echo "<p>✓ Admin user already exists</p>";
}

// Clean up old sessions
$conn->query("DELETE FROM active_sessions WHERE last_active < DATE_SUB(NOW(), INTERVAL 30 MINUTE)");
echo "<p>✓ Old sessions cleaned up</p>";

echo "<h3>Setup Complete!</h3>";
echo "<p>You can now log in with:</p>";
echo "<ul>";
echo "<li>Username: admin</li>";
echo "<li>Password: admin123</li>";
echo "</ul>";
echo "<p><a href='admin/arco_adminLogin.php'>Go to Admin Login</a></p>";
?>