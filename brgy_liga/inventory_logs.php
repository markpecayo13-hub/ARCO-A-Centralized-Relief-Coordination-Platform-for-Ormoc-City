<?php
require_once __DIR__ . '/includes/session.php';
require_once __DIR__ . '/../dbconnect.php';
require_once __DIR__ . '/includes/db_utils.php';
require_once __DIR__ . '/../includes/csrf.php';
liga_require_login();

$barangay = $_SESSION['brgy_barangay'] ?? '';
ensure_brgy_inventory_logs_schema($conn);
// Load catalog for selects
$conn->query("CREATE TABLE IF NOT EXISTS inventory_items (id INT PRIMARY KEY AUTO_INCREMENT, item_name VARCHAR(150) NOT NULL, brand VARCHAR(100) NULL, variant VARCHAR(100) NULL, sku VARCHAR(64) NULL, goods_type ENUM('Food','Non-Food') NOT NULL DEFAULT 'Food', category VARCHAR(100) NULL, subcategory VARCHAR(100) NULL, unit VARCHAR(40) NULL, unit_size VARCHAR(50) NULL, price_per_unit DECIMAL(10,2) NOT NULL DEFAULT 0.00, active TINYINT(1) NOT NULL DEFAULT 1)");
$catalog = [];
if ($res = $conn->query('SELECT id, item_name, brand, variant, sku, unit FROM inventory_items WHERE active=1 ORDER BY item_name')) { while($r=$res->fetch_assoc()) $catalog[]=$r; }

// Flash helpers
function liga_set_flash($t,$m){ $_SESSION['liga_flash']=['t'=>$t,'m'=>$m]; }
function liga_get_flash(){ $f=$_SESSION['liga_flash']??null; unset($_SESSION['liga_flash']); return $f; }

