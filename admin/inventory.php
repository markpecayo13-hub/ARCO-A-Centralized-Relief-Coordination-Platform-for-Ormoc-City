<?php
require_once __DIR__ . '/session.php';
admin_require_login();
require_once __DIR__ . '/../dbconnect.php';
require_once __DIR__ . '/includes/inventory.php';

// Ensure schemas and attempt initial migration once only (guarded by app_settings)
ensure_inventory_items_schema($conn);
migrate_relief_goods_to_inventory_items($conn, false);
// Ensure relief_goods has normalized columns when we seed or set initial stock
ensure_relief_goods_enhanced_schema($conn);
ensure_relief_goods_classification_schema($conn);
ensure_relief_goods_inventory_fk($conn);
// Determine if legacy seeding should be offered (only when catalog empty and not seeded)
$invCountRes = $conn->query('SELECT COUNT(*) AS c FROM inventory_items');
$invCount = (int)($invCountRes && ($row=$invCountRes->fetch_assoc()) ? $row['c'] : 0);
$seededFlag = app_setting_get($conn,'inventory_seeded')==='1';
$allowLegacySeed = ($invCount===0 && !$seededFlag);

// Flash helpers
function inv_set_flash($t,$m){ $_SESSION['inv_flash']=['t'=>$t,'m'=>$m]; }
function inv_get_flash(){ $f=$_SESSION['inv_flash']??null; unset($_SESSION['inv_flash']); return $f; }

// Validation helper
function validate_inventory_item(array $data): array {
    $errors = [];
    if (trim($data['item_name'] ?? '') === '') $errors[] = 'Item name is required';
    $type = $data['goods_type'] ?? '';
    if (!in_array($type,['Food','Non-Food'], true)) $errors[] = 'Goods type must be Food or Non-Food';
    $price = (float)($data['price_per_unit'] ?? 0);
    if ($price < 0) $errors[] = 'Price per unit must be non-negative';
    $unit = trim($data['unit'] ?? '');
    if ($unit !== '' && !preg_match('/^[A-Za-z][A-Za-z\s\-\/]*$/', $unit)) $errors[] = 'Unit may only contain letters, spaces, dashes, slashes';
    $sku = trim($data['sku'] ?? '');
    if ($sku !== '' && strlen($sku) > 64) $errors[] = 'SKU too long (max 64)';
    return $errors;
}

// Handle POST (PRG pattern)
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';
    if (!csrf_validate($_POST['csrf_token'] ?? '')) {
        inv_set_flash('danger','Security check failed.'); header('Location: inventory.php'); exit;
    }
    try {
        if ($action === 'save') {
            $id = (int)($_POST['id'] ?? 0);
            $item_name = trim($_POST['item_name'] ?? '');
            $brand = trim($_POST['brand'] ?? '');
            $variant = trim($_POST['variant'] ?? '');
            $sku = trim($_POST['sku'] ?? '');
            $goods_type = trim($_POST['goods_type'] ?? 'Food');
            $category = trim($_POST['category'] ?? '');
            $subcategory = trim($_POST['subcategory'] ?? '');
            $unitSel = trim($_POST['unit'] ?? '');
            $unitOther = trim($_POST['unit_other'] ?? '');
            $unit = ($unitSel === 'other') ? $unitOther : $unitSel;
            $unit_size = trim($_POST['unit_size'] ?? '');
            $price = (float)($_POST['price_per_unit'] ?? 0);
            $active = isset($_POST['active']) ? 1 : 0;

            $data = compact('item_name','brand','variant','sku','goods_type','category','subcategory','unit','unit_size','price');
            $errors = validate_inventory_item($data);
            if ($errors) {
                $_SESSION['inv_form_errors']=$errors; $_SESSION['inv_form_old']=$data+['id'=>$id,'active'=>$active];
                inv_set_flash('danger','Please correct the errors below.');
                header('Location: inventory.php'.($id?('?edit='.$id):'?new=1')); exit;
            }

            if ($id > 0) {
              $stmt = $conn->prepare('UPDATE inventory_items SET item_name=?, brand=NULLIF(?,""), variant=NULLIF(?,""), sku=NULLIF(?,""), goods_type=?, category=NULLIF(?,""), subcategory=NULLIF(?,""), unit=NULLIF(?,""), unit_size=NULLIF(?,""), price_per_unit=?, active=? WHERE id=?');
                // Types: 9 strings, 1 double, 2 integers
                $stmt->bind_param('sssssssssdii', $item_name,$brand,$variant,$sku,$goods_type,$category,$subcategory,$unit,$unit_size,$price,$active,$id);
                $stmt->execute();
                inv_set_flash('success','Inventory item updated.');
            } else {
              $stmt = $conn->prepare('INSERT INTO inventory_items (item_name, brand, variant, sku, goods_type, category, subcategory, unit, unit_size, price_per_unit, active) VALUES (?,?,?,?,?,?,?,?,?,?,?)');
                // Types: 9 strings, 1 double, 1 integer
                $stmt->bind_param('sssssssssdi', $item_name,$brand,$variant,$sku,$goods_type,$category,$subcategory,$unit,$unit_size,$price,$active);
                $stmt->execute();
                $newItemId = $conn->insert_id;
                // Handle optional initial quantity when creating a new item
                $initialQty = (int)($_POST['initial_quantity'] ?? 0);
                if ($initialQty > 0) {
                    $qtyCol = get_goods_qty_col($conn);
                    // Insert a stock row in relief_goods using normalized attributes
                    $sql = "INSERT INTO relief_goods (item_name, brand, variant, sku, category, subcategory, unit, unit_size, price_per_unit, inventory_item_id, `{$qtyCol}`) VALUES (?,?,?,?,?,?,?,?,?,?,?)";
                    $ins = $conn->prepare($sql);
                    // Types: 8 strings, 1 double, 2 integers
                    $ins->bind_param('ssssssssdii', $item_name,$brand,$variant,$sku,$category,$subcategory,$unit,$unit_size,$price,$newItemId,$initialQty);
                    $ins->execute();
                    $reliefGoodId = $conn->insert_id;
                    // Recompute status (if minimum_stock exists) and sync valuation; log tx
                    if (column_exists($conn, 'relief_goods', 'minimum_stock')) { recompute_item_status($conn, (int)$reliefGoodId); }
                    log_inventory_transaction($conn, (int)$reliefGoodId, (int)$initialQty, 'initial', 'Initial stock on create');
                    sync_inventory_master_for_item($conn, (int)$reliefGoodId);
                }
                inv_set_flash('success','Inventory item created.'.($initialQty>0?" Added initial stock of {$initialQty}.":""));
            }
            // Optional return to preserve current view/filters
            $ret = trim($_POST['return'] ?? '');
            if ($ret !== '' && strpos($ret, 'view=') !== false) { header('Location: '.'inventory.php?'.$ret); exit; }
            header('Location: inventory.php'); exit;
        }
          if ($action === 'delete') {
            $id = (int)($_POST['id'] ?? 0);
            if ($id <= 0) { inv_set_flash('danger','Invalid id'); header('Location: inventory.php'); exit; }
            $stmt = $conn->prepare('DELETE FROM inventory_items WHERE id=?');
            $stmt->bind_param('i',$id); $stmt->execute();
            inv_set_flash('success','Item deleted.');
            $ret = trim($_POST['return'] ?? '');
            if ($ret !== '' && strpos($ret,'view=') !== false) { header('Location: '.'inventory.php?'.$ret); exit; }
            header('Location: inventory.php'); exit;
          }
          if ($action === 'bulk_delete') {
            $ids = [];
            if (isset($_POST['ids']) && is_array($_POST['ids'])) { $ids = $_POST['ids']; }
            elseif (isset($_POST['ids_csv'])) { $ids = explode(',', $_POST['ids_csv']); }
            $ids = array_values(array_unique(array_filter(array_map('intval', $ids), function($v){ return $v>0; })));
            if (empty($ids)) { inv_set_flash('danger','No items selected for deletion.'); $ret=trim($_POST['return']??''); if($ret && strpos($ret,'view=')!==false){ header('Location: '.'inventory.php?'.$ret); exit; } header('Location: inventory.php'); exit; }
            $stmt = $conn->prepare('DELETE FROM inventory_items WHERE id=?');
            foreach ($ids as $did) { $stmt->bind_param('i', $did); $stmt->execute(); }
            inv_set_flash('success', 'Deleted '.count($ids).' item(s).');
            $ret = trim($_POST['return'] ?? '');
            if ($ret !== '' && strpos($ret,'view=') !== false) { header('Location: '.'inventory.php?'.$ret); exit; }
            header('Location: inventory.php'); exit;
        }
        if ($action === 'seed') {
          // Manual on-demand seeding from relief_goods (force reseed)
          migrate_relief_goods_to_inventory_items($conn, true);
          inv_set_flash('success','Seeded catalog from Relief Goods.'); header('Location: inventory.php'); exit;
        }
        
        inv_set_flash('danger','Unknown action.'); header('Location: inventory.php'); exit;
    } catch (Throwable $e) {
        inv_set_flash('danger','Server error: '.$e->getMessage()); header('Location: inventory.php'); exit;
    }
}

