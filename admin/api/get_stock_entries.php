<?php
require_once __DIR__ . '/../session.php';
admin_require_login();
require_once __DIR__ . '/../../dbconnect.php';
require_once __DIR__ . '/../includes/inventory.php';

header('Content-Type: application/json');

try {
    $inventoryItemId = (int)($_GET['inventory_item_id'] ?? 0);
    if ($inventoryItemId <= 0) {
        http_response_code(400);
        echo json_encode(['ok' => false, 'error' => 'Invalid inventory item id']);
        exit;
    }

        // Build dynamic qty column and optional fields
        $qtyCol = get_goods_qty_col($conn);
        $hasUnitSize = column_exists($conn, 'relief_goods', 'unit_size');
        $hasPacking = column_exists($conn, 'relief_goods', 'packing_type');
        $brandSel = "IFNULL(brand,'') AS brand";
        $variantSel = "IFNULL(variant,'') AS variant";
        $unitSel = "IFNULL(unit,'') AS unit";
        $unitSizeSel = $hasUnitSize ? ", IFNULL(unit_size,'') AS unit_size" : ", '' AS unit_size";
        $packingSel = $hasPacking ? ", IFNULL(packing_type,'') AS packing_type" : ", '' AS packing_type";
        $sql = "SELECT id, item_name, $brandSel, $variantSel, $unitSel $unitSizeSel $packingSel, `{$qtyCol}` AS quantity
            FROM relief_goods WHERE inventory_item_id = ? ORDER BY item_name, brand, variant, id DESC";
    $st = $conn->prepare($sql);
    $st->bind_param('i', $inventoryItemId);
    $st->execute();
    $res = $st->get_result();
    $rows = [];
    while ($r = $res->fetch_assoc()) {
        $rows[] = [
            'id' => (int)$r['id'],
            'label' => trim($r['item_name'] . ' ' . ($r['brand'] ? ('- ' . $r['brand']) : '') . ' ' . ($r['variant'] ? ('(' . $r['variant'] . ')') : '')),
            'unit' => trim(($r['unit_size'] ? ($r['unit_size'] . ' ') : '') . $r['unit']),
            'packing_type' => $r['packing_type'],
            'quantity' => (int)$r['quantity']
        ];
    }
    echo json_encode(['ok' => true, 'entries' => $rows]);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(['ok' => false, 'error' => 'Server error']);
}