// Handle POST
if ($_SERVER['REQUEST_METHOD']==='POST') {
  if (!csrf_validate($_POST['csrf_token'] ?? '')) { liga_set_flash('danger','Security check failed.'); header('Location: inventory_logs.php'); exit; }
  $action = $_POST['action'] ?? '';
  if ($action==='add_log') {
    $item_type = $_POST['item_type'] ?? 'catalog';
    $inventory_item_id = (int)($_POST['inventory_item_id'] ?? 0);
    $item_name = trim($_POST['item_name'] ?? '');
    $custom_item_name = trim($_POST['custom_item_name'] ?? '');
    $custom_brand = trim($_POST['custom_brand'] ?? '');
    $custom_variant = trim($_POST['custom_variant'] ?? '');
    $custom_goods_type = trim($_POST['custom_goods_type'] ?? 'Food');
    $custom_category = trim($_POST['custom_category'] ?? '');
    $custom_subcategory = trim($_POST['custom_subcategory'] ?? '');
    $custom_unit = trim($_POST['custom_unit'] ?? '');
    $custom_unit_size = trim($_POST['custom_unit_size'] ?? '');
    $custom_price_per_unit = trim($_POST['custom_price_per_unit'] ?? '');
    $sku = trim($_POST['sku'] ?? '');
    // Handle unit dropdown+other for add log
    $unit = '';
    if (isset($_POST['unit_select'])) {
      if ($_POST['unit_select'] === 'other') {
        $unit = trim($_POST['unit_other'] ?? '');
      } else {
        $unit = trim($_POST['unit_select'] ?? '');
      }
    } else {
      $unit = trim($_POST['unit'] ?? '');
    }
    $delta = (int)($_POST['delta'] ?? 0);
    $note = trim($_POST['note'] ?? '');
    $source = trim($_POST['source'] ?? 'Barangay');
    if ($item_type === 'catalog' && $inventory_item_id>0) {
      if ($st=$conn->prepare('SELECT item_name, sku, unit FROM inventory_items WHERE id=?')){ $st->bind_param('i',$inventory_item_id); $st->execute(); $ci=$st->get_result()->fetch_assoc(); if($ci){ $item_name=$ci['item_name']; $sku=$ci['sku']??''; $unit = $unit!=='' ? $unit : ($ci['unit']??''); }}
    } elseif ($item_type === 'custom') {
      $item_name = $custom_item_name;
      $inventory_item_id = 0;
      $sku = '';
      $unit = $custom_unit;
      $note = "Brand: $custom_brand | Variant: $custom_variant | Type: $custom_goods_type | Category: $custom_category | Subcategory: $custom_subcategory | Unit Size: $custom_unit_size | Price/Unit: $custom_price_per_unit" . ($note ? " | Note: $note" : '');
      $source = 'Barangay'; // Always label custom items as Barangay
    }
    if ($item_name==='') { liga_set_flash('danger','Item name is required.'); header('Location: inventory_logs.php'); exit; }
    if ($delta===0) { liga_set_flash('danger','Delta cannot be zero.'); header('Location: inventory_logs.php'); exit; }
    $st=$conn->prepare('INSERT INTO brgy_inventory_logs (barangay_name, inventory_item_id, item_name, sku, unit, delta, note, source) VALUES (?,?,?,?,?,?,?,?)');
    $st->bind_param('sisssiss', $barangay, $inventory_item_id, $item_name, $sku, $unit, $delta, $note, $source); $st->execute();
    liga_set_flash('success','Log added.'); header('Location: inventory_logs.php'); exit;
  } elseif ($action==='delete_log') {
    $log_id = (int)($_POST['log_id'] ?? 0);
    if ($log_id > 0) {
      $st = $conn->prepare('DELETE FROM brgy_inventory_logs WHERE id=? AND barangay_name=?');
      if ($st === false) {
        liga_set_flash('danger','Delete prepare failed: ' . $conn->error);
        header('Location: inventory_logs.php'); exit;
      }
      $st->bind_param('is', $log_id, $barangay);
      if (!$st->execute()) {
        liga_set_flash('danger','Delete execute failed: ' . $st->error);
      } else {
        liga_set_flash('success','Log deleted.');
      }
      $st->close();
    }
    header('Location: inventory_logs.php'); exit;
  } elseif ($action==='edit_log') {
    $log_id = (int)($_POST['log_id'] ?? 0);
    $item_name = trim($_POST['item_name'] ?? '');
    $sku = trim($_POST['sku'] ?? '');
    // Handle unit dropdown+other for edit log
    $unit = '';
    if (isset($_POST['unit_select'])) {
      if ($_POST['unit_select'] === 'other') {
        $unit = trim($_POST['unit_other'] ?? '');
      } else {
        $unit = trim($_POST['unit_select'] ?? '');
      }
    } else {
      $unit = trim($_POST['unit'] ?? '');
    }
    $delta = (int)($_POST['delta'] ?? 0);
    $source = trim($_POST['source'] ?? 'Barangay');
    $note = trim($_POST['note'] ?? '');
    if ($log_id > 0 && $item_name !== '' && $delta !== 0) {
      $st = $conn->prepare('UPDATE brgy_inventory_logs SET item_name=?, sku=?, unit=?, delta=?, source=?, note=? WHERE id=? AND barangay_name=?');
      $st->bind_param('ssssssis', $item_name, $sku, $unit, $delta, $source, $note, $log_id, $barangay);
      $st->execute();
      liga_set_flash('success','Log updated.');
    }
    header('Location: inventory_logs.php'); exit;
  }
  liga_set_flash('danger','Unknown action.'); header('Location: inventory_logs.php'); exit;
}

// Filters
$q = trim($_GET['q'] ?? '');
$from = trim($_GET['from'] ?? '');
$to = trim($_GET['to'] ?? '');

$where = ['barangay_name = ?']; $params=[&$barangay]; $types='s';
if ($q!==''){ $like='%'.$q.'%'; $where[]='(item_name LIKE ? OR sku LIKE ? OR note LIKE ?)'; $params[]=&$like; $params[]=&$like; $params[]=&$like; $types.='sss'; }
if ($from!==''){ $where[]='DATE(created_at) >= ?'; $params[]=&$from; $types.='s'; }
if ($to!==''){ $where[]='DATE(created_at) <= ?'; $params[]=&$to; $types.='s'; }
$whereSql = 'WHERE '.implode(' AND ',$where);


$logs=[];
if ($st=$conn->prepare("SELECT id, inventory_item_id, item_name, sku, unit, delta, note, source, DATE_FORMAT(created_at,'%Y-%m-%d %H:%i') as created_at FROM brgy_inventory_logs $whereSql ORDER BY created_at DESC LIMIT 200")){
  $st->bind_param($types, ...$params); $st->execute(); $res=$st->get_result();
  while($r=$res->fetch_assoc()) {
    // If this log is from catalog, fetch catalog details
    if (!empty($r['inventory_item_id']) && $r['inventory_item_id'] > 0) {
      $catSt = $conn->prepare('SELECT brand, variant, goods_type, category, subcategory, unit_size, price_per_unit FROM inventory_items WHERE id=?');
      $catSt->bind_param('i', $r['inventory_item_id']);
      $catSt->execute();
      $catRes = $catSt->get_result();
      if ($catRow = $catRes->fetch_assoc()) {
        $r['brand'] = $catRow['brand'] ?? '';
        $r['variant'] = $catRow['variant'] ?? '';
        $r['type'] = $catRow['goods_type'] ?? '';
        $r['category'] = $catRow['category'] ?? '';
        $r['subcategory'] = $catRow['subcategory'] ?? '';
        $r['unit_size'] = $catRow['unit_size'] ?? '';
        $r['price_per_unit'] = $catRow['price_per_unit'] ?? '';
      }
      $catSt->close();
    }
    $logs[] = $r;
  }
  $st->close();
}