// Prefill edit item
$editItem=null; if (isset($_GET['edit'])) { $eid=(int)$_GET['edit']; if ($eid>0){ $st=$conn->prepare('SELECT * FROM inventory_items WHERE id=?'); $st->bind_param('i',$eid); $st->execute(); $editItem=$st->get_result()->fetch_assoc() ?: null; }}
// Compute total stock for the item being edited (if any)
$editItemTotalStock = null;
if ($editItem) {
  $qtyCol = get_goods_qty_col($conn);
  if ($st = $conn->prepare("SELECT COALESCE(SUM(`$qtyCol`),0) AS total FROM relief_goods WHERE inventory_item_id = ?")) {
    $id = (int)$editItem['id'];
    $st->bind_param('i', $id);
    $st->execute();
    $r = $st->get_result()->fetch_assoc();
    $editItemTotalStock = (int)($r['total'] ?? 0);
  }
}
$form_errors = $_SESSION['inv_form_errors'] ?? []; unset($_SESSION['inv_form_errors']);
$form_old = $_SESSION['inv_form_old'] ?? null; unset($_SESSION['inv_form_old']);

// POS-style navigation: category -> subcategory -> items
$view = ($_GET['view'] ?? 'pos') === 'table' ? 'table' : 'pos';
$q = trim($_GET['q'] ?? '');
$typeFilter = trim($_GET['type'] ?? '');
$cat = trim($_GET['cat'] ?? '');
$sub = trim($_GET['sub'] ?? '');
$qtyCol = get_goods_qty_col($conn);

// Categories with counts and total stock
$categories = [];
{
  $sql = "SELECT COALESCE(ii.category,'(Uncategorized)') AS category, COUNT(*) AS item_count, COALESCE(SUM(rg.`$qtyCol`),0) AS total_stock
          FROM inventory_items ii
          LEFT JOIN relief_goods rg ON rg.inventory_item_id = ii.id";
  $conds = [];$params=[];$types='';
  if (in_array($typeFilter,['Food','Non-Food'],true)) { $conds[]='ii.goods_type=?'; $params[]=&$typeFilter; $types.='s'; }
  if ($conds) { $sql .= ' WHERE '.implode(' AND ',$conds); }
  $sql .= " GROUP BY COALESCE(ii.category,'(Uncategorized)') ORDER BY category";
  if ($st = $conn->prepare($sql)) {
    if ($types!=='') { $st->bind_param($types, ...$params); }
    $st->execute(); $r = $st->get_result(); while($row=$r->fetch_assoc()) $categories[]=$row; $st->close();
  }
}

// Subcategories for a selected category
$subcategories = [];
if ($cat !== '') {
  $sql = "SELECT COALESCE(ii.subcategory,'(Unspecified)') AS subcategory, COUNT(*) AS item_count, COALESCE(SUM(rg.`$qtyCol`),0) AS total_stock
          FROM inventory_items ii LEFT JOIN relief_goods rg ON rg.inventory_item_id = ii.id
          WHERE COALESCE(ii.category,'(Uncategorized)') = ?";
  $params = [&$cat]; $types='s';
  if (in_array($typeFilter,['Food','Non-Food'],true)) { $sql .= ' AND ii.goods_type=?'; $params[]=&$typeFilter; $types.='s'; }
  $sql .= " GROUP BY COALESCE(ii.subcategory,'(Unspecified)') ORDER BY subcategory";
  if ($st = $conn->prepare($sql)) { $st->bind_param($types, ...$params); $st->execute(); $r=$st->get_result(); while($row=$r->fetch_assoc()) $subcategories[]=$row; $st->close(); }
}

