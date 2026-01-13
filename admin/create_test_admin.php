<?php
/**
 * Simple script to add a test admin user
 * Run this once to create a test admin account
 */

require_once '../dbconnect.php';

// Test admin credentials
$username = 'admin';
$password = 'admin123'; // Plain text for testing - will be hashed
$role = 'admin';

try {
    // Hash the password for security
    $hashed_password = password_hash($password, PASSWORD_DEFAULT);
    
    // Check if admin already exists
    $check_stmt = $conn->prepare("SELECT id FROM admin_users WHERE username = ?");
    $check_stmt->bind_param("s", $username);
    $check_stmt->execute();
    $result = $check_stmt->get_result();
    
    if ($result->num_rows > 0) {
        echo "Admin user '$username' already exists.<br>";
    } else {
        // Insert new admin user
        $stmt = $conn->prepare("INSERT INTO admin_users (username, password, role) VALUES (?, ?, ?)");
        $stmt->bind_param("sss", $username, $hashed_password, $role);
        
        if ($stmt->execute()) {
            echo "Test admin user created successfully!<br>";
            echo "Username: $username<br>";
            echo "Password: $password<br>";
            echo "You can now log in to the admin panel.<br>";
        } else {
            echo "Error creating admin user: " . $stmt->error;
        }
        $stmt->close();
    }
    $check_stmt->close();
    
} catch (Exception $e) {
    echo "Error: " . $e->getMessage();
}

$conn->close();
?>
<br><br>
<a href="login.php">Go to Admin Login</a> | <a href="../Main Page/">Back to Main Page</a>