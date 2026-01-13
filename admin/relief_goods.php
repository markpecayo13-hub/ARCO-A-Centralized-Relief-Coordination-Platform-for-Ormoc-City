<?php
require_once __DIR__ . '/session.php';
admin_require_login();
require_once __DIR__ . '/../dbconnect.php';
require_once __DIR__ . '/includes/inventory.php';

// Ensure required schema columns exist before any SELECTs reference them
// This prevents 'Unknown column' errors on first load after deployment.
ensure_relief_goods_override_column($conn);
ensure_relief_goods_enhanced_schema($conn);
if (function_exists('ensure_relief_goods_classification_schema')) {
    ensure_relief_goods_classification_schema($conn);
}
// New packing attribute
if (function_exists('ensure_relief_goods_packing_schema')) { ensure_relief_goods_packing_schema($conn); }
// Inventory category & subcategory columns
if (function_exists('ensure_relief_goods_catalog_classification_schema')) { ensure_relief_goods_catalog_classification_schema($conn); }

// Helpers
function rg_status_from($qty, $min) {
    if ($qty <= 0) return 'Out of Stock';
    if ($min > 0 && $qty < $min) return 'Low Stock';
    return 'Available';
}

// Flash messaging
function set_flash($type, $msg) { $_SESSION['flash'] = ['type' => $type, 'msg' => $msg]; }
function get_flash() { $f = $_SESSION['flash'] ?? null; unset($_SESSION['flash']); return $f; }

