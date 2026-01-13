<?php
// Residents helpers and schema ensures
require_once __DIR__ . '/../session.php';
require_once __DIR__ . '/../../dbconnect.php';

function column_exists_res(mysqli $conn, string $table, string $column): bool {
    $dbNameRes = $conn->query('SELECT DATABASE() AS db');
    $dbName = $dbNameRes && ($row = $dbNameRes->fetch_assoc()) ? $row['db'] : '';
    $sql = 'SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? AND COLUMN_NAME = ? LIMIT 1';
    $stmt = $conn->prepare($sql);
    $stmt->bind_param('sss', $dbName, $table, $column);
    $stmt->execute();
    $res = $stmt->get_result();
    return (bool)$res->fetch_row();
}

// Adds household_role and household_code to residents for head/member designation and grouping
function ensure_residents_household_schema(mysqli $conn): void {
    if (!column_exists_res($conn, 'residents', 'household_role')) {
        $conn->query("ALTER TABLE residents ADD COLUMN household_role ENUM('Head','Member') NOT NULL DEFAULT 'Member' AFTER family_members");
    }
    if (!column_exists_res($conn, 'residents', 'household_code')) {
        $conn->query("ALTER TABLE residents ADD COLUMN household_code VARCHAR(64) NULL AFTER household_role");
    }
}

?>