// Items for a selected category + subcategory with total stock
$pos_items = [];
if ($cat !== '' && $sub !== '') {
  $sql = "SELECT ii.id, ii.item_name, ii.brand, ii.variant, ii.sku, ii.unit, ii.unit_size, ii.price_per_unit,
                 COALESCE(SUM(rg.`$qtyCol`),0) AS total_stock
          FROM inventory_items ii LEFT JOIN relief_goods rg ON rg.inventory_item_id = ii.id
          WHERE COALESCE(ii.category,'(Uncategorized)') = ? AND COALESCE(ii.subcategory,'(Unspecified)') = ?";
  $params=[&$cat,&$sub]; $types='ss';
  if (in_array($typeFilter,['Food','Non-Food'],true)) { $sql .= ' AND ii.goods_type=?'; $params[]=&$typeFilter; $types.='s'; }
  $sql .= " GROUP BY ii.id, ii.item_name, ii.brand, ii.variant, ii.sku, ii.unit, ii.unit_size, ii.price_per_unit ORDER BY ii.item_name";
  if ($st = $conn->prepare($sql)) { $st->bind_param($types, ...$params); $st->execute(); $r=$st->get_result(); while($row=$r->fetch_assoc()) $pos_items[]=$row; $st->close(); }
}

// Global search across items (POS mode); respects type filter
$search_items = [];
if ($view === 'pos' && $q !== '') {
  $like = '%'.$q.'%';
  $sql = "SELECT ii.id, ii.item_name, ii.brand, ii.variant, ii.sku, ii.category, ii.subcategory, ii.unit, ii.unit_size, ii.price_per_unit,
                 COALESCE(SUM(rg.`$qtyCol`),0) AS total_stock
          FROM inventory_items ii LEFT JOIN relief_goods rg ON rg.inventory_item_id = ii.id
          WHERE (ii.item_name LIKE ? OR ii.brand LIKE ? OR ii.variant LIKE ? OR ii.sku LIKE ? OR ii.category LIKE ? OR ii.subcategory LIKE ?)";
  $params=[&$like,&$like,&$like,&$like,&$like,&$like]; $types='ssssss';
  if (in_array($typeFilter,['Food','Non-Food'],true)) { $sql .= ' AND ii.goods_type=?'; $params[]=$typeFilter; $types.='s'; }
  $sql .= ' GROUP BY ii.id, ii.item_name, ii.brand, ii.variant, ii.sku, ii.category, ii.subcategory, ii.unit, ii.unit_size, ii.price_per_unit ORDER BY ii.item_name';
  if ($st = $conn->prepare($sql)) { $st->bind_param($types, ...$params); $st->execute(); $r=$st->get_result(); while($row=$r->fetch_assoc()) $search_items[]=$row; $st->close(); }
}

// Table view dataset when requested
$items = [];$page=1;$perPage=12;$offset=0;$totalPages=1;$total=0;
if ($view === 'table') {
  $where=[];$params=[];$types='';
  if ($q !== '') { $where[]='(item_name LIKE ? OR brand LIKE ? OR variant LIKE ? OR sku LIKE ? OR category LIKE ? OR subcategory LIKE ?)'; $like='%'.$q.'%'; $params[]=&$like; $params[]=&$like; $params[]=&$like; $params[]=&$like; $params[]=&$like; $params[]=&$like; $types.='ssssss'; }
  if (in_array($typeFilter,['Food','Non-Food'],true)) { $where[]='goods_type=?'; $params[]=&$typeFilter; $types.='s'; }
  $whereSql=$where?('WHERE '.implode(' AND ',$where)) : '';
  $page = max(1,(int)($_GET['page'] ?? 1)); $perPage = 12; $offset=($page-1)*$perPage;
  if ($st=$conn->prepare("SELECT COUNT(*) c FROM inventory_items $whereSql")) { if($types!=='') $st->bind_param($types,...$params); $st->execute(); $total=(int)($st->get_result()->fetch_assoc()['c']??0); }
  $totalPages = max(1,(int)ceil($total/$perPage)); if ($page>$totalPages) $page=$totalPages; $offset=($page-1)*$perPage;
  if ($st=$conn->prepare("SELECT ii.id, ii.item_name, ii.brand, ii.variant, ii.sku, ii.goods_type, ii.category, ii.subcategory, ii.unit, ii.unit_size, ii.price_per_unit, ii.active,
    (SELECT COALESCE(SUM(rg.`$qtyCol`),0) FROM relief_goods rg WHERE rg.inventory_item_id = ii.id) AS total_stock
    FROM inventory_items ii $whereSql ORDER BY ii.item_name LIMIT ? OFFSET ?")){
    $limit=$perPage; $off=$offset; if ($types!==''){ $types2=$types.'ii'; $params2=$params; $params2[]=&$limit; $params2[]=&$off; $st->bind_param($types2,...$params2);} else { $st->bind_param('ii',$limit,$off);} $st->execute(); $res=$st->get_result(); while($r=$res->fetch_assoc()) $items[]=$r; $st->close();
  }
}

require_once __DIR__ . '/includes/header.php';
?>
<div class="d-flex justify-content-between flex-wrap flex-md-nowrap align-items-center pt-3 pb-2 mb-3 border-bottom">
  <h1 class="h2 text-primary-custom"><i class="fas fa-layer-group me-2"></i>Inventory Catalog</h1>
  <div class="d-flex gap-2">
    <button class="btn btn-primary-custom" data-bs-toggle="offcanvas" data-bs-target="#invOffcanvas"><i class="fas fa-plus me-2"></i>Add Item</button>
    <?php if ($allowLegacySeed): ?>
      <form method="POST" onsubmit="return confirm('Migrate from existing Relief Goods into the catalog? This is intended as a one-time legacy migration.');">
        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrf_token()) ?>">
        <input type="hidden" name="action" value="seed">
        <button class="btn btn-outline-secondary" type="submit" title="One-time legacy migration from Relief Goods"><i class="fas fa-download me-1"></i>Migrate From Relief Goods</button>
      </form>
    <?php endif; ?>
  </div>
