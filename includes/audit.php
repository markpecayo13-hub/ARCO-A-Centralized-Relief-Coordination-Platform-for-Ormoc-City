<?php
if (!function_exists('audit_log')) {
    function audit_log($conn, $action, $details = '', $role = null, $username = null) {
        try {
            if (!($conn instanceof mysqli)) { return; }
            // Ensure table exists (idempotent)
            $conn->query("CREATE TABLE IF NOT EXISTS audit_log (
                id INT AUTO_INCREMENT PRIMARY KEY,
                action VARCHAR(255) NOT NULL,
                username VARCHAR(100) NULL,
                role VARCHAR(50) NULL,
                session_id VARCHAR(128) NULL,
                timestamp TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                details TEXT NULL,
                barangay_name VARCHAR(150) NULL,
                INDEX idx_ts (timestamp),
                INDEX idx_user (username),
                INDEX idx_role (role),
                INDEX idx_brgy (barangay_name)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
            // Ensure barangay_name column exists if table predated change
            $colRes = $conn->query("SHOW COLUMNS FROM audit_log LIKE 'barangay_name'");
            if($colRes && $colRes->num_rows===0){
                try { $conn->query("ALTER TABLE audit_log ADD COLUMN barangay_name VARCHAR(150) NULL"); $conn->query("ALTER TABLE audit_log ADD INDEX (barangay_name)"); } catch(Throwable $e) { /* ignore */ }
            }
            if($colRes instanceof mysqli_result){ $colRes->close(); }

            $sess = session_id();
            if ($role === null) {
                if (!empty($_SESSION['admin_username'])) $role = 'admin';
                elseif (!empty($_SESSION['brgyliga_username'])) $role = 'brgy_liga';
                elseif (!empty($_SESSION['resident_username'])) $role = 'resident';
                else $role = 'guest';
            }
            if ($username === null) {
                $username = $_SESSION['admin_username'] ?? $_SESSION['brgyliga_username'] ?? $_SESSION['resident_username'] ?? null;
            }

            // Attempt derive barangay if Liga user
            $barangayName=null;
            if($role==='brgy_liga' && $username){
                if($br=$conn->prepare('SELECT barangay_name FROM brgyliga WHERE username=? LIMIT 1')){
                    $br->bind_param('s',$username); $br->execute(); $br->bind_result($bname); if($br->fetch()){ $barangayName=$bname; } $br->close();
                }
            }
            $st = $conn->prepare("INSERT INTO audit_log (action, username, role, session_id, details, barangay_name) VALUES (?,?,?,?,?,?)");
            $st->bind_param('ssssss', $action, $username, $role, $sess, $details, $barangayName);
            $st->execute();
            $st->close();
        } catch (Throwable $e) {
            // Swallow errors to avoid breaking UX; optionally error_log
        }
    }
}
