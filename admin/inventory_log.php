<?php
require_once __DIR__ . '/session.php';
admin_require_login();
require_once __DIR__ . '/../dbconnect.php';
require_once __DIR__ . '/includes/inventory.php';

// Ensure full schema exists (noop if already there)
ensure_inventory_transactions_schema($conn);

// Filters
$q = trim($_GET['q'] ?? ''); // search in item name, reason, note
$itemId = (int)($_GET['item_id'] ?? 0);
$deltaType = trim($_GET['delta'] ?? ''); // '', 'inc', 'dec'
$from = trim($_GET['from'] ?? ''); // YYYY-MM-DD
$to = trim($_GET['to'] ?? '');   // YYYY-MM-DD
$page = max(1, (int)($_GET['page'] ?? 1));
$perPage = 25; $offset = ($page-1)*$perPage;

$where=[]; $types=''; $params=[];
if ($q !== '') { $like='%'.$q.'%'; $where[]='(rg.item_name LIKE ? OR it.reason LIKE ? OR it.note LIKE ?)'; $types.='sss'; $params[]=&$like; $params[]=&$like; $params[]=&$like; }
if ($itemId > 0) { $where[]='it.item_id = ?'; $types.='i'; $params[]=&$itemId; }
if ($deltaType === 'inc') { $where[]='it.delta > 0'; }
if ($deltaType === 'dec') { $where[]='it.delta < 0'; }
if ($from !== '') { $where[]='DATE(it.created_at) >= ?'; $types.='s'; $params[]=&$from; }
if ($to !== '') { $where[]='DATE(it.created_at) <= ?'; $types.='s'; $params[]=&$to; }
$whereSql = $where ? ('WHERE '.implode(' AND ',$where)) : '';

// Count
$total=0; if ($where){ $st=$conn->prepare("SELECT COUNT(*) cnt FROM inventory_transactions it JOIN relief_goods rg ON rg.id=it.item_id $whereSql"); if($types!=='') $st->bind_param($types,...$params); $st->execute(); $total=(int)($st->get_result()->fetch_assoc()['cnt']??0); }
else { $r=$conn->query('SELECT COUNT(*) cnt FROM inventory_transactions'); $total=(int)($r->fetch_assoc()['cnt']??0); }
$totalPages = max(1,(int)ceil($total/$perPage)); if ($page>$totalPages) $page=$totalPages; $offset = ($page-1)*$perPage;

// Load items for filter
$items=[]; $ri=$conn->query('SELECT id, item_name FROM relief_goods ORDER BY item_name'); while($row=$ri->fetch_assoc()) $items[]=$row;

// Load rows
$rows=[]; if ($where){
  $sql = "SELECT it.id, it.created_at, rg.item_name, it.delta, it.reason, it.note FROM inventory_transactions it JOIN relief_goods rg ON rg.id=it.item_id $whereSql ORDER BY it.created_at DESC, it.id DESC LIMIT ? OFFSET ?";
  $st=$conn->prepare($sql); $types2=$types.'ii'; $params2=$params; $lim=$perPage; $off=$offset; $params2[]=&$lim; $params2[]=&$off; $st->bind_param($types2,...$params2); $st->execute(); $res=$st->get_result();
} else {
  $st=$conn->prepare("SELECT it.id, it.created_at, rg.item_name, it.delta, it.reason, it.note FROM inventory_transactions it JOIN relief_goods rg ON rg.id=it.item_id ORDER BY it.created_at DESC, it.id DESC LIMIT ? OFFSET ?");
  $st->bind_param('ii',$perPage,$offset); $st->execute(); $res=$st->get_result();
}
while($r=$res->fetch_assoc()) $rows[]=$r;

require_once __DIR__ . '/includes/header.php';
?>

<div class="d-flex justify-content-between flex-wrap flex-md-nowrap align-items-center pt-3 pb-2 mb-3 border-bottom">
  <h1 class="h2 text-primary-custom"><i class="fas fa-clipboard-list me-2"></i>Inventory Log</h1>
</div>

