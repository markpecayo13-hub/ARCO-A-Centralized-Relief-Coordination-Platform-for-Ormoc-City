<?php
require_once __DIR__ . '/session.php';
admin_require_login();
require_once __DIR__ . '/../dbconnect.php';

// Filters
$q = trim($_GET['q'] ?? '');
$user = trim($_GET['user'] ?? '');
$role = trim($_GET['role'] ?? '');
$page = max(1, (int)($_GET['page'] ?? 1));
$perPage = 20; $offset = ($page-1)*$perPage;

$where=[]; $types=''; $params=[];
if ($q!==''){ $like='%'.$q.'%'; $where[]='(action LIKE ? OR details LIKE ?)'; $types.='ss'; $params[]=&$like; $params[]=&$like; }
if ($user!==''){ $where[]='username = ?'; $types.='s'; $params[]=&$user; }
if ($role!==''){ $where[]='role = ?'; $types.='s'; $params[]=&$role; }
$whereSql = $where?('WHERE '.implode(' AND ',$where)) : '';

// Count
$total=0; if ($where){ $st=$conn->prepare("SELECT COUNT(*) cnt FROM audit_log $whereSql"); if($types!=='') $st->bind_param($types,...$params); $st->execute(); $total=(int)($st->get_result()->fetch_assoc()['cnt']??0); }
else { $r=$conn->query('SELECT COUNT(*) cnt FROM audit_log'); $total=(int)($r->fetch_assoc()['cnt']??0); }
$totalPages = max(1,(int)ceil($total/$perPage)); if ($page>$totalPages) $page=$totalPages; $offset = ($page-1)*$perPage;

// Load
$rows=[]; if ($where){
  $sql="SELECT id, action, username, role, session_id, DATE_FORMAT(timestamp,'%Y-%m-%d %H:%i:%s') ts, details FROM audit_log $whereSql ORDER BY timestamp DESC LIMIT ? OFFSET ?";
  $st=$conn->prepare($sql); $types2=$types.'ii'; $params2=$params; $lim=$perPage; $off=$offset; $params2[]=&$lim; $params2[]=&$off; $st->bind_param($types2,...$params2); $st->execute(); $res=$st->get_result();
} else {
  $st=$conn->prepare("SELECT id, action, username, role, session_id, DATE_FORMAT(timestamp,'%Y-%m-%d %H:%i:%s') ts, details FROM audit_log ORDER BY timestamp DESC LIMIT ? OFFSET ?");
  $st->bind_param('ii',$perPage,$offset); $st->execute(); $res=$st->get_result();
}
while($r=$res->fetch_assoc()) $rows[]=$r;

require_once __DIR__ . '/includes/header.php';
?>

<div class="d-flex justify-content-between flex-wrap flex-md-nowrap align-items-center pt-3 pb-2 mb-3 border-bottom">
  <h1 class="h2 text-primary-custom"><i class="fas fa-clipboard-list me-2"></i>Audit Log</h1>
</div>

<form class="mb-3" method="GET">
  <div class="row g-2 align-items-end">
    <div class="col-sm-6 col-md-4"><label class="form-label">Search</label><input class="form-control" name="q" value="<?php echo htmlspecialchars($q); ?>" placeholder="Action or details"></div>
    <div class="col-sm-3 col-md-3"><label class="form-label">User</label><input class="form-control" name="user" value="<?php echo htmlspecialchars($user); ?>"></div>
    <div class="col-sm-3 col-md-3"><label class="form-label">Role</label><input class="form-control" name="role" value="<?php echo htmlspecialchars($role); ?>"></div>
    <div class="col-sm-2 col-md-2"><button class="btn btn-outline-primary w-100" type="submit"><i class="fas fa-search me-1"></i>Filter</button></div>
  </div>
</form>

<div class="card">
  <div class="card-header"><strong>Log Entries</strong></div>
  <div class="card-body p-0">
    <div class="table-responsive">
      <table class="table table-hover mb-0">
        <thead class="table-light"><tr><th>Time</th><th>User</th><th>Role</th><th>Action</th><th>Details</th><th>Session</th></tr></thead>
        <tbody>
          <?php if (empty($rows)): ?>
            <tr><td colspan="6" class="text-center text-muted p-3">No records.</td></tr>
          <?php else: foreach($rows as $row): ?>
            <tr>
              <td><?php echo htmlspecialchars($row['ts']); ?></td>
              <td><?php echo htmlspecialchars($row['username']); ?></td>
              <td><?php echo htmlspecialchars($row['role']); ?></td>
              <td><?php echo htmlspecialchars($row['action']); ?></td>
              <td><?php echo nl2br(htmlspecialchars($row['details'])); ?></td>
              <td class="text-muted small"><?php echo htmlspecialchars($row['session_id']); ?></td>
            </tr>
          <?php endforeach; endif; ?>
        </tbody>
      </table>
    </div>
  </div>
</div>

<?php if ($totalPages > 1): ?>
<nav class="mt-3" aria-label="Audit pagination">
  <ul class="pagination">
    <?php
      $baseParams = $_GET; unset($baseParams['page']);
      $queryBase = http_build_query($baseParams);
      $makeLink = function($p) use ($queryBase){ return 'audit_log.php?'.($queryBase?($queryBase.'&'):'').'page='.$p; };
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