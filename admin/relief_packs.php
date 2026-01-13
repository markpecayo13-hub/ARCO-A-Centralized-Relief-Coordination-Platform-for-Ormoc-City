<?php
require_once __DIR__ . '/session.php';
admin_require_login();
require_once __DIR__ . '/../dbconnect.php';
require_once __DIR__ . '/includes/inventory.php';
require_once __DIR__ . '/includes/packs.php';
require_once __DIR__ . '/includes/centers.php';

// Ensure tables (simple scaffolding)
// Ensure related schemas are present to align with inventory normalization
ensure_inventory_items_schema($conn);
ensure_relief_goods_enhanced_schema($conn);
ensure_relief_goods_classification_schema($conn);
ensure_relief_goods_inventory_fk($conn);
ensure_pack_cost_schema($conn);
ensure_pack_tables($conn);
$conn->query("CREATE TABLE IF NOT EXISTS relief_packs (
  id INT AUTO_INCREMENT PRIMARY KEY,
  pack_name VARCHAR(100) NOT NULL,
  pack_type ENUM('Standard','Family','Emergency') NOT NULL,
  contents LONGTEXT NOT NULL,
  quantity_available INT DEFAULT 0,
  last_unit_cost_snapshot DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  last_assembled_at DATETIME NULL,
  status ENUM('Available','Low Stock','Out of Stock') DEFAULT 'Available',
  total_value_cached DECIMAL(14,2) NOT NULL DEFAULT 0.00,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");

$conn->query("CREATE TABLE IF NOT EXISTS relief_pack_components (
    id INT AUTO_INCREMENT PRIMARY KEY,
    pack_id INT NOT NULL,
    item_id INT NOT NULL,
    quantity INT NOT NULL,
    CONSTRAINT fk_pack FOREIGN KEY (pack_id) REFERENCES relief_packs(id) ON DELETE CASCADE,
    INDEX idx_pack (pack_id),
    INDEX idx_item (item_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");

// Flash helpers
function set_flash_p($t,$m){ $_SESSION['flash_packs']=['t'=>$t,'m'=>$m]; }
function get_flash_p(){ $f=$_SESSION['flash_packs']??null; unset($_SESSION['flash_packs']); return $f; }

// Ensure a center exists to represent a Barangay LIGA store; returns center_id
function ensure_center_for_barangay(mysqli $conn, string $barangay): int {
  ensure_relief_centers_schema($conn);
  $name = 'BRGY ' . trim($barangay) . ' Store';
  $name_key = strtolower(trim($name));
  // Try find by barangay or name
  if ($st = $conn->prepare('SELECT id FROM relief_centers WHERE barangay = ? ORDER BY id LIMIT 1')) {
    $st->bind_param('s', $barangay); $st->execute(); $res = $st->get_result();
    if ($row = $res->fetch_assoc()) { return (int)$row['id']; }
  }
  if ($st = $conn->prepare('SELECT id FROM relief_centers WHERE LOWER(TRIM(name)) = LOWER(TRIM(?)) LIMIT 1')) {
    $st->bind_param('s', $name); $st->execute(); $res = $st->get_result();
    if ($row = $res->fetch_assoc()) { return (int)$row['id']; }
  }
  // Create new center record
  if (column_exists($conn, 'relief_centers', 'capacity')) {
    $stmt = $conn->prepare('INSERT INTO relief_centers (name, location, barangay, status, capacity) VALUES (?,?,?,?,?)');
    $loc = 'Barangay ' . $barangay; $status = 'Open'; $cap = 0;
    $stmt->bind_param('ssssi', $name, $loc, $barangay, $status, $cap);
  } else {
    $stmt = $conn->prepare('INSERT INTO relief_centers (name, location, barangay, status) VALUES (?,?,?,?)');
    $loc = 'Barangay ' . $barangay; $status = 'Open';
    $stmt->bind_param('ssss', $name, $loc, $barangay, $status);
  }
  $stmt->execute();
  // Set name_key if available
  try { $st2 = $conn->prepare('UPDATE relief_centers SET name_key=? WHERE id=LAST_INSERT_ID()'); $st2->bind_param('s', $name_key); $st2->execute(); } catch (Throwable $e) {}
  return (int)$stmt->insert_id;
}

// POST handlers
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $act = $_POST['action'] ?? '';
    if (!csrf_validate($_POST['csrf_token'] ?? '')) { set_flash_p('danger','Security check failed'); header('Location: relief_packs.php'); exit; }
    try {
    if ($act === 'save_pack') {
      $id = (int)($_POST['id'] ?? 0);
      $name = trim($_POST['name'] ?? '');
      $type = trim($_POST['pack_type'] ?? '');
      // contents must be valid JSON per DB constraint; store textarea as JSON string
      $contents_text = trim($_POST['description'] ?? '');
      $contents = json_encode($contents_text, JSON_UNESCAPED_UNICODE);
      if ($name === '') { set_flash_p('danger','Pack name is required'); header('Location: relief_packs.php' . ($id?('?edit='.$id):'?new=1')); exit; }
      if (!in_array($type, ['Standard','Family','Emergency'], true)) { set_flash_p('danger','Invalid pack type'); header('Location: relief_packs.php' . ($id?('?edit='.$id):'?new=1')); exit; }
      if ($id>0) {
        $st=$conn->prepare('UPDATE relief_packs SET pack_name=?, pack_type=?, contents=? WHERE id=?');
        $st->bind_param('sssi',$name,$type,$contents,$id); $st->execute();
        set_flash_p('success','Pack updated');
      } else {
        $st=$conn->prepare('INSERT INTO relief_packs (pack_name, pack_type, contents) VALUES (?,?,?)');
        $st->bind_param('sss',$name,$type,$contents); $st->execute();
        set_flash_p('success','Pack created');
      }
      header('Location: relief_packs.php'); exit;
    }
        if ($act === 'delete_pack') {
            $id=(int)($_POST['id']??0);
            $st=$conn->prepare('DELETE FROM relief_packs WHERE id=?'); $st->bind_param('i',$id); $st->execute();
            set_flash_p('success','Pack deleted'); header('Location: relief_packs.php'); exit;
        }
        if ($act === 'add_component') {
            $pack=(int)($_POST['pack_id']??0);
            $item=(int)($_POST['item_id']??0);
            $qty=max(1,(int)($_POST['quantity']??1));
            $st=$conn->prepare('INSERT INTO relief_pack_components (pack_id,item_id,quantity) VALUES (?,?,?)');
            $st->bind_param('iii',$pack,$item,$qty); $st->execute();
            set_flash_p('success','Component added'); header('Location: relief_packs.php?edit='.$pack); exit;
        }
    if ($act === 'delete_component') {
            $id=(int)($_POST['id']??0); $pack=(int)($_POST['pack_id']??0);
            $st=$conn->prepare('DELETE FROM relief_pack_components WHERE id=?'); $st->bind_param('i',$id); $st->execute();
            set_flash_p('success','Component removed'); header('Location: relief_packs.php?edit='.$pack); exit;
        }
    if ($act === 'dispatch_to_center') {
      $pack=(int)($_POST['pack_id']??0);
      $center=(int)($_POST['center_id']??0);
      $qty=max(1,(int)($_POST['quantity']??1));
      $note=trim($_POST['note']??'');
      $admin = get_admin_info()['username'] ?? 'admin';
      if ($pack<=0 || $center<=0){ set_flash_p('danger','Select a center and pack'); header('Location: relief_packs.php?edit='.$pack); exit; }
      if (!dispatch_packs_to_center($conn,$pack,$center,$qty,$admin,$note)){
        set_flash_p('danger','Dispatch failed (insufficient stock or error).');
      } else {
        set_flash_p('success','Dispatched '.$qty.' pack(s) to center.');
      }
      header('Location: relief_packs.php?edit='.$pack); exit;
    }
  if ($act === 'assemble') {
            // Assemble N packs: check stock across all components, deduct, log
            $pack=(int)($_POST['pack_id']??0);
            $count=max(1,(int)($_POST['count']??1));
    // Ensure cost schema is present for relief_packs and transactions
    if (function_exists('ensure_pack_cost_schema')) { ensure_pack_cost_schema($conn); }
            // Load components
      // Use dynamic quantity column to support legacy/new schemas
      $qtyCol = column_exists($conn, 'relief_goods', 'quantity') ? 'quantity' : 'quantity_available';
            $sqlCmp = "SELECT rpc.item_id, rpc.quantity, rg.item_name, rg.`{$qtyCol}` AS stock, IFNULL(ii.price_per_unit, IFNULL(rg.price_per_unit,0.00)) AS price_per_unit, ii.sku, ii.brand, ii.variant FROM relief_pack_components rpc JOIN relief_goods rg ON rg.id=rpc.item_id LEFT JOIN inventory_items ii ON ii.id = rg.inventory_item_id WHERE rpc.pack_id=?";
      $st=$conn->prepare($sqlCmp);
            $st->bind_param('i',$pack); $st->execute(); $res=$st->get_result();
      $need=[]; $errors=[];
      $unitCostComponents = 0.0; // cost to build one pack
      while($r=$res->fetch_assoc()){
        $qtyPerPack = (int)$r['quantity'];
        $req = $qtyPerPack * $count; $stock=(int)$r['stock'];
        if ($stock < $req) $errors[] = $r['item_name'] . " needs $req, available $stock";
                $need[] = ['item_id'=>(int)$r['item_id'],'delta'=> -$req,'name'=>$r['item_name']];
        $priceUnit = (float)$r['price_per_unit'];
        $unitCostComponents += $qtyPerPack * $priceUnit; // cost for one pack
      }
            if ($errors) { set_flash_p('danger','Insufficient stock: '.implode('; ',$errors)); header('Location: relief_packs.php?edit='.$pack); exit; }
            // Deduct within transaction
      $conn->begin_transaction();
            try{
        $missed = [];
        foreach($need as $n){
          $stmt=$conn->prepare("UPDATE relief_goods SET `{$qtyCol}` = `{$qtyCol}` + ? WHERE id = ?");
          $stmt->bind_param('ii',$n['delta'],$n['item_id']); $stmt->execute();
          if ($stmt->affected_rows === 0) { $missed[] = $n['name']; }
          log_inventory_transaction($conn,$n['item_id'],$n['delta'],'assemble','Assembled pack');
          recompute_item_status($conn,$n['item_id']);
          // Sync valuation cache for each affected good
          sync_inventory_master_for_item($conn, (int)$n['item_id']);
                }
        if (!empty($missed)) { throw new Exception('Missing component items: '.implode(', ', $missed)); }
    // Increment available packs, record cost snapshot
    $stmt2 = $conn->prepare('UPDATE relief_packs SET quantity_available = quantity_available + ?, last_unit_cost_snapshot = ?, last_assembled_at = NOW(), status = IF(quantity_available + ? > 0, "Available", "Out of Stock") WHERE id = ?');
    $stmt2->bind_param('idii', $count, $unitCostComponents, $count, $pack);
    $stmt2->execute();
    // Update total value cached
    $rPack = $conn->prepare('SELECT quantity_available, last_unit_cost_snapshot FROM relief_packs WHERE id=?');
    $rPack->bind_param('i', $pack); $rPack->execute(); $rpRes = $rPack->get_result();
    if ($rpRow = $rpRes->fetch_assoc()) {
      $qtyAvail = (int)$rpRow['quantity_available'];
      $uCost = (float)$rpRow['last_unit_cost_snapshot'];
      $totVal = round($qtyAvail * $uCost, 2);
      $conn->query('UPDATE relief_packs SET total_value_cached = '.sprintf('%.2f',$totVal).' WHERE id='.(int)$pack);
    }
    // Log pack assembly transaction with cost snapshot
    if (function_exists('log_pack_tx')) {
      log_pack_tx($conn, $pack, null, +$count, 'assemble', 'Assembled pack(s) from components', $unitCostComponents);
    }
                $conn->commit();
                set_flash_p('success','Assembled '.$count.' pack(s)');
            }catch(Throwable $e){ $conn->rollback(); set_flash_p('danger','Assemble failed: '.$e->getMessage()); }
            header('Location: relief_packs.php?edit='.$pack); exit;
        }
    if ($act === 'dispatch_to_barangay') {
      $pack=(int)($_POST['pack_id']??0);
      $barangay=trim((string)($_POST['barangay']??''));
      $qty=max(1,(int)($_POST['quantity']??1));
      $note=trim((string)($_POST['note']??''));
      $admin = get_admin_info()['username'] ?? 'admin';
      if ($pack<=0 || $barangay===''){ set_flash_p('danger','Select a barangay and pack'); header('Location: relief_packs.php?edit='.$pack); exit; }
      // Ensure a center exists for this barangay, then dispatch to that center
      try {
        $center_id = ensure_center_for_barangay($conn, $barangay);
        if (!dispatch_packs_to_center($conn,$pack,$center_id,$qty,$admin,'Barangay dispatch: '.$barangay.'. '.$note)){
          set_flash_p('danger','Dispatch to barangay failed (insufficient stock or error).');
        } else {
          set_flash_p('success','Dispatched '.$qty.' pack(s) to '.$barangay.'.');
        }
      } catch (Throwable $e) {
        set_flash_p('danger','Dispatch error: '.$e->getMessage());
      }
      header('Location: relief_packs.php?edit='.$pack); exit;
    }
        set_flash_p('danger','Unknown action'); header('Location: relief_packs.php'); exit;
    } catch (Throwable $e) { set_flash_p('danger','Server error: '.$e->getMessage()); header('Location: relief_packs.php'); exit; }
}

// Load packs list
$packs=[]; $res=$conn->query('SELECT id, pack_name, pack_type, quantity_available, status FROM relief_packs ORDER BY pack_name'); while($r=$res->fetch_assoc()){ $packs[]=$r; }

// Load editing pack
$edit=null; $components=[]; $items=[]; $centers=[];
if (isset($_GET['edit'])){
    $pid=(int)$_GET['edit'];
  $st=$conn->prepare('SELECT id, pack_name, pack_type, contents, quantity_available, status FROM relief_packs WHERE id=?'); $st->bind_param('i',$pid); $st->execute(); $rs=$st->get_result(); $edit=$rs->fetch_assoc() ?: null;
    if ($edit){
        $st=$conn->prepare('SELECT rpc.id, rg.item_name, rpc.item_id, rpc.quantity, ii.sku, ii.brand, ii.variant FROM relief_pack_components rpc JOIN relief_goods rg ON rg.id=rpc.item_id LEFT JOIN inventory_items ii ON ii.id = rg.inventory_item_id WHERE rpc.pack_id=? ORDER BY rg.item_name');
        $st->bind_param('i',$pid); $st->execute(); $rs=$st->get_result(); while($row=$rs->fetch_assoc()) $components[]=$row;
        $res=$conn->query('SELECT rg.id, rg.item_name, ii.sku, ii.brand, ii.variant, ii.unit, ii.unit_size FROM relief_goods rg LEFT JOIN inventory_items ii ON ii.id = rg.inventory_item_id ORDER BY rg.item_name'); while($r=$res->fetch_assoc()) $items[]=$r;
        $res=$conn->query('SELECT id, name FROM relief_centers ORDER BY name'); while($r=$res->fetch_assoc()) $centers[]=$r;
    }
}

require_once __DIR__ . '/includes/header.php';
?>

<div class="pt-3 pb-2 mb-3 border-bottom d-flex justify-content-between align-items-center">
  <h1 class="h2 text-primary-custom mb-0"><i class="fas fa-archive me-2"></i>Relief Packs</h1>
  <div class="d-flex gap-2">
    <?php if ($edit): ?>
      <a class="btn btn-outline-secondary" href="relief_packs.php"><i class="fas fa-times me-1"></i>Clear Selection</a>
    <?php endif; ?>
    <a class="btn btn-primary-custom" href="relief_packs.php?new=1"><i class="fas fa-plus me-1"></i>New Pack</a>
  </div>
  </div>

<?php if ($f=get_flash_p()): ?>
<div class="alert alert-<?php echo $f['t']==='success'?'success':'danger'; ?>"><?php echo htmlspecialchars($f['m']); ?></div>
<?php endif; ?>

<!-- Offcanvas: Pack form -->
<div class="offcanvas offcanvas-end" tabindex="-1" id="packOffcanvas">
  <div class="offcanvas-header">
    <h5 class="offcanvas-title"><?php echo $edit?'Edit Pack':'New Pack'; ?></h5>
    <button class="btn-close" data-bs-dismiss="offcanvas"></button>
  </div>
  <div class="offcanvas-body">
    <form method="POST" action="">
      <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(csrf_token()); ?>">
      <input type="hidden" name="action" value="save_pack">
      <input type="hidden" name="id" value="<?php echo htmlspecialchars($edit['id'] ?? ''); ?>">
      <div class="mb-3">
        <label class="form-label">Pack Name *</label>
        <input class="form-control" name="name" required value="<?php echo htmlspecialchars($edit['pack_name'] ?? ''); ?>">
      </div>
      <div class="mb-3">
        <label class="form-label">Pack Type *</label>
        <?php $pt = $edit['pack_type'] ?? 'Standard'; ?>
        <select class="form-select" name="pack_type" required>
          <option value="Standard" <?php echo $pt==='Standard'?'selected':''; ?>>Standard</option>
          <option value="Family" <?php echo $pt==='Family'?'selected':''; ?>>Family</option>
          <option value="Emergency" <?php echo $pt==='Emergency'?'selected':''; ?>>Emergency</option>
        </select>
      </div>
      <div class="mb-3">
        <label class="form-label">Contents</label>
        <textarea class="form-control" name="description" rows="3"><?php echo htmlspecialchars($edit['contents'] ?? ''); ?></textarea>
      </div>
      <div class="d-flex gap-2">
        <button class="btn btn-primary-custom" type="submit"><i class="fas fa-save me-1"></i><?php echo $edit?'Update':'Create'; ?></button>
        <?php if($edit): ?><a class="btn btn-secondary" href="relief_packs.php">Cancel</a><?php endif; ?>
      </div>
    </form>
  </div>
</div>

<div class="row">
  <div class="col-lg-6">
    <div class="card mb-4">
      <div class="card-header"><strong>Packs</strong></div>
      <div class="card-body p-0">
        <table class="table mb-0 table-hover" id="packsTable">
          <thead class="table-light"><tr><th>Name</th><th>Type</th><th>Available</th><th style="width:180px">Actions</th></tr></thead>
          <tbody>
            <?php if (empty($packs)): ?>
              <tr><td colspan="4" class="text-muted text-center p-3">No packs yet.</td></tr>
            <?php else: foreach($packs as $p): ?>
              <tr class="table-row-click" data-href="relief_packs.php?edit=<?php echo (int)$p['id']; ?>" style="cursor:pointer;">
                <td><a href="relief_packs.php?edit=<?php echo (int)$p['id']; ?>" class="text-decoration-none"><?php echo htmlspecialchars($p['pack_name']); ?></a></td>
                <td><?php echo htmlspecialchars($p['pack_type']); ?></td>
                <td><?php echo (int)($p['quantity_available'] ?? 0); ?></td>
                <td>
                  <a class="btn btn-sm btn-outline-primary" href="relief_packs.php?edit=<?php echo (int)$p['id']; ?>&open=1" onclick="event.stopPropagation();"><i class="fas fa-edit"></i></a>
                  <form class="d-inline" method="POST" onsubmit="return confirm('Delete this pack?');">
                    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(csrf_token()); ?>">
                    <input type="hidden" name="action" value="delete_pack">
                    <input type="hidden" name="id" value="<?php echo (int)$p['id']; ?>">
                    <button class="btn btn-sm btn-outline-danger" type="submit" onclick="event.stopPropagation();"><i class="fas fa-trash"></i></button>
                  </form>
                </td>
              </tr>
            <?php endforeach; endif; ?>
          </tbody>
        </table>
      </div>
    </div>
  </div>
  <div class="col-lg-6">
    <div class="card">
      <div class="card-header d-flex justify-content-between align-items-center"><strong>Pack Details</strong>
        <?php if ($edit): ?>
        <form class="d-flex align-items-center gap-2" method="POST">
          <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(csrf_token()); ?>">
          <input type="hidden" name="action" value="assemble">
          <input type="hidden" name="pack_id" value="<?php echo (int)$edit['id']; ?>">
          <input class="form-control form-control-sm" style="width:100px" type="number" min="1" name="count" value="1">
          <button class="btn btn-sm btn-success" type="submit"><i class="fas fa-cubes me-1"></i>Assemble</button>
        </form>
        <?php endif; ?>
      </div>
      <div class="card-body">
        <?php if (!$edit): ?>
          <div class="text-muted">Select a pack to manage its components.</div>
        <?php else: ?>
          <h5 class="mb-1"><?php echo htmlspecialchars($edit['pack_name']); ?></h5>
          <div class="mb-2"><span class="badge bg-secondary me-2"><?php echo htmlspecialchars($edit['pack_type']); ?></span> <span class="badge bg-info text-dark">Available: <?php echo (int)($edit['quantity_available'] ?? 0); ?></span></div>
          <?php
            // Fetch latest cost info for display (guarded)
            $uCost = 0.00; $totVal = 0.00;
            if ($stc = $conn->prepare('SELECT last_unit_cost_snapshot, total_value_cached FROM relief_packs WHERE id=?')) {
                $pidTmp = (int)$edit['id']; $stc->bind_param('i', $pidTmp); $stc->execute(); $cr = $stc->get_result()->fetch_assoc();
                if ($cr) { $uCost = (float)($cr['last_unit_cost_snapshot'] ?? 0); $totVal = (float)($cr['total_value_cached'] ?? 0); }
            }
          ?>
          <div class="mb-2">
            <span class="badge bg-light text-dark border">Unit Cost: ₱<?php echo number_format($uCost,2); ?></span>
            <span class="badge bg-light text-dark border ms-2">Central Value: ₱<?php echo number_format($totVal,2); ?></span>
          </div>
          <?php $contents_text = $edit ? json_decode($edit['contents'] ?? '""', true) : ''; if ($contents_text === null) { $contents_text = $edit['contents'] ?? ''; } ?>
          <p class="text-muted"><?php echo nl2br(htmlspecialchars((string)$contents_text)); ?></p>
          <hr>
          <h6>Components</h6>
          <table class="table table-sm">
            <thead class="table-light"><tr><th>Item</th><th>Qty</th><th style="width:100px">Actions</th></tr></thead>
            <tbody>
              <?php if (empty($components)): ?>
                <tr><td colspan="3" class="text-muted">No components yet.</td></tr>
              <?php else: foreach($components as $c): ?>
                  <td>
                    <?php echo htmlspecialchars($c['item_name']); ?>
                    <?php
                      $metaBits = [];
                      if (!empty($c['brand'])) $metaBits[] = $c['brand'];
                      if (!empty($c['variant'])) $metaBits[] = $c['variant'];
                      $meta = trim(implode(' • ', $metaBits));
                    ?>
                    <?php if ($meta || !empty($c['sku'])): ?>
                      <div class="text-muted small">
                        <?php echo htmlspecialchars($meta); ?><?php echo ($meta && !empty($c['sku'])) ? ' • ' : ''; ?><?php echo !empty($c['sku']) ? 'SKU: '.htmlspecialchars($c['sku']) : ''; ?>
                      </div>
                    <?php endif; ?>
                  </td>
                  <td><?php echo (int)$c['quantity']; ?></td>
                  <td>
                    <form class="d-inline" method="POST" onsubmit="return confirm('Remove component?');">
                      <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(csrf_token()); ?>">
                      <input type="hidden" name="action" value="delete_component">
                      <input type="hidden" name="id" value="<?php echo (int)$c['id']; ?>">
                      <input type="hidden" name="pack_id" value="<?php echo (int)$edit['id']; ?>">
                      <button class="btn btn-sm btn-outline-danger"><i class="fas fa-times"></i></button>
                    </form>
                  </td>
                </tr>
              <?php endforeach; endif; ?>
            </tbody>
          </table>
          <form class="d-flex gap-2 align-items-end mt-2" method="POST">
            <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(csrf_token()); ?>">
            <input type="hidden" name="action" value="dispatch_to_center">
            <input type="hidden" name="pack_id" value="<?php echo (int)$edit['id']; ?>">
            <div class="flex-grow-1">
              <label class="form-label">Dispatch to Center</label>
              <select class="form-select" name="center_id" required>
                <option value="">Select center</option>
                <?php foreach($centers as $c): ?>
                  <option value="<?php echo (int)$c['id']; ?>"><?php echo htmlspecialchars($c['name']); ?></option>
                <?php endforeach; ?>
              </select>
            </div>
            <div style="width:140px">
              <label class="form-label">Qty</label>
              <input class="form-control" type="number" min="1" name="quantity" value="1" required>
            </div>
            <div class="flex-grow-1">
              <label class="form-label">Note</label>
              <input class="form-control" type="text" name="note" placeholder="Optional note">
            </div>
            <div>
              <button class="btn btn-primary" type="submit"><i class="fas fa-share-square me-1"></i>Dispatch</button>
            </div>
          </form>
          <form class="d-flex gap-2 align-items-end" method="POST">
            <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(csrf_token()); ?>">
            <input type="hidden" name="action" value="dispatch_to_barangay">
            <input type="hidden" name="pack_id" value="<?php echo (int)$edit['id']; ?>">
            <div class="flex-grow-1">
              <label class="form-label">Dispatch to Barangay (LIGA)</label>
              <select class="form-select" name="barangay" required>
                <option value="">Select barangay</option>
                <?php
                $barangays = [];
                if ($res = $conn->query("SELECT DISTINCT barangay_name AS b FROM brgyliga WHERE barangay_name IS NOT NULL AND barangay_name<>'' ORDER BY b")) {
                  while($r = $res->fetch_assoc()) { $barangays[] = $r['b']; }
                }
                foreach($barangays as $b): ?>
                  <option value="<?php echo htmlspecialchars($b); ?>"><?php echo htmlspecialchars($b); ?></option>
                <?php endforeach; ?>
              </select>
            </div>
            <div style="width:140px">
              <label class="form-label">Qty</label>
              <input class="form-control" type="number" min="1" name="quantity" value="1" required>
            </div>
            <div class="flex-grow-1">
              <label class="form-label">Note</label>
              <input class="form-control" type="text" name="note" placeholder="Optional note">
            </div>
            <div>
              <button class="btn btn-outline-primary" type="submit"><i class="fas fa-share me-1"></i>Dispatch to Barangay</button>
            </div>
          </form>
          <form class="d-flex gap-2 align-items-end" method="POST">
            <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(csrf_token()); ?>">
            <input type="hidden" name="action" value="add_component">
            <input type="hidden" name="pack_id" value="<?php echo (int)$edit['id']; ?>">
            <div class="flex-grow-1">
              <label class="form-label">Item</label>
              <select class="form-select" name="item_id" required>
                <option value="">Select Item</option>
                <?php foreach($items as $i): ?>
                  <?php
                    $label = $i['item_name'];
                    $bits = [];
                    if (!empty($i['brand'])) $bits[] = $i['brand'];
                    if (!empty($i['variant'])) $bits[] = $i['variant'];
                    if (!empty($i['unit_size'])) $bits[] = $i['unit_size'];
                    if (!empty($i['unit'])) $bits[] = $i['unit'];
                    $suffix = trim(implode(' • ', $bits));
                    $sku = $i['sku'] ?? '';
                  ?>
                  <option value="<?php echo (int)$i['id']; ?>">
                    <?php echo htmlspecialchars($label); ?>
                    <?php if ($suffix): ?> - <?php echo htmlspecialchars($suffix); ?><?php endif; ?>
                    <?php if (!empty($sku)): ?> (SKU: <?php echo htmlspecialchars($sku); ?>)<?php endif; ?>
                  </option>
                <?php endforeach; ?>
              </select>
            </div>
            <div style="width:140px">
              <label class="form-label">Qty</label>
              <input class="form-control" type="number" min="1" name="quantity" value="1" required>
            </div>
            <div>
              <button class="btn btn-primary" type="submit"><i class="fas fa-plus"></i></button>
            </div>
          </form>
        <?php endif; ?>
      </div>
    </div>
  </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', ()=>{
  const params = new URLSearchParams(location.search);
  // Only auto-open offcanvas for new or when explicitly requested via open flag
  if (params.has('new') || params.has('open')) {
    const el = document.getElementById('packOffcanvas');
    if (el) new bootstrap.Offcanvas(el).show();
  }
  // Make rows clickable, but ignore clicks on interactive elements
  document.querySelectorAll('tr.table-row-click[data-href]').forEach(tr => {
    tr.addEventListener('click', (e) => {
      if (e.target.closest('a,button,form,input,select,textarea,label')) return;
      const href = tr.getAttribute('data-href');
      if (href) window.location.href = href;
    });
  });
});
</script>

<?php require_once __DIR__ . '/includes/footer.php'; ?>