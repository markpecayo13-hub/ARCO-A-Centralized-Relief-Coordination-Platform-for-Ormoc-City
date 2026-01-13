<?php
require_once __DIR__ . '/../session.php';
require_once __DIR__ . '/../../dbconnect.php';
require_once __DIR__ . '/inventory.php';

/*
 * Distribution / Ration Planning Helpers
 */
function ensure_distribution_schema(mysqli $conn): void {
    // Events table
    $conn->query("CREATE TABLE IF NOT EXISTS distribution_events (
        id INT AUTO_INCREMENT PRIMARY KEY,
        event_date DATE NOT NULL,
        barangay_id INT NULL,
        families_target INT NOT NULL,
        mode ENUM('plan','actual') NOT NULL DEFAULT 'plan',
        notes TEXT NULL,
        created_by INT NOT NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_date (event_date)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");
    // Items table (snapshot of allocation plan)
    $conn->query("CREATE TABLE IF NOT EXISTS distribution_event_items (
        id INT AUTO_INCREMENT PRIMARY KEY,
        event_id INT NOT NULL,
        relief_good_id INT NOT NULL,
        ration_per_family DECIMAL(10,2) NOT NULL,
        total_needed DECIMAL(12,2) NOT NULL,
        total_allocated DECIMAL(12,2) NOT NULL,
        shortfall DECIMAL(12,2) NOT NULL,
        unit_snapshot VARCHAR(40) NULL,
        unit_size_snapshot VARCHAR(50) NULL,
        price_snapshot DECIMAL(10,2) NULL,
        packing_type_snapshot VARCHAR(30) NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_event (event_id),
        INDEX idx_good (relief_good_id),
        CONSTRAINT fk_dist_event FOREIGN KEY (event_id) REFERENCES distribution_events(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");
    // Optional ration standards table for configurable baseline
    $conn->query("CREATE TABLE IF NOT EXISTS ration_standards (
        id INT AUTO_INCREMENT PRIMARY KEY,
        relief_good_id INT NULL,
        label VARCHAR(150) NOT NULL,
        base_ration_per_family DECIMAL(10,2) NOT NULL,
        active TINYINT(1) NOT NULL DEFAULT 1,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_active (active),
        INDEX idx_label (label)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");
}

function get_default_ration_map(): array {
    // Fallback ration standards (per family) if no DB entries yet.
    return [
        'rice' => 2.0,          // kg
        'canned' => 3.0,       // pieces
        'noodles' => 5.0,      // packs
        'water' => 4.0,        // liters
    ];
}

function load_ration_standards(mysqli $conn): array {
    ensure_distribution_schema($conn);
    $map = [];
    if ($res = $conn->query("SELECT label, base_ration_per_family FROM ration_standards WHERE active=1")) {
        while ($row = $res->fetch_assoc()) {
            $key = strtolower(trim($row['label']));
            if ($key !== '') { $map[$key] = (float)$row['base_ration_per_family']; }
        }
    }
    if (!$map) { $map = get_default_ration_map(); }
    return $map;
}

function normalize_item_key(array $good): string {
    $name = strtolower($good['item_name'] ?? '');
    if (strpos($name,'rice') !== false) return 'rice';
    if (strpos($name,'noodle') !== false) return 'noodles';
    if (strpos($name,'water') !== false) return 'water';
    if (strpos($name,'canned') !== false || strpos($name,'can') !== false) return 'canned';
    return $name; // fallback raw name
}

// Decide base measure from unit_size first (kg/g/L/ml), falling back to unit label.
// Returns [base: 'mass'|'volume'|'count', multiplier: float, friendly: 'kg'|'L'|'pcs'] where
// multiplier is base-units per inventory unit: grams for mass, ml for volume, 1 for count.
function infer_base_type_and_multiplier(?string $unit, ?string $unitSizeRaw): array {
    $unit = strtolower(trim((string)$unit));
    $unitSizeRaw = trim((string)$unitSizeRaw);
    $base = 'count';
    $multiplier = 1.0; // base units per inventory unit
    $friendly = 'pcs';
    if (preg_match('/^(\d+(?:\.\d+)?)\s*(kg|g|l|ml)$/i', $unitSizeRaw, $m)) {
        $num = (float)$m[1];
        $u = strtolower($m[2]);
        if ($u === 'kg' || $u === 'g') {
            $base = 'mass';
            $multiplier = ($u === 'kg') ? $num * 1000.0 : $num; // grams per unit
            $friendly = 'kg';
        } elseif ($u === 'l' || $u === 'ml') {
            $base = 'volume';
            $multiplier = ($u === 'l') ? $num * 1000.0 : $num; // ml per unit
            $friendly = 'L';
        }
        return [$base, $multiplier, $friendly];
    }
    // Fall back to unit label if unit_size absent
    if (strpos($unit,'kg') !== false || strpos($unit,'g') !== false) {
        $base = 'mass'; $multiplier = (strpos($unit,'kg')!==false) ? 1000.0 : 1.0; $friendly = 'kg';
    } elseif (strpos($unit,'l') !== false || strpos($unit,'ml') !== false) {
        $base = 'volume'; $multiplier = (strpos($unit,'l')!==false && strpos($unit,'ml')===false) ? 1000.0 : 1.0; $friendly = 'L';
    } else {
        $base = 'count'; $multiplier = 1.0; $friendly = 'pcs';
    }
    return [$base, $multiplier, $friendly];
}

// Aggregate available stock by normalized key, returned in friendly units.
// Example: ['rice' => ['value' => 250.5, 'unit' => 'kg'], 'water' => ['value' => 1200, 'unit' => 'L']]
function get_available_stock_summary(mysqli $conn): array {
    $goods = [];
    $sql = "SELECT item_name, quantity, unit, unit_size FROM relief_goods";
    if ($res = $conn->query($sql)) { while($r=$res->fetch_assoc()) $goods[]=$r; }
    $sum = [];
    foreach ($goods as $g) {
        $key = normalize_item_key($g);
        [$baseType, $multiplier, $friendlyUnit] = infer_base_type_and_multiplier($g['unit'] ?? '', $g['unit_size'] ?? '');
        $availableBase = ((float)($g['quantity'] ?? 0)) * $multiplier; // grams / ml / count
        $friendly = 0.0;
        if ($baseType==='mass' || $baseType==='volume') { $friendly = $availableBase / 1000.0; }
        else { $friendly = $availableBase; }

        if (!isset($sum[$key])) { $sum[$key] = ['value'=>0.0,'unit'=>$friendlyUnit]; }
        // If mixed units show up for same key, prefer kg/L over pcs
        if ($sum[$key]['unit'] !== $friendlyUnit) {
            $pref = ['kg'=>3,'L'=>3,'pcs'=>1];
            $curr = $pref[$sum[$key]['unit']] ?? 0; $new = $pref[$friendlyUnit] ?? 0;
            if ($new > $curr) { $sum[$key]['unit'] = $friendlyUnit; }
        }
        $sum[$key]['value'] += $friendly;
    }
    return $sum;
}

// Generate ration overrides scaled down by inventory availability (per family) if insufficient.
function generate_inventory_scaled_overrides(mysqli $conn, int $families, array $baseRationMap): array {
    if ($families <= 0) return [];
    $goods = [];
    $sql = "SELECT id, item_name, quantity, unit, unit_size FROM relief_goods";
    if ($res = $conn->query($sql)) { while($r=$res->fetch_assoc()) $goods[]=$r; }
    $availableByKey = [];
    foreach ($goods as $g) {
        $key = normalize_item_key($g);
        if (!isset($baseRationMap[$key])) continue; // only aggregate those with baseline ration
        [$baseType, $multiplier] = infer_base_type_and_multiplier($g['unit'] ?? '', $g['unit_size'] ?? '');
        $availableBase = ((float)($g['quantity'] ?? 0)) * $multiplier; // grams / ml / count
        $friendly = ($baseType==='mass' || $baseType==='volume') ? ($availableBase/1000.0) : $availableBase;
        $availableByKey[$key] = ($availableByKey[$key] ?? 0) + $friendly;
    }
    $overrides = [];
    foreach ($baseRationMap as $k=>$base) {
        if (!isset($availableByKey[$k])) continue;
        $maxPerFamily = $availableByKey[$k] / $families; // in same friendly unit scale as baseline
        if ($maxPerFamily < $base) {
            $overrides[$k] = round($maxPerFamily,2);
        }
    }
    return $overrides;
}

function compute_distribution_plan(mysqli $conn, int $families, array $overrides = [], array $itemRations = [], bool $autoScaleInventory = false): array {
    if ($families <= 0) return ['ok'=>false,'error'=>'Families must be > 0'];
    ensure_relief_goods_enhanced_schema($conn);
    ensure_relief_goods_packing_schema($conn);
    ensure_relief_goods_classification_schema($conn);
    ensure_distribution_schema($conn);

    $rationMap = load_ration_standards($conn);
    // Auto-scale (inventory based) BEFORE applying manual overrides so manual wins.
    if ($autoScaleInventory) {
        $scaled = generate_inventory_scaled_overrides($conn, $families, $rationMap);
        foreach ($scaled as $k=>$v) { $rationMap[$k] = $v; }
    }
    // Apply explicit overrides (key => new ration value)
    foreach ($overrides as $k=>$v) {
        $kv = strtolower(trim($k));
        $val = (float)$v;
        if ($kv !== '' && $val >= 0) { $rationMap[$kv] = $val; }
    }

    // Load goods and preprocess units
    $goods = [];
    $sql = "SELECT id, item_name, category, inv_category, inv_subcategory, quantity, unit, unit_size, price_per_unit, packing_type FROM relief_goods ORDER BY item_name";
    if ($res = $conn->query($sql)) {
        while($r = $res->fetch_assoc()) { $goods[] = $r; }
    }

    // Group goods by normalized key for proportional allocation
    $groups = [];
    foreach ($goods as $g) {
        $key = normalize_item_key($g);
        [$baseType, $multiplier, $friendlyUnit] = infer_base_type_and_multiplier($g['unit'] ?? '', $g['unit_size'] ?? '');
        $availableBase = ((float)($g['quantity'] ?? 0)) * $multiplier; // grams / ml / count
        $groups[$key]['items'][] = [
            'g' => $g,
            'gid' => (int)$g['id'],
            'baseType' => $baseType,
            'multiplier' => $multiplier,
            'friendlyUnit' => $friendlyUnit,
            'availableBase' => $availableBase
        ];
        $groups[$key]['availableBaseSum'] = ($groups[$key]['availableBaseSum'] ?? 0.0) + $availableBase;
    }

    // Helper to convert ration per family (friendly) to base units by type
    $keyBaseTypeMap = [ 'rice' => 'mass', 'water' => 'volume', 'noodles' => 'count', 'canned' => 'count' ];

    $rows = [];
    $packSuggestions = [];
    foreach ($groups as $key => $grp) {
        $items = $grp['items'] ?? [];
        if (!$items) continue;
        $groupRationPerFamily = $rationMap[$key] ?? null; // friendly units per family
        // Split explicit per-item ration overrides from group-distributed items
        $explicitItems = [];
        $groupItems = [];
        foreach ($items as $it) {
            if (isset($itemRations[$it['gid']])) $explicitItems[] = $it; else $groupItems[] = $it;
        }
        // First: handle groupItems proportionally if ration exists
        if ($groupRationPerFamily !== null && $groupItems) {
            // Determine base type for the group
            $baseType = $keyBaseTypeMap[$key] ?? null;
            if ($baseType === null) {
                // Infer by majority among items
                $counts = ['mass'=>0,'volume'=>0,'count'=>0];
                foreach ($groupItems as $it) { $counts[$it['baseType']]++; }
                arsort($counts); $baseType = array_key_first($counts);
            }
            // Convert ration per family to base units
            $rationBasePerFamily = $groupRationPerFamily;
            if ($baseType === 'mass' || $baseType === 'volume') { $rationBasePerFamily = $groupRationPerFamily * 1000.0; }
            // Compute group totals in base
            $totalNeededBaseGroup = $rationBasePerFamily * $families;
            $availableBaseGroup = array_sum(array_map(fn($it)=>$it['availableBase'], $groupItems));
            $allocatedBaseGroup = min($availableBaseGroup, $totalNeededBaseGroup);
            // Distribute proportionally by availableBase share (fallback equal split if no stock)
            $shares = [];
            if ($availableBaseGroup > 0) {
                foreach ($groupItems as $it) { $shares[$it['gid']] = ($it['availableBase'] / $availableBaseGroup); }
            } else {
                $equal = 1.0 / max(1,count($groupItems)); foreach ($groupItems as $it) { $shares[$it['gid']] = $equal; }
            }
            foreach ($groupItems as $it) {
                $g = $it['g']; $gid = $it['gid']; $mult = $it['multiplier']; $availBase = $it['availableBase']; $friendlyUnit = $it['friendlyUnit'];
                $share = $shares[$gid] ?? 0.0;
                $neededBase = $totalNeededBaseGroup * $share;
                $allocatedBase = min($availBase, $allocatedBaseGroup * $share);
                $shortfallBase = max(0.0, $neededBase - $allocatedBase);
                $neededUnits = ($mult>0? $neededBase/$mult : 0.0);
                $allocatedUnits = ($mult>0? $allocatedBase/$mult : 0.0);
                $shortfallUnits = ($mult>0? $shortfallBase/$mult : 0.0);
                $remainingUnits = max(0.0, ((float)($g['quantity'] ?? 0)) - $allocatedUnits);
                $costPerUnit = (float)($g['price_per_unit'] ?? 0.0);
                $allocatedCost = $allocatedUnits * $costPerUnit;
                $neededFriendly = ($it['baseType']==='mass' || $it['baseType']==='volume') ? ($neededBase/1000.0) : $neededBase;
                $allocatedFriendly = ($it['baseType']==='mass' || $it['baseType']==='volume') ? ($allocatedBase/1000.0) : $allocatedBase;
                $shortfallFriendly = ($it['baseType']==='mass' || $it['baseType']==='volume') ? ($shortfallBase/1000.0) : $shortfallBase;
                $rows[] = [
                    'relief_good_id' => $gid,
                    'item_name' => $g['item_name'],
                    'inv_category' => $g['inv_category'],
                    'inv_subcategory' => $g['inv_subcategory'],
                    'packing_type' => $g['packing_type'],
                    'unit' => $g['unit'],
                    'unit_size' => $g['unit_size'],
                    'ration_per_family' => (float)$groupRationPerFamily,
                    'families_target' => $families,
                    'needed_units' => round($neededUnits,2),
                    'available_units' => round(((float)($g['quantity'] ?? 0)),2),
                    'allocated_units' => round($allocatedUnits,2),
                    'shortfall_units' => round($shortfallUnits,2),
                    'remaining_units' => round($remainingUnits,2),
                    'price_per_unit' => $costPerUnit,
                    'allocated_cost' => round($allocatedCost,2),
                    'friendly_unit' => $friendlyUnit,
                    'needed_total' => round($neededFriendly,2),
                    'allocated_total' => round($allocatedFriendly,2),
                    'shortfall_total' => round($shortfallFriendly,2),
                ];
            }
        }
        // Second: handle explicit per-item ration rows (independent of group proportion)
        foreach ($explicitItems as $it) {
            $g = $it['g']; $gid = $it['gid']; $mult = $it['multiplier']; $availBase = $it['availableBase']; $baseType = $it['baseType']; $friendlyUnit = $it['friendlyUnit'];
            $rationPerFamily = (float)$itemRations[$gid];
            $rationBase = ($baseType==='mass' || $baseType==='volume') ? ($rationPerFamily * 1000.0) : $rationPerFamily;
            $totalNeededBase = $rationBase * $families;
            $allocatedBase = min($availBase, $totalNeededBase);
            $shortfallBase = max(0.0, $totalNeededBase - $availBase);
            $neededUnits = ($mult>0? $totalNeededBase/$mult : 0.0);
            $allocatedUnits = ($mult>0? $allocatedBase/$mult : 0.0);
            $shortfallUnits = ($mult>0? $shortfallBase/$mult : 0.0);
            $remainingUnits = max(0.0, ((float)($g['quantity'] ?? 0)) - $allocatedUnits);
            $costPerUnit = (float)($g['price_per_unit'] ?? 0.0);
            $allocatedCost = $allocatedUnits * $costPerUnit;
            $neededFriendly = ($baseType==='mass' || $baseType==='volume') ? ($totalNeededBase/1000.0) : $totalNeededBase;
            $allocatedFriendly = ($baseType==='mass' || $baseType==='volume') ? ($allocatedBase/1000.0) : $allocatedBase;
            $shortfallFriendly = ($baseType==='mass' || $baseType==='volume') ? ($shortfallBase/1000.0) : $shortfallBase;
            $rows[] = [
                'relief_good_id' => $gid,
                'item_name' => $g['item_name'],
                'inv_category' => $g['inv_category'],
                'inv_subcategory' => $g['inv_subcategory'],
                'packing_type' => $g['packing_type'],
                'unit' => $g['unit'],
                'unit_size' => $g['unit_size'],
                'ration_per_family' => (float)$rationPerFamily,
                'families_target' => $families,
                'needed_units' => round($neededUnits,2),
                'available_units' => round(((float)($g['quantity'] ?? 0)),2),
                'allocated_units' => round($allocatedUnits,2),
                'shortfall_units' => round($shortfallUnits,2),
                'remaining_units' => round($remainingUnits,2),
                'price_per_unit' => $costPerUnit,
                'allocated_cost' => round($allocatedCost,2),
                'friendly_unit' => $friendlyUnit,
                'needed_total' => round($neededFriendly,2),
                'allocated_total' => round($allocatedFriendly,2),
                'shortfall_total' => round($shortfallFriendly,2),
            ];
        }
    }

    if ($conn->query("SHOW TABLES LIKE 'relief_pack_components'") && $conn->query("SHOW TABLES LIKE 'relief_packs'")) {
        $packSql = "SELECT rp.id AS pack_id, rp.pack_name, rpc.item_id, rpc.quantity, rp.pack_type FROM relief_packs rp JOIN relief_pack_components rpc ON rpc.pack_id = rp.id";
        $packRows = [];
        if ($pr = $conn->query($packSql)) { while($r=$pr->fetch_assoc()) $packRows[]=$r; }
        $packsGrouped = [];
        foreach ($packRows as $pr) { $packsGrouped[$pr['pack_id']]['name']=$pr['pack_name']; $packsGrouped[$pr['pack_id']]['type']=$pr['pack_type']; $packsGrouped[$pr['pack_id']]['components'][]=$pr; }
        foreach ($packsGrouped as $pid=>$pack) {
            $componentLimits = [];
            foreach ($pack['components'] as $cmp) {
                $rowMatch = null;
                foreach ($rows as $r) { if ($r['relief_good_id'] === (int)$cmp['item_id']) { $rowMatch = $r; break; } }
                if (!$rowMatch) continue;
                $perFamilyNeed = (float)$rowMatch['ration_per_family'];
                if ($perFamilyNeed <= 0) continue;
                $unitsPerPack = (int)$cmp['quantity'];
                $familiesPerPackForItem = $unitsPerPack / $perFamilyNeed;
                if ($familiesPerPackForItem <= 0) continue;
                $availableUnits = (float)$rowMatch['available_units'];
                $maxPacksByStock = floor($availableUnits / $unitsPerPack);
                $componentLimits[] = [
                    'item_id' => (int)$cmp['item_id'],
                    'families_per_pack' => $familiesPerPackForItem,
                    'max_packs_stock' => $maxPacksByStock
                ];
            }
            if (!$componentLimits) continue;
            $familiesPerPack = min(array_map(fn($c)=>$c['families_per_pack'], $componentLimits));
            if ($familiesPerPack <= 0) continue;
            $packsNeeded = ceil($families / $familiesPerPack);
            $maxPacksStock = min(array_map(fn($c)=>$c['max_packs_stock'], $componentLimits));
            $packsAllocable = min($packsNeeded, $maxPacksStock);
            $coverageFamilies = $packsAllocable * $familiesPerPack;
            $coveragePct = $families > 0 ? min(100.0, ($coverageFamilies / $families)*100.0) : 0.0;
            if ($packsAllocable > 0) {
                $packSuggestions[] = [
                    'pack_id' => (int)$pid,
                    'pack_name' => $pack['name'],
                    'pack_type' => $pack['type'],
                    'families_per_pack' => round($familiesPerPack,2),
                    'packs_needed' => (int)$packsNeeded,
                    'packs_allocable' => (int)$packsAllocable,
                    'families_covered' => (int)floor($coverageFamilies),
                    'coverage_pct' => round($coveragePct,2)
                ];
            }
        }
    }
    $totalCost = array_sum(array_map(fn($r)=>$r['allocated_cost'], $rows));
    $coveragePct = 0.0;
    $neededSum = array_sum(array_map(fn($r)=>$r['needed_units'], $rows));
    $allocSum = array_sum(array_map(fn($r)=>$r['allocated_units'], $rows));
    if ($neededSum > 0) $coveragePct = ($allocSum / $neededSum) * 100.0;

    return [
        'ok' => true,
        'families' => $families,
        'rows' => $rows,
        'pack_suggestions' => $packSuggestions,
        'total_cost' => round($totalCost,2),
        'coverage_pct' => round($coveragePct,2),
        'needed_units_total' => round($neededSum,2),
        'allocated_units_total' => round($allocSum,2),
        'auto_scaled' => $autoScaleInventory
    ];
}

?>