<form class="mb-3" method="GET">
  <div class="row g-2 align-items-end">
    <div class="col-sm-6 col-md-3"><label class="form-label">Search</label><input class="form-control" name="q" value="<?php echo htmlspecialchars($q); ?>" placeholder="Item, reason, note"></div>
    <div class="col-sm-6 col-md-3"><label class="form-label">Item</label><select class="form-select" name="item_id"><option value="0">All</option><?php foreach($items as $it): ?><option value="<?php echo (int)$it['id']; ?>" <?php echo $itemId===(int)$it['id']?'selected':''; ?>><?php echo htmlspecialchars($it['item_name']); ?></option><?php endforeach; ?></select></div>
    <div class="col-sm-6 col-md-2"><label class="form-label">Delta</label><?php $d=$deltaType; ?><select class="form-select" name="delta"><option value="" <?php echo $d===''?'selected':''; ?>>All</option><option value="inc" <?php echo $d==='inc'?'selected':''; ?>>Increases</option><option value="dec" <?php echo $d==='dec'?'selected':''; ?>>Decreases</option></select></div>
    <div class="col-sm-6 col-md-2"><label class="form-label">From</label><input type="date" class="form-control" name="from" value="<?php echo htmlspecialchars($from); ?>"></div>
    <div class="col-sm-6 col-md-2"><label class="form-label">To</label><input type="date" class="form-control" name="to" value="<?php echo htmlspecialchars($to); ?>"></div>
    <div class="col-sm-2 col-md-2"><button class="btn btn-outline-primary w-100" type="submit"><i class="fas fa-search me-1"></i>Filter</button></div>
  </div>
</form>

<div class="card">
  <div class="card-header"><strong>Transactions</strong></div>
  <div class="card-body p-0">
    <div class="table-responsive">
      <table class="table table-hover mb-0">
        <thead class="table-light"><tr><th>Time</th><th>Item</th><th>Delta</th><th>Reason</th><th>Note</th></tr></thead>
        <tbody>
          <?php if(empty($rows)): ?>
            <tr><td colspan="5" class="text-center text-muted p-3">No transactions</td></tr>
          <?php else: foreach($rows as $r): ?>
            <tr>
              <td><?php echo htmlspecialchars(date('Y-m-d H:i', strtotime($r['created_at']))); ?></td>
              <td><?php echo htmlspecialchars($r['item_name']); ?></td>
              <td><span class="badge bg-<?php echo ((int)$r['delta']>=0?'success':'danger'); ?>"><?php echo (int)$r['delta']; ?></span></td>
              <td><?php echo htmlspecialchars((string)($r['reason']??'')); ?></td>
              <td class="text-muted small"><?php echo htmlspecialchars((string)($r['note']??'')); ?></td>
            </tr>
          <?php endforeach; endif; ?>
        </tbody>
      </table>
    </div>
  </div>
</div>

<?php if ($totalPages > 1): ?>
<nav class="mt-3" aria-label="Inventory pagination">
  <ul class="pagination">
    <?php
      $baseParams = $_GET; unset($baseParams['page']);
      $queryBase = http_build_query($baseParams);
      $makeLink = function($p) use ($queryBase){ return 'inventory_log.php?'.($queryBase?($queryBase.'&'):'').'page='.$p; };
    ?>
    <li class="page-item <?php echo $page<=1?'disabled':''; ?>">
      <a class="page-link" href="<?php echo $makeLink(max(1,$page-1)); ?>" aria-label="Previous">&laquo;</a>
    </li>
    <?php for($p=1; $p<=$totalPages; $p++): ?>
      <li class="page-item <?php echo $p===$page?'active':''; ?>">
        <a class="page-link" href="<?php echo $makeLink($p); ?>"><?php echo $p; ?></a>
      </li>
    <?php endfor; ?>
    <li class="page-item <?php echo $page>=$totalPages?'disabled':''; ?>">
      <a class="page-link" href="<?php echo $makeLink(min($totalPages,$page+1)); ?>" aria-label="Next">&raquo;</a>
    </li>
  </ul>
  <div class="text-muted small">Page <?php echo $page; ?> of <?php echo $totalPages; ?> (<?php echo $total; ?> total)</div>
</nav>
<?php endif; ?>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
