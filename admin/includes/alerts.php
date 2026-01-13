<?php
// Disaster alerts schema guard and helpers
require_once __DIR__ . '/../../dbconnect.php';

if (!function_exists('column_exists_generic')) {
    function column_exists_generic(mysqli $conn, string $table, string $column): bool {
        $dbRes = $conn->query('SELECT DATABASE() db');
        $db = ($dbRes && ($r=$dbRes->fetch_assoc())) ? $r['db'] : '';
        $sql = 'SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=? AND TABLE_NAME=? AND COLUMN_NAME=? LIMIT 1';
        $st = $conn->prepare($sql);
        $st->bind_param('sss', $db, $table, $column);
        $st->execute(); $res = $st->get_result();
        return (bool)($res && $res->fetch_row());
    }
}

if (!function_exists('index_exists_generic')) {
    function index_exists_generic(mysqli $conn, string $table, string $index): bool {
        $dbRes = $conn->query('SELECT DATABASE() db');
        $db = ($dbRes && ($r=$dbRes->fetch_assoc())) ? $r['db'] : '';
        $sql = 'SELECT 1 FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=? AND TABLE_NAME=? AND INDEX_NAME=? LIMIT 1';
        $st = $conn->prepare($sql);
        $st->bind_param('sss', $db, $table, $index);
        $st->execute(); $res = $st->get_result();
        return (bool)($res && $res->fetch_row());
    }
}

if (!function_exists('ensure_disaster_alerts_schema')) {
    function ensure_disaster_alerts_schema(mysqli $conn): void {
        $conn->query("CREATE TABLE IF NOT EXISTS disaster_alerts (
            id INT AUTO_INCREMENT PRIMARY KEY,
            barangay VARCHAR(100) NULL,
            alert_type VARCHAR(191) NOT NULL,
            description TEXT NOT NULL,
            severity ENUM('Info','Advisory','Warning','Emergency') NULL,
            created_by VARCHAR(100) NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            `timestamp` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_time (created_at),
            INDEX idx_ts (timestamp),
            INDEX idx_barangay (barangay)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

        // Backward/forward compatibility columns
        // Ensure columns exist if the table was created previously with a different schema
        if (!column_exists_generic($conn, 'disaster_alerts', 'barangay')) {
            $conn->query("ALTER TABLE disaster_alerts ADD COLUMN barangay VARCHAR(100) NULL");
        }
        if (!column_exists_generic($conn, 'disaster_alerts', 'alert_type') && column_exists_generic($conn, 'disaster_alerts', 'title')) {
            // Ensure alert_type exists even if title is there
            $conn->query("ALTER TABLE disaster_alerts ADD COLUMN alert_type VARCHAR(191) NULL");
        }
        if (!column_exists_generic($conn, 'disaster_alerts', 'description') && column_exists_generic($conn, 'disaster_alerts', 'message')) {
            $conn->query("ALTER TABLE disaster_alerts ADD COLUMN description TEXT NULL");
        }
        if (!column_exists_generic($conn, 'disaster_alerts', 'severity')) {
            $conn->query("ALTER TABLE disaster_alerts ADD COLUMN severity ENUM('Info','Advisory','Warning','Emergency') NULL");
        }
        if (!column_exists_generic($conn, 'disaster_alerts', 'created_by')) {
            $conn->query("ALTER TABLE disaster_alerts ADD COLUMN created_by VARCHAR(100) NULL");
        }
        if (!column_exists_generic($conn, 'disaster_alerts', 'created_at')) {
            $conn->query("ALTER TABLE disaster_alerts ADD COLUMN created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP");
        }
        if (!column_exists_generic($conn, 'disaster_alerts', 'timestamp')) {
            $conn->query("ALTER TABLE disaster_alerts ADD COLUMN `timestamp` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP");
        }
        if (!index_exists_generic($conn, 'disaster_alerts', 'idx_time')) {
            $conn->query("CREATE INDEX idx_time ON disaster_alerts (created_at)");
        }
        if (!index_exists_generic($conn, 'disaster_alerts', 'idx_ts')) {
            $conn->query("CREATE INDEX idx_ts ON disaster_alerts (`timestamp`)");
        }
        if (!index_exists_generic($conn, 'disaster_alerts', 'idx_barangay')) {
            $conn->query("CREATE INDEX idx_barangay ON disaster_alerts (barangay)");
        }
    }
}
