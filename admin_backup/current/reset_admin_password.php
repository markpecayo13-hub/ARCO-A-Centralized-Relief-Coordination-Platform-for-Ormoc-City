<?php
require_once '../dbconnect.php';

echo "<h2>🔧 Admin Password Reset Tool</h2>";

if ($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['reset_user'])) {
    $username = $_POST['reset_user'];
    $new_password = 'admin123'; // Default password
    $hashed_password = password_hash($new_password, PASSWORD_DEFAULT);
    
    $stmt = $conn->prepare("UPDATE admin_users SET password = ? WHERE username = ?");
    $stmt->bind_param("ss", $hashed_password, $username);
    
    if ($stmt->execute()) {
        echo "✅ Password reset successful for: <strong>$username</strong><br>";
        echo "New password: <strong>admin123</strong><br><br>";
    } else {
        echo "❌ Error resetting password: " . $conn->error . "<br>";
    }
}

// Show current admin users
echo "<h3>Current Admin Users:</h3>";
$users_query = "SELECT id, username, role, created_at FROM admin_users ORDER BY created_at";
$users_result = $conn->query($users_query);

if ($users_result->num_rows > 0) {
    echo "<table border='1' cellpadding='10' style='border-collapse: collapse;'>";
    echo "<tr style='background: #f2f2f2;'><th>Username</th><th>Role</th><th>Created</th><th>Action</th></tr>";
    
    while ($user = $users_result->fetch_assoc()) {
        echo "<tr>";
        echo "<td><strong>" . htmlspecialchars($user['username']) . "</strong></td>";
        echo "<td>" . $user['role'] . "</td>";
        echo "<td>" . $user['created_at'] . "</td>";
        echo "<td>";
        echo "<form method='POST' style='display:inline;'>";
        echo "<input type='hidden' name='reset_user' value='" . htmlspecialchars($user['username']) . "'>";
        echo "<button type='submit' style='background: orange; color: white; border: none; padding: 5px 10px; border-radius: 3px; cursor: pointer;'>Reset Password</button>";
        echo "</form>";
        echo "</td>";
        echo "</tr>";
    }
    echo "</table>";
    
    echo "<br><p><strong>After resetting password, you can login with:</strong></p>";
    echo "<ul>";
    echo "<li>Username: [The username from table above]</li>";
    echo "<li>Password: <code>admin123</code></li>";
    echo "</ul>";
    
} else {
    echo "No admin users found in database.";
}

echo "<br><br>";
echo "<a href='arco_adminLogin.php' style='background: #007cba; color: white; padding: 10px 15px; text-decoration: none; border-radius: 4px;'>Go to Admin Login</a>";
echo " ";
echo "<a href='setup_admin.php' style='background: green; color: white; padding: 10px 15px; text-decoration: none; border-radius: 4px;'>Create New Admin</a>";
?>

<!DOCTYPE html>
<html>
<head>
    <title>Admin Password Reset - ARCO</title>
    <style>
        body { font-family: Arial, sans-serif; margin: 40px; }
        table { border-collapse: collapse; width: 100%; }
        th, td { border: 1px solid #ddd; padding: 8px; text-align: left; }
        th { background-color: #f2f2f2; }
        button:hover { opacity: 0.8; }
    </style>
</head>
<body>
</body>
</html>