// Handle POST (PRG pattern)
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';
    $token = $_POST['csrf_token'] ?? '';
    if (!csrf_validate($token)) {
        set_flash('danger', 'Security check failed. Please try again.');
        header('Location: relief_goods.php');
        exit;
    }

    try {
                if ($action === 'export_csv') {
                    $ids = [];
                    if (isset($_POST['ids']) && is_array($_POST['ids'])) { $ids = $_POST['ids']; }
                    elseif (isset($_POST['ids_csv'])) { $ids = explode(',', $_POST['ids_csv']); }
                    $ids = array_values(array_unique(array_filter(array_map('intval', $ids), function($v){ return $v>0; })));
                    if (empty($ids)) {
                        set_flash('danger','No items selected to export.');
                        $ret = trim($_POST['return'] ?? ''); if ($ret!==''){ header('Location: relief_goods.php?'.$ret); exit; }
                        header('Location: relief_goods.php'); exit;
                    }
                    $idList = implode(',', $ids);
                    $sql = "SELECT id, item_name, brand, variant, sku, category, quantity, unit, price_per_unit, minimum_stock, status, IFNULL(DATE_FORMAT(expiry_date, '%Y-%m-%d'), '') AS expiry_date FROM relief_goods WHERE id IN ($idList) ORDER BY item_name";
                    $res = $conn->query($sql);
                    // Output CSV
                    $ts = date('Ymd_His');
                    header('Content-Type: text/csv; charset=utf-8');
                    header('Content-Disposition: attachment; filename=relief_goods_export_'.$ts.'.csv');
                    $out = fopen('php://output', 'w');
                    fputcsv($out, ['ID','Name','Brand','Variant','SKU','Category','Quantity','Unit','Price','Minimum Stock','Status','Expiry']);
                    if ($res) {
                        while ($row = $res->fetch_assoc()) {
                            fputcsv($out, [
                                (int)$row['id'],
                                (string)$row['item_name'],
                                (string)($row['brand'] ?? ''),
                                (string)($row['variant'] ?? ''),
                                (string)($row['sku'] ?? ''),
                                (string)$row['category'],
                                (int)$row['quantity'],
                                (string)$row['unit'],
                                number_format((float)($row['price_per_unit'] ?? 0), 2, '.', ''),
                                (int)$row['minimum_stock'],
                                (string)$row['status'],
                                (string)$row['expiry_date'],
                            ]);
                        }
                    }
                    fclose($out);
                    exit;
                }
        if ($action === 'save') {
            // Ensure DB has status_override and extended schemas
            ensure_relief_goods_override_column($conn);
            ensure_relief_goods_enhanced_schema($conn);
            ensure_relief_goods_classification_schema($conn);
            ensure_relief_goods_packing_schema($conn);
            ensure_relief_goods_catalog_classification_schema($conn);
            $id = intval($_POST['id'] ?? 0);
            $inventory_item_id = intval($_POST['inventory_item_id'] ?? 0);
            $name = trim($_POST['item_name'] ?? '');
            $brand = trim($_POST['brand'] ?? '');
            $variant = trim($_POST['variant'] ?? '');
            $sku = trim($_POST['sku'] ?? '');
            $category = trim($_POST['category'] ?? '');
            $quantity = intval($_POST['quantity'] ?? 0);
            // Unit handling: allow predefined units or "Other"
            $unitSel = trim($_POST['unit'] ?? '');
            $unitOther = trim($_POST['unit_other'] ?? '');
            $unit = ($unitSel === 'other') ? $unitOther : $unitSel;
            $price = (float)($_POST['price_per_unit'] ?? 0);
            $min_stock = intval($_POST['minimum_stock'] ?? 0);
            $expiry = $_POST['expiry_date'] ?? '';
            $description = trim($_POST['description'] ?? '');
            $status_override = trim($_POST['status_override'] ?? '');
            $packing_type = trim($_POST['packing_type'] ?? '');
            $inv_category = trim($_POST['inv_category'] ?? '');
            $inv_subcategory = trim($_POST['inv_subcategory'] ?? '');

            // If a catalog item is chosen, override attributes from catalog to normalize
            if ($inventory_item_id > 0) {
                ensure_inventory_items_schema($conn);
                $stc = $conn->prepare('SELECT item_name, brand, variant, sku, goods_type, unit, price_per_unit, category AS invcat, subcategory AS invsubcat FROM inventory_items WHERE id=? AND active=1');
                $stc->bind_param('i', $inventory_item_id);
                $stc->execute();
                if ($ci = $stc->get_result()->fetch_assoc()) {
                    $name = $ci['item_name'];
                    $brand = $ci['brand'] ?? '';
                    $variant = $ci['variant'] ?? '';
                    $sku = $ci['sku'] ?? '';
                    $category = ($ci['goods_type'] === 'Non-Food') ? 'Non-Food' : 'Food';
                    $inv_category = $ci['invcat'] ?? '';
                    $inv_subcategory = $ci['invsubcat'] ?? '';
                    $unit = trim($ci['unit'] ?? '') ?: $unit; // fall back to posted if catalog empty
                    $price = (float)($ci['price_per_unit'] ?? 0);
                }
            }

            $errors = [];
            if ($name === '') $errors[] = 'Item name is required';
            if (!in_array($category, ['Food','Non-Food'], true)) $errors[] = 'Invalid category';
            if ($quantity < 0) $errors[] = 'Quantity must be non-negative';
            if ($min_stock < 0) $errors[] = 'Minimum stock must be non-negative';
            if ($unit === '') $errors[] = 'Unit is required';
            // Basic integrity: disallow numbers in the unit label
            if ($unit !== '' && preg_match('/\d/', $unit)) { $errors[] = 'Unit must be a label (no numbers).'; }
            // Optional: restrict characters to letters, spaces, dashes, slashes
            if ($unit !== '' && !preg_match('/^[A-Za-z][A-Za-z\s\-\/]*$/', $unit)) { $errors[] = 'Unit can only contain letters, spaces, dashes, or slashes.'; }
            if ($price < 0) { $errors[] = 'Price must be non-negative'; }
            if ($status_override !== '' && !in_array($status_override, ['Available','Low Stock','Out of Stock'], true)) {
                $errors[] = 'Invalid status override';
            }

            if ($errors) {
                // Preserve old form values and errors
                $_SESSION['form_errors'] = $errors;
                $_SESSION['form_old'] = [
                    'id' => $id,
                    'item_name' => $name,
                    'category' => $category,
                    'brand' => $brand,
                    'variant' => $variant,
                    'sku' => $sku,
                    'quantity' => $quantity,
                    'unit' => $unit,
                    'price_per_unit' => $price,
                    'minimum_stock' => $min_stock,
                    'expiry_date' => $expiry,
                    'description' => $description,
                    'status_override' => $status_override,
                    'packing_type' => $packing_type,
                    'inv_category' => $inv_category,
                    'inv_subcategory' => $inv_subcategory,
                ];
                set_flash('danger', 'Please fix the errors below.');
                $redirect = $id ? ('?edit=' . $id) : '?new=1';
                header('Location: relief_goods.php' . $redirect);
                exit;
            }

            // Respect override if provided; else auto-compute
            $status = ($status_override !== '') ? $status_override : rg_status_from($quantity, $min_stock);

            if ($id > 0) {
                // Get previous quantity for delta logging
                $prevQty = 0;
                $st = $conn->prepare('SELECT quantity FROM relief_goods WHERE id = ?');
                $st->bind_param('i', $id);
                $st->execute();
                $resPrev = $st->get_result();
                if ($rowPrev = $resPrev->fetch_assoc()) { $prevQty = (int)$rowPrev['quantity']; }

                ensure_relief_goods_inventory_fk($conn);
                // Add packing_type update (if column exists)
                $hasPacking = column_exists($conn,'relief_goods','packing_type');
                if ($hasPacking) {
                    $stmt = $conn->prepare('UPDATE relief_goods SET item_name=?, brand=NULLIF(?, ""), variant=NULLIF(?, ""), sku=NULLIF(?, ""), category=?, inv_category=NULLIF(?,""), inv_subcategory=NULLIF(?,""), quantity=?, unit=?, price_per_unit=?, description=?, expiry_date=NULLIF(?, ""), minimum_stock=?, status=?, status_override=NULLIF(?, ""), packing_type=NULLIF(?, ""), inventory_item_id = NULLIF(?, 0) WHERE id=?');
                    $stmt->bind_param('ssssssssidssisssii', $name, $brand, $variant, $sku, $category, $inv_category, $inv_subcategory, $quantity, $unit, $price, $description, $expiry, $min_stock, $status, $status_override, $packing_type, $inventory_item_id, $id);
                } else {
                    $stmt = $conn->prepare('UPDATE relief_goods SET item_name=?, brand=NULLIF(?, ""), variant=NULLIF(?, ""), sku=NULLIF(?, ""), category=?, quantity=?, unit=?, price_per_unit=?, description=?, expiry_date=NULLIF(?, ""), minimum_stock=?, status=?, status_override=NULLIF(?, ""), inventory_item_id = NULLIF(?, 0) WHERE id=?');
                    $stmt->bind_param('sssssisdssissii', $name, $brand, $variant, $sku, $category, $quantity, $unit, $price, $description, $expiry, $min_stock, $status, $status_override, $inventory_item_id, $id);
                }
                $stmt->execute();

                $delta = $quantity - $prevQty;
                if ($delta !== 0) {
                    log_inventory_transaction($conn, $id, $delta, 'update', 'Manual edit in Relief Goods');
                }
                // Sync inventory master valuation cache
                sync_inventory_master_for_item($conn, $id);
                set_flash('success', 'Item updated successfully');
            } else {
                ensure_relief_goods_inventory_fk($conn);
                $hasPacking = column_exists($conn,'relief_goods','packing_type');
                if ($hasPacking) {
                    $stmt = $conn->prepare('INSERT INTO relief_goods (item_name, brand, variant, sku, category, inv_category, inv_subcategory, quantity, unit, price_per_unit, description, expiry_date, minimum_stock, status, status_override, packing_type, inventory_item_id) VALUES (?,?,?,?,?,?,?,?,?, ?, ?, NULLIF(?, ""), ?, ?, NULLIF(?, ""), NULLIF(?, ""), NULLIF(?, 0))');
                    $stmt->bind_param('ssssssssisdssissssi', $name, $brand, $variant, $sku, $category, $inv_category, $inv_subcategory, $quantity, $unit, $price, $description, $expiry, $min_stock, $status, $status_override, $packing_type, $inventory_item_id);
                } else {
                    $stmt = $conn->prepare('INSERT INTO relief_goods (item_name, brand, variant, sku, category, quantity, unit, price_per_unit, description, expiry_date, minimum_stock, status, status_override, inventory_item_id) VALUES (?,?,?,?,?,?,?, ?, ?, NULLIF(?, ""), ?, ?, NULLIF(?, ""), NULLIF(?, 0))');
                    $stmt->bind_param('sssssisdssissi', $name, $brand, $variant, $sku, $category, $quantity, $unit, $price, $description, $expiry, $min_stock, $status, $status_override, $inventory_item_id);
                }
                $stmt->execute();
                $newId = $stmt->insert_id;
                if ($quantity !== 0) {
                    log_inventory_transaction($conn, $newId, $quantity, 'create', 'Initial quantity on create');
                }
                // Sync inventory master for new item
                sync_inventory_master_for_item($conn, (int)$newId);
                set_flash('success', 'Item added successfully');
            }

            header('Location: relief_goods.php');
            exit;
        }

        if ($action === 'delete') {
            $id = intval($_POST['id'] ?? 0);
            if ($id <= 0) {
                set_flash('danger', 'Invalid item id');
                header('Location: relief_goods.php');
                exit;
            }
            try {
                $stmt = $conn->prepare('DELETE FROM relief_goods WHERE id=?');
                $stmt->bind_param('i', $id);
                $stmt->execute();
                set_flash('success', 'Item deleted successfully');
            } catch (mysqli_sql_exception $e) {
                if ((int)$e->getCode() === 1451) {
                    // Attempt a safe cleanup of non-critical references, then retry
                    try {
                        $conn->begin_transaction();
                        // Remove from pack components if present
                        if ($conn->query("SHOW TABLES LIKE 'relief_pack_components'")) {
                            $st1 = $conn->prepare('DELETE FROM relief_pack_components WHERE item_id=?');
                            $st1->bind_param('i', $id);
                            $st1->execute();
                        }
                        // Remove inventory logs referencing this item (historical logs)
                        if ($conn->query("SHOW TABLES LIKE 'inventory_transactions'")) {
                            $st2 = $conn->prepare('DELETE FROM inventory_transactions WHERE item_id=?');
                            $st2->bind_param('i', $id);
                            $st2->execute();
                        }
                        $conn->commit();
                    } catch (Throwable $e2) {
                        $conn->rollback();
                    }
                    // Retry delete
                    try {
                        $stmt = $conn->prepare('DELETE FROM relief_goods WHERE id=?');
                        $stmt->bind_param('i', $id);
                        $stmt->execute();
                        set_flash('success', 'Item and related references deleted.');
                    } catch (Throwable $e3) {
                        set_flash('danger', 'Cannot delete item: it is still referenced by other records.');
                    }
                } else {
                    set_flash('danger', 'Delete failed: ' . $e->getMessage());
                }
            }
            $ret = trim($_POST['return'] ?? '');
            if ($ret !== '') { header('Location: relief_goods.php?'.$ret); exit; }
            header('Location: relief_goods.php');
            exit;
        }

        if ($action === 'bulk_delete') {
            $ids = [];
            if (isset($_POST['ids']) && is_array($_POST['ids'])) { $ids = $_POST['ids']; }
            elseif (isset($_POST['ids_csv'])) { $ids = explode(',', $_POST['ids_csv']); }
            $ids = array_values(array_unique(array_filter(array_map('intval', $ids), function($v){ return $v>0; })));
            if (empty($ids)) {
                set_flash('danger','No items selected.');
                $ret = trim($_POST['return'] ?? ''); if ($ret!==''){ header('Location: relief_goods.php?'.$ret); exit; }
                header('Location: relief_goods.php'); exit;
            }
            $deleted = 0; $failed = 0;
            foreach ($ids as $id) {
                try {
                    $stmt = $conn->prepare('DELETE FROM relief_goods WHERE id=?');
                    $stmt->bind_param('i', $id);
                    $stmt->execute();
                    $deleted++;
                } catch (mysqli_sql_exception $e) {
                    if ((int)$e->getCode() === 1451) {
                        try {
                            $conn->begin_transaction();
                            if ($conn->query("SHOW TABLES LIKE 'relief_pack_components'")) {
                                $st1 = $conn->prepare('DELETE FROM relief_pack_components WHERE item_id=?');
                                $st1->bind_param('i', $id);
                                $st1->execute();
                            }
                            if ($conn->query("SHOW TABLES LIKE 'inventory_transactions'")) {
                                $st2 = $conn->prepare('DELETE FROM inventory_transactions WHERE item_id=?');
                                $st2->bind_param('i', $id);
                                $st2->execute();
                            }
                            $conn->commit();
                        } catch (Throwable $e2) { $conn->rollback(); }
                        try {
                            $stmt = $conn->prepare('DELETE FROM relief_goods WHERE id=?');
                            $stmt->bind_param('i', $id);
                            $stmt->execute();
                            $deleted++;
                        } catch (Throwable $e3) { $failed++; }
                    } else { $failed++; }
                }
            }
            if ($deleted>0 && $failed===0) set_flash('success', "Deleted $deleted item(s).");
            elseif ($deleted>0 && $failed>0) set_flash('warning', "Deleted $deleted item(s); $failed could not be deleted due to references.");
            else set_flash('danger', 'No items were deleted.');
            $ret = trim($_POST['return'] ?? ''); if ($ret!==''){ header('Location: relief_goods.php?'.$ret); exit; }
            header('Location: relief_goods.php'); exit;
        }

        set_flash('danger', 'Unknown action');
        header('Location: relief_goods.php');
        exit;
    } catch (Throwable $e) {
        set_flash('danger', 'Server error: ' . $e->getMessage());
        header('Location: relief_goods.php');
        exit;
    }
}