</div>
<?php if ($f=inv_get_flash()): ?>
<div class="alert alert-<?= $f['t']==='success'?'success':'danger' ?>"><?= htmlspecialchars($f['m']) ?></div>
<?php endif; ?>

<!-- Toolbar: view toggle + compact search/filter -->
<form class="mb-3" method="GET">
  <div class="d-flex flex-wrap gap-2 align-items-end">
    <div class="btn-group" role="group" aria-label="View toggle">
      <a class="btn btn-sm <?= $view==='pos'?'btn-primary-custom text-white':'btn-outline-primary' ?>" href="inventory.php<?= ($typeFilter||$q)?('?'.http_build_query(array_filter(['type'=>$typeFilter,'q'=>$q],'strlen'))):'' ?>"><i class="fas fa-th-large me-1"></i>Default View</a>
      <a class="btn btn-sm <?= $view==='table'?'btn-primary-custom text-white':'btn-outline-primary' ?>" href="inventory.php?view=table<?= ($typeFilter||$q)?('&'.http_build_query(array_filter(['type'=>$typeFilter,'q'=>$q],'strlen'))):'' ?>"><i class="fas fa-table me-1"></i>Table View</a>
    </div>
    <div class="ms-auto"></div>
    <div>
      <label class="form-label small d-block mb-1">Search</label>
      <input class="form-control form-control-sm" name="q" value="<?= htmlspecialchars($q) ?>" placeholder="Name, brand, SKU">
    </div>
    <div>
      <label class="form-label small d-block mb-1">Type</label>
      <select class="form-select form-select-sm" name="type">
        <?php $tf=$typeFilter; ?>
        <option value="">All</option>
        <option value="Food" <?= $tf==='Food'?'selected':'' ?>>Food</option>
        <option value="Non-Food" <?= $tf==='Non-Food'?'selected':'' ?>>Non-Food</option>
      </select>
    </div>
    <?php if ($cat!==''): ?><input type="hidden" name="cat" value="<?= htmlspecialchars($cat) ?>"><?php endif; ?>
    <?php if ($sub!==''): ?><input type="hidden" name="sub" value="<?= htmlspecialchars($sub) ?>"><?php endif; ?>
    <?php if ($view==='table'): ?><input type="hidden" name="view" value="table"><?php endif; ?>
    <div>
      <label class="form-label small d-block mb-1">&nbsp;</label>
      <button class="btn btn-sm btn-outline-primary" type="submit"><i class="fas fa-search me-1"></i>Apply</button>
      <a class="btn btn-sm btn-outline-secondary" href="inventory.php"><i class="fas fa-times me-1"></i>Clear</a>
    </div>
  </div>
  </form>

<form class="mb-3" method="GET">
  <div class="row g-2 align-items-end">
    <div class="col-sm-6 col-md-4">
      <label class="form-label">Search</label>
      <input class="form-control" name="q" value="<?= htmlspecialchars($q) ?>" placeholder="Name, brand, SKU, category">
    </div>
    <div class="col-sm-4 col-md-3">
      <label class="form-label">Type</label>
      <select class="form-select" name="type">
        <?php $tf=$typeFilter; ?>
        <option value="">All</option>
        <option value="Food" <?= $tf==='Food'?'selected':'' ?>>Food</option>
        <option value="Non-Food" <?= $tf==='Non-Food'?'selected':'' ?>>Non-Food</option>
      </select>
    </div>
    <div class="col-sm-2 col-md-2">
      <button class="btn btn-outline-primary w-100"><i class="fas fa-search me-1"></i>Filter</button>
    </div>
  </div>
</form>

<!-- POS-style navigation -->
<?php if ($view==='pos' && $q!==''): ?>
  <div class="card mb-3">
    <div class="card-header d-flex justify-content-between align-items-center"><strong>Search Results</strong><span class="text-muted small">Results: <?= count($search_items) ?><?= $typeFilter? ' • Type: '.htmlspecialchars($typeFilter):'' ?></span></div>
    <div class="card-body">
      <div class="row g-3">
        <?php if (empty($search_items)): ?>
          <div class="col-12 text-muted">No matching items.</div>
        <?php else: foreach($search_items as $it): ?>
          <div class="col-12 col-md-6 col-lg-4">
            <div class="card h-100">
              <div class="card-body d-flex flex-column">
                <div class="d-flex justify-content-between align-items-start">
                  <div>
                    <div class="fw-semibold"><?= htmlspecialchars($it['item_name']) ?></div>
                    <div class="text-muted small"><?php $meta=[]; if(!empty($it['brand'])) $meta[]=$it['brand']; if(!empty($it['variant'])) $meta[]=$it['variant']; echo htmlspecialchars(implode(' • ',$meta)); ?><?php if(!empty($it['sku'])): ?><?= $meta?' • ':'' ?>SKU: <?= htmlspecialchars($it['sku']) ?><?php endif; ?></div>
                  </div>
                  <div class="text-end">
                    <div class="badge bg-light text-dark border"><?= htmlspecialchars($it['category'] ?: '(Uncategorized)') ?> / <?= htmlspecialchars($it['subcategory'] ?: '(Unspecified)') ?></div>
                  </div>
                </div>
                <div class="d-flex justify-content-between align-items-center mt-3">
                  <div><span class="badge bg-light text-dark border">Stock: <?= number_format((int)$it['total_stock']) ?></span></div>
                  <div class="fw-semibold">₱<?= number_format((float)$it['price_per_unit'],2) ?></div>
                </div>
                <div class="mt-3 d-flex gap-2">
                  <a class="btn btn-sm btn-outline-primary" href="inventory.php?edit=<?= (int)$it['id'] ?>&open=1"><i class="fas fa-edit me-1"></i>Edit</a>
                  <?php $srch = !empty($it['sku']) ? $it['sku'] : $it['item_name']; ?>
                  <a class="btn btn-sm btn-outline-secondary" href="relief_goods.php?q=<?= urlencode($srch) ?>" target="_blank"><i class="fas fa-boxes me-1"></i>View stock entries</a>
                  <button type="button" class="btn btn-sm btn-outline-success" data-bs-toggle="modal" data-bs-target="#adjustStockModal" data-item-id="<?= (int)$it['id'] ?>" data-item-label="<?= htmlspecialchars($it['item_name']) ?>"><i class="fas fa-plus-minus me-1"></i>Adjust Stock</button>
                </div>
              </div>
            </div>
          </div>
        <?php endforeach; endif; ?>
      </div>
    </div>
  </div>
