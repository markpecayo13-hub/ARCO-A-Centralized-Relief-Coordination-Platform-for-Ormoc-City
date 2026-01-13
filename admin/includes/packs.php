<?php
// Shared helpers for pack inventory across central and centers
require_once __DIR__ . '/../session.php';
require_once __DIR__ . '/../../dbconnect.php';
require_once __DIR__ . '/inventory.php';

function ensure_pack_tables(mysqli $conn): void {
    // Per-center pack inventory
    $conn->query("CREATE TABLE IF NOT EXISTS pack_center_inventory (
        id INT AUTO_INCREMENT PRIMARY KEY,
        center_id INT NOT NULL,
        pack_id INT NOT NULL,
        quantity INT NOT NULL DEFAULT 0,
        UNIQUE KEY uq_center_pack (center_id, pack_id),
        INDEX idx_center (center_id),
        INDEX idx_pack (pack_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");

    // Pack transactions (central or center-level)
    $conn->query("CREATE TABLE IF NOT EXISTS pack_transactions (
        id INT AUTO_INCREMENT PRIMARY KEY,
        pack_id INT NOT NULL,
        center_id INT DEFAULT NULL, -- NULL means central warehouse
        delta INT NOT NULL,
        reason VARCHAR(50) DEFAULT NULL,
        note TEXT DEFAULT NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_pack (pack_id),
        INDEX idx_center (center_id),
        INDEX idx_created_at (created_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");

    // Ensure cost snapshot column exists for valuation
    if (!column_exists($conn, 'pack_transactions', 'cost_snapshot')) {
        $conn->query("ALTER TABLE pack_transactions ADD COLUMN cost_snapshot DECIMAL(12,2) NOT NULL DEFAULT 0.00 AFTER delta");
    }
}

function ensure_pack_cost_schema(mysqli $conn): void {
    // Add costing-related columns on relief_packs
    if (!column_exists($conn, 'relief_packs', 'last_unit_cost_snapshot')) {
        $conn->query("ALTER TABLE relief_packs ADD COLUMN last_unit_cost_snapshot DECIMAL(12,2) NOT NULL DEFAULT 0.00 AFTER quantity_available");
    }
    if (!column_exists($conn, 'relief_packs', 'last_assembled_at')) {
        $conn->query("ALTER TABLE relief_packs ADD COLUMN last_assembled_at DATETIME NULL AFTER last_unit_cost_snapshot");
    }
    if (!column_exists($conn, 'relief_packs', 'total_value_cached')) {
        $conn->query("ALTER TABLE relief_packs ADD COLUMN total_value_cached DECIMAL(14,2) NOT NULL DEFAULT 0.00 AFTER status");
    }
}

function log_pack_tx(mysqli $conn, int $pack_id, ?int $center_id, int $delta, string $reason = '', string $note = '', ?float $cost_snapshot = null): void {
    ensure_pack_tables($conn);
    // Default cost snapshot to 0.00 if null
    $cost = $cost_snapshot !== null ? $cost_snapshot : 0.00;
    $stmt = $conn->prepare('INSERT INTO pack_transactions (pack_id, center_id, delta, cost_snapshot, reason, note) VALUES (?,?,?,?,?,?)');
    $cid = $center_id; // null allowed
    $stmt->bind_param('iiidss', $pack_id, $cid, $delta, $cost, $reason, $note);
    $stmt->execute();
}

function adjust_central_pack(mysqli $conn, int $pack_id, int $delta, string $reason = '', string $note = ''): bool {
    $conn->begin_transaction();
    try {
        ensure_pack_cost_schema($conn);
        $st = $conn->prepare('UPDATE relief_packs SET quantity_available = GREATEST(quantity_available + ?, 0) WHERE id = ?');
        $st->bind_param('ii', $delta, $pack_id);
        $st->execute();
        // Update status based on availability
        $conn->query("UPDATE relief_packs SET status = IF(quantity_available > 0, 'Available', 'Out of Stock') WHERE id = " . (int)$pack_id);
        // Update total value cached using last unit cost
        $r = $conn->query('SELECT quantity_available, last_unit_cost_snapshot FROM relief_packs WHERE id='.(int)$pack_id)->fetch_assoc();
        $qty = (int)($r['quantity_available'] ?? 0); $u = (float)($r['last_unit_cost_snapshot'] ?? 0.0);
        $tot = round($qty * $u, 2);
        $conn->query('UPDATE relief_packs SET total_value_cached = '.sprintf('%.2f', $tot).' WHERE id='.(int)$pack_id);
        log_pack_tx($conn, $pack_id, null, $delta, $reason, $note, $u);
        $conn->commit();
        return true;
    } catch (Throwable $e) {
        $conn->rollback();
        return false;
    }
}

function adjust_center_pack(mysqli $conn, int $center_id, int $pack_id, int $delta, string $reason = '', string $note = ''): bool {
    ensure_pack_tables($conn);
    $conn->begin_transaction();
    try {
        // Upsert inventory row
        $st = $conn->prepare('INSERT INTO pack_center_inventory (center_id, pack_id, quantity) VALUES (?,?,GREATEST(?,0)) ON DUPLICATE KEY UPDATE quantity = GREATEST(quantity + VALUES(quantity), 0)');
        $st->bind_param('iii', $center_id, $pack_id, $delta);
        $st->execute();
        // Log with current unit cost snapshot for this pack (from central definition)
        $u = 0.0; if ($res = $conn->query('SELECT last_unit_cost_snapshot FROM relief_packs WHERE id='.(int)$pack_id)) { $u = (float)($res->fetch_assoc()['last_unit_cost_snapshot'] ?? 0.0); }
        log_pack_tx($conn, $pack_id, $center_id, $delta, $reason, $note, $u);
        $conn->commit();
        return true;
    } catch (Throwable $e) {
        $conn->rollback();
        return false;
    }
}

function dispatch_packs_to_center(mysqli $conn, int $pack_id, int $center_id, int $qty, string $byUser, string $note = ''): bool {
    if ($qty <= 0) return false;
    ensure_pack_tables($conn);
    $conn->begin_transaction();
    try {
        ensure_pack_cost_schema($conn);
        // Check available
        $st = $conn->prepare('SELECT quantity_available FROM relief_packs WHERE id = ? FOR UPDATE');
        $st->bind_param('i', $pack_id);
        $st->execute();
        $av = (int)($st->get_result()->fetch_assoc()['quantity_available'] ?? 0);
        if ($av < $qty) { throw new Exception('Insufficient central stock'); }
        // Decrement central
        $st2 = $conn->prepare('UPDATE relief_packs SET quantity_available = quantity_available - ? WHERE id = ?');
        $st2->bind_param('ii', $qty, $pack_id);
        $st2->execute();
        $conn->query("UPDATE relief_packs SET status = IF(quantity_available > 0, 'Available', 'Out of Stock') WHERE id = " . (int)$pack_id);
        // Update total value cache
        $r = $conn->query('SELECT quantity_available, last_unit_cost_snapshot FROM relief_packs WHERE id='.(int)$pack_id)->fetch_assoc();
        $qtyNow = (int)($r['quantity_available'] ?? 0); $u = (float)($r['last_unit_cost_snapshot'] ?? 0.0);
        $conn->query('UPDATE relief_packs SET total_value_cached = '.sprintf('%.2f', round($qtyNow * $u, 2)).' WHERE id='.(int)$pack_id);
        log_pack_tx($conn, $pack_id, null, -$qty, 'dispatch', 'Dispatched by '.$byUser.'. '.$note, $u);
        // Increment center
        $st3 = $conn->prepare('INSERT INTO pack_center_inventory (center_id, pack_id, quantity) VALUES (?,?,?) ON DUPLICATE KEY UPDATE quantity = quantity + VALUES(quantity)');
        $st3->bind_param('iii', $center_id, $pack_id, $qty);
        $st3->execute();
        log_pack_tx($conn, $pack_id, $center_id, +$qty, 'dispatch_in', 'Received at center by '.$byUser.'. '.$note, $u);
        $conn->commit();
        return true;
    } catch (Throwable $e) {
        $conn->rollback();
        return false;
    }
}

function return_packs_to_central(mysqli $conn, int $center_id, int $pack_id, int $qty, string $byUser, string $note = ''): bool {
    if ($qty <= 0) return false;
    ensure_pack_tables($conn);
    $conn->begin_transaction();
    try {
        ensure_pack_cost_schema($conn);
        // Check center stock
        $st = $conn->prepare('SELECT quantity FROM pack_center_inventory WHERE center_id = ? AND pack_id = ? FOR UPDATE');
        $st->bind_param('ii', $center_id, $pack_id);
        $st->execute();
        $row = $st->get_result()->fetch_assoc();
        $have = (int)($row['quantity'] ?? 0);
        if ($have < $qty) { throw new Exception('Insufficient center stock'); }
        // Decrement center
        $st2 = $conn->prepare('UPDATE pack_center_inventory SET quantity = quantity - ? WHERE center_id = ? AND pack_id = ?');
        $st2->bind_param('iii', $qty, $center_id, $pack_id);
        $st2->execute();
        // Use current unit cost snapshot for logging
        $u = 0.0; if ($res = $conn->query('SELECT last_unit_cost_snapshot FROM relief_packs WHERE id='.(int)$pack_id)) { $u = (float)($res->fetch_assoc()['last_unit_cost_snapshot'] ?? 0.0); }
        log_pack_tx($conn, $pack_id, $center_id, -$qty, 'return_out', 'Returned to central by '.$byUser.'. '.$note, $u);
        // Increment central
        $st3 = $conn->prepare('UPDATE relief_packs SET quantity_available = quantity_available + ? WHERE id = ?');
        $st3->bind_param('ii', $qty, $pack_id);
        $st3->execute();
        $conn->query("UPDATE relief_packs SET status = IF(quantity_available > 0, 'Available', 'Out of Stock') WHERE id = " . (int)$pack_id);
        // Update total value cached
        $r = $conn->query('SELECT quantity_available, last_unit_cost_snapshot FROM relief_packs WHERE id='.(int)$pack_id)->fetch_assoc();
        $qtyNow = (int)($r['quantity_available'] ?? 0); $u2 = (float)($r['last_unit_cost_snapshot'] ?? 0.0);
        $conn->query('UPDATE relief_packs SET total_value_cached = '.sprintf('%.2f', round($qtyNow * $u2, 2)).' WHERE id='.(int)$pack_id);
        log_pack_tx($conn, $pack_id, null, +$qty, 'return_in', 'Returned from center by '.$byUser.'. '.$note, $u2);
        $conn->commit();
        return true;
    } catch (Throwable $e) {
        $conn->rollback();
        return false;
    }
}

?>