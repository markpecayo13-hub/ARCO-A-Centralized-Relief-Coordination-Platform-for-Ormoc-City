<?php
// Schema guard for canonical barangay requests
require_once __DIR__ . '/../../dbconnect.php';

function rq_column_exists(mysqli $conn, string $table, string $column): bool {
    $dbRes = $conn->query('SELECT DATABASE() db');
    $db = ($dbRes && ($r=$dbRes->fetch_assoc())) ? $r['db'] : '';
    $sql = 'SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=? AND TABLE_NAME=? AND COLUMN_NAME=? LIMIT 1';
    $st = $conn->prepare($sql);
    $st->bind_param('sss', $db, $table, $column);
    $st->execute(); $res = $st->get_result();
    return (bool)($res && $res->fetch_row());
}

function rq_index_exists(mysqli $conn, string $table, string $index): bool {
    $dbRes = $conn->query('SELECT DATABASE() db');
    $db = ($dbRes && ($r=$dbRes->fetch_assoc())) ? $r['db'] : '';
    $sql = 'SELECT 1 FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=? AND TABLE_NAME=? AND INDEX_NAME=? LIMIT 1';
    $st = $conn->prepare($sql);
    $st->bind_param('sss', $db, $table, $index);
    $st->execute(); $res = $st->get_result();
    return (bool)($res && $res->fetch_row());
}

function ensure_barangay_requests_schema(mysqli $conn): void {
    $conn->query("CREATE TABLE IF NOT EXISTS barangay_requests (
        id INT AUTO_INCREMENT PRIMARY KEY,
        barangay VARCHAR(100) NOT NULL,
        request_type VARCHAR(100) NOT NULL,
        message TEXT NULL,
        packs_requested INT NULL,
        status ENUM('Pending','In Progress','Completed','Rejected','Cancelled') NOT NULL DEFAULT 'Pending',
        remarks TEXT NULL,
        remarks_by VARCHAR(64) NULL,
        username VARCHAR(64) NULL,
        created_by VARCHAR(64) NOT NULL,
        submitted_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");

    // Indexes for performance
    if (!rq_index_exists($conn, 'barangay_requests', 'idx_barangay')) {
        $conn->query('CREATE INDEX idx_barangay ON barangay_requests (barangay)');
    }
    if (!rq_index_exists($conn, 'barangay_requests', 'idx_status')) {
        $conn->query('CREATE INDEX idx_status ON barangay_requests (status)');
    }
    if (!rq_index_exists($conn, 'barangay_requests', 'idx_submitted_at')) {
        $conn->query('CREATE INDEX idx_submitted_at ON barangay_requests (submitted_at)');
    }

    // Add optional columns used by resident submit page, if missing
    if (!rq_column_exists($conn, 'barangay_requests', 'category')) {
        $conn->query("ALTER TABLE barangay_requests ADD COLUMN category VARCHAR(100) NULL AFTER created_by");
    }
    if (!rq_column_exists($conn, 'barangay_requests', 'severity')) {
        // place after category when possible
        if (rq_column_exists($conn, 'barangay_requests', 'category')) {
            $conn->query("ALTER TABLE barangay_requests ADD COLUMN severity VARCHAR(20) NULL AFTER category");
        } else {
            $conn->query("ALTER TABLE barangay_requests ADD COLUMN severity VARCHAR(20) NULL AFTER created_by");
        }
    }
    // Optional indexes for new fields
    if (rq_column_exists($conn, 'barangay_requests', 'category') && !rq_index_exists($conn, 'barangay_requests', 'idx_category')) {
        $conn->query('CREATE INDEX idx_category ON barangay_requests (category)');
    }
    if (rq_column_exists($conn, 'barangay_requests', 'severity') && !rq_index_exists($conn, 'barangay_requests', 'idx_severity')) {
        $conn->query('CREATE INDEX idx_severity ON barangay_requests (severity)');
    }
}

?>
