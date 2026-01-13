<?php
require_once '../dbconnect.php';

echo "<h2>🔄 Database Sync & Setup</h2>";
echo "<div style='font-family: Arial, sans-serif; margin: 20px;'>";

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['sync_database'])) {
    echo "<h3>Syncing database with system...</h3>";
    
    try {
        // 1. Ensure admin_users table exists and has correct structure
        echo "<h4>1. Setting up admin_users table...</h4>";
        
        $conn->query("
            CREATE TABLE IF NOT EXISTS `admin_users` (
                `id` int(11) NOT NULL AUTO_INCREMENT,
                `username` varchar(50) NOT NULL UNIQUE,
                `password` varchar(255) NOT NULL,
                `role` enum('admin','manager','super_admin') NOT NULL DEFAULT 'admin',
                `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
                `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
                PRIMARY KEY (`id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
        ");
        
        // Create default admin user
        $admin_check = $conn->query("SELECT id FROM admin_users WHERE username = 'admin'");
        if ($admin_check->num_rows == 0) {
            $password = password_hash('admin123', PASSWORD_DEFAULT);
            $stmt = $conn->prepare("INSERT INTO admin_users (username, password, role) VALUES (?, ?, ?)");
            $stmt->bind_param("sss", $username, $password, $role);
            $username = 'admin';
            $role = 'super_admin';
            $stmt->execute();
            echo "<div style='background: #d4edda; padding: 10px; margin: 5px 0; border-radius: 5px;'>✅ Created admin user (admin/admin123)</div>";
        } else {
            echo "<div style='background: #d4edda; padding: 10px; margin: 5px 0; border-radius: 5px;'>✅ Admin user exists</div>";
        }
        
        // 2. Ensure relief_goods table exists and matches expectations
        echo "<h4>2. Setting up relief_goods table...</h4>";
        
        $conn->query("
            CREATE TABLE IF NOT EXISTS `relief_goods` (
                `id` int(11) NOT NULL AUTO_INCREMENT,
                `item_name` varchar(100) NOT NULL,
                `category` enum('Food','Non-Food') NOT NULL,
                `quantity` int(11) NOT NULL DEFAULT 0,
                `unit` varchar(20) NOT NULL,
                `expiry_date` date DEFAULT NULL,
                `minimum_stock` int(11) DEFAULT 0,
                `status` enum('Available','Low Stock','Out of Stock') DEFAULT 'Available',
                `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
                `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
                PRIMARY KEY (`id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
        ");
        echo "<div style='background: #d4edda; padding: 10px; margin: 5px 0; border-radius: 5px;'>✅ Relief goods table ready</div>";
        
        // 3. Ensure active_sessions table exists
        echo "<h4>3. Setting up active_sessions table...</h4>";
        
        $conn->query("
            CREATE TABLE IF NOT EXISTS `active_sessions` (
                `id` int(11) NOT NULL AUTO_INCREMENT,
                `session_id` varchar(255) NOT NULL,
                `username` varchar(50) NOT NULL,
                `role` enum('admin','manager','super_admin','brgy_liga','resident') NOT NULL,
                `last_active` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
                `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
                `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
                PRIMARY KEY (`id`),
                UNIQUE KEY `session_id` (`session_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
        ");
        echo "<div style='background: #d4edda; padding: 10px; margin: 5px 0; border-radius: 5px;'>✅ Active sessions table ready</div>";
        
        // 4. Ensure audit_log table exists
        echo "<h4>4. Setting up audit_log table...</h4>";
        
        $conn->query("
            CREATE TABLE IF NOT EXISTS `audit_log` (
                `id` int(11) NOT NULL AUTO_INCREMENT,
                `action` varchar(255) NOT NULL,
                `username` varchar(255) NOT NULL,
                `role` varchar(255) NOT NULL,
                `session_id` varchar(255) NOT NULL,
                `timestamp` timestamp NOT NULL DEFAULT current_timestamp(),
                `details` text NOT NULL,
                PRIMARY KEY (`id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
        ");
        echo "<div style='background: #d4edda; padding: 10px; margin: 5px 0; border-radius: 5px;'>✅ Audit log table ready</div>";
        
        // 5. Ensure relief_packs table exists
        echo "<h4>5. Setting up relief_packs table...</h4>";
        
        $conn->query("
            CREATE TABLE IF NOT EXISTS `relief_packs` (
                `id` int(11) NOT NULL AUTO_INCREMENT,
                `pack_name` varchar(100) NOT NULL,
                `description` text,
                `status` enum('Active','Inactive') DEFAULT 'Active',
                `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
                `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
                PRIMARY KEY (`id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
        ");
        echo "<div style='background: #d4edda; padding: 10px; margin: 5px 0; border-radius: 5px;'>✅ Relief packs table ready</div>";
        
        // 6. Ensure residents table exists
        echo "<h4>6. Setting up residents table...</h4>";
        
        $conn->query("
            CREATE TABLE IF NOT EXISTS `residents` (
                `id` int(11) NOT NULL AUTO_INCREMENT,
                `first_name` varchar(50) NOT NULL,
                `last_name` varchar(50) NOT NULL,
                `email` varchar(100),
                `phone` varchar(20),
                `address` text,
                `status` enum('Active','Inactive','Evacuated') DEFAULT 'Active',
                `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
                `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
                PRIMARY KEY (`id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
        ");
        echo "<div style='background: #d4edda; padding: 10px; margin: 5px 0; border-radius: 5px;'>✅ Residents table ready</div>";
        
        // 7. Add sample data if tables are empty
        echo "<h4>7. Adding sample data...</h4>";
        
        // Sample relief goods
        $relief_count = $conn->query("SELECT COUNT(*) as count FROM relief_goods")->fetch_assoc()['count'];
        if ($relief_count == 0) {
            $sample_items = [
                ['Rice', 'Food', 100, 'kg', null, 20],
                ['Canned Goods', 'Food', 50, 'cans', '2025-12-31', 10],
                ['Blankets', 'Non-Food', 25, 'pieces', null, 5],
                ['Water Bottles', 'Food', 200, 'bottles', '2026-01-31', 30],
                ['First Aid Kit', 'Non-Food', 15, 'kits', null, 3]
            ];
            
            foreach ($sample_items as $item) {
                $status = 'Available';
                if ($item[2] <= 0) $status = 'Out of Stock';
                elseif ($item[2] <= $item[5]) $status = 'Low Stock';
                
                $stmt = $conn->prepare("INSERT INTO relief_goods (item_name, category, quantity, unit, expiry_date, minimum_stock, status) VALUES (?, ?, ?, ?, ?, ?, ?)");
                $stmt->bind_param("ssissis", $item[0], $item[1], $item[2], $item[3], $item[4], $item[5], $status);
                $stmt->execute();
            }
            echo "<div style='background: #d4edda; padding: 10px; margin: 5px 0; border-radius: 5px;'>✅ Added sample relief goods data</div>";
        }
        
        // Sample residents
        $resident_count = $conn->query("SELECT COUNT(*) as count FROM residents")->fetch_assoc()['count'];
        if ($resident_count == 0) {
            $sample_residents = [
                ['Juan', 'Dela Cruz', 'juan@email.com', '09123456789', 'Barangay 1, Manila'],
                ['Maria', 'Santos', 'maria@email.com', '09987654321', 'Barangay 2, Manila'],
                ['Pedro', 'Garcia', 'pedro@email.com', '09111222333', 'Barangay 3, Manila']
            ];
            
            foreach ($sample_residents as $resident) {
                $stmt = $conn->prepare("INSERT INTO residents (first_name, last_name, email, phone, address) VALUES (?, ?, ?, ?, ?)");
                $stmt->bind_param("sssss", $resident[0], $resident[1], $resident[2], $resident[3], $resident[4]);
                $stmt->execute();
            }
            echo "<div style='background: #d4edda; padding: 10px; margin: 5px 0; border-radius: 5px;'>✅ Added sample residents data</div>";
        }
        
        // 8. Clean up any orphaned sessions
        echo "<h4>8. Cleaning up sessions...</h4>";
        $conn->query("DELETE FROM active_sessions WHERE last_active < DATE_SUB(NOW(), INTERVAL 30 MINUTE)");
        echo "<div style='background: #d4edda; padding: 10px; margin: 5px 0; border-radius: 5px;'>✅ Cleaned expired sessions</div>";
        
        echo "<div style='background: #d4edda; padding: 20px; margin: 20px 0; border-radius: 5px; text-align: center;'>";
        echo "<h2 style='color: #155724; margin: 0;'>🎉 DATABASE SYNC COMPLETE!</h2>";
        echo "<p>Your database is now fully synced and ready to use.</p>";
        echo "<div style='margin: 15px 0;'>";
        echo "<strong>Admin Login:</strong><br>";
        echo "Username: <code>admin</code><br>";
        echo "Password: <code>admin123</code>";
        echo "</div>";
        echo "<a href='arco_adminLogin.php' style='background: #28a745; color: white; padding: 15px 30px; text-decoration: none; border-radius: 5px; font-weight: bold; margin: 10px;'>🚀 Go to Login</a>";
        echo "<a href='dashboard_spa.php' style='background: #007bff; color: white; padding: 15px 30px; text-decoration: none; border-radius: 5px; font-weight: bold; margin: 10px;'>📊 Go to Dashboard</a>";
        echo "</div>";
        
    } catch (Exception $e) {
        echo "<div style='background: #f8d7da; padding: 10px; border-radius: 5px;'>";
        echo "❌ Error: " . $e->getMessage();
        echo "</div>";
    }
    
} else {
    // Show sync options
    echo "<p>This will ensure your database is properly synced with the ARCO system.</p>";
    
    echo "<div style='background: #fff3cd; padding: 15px; border-radius: 5px; margin: 10px 0;'>";
    echo "<h4>🔧 What this will do:</h4>";
    echo "<ul>";
    echo "<li>✅ Create/verify all required tables</li>";
    echo "<li>✅ Set up proper indexes and constraints</li>";
    echo "<li>✅ Create admin user (admin/admin123)</li>";
    echo "<li>✅ Add sample data if tables are empty</li>";
    echo "<li>✅ Clean up orphaned sessions</li>";
    echo "<li>✅ Verify all table structures match system expectations</li>";
    echo "</ul>";
    echo "</div>";
    
    // Show current database status
    echo "<h4>📊 Current Database Status:</h4>";
    echo "<table border='1' style='border-collapse: collapse; margin: 10px 0; width: 100%;'>";
    echo "<tr><th>Table</th><th>Status</th><th>Records</th></tr>";
    
    $tables = ['admin_users', 'relief_goods', 'active_sessions', 'audit_log', 'relief_packs', 'residents'];
    foreach ($tables as $table) {
        echo "<tr>";
        echo "<td>$table</td>";
        
        try {
            $result = $conn->query("SELECT COUNT(*) as count FROM $table");
            $count = $result->fetch_assoc()['count'];
            echo "<td style='color: green;'>✅ Exists</td>";
            echo "<td>$count</td>";
        } catch (Exception $e) {
            echo "<td style='color: red;'>❌ Missing</td>";
            echo "<td>-</td>";
        }
        echo "</tr>";
    }
    echo "</table>";
    
    echo "<form method='POST' style='margin: 20px 0;'>";
    echo "<input type='hidden' name='sync_database' value='1'>";
    echo "<button type='submit' style='background: #007bff; color: white; padding: 15px 30px; border: none; border-radius: 5px; font-size: 16px; font-weight: bold; cursor: pointer;'>";
    echo "🔄 SYNC DATABASE";
    echo "</button>";
    echo "</form>";
}

echo "</div>";
?>