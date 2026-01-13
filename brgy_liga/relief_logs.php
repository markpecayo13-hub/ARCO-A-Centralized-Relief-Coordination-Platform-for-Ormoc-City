<?php
require_once __DIR__ . '/includes/session.php';
require_once __DIR__ . '/../dbconnect.php';
require_once __DIR__ . '/includes/db_utils.php';
require_once __DIR__ . '/../includes/csrf.php';
liga_require_login();

$barangay = $_SESSION['brgy_barangay'] ?? '';
ensure_brgy_relief_logs_schema($conn);
// Load catalog for selects
$conn->query("CREATE TABLE IF NOT EXISTS inventory_items (id INT PRIMARY KEY AUTO_INCREMENT, item_name VARCHAR(150) NOT NULL, brand VARCHAR(100) NULL, variant VARCHAR(100) NULL, sku VARCHAR(64) NULL, goods_type ENUM('Food','Non-Food') NOT NULL DEFAULT 'Food', category VARCHAR(100) NULL, subcategory VARCHAR(100) NULL, unit VARCHAR(40) NULL, unit_size VARCHAR(50) NULL, price_per_unit DECIMAL(10,2) NOT NULL DEFAULT 0.00, active TINYINT(1) NOT NULL DEFAULT 1)");
$catalog = [];
if ($res = $conn->query('SELECT id, item_name, brand, variant, sku, unit FROM inventory_items WHERE active=1 ORDER BY item_name')) { while($r=$res->fetch_assoc()) $catalog[]=$r; }

function liga_set_flash($t,$m){ $_SESSION['liga_flash_r']=['t'=>$t,'m'=>$m]; }
function liga_get_flash(){ $f=$_SESSION['liga_flash_r']??null; unset($_SESSION['liga_flash_r']); return $f; }

if ($_SERVER['REQUEST_METHOD']==='POST'){
  if (!csrf_validate($_POST['csrf_token'] ?? '')) { liga_set_flash('danger','Security check failed.'); header('Location: relief_logs.php'); exit; }
  $action = $_POST['action'] ?? '';
  if ($action==='add_log'){
    $resident_name = trim($_POST['resident_name'] ?? '');
    $resident_id = (int)($_POST['resident_id'] ?? 0);
    $inventory_item_id = (int)($_POST['inventory_item_id'] ?? 0);
    $item_name = trim($_POST['item_name'] ?? '');
    $sku = trim($_POST['sku'] ?? '');
    $unit = trim($_POST['unit'] ?? '');
    $quantity = (int)($_POST['quantity'] ?? 0);
    $note = trim($_POST['note'] ?? '');
    if ($inventory_item_id>0){ if($st=$conn->prepare('SELECT item_name, sku, unit FROM inventory_items WHERE id=?')){ $st->bind_param('i',$inventory_item_id); $st->execute(); $ci=$st->get_result()->fetch_assoc(); if($ci){ $item_name=$ci['item_name']; $sku=$ci['sku']??''; $unit=$unit!==''?$unit:($ci['unit']??''); } } }
    if ($resident_name===''){ liga_set_flash('danger','Resident name is required.'); header('Location: relief_logs.php'); exit; }
    if ($item_name===''){ liga_set_flash('danger','Item name is required.'); header('Location: relief_logs.php'); exit; }
    if ($quantity<=0){ liga_set_flash('danger','Quantity must be greater than zero.'); header('Location: relief_logs.php'); exit; }
    $st=$conn->prepare('INSERT INTO brgy_relief_logs (barangay_name, resident_id, resident_name, inventory_item_id, item_name, sku, unit, quantity, note) VALUES (?,?,?,?,?,?,?,?,?)');
    $st->bind_param('sisssssis', $barangay, $resident_id, $resident_name, $inventory_item_id, $item_name, $sku, $unit, $quantity, $note); $st->execute();
    liga_set_flash('success','Distribution logged.'); header('Location: relief_logs.php'); exit;
  }
  liga_set_flash('danger','Unknown action.'); header('Location: relief_logs.php'); exit;
}

