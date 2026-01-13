<?php
require_once '../dbconnect.php';

// Create a simple admin user for testing
$username = 'admin';
$password = 'admin123'; // Simple password for testing
$role = 'admin';

// Hash the password
$hashed_password = password_hash($password, PASSWORD_DEFAULT);

// Check if admin user already exists
$check_stmt = $conn->prepare("SELECT id FROM admin_users WHERE username = ?");
$check_stmt->bind_param("s", $username);
$check_stmt->execute();
$result = $check_stmt->get_result();

if ($result->num_rows > 0) {
    echo "Admin user 'admin' already exists!<br>";
    echo "Try logging in with:<br>";
    echo "<strong>Username:</strong> admin<br>";
    echo "<strong>Password:</strong> admin123<br>";
} else {
    // Insert new admin user
    $stmt = $conn->prepare("INSERT INTO admin_users (username, password, role) VALUES (?, ?, ?)");
    $stmt->bind_param("sss", $username, $hashed_password, $role);
    
    if ($stmt->execute()) {
        echo "✅ Admin user created successfully!<br><br>";
        echo "<strong>Login Credentials:</strong><br>";
        echo "<strong>Username:</strong> admin<br>";
        echo "<strong>Password:</strong> admin123<br><br>";
        echo "You can now log in to the admin panel.";
    } else {
        echo "❌ Error creating admin user: " . $conn->error;
    }
}

// Also show existing admin users
echo "<hr><h3>Existing Admin Users:</h3>";
$users_query = "SELECT id, username, role, created_at FROM admin_users ORDER BY created_at";
$users_result = $conn->query($users_query);

if ($users_result->num_rows > 0) {
    echo "<table border='1' cellpadding='10'>";
    echo "<tr><th>ID</th><th>Username</th><th>Role</th><th>Created</th></tr>";
    while ($user = $users_result->fetch_assoc()) {
        echo "<tr>";
        echo "<td>" . $user['id'] . "</td>";
        echo "<td>" . $user['username'] . "</td>";
        echo "<td>" . $user['role'] . "</td>";
        echo "<td>" . $user['created_at'] . "</td>";
        echo "</tr>";
    }
    echo "</table>";
} else {
    echo "No admin users found in database.";
}

echo "<br><br><a href='arco_adminLogin.php'>Go to Admin Login</a>";
?>

<!DOCTYPE html>
<html>
<head>
    <title>Admin User Setup - ARCO</title>
    <style>
        body { font-family: Arial, sans-serif; margin: 40px; }
        table { border-collapse: collapse; width: 100%; }
        th, td { border: 1px solid #ddd; padding: 8px; text-align: left; }
        th { background-color: #f2f2f2; }
    </style>
</head>
<body>
</body>
</html>