<?php elseif ($view==='pos' && $cat === '' && $sub === ''): ?>
  <div class="card">
    <?php $totCatCount = array_sum(array_map(function($x){return (int)$x['item_count'];}, $categories)); $totCatStock = array_sum(array_map(function($x){return (int)$x['total_stock'];}, $categories)); ?>
    <div class="card-header d-flex justify-content-between align-items-center"><strong>Categories</strong><span class="text-muted small">Categories: <?= count($categories) ?> • Items: <?= number_format($totCatCount) ?> • Total Stock: <?= number_format($totCatStock) ?><?= $typeFilter? ' • Type: '.htmlspecialchars($typeFilter):'' ?></span></div>
    <div class="card-body">
      <div class="row g-3">
        <?php if (empty($categories)): ?>
          <div class="col-12 text-center text-muted">No categories yet.</div>
        <?php else: foreach($categories as $c): ?>
          <div class="col-6 col-md-4 col-lg-3">
            <a href="inventory.php?cat=<?= urlencode($c['category']) ?>" class="text-decoration-none">
              <div class="card h-100">
                <div class="card-body d-flex flex-column justify-content-between">
                  <div>
                    <div class="h5 mb-1"><i class="fas fa-folder-open me-2 text-primary"></i><?= htmlspecialchars($c['category']) ?></div>
                    <div class="text-muted small">Items: <?= (int)$c['item_count'] ?></div>
                  </div>
                  <div class="mt-2"><span class="badge bg-light text-dark border">Total Stock: <?= number_format((int)$c['total_stock']) ?></span></div>
                </div>
              </div>
            </a>
          </div>
        <?php endforeach; endif; ?>
      </div>
    </div>
  </div>
<?php elseif ($view==='pos' && $cat !== '' && $sub === ''): ?>
  <div class="d-flex align-items-center mb-2">
    <a class="btn btn-sm btn-outline-secondary me-2" href="inventory.php"><i class="fas fa-arrow-left me-1"></i>All Categories</a>
    <h5 class="mb-0">Category: <?= htmlspecialchars($cat) ?></h5>
  </div>
  <div class="card">
    <?php $totSubCount = array_sum(array_map(function($x){return (int)$x['item_count'];}, $subcategories)); $totSubStock = array_sum(array_map(function($x){return (int)$x['total_stock'];}, $subcategories)); ?>
    <div class="card-header d-flex justify-content-between align-items-center"><strong>Subcategories</strong><span class="text-muted small">Subcategories: <?= count($subcategories) ?> • Items: <?= number_format($totSubCount) ?> • Total Stock: <?= number_format($totSubStock) ?></span></div>
    <div class="card-body">
      <div class="row g-3">
        <?php if (empty($subcategories)): ?>
          <div class="col-12 text-muted">No subcategories found.</div>
        <?php else: foreach($subcategories as $s): ?>
          <div class="col-6 col-md-4 col-lg-3">
            <a href="inventory.php?cat=<?= urlencode($cat) ?>&sub=<?= urlencode($s['subcategory']) ?>" class="text-decoration-none">
              <div class="card h-100">
                <div class="card-body d-flex flex-column justify-content-between">
                  <div>
                    <div class="h6 mb-1"><i class="fas fa-tag me-2 text-secondary"></i><?= htmlspecialchars($s['subcategory']) ?></div>
                    <div class="text-muted small">Items: <?= (int)$s['item_count'] ?></div>
                  </div>
                  <div class="mt-2"><span class="badge bg-light text-dark border">Total Stock: <?= number_format((int)$s['total_stock']) ?></span></div>
                </div>
              </div>
            </a>
          </div>
        <?php endforeach; endif; ?>
      </div>
    </div>
  </div>
<?php elseif ($view==='pos'): ?>
  <div class="d-flex align-items-center mb-2">
    <a class="btn btn-sm btn-outline-secondary me-2" href="inventory.php?cat=<?= urlencode($cat) ?>"><i class="fas fa-arrow-left me-1"></i>Back</a>
    <h5 class="mb-0">Category: <?= htmlspecialchars($cat) ?> <span class="text-muted">/</span> Subcategory: <?= htmlspecialchars($sub) ?></h5>
  </div>
  <div class="card">
    <?php $totItemsStock = array_sum(array_map(function($x){return (int)$x['total_stock'];}, $pos_items)); ?>
    <div class="card-header d-flex justify-content-between align-items-center"><strong>Items</strong><span class="text-muted small">Items: <?= count($pos_items) ?> • Total Stock: <?= number_format($totItemsStock) ?></span></div>
    <div class="card-body">
      <div class="row g-3">
        <?php if (empty($pos_items)): ?>
          <div class="col-12 text-muted">No items for this subcategory.</div>
        <?php else: foreach($pos_items as $it): ?>
          <div class="col-12 col-md-6 col-lg-4">
            <div class="card h-100">
              <div class="card-body d-flex flex-column">
                <div class="d-flex justify-content-between align-items-start">
                  <div>
                    <div class="fw-semibold"><?= htmlspecialchars($it['item_name']) ?></div>
                    <div class="text-muted small">
                      <?php $meta=[]; if(!empty($it['brand'])) $meta[]=$it['brand']; if(!empty($it['variant'])) $meta[]=$it['variant']; echo htmlspecialchars(implode(' • ', $meta)); ?>
                      <?php if (!empty($it['sku'])): ?><?= $meta? ' • ': '' ?>SKU: <?= htmlspecialchars($it['sku']) ?><?php endif; ?>
                    </div>
                  </div>
                  <div class="text-end">
                    <div class="small text-muted">Unit</div>
                    <div><?= htmlspecialchars(trim(($it['unit_size'] ?? '').' '.($it['unit'] ?? ''))) ?></div>
                  </div>
                </div>
                <div class="d-flex justify-content-between align-items-center mt-3">
                  <div><span class="badge bg-light text-dark border">Stock: <?= number_format((int)$it['total_stock']) ?></span></div>
                  <div class="fw-semibold">₱<?= number_format((float)$it['price_per_unit'],2) ?></div>
                </div>
                <div class="mt-3 d-flex gap-2">
                  <a class="btn btn-sm btn-outline-primary" href="inventory.php?edit=<?= (int)$it['id'] ?>&open=1"><i class="fas fa-edit me-1"></i>Edit</a>
                  <?php $srch = !empty($it['sku']) ? $it['sku'] : $it['item_name']; ?>
                  <a class="btn btn-sm btn-outline-secondary" href="relief_goods.php?q=<?= urlencode($srch) ?>" target="_blank"><i class="fas fa-boxes me-1"></i>View stock entries</a>
                  <form method="POST" onsubmit="return confirm('Delete this item?');">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrf_token()) ?>">
                    <input type="hidden" name="action" value="delete">
                    <input type="hidden" name="id" value="<?= (int)$it['id'] ?>">
                    <input type="hidden" name="return" value="<?= htmlspecialchars($_SERVER['QUERY_STRING'] ?? '') ?>">
                    <button class="btn btn-sm btn-outline-danger" type="submit"><i class="fas fa-trash me-1"></i>Delete</button>
                  </form>
                </div>
              </div>
            </div>
          </div>
        <?php endforeach; endif; ?>
      </div>
    </div>
  </div>
