<?php
// Communications schema helper for CSWD (admin) <-> Barangay LIGA messaging

if (!function_exists('ensure_communications_schema')) {
    function ensure_communications_schema(mysqli $conn): void {
        // Create table if not exists (base definition)
        $sql = "CREATE TABLE IF NOT EXISTS `cswd_communications` (
            `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
            `barangay` VARCHAR(191) NULL,
            `sender_role` ENUM('brgy_liga','admin') NOT NULL,
            `sender_username` VARCHAR(191) NOT NULL,
            `subject` VARCHAR(255) NULL,
            `message` TEXT NOT NULL,
            `reply_to` INT UNSIGNED NULL,
            `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            `admin_read` TINYINT(1) NOT NULL DEFAULT 0,
            `liga_read` TINYINT(1) NOT NULL DEFAULT 0,
            PRIMARY KEY (`id`),
            KEY `idx_barangay_created` (`barangay`, `created_at`),
            KEY `idx_reply_to` (`reply_to`),
            KEY `idx_admin_read` (`admin_read`),
            KEY `idx_liga_read` (`liga_read`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4";
        $conn->query($sql);

        // Helpers
        $table = 'cswd_communications';
        $colExists = function($name) use ($conn, $table) {
            $name = $conn->real_escape_string($name);
            $res = $conn->query("SHOW COLUMNS FROM `{$table}` LIKE '{$name}'");
            $ok = $res && $res->num_rows > 0; if ($res) $res->close(); return $ok;
        };
        $idxExists = function($name) use ($conn, $table) {
            $name = $conn->real_escape_string($name);
            $res = $conn->query("SHOW INDEX FROM `{$table}` WHERE Key_name='{$name}'");
            $ok = $res && $res->num_rows > 0; if ($res) $res->close(); return $ok;
        };

        // Add/adjust required columns (idempotent)
        if (!$colExists('barangay')) { $conn->query("ALTER TABLE `{$table}` ADD COLUMN `barangay` VARCHAR(191) NULL AFTER `id`"); }
        if (!$colExists('sender_role')) { $conn->query("ALTER TABLE `{$table}` ADD COLUMN `sender_role` ENUM('brgy_liga','admin') NOT NULL AFTER `barangay`"); }
        else { $conn->query("ALTER TABLE `{$table}` MODIFY COLUMN `sender_role` ENUM('brgy_liga','admin') NOT NULL"); }
        if (!$colExists('sender_username')) { $conn->query("ALTER TABLE `{$table}` ADD COLUMN `sender_username` VARCHAR(191) NOT NULL AFTER `sender_role`"); }
        if (!$colExists('subject')) { $conn->query("ALTER TABLE `{$table}` ADD COLUMN `subject` VARCHAR(255) NULL AFTER `sender_username`"); }
        if (!$colExists('message')) { $conn->query("ALTER TABLE `{$table}` ADD COLUMN `message` TEXT NOT NULL AFTER `subject`"); }
        if (!$colExists('reply_to')) { $conn->query("ALTER TABLE `{$table}` ADD COLUMN `reply_to` INT UNSIGNED NULL AFTER `message`"); }
        if (!$colExists('created_at')) { $conn->query("ALTER TABLE `{$table}` ADD COLUMN `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP AFTER `reply_to`"); }
        if (!$colExists('admin_read')) { $conn->query("ALTER TABLE `{$table}` ADD COLUMN `admin_read` TINYINT(1) NOT NULL DEFAULT 0 AFTER `created_at`"); }
        if (!$colExists('liga_read')) { $conn->query("ALTER TABLE `{$table}` ADD COLUMN `liga_read` TINYINT(1) NOT NULL DEFAULT 0 AFTER `admin_read`"); }

    // Soft-delete flags (per role)
    if (!$colExists('deleted_for_admin')) { $conn->query("ALTER TABLE `{$table}` ADD COLUMN `deleted_for_admin` TINYINT(1) NOT NULL DEFAULT 0 AFTER `liga_read`"); }
    if (!$colExists('deleted_for_liga')) { $conn->query("ALTER TABLE `{$table}` ADD COLUMN `deleted_for_liga` TINYINT(1) NOT NULL DEFAULT 0 AFTER `deleted_for_admin`"); }

        // Indexes
        if (!$idxExists('idx_barangay_created')) { $conn->query("CREATE INDEX `idx_barangay_created` ON `{$table}` (`barangay`, `created_at`)"); }
        if (!$idxExists('idx_reply_to')) { $conn->query("CREATE INDEX `idx_reply_to` ON `{$table}` (`reply_to`)"); }
        if (!$idxExists('idx_admin_read')) { $conn->query("CREATE INDEX `idx_admin_read` ON `{$table}` (`admin_read`)"); }
        if (!$idxExists('idx_liga_read')) { $conn->query("CREATE INDEX `idx_liga_read` ON `{$table}` (`liga_read`)"); }
        if (!$idxExists('idx_deleted_for_admin')) { $conn->query("CREATE INDEX `idx_deleted_for_admin` ON `{$table}` (`deleted_for_admin`)"); }
        if (!$idxExists('idx_deleted_for_liga')) { $conn->query("CREATE INDEX `idx_deleted_for_liga` ON `{$table}` (`deleted_for_liga`)"); }
    }
}

?>
