<?php
// Common DB helpers for LIGA schema detection/guards
require_once __DIR__ . '/../../dbconnect.php';

function table_exists_cached(mysqli $conn, string $table): bool {
    static $cache = [];
    if (isset($cache['t'][$table])) return $cache['t'][$table];
    $res = $conn->query("SHOW TABLES LIKE '".$conn->real_escape_string($table)."'");
    $exists = $res && $res->num_rows > 0; if ($res) $res->close();
    $cache['t'][$table] = $exists; return $exists;
}

function column_exists_cached(mysqli $conn, string $table, string $column): bool {
    static $cache = [];
    $key = $table . '.' . $column;
    if (isset($cache['c'][$key])) return $cache['c'][$key];
    $res = $conn->query("SHOW COLUMNS FROM `".$conn->real_escape_string($table)."` LIKE '".$conn->real_escape_string($column)."'");
    $exists = $res && $res->num_rows > 0; if ($res) $res->close();
    $cache['c'][$key] = $exists; return $exists;
}

function detect_residents_barangay_col(mysqli $conn): string {
    if (column_exists_cached($conn, 'residents', 'barangay_name')) return 'barangay_name';
    if (column_exists_cached($conn, 'residents', 'barangay')) return 'barangay';
    return 'barangay_name';
}

function detect_requests_barangay_col(mysqli $conn): string {
    if (!table_exists_cached($conn, 'barangay_requests')) return 'barangay';
    if (column_exists_cached($conn, 'barangay_requests', 'barangay')) return 'barangay';
    if (column_exists_cached($conn, 'barangay_requests', 'barangay_name')) return 'barangay_name';
    if (column_exists_cached($conn, 'barangay_requests', 'brgy')) return 'brgy';
    return 'barangay';
}