<?php else: ?>
  <!-- Table view -->
  <div class="card">
    <div class="card-header d-flex justify-content-between align-items-center">
      <strong>Items (Table View)</strong>
      <form id="bulkDeleteForm" class="d-flex gap-2 mb-0" method="POST" onsubmit="return confirm('Delete selected items?');">
        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrf_token()) ?>">
        <input type="hidden" name="action" value="bulk_delete">
        <input type="hidden" name="ids_csv" id="bulk-ids-csv" value="">
        <input type="hidden" name="return" value="<?= htmlspecialchars($_SERVER['QUERY_STRING'] ?? 'view=table') ?>">
        <button type="submit" class="btn btn-sm btn-outline-danger"><i class="fas fa-trash me-1"></i>Delete Selected</button>
      </form>
    </div>
    <div class="card-body p-0">
      <div class="table-responsive">
        <table class="table table-hover mb-0">
          <thead class="table-light">
            <tr>
              <th style="width:36px"><input type="checkbox" id="chk-all"></th>
              <th>Name</th><th>Brand</th><th>Variant</th><th>SKU</th><th>Type</th><th>Category</th><th>Subcategory</th><th>Unit</th><th>Size</th><th>Stock</th><th>Price</th><th>Active</th><th style="width:140px">Actions</th>
            </tr>
          </thead>
          <tbody>
          <?php if(empty($items)): ?>
            <tr><td colspan="14" class="text-center text-muted p-3">No catalog items.</td></tr>
          <?php else: foreach($items as $it): ?>
            <tr>
              <td><input type="checkbox" class="row-chk" value="<?= (int)$it['id'] ?>"></td>
              <td><?= htmlspecialchars($it['item_name']) ?></td>
              <td><?= htmlspecialchars($it['brand'] ?? '') ?></td>
              <td><?= htmlspecialchars($it['variant'] ?? '') ?></td>
              <td><?= htmlspecialchars($it['sku'] ?? '') ?></td>
              <td><?= htmlspecialchars($it['goods_type']) ?></td>
              <td><?= htmlspecialchars($it['category'] ?? '') ?></td>
              <td><?= htmlspecialchars($it['subcategory'] ?? '') ?></td>
              <td><?= htmlspecialchars($it['unit'] ?? '') ?></td>
              <td><?= htmlspecialchars($it['unit_size'] ?? '') ?></td>
              <td><?= number_format((int)($it['total_stock'] ?? 0)) ?></td>
              <td>₱<?= number_format((float)($it['price_per_unit'] ?? 0),2) ?></td>
              <td><?= ($it['active']?'<span class="badge bg-success">Yes</span>':'<span class="badge bg-secondary">No</span>') ?></td>
              <td>
                <a class="btn btn-sm btn-outline-primary" href="inventory.php?edit=<?= (int)$it['id'] ?>&open=1"><i class="fas fa-edit"></i></a>
                <form class="d-inline" method="POST" onsubmit="return confirm('Delete this item?');">
                  <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrf_token()) ?>">
                  <input type="hidden" name="action" value="delete">
                  <input type="hidden" name="id" value="<?= (int)$it['id'] ?>">
                  <input type="hidden" name="return" value="<?= htmlspecialchars($_SERVER['QUERY_STRING'] ?? 'view=table') ?>">
                  <button class="btn btn-sm btn-outline-danger" type="submit"><i class="fas fa-trash"></i></button>
                </form>
                <button type="button" class="btn btn-sm btn-outline-success" data-bs-toggle="modal" data-bs-target="#adjustStockModal" data-item-id="<?= (int)$it['id'] ?>" data-item-label="<?= htmlspecialchars($it['item_name']) ?>" title="Adjust Stock"><i class="fas fa-plus-minus"></i></button>
              </td>
            </tr>
          <?php endforeach; endif; ?>
          </tbody>
        </table>
      </div>
    </div>
    <?php if ($totalPages>1): ?>
    <div class="card-footer d-flex justify-content-between align-items-center">
      <div class="text-muted small">Page <?= (int)$page ?> of <?= (int)$totalPages ?> • <?= number_format($total) ?> items</div>
      <div>
        <?php $qsBase = $_GET; $qsBase['view']='table'; unset($qsBase['page']); ?>
        <a class="btn btn-sm btn-outline-secondary <?= $page<=1?'disabled':'' ?>" href="inventory.php?<?= http_build_query($qsBase + ['page'=>max(1,$page-1)]) ?>">&laquo; Prev</a>
        <a class="btn btn-sm btn-outline-secondary <?= $page>=$totalPages?'disabled':'' ?>" href="inventory.php?<?= http_build_query($qsBase + ['page'=>min($totalPages,$page+1)]) ?>">Next &raquo;</a>
      </div>
    </div>
    <?php endif; ?>
  </div>