// Load edit item when requested
$editItem = null;
if (isset($_GET['edit'])) {
    $eid = intval($_GET['edit']);
    if ($eid > 0) {
        // Ensure override column exists
        ensure_relief_goods_override_column($conn);
        ensure_relief_goods_enhanced_schema($conn);
        $stmt = $conn->prepare("SELECT id, item_name, brand, variant, sku, category, inv_category, inv_subcategory, packing_type, quantity, unit, price_per_unit, description, IFNULL(DATE_FORMAT(expiry_date, '%Y-%m-%d'), '') AS expiry_date, minimum_stock, status, status_override FROM relief_goods WHERE id = ?");
        $stmt->bind_param('i', $eid);
        $stmt->execute();
        $res = $stmt->get_result();
        $editItem = $res->fetch_assoc() ?: null;
    }
}

// Old form values and errors
$form_errors = $_SESSION['form_errors'] ?? [];
unset($_SESSION['form_errors']);
$form_old = $_SESSION['form_old'] ?? null;
unset($_SESSION['form_old']);

// Search and filter params
$q = trim($_GET['q'] ?? '');
$statusFilter = trim($_GET['status'] ?? '');
$packingFilter = trim($_GET['packing'] ?? '');
$page = max(1, (int)($_GET['page'] ?? 1));
$perPage = 10;
$offset = ($page - 1) * $perPage;

// Build WHERE clause
$where = [];
$params = [];
$types = '';
if ($q !== '') { $where[] = '(item_name LIKE ? OR brand LIKE ? OR variant LIKE ? OR sku LIKE ? OR category LIKE ? OR unit LIKE ?)'; $like = '%' . $q . '%'; $params[] = &$like; $params[] = &$like; $params[] = &$like; $params[] = &$like; $params[] = &$like; $params[] = &$like; $types .= 'ssssss'; }
if (in_array($statusFilter, ['Available','Low Stock','Out of Stock'], true)) { $where[] = 'status = ?'; $params[] = &$statusFilter; $types .= 's'; }
if ($packingFilter !== '' && in_array($packingFilter, ['Full Pack','Half Pack','Loose'], true)) { $where[] = 'packing_type = ?'; $params[] = &$packingFilter; $types .= 's'; }
// Additional inventory classification filters
$invCatFilter = trim($_GET['invcat'] ?? '');
$invSubFilter = trim($_GET['invsub'] ?? '');
if ($invCatFilter !== '') { $where[] = 'inv_category = ?'; $params[] = &$invCatFilter; $types .= 's'; }
if ($invSubFilter !== '') { $where[] = 'inv_subcategory = ?'; $params[] = &$invSubFilter; $types .= 's'; }
$whereSql = $where ? ('WHERE ' . implode(' AND ', $where)) : '';