/** Ensure evacuee_reports table exists with a safe minimal schema. */
function ensure_evacuee_reports_schema(mysqli $conn): void {
    if (table_exists_cached($conn, 'evacuee_reports')) return;
    $sql = "CREATE TABLE IF NOT EXISTS `evacuee_reports` (
        `id` INT AUTO_INCREMENT PRIMARY KEY,
        `barangay_name` VARCHAR(150) NOT NULL,
        `evacuation_center` VARCHAR(255) NOT NULL,
        `num_families` INT NOT NULL DEFAULT 0,
        `remarks` TEXT NULL,
        `submitted_by` VARCHAR(100) NULL,
        `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        INDEX (`barangay_name`),
        INDEX (`created_at`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4";
    $conn->query($sql);
}

/** New granular per-household evacuee entries (real-time). */
function ensure_evacuee_households_schema(mysqli $conn): void {
    if (!table_exists_cached($conn, 'evacuee_household_entries')) {
        $sql = "CREATE TABLE `evacuee_household_entries` (
            `id` INT AUTO_INCREMENT PRIMARY KEY,
            `barangay_name` VARCHAR(150) NOT NULL,
            `center_id` INT NULL,
            `center_name` VARCHAR(255) NOT NULL,
            `family_head_resident_id` INT NULL,
            `family_head_username` VARCHAR(100) NULL,
            `disaster_event_id` INT NULL,
            `location_type` ENUM('center','home') NOT NULL DEFAULT 'center',
            `purok_name` VARCHAR(150) NULL,
            `household_size` INT NOT NULL DEFAULT 0,
            `males` INT NOT NULL DEFAULT 0,
            `females` INT NOT NULL DEFAULT 0,
            `infants` INT NOT NULL DEFAULT 0,
            `children` INT NOT NULL DEFAULT 0,
            `teens` INT NOT NULL DEFAULT 0,
            `adults` INT NOT NULL DEFAULT 0,
            `seniors` INT NOT NULL DEFAULT 0,
            `pregnant` INT NOT NULL DEFAULT 0,
            `lactating` INT NOT NULL DEFAULT 0,
            `postpartum` INT NOT NULL DEFAULT 0,
            `pwds` INT NOT NULL DEFAULT 0,
            `unregistered_members` INT NOT NULL DEFAULT 0,
            `is_registered` TINYINT(1) NOT NULL DEFAULT 1,
            `remarks` TEXT NULL,
            `active` TINYINT(1) NOT NULL DEFAULT 1,
            `updated_at` TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            `created_at` TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
            INDEX (`barangay_name`), INDEX (`center_name`), INDEX (`active`), INDEX (`updated_at`), INDEX (`family_head_username`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4";
        $conn->query($sql);
    }
    // Idempotent column additions for evolving schema
    $columnsToAdd = [
        ['disaster_event_id', "INT NULL AFTER `family_head_username`"],
        ['location_type', "ENUM('center','home') NOT NULL DEFAULT 'center' AFTER `disaster_event_id`"],
        ['purok_name', "VARCHAR(150) NULL AFTER `location_type`"],
        ['household_size', "INT NOT NULL DEFAULT 0 AFTER `purok_name`"],
        ['unregistered_members', "INT NOT NULL DEFAULT 0 AFTER `pwds`"],
        ['is_registered', "TINYINT(1) NOT NULL DEFAULT 1 AFTER `unregistered_members`"]
    ];
    foreach($columnsToAdd as [$col,$ddl]){
        if(!column_exists_cached($conn,'evacuee_household_entries',$col)){
            try { $conn->query("ALTER TABLE `evacuee_household_entries` ADD COLUMN `$col` $ddl"); } catch(Throwable $e){ /* ignore if already exists */ }
        }
    }
}

/** Snapshots (finalized aggregate tallies) per barangay + center for historical log and allocation basis. */
function ensure_evacuee_snapshots_schema(mysqli $conn): void {
    if (!table_exists_cached($conn, 'evacuee_reports_snapshot')) {
        $sql = "CREATE TABLE `evacuee_reports_snapshot` (
            `id` INT AUTO_INCREMENT PRIMARY KEY,
            `barangay_name` VARCHAR(150) NOT NULL,
            `center_id` INT NULL,
            `center_name` VARCHAR(255) NOT NULL,
            `disaster_event_id` INT NULL,
            `location_type` ENUM('center','home') NOT NULL DEFAULT 'center',
            `purok_name` VARCHAR(150) NULL,
            `households_count` INT NOT NULL DEFAULT 0,
            `males` INT NOT NULL DEFAULT 0,
            `females` INT NOT NULL DEFAULT 0,
            `infants` INT NOT NULL DEFAULT 0,
            `children` INT NOT NULL DEFAULT 0,
            `teens` INT NOT NULL DEFAULT 0,
            `adults` INT NOT NULL DEFAULT 0,
            `seniors` INT NOT NULL DEFAULT 0,
            `pregnant` INT NOT NULL DEFAULT 0,
            `lactating` INT NOT NULL DEFAULT 0,
            `postpartum` INT NOT NULL DEFAULT 0,
            `pwds` INT NOT NULL DEFAULT 0,
            `unregistered_members` INT NOT NULL DEFAULT 0,
            `total_individuals` INT NOT NULL DEFAULT 0,
            `remarks` TEXT NULL,
            `submitted_by` VARCHAR(100) NULL,
            `created_at` TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
            INDEX (`barangay_name`), INDEX (`center_name`), INDEX (`created_at`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4";
        $conn->query($sql);
    }
    // Add columns if the table pre-dates new schema
    $snapshotCols = [
        ['disaster_event_id', "INT NULL AFTER `center_name`"],
        ['location_type', "ENUM('center','home') NOT NULL DEFAULT 'center' AFTER `disaster_event_id`"],
        ['purok_name', "VARCHAR(150) NULL AFTER `location_type`"],
        ['unregistered_members', "INT NOT NULL DEFAULT 0 AFTER `pwds`"]
    ];
    foreach($snapshotCols as [$col,$ddl]){
        if(!column_exists_cached($conn,'evacuee_reports_snapshot',$col)){
            try { $conn->query("ALTER TABLE `evacuee_reports_snapshot` ADD COLUMN `$col` $ddl"); } catch(Throwable $e){ /* ignore */ }
        }
    }
}

/** Ensure evacuation_centers table exists (minimal columns used by reporting). */
function ensure_evacuation_centers_schema(mysqli $conn): void {
    if (table_exists_cached($conn, 'evacuation_centers')) return;
    $sql = "CREATE TABLE `evacuation_centers` (
        `id` INT AUTO_INCREMENT PRIMARY KEY,
        `name` VARCHAR(100) NOT NULL,
        `location` VARCHAR(255) NOT NULL DEFAULT '',
        `contact_info` VARCHAR(100) NULL,
        `capacity` INT NULL,
        `notes` TEXT NULL,
        `status` ENUM('Open','Closed') DEFAULT 'Open',
        `barangay_name` VARCHAR(150) NULL,
        `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        INDEX (`status`), INDEX (`name`), INDEX (`barangay_name`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4";
    $conn->query($sql);
    // Seed a default center if empty to avoid zero-center edge case.
    try { $conn->query("INSERT INTO evacuation_centers (name, location, status, notes) VALUES ('Default Evacuation Center','N/A','Open','Auto-created placeholder center')"); } catch(Throwable $e){ /* ignore */ }
}

// Idempotent extension: add barangay_name if table pre-exists without it
if (function_exists('table_exists_cached') && table_exists_cached($conn,'evacuation_centers')) {
    if (!column_exists_cached($conn,'evacuation_centers','barangay_name')) {
        try { $conn->query("ALTER TABLE `evacuation_centers` ADD COLUMN `barangay_name` VARCHAR(150) NULL AFTER `status`"); } catch(Throwable $e){ /* ignore */ }
        try { $conn->query("ALTER TABLE `evacuation_centers` ADD INDEX (`barangay_name`)"); } catch(Throwable $e){ /* ignore */ }
    }
}

/** Disaster events context table (barangay-level event/time & optional center). */
function ensure_disaster_events_schema(mysqli $conn): void {
    if (!table_exists_cached($conn,'disaster_events')) {
        $sql = "CREATE TABLE `disaster_events` (
            `id` INT AUTO_INCREMENT PRIMARY KEY,
            `barangay_name` VARCHAR(150) NOT NULL,
            `event_type` VARCHAR(60) NOT NULL,
            `event_datetime` DATETIME NOT NULL,
            `center_name` VARCHAR(255) NULL,
            `is_manual_center` TINYINT(1) NOT NULL DEFAULT 0,
            `created_by` VARCHAR(100) NULL,
            `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            INDEX (`barangay_name`), INDEX (`event_type`), INDEX (`event_datetime`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4";
        $conn->query($sql);
    }
    // Idempotent column additions for legacy tables missing new fields
    $eventCols = [
        ['event_type', "VARCHAR(60) NOT NULL AFTER `barangay_name`"],
        ['event_datetime', "DATETIME NOT NULL AFTER `event_type`"],
        ['center_name', "VARCHAR(255) NULL AFTER `event_datetime`"],
        ['is_manual_center', "TINYINT(1) NOT NULL DEFAULT 0 AFTER `center_name`"],
        ['created_by', "VARCHAR(100) NULL AFTER `is_manual_center`"],
        ['created_at', "TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP AFTER `created_by`"],
    ];
    foreach($eventCols as [$col,$ddl]){
        if(!column_exists_cached($conn,'disaster_events',$col)){
            try { $conn->query("ALTER TABLE `disaster_events` ADD COLUMN `$col` $ddl"); } catch(Throwable $e){ /* ignore */ }
            // Add index for selective columns
            if(in_array($col,['barangay_name','event_type','event_datetime'])){
                try { $conn->query("ALTER TABLE `disaster_events` ADD INDEX (`$col`)"); } catch(Throwable $e){ /* ignore */ }
            }
        }
    }
    // Add status + ended_at for termination tracking
    if(!column_exists_cached($conn,'disaster_events','status')){
        try { $conn->query("ALTER TABLE `disaster_events` ADD COLUMN `status` ENUM('Active','Terminated','Completed') NOT NULL DEFAULT 'Active' AFTER `created_at`"); } catch(Throwable $e){ /* ignore */ }
        try { $conn->query("ALTER TABLE `disaster_events` ADD INDEX (`status`)"); } catch(Throwable $e){ /* ignore */ }
    }
    if(!column_exists_cached($conn,'disaster_events','ended_at')){
        try { $conn->query("ALTER TABLE `disaster_events` ADD COLUMN `ended_at` DATETIME NULL AFTER `status`"); } catch(Throwable $e){ /* ignore */ }
    }
}

/** Final event aggregate reports (one per disaster_event when finished). */
function ensure_evacuee_final_event_reports_schema(mysqli $conn): void {
    if (!table_exists_cached($conn,'evacuee_event_final_reports')) {
        $sql = "CREATE TABLE `evacuee_event_final_reports` (
            `id` INT AUTO_INCREMENT PRIMARY KEY,
            `disaster_event_id` INT NOT NULL,
            `barangay_name` VARCHAR(150) NOT NULL,
            `event_type` VARCHAR(60) NULL,
            `event_datetime` DATETIME NULL,
            `finalized_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            `households_count` INT NOT NULL DEFAULT 0,
            `total_individuals` INT NOT NULL DEFAULT 0,
            `males` INT NOT NULL DEFAULT 0,
            `females` INT NOT NULL DEFAULT 0,
            `infants` INT NOT NULL DEFAULT 0,
            `children` INT NOT NULL DEFAULT 0,
            `teens` INT NOT NULL DEFAULT 0,
            `adults` INT NOT NULL DEFAULT 0,
            `seniors` INT NOT NULL DEFAULT 0,
            `pregnant` INT NOT NULL DEFAULT 0,
            `lactating` INT NOT NULL DEFAULT 0,
            `postpartum` INT NOT NULL DEFAULT 0,
            `pwds` INT NOT NULL DEFAULT 0,
            `unregistered_members` INT NOT NULL DEFAULT 0,
            `remarks` TEXT NULL,
            INDEX (`barangay_name`), INDEX (`disaster_event_id`), INDEX (`finalized_at`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4";
        $conn->query($sql);
    }
    // Idempotent column additions (future-proof)
    $cols=[['unregistered_members',"INT NOT NULL DEFAULT 0 AFTER `pwds`"]];
    foreach($cols as [$col,$ddl]){ if(!column_exists_cached($conn,'evacuee_event_final_reports',$col)){ try { $conn->query("ALTER TABLE `evacuee_event_final_reports` ADD COLUMN `$col` $ddl"); } catch(Throwable $e){ } } }
}

/** Compute live aggregate for a barangay optionally filtered by center. */
function compute_live_evacuee_tally(mysqli $conn, string $barangay, ?string $centerName=null, ?int $eventId=null, ?string $locationType=null): array {
    ensure_evacuee_households_schema($conn);
    $conds = ['barangay_name=?','active=1'];
    $params = [$barangay];
    $types = 's';
    if($centerName){ $conds[]='center_name=?'; $params[]=$centerName; $types.='s'; }
    if($eventId){ $conds[]='(disaster_event_id=? OR disaster_event_id IS NULL)'; $params[]=$eventId; $types.='i'; }
    if($locationType){ $conds[]='location_type=?'; $params[]=$locationType; $types.='s'; }
    $sql = "SELECT 
        COUNT(*) AS households,
        COALESCE(SUM(males),0) AS males,
        COALESCE(SUM(females),0) AS females,
        COALESCE(SUM(infants),0) AS infants,
        COALESCE(SUM(children),0) AS children,
        COALESCE(SUM(teens),0) AS teens,
        COALESCE(SUM(adults),0) AS adults,
        COALESCE(SUM(seniors),0) AS seniors,
        COALESCE(SUM(pregnant),0) AS pregnant,
        COALESCE(SUM(lactating),0) AS lactating,
        COALESCE(SUM(postpartum),0) AS postpartum,
        COALESCE(SUM(pwds),0) AS pwds,
        COALESCE(SUM(unregistered_members),0) AS unregistered_members,
        COALESCE(SUM(males+females),0) AS total_individuals
        FROM evacuee_household_entries WHERE ".implode(' AND ',$conds);
    $out=[];
    if($st=$conn->prepare($sql)){
        $st->bind_param($types, ...$params);
        $st->execute(); $r=$st->get_result()->fetch_assoc(); $st->close();
        $out=$r?:[];
    }
    return $out;
}

/** Ensure barangay inventory logs table exists. */
function ensure_brgy_inventory_logs_schema(mysqli $conn): void {
    if (table_exists_cached($conn, 'brgy_inventory_logs')) return;
    $sql = "CREATE TABLE IF NOT EXISTS `brgy_inventory_logs` (
        `id` INT AUTO_INCREMENT PRIMARY KEY,
        `barangay_name` VARCHAR(150) NOT NULL,
        `inventory_item_id` INT NULL,
        `item_name` VARCHAR(150) NOT NULL,
        `sku` VARCHAR(64) NULL,
        `unit` VARCHAR(40) NULL,
        `delta` INT NOT NULL,
        `note` TEXT NULL,
        `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        INDEX (`barangay_name`),
        INDEX (`created_at`),
        INDEX (`inventory_item_id`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4";
    $conn->query($sql);
}

/** Ensure barangay relief distribution logs table exists. */
function ensure_brgy_relief_logs_schema(mysqli $conn): void {
    if (table_exists_cached($conn, 'brgy_relief_logs')) return;
    $sql = "CREATE TABLE IF NOT EXISTS `brgy_relief_logs` (
        `id` INT AUTO_INCREMENT PRIMARY KEY,
        `barangay_name` VARCHAR(150) NOT NULL,
        `resident_id` INT NULL,
        `resident_name` VARCHAR(150) NOT NULL,
        `inventory_item_id` INT NULL,
        `item_name` VARCHAR(150) NOT NULL,
        `sku` VARCHAR(64) NULL,
        `unit` VARCHAR(40) NULL,
        `quantity` INT NOT NULL,
        `note` TEXT NULL,
        `distributed_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        INDEX (`barangay_name`),
        INDEX (`distributed_at`),
        INDEX (`inventory_item_id`),
        INDEX (`resident_name`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4";
    $conn->query($sql);
}

/** Ensure resident relief reports table exists (resident-submitted received/not-received reports). */
function ensure_resident_relief_reports_schema(mysqli $conn): void {
    // Create table if missing
    if (!table_exists_cached($conn, 'resident_relief_reports')) {
        $sql = "CREATE TABLE IF NOT EXISTS `resident_relief_reports` (
            `id` INT AUTO_INCREMENT PRIMARY KEY,
            `username` VARCHAR(100) NOT NULL,
            `barangay_name` VARCHAR(150) NOT NULL,
            `report_type` VARCHAR(20) NOT NULL,
            `distribution_id` INT NULL,
            `description` TEXT NULL,
            `photo_path` VARCHAR(255) NULL,
            `status` VARCHAR(20) NOT NULL DEFAULT 'Submitted',
            `response_message` TEXT NULL,
            `responded_by` VARCHAR(100) NULL,
            `responded_at` DATETIME NULL,
            `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            INDEX (`username`), INDEX (`barangay_name`), INDEX (`report_type`), INDEX (`status`), INDEX (`created_at`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4";
        $conn->query($sql);
    }
    // Ensure additional anti-fraud columns exist
    if (!column_exists_cached($conn, 'resident_relief_reports', 'verification_token_id')) {
        $conn->query("ALTER TABLE `resident_relief_reports` ADD COLUMN `verification_token_id` INT NULL AFTER `photo_path`");
        $conn->query("ALTER TABLE `resident_relief_reports` ADD INDEX (`verification_token_id`)");
    }
    if (!column_exists_cached($conn, 'resident_relief_reports', 'verified_at')) {
        $conn->query("ALTER TABLE `resident_relief_reports` ADD COLUMN `verified_at` DATETIME NULL AFTER `verification_token_id`");
    }
    if (!column_exists_cached($conn, 'resident_relief_reports', 'client_ip')) {
        $conn->query("ALTER TABLE `resident_relief_reports` ADD COLUMN `client_ip` VARCHAR(45) NULL AFTER `responded_at`");
    }
    if (!column_exists_cached($conn, 'resident_relief_reports', 'user_agent')) {
        $conn->query("ALTER TABLE `resident_relief_reports` ADD COLUMN `user_agent` VARCHAR(255) NULL AFTER `client_ip`");
    }
}

/** One-time verification tokens for resident receipt confirmation (hash stored, expires, single-use). */
function ensure_resident_relief_tokens_schema(mysqli $conn): void {
    if (!table_exists_cached($conn, 'resident_relief_tokens')) {
        $sql = "CREATE TABLE IF NOT EXISTS `resident_relief_tokens` (
            `id` INT AUTO_INCREMENT PRIMARY KEY,
            `username` VARCHAR(100) NOT NULL,
            `barangay_name` VARCHAR(150) NOT NULL,
            `token_hash` CHAR(64) NOT NULL,
            `expires_at` DATETIME NOT NULL,
            `used_at` DATETIME NULL,
            `created_by` VARCHAR(100) NULL,
            `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            INDEX (`username`), INDEX (`barangay_name`), INDEX (`expires_at`), INDEX (`used_at`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4";
        $conn->query($sql);
    }
}

/** Track resident code requests awaiting LIGA action */
function ensure_resident_code_requests_schema(mysqli $conn): void {
    if (!table_exists_cached($conn, 'resident_code_requests')) {
        $sql = "CREATE TABLE IF NOT EXISTS `resident_code_requests` (
            `id` INT AUTO_INCREMENT PRIMARY KEY,
            `username` VARCHAR(100) NOT NULL,
            `barangay_name` VARCHAR(150) NOT NULL,
            `status` VARCHAR(20) NOT NULL DEFAULT 'Pending', -- Pending|Fulfilled|Rejected
            `requested_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            `fulfilled_token_id` INT NULL,
            `fulfilled_at` DATETIME NULL,
            INDEX (`username`), INDEX (`barangay_name`), INDEX (`status`), INDEX (`requested_at`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4";
        $conn->query($sql);
    }
}

/** Notifications for LIGA (from residents / system) */
function ensure_liga_notifications_schema(mysqli $conn): void {
    if (!table_exists_cached($conn, 'liga_notifications')) {
        $sql = "CREATE TABLE IF NOT EXISTS `liga_notifications` (
            `id` INT AUTO_INCREMENT PRIMARY KEY,
            `barangay_name` VARCHAR(150) NOT NULL,
            `username` VARCHAR(100) NULL, -- resident who triggered
            `title` VARCHAR(120) NOT NULL,
            `message` TEXT NOT NULL,
            `is_read` TINYINT(1) NOT NULL DEFAULT 0,
            `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            INDEX (`barangay_name`), INDEX (`username`), INDEX (`is_read`), INDEX (`created_at`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4";
        $conn->query($sql);
    }
    // Ensure optional columns exist for compatibility (e.g., 'type')
    if (!column_exists_cached($conn, 'liga_notifications', 'type')) {
        $conn->query("ALTER TABLE `liga_notifications` ADD COLUMN `type` VARCHAR(30) NULL AFTER `message`");
        $conn->query("ALTER TABLE `liga_notifications` ADD INDEX (`type`)");
    }
}

/** Registration requests from residents awaiting LIGA verification */
function ensure_resident_registration_schema(mysqli $conn): void {
    if (!table_exists_cached($conn, 'resident_registration_requests')) {
        $sql = "CREATE TABLE IF NOT EXISTS `resident_registration_requests` (
            `id` INT AUTO_INCREMENT PRIMARY KEY,
            `first_name` VARCHAR(100) NOT NULL,
            `middle_name` VARCHAR(50) NULL,
            `last_name` VARCHAR(100) NOT NULL,
            `username` VARCHAR(100) NOT NULL,
            `password_hash` VARCHAR(255) NOT NULL,
            `contact_number` VARCHAR(32) NOT NULL,
            `address` VARCHAR(255) NOT NULL,
            `barangay_name` VARCHAR(150) NOT NULL,
            `purok_name` VARCHAR(150) NULL,
            `family_members` INT NOT NULL DEFAULT 1,
            `special_needs` VARCHAR(20) NULL,
            `residency_type` ENUM('Owner','Renter') NOT NULL DEFAULT 'Owner',
            `age` INT NULL,
            `gender` VARCHAR(20) NULL,
            `landlord_name` VARCHAR(150) NULL,
            `status` ENUM('Pending','Approved','Rejected') NOT NULL DEFAULT 'Pending',
            `remarks` TEXT NULL,
            `reviewed_by` VARCHAR(100) NULL,
            `reviewed_at` DATETIME NULL,
            `submitted_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            INDEX (`username`), INDEX (`barangay_name`), INDEX (`status`), INDEX (`submitted_at`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4";
        $conn->query($sql);
    }
    // Add new columns if missing (idempotent)
    // Handle legacy middle_initial column rename
    $hasMiddleName = column_exists_cached($conn,'resident_registration_requests','middle_name');
    $hasMiddleInitial = column_exists_cached($conn,'resident_registration_requests','middle_initial');
    if (!$hasMiddleName && $hasMiddleInitial) {
        try { $conn->query("ALTER TABLE `resident_registration_requests` CHANGE `middle_initial` `middle_name` VARCHAR(50) NULL"); } catch (Throwable $e) { /* ignore */ }
    }
    $addCols = [
        ['middle_name','VARCHAR(50) NULL AFTER `first_name`'],
        ['purok_name','VARCHAR(150) NULL AFTER `barangay_name`'],
        ['age','INT NULL AFTER `residency_type`'],
        ['gender','VARCHAR(20) NULL AFTER `age`'],
        ['landlord_name','VARCHAR(150) NULL AFTER `gender`']
    ];
    foreach ($addCols as [$col,$ddl]) {
        if (!column_exists_cached($conn,'resident_registration_requests',$col)) {
            try {
                $conn->query("ALTER TABLE `resident_registration_requests` ADD COLUMN `$col` $ddl");
            } catch (Throwable $e) {
                if (stripos($e->getMessage(),'Duplicate column') === false) { /* non-duplicate error could be logged */ }
            }
        }
    }
    // Ensure optional columns for audit clarity
    if (!column_exists_cached($conn, 'resident_registration_requests', 'approved_by_barangay_name')) {
        $conn->query("ALTER TABLE `resident_registration_requests` ADD COLUMN `approved_by_barangay_name` VARCHAR(150) NULL AFTER `reviewed_by`");
        $conn->query("ALTER TABLE `resident_registration_requests` ADD INDEX (`approved_by_barangay_name`)");
    }
}

/** Ensure resident residency update requests table exists (Owner/Renter changes). */
function ensure_residency_update_requests_schema(mysqli $conn): void {
    if (!table_exists_cached($conn, 'resident_residency_update_requests')) {
        $sql = "CREATE TABLE IF NOT EXISTS `resident_residency_update_requests` (
            `id` INT AUTO_INCREMENT PRIMARY KEY,
            `username` VARCHAR(100) NOT NULL,
            `barangay_name` VARCHAR(150) NOT NULL,
            `current_type` VARCHAR(20) NULL,
            `requested_type` ENUM('Owner','Renter') NOT NULL,
            `status` ENUM('Pending','Approved','Rejected') NOT NULL DEFAULT 'Pending',
            `remarks` TEXT NULL,
            `reviewed_by` VARCHAR(100) NULL,
            `reviewed_at` DATETIME NULL,
            `submitted_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            INDEX (`username`), INDEX (`barangay_name`), INDEX (`status`), INDEX (`submitted_at`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4";
        $conn->query($sql);
    }
}