$stock=[]; if ($st=$conn->prepare("SELECT item_name, sku, unit, SUM(delta) qty FROM brgy_inventory_logs WHERE barangay_name=? GROUP BY item_name, sku, unit ORDER BY item_name")){
  $st->bind_param('s',$barangay); $st->execute(); $res=$st->get_result(); while($r=$res->fetch_assoc()) $stock[]=$r; $st->close();
}

?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<title>Inventory Logs — <?= htmlspecialchars($barangay) ?></title>
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet" />
<link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css" rel="stylesheet" />
<style>
  body {
    background: linear-gradient(120deg, #e0e7ff 0%, #f8fafc 100%);
    min-height: 100vh;
  }
  .navbar-gradient {
    background: linear-gradient(90deg, #4f46e5 0%, #764ba2 100%) !important;
  }
  .inv-card {
    box-shadow: 0 4px 24px rgba(102,126,234,0.08), 0 1.5px 6px rgba(118,75,162,0.06);
    border-radius: 18px;
    border: none;
    background: #fff;
  }
  .inv-header {
    background: linear-gradient(90deg, #667eea 0%, #764ba2 100%);
    color: #fff;
    border-radius: 18px 18px 0 0;
    padding: 1rem 1.5rem;
    margin-bottom: 0;
  }
  .inv-table th {
    background: #eef2ff;
    color: #4f46e5;
    font-weight: 600;
    border-top: none;
  }
  .inv-table td {
    vertical-align: middle;
  }
  .inv-table tr:hover {
    background: #f3f4f6;
  }
</style>
</head>
<body class="bg-light">
  <div class="container py-4">
    <div class="row mb-3">
      <div class="col-lg-8 d-flex align-items-center gap-2 flex-wrap">
        <a href="dashboard.php" class="btn btn-outline-secondary"><i class="fa fa-arrow-left me-1"></i>Back to Dashboard</a>
        <h3 class="mb-0 fw-bold text-primary"><i class="fa fa-clipboard-list me-2"></i>Inventory Logs — <?= htmlspecialchars($barangay) ?></h3>
      </div>
      <div class="col-lg-4 d-flex justify-content-lg-end align-items-center gap-2 mt-3 mt-lg-0">
        <button class="btn btn-primary" data-bs-toggle="offcanvas" data-bs-target="#addLog"><i class="fa fa-plus me-1"></i>Add Log</button>
      </div>
    </div>
    <?php if($f=liga_get_flash()): ?><div class="alert alert-<?= $f['t']==='success'?'success':'danger' ?>"><?= htmlspecialchars($f['m']) ?></div><?php endif; ?>
    <form class="card card-body mb-3" method="GET">
      <div class="row g-2 align-items-end">
        <div class="col-md-4"><label class="form-label">Search</label><input class="form-control" name="q" value="<?= htmlspecialchars($q) ?>" placeholder="Item, SKU, note"></div>
        <div class="col-md-3"><label class="form-label">From</label><input type="date" class="form-control" name="from" value="<?= htmlspecialchars($from) ?>"></div>
        <div class="col-md-3"><label class="form-label">To</label><input type="date" class="form-control" name="to" value="<?= htmlspecialchars($to) ?>"></div>
        <div class="col-md-2"><button class="btn btn-outline-primary w-100"><i class="fa fa-search me-1"></i>Filter</button></div>
      </div>
    </form>

    <div class="row g-3">
      <div class="col-lg-7">
        <div class="inv-card card mb-4">
          <div class="inv-header d-flex justify-content-between align-items-center">
            <h5 class="mb-0"><i class="fa fa-clipboard-list me-2"></i>Recent Transactions</h5>
          </div>
          <div class="card-body p-0">
            <div class="table-responsive">
              <table class="inv-table table table-hover align-middle text-center mb-0">
                <thead>
                  <tr>
                    <th>Date</th>
                    <th>Item</th>
                    <th>Delta</th>
                    <th>Source</th>
                    <th>Actions</th>
                  </tr>
                </thead>
                <tbody>
                  <?php if(empty($logs)): ?>
                  <tr><td colspan="6" class="text-center text-muted p-3">No logs yet.</td></tr>
                  <?php else: foreach($logs as $row): ?>
                  <?php
                  // Parse details for modal: from catalog or custom note
                  $brand = $variant = $type = $category = $subcategory = $unit_size = $price_per_unit = '';
                  if (!empty($row['inventory_item_id']) && $row['inventory_item_id'] > 0) {
                    // Catalog item: use fetched catalog details
                    $brand = $row['brand'] ?? '';
                    $variant = $row['variant'] ?? '';
                    $type = $row['type'] ?? '';
                    $category = $row['category'] ?? '';
                    $subcategory = $row['subcategory'] ?? '';
                    $unit_size = $row['unit_size'] ?? '';
                    $price_per_unit = $row['price_per_unit'] ?? '';
                  } elseif (($row['source'] ?? '') === 'Barangay' && strpos($row['note'] ?? '', 'Brand:') !== false) {
                    // Custom item: parse from note
                    $noteParts = explode('|', $row['note']);
                    foreach ($noteParts as $part) {
                      $kv = explode(':', $part, 2);
                      if (count($kv) == 2) {
                        $key = trim($kv[0]);
                        $val = trim($kv[1]);
                        switch (strtolower($key)) {
                          case 'brand': $brand = $val; break;
                          case 'variant': $variant = $val; break;
                          case 'type': $type = $val; break;
                          case 'category': $category = $val; break;
                          case 'subcategory': $subcategory = $val; break;
                          case 'unit size': $unit_size = $val; break;
                          case 'price/unit': $price_per_unit = $val; break;
                        }
                      }
                    }
                  }
                  $modalId = 'logDetailsModal' . $row['id'];
                  ?>
                  <tr>
                    <td><?= htmlspecialchars($row['created_at']) ?></td>
                    <td><?= htmlspecialchars($row['item_name']) ?></td>
                    <td class="fw-semibold <?= ($row['delta']>=0)?'text-success':'text-danger' ?>"><?= ($row['delta']>=0?'+':'') . (int)$row['delta'] ?></td>
                    <td><?= htmlspecialchars($row['source'] ?? 'Barangay') ?></td>
                    <td>
                      <button type="button" class="btn btn-sm btn-outline-info" data-bs-toggle="modal" data-bs-target="#<?= $modalId ?>">
                        <i class="fa fa-eye"></i> View Details
                      </button>
                      <button type="button" class="btn btn-sm btn-outline-primary" data-bs-toggle="modal" data-bs-target="#editLogModal<?= $row['id'] ?>">
                        <i class="fa fa-edit"></i> Edit
                      </button>
                      <form method="POST" action="" style="display:inline" onsubmit="return confirm('Are you sure you want to delete this log?');">
                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrf_token()) ?>">
                        <input type="hidden" name="action" value="delete_log">
                        <input type="hidden" name="log_id" value="<?= (int)$row['id'] ?>">
                        <button type="submit" class="btn btn-sm btn-outline-danger"><i class="fa fa-trash"></i> Delete</button>
                      </form>
                      <!-- Details Modal -->
                      <div class="modal fade" id="<?= $modalId ?>" tabindex="-1" aria-labelledby="<?= $modalId ?>Label" aria-hidden="true">
                        <div class="modal-dialog modal-dialog-centered">
                          <div class="modal-content">
                            <div class="modal-header">
                              <h5 class="modal-title" id="<?= $modalId ?>Label">Inventory Log Details</h5>
                              <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                            </div>
                            <div class="modal-body">
                              <ul class="list-group list-group-flush">
                                <li class="list-group-item"><strong>Date:</strong> <?= htmlspecialchars($row['created_at']) ?></li>
                                <li class="list-group-item"><strong>Item:</strong> <?= htmlspecialchars($row['item_name']) ?></li>
                                <li class="list-group-item"><strong>Brand:</strong> <?= htmlspecialchars($brand) ?></li>
                                <li class="list-group-item"><strong>Variant:</strong> <?= htmlspecialchars($variant) ?></li>
                                <li class="list-group-item"><strong>Type:</strong> <?= htmlspecialchars($type) ?></li>
                                <li class="list-group-item"><strong>Category:</strong> <?= htmlspecialchars($category) ?></li>
                                <li class="list-group-item"><strong>Subcategory:</strong> <?= htmlspecialchars($subcategory) ?></li>
                                <li class="list-group-item"><strong>SKU:</strong> <?= htmlspecialchars($row['sku'] ?? '') ?></li>
                                <li class="list-group-item"><strong>Unit:</strong> <?= htmlspecialchars($row['unit'] ?? '') ?></li>
                                <li class="list-group-item"><strong>Unit Size:</strong> <?= htmlspecialchars($unit_size) ?></li>
                                <li class="list-group-item"><strong>Price/Unit:</strong> <?= htmlspecialchars($price_per_unit) ?></li>
                                <li class="list-group-item"><strong>Delta:</strong> <span class="fw-semibold <?= ($row['delta']>=0)?'text-success':'text-danger' ?>"><?= ($row['delta']>=0?'+':'') . (int)$row['delta'] ?></span></li>
                                <li class="list-group-item"><strong>Source:</strong> <?= htmlspecialchars($row['source'] ?? 'Barangay') ?></li>
                                <li class="list-group-item"><strong>Note:</strong> <?= htmlspecialchars($row['note'] ?? '') ?></li>
                              </ul>
                            </div>
                          </div>
                        </div>
                      </div>
                      <!-- Edit Modal (basic, for demonstration) -->
                      <div class="modal fade" id="editLogModal<?= $row['id'] ?>" tabindex="-1" aria-labelledby="editLogModalLabel<?= $row['id'] ?>" aria-hidden="true">
                        <div class="modal-dialog">
                          <div class="modal-content">
                            <form method="POST" action="">
                              <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrf_token()) ?>">
                              <input type="hidden" name="action" value="edit_log">
                              <input type="hidden" name="log_id" value="<?= (int)$row['id'] ?>">
                              <div class="modal-header">
                                <h5 class="modal-title" id="editLogModalLabel<?= $row['id'] ?>">Edit Inventory Log</h5>
                                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                              </div>
                              <div class="modal-body">
                                <div class="mb-2"><label class="form-label">Item Name</label><input class="form-control" name="item_name" value="<?= htmlspecialchars($row['item_name']) ?>" required></div>
                                <div class="mb-2"><label class="form-label">SKU</label><input class="form-control" name="sku" value="<?= htmlspecialchars($row['sku'] ?? '') ?>"></div>
                                <div class="mb-2">
                                  <label class="form-label">Unit</label>
                                  <?php $commonUnits=['pcs','packs','kg','g','L','mL','boxes','sacks','bottles']; $uval=trim($row['unit'] ?? ''); $isOther=($uval===''||!in_array($uval,$commonUnits,true)); ?>
                                  <select name="unit_select" class="form-select edit-unit-select">
                                    <option value="">(none)</option>
                                    <?php foreach($commonUnits as $u): ?>
                                      <option value="<?= htmlspecialchars($u) ?>" <?= (!$isOther && $uval===$u)?'selected':'' ?>><?= htmlspecialchars($u) ?></option>
                                    <?php endforeach; ?>
                                    <option value="other" <?= $isOther?'selected':'' ?>>Other…</option>
                                  </select>
                                  <input type="text" name="unit_other" class="form-control mt-2 edit-unit-other" placeholder="Type unit" value="<?= $isOther?htmlspecialchars($uval):'' ?>" style="<?= $isOther?'':'display:none;' ?>" pattern="^[A-Za-z][A-Za-z\s\-\/]*$">
                                </div>
                                <?php if (($row['source'] ?? '') === 'Barangay' && strpos($row['note'] ?? '', 'Brand:') !== false): ?>
                                  <div class="mb-2"><label class="form-label">Brand</label><input class="form-control" name="edit_brand" value="<?= htmlspecialchars($brand) ?>"></div>
                                  <div class="mb-2"><label class="form-label">Variant</label><input class="form-control" name="edit_variant" value="<?= htmlspecialchars($variant) ?>"></div>
                                  <div class="mb-2"><label class="form-label">Type</label><input class="form-control" name="edit_type" value="<?= htmlspecialchars($type) ?>"></div>
                                  <div class="mb-2"><label class="form-label">Category</label><input class="form-control" name="edit_category" value="<?= htmlspecialchars($category) ?>"></div>
                                  <div class="mb-2"><label class="form-label">Subcategory</label><input class="form-control" name="edit_subcategory" value="<?= htmlspecialchars($subcategory) ?>"></div>
                                  <div class="mb-2"><label class="form-label">Unit Size</label><input class="form-control" name="edit_unit_size" value="<?= htmlspecialchars($unit_size) ?>"></div>
                                  <div class="mb-2"><label class="form-label">Price/Unit</label><input class="form-control" name="edit_price_per_unit" value="<?= htmlspecialchars($price_per_unit) ?>"></div>
                                <?php endif; ?>
                                <div class="mb-2"><label class="form-label">Delta</label><input type="number" class="form-control" name="delta" value="<?= (int)$row['delta'] ?>" required></div>
                                <div class="mb-2"><label class="form-label">Source</label><input class="form-control" name="source" value="<?= htmlspecialchars($row['source'] ?? '') ?>" required></div>
                                <div class="mb-2"><label class="form-label">Note</label><textarea class="form-control" name="note" rows="2"><?= htmlspecialchars($row['note'] ?? '') ?></textarea></div>
                              </div>
                              <div class="modal-footer">
                                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                                <button type="submit" class="btn btn-primary">Save Changes</button>
                              </div>
                            </form>
                          </div>
                        </div>
                      </div>
                    </td>
                  </tr>
                  <?php endforeach; endif; ?>
                </tbody>
              </table>
            </div>
          </div>
        </div>
      </div>
      <div class="col-lg-5">
        <div class="card h-100">
          <div class="card-header"><strong>Stock Summary</strong></div>
          <div class="table-responsive">
            <table class="table table-sm mb-0">
              <thead class="table-light"><tr><th>Item</th><th>SKU</th><th>Unit</th><th class="text-end">Qty</th></tr></thead>
              <tbody>
                <?php if(empty($stock)): ?>
                <tr><td colspan="4" class="text-center text-muted p-3">No stock yet.</td></tr>
                <?php else: foreach($stock as $s): ?>
                <tr>
                  <td><?= htmlspecialchars($s['item_name']) ?></td>
                  <td><?= htmlspecialchars($s['sku'] ?? '') ?></td>
                  <td><?= htmlspecialchars($s['unit'] ?? '') ?></td>
                  <td class="text-end fw-semibold"><?= number_format((int)$s['qty']) ?></td>
                </tr>
                <?php endforeach; endif; ?>
              </tbody>
            </table>
          </div>
        </div>
      </div>
    </div>
  </div>

  <div class="offcanvas offcanvas-end" tabindex="-1" id="addLog">
    <div class="offcanvas-header"><h5 class="offcanvas-title">Add Inventory Log</h5><button class="btn-close" data-bs-dismiss="offcanvas"></button></div>
    <div class="offcanvas-body">
      <form method="POST">
        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrf_token()) ?>">
        <input type="hidden" name="action" value="add_log">
        <div class="card mb-3">
          <div class="card-header bg-light"><strong>Item Type</strong></div>
          <div class="card-body">
            <div class="form-check form-check-inline">
              <input class="form-check-input" type="radio" name="item_type" id="itemTypeCatalog" value="catalog" checked>
              <label class="form-check-label" for="itemTypeCatalog">From Catalog</label>
            </div>
            <div class="form-check form-check-inline">
              <input class="form-check-input" type="radio" name="item_type" id="itemTypeCustom" value="custom">
              <label class="form-check-label" for="itemTypeCustom">Barangay Custom Item</label>
            </div>
          </div>
        </div>
        <div class="card mb-3" id="catalogItemDiv">
          <div class="card-header bg-light"><strong>Catalog Item</strong></div>
          <div class="card-body">
            <label class="form-label">Select Item</label>
            <select class="form-select" name="inventory_item_id" id="ilog-item">
              <option value="0">(Not in catalog)</option>
              <?php foreach($catalog as $ci): $label=$ci['item_name']; if(!empty($ci['brand'])) $label.=' - '.$ci['brand']; if(!empty($ci['variant'])) $label.=' - '.$ci['variant']; ?>
                <option value="<?= (int)$ci['id'] ?>" data-sku="<?= htmlspecialchars($ci['sku'] ?? '') ?>" data-unit="<?= htmlspecialchars($ci['unit'] ?? '') ?>"><?= htmlspecialchars($label) ?></option>
              <?php endforeach; ?>
            </select>
          </div>
        </div>
        <div class="card mb-3" id="customItemDiv" style="display:none;">
          <div class="card-header bg-light"><strong>Barangay Custom Item Details</strong></div>
          <div class="card-body">
            <div class="mb-3"><strong>Item Information</strong></div>
            <div class="row g-2 mb-2">
              <div class="col-md-6">
                <label class="form-label">Item Name *</label>
                <input class="form-control" name="custom_item_name" id="custom-item-name" placeholder="e.g., Rice, Canned Tuna">
                <div class="form-text">Full name of the item.</div>
              </div>
              <div class="col-md-6">
                <label class="form-label">Brand</label>
                <input class="form-control" name="custom_brand" id="custom-brand" placeholder="e.g., Lucky Me">
                <div class="form-text">Brand or manufacturer (optional).</div>
              </div>
            </div>
            <div class="row g-2 mb-2">
              <div class="col-md-6">
                <label class="form-label">Variant</label>
                <input class="form-control" name="custom_variant" id="custom-variant" placeholder="e.g., Chicken, Spicy">
                <div class="form-text">Specific variant or flavor (optional).</div>
              </div>
              <div class="col-md-6">
                <label class="form-label">Goods Type</label>
                <select class="form-select" name="custom_goods_type" id="custom-goods-type">
                  <option value="Food">Food</option>
                  <option value="Non-Food">Non-Food</option>
                </select>
                <div class="form-text">Is this a food or non-food item?</div>
              </div>
            </div>
            <div class="mb-3"><strong>Classification</strong></div>
            <div class="row g-2 mb-2">
              <div class="col-md-6">
                <label class="form-label">Category</label>
                <input class="form-control" name="custom_category" id="custom-category" placeholder="e.g., Grains, Hygiene">
                <div class="form-text">General category (optional).</div>
              </div>
              <div class="col-md-6">
                <label class="form-label">Subcategory</label>
                <input class="form-control" name="custom_subcategory" id="custom-subcategory" placeholder="e.g., Rice, Soap">
                <div class="form-text">More specific category (optional).</div>
              </div>
            </div>
            <div class="mb-3"><strong>Packing & Pricing</strong></div>
            <div class="row g-2 mb-2">
              <div class="col-md-4">
                <label class="form-label">Unit</label>
                <?php $commonUnits=['pcs','packs','kg','g','L','mL','boxes','sacks','bottles']; ?>
                <select class="form-select" name="custom_unit_select" id="custom-unit-select">
                  <option value="">(none)</option>
                  <?php foreach($commonUnits as $u): ?>
                    <option value="<?= htmlspecialchars($u) ?>"><?= htmlspecialchars($u) ?></option>
                  <?php endforeach; ?>
                  <option value="other">Other…</option>
                </select>
                <input type="text" name="custom_unit_other" id="custom-unit-other" class="form-control mt-2" placeholder="Type unit" style="display:none;" pattern="^[A-Za-z][A-Za-z\s\-\/]*$">
                <div class="form-text">How is it measured?</div>
              </div>
              <div class="col-md-4">
                <label class="form-label">Unit Size</label>
                <input class="form-control" name="custom_unit_size" id="custom-unit-size" placeholder="e.g., 1kg, 400g">
                <div class="form-text">Size per unit (optional).</div>
              </div>
              <div class="col-md-4">
                <label class="form-label">Price per Unit</label>
                <input type="number" step="0.01" min="0" class="form-control" name="custom_price_per_unit" id="custom-price-per-unit" placeholder="e.g., 25.00">
                <div class="form-text">Estimated price per unit (optional).</div>
              </div>
            </div>
          </div>
        </div>
        <div class="card mb-3">
          <div class="card-header bg-light"><strong>Log Details</strong></div>
          <div class="card-body">
            <div class="mb-3"><label class="form-label">Item Name *</label><input class="form-control" name="item_name" id="ilog-name" required readonly></div>
            <div class="row">
              <div class="col-md-6"><div class="mb-3"><label class="form-label">SKU</label><input class="form-control" name="sku" id="ilog-sku"></div></div>
              <div class="col-md-6">
                <div class="mb-3">
                  <label class="form-label">Unit</label>
                  <?php $commonUnits=['pcs','packs','kg','g','L','mL','boxes','sacks','bottles']; ?>
                  <select class="form-select" name="unit_select" id="ilog-unit-select">
                    <option value="">(none)</option>
                    <?php foreach($commonUnits as $u): ?>
                      <option value="<?= htmlspecialchars($u) ?>"><?= htmlspecialchars($u) ?></option>
                    <?php endforeach; ?>
                    <option value="other">Other…</option>
                  </select>
                  <input type="text" name="unit_other" id="ilog-unit-other" class="form-control mt-2" placeholder="Type unit" style="display:none;" pattern="^[A-Za-z][A-Za-z\s\-\/]*$">
                </div>
              </div>
            </div>
            <div class="mb-3"><label class="form-label">Quantity Change (use negative to deduct) *</label><input type="number" class="form-control" name="delta" required></div>
            <div class="mb-3"><label class="form-label">Source *</label>
              <select class="form-select" name="source" id="ilog-source" required>
                <option value="Barangay">Barangay</option>
                <option value="CSWD">CSWD</option>
                <option value="Donation">Donation</option>
                <option value="Other">Other</option>
              </select>
            </div>
            <div class="mb-3"><label class="form-label">Note</label><textarea class="form-control" name="note" rows="2"></textarea></div>
            <button class="btn btn-primary w-100" type="submit"><i class="fa fa-save me-1"></i>Add Log</button>
          </div>
        </div>
      </form>
    </div>
  </div>

  <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
  <script>
  (function(){
    const sel=document.getElementById('ilog-item');
    const name=document.getElementById('ilog-name');
    const sku=document.getElementById('ilog-sku');
    const unitSelect=document.getElementById('ilog-unit-select');
    const unitOther=document.getElementById('ilog-unit-other');
    const itemTypeCatalog = document.getElementById('itemTypeCatalog');
    const itemTypeCustom = document.getElementById('itemTypeCustom');
    const catalogDiv = document.getElementById('catalogItemDiv');
    const customDiv = document.getElementById('customItemDiv');
    const customName = document.getElementById('custom-item-name');
    function sync(){
      const sourceSelect = document.getElementById('ilog-source');
      if(itemTypeCatalog && itemTypeCatalog.checked){
        const opt=sel.options[sel.selectedIndex];
        if(!opt) return;
        if (sel.value!=='0'){
          if(name) name.value=opt.textContent.trim();
          if(sku) sku.value=opt.getAttribute('data-sku')||'';
        } else {
          if(name) name.value='';
          if(sku) sku.value='';
        }
        name.readOnly = true;
        if(sourceSelect) sourceSelect.value = 'CSWD';
      } else if(itemTypeCustom && itemTypeCustom.checked){
        if(name && customName) name.value = customName.value;
        name.readOnly = true;
        if(sourceSelect) sourceSelect.value = 'Barangay';
      }
    }
    if(sel){ sel.addEventListener('change', sync); }
    if(customName){ customName.addEventListener('input', sync); }
    function toggleType(){
      if(itemTypeCatalog && itemTypeCatalog.checked){
        catalogDiv.style.display='block';
        customDiv.style.display='none';
        name.readOnly = true;
        sync();
      } else if(itemTypeCustom && itemTypeCustom.checked){
        catalogDiv.style.display='none';
        customDiv.style.display='block';
        name.readOnly = true;
        sync();
      }
    }
    if(itemTypeCatalog) itemTypeCatalog.addEventListener('change', toggleType);
    if(itemTypeCustom) itemTypeCustom.addEventListener('change', toggleType);
    // Initial state
    toggleType();

    // Unit dropdown logic (add log)
    if(unitSelect && unitOther){
      function unitSync(){
        if(unitSelect.value==='other'){
          unitOther.style.display='';
          unitOther.required=true;
        } else {
          unitOther.style.display='none';
          unitOther.required=false;
          unitOther.value='';
        }
      }
      unitSelect.addEventListener('change', unitSync);
      unitSync();
    }

    // Unit dropdown logic (edit modals)
    document.querySelectorAll('.edit-unit-select').forEach(function(sel){
      const otherInput = sel.parentElement.querySelector('.edit-unit-other');
      function editUnitSync(){
        if(sel.value==='other'){
          otherInput.style.display='';
          otherInput.required=true;
        } else {
          otherInput.style.display='none';
          otherInput.required=false;
          otherInput.value='';
        }
      }
      sel.addEventListener('change', editUnitSync);
      editUnitSync();
    });

    // Custom unit logic (Barangay Custom Item)
    const customUnitSelect = document.getElementById('custom-unit-select');
    const customUnitOther = document.getElementById('custom-unit-other');
    if(customUnitSelect && customUnitOther){
      function customUnitSync(){
        if(customUnitSelect.value==='other'){
          customUnitOther.style.display='';
          customUnitOther.required=true;
        } else {
          customUnitOther.style.display='none';
          customUnitOther.required=false;
          customUnitOther.value='';
        }
      }
      customUnitSelect.addEventListener('change', customUnitSync);
      customUnitSync();
    }
  })();
  </script>
</body>
</html>