// Count total
$total = 0;
if ($where) {
    $stmt = $conn->prepare("SELECT COUNT(*) AS cnt FROM relief_goods $whereSql");
    if ($types !== '') $stmt->bind_param($types, ...$params);
    $stmt->execute();
    $rc = $stmt->get_result();
    $total = (int)($rc->fetch_assoc()['cnt'] ?? 0);
} else {
    $rc = $conn->query('SELECT COUNT(*) AS cnt FROM relief_goods');
    $total = (int)($rc->fetch_assoc()['cnt'] ?? 0);
}
$totalPages = max(1, (int)ceil($total / $perPage));
if ($page > $totalPages) $page = $totalPages;
$offset = ($page - 1) * $perPage;

// Load list
$items = [];
if ($where) {
    $sql = "SELECT id, item_name, brand, variant, sku, category, inv_category, inv_subcategory, packing_type, quantity, unit, price_per_unit, minimum_stock, status, IFNULL(DATE_FORMAT(expiry_date, '%Y-%m-%d'), '') AS expiry_date
        FROM relief_goods $whereSql ORDER BY item_name LIMIT ? OFFSET ?";
    $stmt = $conn->prepare($sql);
    if ($types !== '') {
        $types2 = $types . 'ii';
        $params2 = $params;
        $limit = $perPage; $off = $offset;
        $params2[] = &$limit; $params2[] = &$off;
        $stmt->bind_param($types2, ...$params2);
    } else {
        $stmt->bind_param('ii', $perPage, $offset);
    }
    $stmt->execute();
    $res = $stmt->get_result();
} else {
    $stmt = $conn->prepare("SELECT id, item_name, brand, variant, sku, category, inv_category, inv_subcategory, packing_type, quantity, unit, price_per_unit, minimum_stock, status, IFNULL(DATE_FORMAT(expiry_date, '%Y-%m-%d'), '') AS expiry_date FROM relief_goods ORDER BY item_name LIMIT ? OFFSET ?");
    $stmt->bind_param('ii', $perPage, $offset);
    $stmt->execute();
    $res = $stmt->get_result();
}
while ($row = $res->fetch_assoc()) { $items[] = $row; }

require_once __DIR__ . '/includes/header.php';
?>

<div class="d-flex justify-content-between flex-wrap flex-md-nowrap align-items-center pt-3 pb-2 mb-3 border-bottom">
    <h1 class="h2 text-primary-custom"><i class="fas fa-boxes me-2"></i>Relief Goods Management</h1>
    <button type="button" class="btn btn-primary-custom" data-bs-toggle="offcanvas" data-bs-target="#itemOffcanvas" aria-controls="itemOffcanvas">
        <i class="fas fa-plus me-2"></i>Add Stock Entry
    </button>
</div>

<?php if ($flash = get_flash()): ?>
<div class="alert alert-<?php echo $flash['type'] === 'success' ? 'success' : 'danger'; ?>">
    <?php echo htmlspecialchars($flash['msg']); ?>
    </div>
<?php endif; ?>

