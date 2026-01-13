<?php
require_once __DIR__ . '/includes/session.php';
require_once __DIR__ . '/../dbconnect.php';
require_once __DIR__ . '/includes/db_utils.php';
require_once __DIR__ . '/../admin/includes/communications.php';
include_once __DIR__ . '/../includes/csrf.php';
include_once __DIR__ . '/../includes/audit.php';
liga_require_login();

ensure_communications_schema($conn);

$username = $_SESSION['brgyliga_username'];
$barangay = '';
if ($stmt = $conn->prepare('SELECT barangay_name FROM brgyliga WHERE username = ?')) {
  $stmt->bind_param('s', $username);
  $stmt->execute();
  $stmt->bind_result($barangay);
  $stmt->fetch();
  $stmt->close();
}

// Flash
function flash_set($t,$m){ $_SESSION['liga_comm_flash']=['t'=>$t,'m'=>$m]; }
function flash_get(){ $f=$_SESSION['liga_comm_flash']??null; unset($_SESSION['liga_comm_flash']); return $f; }

// POST handlers: mark-as-read (thread/bulk) and new messages/replies
if ($_SERVER['REQUEST_METHOD']==='POST') {
  if (!csrf_validate($_POST['csrf_token'] ?? '')) { flash_set('danger','Security check failed.'); header('Location: ligacomms.php'); exit; }
  $redirect = 'ligacomms.php';
  if (!empty($_POST['redirect']) && strpos($_POST['redirect'], 'ligacomms.php') === 0) { $redirect = $_POST['redirect']; }

  // Per-thread mark as read (Admin-origin messages)
  if (isset($_POST['mark_thread_read'])) {
    $threadId = (int)$_POST['mark_thread_read'];
    if ($threadId > 0) {
      $st = $conn->prepare("UPDATE cswd_communications SET liga_read=1 WHERE (id=? OR reply_to=?) AND sender_role='admin' AND liga_read=0");
      $st->bind_param('ii', $threadId, $threadId); $st->execute(); $st->close();
      audit_log($conn, 'liga_mark_thread_read', 'Thread ID '.$threadId.' marked as read', 'brgy_liga', $username);
      flash_set('success','Thread marked as read.');
    }
    header('Location: ' . $redirect); exit;
  }

  // Bulk mark visible threads as read
  if (isset($_POST['mark_visible_read'])) {
    $idsRaw = trim((string)($_POST['thread_ids'] ?? ''));
    if ($idsRaw !== '') {
      $ids = array_values(array_filter(array_map('intval', explode(',', $idsRaw)), function($v){ return $v>0; }));
      if (!empty($ids)) {
        $ph = implode(',', array_fill(0, count($ids), '?'));
        $types = str_repeat('i', count($ids));
        $sql = "UPDATE cswd_communications SET liga_read=1 WHERE liga_read=0 AND sender_role='admin' AND (id IN ($ph) OR reply_to IN ($ph))";
        $st = $conn->prepare($sql);
        $bindIds = array_merge($ids, $ids);
        $st->bind_param($types.$types, ...$bindIds); $st->execute(); $st->close();
        audit_log($conn, 'liga_mark_visible_read', 'Threads '.implode(',', $ids).' marked as read', 'brgy_liga', $username);
        flash_set('success','All visible threads marked as read.');
      }
    }
    header('Location: ' . $redirect); exit;
  }

  // Delete a single conversation (soft-delete for LIGA)
  if (isset($_POST['delete_thread'])) {
    $threadId = (int)$_POST['delete_thread'];
    if ($threadId > 0) {
      $st = $conn->prepare("UPDATE cswd_communications SET deleted_for_liga=1 WHERE (barangay=? AND (id=? OR reply_to=?))");
      $st->bind_param('sii', $barangay, $threadId, $threadId); $st->execute(); $st->close();
      audit_log($conn, 'liga_delete_thread', 'Deleted thread '.$threadId, 'brgy_liga', $username);
      flash_set('success','Conversation deleted for Barangay LIGA.');
    }
    header('Location: ligacomms.php'); exit;
  }

  // Create new message or reply
  $subject = trim((string)($_POST['subject'] ?? ''));
  $message = trim((string)($_POST['message'] ?? ''));
  $replyTo = (int)($_POST['reply_to'] ?? 0);
  if ($message === '') { flash_set('danger','Message cannot be empty.'); header('Location: ' . $redirect); exit; }

  if ($replyTo > 0) {
    $sql = "INSERT INTO cswd_communications (barangay, sender_role, sender_username, subject, message, reply_to, created_at, admin_read, liga_read)
            VALUES (?, 'brgy_liga', ?, NULL, ?, ?, NOW(), 0, 1)";
    if ($st = $conn->prepare($sql)) {
      $st->bind_param('sssi', $barangay, $username, $message, $replyTo);
    } else { flash_set('danger','Server error (prep).'); header('Location: ' . $redirect); exit; }
  } else {
    $sql = "INSERT INTO cswd_communications (barangay, sender_role, sender_username, subject, message, reply_to, created_at, admin_read, liga_read)
            VALUES (?, 'brgy_liga', ?, ?, ?, NULL, NOW(), 0, 1)";
    if ($st = $conn->prepare($sql)) {
      $st->bind_param('ssss', $barangay, $username, $subject, $message);
    } else { flash_set('danger','Server error (prep).'); header('Location: ' . $redirect); exit; }
  }

  if ($st->execute()) { audit_log($conn, 'liga_send_message', ($replyTo>0?'Reply to ':'New thread: ').($replyTo>0?$replyTo:($subject?:'[no subject]')), 'brgy_liga', $username); flash_set('success','Message sent.'); } else { flash_set('danger','Failed to send message.'); }
  header('Location: ' . $redirect); exit;
}

