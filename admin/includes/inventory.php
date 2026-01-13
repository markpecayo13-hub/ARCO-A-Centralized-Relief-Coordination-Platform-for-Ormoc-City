<?php
// Shared inventory helpers for stock adjustments and transaction logs
require_once __DIR__ . '/../session.php';
require_once __DIR__ . '/../../dbconnect.php';

// Determine the column name used for available quantity in relief_goods
function get_goods_qty_col(mysqli $conn): string {
    // Prefer the canonical 'quantity' if present; otherwise fall back to 'quantity_available'
    return column_exists($conn, 'relief_goods', 'quantity') ? 'quantity' : 'quantity_available';
}

function column_exists(mysqli $conn, string $table, string $column): bool {
    $dbNameRes = $conn->query('SELECT DATABASE() AS db');
    $dbName = $dbNameRes && ($row = $dbNameRes->fetch_assoc()) ? $row['db'] : '';
    $sql = 'SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? AND COLUMN_NAME = ? LIMIT 1';
    $stmt = $conn->prepare($sql);
    $stmt->bind_param('sss', $dbName, $table, $column);
    $stmt->execute();
    $res = $stmt->get_result();
    return (bool)$res->fetch_row();
}

function index_exists(mysqli $conn, string $table, string $index): bool {
    $dbNameRes = $conn->query('SELECT DATABASE() AS db');
    $dbName = $dbNameRes && ($row = $dbNameRes->fetch_assoc()) ? $row['db'] : '';
    $sql = 'SELECT 1 FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? AND INDEX_NAME = ? LIMIT 1';
    $stmt = $conn->prepare($sql);
    $stmt->bind_param('sss', $dbName, $table, $index);
    $stmt->execute();
    $res = $stmt->get_result();
    return (bool)$res->fetch_row();
}

function ensure_relief_goods_override_column(mysqli $conn): void {
    // Add status_override column if it doesn't exist yet
    if (!column_exists($conn, 'relief_goods', 'status_override')) {
        $conn->query('ALTER TABLE relief_goods ADD COLUMN status_override VARCHAR(20) NULL DEFAULT NULL AFTER status');
    }
}

// Ensure enhanced inventory attributes exist on relief_goods (brand, variant, sku, price)
function ensure_relief_goods_enhanced_schema(mysqli $conn): void {
    if (!column_exists($conn, 'relief_goods', 'brand')) {
        $conn->query("ALTER TABLE relief_goods ADD COLUMN brand VARCHAR(100) NULL AFTER item_name");
    }
    if (!column_exists($conn, 'relief_goods', 'variant')) {
        $conn->query("ALTER TABLE relief_goods ADD COLUMN variant VARCHAR(100) NULL AFTER brand");
    }
    if (!column_exists($conn, 'relief_goods', 'sku')) {
        $conn->query("ALTER TABLE relief_goods ADD COLUMN sku VARCHAR(64) NULL AFTER variant");
        // Helpful index for SKU search if present
        if (!index_exists($conn, 'relief_goods', 'idx_sku')) {
            $conn->query('CREATE INDEX idx_sku ON relief_goods (sku)');
        }
    }
    if (!column_exists($conn, 'relief_goods', 'price_per_unit')) {
        $conn->query("ALTER TABLE relief_goods ADD COLUMN price_per_unit DECIMAL(10,2) NOT NULL DEFAULT 0.00 AFTER unit");
    }
}

// Optional classification extensions for relief_goods
function ensure_relief_goods_classification_schema(mysqli $conn): void {
    // Add subcategory to allow grouping within Food/Non-Food (e.g., Canned, Hygiene)
    if (!column_exists($conn, 'relief_goods', 'subcategory')) {
        $conn->query("ALTER TABLE relief_goods ADD COLUMN subcategory VARCHAR(100) NULL AFTER category");
    }
    // Add unit_size to express pack size (e.g., 400g, 1L); unit label remains in 'unit'
    if (!column_exists($conn, 'relief_goods', 'unit_size')) {
        $conn->query("ALTER TABLE relief_goods ADD COLUMN unit_size VARCHAR(50) NULL AFTER unit");
    }
}

// Optional packing attribute (e.g., rice half-pack / full-pack)
function ensure_relief_goods_packing_schema(mysqli $conn): void {
    if (!column_exists($conn, 'relief_goods', 'packing_type')) {
        $conn->query("ALTER TABLE relief_goods ADD COLUMN packing_type VARCHAR(30) NULL AFTER unit_size");
    }
}