<!-- Offcanvas Add/Edit Panel -->
<div class="offcanvas offcanvas-end" tabindex="-1" id="itemOffcanvas" aria-labelledby="itemOffcanvasLabel">
  <div class="offcanvas-header">
    <h5 class="offcanvas-title" id="itemOffcanvasLabel"><?php echo $editItem ? 'Edit Item' : 'Add New Item'; ?></h5>
    <button type="button" class="btn-close text-reset" data-bs-dismiss="offcanvas" aria-label="Close"></button>
  </div>
  <div class="offcanvas-body">
        <?php if (!empty($form_errors)): ?>
            <div class="alert alert-danger"><ul class="mb-0">
                <?php foreach ($form_errors as $e): ?><li><?php echo htmlspecialchars($e); ?></li><?php endforeach; ?>
            </ul></div>
        <?php endif; ?>
        <form method="POST" action="">
        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(csrf_token()); ?>">
        <input type="hidden" name="action" value="save">
                <?php
                    $prefill = $editItem ?: ($form_old ?? []);
                ?>
                <input type="hidden" name="id" value="<?php echo htmlspecialchars($prefill['id'] ?? ''); ?>">
        <?php
        // NEW: Link to inventory catalog instead of free-text entry
        ensure_inventory_items_schema($conn);
        ensure_relief_goods_inventory_fk($conn);
        // Load active inventory items for dropdown
        $invItems = [];
        if ($resInv = $conn->query('SELECT id, item_name, brand, variant, sku, goods_type, category, subcategory, unit, unit_size, price_per_unit FROM inventory_items WHERE active=1 ORDER BY item_name')) {
            while($rI = $resInv->fetch_assoc()) { $invItems[] = $rI; }
        }
        $selectedInventoryId = isset($prefill['inventory_item_id']) ? (int)$prefill['inventory_item_id'] : 0;
        $selectedItemDisplay = '';
        if ($selectedInventoryId) {
            foreach ($invItems as $ci) {
                if ((int)$ci['id'] === $selectedInventoryId) {
                    $parts = [$ci['item_name']];
                    if (!empty($ci['brand'])) $parts[] = $ci['brand'];
                    if (!empty($ci['variant'])) $parts[] = $ci['variant'];
                    if (!empty($ci['unit_size'])) $parts[] = '(' . $ci['unit_size'] . ')';
                    $selectedItemDisplay = implode(' - ', $parts);
                    break;
                }
            }
        }
        ?>
                <?php
                    // Group inventory items by category/subcategory for cleaner selection
                    $grouped = [];
                    foreach ($invItems as $ci) {
                        $gCat = trim($ci['category'] ?? '') ?: ($ci['goods_type'].' General');
                        $gSub = trim($ci['subcategory'] ?? '');
                        $groupKey = $gCat . ($gSub? (' / '.$gSub):'');
                        $grouped[$groupKey][] = $ci;
                    }
                ?>
                                                                <div class="mb-3">
                                                                    <label class="form-label">Catalog Item *</label>
                                                                    <div id="catalog-summary" class="border rounded p-2 bg-light small mb-2">
                                                                        <span class="text-muted">Selected:</span>
                                                                        <strong id="catalog-selected-label"><?php echo $selectedItemDisplay !== '' ? htmlspecialchars($selectedItemDisplay) : 'No item selected'; ?></strong>
                                                                    </div>
                                                                    <div class="d-flex gap-2 mb-2">
                                                                        <button type="button" id="openCatalogModal" class="btn btn-outline-primary btn-sm"><i class="fas fa-box-open me-1"></i><?php echo $selectedInventoryId ? 'Change Item' : 'Choose Item'; ?></button>
                                                                        <button type="button" id="clearCatalogBtn" class="btn btn-outline-secondary btn-sm">Clear</button>
                                                                    </div>
                                                                    <input type="hidden" name="inventory_item_id" id="inventory_item_id" value="<?php echo (int)$selectedInventoryId; ?>">
                                                                    <input type="hidden" name="inv_category" id="rg-inv_category" value="<?php echo htmlspecialchars($prefill['inv_category'] ?? ''); ?>">
                                                                    <input type="hidden" name="inv_subcategory" id="rg-inv_subcategory" value="<?php echo htmlspecialchars($prefill['inv_subcategory'] ?? ''); ?>">
                                                                    <div class="form-text">Use the floating catalog window to pick an item.</div>
                                                                </div>
        <input type="hidden" name="item_name" id="rg-item_name" value="<?php echo htmlspecialchars($prefill['item_name'] ?? ''); ?>">
        <input type="hidden" name="brand" id="rg-brand" value="<?php echo htmlspecialchars($prefill['brand'] ?? ''); ?>">
        <input type="hidden" name="variant" id="rg-variant" value="<?php echo htmlspecialchars($prefill['variant'] ?? ''); ?>">
        <input type="hidden" name="sku" id="rg-sku" value="<?php echo htmlspecialchars($prefill['sku'] ?? ''); ?>">
        <input type="hidden" name="category" id="rg-category" value="<?php echo htmlspecialchars($prefill['category'] ?? ''); ?>">
        <input type="hidden" name="price_per_unit" id="rg-price" value="<?php echo htmlspecialchars($prefill['price_per_unit'] ?? '0.00'); ?>">
        <input type="hidden" name="unit" id="rg-unit" value="<?php echo htmlspecialchars($prefill['unit'] ?? ''); ?>">
        <div class="mb-3">
            <label class="form-label">Quantity to Add *</label>
            <input type="number" name="quantity" class="form-control" min="0" value="<?php echo htmlspecialchars($prefill['quantity'] ?? '0'); ?>" required>
            <div class="form-text">Enter how many units of the selected catalog item to add.</div>
        </div>
        <div class="row">
            <div class="col-md-6"><div class="mb-3"><label class="form-label">Minimum Stock *</label><input type="number" name="minimum_stock" class="form-control" min="0" value="<?php echo htmlspecialchars($prefill['minimum_stock'] ?? '0'); ?>" required></div></div>
            <div class="col-md-6"><div class="mb-3"><label class="form-label">Computed Unit Price</label><div class="input-group"><span class="input-group-text">₱</span><input type="text" class="form-control" id="rg-price-display" value="<?php echo htmlspecialchars($prefill['price_per_unit'] ?? '0.00'); ?>" readonly></div><div class="form-text">Price pulled from catalog; edit in Inventory if incorrect.</div></div>
            <div class="mb-3"><label class="form-label">Computed Total Value</label><div class="input-group"><span class="input-group-text">₱</span><input type="text" class="form-control" id="rg-total-display" value="0.00" readonly></div><div class="form-text">Quantity × Unit Price (display only).</div></div></div>
        </div>
        <div class="row">
            <div class="col-md-6">
                <div class="mb-3">
                    <label class="form-label">Expiry Date</label>
                    <input type="date" name="expiry_date" class="form-control" value="<?php echo htmlspecialchars($prefill['expiry_date'] ?? ''); ?>">
                </div>
            </div>
            <div class="col-md-6"></div>
        </div>
        <div class="mb-3">
            <label class="form-label">Description</label>
            <textarea name="description" class="form-control" rows="3" placeholder="Optional details about this item"><?php echo htmlspecialchars($prefill['description'] ?? ''); ?></textarea>
        </div>

                <?php $packingPrefill = $prefill['packing_type'] ?? ''; ?>
                <div class="mb-3" id="packing-type-wrapper" style="display:none;">
                    <label class="form-label">Packing Type (Rice)</label>
                    <select name="packing_type" class="form-select" id="packing-type-select">
                        <option value="">-- Select Packing Type --</option>
                        <option value="Full Pack" <?php echo $packingPrefill==='Full Pack'?'selected':''; ?>>Full Pack</option>
                        <option value="Half Pack" <?php echo $packingPrefill==='Half Pack'?'selected':''; ?>>Half Pack</option>
                        <option value="Loose" <?php echo $packingPrefill==='Loose'?'selected':''; ?>>Loose / Unpacked</option>
                    </select>
                    <div class="form-text">Shown only for rice items. Helps differentiate inventory packaging states.</div>
                </div>

        <div class="mb-3">
            <label class="form-label">Status (optional override)</label>
            <?php $ov = $prefill['status_override'] ?? ''; ?>
            <select name="status_override" class="form-select">
                <option value="" <?php echo $ov===''?'selected':''; ?>>Auto (based on stock)</option>
                <option value="Available" <?php echo $ov==='Available'?'selected':''; ?>>Available</option>
                <option value="Low Stock" <?php echo $ov==='Low Stock'?'selected':''; ?>>Low Stock</option>
                <option value="Out of Stock" <?php echo $ov==='Out of Stock'?'selected':''; ?>>Out of Stock</option>
            </select>
            <div class="form-text">Leave as Auto to compute from quantity and minimum stock.</div>
        </div>

        <div class="d-flex gap-2">
            <button type="submit" class="btn btn-primary-custom"><i class="fas fa-save me-1"></i><?php echo $editItem ? 'Update Entry' : 'Add Stock'; ?></button>
            <?php if ($editItem): ?>
            <a href="relief_goods.php" class="btn btn-secondary">Cancel</a>
            <?php endif; ?>
        </div>
    </form>
  </div>
</div>

<!-- Filters -->
<!-- Floating Catalog Modal (moved outside offcanvas for visibility) -->
<div class="modal fade" id="catalogModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-xl modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title"><i class="fas fa-boxes-stacked me-2"></i>Select Catalog Item</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <div class="row g-2 mb-3">
                    <div class="col-lg-4 col-md-6">
                        <input type="text" id="catSearch" class="form-control" placeholder="Search name, brand, variant, SKU...">
                    </div>
                    <div class="col-lg-3 col-md-6">
                        <select id="catCategory" class="form-select">
                            <option value="">All Categories</option>
                        </select>
                    </div>
                    <div class="col-lg-3 col-md-6">
                        <select id="catSubcategory" class="form-select">
                            <option value="">All Subcategories</option>
                        </select>
                    </div>
                    <div class="col-lg-2 col-md-6 d-flex align-items-center">
                        <div class="form-check form-switch ms-auto">
                            <input class="form-check-input" type="checkbox" id="showRecentToggle">
                            <label class="form-check-label small" for="showRecentToggle">Recent</label>
                        </div>
                    </div>
                </div>
                <div id="recentContainer" class="mb-3" style="display:none;">
                    <div class="small text-muted mb-1">Recently Used</div>
                    <div id="recentList" class="row g-1"></div>
                    <hr />
                </div>
                <div id="catalogList" class="row g-3"></div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Close</button>
            </div>
        </div>
    </div>