// Filters and threads load (two-pane UI)
$q = trim((string)($_GET['q'] ?? ''));
$page = max(1, (int)($_GET['page'] ?? 1));
$perPage = 20; $offset = ($page-1)*$perPage;

$where = ['reply_to IS NULL', 'barangay=?', 'COALESCE(deleted_for_liga,0)=0']; $types='s'; $params=[$barangay];
if ($q!==''){ $where[]='(subject LIKE CONCAT("%",? ,"%") OR message LIKE CONCAT("%",? ,"%"))'; $types.='ss'; $params[]=$q; $params[]=$q; }
$whereSql = 'WHERE '.implode(' AND ',$where);

// Count total for pagination
$total=0; $countSql = "SELECT COUNT(*) cnt FROM cswd_communications $whereSql"; $stc=$conn->prepare($countSql); if($types!==''){ $stc->bind_param($types, ...$params);} $stc->execute(); $rc=$stc->get_result(); $total=(int)($rc->fetch_assoc()['cnt']??0); $stc->close();
$totalPages = max(1, (int)ceil($total/$perPage)); if ($page>$totalPages){ $page=$totalPages; $offset = ($page-1)*$perPage; }

$threads=[];
$sql = "SELECT id, subject, message, created_at, sender_role, sender_username, liga_read FROM cswd_communications $whereSql ORDER BY created_at DESC LIMIT ? OFFSET ?";
$st = $conn->prepare($sql); $types2=$types.'ii'; $params2=$params; $limit=$perPage; $off=$offset; if($types!==''){ $params2[]=&$limit; $params2[]=&$off; $st->bind_param($types2, ...$params2);} else { $st->bind_param('ii',$limit,$off);} $st->execute(); $res=$st->get_result(); while($r=$res->fetch_assoc()) $threads[]=$r; $st->close();

// Load replies per thread
$replies = [];
if (!empty($threads)){
  $ids = array_column($threads,'id');
  $ph = implode(',', array_fill(0,count($ids),'?'));
  $types = str_repeat('i', count($ids));
  $stmt=$conn->prepare("SELECT * FROM cswd_communications WHERE reply_to IN ($ph) ORDER BY created_at ASC");
  $stmt->bind_param($types, ...$ids); $stmt->execute(); $res=$stmt->get_result(); while($r=$res->fetch_assoc()){ $replies[$r['reply_to']][]=$r; }

  // Auto-mark visible Admin-origin messages as read when viewing the page
  $types2 = $types.$types; $ids2 = array_merge($ids, $ids);
  $um = $conn->prepare("UPDATE cswd_communications SET liga_read=1 WHERE liga_read=0 AND sender_role='admin' AND (id IN ($ph) OR reply_to IN ($ph))");
  $um->bind_param($types2, ...$ids2); $um->execute(); $um->close();
}

