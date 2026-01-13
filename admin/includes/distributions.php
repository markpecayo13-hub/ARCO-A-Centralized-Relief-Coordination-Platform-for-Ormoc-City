<?php
// Helpers for distributions of relief packs from centers to beneficiaries
require_once __DIR__ . '/../session.php';
require_once __DIR__ . '/../../dbconnect.php';
require_once __DIR__ . '/packs.php';

function ensure_distributions_schema(mysqli $conn): void {
    // Base table for distributions
    $conn->query("CREATE TABLE IF NOT EXISTS distributions (
        id INT AUTO_INCREMENT PRIMARY KEY,
        center_id INT NOT NULL,
        pack_id INT NOT NULL,
        quantity INT NOT NULL,
        status ENUM('Pending','Distributed','Cancelled') NOT NULL DEFAULT 'Distributed',
        barangay VARCHAR(100) NULL,
        resident_id INT NULL,
        notes TEXT NULL,
        unit_cost_snapshot DECIMAL(12,2) NOT NULL DEFAULT 0.00,
        distributed_value DECIMAL(14,2) NOT NULL DEFAULT 0.00,
        created_by VARCHAR(64) NOT NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        INDEX idx_center (center_id),
        INDEX idx_pack (pack_id),
        INDEX idx_status (status),
        INDEX idx_created (created_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");

    // Backward-compatible schema upgrades
    if (!function_exists('column_exists')) {
        require_once __DIR__ . '/inventory.php';
    }
    if (function_exists('column_exists')) {
        if (!column_exists($conn, 'distributions', 'unit_cost_snapshot')) {
            $conn->query("ALTER TABLE distributions ADD COLUMN unit_cost_snapshot DECIMAL(12,2) NOT NULL DEFAULT 0.00 AFTER notes");
        }
        if (!column_exists($conn, 'distributions', 'distributed_value')) {
            $conn->query("ALTER TABLE distributions ADD COLUMN distributed_value DECIMAL(14,2) NOT NULL DEFAULT 0.00 AFTER unit_cost_snapshot");
        }
    }
}

// Create a distribution and deduct from the center inventory atomically
function create_distribution(mysqli $conn, int $center_id, int $pack_id, int $qty, string $created_by, string $notes = '', ?string $barangay = null, ?int $resident_id = null, string $status = 'Distributed'): bool {
    if ($qty <= 0) return false;
    ensure_pack_tables($conn);
    ensure_pack_cost_schema($conn);
    ensure_distributions_schema($conn);
    $conn->begin_transaction();
    try {
        // Check available center stock for the pack
        $st = $conn->prepare('SELECT quantity FROM pack_center_inventory WHERE center_id=? AND pack_id=? FOR UPDATE');
        $st->bind_param('ii', $center_id, $pack_id);
        $st->execute();
        $row = $st->get_result()->fetch_assoc();
        $have = (int)($row['quantity'] ?? 0);
        if ($have < $qty) { throw new Exception('Insufficient center stock'); }

    // Deduct from center inventory
        $st2 = $conn->prepare('UPDATE pack_center_inventory SET quantity = quantity - ? WHERE center_id = ? AND pack_id = ?');
        $st2->bind_param('iii', $qty, $center_id, $pack_id);
        $st2->execute();
    // Log pack transaction for audit with current unit cost snapshot
    $u = 0.0; if ($resU = $conn->query('SELECT last_unit_cost_snapshot FROM relief_packs WHERE id='.(int)$pack_id)) { $u = (float)($resU->fetch_assoc()['last_unit_cost_snapshot'] ?? 0.0); }
    log_pack_tx($conn, $pack_id, $center_id, -$qty, 'distribution', 'Distributed by '.$created_by.'. '.$notes, $u);

        // Insert distribution record
        $stmt = $conn->prepare('INSERT INTO distributions (center_id, pack_id, quantity, status, barangay, resident_id, notes, unit_cost_snapshot, distributed_value, created_by) VALUES (?,?,?,?,?,?,?,?,?,?)');
        // resident_id may be null; use i or null value binding with types
        // Workaround: bind as string/int with null handling
        $rid = $resident_id ?: null;
        $distVal = round($qty * $u, 2);
        $stmt->bind_param('iiissisdss', $center_id, $pack_id, $qty, $status, $barangay, $rid, $notes, $u, $distVal, $created_by);
        $stmt->execute();

        $conn->commit();
        return true;
    } catch (Throwable $e) {
        $conn->rollback();
        return false;
    }
}

// Optionally cancel and restock
function cancel_distribution(mysqli $conn, int $distribution_id, string $byUser, bool $restock = true): bool {
    ensure_distributions_schema($conn);
    ensure_pack_tables($conn);
    ensure_pack_cost_schema($conn);
    $conn->begin_transaction();
    try {
        $st = $conn->prepare('SELECT id, center_id, pack_id, quantity, status FROM distributions WHERE id=? FOR UPDATE');
        $st->bind_param('i', $distribution_id);
        $st->execute();
        $dist = $st->get_result()->fetch_assoc();
        if (!$dist) throw new Exception('Distribution not found');
        if ($dist['status'] === 'Cancelled') { $conn->commit(); return true; }

        // Update status
        $st2 = $conn->prepare("UPDATE distributions SET status='Cancelled' WHERE id=?");
        $st2->bind_param('i', $distribution_id);
        $st2->execute();

        // Restock center inventory if requested
        if ($restock) {
            $center_id = (int)$dist['center_id'];
            $pack_id = (int)$dist['pack_id'];
            $qty = (int)$dist['quantity'];
            $st3 = $conn->prepare('UPDATE pack_center_inventory SET quantity = quantity + ? WHERE center_id = ? AND pack_id = ?');
            $st3->bind_param('iii', $qty, $center_id, $pack_id);
            $st3->execute();
            $u = 0.0; if ($resU = $conn->query('SELECT last_unit_cost_snapshot FROM relief_packs WHERE id='.(int)$pack_id)) { $u = (float)($resU->fetch_assoc()['last_unit_cost_snapshot'] ?? 0.0); }
            log_pack_tx($conn, $pack_id, $center_id, +$qty, 'distribution_cancel', 'Cancelled by '.$byUser, $u);
        }

        $conn->commit();
        return true;
    } catch (Throwable $e) {
        $conn->rollback();
        return false;
    }
}

?>