</div>
<form class="mb-3" method="GET" action="">
    <div class="row g-2 align-items-end">
        <div class="col-sm-6 col-md-4">
            <label class="form-label">Search</label>
            <input type="text" class="form-control" name="q" value="<?php echo htmlspecialchars($q); ?>" placeholder="Name, category, or unit">
        </div>
        <div class="col-sm-4 col-md-3">
            <label class="form-label">Status</label>
            <select class="form-select" name="status">
                <?php $sf=$statusFilter; ?>
                <option value="">All</option>
                <option value="Available" <?php echo $sf==='Available'?'selected':''; ?>>Available</option>
                <option value="Low Stock" <?php echo $sf==='Low Stock'?'selected':''; ?>>Low Stock</option>
                <option value="Out of Stock" <?php echo $sf==='Out of Stock'?'selected':''; ?>>Out of Stock</option>
            </select>
        </div>
        <div class="col-sm-4 col-md-3">
            <label class="form-label">Packing</label>
            <select class="form-select" name="packing">
                <?php $pf=$packingFilter; ?>
                <option value="">All</option>
                <option value="Full Pack" <?php echo $pf==='Full Pack'?'selected':''; ?>>Full Pack</option>
                <option value="Half Pack" <?php echo $pf==='Half Pack'?'selected':''; ?>>Half Pack</option>
                <option value="Loose" <?php echo $pf==='Loose'?'selected':''; ?>>Loose</option>
            </select>
        </div>
        <?php
            // Build distinct category/subcategory lists for filters
            $invCatOptions = [];
            $invSubOptions = [];
            if ($resCats = $conn->query("SELECT DISTINCT inv_category FROM relief_goods WHERE inv_category IS NOT NULL AND inv_category<>'' ORDER BY inv_category")) {
                while($rC = $resCats->fetch_assoc()) { $invCatOptions[] = $rC['inv_category']; }
            }
            if ($invCatFilter !== '') {
                $esc = $conn->real_escape_string($invCatFilter);
                $subSql = "SELECT DISTINCT inv_subcategory FROM relief_goods WHERE inv_category='{$esc}' AND inv_subcategory IS NOT NULL AND inv_subcategory<>'' ORDER BY inv_subcategory";
            } else {
                $subSql = "SELECT DISTINCT inv_subcategory FROM relief_goods WHERE inv_subcategory IS NOT NULL AND inv_subcategory<>'' ORDER BY inv_subcategory";
            }
            if ($resSubs = $conn->query($subSql)) {
                while($rS = $resSubs->fetch_assoc()) { $invSubOptions[] = $rS['inv_subcategory']; }
            }
        ?>
        <div class="col-sm-4 col-md-3">
            <label class="form-label">Inv Category</label>
            <select class="form-select" name="invcat">
                <option value="">All</option>
                <?php foreach ($invCatOptions as $opt): ?>
                    <option value="<?php echo htmlspecialchars($opt); ?>" <?php echo ($invCatFilter===$opt)?'selected':''; ?>><?php echo htmlspecialchars($opt); ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="col-sm-4 col-md-3">
            <label class="form-label">Inv Subcategory</label>
            <select class="form-select" name="invsub">
                <option value="">All</option>
                <?php foreach ($invSubOptions as $opt): ?>
                    <option value="<?php echo htmlspecialchars($opt); ?>" <?php echo ($invSubFilter===$opt)?'selected':''; ?>><?php echo htmlspecialchars($opt); ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="col-sm-2 col-md-2">
            <button class="btn btn-outline-primary w-100" type="submit"><i class="fas fa-search me-1"></i>Filter</button>
        </div>
    </div>
</form>