// Extra safety: clear any remaining unread Admin-origin messages for this barangay
$st2 = $conn->prepare("UPDATE cswd_communications SET liga_read=1 WHERE liga_read=0 AND sender_role='admin' AND barangay=?");
$st2->bind_param('s',$barangay); $st2->execute(); $st2->close();

// Build unread helper and pick selected thread
$threadUnread = [];
foreach ($threads as $t) {
  $hasUnread = ($t['sender_role']==='admin' && (int)($t['liga_read']??0)===0);
  if (!$hasUnread && !empty($replies[$t['id']])) {
    foreach ($replies[$t['id']] as $r) { if ($r['sender_role']==='admin' && (int)$r['liga_read']===0) { $hasUnread = true; break; } }
  }
  $threadUnread[$t['id']] = $hasUnread;
}
$selectedId = max(0, (int)($_GET['thread'] ?? 0));
if ($selectedId===0 && !empty($threads)) { $selectedId = (int)$threads[0]['id']; }
$selected = null; foreach ($threads as $t) { if ((int)$t['id']===$selectedId) { $selected = $t; break; } }
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1" />
  <title>Communications — Barangay LIGA</title>
  <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet" />
  <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css" rel="stylesheet" />
  <link href="../assets/css/app.css" rel="stylesheet" />
  <style>
    body { background-color: #f8f9fc; }
    .navbar-gradient { background: linear-gradient(135deg, #667eea 0%, #764ba2 100%); }
    .text-primary-custom { color: #667eea !important; }
  </style>
  </head>
<body>
  <nav class="navbar navbar-expand-lg navbar-dark navbar-gradient">
    <div class="container-fluid">
      <a class="navbar-brand" href="#"><i class="fa fa-comments me-2"></i>Communications</a>
      <button class="navbar-toggler" type="button" data-bs-toggle="collapse" data-bs-target="#ligaCommNav" aria-controls="ligaCommNav" aria-expanded="false" aria-label="Toggle navigation">
        <span class="navbar-toggler-icon"></span>
      </button>
      <div class="collapse navbar-collapse" id="ligaCommNav">
        <div class="ms-auto d-flex align-items-center gap-3 mt-3 mt-lg-0">
          <span class="text-white-50 small">Signed in as <?= htmlspecialchars($username) ?></span>
          <a class="btn btn-sm btn-outline-light" href="logout.php"><i class="fa fa-right-from-bracket me-1"></i>Logout</a>
        </div>
      </div>
    </div>
  </nav>

  <div class="container my-4">
    <?php if ($f=flash_get()): ?>
      <div class="alert alert-<?= $f['t']==='success'?'success':'danger' ?>"><?= htmlspecialchars($f['m']); ?></div>
    <?php endif; ?>

    <div class="pt-3 pb-2 mb-3 border-bottom d-flex flex-column flex-lg-row align-items-start align-items-lg-center justify-content-between gap-2">
      <div class="d-flex align-items-center gap-2 flex-wrap">
        <a href="dashboard.php" class="btn btn-outline-secondary"><i class="fa fa-arrow-left me-1"></i>Back to Dashboard</a>
        <h1 class="h4 text-primary-custom mb-0"><i class="fas fa-comments me-2"></i>Communications</h1>
      </div>
      <div class="d-flex align-items-center gap-2 flex-wrap w-100 w-lg-auto">
        <button class="btn btn-sm btn-primary" data-bs-toggle="modal" data-bs-target="#composeModal"><i class="fas fa-plus me-1"></i>New Conversation</button>
        <form class="d-inline flex-grow-1 flex-lg-grow-0" method="GET">
          <div class="input-group input-group-sm w-100 w-lg-auto">
            <input class="form-control" name="q" placeholder="Search subject/message" value="<?= htmlspecialchars($q) ?>">
            <button class="btn btn-outline-primary" type="submit"><i class="fas fa-search"></i></button>
          </div>
        </form>
        <form id="markVisibleForm" method="POST" class="d-inline">
          <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrf_token()) ?>">
          <input type="hidden" name="mark_visible_read" value="1">
          <input type="hidden" name="thread_ids" id="threadIdsField">
          <button type="button" class="btn btn-sm btn-outline-success" onclick="markAllVisible()"><i class="fas fa-check-double me-1"></i>Mark all visible as read</button>
        </form>
      </div>
    </div>

    <div class="row g-3">
      <!-- Threads sidebar -->
      <div class="col-12 col-lg-4">
        <div class="card h-100">
          <div class="list-group list-group-flush" id="threadsList" style="max-height: 65vh; overflow:auto;">
            <?php if (empty($threads)): ?>
              <div class="p-3 text-muted">No conversations yet.</div>
            <?php else: foreach($threads as $t): $active=((int)$t['id']===$selectedId); ?>
              <a class="list-group-item list-group-item-action <?= $active?'active':'' ?>" data-thread-id="<?= (int)$t['id'] ?>" href="?<?= http_build_query(array_filter(['q'=>$q,'page'=>$page,'thread'=>$t['id']])) ?>">
                <div class="d-flex w-100 justify-content-between">
                  <strong class="mb-1"><?= htmlspecialchars($t['subject'] ?: 'Conversation') ?></strong>
                  <small class="text-muted ms-2"><?= htmlspecialchars(substr($t['created_at'],0,16)) ?></small>
                </div>
                <div class="d-flex w-100 justify-content-between">
                  <small class="text-muted">With CSWD</small>
                  <?php if (!empty($threadUnread[$t['id']])): ?><span class="badge bg-danger">Unread</span><?php endif; ?>
                </div>
                <div class="small text-muted text-truncate">By <?= htmlspecialchars($t['sender_username']) ?> (<?= htmlspecialchars($t['sender_role']) ?>) — <?= htmlspecialchars(mb_strimwidth($t['message'],0,60,'…','UTF-8')) ?></div>
              </a>
            <?php endforeach; endif; ?>
          </div>
          <?php if ($totalPages > 1): ?>
          <div class="card-footer py-2">
            <nav aria-label="Threads pagination">
              <ul class="pagination pagination-sm mb-0">
                <?php $mk=function($p) use ($q){return 'ligacomms.php?'.http_build_query(array_filter(['q'=>$q,'page'=>$p]));}; ?>
                <li class="page-item <?= $page<=1?'disabled':'' ?>"><a class="page-link" href="<?= $mk(max(1,$page-1)) ?>">&laquo;</a></li>
                <?php for($p=1;$p<=$totalPages;$p++): ?>
                  <li class="page-item <?= $p===$page?'active':'' ?>"><a class="page-link" href="<?= $mk($p) ?>"><?= $p ?></a></li>
                <?php endfor; ?>
                <li class="page-item <?= $page>=$totalPages?'disabled':'' ?>"><a class="page-link" href="<?= $mk(min($totalPages,$page+1)) ?>">&raquo;</a></li>
              </ul>
            </nav>
          </div>
          <?php endif; ?>
        </div>
      </div>

      <!-- Conversation pane -->
      <div class="col-12 col-lg-8">
        <div class="card h-100 d-flex flex-column">
          <div class="card-header d-flex justify-content-between align-items-center">
            <div>
              <?php if ($selected): ?>
                <div class="fw-semibold">Conversation — <?= htmlspecialchars($barangay) ?></div>
                <?php if (!empty($selected['subject'])): ?><div class="small text-muted">Subject: <?= htmlspecialchars($selected['subject']) ?></div><?php endif; ?>
              <?php else: ?>
                <div class="fw-semibold">No conversation selected</div>
              <?php endif; ?>
            </div>
            <div class="d-flex gap-2">
              <?php if ($selected): ?>
              <form method="POST">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrf_token()) ?>">
                <input type="hidden" name="delete_thread" value="<?= (int)$selectedId ?>">
                <button type="submit" class="btn btn-sm btn-outline-danger" onclick="return confirm('Delete this conversation for Barangay LIGA?');"><i class="fas fa-trash me-1"></i>Delete</button>
              </form>
              <?php endif; ?>
              <?php if ($selected && !empty($threadUnread[$selectedId])): ?>
              <form method="POST">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrf_token()) ?>">
                <input type="hidden" name="mark_thread_read" value="<?= (int)$selectedId ?>">
                <input type="hidden" name="redirect" value="<?= htmlspecialchars('ligacomms.php?'.http_build_query(array_filter(['q'=>$q,'page'=>$page,'thread'=>$selectedId]))) ?>">
                <button type="submit" class="btn btn-sm btn-outline-success"><i class="fas fa-check me-1"></i>Mark as read</button>
              </form>
              <?php endif; ?>
            </div>
          </div>

          <div class="card-body" style="height:55vh; overflow:auto; background:#f8f9fc;">
            <?php if (!$selected): ?>
              <div class="text-center text-muted mt-5">Select a conversation from the left.</div>
            <?php else: ?>
              <?php
                $msgs = [$selected];
                if (!empty($replies[$selectedId])) { foreach ($replies[$selectedId] as $r) { $msgs[] = $r; } }
              ?>
              <?php foreach ($msgs as $m): $isAdmin = ($m['sender_role']==='admin'); ?>
                <div class="d-flex mb-2 <?= $isAdmin?'justify-content-start':'justify-content-end' ?>">
                  <div class="p-2 rounded-3 shadow-sm" style="max-width:75%; background: <?= $isAdmin?'#ffffff':'#dbeafe' ?>;">
                    <div class="small text-muted mb-1"><?= htmlspecialchars($m['sender_username']) ?> (<?= htmlspecialchars($m['sender_role']) ?>) • <?= htmlspecialchars($m['created_at']) ?></div>
                    <div><?= nl2br(htmlspecialchars($m['message'])) ?></div>
                  </div>
                </div>
              <?php endforeach; ?>
            <?php endif; ?>
          </div>

          <?php if ($selected): ?>
          <div class="card-footer">
            <form class="d-flex gap-2" method="POST">
              <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrf_token()) ?>">
              <input type="hidden" name="reply_to" value="<?= (int)$selectedId ?>">
              <input type="hidden" name="redirect" value="<?= htmlspecialchars('ligacomms.php?'.http_build_query(array_filter(['q'=>$q,'page'=>$page,'thread'=>$selectedId]))) ?>">
              <input class="form-control" name="message" placeholder="Type a message…" required>
              <button class="btn btn-primary" type="submit"><i class="fas fa-paper-plane me-1"></i>Send</button>
            </form>
          </div>
          <?php endif; ?>
        </div>
      </div>
    </div>
  </div>

  <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
  <!-- Compose Modal -->
  <div class="modal fade" id="composeModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog">
      <div class="modal-content">
        <div class="modal-header">
          <h5 class="modal-title"><i class="fas fa-plus me-2"></i>New Conversation</h5>
          <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
        </div>
        <form method="POST">
          <div class="modal-body">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrf_token()) ?>">
            <input type="hidden" name="redirect" value="<?= htmlspecialchars('ligacomms.php?'.http_build_query(array_filter(['q'=>$q,'page'=>$page]))) ?>">
            <div class="mb-3">
              <label class="form-label">Subject</label>
              <input type="text" class="form-control" name="subject" maxlength="200" required>
            </div>
            <div class="mb-3">
              <label class="form-label">Message</label>
              <textarea class="form-control" name="message" rows="4" required></textarea>
            </div>
          </div>
          <div class="modal-footer">
            <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
            <button type="submit" class="btn btn-primary"><i class="fas fa-paper-plane me-1"></i>Send</button>
          </div>
        </form>
      </div>
    </div>
  </div>
  <script>
    function markAllVisible(){
      const items = document.querySelectorAll('#threadsList .list-group-item[data-thread-id]');
      const ids = Array.from(items).map(a => a.getAttribute('data-thread-id')).filter(Boolean);
      document.getElementById('threadIdsField').value = ids.join(',');
      document.getElementById('markVisibleForm').submit();
    }
  </script>
</body>
</html>
