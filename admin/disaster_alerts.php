<?php
require_once __DIR__ . '/session.php';
admin_require_login();
require_once __DIR__ . '/../dbconnect.php';
require_once __DIR__ . '/includes/alerts.php';
require_once __DIR__ . '/../includes/audit.php';

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
ensure_disaster_alerts_schema($conn);

function csrf_ok(){ return csrf_validate($_POST['csrf_token'] ?? ''); }
function clean($s){ return trim($s ?? ''); }

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_ok()) { header('Location: disaster_alerts.php?e=csrf'); exit; }
    $act = $_POST['action'] ?? '';
    try {
        if ($act === 'create') {
            $barangay = clean($_POST['barangay'] ?? ''); if ($barangay==='ALL') $barangay = null;
            $alert_type = clean($_POST['alert_type'] ?? '');
            $description = clean($_POST['description'] ?? '');
            $severity = clean($_POST['severity'] ?? ''); if ($severity==='') $severity = null;
            if ($alert_type === '' || $description === '') { header('Location: disaster_alerts.php?err=missing'); exit; }
            $cb = $_SESSION['admin_username'] ?? 'admin';
            $st = $conn->prepare('INSERT INTO disaster_alerts (barangay, alert_type, description, severity, created_by) VALUES (?,?,?,?,?)');
            $st->bind_param('sssss', $barangay, $alert_type, $description, $severity, $cb);
            $st->execute();
            audit_log($conn, 'admin_create_alert', ($barangay?:'ALL').': '.$alert_type, 'admin', $_SESSION['admin_username'] ?? null);
            header('Location: disaster_alerts.php?ok=1'); exit;
        }
        if ($act === 'update') {
            $id = (int)($_POST['id'] ?? 0); if ($id<=0){ header('Location: disaster_alerts.php?err=badid'); exit; }
            $barangay = clean($_POST['barangay'] ?? ''); if ($barangay==='ALL') $barangay = null;
            $alert_type = clean($_POST['alert_type'] ?? '');
            $description = clean($_POST['description'] ?? '');
            $severity = clean($_POST['severity'] ?? ''); if ($severity==='') $severity = null;
            $st = $conn->prepare('UPDATE disaster_alerts SET barangay=?, alert_type=?, description=?, severity=? WHERE id=?');
            $st->bind_param('ssssi', $barangay, $alert_type, $description, $severity, $id);
            $st->execute();
            audit_log($conn, 'admin_update_alert', 'ID '.$id.' -> '.($barangay?:'ALL').': '.$alert_type, 'admin', $_SESSION['admin_username'] ?? null);
            header('Location: disaster_alerts.php?ok=1'); exit;
        }
        if ($act === 'delete') {
            $id = (int)($_POST['id'] ?? 0); if ($id<=0){ header('Location: disaster_alerts.php?err=badid'); exit; }
            $st = $conn->prepare('DELETE FROM disaster_alerts WHERE id=?');
            $st->bind_param('i',$id); $st->execute();
            audit_log($conn, 'admin_delete_alert', 'ID '.$id, 'admin', $_SESSION['admin_username'] ?? null);
            header('Location: disaster_alerts.php?ok=1'); exit;
        }
        header('Location: disaster_alerts.php?err=unknown'); exit;
    } catch (Throwable $e) { header('Location: disaster_alerts.php?err=server'); exit; }
}

// Filters
$q = clean($_GET['q'] ?? '');
$brgy = clean($_GET['barangay'] ?? '');
$sev = clean($_GET['severity'] ?? '');
$page = max(1,(int)($_GET['page'] ?? 1)); $per=10; $off=($page-1)*$per;

$where=[]; $types=''; $params=[];
if ($q!==''){ $like='%'.$q.'%'; $where[]='(alert_type LIKE ? OR description LIKE ?)'; $types.='ss'; $params[]=&$like; $params[]=&$like; }
if ($brgy!==''){ if (strtoupper($brgy)==='ALL'){ $where[]='(barangay IS NULL OR barangay="")'; } else { $where[]='barangay=?'; $types.='s'; $params[]=&$brgy; } }
if (in_array($sev,['Info','Advisory','Warning','Emergency'],true)){ $where[]='severity=?'; $types.='s'; $params[]=&$sev; }
$whereSql = $where?('WHERE '.implode(' AND ',$where)) : '';