// Additional catalog classification columns (inventory category & subcategory distinct from goods_type)
function ensure_relief_goods_catalog_classification_schema(mysqli $conn): void {
    if (!column_exists($conn, 'relief_goods', 'inv_category')) {
        $conn->query("ALTER TABLE relief_goods ADD COLUMN inv_category VARCHAR(100) NULL AFTER packing_type");
    }
    if (!column_exists($conn, 'relief_goods', 'inv_subcategory')) {
        $conn->query("ALTER TABLE relief_goods ADD COLUMN inv_subcategory VARCHAR(100) NULL AFTER inv_category");
    }
}

// Master inventory snapshot for valuation and normalization
function ensure_inventory_master_schema(mysqli $conn): void {
    $conn->query("CREATE TABLE IF NOT EXISTS inventory_master (
        id INT AUTO_INCREMENT PRIMARY KEY,
        relief_good_id INT NOT NULL,
        quantity_on_hand INT NOT NULL DEFAULT 0,
        average_unit_cost DECIMAL(10,2) NOT NULL DEFAULT 0.00,
        total_value_cached DECIMAL(14,2) NOT NULL DEFAULT 0.00,
        updated_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        UNIQUE KEY uq_good (relief_good_id),
        INDEX idx_value (total_value_cached)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");
}

// Link relief_goods to catalog items
function ensure_relief_goods_inventory_fk(mysqli $conn): void {
    if (!column_exists($conn, 'relief_goods', 'inventory_item_id')) {
        $conn->query('ALTER TABLE relief_goods ADD COLUMN inventory_item_id INT NULL AFTER status_override');
        if (!index_exists($conn, 'relief_goods', 'idx_inventory_item_id')) {
            $conn->query('CREATE INDEX idx_inventory_item_id ON relief_goods (inventory_item_id)');
        }
    }
}

// Catalog of inventory items (normalized definition distinct from stock & relief goods usage)
function ensure_inventory_items_schema(mysqli $conn): void {
    $conn->query("CREATE TABLE IF NOT EXISTS inventory_items (
        id INT AUTO_INCREMENT PRIMARY KEY,
        item_name VARCHAR(150) NOT NULL,
        brand VARCHAR(100) NULL,
        variant VARCHAR(100) NULL,
        sku VARCHAR(64) NULL,
        goods_type ENUM('Food','Non-Food') NOT NULL DEFAULT 'Food',
        category VARCHAR(100) NULL,
        subcategory VARCHAR(100) NULL,
        unit VARCHAR(40) NULL,
        unit_size VARCHAR(50) NULL,
        price_per_unit DECIMAL(10,2) NOT NULL DEFAULT 0.00,
        active TINYINT(1) NOT NULL DEFAULT 1,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        INDEX idx_name (item_name),
        INDEX idx_sku_inv (sku)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");
}

// Simple app settings key-value store for feature flags
function ensure_app_settings_schema(mysqli $conn): void {
    $conn->query("CREATE TABLE IF NOT EXISTS app_settings (
        `key` VARCHAR(100) PRIMARY KEY,
        `value` VARCHAR(255) NULL,
        updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");
}

function app_setting_get(mysqli $conn, string $key): ?string {
    ensure_app_settings_schema($conn);
    $st = $conn->prepare('SELECT `value` FROM app_settings WHERE `key`=?');
    $st->bind_param('s', $key); $st->execute();
    $row = $st->get_result()->fetch_assoc();
    return $row['value'] ?? null;
}

function app_setting_set(mysqli $conn, string $key, ?string $value): void {
    ensure_app_settings_schema($conn);
    $st = $conn->prepare('INSERT INTO app_settings (`key`,`value`) VALUES (?,?) ON DUPLICATE KEY UPDATE `value`=VALUES(`value`)');
    $st->bind_param('ss', $key, $value); $st->execute();
}

// Initial migration helper: populate inventory_items from relief_goods if catalog empty
function migrate_relief_goods_to_inventory_items(mysqli $conn, bool $force = false): void {
    ensure_inventory_items_schema($conn);
    $res = $conn->query('SELECT COUNT(*) AS c FROM inventory_items');
    $count = (int)($res->fetch_assoc()['c'] ?? 0);
    // Guard against re-seeding after deletions unless forced
    $seeded = app_setting_get($conn, 'inventory_seeded') === '1';
    if (!$force && ($count > 0 || $seeded)) return;
    // Pull distinct relief_goods rows
    $cols = [];
    if ($r2 = $conn->query("SHOW COLUMNS FROM relief_goods")) {
        while($c = $r2->fetch_assoc()) { $cols[] = $c['Field']; }
    }
    $has = function(string $c) use ($cols) { return in_array($c,$cols,true); };
    $sql = 'SELECT id, item_name'
        . ($has('brand') ? ', brand' : ', NULL AS brand')
        . ($has('variant') ? ', variant' : ', NULL AS variant')
        . ($has('sku') ? ', sku' : ', NULL AS sku')
        . ($has('category') ? ', category' : ', NULL AS category')
        . ($has('subcategory') ? ', subcategory' : ', NULL AS subcategory')
        . ($has('unit') ? ', unit' : ', NULL AS unit')
        . ($has('unit_size') ? ', unit_size' : ', NULL AS unit_size')
        . ($has('price_per_unit') ? ', price_per_unit' : ', 0.00 AS price_per_unit')
        . ' FROM relief_goods';
    if ($rg = $conn->query($sql)) {
        while($row = $rg->fetch_assoc()) {
            $stmt = $conn->prepare('INSERT INTO inventory_items (item_name, brand, variant, sku, goods_type, category, subcategory, unit, unit_size, price_per_unit) VALUES (?,?,?,?,?,?,?,?,?,?)');
            $goodsType = (strtolower($row['category'] ?? '') === 'non-food') ? 'Non-Food' : 'Food';
            $stmt->bind_param(
                'sssssssssd',
                $row['item_name'],
                $row['brand'],
                $row['variant'],
                $row['sku'],
                $goodsType,
                $row['category'],
                $row['subcategory'],
                $row['unit'],
                $row['unit_size'],
                $row['price_per_unit']
            );
            try { $stmt->execute(); } catch (Throwable $e) { /* ignore duplicates */ }
        }
        // Mark as seeded unless forced seeding is meant to be repeatable
        if (!$force) { app_setting_set($conn, 'inventory_seeded', '1'); }
    }
}

function sync_inventory_master_for_item(mysqli $conn, int $item_id): void {
    ensure_inventory_master_schema($conn);
    // Pull current qty and price from relief_goods
    $qtyCol = get_goods_qty_col($conn);
    $st = $conn->prepare("SELECT `{$qtyCol}` AS qty, IFNULL(price_per_unit,0.00) AS price FROM relief_goods WHERE id = ?");
    $st->bind_param('i', $item_id);
    $st->execute();
    $res = $st->get_result();
    if (!$row = $res->fetch_assoc()) return;
    $qty = (int)($row['qty'] ?? 0);
    $price = (float)($row['price'] ?? 0.0);
    $total = round($qty * $price, 2);
    // Upsert into master
    $stmt = $conn->prepare('INSERT INTO inventory_master (relief_good_id, quantity_on_hand, average_unit_cost, total_value_cached) VALUES (?,?,?,?) ON DUPLICATE KEY UPDATE quantity_on_hand=VALUES(quantity_on_hand), average_unit_cost=VALUES(average_unit_cost), total_value_cached=VALUES(total_value_cached)');
    $stmt->bind_param('iidd', $item_id, $qty, $price, $total);
    $stmt->execute();
}

function sync_inventory_master_all(mysqli $conn): void {
    ensure_inventory_master_schema($conn);
    $qtyCol = get_goods_qty_col($conn);
    $sql = "SELECT id, `{$qtyCol}` AS qty, IFNULL(price_per_unit,0.00) AS price FROM relief_goods";
    if ($res = $conn->query($sql)) {
        while ($r = $res->fetch_assoc()) {
            $id = (int)$r['id']; $qty = (int)$r['qty']; $price = (float)$r['price'];
            $total = round($qty * $price, 2);
            $stmt = $conn->prepare('INSERT INTO inventory_master (relief_good_id, quantity_on_hand, average_unit_cost, total_value_cached) VALUES (?,?,?,?) ON DUPLICATE KEY UPDATE quantity_on_hand=VALUES(quantity_on_hand), average_unit_cost=VALUES(average_unit_cost), total_value_cached=VALUES(total_value_cached)');
            $stmt->bind_param('iidd', $id, $qty, $price, $total);
            $stmt->execute();
        }
    }
}

function ensure_inventory_transactions_table(mysqli $conn): void {
    $sql = "CREATE TABLE IF NOT EXISTS inventory_transactions (
        id INT AUTO_INCREMENT PRIMARY KEY,
        item_id INT NOT NULL,
        delta INT NOT NULL,
        reason VARCHAR(100) DEFAULT NULL,
        note TEXT DEFAULT NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_item_id (item_id),
        INDEX idx_created_at (created_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;";
    $conn->query($sql);
}

function ensure_inventory_transactions_schema(mysqli $conn): void {
    // Create base table if missing, then ensure expected columns and indexes exist
    ensure_inventory_transactions_table($conn);
    if (!column_exists($conn, 'inventory_transactions', 'delta')) {
        $conn->query('ALTER TABLE inventory_transactions ADD COLUMN delta INT NOT NULL DEFAULT 0 AFTER item_id');
    }
    if (!column_exists($conn, 'inventory_transactions', 'reason')) {
        $conn->query('ALTER TABLE inventory_transactions ADD COLUMN reason VARCHAR(100) NULL AFTER delta');
    }
    if (!column_exists($conn, 'inventory_transactions', 'note')) {
        $conn->query('ALTER TABLE inventory_transactions ADD COLUMN note TEXT NULL AFTER reason');
    }
    if (!column_exists($conn, 'inventory_transactions', 'created_at')) {
        $conn->query("ALTER TABLE inventory_transactions ADD COLUMN created_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP AFTER note");
    }
    if (!index_exists($conn, 'inventory_transactions', 'idx_item_id')) {
        $conn->query('CREATE INDEX idx_item_id ON inventory_transactions (item_id)');
    }
    if (!index_exists($conn, 'inventory_transactions', 'idx_created_at')) {
        $conn->query('CREATE INDEX idx_created_at ON inventory_transactions (created_at)');
    }
}

function log_inventory_transaction(mysqli $conn, int $item_id, int $delta, string $reason = '', string $note = ''): void {
    ensure_inventory_transactions_schema($conn);
    $stmt = $conn->prepare('INSERT INTO inventory_transactions (item_id, delta, reason, note) VALUES (?,?,?,?)');
    $stmt->bind_param('iiss', $item_id, $delta, $reason, $note);
    $stmt->execute();
}

function recompute_item_status(mysqli $conn, int $item_id): void {
    // Ensure override column exists to respect manual overrides
    ensure_relief_goods_override_column($conn);
    $qtyCol = get_goods_qty_col($conn);
    $sql = "SELECT `{$qtyCol}` AS qty, minimum_stock, status_override FROM relief_goods WHERE id = ?";
    $stmt = $conn->prepare($sql);
    $stmt->bind_param('i', $item_id);
    $stmt->execute();
    $res = $stmt->get_result();
    if ($row = $res->fetch_assoc()) {
        $qty = (int)$row['qty'];
        $min = (int)$row['minimum_stock'];
        $manual = $row['status_override'] ?? null;
        if ($manual === 'Available' || $manual === 'Low Stock' || $manual === 'Out of Stock') {
            $status = $manual;
        } else {
            $status = 'Available';
            if ($qty <= 0) $status = 'Out of Stock';
            elseif ($min > 0 && $qty < $min) $status = 'Low Stock';
        }
        $stmt2 = $conn->prepare('UPDATE relief_goods SET status = ? WHERE id = ?');
        $stmt2->bind_param('si', $status, $item_id);
        $stmt2->execute();
    }
}

function adjust_item_quantity(mysqli $conn, int $item_id, int $delta, string $reason = '', string $note = ''): bool {
    // Atomically adjust quantity and recompute status
    $conn->begin_transaction();
    try {
        $qtyCol = get_goods_qty_col($conn);
        $stmt = $conn->prepare("UPDATE relief_goods SET `{$qtyCol}` = `{$qtyCol}` + ? WHERE id = ?");
        $stmt->bind_param('ii', $delta, $item_id);
        $stmt->execute();
        log_inventory_transaction($conn, $item_id, $delta, $reason, $note);
        recompute_item_status($conn, $item_id);
        // Update inventory_master cached quantity and value (price as last known)
        $st2 = $conn->prepare("SELECT IFNULL(price_per_unit,0.00) AS price FROM relief_goods WHERE id = ?");
        $st2->bind_param('i', $item_id); $st2->execute(); $price = (float)($st2->get_result()->fetch_assoc()['price'] ?? 0.0);
        // Read new qty
        $st3 = $conn->prepare("SELECT `{$qtyCol}` AS qty FROM relief_goods WHERE id = ?");
        $st3->bind_param('i', $item_id); $st3->execute(); $qty = (int)($st3->get_result()->fetch_assoc()['qty'] ?? 0);
        $total = round($qty * $price, 2);
        ensure_inventory_master_schema($conn);
        $stmtUp = $conn->prepare('INSERT INTO inventory_master (relief_good_id, quantity_on_hand, average_unit_cost, total_value_cached) VALUES (?,?,?,?) ON DUPLICATE KEY UPDATE quantity_on_hand=VALUES(quantity_on_hand), total_value_cached=VALUES(total_value_cached)');
        $stmtUp->bind_param('iidd', $item_id, $qty, $price, $total);
        $stmtUp->execute();
        $conn->commit();
        return true;
    } catch (Throwable $e) {
        $conn->rollback();
        return false;
    }
}