$q = trim($_GET['q'] ?? '');
$from = trim($_GET['from'] ?? '');
$to = trim($_GET['to'] ?? '');
$where = ['barangay_name=?']; $params=[&$barangay]; $types='s';
if ($q!==''){ $like='%'.$q.'%'; $where[]='(resident_name LIKE ? OR item_name LIKE ? OR sku LIKE ? OR note LIKE ?)'; $params[]=&$like; $params[]=&$like; $params[]=&$like; $params[]=&$like; $types.='ssss'; }
if ($from!==''){ $where[]='DATE(distributed_at)>=?'; $params[]=&$from; $types.='s'; }
if ($to!==''){ $where[]='DATE(distributed_at)<=?'; $params[]=&$to; $types.='s'; }
$whereSql='WHERE '.implode(' AND ',$where);

$logs=[]; if ($st=$conn->prepare("SELECT id, resident_name, item_name, sku, unit, quantity, note, DATE_FORMAT(distributed_at,'%Y-%m-%d %H:%i') as distributed_at FROM brgy_relief_logs $whereSql ORDER BY distributed_at DESC LIMIT 200")){
  $st->bind_param($types, ...$params); $st->execute(); $res=$st->get_result(); while($r=$res->fetch_assoc()) $logs[]=$r; $st->close();
}