// Count & list
$total=0; $rows=[];
$sqlC = 'SELECT COUNT(*) c FROM disaster_alerts '.$whereSql; $st=$conn->prepare($sqlC); if($types!=='') $st->bind_param($types,...$params); $st->execute(); $total=(int)($st->get_result()->fetch_assoc()['c']??0);
$totalPages=max(1,(int)ceil($total/$per)); if ($page>$totalPages) $page=$totalPages; $off=($page-1)*$per;
$sqlL = 'SELECT id, COALESCE(barangay, "ALL") AS barangay, alert_type, description, IFNULL(severity, "") AS severity, DATE_FORMAT(created_at, "%Y-%m-%d %H:%i") AS created_at FROM disaster_alerts '.$whereSql.' ORDER BY created_at DESC, id DESC LIMIT ? OFFSET ?';
$st=$conn->prepare($sqlL); if($types!==''){ $types2=$types.'ii'; $params2=$params; $lim=$per; $ofs=$off; $params2[]=&$lim; $params2[]=&$ofs; $st->bind_param($types2,...$params2);} else { $st->bind_param('ii',$per,$off);} $st->execute(); $res=$st->get_result(); while($res && ($r=$res->fetch_assoc())) $rows[]=$r;

require_once __DIR__ . '/includes/header.php';
?>

<div class="d-flex justify-content-between flex-wrap flex-md-nowrap align-items-center pt-3 pb-2 mb-3 border-bottom">
  <h1 class="h2 text-primary-custom"><i class="fas fa-bullhorn me-2"></i>Disaster Alerts</h1>
  <div class="small text-muted">Create and broadcast alerts to residents</div>
</div>

<?php if (isset($_GET['ok'])): ?><div class="alert alert-success">Changes saved.</div><?php endif; ?>
<?php if (isset($_GET['err'])): ?><div class="alert alert-warning">Action failed (<?php echo htmlspecialchars($_GET['err']); ?>).</div><?php endif; ?>