<div class="card">
    <div class="card-header d-flex justify-content-between align-items-center">
        <strong>Inventory</strong>
        <form id="rg-bulk-form" class="d-flex gap-2 mb-0" method="POST" onsubmit="return confirm('Delete selected items?');">
            <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(csrf_token()); ?>">
            <input type="hidden" name="action" value="bulk_delete">
            <input type="hidden" name="ids_csv" id="rg-bulk-ids" value="">
            <input type="hidden" name="return" value="<?php echo htmlspecialchars($_SERVER['QUERY_STRING'] ?? ''); ?>">
            <button type="submit" class="btn btn-sm btn-outline-danger"><i class="fas fa-trash me-1"></i>Delete Selected</button>
        </form>
        <form id="rg-export-form" class="d-flex gap-2 mb-0" method="POST">
            <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(csrf_token()); ?>">
            <input type="hidden" name="action" value="export_csv">
            <input type="hidden" name="ids_csv" id="rg-export-ids" value="">
            <input type="hidden" name="return" value="<?php echo htmlspecialchars($_SERVER['QUERY_STRING'] ?? ''); ?>">
            <button type="submit" class="btn btn-sm btn-outline-secondary"><i class="fas fa-file-csv me-1"></i>Export Selected (CSV)</button>
        </form>
    </div>
    <div class="card-body p-0">
        <div class="table-responsive">
            <table class="table table-hover mb-0">
                <thead class="table-light">
                    <tr>
                        <th style="width:36px"><input type="checkbox" id="rg-chk-all"></th>
                        <th>ID</th>
                        <th>Name</th>
                        <th>Type</th>
                        <th>Inv Cat</th>
                        <th>Inv Subcat</th>
                        <th>Packing</th>
                        <th>Brand</th>
                        <th>Variant</th>
                        <th>SKU</th>
                        <th>Qty</th>
                        <th>Unit</th>
                        <th>Price</th>
                        <th>Min</th>
                        <th>Status</th>
                        <th>Expiry</th>
                        <th style="width: 140px;">Actions</th>
                    </tr>
                </thead>
                <tbody>
                <?php if (empty($items)): ?>
                    <tr><td colspan="14" class="text-center text-muted p-3">No items yet.</td></tr>
                <?php else: foreach ($items as $row): ?>
                    <tr>
                        <td><input type="checkbox" class="rg-row-chk" value="<?php echo (int)$row['id']; ?>"></td>
                        <td><?php echo (int)$row['id']; ?></td>
                        <td><?php echo htmlspecialchars($row['item_name']); ?></td>
                        <td><?php echo htmlspecialchars($row['category']); ?></td>
                        <td><?php echo htmlspecialchars($row['inv_category'] ?? ''); ?></td>
                        <td><?php echo htmlspecialchars($row['inv_subcategory'] ?? ''); ?></td>
                        <td><?php echo htmlspecialchars($row['packing_type'] ?? ''); ?></td>
                        <td><?php echo htmlspecialchars($row['brand'] ?? ''); ?></td>
                        <td><?php echo htmlspecialchars($row['variant'] ?? ''); ?></td>
                        <td><?php echo htmlspecialchars($row['sku'] ?? ''); ?></td>
                        <td><?php echo (int)$row['quantity']; ?></td>
                        <td><?php echo htmlspecialchars($row['unit']); ?></td>
                        <td>₱<?php echo number_format((float)($row['price_per_unit'] ?? 0), 2); ?></td>
                        <td><?php echo (int)$row['minimum_stock']; ?></td>
                        <td>
                            <?php
                                $badge = 'secondary';
                                if ($row['status'] === 'Available') $badge = 'success';
                                elseif ($row['status'] === 'Low Stock') $badge = 'warning';
                                elseif ($row['status'] === 'Out of Stock') $badge = 'danger';
                            ?>
                            <span class="badge bg-<?php echo $badge; ?>"><?php echo htmlspecialchars($row['status']); ?></span>
                        </td>
                        <td><?php echo htmlspecialchars($row['expiry_date']); ?></td>
                        <td>
                            <a class="btn btn-sm btn-outline-primary" href="relief_goods.php?edit=<?php echo (int)$row['id']; ?>"><i class="fas fa-edit"></i></a>
                            <form class="d-inline" method="POST" action="" onsubmit="return confirm('Delete this item?');">
                                <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(csrf_token()); ?>">
                                <input type="hidden" name="action" value="delete">
                                <input type="hidden" name="id" value="<?php echo (int)$row['id']; ?>">
                                <input type="hidden" name="return" value="<?php echo htmlspecialchars($_SERVER['QUERY_STRING'] ?? ''); ?>">
                                <button class="btn btn-sm btn-outline-danger" type="submit"><i class="fas fa-trash"></i></button>
                            </form>
                        </td>
                    </tr>
                <?php endforeach; endif; ?>
                </tbody>
            </table>
                </div>
    </div>

                                                                <style>.catalog-card.selected{border:2px solid #0d6efd}.catalog-card:hover{box-shadow:0 0 0 2px #e0e7ff}</style>
                                                                <script>
                                                                (function(){
                                                                    const inventoryIdInput = document.getElementById('inventory_item_id');
                                                                    const summaryLabel = document.getElementById('catalog-selected-label');
                                                                    const clearBtn = document.getElementById('clearCatalogBtn');
                                                                    const openCatalogModalBtn = document.getElementById('openCatalogModal');
                                                                    const catalogModalEl = document.getElementById('catalogModal');
                                                                    const catalogList = document.getElementById('catalogList');
                                                                    const recentList = document.getElementById('recentList');
                                                                    const recentContainer = document.getElementById('recentContainer');
                                                                    const catSearch = document.getElementById('catSearch');
                                                                    const catCategory = document.getElementById('catCategory');
                                                                    const catSubcategory = document.getElementById('catSubcategory');
                                                                    const showRecentToggle = document.getElementById('showRecentToggle');
                                                                    let catalogData = []; let recentData = []; let catalogLoaded = false;
                                                                    const fMap = {
                                                                        item_name: document.getElementById('rg-item_name'),
                                                                        brand: document.getElementById('rg-brand'),
                                                                        variant: document.getElementById('rg-variant'),
                                                                        sku: document.getElementById('rg-sku'),
                                                                        category: document.getElementById('rg-category'),
                                                                        price: document.getElementById('rg-price'),
                                                                        unit: document.getElementById('rg-unit'),
                                                                        priceDisplay: document.getElementById('rg-price-display'),
                                                                        totalDisplay: document.getElementById('rg-total-display'),
                                                                        qtyInput: document.querySelector('input[name="quantity"]')
                                                                    };
                                                                    function recomputeTotal(){
                                                                        if (!fMap.totalDisplay) return;
                                                                        const qty = parseFloat((fMap.qtyInput && fMap.qtyInput.value) ? fMap.qtyInput.value : '0') || 0;
                                                                        const price = parseFloat((fMap.price && fMap.price.value) ? fMap.price.value : '0') || 0;
                                                                        fMap.totalDisplay.value = (qty * price).toFixed(2);
                                                                    }
                                                                    function escapeHtml(s){ return (s||'').replace(/[&<>"']/g,c=>({ '&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;','\'':'&#39;' }[c])); }
                                                                    function togglePackingVisibility(cat, subcat, name){
                                                                        const wrap = document.getElementById('packing-type-wrapper');
                                                                        if (!wrap) return;
                                                                        const isRice = /rice/i.test(name) || /rice/i.test(cat) || /rice/i.test(subcat);
                                                                        wrap.style.display = isRice ? 'block' : 'none';
                                                                        if (!isRice) {
                                                                            const sel = document.getElementById('packing-type-select');
                                                                            if (sel) sel.value='';
                                                                        }
                                                                    }
                                                                    function selectCatalogItem(item){
                                                                        if (!item) return;
                                                                        const price = item.price_per_unit || 0;
                                                                        const type = item.goods_type || '';
                                                                        const unit = item.unit || '';
                                                                        const cat = item.category || '';
                                                                        const subcat = item.subcategory || '';
                                                                        const nameParts=[item.item_name];
                                                                        if(item.brand) nameParts.push(item.brand);
                                                                        if(item.variant) nameParts.push(item.variant);
                                                                        if(item.unit_size) nameParts.push('('+item.unit_size+')');
                                                                        const display=nameParts.join(' - ');
                                                                        inventoryIdInput.value = item.id;
                                                                        if (summaryLabel) summaryLabel.textContent = display;
                                                                        if (fMap.item_name) fMap.item_name.value = display;
                                                                        if (fMap.brand) fMap.brand.value = item.brand || '';
                                                                        if (fMap.variant) fMap.variant.value = item.variant || '';
                                                                        if (fMap.sku) fMap.sku.value = item.sku || '';
                                                                        if (fMap.category) fMap.category.value = type;
                                                                        if (fMap.price) fMap.price.value = price;
                                                                        if (fMap.unit) fMap.unit.value = unit;
                                                                        if (fMap.priceDisplay) fMap.priceDisplay.value = parseFloat(price).toFixed(2);
                                                                        togglePackingVisibility(cat, subcat, item.item_name || '');
                                                                        recomputeTotal();
                                                                        if (catalogModalEl) {
                                                                            const inst = bootstrap.Modal.getInstance(catalogModalEl);
                                                                            if (inst) inst.hide();
                                                                        }
                                                                    }
                                                                    function highlightSelected(){
                                                                        const currentId = parseInt(inventoryIdInput.value||'0',10);
                                                                        document.querySelectorAll('.catalog-card.selected').forEach(el=>el.classList.remove('selected'));
                                                                        if(!currentId) return;
                                                                        catalogList.querySelectorAll('.catalog-card').forEach(card=>{
                                                                            if (parseInt(card.getAttribute('data-id')||'0',10)===currentId){ card.classList.add('selected'); }
                                                                        });
                                                                    }
                                                                    function renderCatalog(){
                                                                        catalogList.innerHTML='';
                                                                        const term=(catSearch.value||'').toLowerCase();
                                                                        const catSel=catCategory.value; const subSel=catSubcategory.value;
                                                                        const filtered=catalogData.filter(it=>{
                                                                            if(catSel && (it.category||'')!==catSel) return false;
                                                                            if(subSel && (it.subcategory||'')!==subSel) return false;
                                                                            if(term){
                                                                                const hay=[it.item_name,it.brand,it.variant,it.unit_size,it.sku].filter(Boolean).join(' ').toLowerCase();
                                                                                if(!hay.includes(term)) return false;
                                                                            }
                                                                            return true;
                                                                        });
                                                                        if(!filtered.length){ catalogList.innerHTML='<div class="col-12 text-muted small">No items match filters.</div>'; return; }
                                                                        filtered.forEach(it=>{
                                                                            const col=document.createElement('div'); col.className='col-sm-6 col-md-4 col-lg-3';
                                                                            col.innerHTML='<div class="card h-100 shadow-sm catalog-card" data-id="'+it.id+'" style="cursor:pointer;">'+
                                                                                '<div class="card-body p-2">'+
                                                                                '<div class="fw-semibold small">'+escapeHtml(it.item_name)+'</div>'+
                                                                                '<div class="text-muted small">'+escapeHtml(it.brand||'')+' '+escapeHtml(it.variant||'')+'</div>'+
                                                                                '<div class="small">'+escapeHtml(it.unit_size||it.unit||'')+'</div>'+
                                                                                '<div class="small text-primary">₱'+Number(it.price_per_unit||0).toFixed(2)+'</div>'+
                                                                                '</div></div>';
                                                                            col.querySelector('.catalog-card').addEventListener('click',()=>selectCatalogItem(it));
                                                                            catalogList.appendChild(col);
                                                                        });
                                                                        highlightSelected();
                                                                    }
                                                                    function renderRecent(){
                                                                        recentList.innerHTML='';
                                                                        if(!recentData.length){ recentContainer.style.display='none'; return; }
                                                                        recentData.slice(0,12).forEach(it=>{
                                                                            const col=document.createElement('div'); col.className='col-auto';
                                                                            col.innerHTML='<button type="button" class="btn btn-outline-secondary btn-sm" title="'+escapeHtml(it.item_name)+'">'+escapeHtml(it.item_name.substring(0,16))+'</button>';
                                                                            col.querySelector('button').addEventListener('click',()=>selectCatalogItem(it));
                                                                            recentList.appendChild(col);
                                                                        });
                                                                    }
                                                                    function populateFilters(){
                                                                        const cats=[...new Set(catalogData.map(i=>i.category).filter(Boolean))].sort();
                                                                        catCategory.innerHTML='<option value="">All Categories</option>'+cats.map(c=>'<option>'+escapeHtml(c)+'</option>').join('');
                                                                        catSubcategory.innerHTML='<option value="">All Subcategories</option>';
                                                                        catCategory.addEventListener('change',()=>{
                                                                            const subs=[...new Set(catalogData.filter(i=>!catCategory.value||i.category===catCategory.value).map(i=>i.subcategory).filter(Boolean))].sort();
                                                                            catSubcategory.innerHTML='<option value="">All Subcategories</option>'+subs.map(s=>'<option>'+escapeHtml(s)+'</option>').join('');
                                                                            renderCatalog();
                                                                        });
                                                                        catSubcategory.addEventListener('change',renderCatalog);
                                                                    }
                                                                    async function loadCatalog(){
                                                                        if (catalogLoaded){ renderCatalog(); renderRecent(); return; }
                                                                        try {
                                                                            const r=await fetch('inventory_catalog_list.php');
                                                                            if(!r.ok) throw new Error('Load failed');
                                                                            const data=await r.json();
                                                                            if(!data.ok) throw new Error('Bad JSON');
                                                                            catalogData=data.items||[]; recentData=data.recent||[];
                                                                            populateFilters(); renderRecent(); renderCatalog(); catalogLoaded=true;
                                                                        } catch(e){ console.error(e); catalogList.innerHTML='<div class="col-12 text-danger small">Failed to load catalog.</div>'; }
                                                                    }
                                                                    // Events
                                                                    catSearch && catSearch.addEventListener('input',()=>renderCatalog());
                                                                    showRecentToggle && showRecentToggle.addEventListener('change',()=>{ recentContainer.style.display = showRecentToggle.checked ? 'block':'none'; if(showRecentToggle.checked) renderRecent(); });
                                                                    clearBtn && clearBtn.addEventListener('click',()=>{ inventoryIdInput.value=''; summaryLabel && (summaryLabel.textContent='No item selected'); fMap.item_name && (fMap.item_name.value=''); highlightSelected(); });
                                                                    if (openCatalogModalBtn && catalogModalEl){
                                                                        openCatalogModalBtn.addEventListener('click',()=>{
                                                                            const modalInst = new bootstrap.Modal(catalogModalEl);
                                                                            modalInst.show();
                                                                            loadCatalog();
                                                                        });
                                                                    }
                                                                    // Submit guard
                                                                    const formEl = document.querySelector('form[action=""]');
                                                                    if (formEl){
                                                                        formEl.addEventListener('submit',(e)=>{
                                                                            if (!inventoryIdInput.value){ e.preventDefault(); alert('Please select a catalog item before saving.'); }
                                                                        });
                                                                    }
                                                                    if (fMap.qtyInput){ fMap.qtyInput.addEventListener('input', recomputeTotal); }
                                                                })();
                                                                </script>
</div>

<script>
// Auto-open offcanvas if editing
document.addEventListener('DOMContentLoaded', () => {
  const params = new URLSearchParams(window.location.search);
    if (params.has('edit') || params.has('new')) {
    const offcanvasEl = document.getElementById('itemOffcanvas');
    const bsOffcanvas = new bootstrap.Offcanvas(offcanvasEl);
    bsOffcanvas.show();
  }
    // Bulk delete wiring
    const chkAll = document.getElementById('rg-chk-all');
    const rowChks = Array.from(document.querySelectorAll('.rg-row-chk'));
    if (chkAll && rowChks.length){
        chkAll.addEventListener('change', ()=>{ rowChks.forEach(c=>{ c.checked = chkAll.checked; }); });
    }
    const bulkForm = document.getElementById('rg-bulk-form');
    if (bulkForm){
        bulkForm.addEventListener('submit', (e)=>{
            const selected = Array.from(document.querySelectorAll('.rg-row-chk:checked')).map(c=>c.value);
            if (selected.length===0){ e.preventDefault(); alert('Please select at least one item.'); return false; }
            document.getElementById('rg-bulk-ids').value = selected.join(',');
        });
    }
    const exportForm = document.getElementById('rg-export-form');
    if (exportForm){
        exportForm.addEventListener('submit', (e)=>{
            const selected = Array.from(document.querySelectorAll('.rg-row-chk:checked')).map(c=>c.value);
            if (selected.length===0){ e.preventDefault(); alert('Please select at least one item to export.'); return false; }
            document.getElementById('rg-export-ids').value = selected.join(',');
        });
    }
});
</script>

<?php require_once __DIR__ . '/includes/footer.php'; ?>