?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>Relief Logs</title>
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
        .relieflog-card {
            box-shadow: 0 4px 24px rgba(102,126,234,0.08), 0 1.5px 6px rgba(118,75,162,0.06);
            border-radius: 18px;
            border: none;
            background: #fff;
        }
        .relieflog-header {
            background: linear-gradient(90deg, #667eea 0%, #764ba2 100%);
            color: #fff;
            border-radius: 18px 18px 0 0;
            padding: 1rem 1.5rem;
            margin-bottom: 0;
        }
        .relieflog-table th {
            background: #eef2ff;
            color: #4f46e5;
            font-weight: 600;
            border-top: none;
        }
        .relieflog-table td {
            vertical-align: middle;
        }
        .relieflog-table tr:hover {
            background: #f3f4f6;
        }
    </style>
</head>
<body class="bg-light">
  <div class="container py-4">
    <div class="d-flex justify-content-between align-items-center mb-3">
      <div class="d-flex align-items-center gap-2">
        <a href="dashboard.php" class="btn btn-outline-secondary"><i class="fa fa-arrow-left me-1"></i>Back to Dashboard</a>
        <h3 class="mb-0"><i class="fa fa-truck me-2 text-primary"></i>Relief Distribution Logs — <?= htmlspecialchars($barangay) ?></h3>
      </div>
      <button class="btn btn-primary" data-bs-toggle="offcanvas" data-bs-target="#addDist"><i class="fa fa-plus me-1"></i>Add Distribution</button>
    </div>
    <?php if($f=liga_get_flash()): ?><div class="alert alert-<?= $f['t']==='success'?'success':'danger' ?>"><?= htmlspecialchars($f['m']) ?></div><?php endif; ?>

    <form class="card card-body mb-3" method="GET">
      <div class="row g-2 align-items-end">
        <div class="col-md-4"><label class="form-label">Search</label><input class="form-control" name="q" value="<?= htmlspecialchars($q) ?>" placeholder="Resident, item, SKU, note"></div>
        <div class="col-md-3"><label class="form-label">From</label><input type="date" class="form-control" name="from" value="<?= htmlspecialchars($from) ?>"></div>
        <div class="col-md-3"><label class="form-label">To</label><input type="date" class="form-control" name="to" value="<?= htmlspecialchars($to) ?>"></div>
        <div class="col-md-2"><button class="btn btn-outline-primary w-100"><i class="fa fa-search me-1"></i>Filter</button></div>
      </div>
    </form>

    <div class="card relieflog-card">
      <div class="card-header relieflog-header"><strong>Recent Distributions</strong></div>
      <div class="table-responsive">
        <table class="table table-hover mb-0 relieflog-table">
          <thead class="table-light"><tr><th>Date</th><th>Resident</th><th>Item</th><th>SKU</th><th>Unit</th><th class="text-end">Qty</th><th>Note</th></tr></thead>
          <tbody>
            <?php if(empty($logs)): ?>
            <tr><td colspan="7" class="text-center text-muted p-3">No logs yet.</td></tr>
            <?php else: foreach($logs as $row): ?>
            <tr>
              <td><?= htmlspecialchars($row['distributed_at']) ?></td>
              <td><?= htmlspecialchars($row['resident_name']) ?></td>
              <td><?= htmlspecialchars($row['item_name']) ?></td>
              <td><?= htmlspecialchars($row['sku'] ?? '') ?></td>
              <td><?= htmlspecialchars($row['unit'] ?? '') ?></td>
              <td class="text-end fw-semibold"><?= number_format((int)$row['quantity']) ?></td>
              <td><?= htmlspecialchars($row['note'] ?? '') ?></td>
            </tr>
            <?php endforeach; endif; ?>
          </tbody>
        </table>
      </div>
    </div>
  </div>

  <div class="offcanvas offcanvas-end" tabindex="-1" id="addDist">
    <div class="offcanvas-header"><h5 class="offcanvas-title">Add Distribution</h5><button class="btn-close" data-bs-dismiss="offcanvas"></button></div>
    <div class="offcanvas-body">
      <form method="POST">
        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrf_token()) ?>">
        <input type="hidden" name="action" value="add_log">
        <div class="mb-3"><label class="form-label">Resident Name *</label><input class="form-control" name="resident_name" required></div>
        <div class="row">
          <div class="col-md-6"><div class="mb-3"><label class="form-label">Resident ID</label><input type="number" class="form-control" name="resident_id"></div></div>
        </div>
        <div class="mb-3">
          <label class="form-label">Catalog Item</label>
          <select class="form-select" name="inventory_item_id" id="rd-item">
            <option value="0">(Not in catalog)</option>
            <?php foreach($catalog as $ci): $label=$ci['item_name']; if(!empty($ci['brand'])) $label.=' - '.$ci['brand']; if(!empty($ci['variant'])) $label.=' - '.$ci['variant']; ?>
              <option value="<?= (int)$ci['id'] ?>" data-sku="<?= htmlspecialchars($ci['sku'] ?? '') ?>" data-unit="<?= htmlspecialchars($ci['unit'] ?? '') ?>"><?= htmlspecialchars($label) ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="mb-3"><label class="form-label">Item Name *</label><input class="form-control" name="item_name" id="rd-name" required></div>
        <div class="row">
          <div class="col-md-6"><div class="mb-3"><label class="form-label">SKU</label><input class="form-control" name="sku" id="rd-sku"></div></div>
          <div class="col-md-6"><div class="mb-3"><label class="form-label">Unit</label><input class="form-control" name="unit" id="rd-unit" placeholder="e.g., packs, pcs"></div></div>
        </div>
        <div class="mb-3"><label class="form-label">Quantity *</label><input type="number" class="form-control" name="quantity" min="1" required></div>
        <div class="mb-3"><label class="form-label">Note</label><textarea class="form-control" name="note" rows="2"></textarea></div>
        <button class="btn btn-primary" type="submit"><i class="fa fa-save me-1"></i>Add Log</button>
      </form>
    </div>
  </div>

  <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
  <script>
  (function(){
    const sel=document.getElementById('rd-item');
    const name=document.getElementById('rd-name');
    const sku=document.getElementById('rd-sku');
    const unit=document.getElementById('rd-unit');
    function sync(){ const opt=sel.options[sel.selectedIndex]; if(!opt) return; if (sel.value!=='0'){ if(name) name.value=opt.textContent.trim(); if(sku) sku.value=opt.getAttribute('data-sku')||''; if(unit && !unit.value) unit.value=opt.getAttribute('data-unit')||''; }}
    if(sel){ sel.addEventListener('change', sync); }
  })();
  </script>
</body>
</html>