<?php endif; ?>

<!-- Offcanvas Add/Edit -->
<div class="offcanvas offcanvas-end" tabindex="-1" id="invOffcanvas">
  <div class="offcanvas-header">
    <h5 class="offcanvas-title"><?= $editItem?'Edit Item':'Add Inventory Item' ?></h5>
    <button class="btn-close" data-bs-dismiss="offcanvas"></button>
  </div>
  <div class="offcanvas-body">
    <?php if ($editItem): ?>
      <div class="d-flex align-items-center justify-content-between mb-3 p-2 bg-light rounded border">
        <div class="small text-muted">Current Stock</div>
        <div>
          <span class="badge bg-secondary"><?= number_format((int)$editItemTotalStock) ?></span>
          <button type="button" class="btn btn-sm btn-outline-success ms-2" data-bs-toggle="modal" data-bs-target="#adjustStockModal" data-item-id="<?= (int)$editItem['id'] ?>" data-item-label="<?= htmlspecialchars($editItem['item_name'] ?? '') ?>"><i class="fas fa-plus-minus me-1"></i>Adjust Stock</button>
        </div>
      </div>
    <?php endif; ?>
    <?php if (!empty($form_errors)): ?><div class="alert alert-danger"><ul class="mb-0"><?php foreach($form_errors as $e): ?><li><?= htmlspecialchars($e) ?></li><?php endforeach; ?></ul></div><?php endif; ?>
    <?php $prefill = $editItem ?: ($form_old ?? []); ?>
    <form method="POST">
      <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrf_token()) ?>">
      <input type="hidden" name="action" value="save">
      <input type="hidden" name="id" value="<?= htmlspecialchars($prefill['id'] ?? '') ?>">
      <div class="mb-3">
        <label class="form-label">Item Name *</label>
        <input class="form-control" name="item_name" required value="<?= htmlspecialchars($prefill['item_name'] ?? '') ?>">
      </div>
      <div class="row">
        <div class="col-md-4"><div class="mb-3"><label class="form-label">Brand</label><input class="form-control" name="brand" value="<?= htmlspecialchars($prefill['brand'] ?? '') ?>"></div></div>
        <div class="col-md-4"><div class="mb-3"><label class="form-label">Variant/Flavor</label><input class="form-control" name="variant" value="<?= htmlspecialchars($prefill['variant'] ?? '') ?>"></div></div>
        <div class="col-md-4"><div class="mb-3"><label class="form-label">SKU</label><input class="form-control" name="sku" value="<?= htmlspecialchars($prefill['sku'] ?? '') ?>"></div></div>
      </div>
      <div class="row">
        <div class="col-md-4"><div class="mb-3"><label class="form-label">Type *</label><?php $gt=$prefill['goods_type'] ?? 'Food'; ?><select class="form-select" name="goods_type" required><option value="Food" <?= $gt==='Food'?'selected':'' ?>>Food</option><option value="Non-Food" <?= $gt==='Non-Food'?'selected':'' ?>>Non-Food</option></select></div></div>
        <div class="col-md-4"><div class="mb-3"><label class="form-label">Category</label><input class="form-control" name="category" value="<?= htmlspecialchars($prefill['category'] ?? '') ?>" placeholder="e.g., Noodles"></div></div>
        <div class="col-md-4"><div class="mb-3"><label class="form-label">Subcategory</label><input class="form-control" name="subcategory" value="<?= htmlspecialchars($prefill['subcategory'] ?? '') ?>" placeholder="e.g., Spicy"></div></div>
      </div>
      <div class="row">
        <div class="col-md-6"><div class="mb-3"><label class="form-label">Unit</label><?php $commonUnits=['pcs','packs','kg','g','L','mL','boxes','sacks','bottles']; $uval=trim($prefill['unit'] ?? ''); $isOther=($uval===''||!in_array($uval,$commonUnits,true)); ?><select name="unit" id="inv-unit-select" class="form-select"><option value="">(none)</option><?php foreach($commonUnits as $u): ?><option value="<?= htmlspecialchars($u) ?>" <?= (!$isOther && $uval===$u)?'selected':'' ?>><?= htmlspecialchars($u) ?></option><?php endforeach; ?><option value="other" <?= $isOther?'selected':'' ?>>Other…</option></select><input type="text" name="unit_other" id="inv-unit-other" class="form-control mt-2" placeholder="Type unit" value="<?= $isOther?htmlspecialchars($uval):'' ?>" <?= $isOther?'required':'' ?> pattern="^[A-Za-z][A-Za-z\s\-\/]*$"></div></div>
        <div class="col-md-6"><div class="mb-3"><label class="form-label">Unit Size</label><input class="form-control" name="unit_size" value="<?= htmlspecialchars($prefill['unit_size'] ?? '') ?>" placeholder="e.g., 60g, 1L"></div></div>
      </div>
      <div class="row">
        <div class="col-md-6"><div class="mb-3"><label class="form-label">Price per Unit *</label><div class="input-group"><span class="input-group-text">₱</span><input type="number" step="0.01" min="0" name="price_per_unit" class="form-control" value="<?= htmlspecialchars(isset($prefill['price_per_unit'])?number_format((float)$prefill['price_per_unit'],2,'.',''):'0.00') ?>" required></div></div></div>
        <div class="col-md-6"><div class="mb-3"><label class="form-label">Active</label><div class="form-check form-switch"><input class="form-check-input" type="checkbox" name="active" value="1" <?= !empty($prefill['active'])?'checked':'' ?>></div></div></div>
      </div>
      <div class="row">
        <div class="col-md-6"><div class="mb-3"><label class="form-label">Initial Quantity (on create)</label><input type="number" min="0" step="1" name="initial_quantity" class="form-control" value="0"><div class="form-text">When adding a new item, creates stock in inventory.</div></div></div>
      </div>
      <div class="d-flex gap-2">
        <button class="btn btn-primary-custom" type="submit"><i class="fas fa-save me-1"></i><?= $editItem?'Update':'Create' ?></button>
        <?php if ($editItem): ?><a class="btn btn-secondary" href="inventory.php">Cancel</a><?php endif; ?>
      </div>
    </form>
  </div>