<div class="card mb-3">
  <div class="card-header d-flex justify-content-between align-items-center">
    <strong>Alerts</strong>
    <button class="btn btn-primary btn-sm" data-bs-toggle="modal" data-bs-target="#addAlertModal"><i class="fas fa-plus me-1"></i>Add Alert</button>
  </div>
  <div class="card-body">
    <form class="row g-2 mb-3" method="GET" action="">
      <div class="col-sm-5"><input class="form-control" name="q" value="<?php echo htmlspecialchars($q); ?>" placeholder="Search alerts"></div>
      <div class="col-sm-3"><input class="form-control" name="barangay" value="<?php echo htmlspecialchars($brgy); ?>" placeholder="Barangay (ALL for global)"></div>
      <div class="col-sm-3">
        <?php $sv=$sev; ?>
        <select class="form-select" name="severity">
          <option value="">All severities</option>
          <option value="Info" <?php echo $sv==='Info'?'selected':''; ?>>Info</option>
          <option value="Advisory" <?php echo $sv==='Advisory'?'selected':''; ?>>Advisory</option>
          <option value="Warning" <?php echo $sv==='Warning'?'selected':''; ?>>Warning</option>
          <option value="Emergency" <?php echo $sv==='Emergency'?'selected':''; ?>>Emergency</option>
        </select>
      </div>
      <div class="col-sm-1 d-grid"><button class="btn btn-outline-primary" type="submit"><i class="fas fa-search"></i></button></div>
    </form>
    <div class="table-responsive">
      <table class="table table-hover">
        <thead class="table-light"><tr><th>Time</th><th>Barangay</th><th>Severity</th><th>Type</th><th>Description</th><th class="text-end">Actions</th></tr></thead>
        <tbody>
          <?php if (empty($rows)): ?>
            <tr><td colspan="6" class="text-center text-muted p-3">No alerts</td></tr>
          <?php else: foreach ($rows as $r): ?>
            <tr>
              <td class="text-nowrap"><?php echo htmlspecialchars($r['created_at']); ?></td>
              <td><?php echo htmlspecialchars($r['barangay']); ?></td>
              <td><?php echo htmlspecialchars($r['severity']); ?></td>
              <td><?php echo htmlspecialchars($r['alert_type']); ?></td>
              <td class="small text-muted"><?php echo htmlspecialchars($r['description']); ?></td>
              <td class="text-end">
                <button class="btn btn-sm btn-outline-primary" data-bs-toggle="modal" data-bs-target="#editAlert-<?php echo (int)$r['id']; ?>"><i class="fas fa-edit"></i></button>
                <form method="POST" class="d-inline" onsubmit="return confirm('Delete this alert?');">
                  <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(csrf_token()); ?>">
                  <input type="hidden" name="action" value="delete">
                  <input type="hidden" name="id" value="<?php echo (int)$r['id']; ?>">
                  <button class="btn btn-sm btn-outline-danger"><i class="fas fa-trash"></i></button>
                </form>
              </td>
            </tr>
            <div class="modal fade" id="editAlert-<?php echo (int)$r['id']; ?>" tabindex="-1" aria-hidden="true">
              <div class="modal-dialog modal-lg modal-dialog-centered"><div class="modal-content">
                <div class="modal-header"><h5 class="modal-title"><i class="fas fa-edit me-2"></i>Edit Alert</h5><button class="btn-close" data-bs-dismiss="modal"></button></div>
                <form method="POST">
                  <div class="modal-body">
                    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(csrf_token()); ?>">
                    <input type="hidden" name="action" value="update">
                    <input type="hidden" name="id" value="<?php echo (int)$r['id']; ?>">
                    <div class="row g-3">
                      <div class="col-md-4"><label class="form-label">Barangay</label><input class="form-control" name="barangay" value="<?php echo htmlspecialchars($r['barangay']==='ALL'?'':$r['barangay']); ?>" placeholder="ALL for global"></div>
                      <div class="col-md-4"><label class="form-label">Severity</label><?php $sv=$r['severity']; ?><select class="form-select" name="severity"><option value="">Unspecified</option><option value="Info" <?php echo $sv==='Info'?'selected':''; ?>>Info</option><option value="Advisory" <?php echo $sv==='Advisory'?'selected':''; ?>>Advisory</option><option value="Warning" <?php echo $sv==='Warning'?'selected':''; ?>>Warning</option><option value="Emergency" <?php echo $sv==='Emergency'?'selected':''; ?>>Emergency</option></select></div>
                      <div class="col-md-4"><label class="form-label">Type</label><input class="form-control" name="alert_type" value="<?php echo htmlspecialchars($r['alert_type']); ?>" required></div>
                      <div class="col-12"><label class="form-label">Description</label><textarea class="form-control" name="description" rows="3" required><?php echo htmlspecialchars($r['description']); ?></textarea></div>
                    </div>
                  </div>
                  <div class="modal-footer"><button class="btn btn-outline-secondary" type="button" data-bs-dismiss="modal">Cancel</button><button class="btn btn-success" type="submit"><i class="fas fa-save me-1"></i>Save</button></div>
                </form>
              </div></div>
            </div>
          <?php endforeach; endif; ?>
        </tbody>
      </table>
    </div>
    <?php if ($totalPages>1): ?>
      <nav><ul class="pagination pagination-sm">
        <?php $base=$_GET; unset($base['page']); $baseUrl='disaster_alerts.php?'.http_build_query($base); ?>
        <li class="page-item <?php echo $page<=1?'disabled':''; ?>"><a class="page-link" href="<?php echo htmlspecialchars($baseUrl.'&page='.(max(1,$page-1))); ?>">&laquo;</a></li>
        <?php for($p=1;$p<=$totalPages;$p++): ?>
          <li class="page-item <?php echo $p===$page?'active':''; ?>"><a class="page-link" href="<?php echo htmlspecialchars($baseUrl.'&page='.$p); ?>"><?php echo $p; ?></a></li>
        <?php endfor; ?>
        <li class="page-item <?php echo $page>=$totalPages?'disabled':''; ?>"><a class="page-link" href="<?php echo htmlspecialchars($baseUrl.'&page='.(min($totalPages,$page+1))); ?>">&raquo;</a></li>
      </ul></nav>
    <?php endif; ?>
  </div>
</div>

<div class="modal fade" id="addAlertModal" tabindex="-1" aria-hidden="true">
  <div class="modal-dialog modal-lg modal-dialog-centered"><div class="modal-content">
    <div class="modal-header"><h5 class="modal-title"><i class="fas fa-plus me-2"></i>Add Alert</h5><button class="btn-close" data-bs-dismiss="modal"></button></div>
    <form method="POST">
      <div class="modal-body">
        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(csrf_token()); ?>">
        <input type="hidden" name="action" value="create">
        <div class="row g-3">
          <div class="col-md-4"><label class="form-label">Barangay</label><input class="form-control" name="barangay" placeholder="ALL for global"></div>
          <div class="col-md-4"><label class="form-label">Severity</label><select class="form-select" name="severity"><option value="">Unspecified</option><option value="Info">Info</option><option value="Advisory">Advisory</option><option value="Warning">Warning</option><option value="Emergency">Emergency</option></select></div>
          <div class="col-md-4"><label class="form-label">Type</label><input class="form-control" name="alert_type" required></div>
          <div class="col-12"><label class="form-label">Description</label><textarea class="form-control" name="description" rows="3" required></textarea></div>
        </div>
      </div>
      <div class="modal-footer"><button class="btn btn-outline-secondary" type="button" data-bs-dismiss="modal">Cancel</button><button class="btn btn-primary" type="submit"><i class="fas fa-plus me-1"></i>Add</button></div>
    </form>
  </div></div>
</div>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
