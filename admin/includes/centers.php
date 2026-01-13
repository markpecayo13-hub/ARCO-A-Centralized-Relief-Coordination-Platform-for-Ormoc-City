<?php
// Helpers for Relief Centers schema and utilities
if (!function_exists('table_exists_cached')) {
    function table_exists_cached(mysqli $conn, string $table): bool {
        static $cache = [];
        if (isset($cache[$table])) return $cache[$table];
        $stmt = $conn->prepare("SHOW TABLES LIKE ?");
        $stmt->bind_param('s', $table);
        $stmt->execute();
        $res = $stmt->get_result();
        $exists = ($res && $res->num_rows > 0);
        $cache[$table] = $exists;
        return $exists;
    }
}

if (!function_exists('column_exists_cached')) {
    function column_exists_cached(mysqli $conn, string $table, string $column): bool {
        static $cache = [];
        $key = $table.'::'.$column;
        if (isset($cache[$key])) return $cache[$key];
        $sql = "SHOW COLUMNS FROM `".$conn->real_escape_string($table)."` LIKE '".$conn->real_escape_string($column)."'";
        $res = $conn->query($sql);
        $exists = ($res && $res->num_rows > 0);
        $cache[$key] = $exists;
        return $exists;
    }
}

function ensure_relief_centers_schema(mysqli $conn): void {
    // Create table if not exists with a reasonable canonical schema
    $conn->query(
        "CREATE TABLE IF NOT EXISTS `relief_centers` (
            `id` INT NOT NULL AUTO_INCREMENT,
            `name` VARCHAR(255) NOT NULL,
            `location` VARCHAR(255) NOT NULL,
            `barangay` VARCHAR(128) NULL,
            `status` ENUM('Open','Closed') NOT NULL DEFAULT 'Closed',
            `capacity` INT NULL,
            `created_at` TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (`id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );

    // Backwards-compat: align columns that might differ across environments
    if (!column_exists_cached($conn, 'relief_centers', 'name') && column_exists_cached($conn, 'relief_centers', 'center_name')) {
        // Try to add name if missing
        $conn->query("ALTER TABLE `relief_centers` ADD COLUMN `name` VARCHAR(255) NULL");
        // Best-effort copy from center_name if present
        if ($conn->query("UPDATE `relief_centers` SET `name` = `center_name` WHERE `name` IS NULL") !== false) {}
    }
    if (!column_exists_cached($conn, 'relief_centers', 'location') && column_exists_cached($conn, 'relief_centers', 'address')) {
        $conn->query("ALTER TABLE `relief_centers` ADD COLUMN `location` VARCHAR(255) NULL");
        $conn->query("UPDATE `relief_centers` SET `location` = `address` WHERE `location` IS NULL");
    }
    if (!column_exists_cached($conn, 'relief_centers', 'status') && column_exists_cached($conn, 'relief_centers', 'is_open')) {
        $conn->query("ALTER TABLE `relief_centers` ADD COLUMN `status` ENUM('Open','Closed') NULL");
        $conn->query("UPDATE `relief_centers` SET `status` = CASE WHEN `is_open`=1 THEN 'Open' ELSE 'Closed' END WHERE `status` IS NULL");
    }
    if (!column_exists_cached($conn, 'relief_centers', 'barangay')) {
        $conn->query("ALTER TABLE `relief_centers` ADD COLUMN `barangay` VARCHAR(128) NULL AFTER `location`");
    }
    if (!column_exists_cached($conn, 'relief_centers', 'capacity')) {
        $conn->query("ALTER TABLE `relief_centers` ADD COLUMN `capacity` INT NULL AFTER `status`");
    }
    if (!column_exists_cached($conn, 'relief_centers', 'created_at')) {
        $conn->query("ALTER TABLE `relief_centers` ADD COLUMN `created_at` TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP");
    }
    // Geospatial coordinates (latitude / longitude) for precise mapping
    if (!column_exists_cached($conn, 'relief_centers', 'lat')) {
        $conn->query("ALTER TABLE `relief_centers` ADD COLUMN `lat` DECIMAL(10,7) NULL AFTER `capacity`");
    }
    if (!column_exists_cached($conn, 'relief_centers', 'lng')) {
        $conn->query("ALTER TABLE `relief_centers` ADD COLUMN `lng` DECIMAL(10,7) NULL AFTER `lat`");
    }
    // Normalized name key for deduplication (lowercased & trimmed)
    if (!column_exists_cached($conn, 'relief_centers', 'name_key')) {
        $conn->query("ALTER TABLE `relief_centers` ADD COLUMN `name_key` VARCHAR(255) NULL AFTER `name`");
        // Backfill from existing name values
        $conn->query("UPDATE `relief_centers` SET `name_key` = LOWER(TRIM(`name`)) WHERE `name_key` IS NULL AND `name` IS NOT NULL");
    }

    // Indexes (MySQL lacks IF NOT EXISTS for CREATE INDEX in some versions)
    $hasIdx = function(mysqli $conn, string $table, string $index): bool {
        $stmt = $conn->prepare("SHOW INDEX FROM `".$table."` WHERE Key_name = ?");
        $stmt->bind_param('s', $index);
        $stmt->execute();
        $rs = $stmt->get_result();
        return ($rs && $rs->num_rows > 0);
    };
    if (!$hasIdx($conn, 'relief_centers', 'uq_relief_centers_name_key')) {
        // Prefer uniqueness on normalized key; skip if duplicates exist
        try { $conn->query("CREATE UNIQUE INDEX `uq_relief_centers_name_key` ON `relief_centers` (`name_key`)"); } catch (Throwable $e) { /* noop */ }
    }
    if (!$hasIdx($conn, 'relief_centers', 'idx_relief_centers_status')) {
        try { $conn->query("CREATE INDEX `idx_relief_centers_status` ON `relief_centers` (`status`)"); } catch (Throwable $e) { /* noop */ }
    }
    if (!$hasIdx($conn, 'relief_centers', 'idx_relief_centers_barangay')) {
        try { $conn->query("CREATE INDEX `idx_relief_centers_barangay` ON `relief_centers` (`barangay`)"); } catch (Throwable $e) { /* noop */ }
    }
    if (!$hasIdx($conn, 'relief_centers', 'idx_relief_centers_lat_lng')) {
        try { $conn->query("CREATE INDEX `idx_relief_centers_lat_lng` ON `relief_centers` (`lat`,`lng`)"); } catch (Throwable $e) { /* noop */ }
    }
}

// Normalize a center name to a canonical key (lowercase, single-spaced, trimmed)
function normalize_center_key(?string $s): string {
    $s = (string)($s ?? '');
    $s = trim($s);
    // collapse internal whitespace
    $s = preg_replace('/\s+/u', ' ', $s);
    // mb_strtolower if available, else strtolower
    if (function_exists('mb_strtolower')) {
        $s = mb_strtolower($s, 'UTF-8');
    } else {
        $s = strtolower($s);
    }
    return $s;
}

?>