</div>

<!-- Adjust Stock Modal -->
<div class="modal fade" id="adjustStockModal" tabindex="-1" aria-hidden="true">
  <div class="modal-dialog">
    <div class="modal-content">
      <div class="modal-header">
        <h5 class="modal-title">Adjust Stock</h5>
        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
      </div>
      <div class="modal-body">
        <div class="mb-2 small text-muted">Catalog item: <span id="adj-item-label"></span></div>
        <div class="mb-3">
          <label class="form-label">Select Stock Entry</label>
          <select id="adj-entry" class="form-select"></select>
          <div class="form-text">Entries are specific rows in Relief Goods.</div>
        </div>
        <div class="row">
          <div class="col-md-6"><div class="mb-3"><label class="form-label">Delta (use negative to deduct)</label><input type="number" step="1" id="adj-delta" class="form-control" value="0"></div></div>
          <div class="col-md-6"><div class="mb-3"><label class="form-label">Reason</label><input type="text" id="adj-reason" class="form-control" value="manual"></div></div>
        </div>
        <div class="mb-3"><label class="form-label">Note</label><textarea id="adj-note" class="form-control" rows="2" placeholder="Optional"></textarea></div>
        <div class="alert alert-danger d-none" id="adj-error"></div>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Close</button>
        <button type="button" class="btn btn-primary-custom" id="adj-submit"><i class="fas fa-save me-1"></i>Apply Adjustment</button>
      </div>
    </div>
  </div>
  </div>

<script>
(function(){
  const sel=document.getElementById('inv-unit-select');
  const other=document.getElementById('inv-unit-other');
  function sync(){ const isOther = sel && sel.value==='other'; if (other){ other.style.display = isOther?'' : 'none'; other.required=isOther; if(!isOther) other.value=''; } }
  if(sel){ sel.addEventListener('change', sync); sync(); }
})();

// Auto-open on edit/new
 document.addEventListener('DOMContentLoaded',()=>{
   // Adjust Stock modal wiring
   const modalEl = document.getElementById('adjustStockModal');
   if (modalEl){
     let currentItemId = 0;
     modalEl.addEventListener('show.bs.modal', (ev)=>{
       const btn = ev.relatedTarget;
       currentItemId = parseInt(btn?.getAttribute('data-item-id')||'0',10) || 0;
       const label = btn?.getAttribute('data-item-label') || '';
       document.getElementById('adj-item-label').textContent = label;
       const sel = document.getElementById('adj-entry');
       sel.innerHTML = '<option value="">Loading…</option>';
       fetch('api/get_stock_entries.php?inventory_item_id='+encodeURIComponent(currentItemId))
         .then(r=>r.json()).then(d=>{
           if(!d.ok){ sel.innerHTML='<option value="">Failed to load entries</option>'; return; }
           if(d.entries.length===0){ sel.innerHTML='<option value="">No stock entries yet (create via Relief Goods)</option>'; }
           else {
             sel.innerHTML='';
             d.entries.forEach(e=>{
               const opt=document.createElement('option');
               opt.value = String(e.id);
               opt.textContent = `${e.label} — ${e.unit||''} • Qty: ${e.quantity}`;
               sel.appendChild(opt);
             });
           }
         }).catch(()=>{ sel.innerHTML='<option value="">Failed to load entries</option>'; });
       document.getElementById('adj-delta').value = 0;
       document.getElementById('adj-reason').value = 'manual';
       document.getElementById('adj-note').value = '';
       const err = document.getElementById('adj-error'); err.classList.add('d-none'); err.textContent='';
     });
     document.getElementById('adj-submit')?.addEventListener('click', ()=>{
       const entryId = parseInt(document.getElementById('adj-entry')?.value||'0',10) || 0;
       const delta = parseInt(document.getElementById('adj-delta')?.value||'0',10) || 0;
       const reason = document.getElementById('adj-reason')?.value||'manual';
       const note = document.getElementById('adj-note')?.value||'';
       const err = document.getElementById('adj-error');
       err.classList.add('d-none'); err.textContent='';
       if (!entryId){ err.textContent='Please select a stock entry.'; err.classList.remove('d-none'); return; }
       if (!delta || delta===0){ err.textContent='Please enter a non-zero delta.'; err.classList.remove('d-none'); return; }
       const form = new FormData();
       form.append('csrf_token','<?= htmlspecialchars(csrf_token()) ?>');
       form.append('relief_good_id', String(entryId));
       form.append('delta', String(delta));
       form.append('reason', reason);
       form.append('note', note);
       fetch('api/adjust_stock.php', { method:'POST', body: form })
         .then(r=>r.json()).then(d=>{
           if(!d.ok){ err.textContent = d.error || 'Adjustment failed.'; err.classList.remove('d-none'); return; }
           // Refresh page to update totals
           location.reload();
         }).catch(()=>{ err.textContent='Request failed.'; err.classList.remove('d-none'); });
     });
   }

   const params=new URLSearchParams(location.search);
   if(params.has('edit') || params.has('new') || params.has('open')){
     const el=document.getElementById('invOffcanvas'); if (el) new bootstrap.Offcanvas(el).show();
   }
 });

 // Bulk delete wiring
 document.addEventListener('DOMContentLoaded',()=>{
   const chkAll = document.getElementById('chk-all');
   const rowChks = Array.from(document.querySelectorAll('.row-chk'));
   if (chkAll && rowChks.length){
     chkAll.addEventListener('change',()=>{ rowChks.forEach(c=>{ c.checked = chkAll.checked; }); });
   }
   const bulkForm = document.getElementById('bulkDeleteForm');
   if (bulkForm){
     bulkForm.addEventListener('submit', (e)=>{
       const selected = Array.from(document.querySelectorAll('.row-chk:checked')).map(c=>c.value);
       if (selected.length===0){ e.preventDefault(); alert('Please select at least one item.'); return false; }
       document.getElementById('bulk-ids-csv').value = selected.join(',');
     });
   }
 });
</script>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
