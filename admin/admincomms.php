<?php
require_once __DIR__ . '/session.php';
admin_require_login();
require_once __DIR__ . '/../dbconnect.php';
require_once __DIR__ . '/includes/communications.php';
include_once __DIR__ . '/../includes/audit.php';

ensure_communications_schema($conn);

// Flash helpers (admin side)
function flash_set_a($t,$m){ $_SESSION['admin_comm_flash']=['t'=>$t,'m'=>$m]; }
function flash_get_a(){ $f=$_SESSION['admin_comm_flash']??null; unset($_SESSION['admin_comm_flash']); return $f; }

// POST handlers: delete, mark-as-read (thread/bulk), new conversations and replies
if ($_SERVER['REQUEST_METHOD']==='POST') {
    if (!csrf_validate($_POST['csrf_token'] ?? '')) { flash_set_a('danger','Security check failed'); header('Location: admincomms.php'); exit; }
    $redirect = 'admincomms.php';
    if (!empty($_POST['redirect']) && strpos($_POST['redirect'], 'admincomms.php') === 0) { $redirect = $_POST['redirect']; }

  // Delete a single conversation (soft-delete for admin)
  if (isset($_POST['delete_thread'])) {
    $threadId = (int)$_POST['delete_thread'];
    if ($threadId > 0) {
      $st = $conn->prepare("UPDATE cswd_communications SET deleted_for_admin=1 WHERE id=? OR reply_to=?");
      $st->bind_param('ii', $threadId, $threadId); $st->execute(); $st->close();
      audit_log($conn, 'admin_delete_thread', 'Deleted thread '.$threadId, 'admin', $_SESSION['admin_username'] ?? null);
      flash_set_a('success','Conversation deleted for Admin.');
    }
    // After delete, drop thread param to avoid selecting a hidden thread
    header('Location: admincomms.php'); exit;
  }

    // Mark a single thread as read (LIGA-origin messages)
    if (isset($_POST['mark_thread_read'])) {
        $threadId = (int)$_POST['mark_thread_read'];
        if ($threadId > 0) {
            $st = $conn->prepare("UPDATE cswd_communications SET admin_read=1 WHERE (id=? OR reply_to=?) AND sender_role='brgy_liga' AND admin_read=0");
            $st->bind_param('ii', $threadId, $threadId); $st->execute(); $st->close();
            flash_set_a('success','Thread marked as read.');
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
                $sql = "UPDATE cswd_communications SET admin_read=1 WHERE admin_read=0 AND sender_role='brgy_liga' AND (id IN ($ph) OR reply_to IN ($ph))";
                $st = $conn->prepare($sql);
                $bindIds = array_merge($ids, $ids);
        $st->bind_param($types.$types, ...$bindIds); $st->execute(); $st->close();
        audit_log($conn, 'admin_mark_visible_read', 'Threads '.implode(',', $ids).' marked as read', 'admin', $_SESSION['admin_username'] ?? null);
                flash_set_a('success','All visible threads marked as read.');
            }
        }
        header('Location: ' . $redirect); exit;
    }

  // New conversation or Reply handler
    $replyTo = (int)($_POST['reply_to'] ?? 0);
    $message = trim((string)($_POST['message'] ?? ''));
    $subject = trim((string)($_POST['subject'] ?? ''));
    if ($message==='') { flash_set_a('danger','Message cannot be empty.'); header('Location: ' . $redirect); exit; }

    // Determine barangay from parent for replies
    $barangay = null;
    if ($replyTo>0) {
        $st=$conn->prepare('SELECT barangay FROM cswd_communications WHERE id=?'); $st->bind_param('i',$replyTo); $st->execute(); $st->bind_result($barangay); $st->fetch(); $st->close();
  } else {
    // For new conversation, require a target barangay dropdown selection
    $targetBarangay = trim((string)($_POST['target_barangay'] ?? ''));
    if ($targetBarangay === '') { flash_set_a('danger','Please select a barangay to start a conversation.'); header('Location: ' . $redirect); exit; }
    // Optional: validate against brgyliga table
    if ($chk = $conn->prepare('SELECT 1 FROM brgyliga WHERE barangay_name=? LIMIT 1')) {
      $chk->bind_param('s', $targetBarangay); $chk->execute(); $chk->store_result();
      if ($chk->num_rows === 0) { $chk->close(); flash_set_a('danger','Invalid barangay selected.'); header('Location: ' . $redirect); exit; }
      $chk->close();
    }
    $barangay = $targetBarangay;
    }

    $st = $conn->prepare("INSERT INTO cswd_communications (barangay, sender_role, sender_username, subject, message, reply_to, created_at, admin_read, liga_read) VALUES (?, 'admin', ?, ?, ?, ?, NOW(), 1, 0)");
    $adminUser = $_SESSION['admin_username'] ?? 'admin';
    $subj = ($replyTo>0 ? null : ($subject!==''?$subject:null));
    $st->bind_param('ssssi', $barangay, $adminUser, $subj, $message, $replyTo);
  if ($st->execute()) {
        // Mark all LIGA-origin messages in this thread as read as we just engaged
  if ($replyTo > 0) {
            $mu = $conn->prepare("UPDATE cswd_communications SET admin_read=1 WHERE (id=? OR reply_to=?) AND sender_role='brgy_liga' AND admin_read=0");
            $mu->bind_param('ii', $replyTo, $replyTo); $mu->execute(); $mu->close();
        }
  audit_log($conn, 'admin_send_message', ($replyTo>0?'Reply to ':'New thread: ').($replyTo>0?$replyTo:($subject?:'[no subject]')), 'admin', $_SESSION['admin_username'] ?? null);
    flash_set_a('success','Message sent.');
    } else { flash_set_a('danger','Failed to send reply.'); }
    header('Location: ' . $redirect); exit;
}

// Filters
$q = trim((string)($_GET['q'] ?? ''));
$barangayF = trim((string)($_GET['barangay'] ?? ''));

// Load barangays for filter
$barangays=[]; if ($res=$conn->query("SELECT DISTINCT barangay FROM cswd_communications WHERE barangay IS NOT NULL AND barangay<>'' ORDER BY barangay")) { while($r=$res->fetch_assoc()) $barangays[]=$r['barangay']; }

// Load full barangay list for Compose (from brgyliga)
$allBarangays=[]; if ($res=$conn->query("SELECT barangay_name FROM brgyliga ORDER BY barangay_name")) { while($r=$res->fetch_assoc()) $allBarangays[]=$r['barangay_name']; }

// Load latest per thread (parent rows)
$where = ['reply_to IS NULL', 'COALESCE(deleted_for_admin,0)=0']; $types=''; $params=[];
if ($q!==''){ $where[]='(subject LIKE CONCAT("%",?,"%") OR message LIKE CONCAT("%",?,"%"))'; $types.='ss'; $params[]=$q; $params[]=$q; }
if ($barangayF!==''){ $where[]='barangay=?'; $types.='s'; $params[]=$barangayF; }
$whereSql = 'WHERE '.implode(' AND ',$where);
$page = max(1, (int)($_GET['page'] ?? 1));
$perPage = 20; $offset = ($page-1)*$perPage;

// Count for pagination
$total=0; $countSql = "SELECT COUNT(*) cnt FROM cswd_communications $whereSql"; $stc=$conn->prepare($countSql); if($types!==''){ $stc->bind_param($types, ...$params);} $stc->execute(); $rc=$stc->get_result(); $total=(int)($rc->fetch_assoc()['cnt']??0); $stc->close();
$totalPages = max(1,(int)ceil($total/$perPage)); if ($page>$totalPages) { $page=$totalPages; $offset = ($page-1)*$perPage; }

$threads = [];
$sql = "SELECT id, barangay, subject, message, created_at, sender_role, sender_username, admin_read FROM cswd_communications $whereSql ORDER BY created_at DESC LIMIT ? OFFSET ?";
$st = $conn->prepare($sql); $types2=$types.'ii'; $params2=$params; $lim=$perPage; $off=$offset; if($types!==''){ $params2[]=&$lim; $params2[]=&$off; $st->bind_param($types2, ...$params2);} else { $st->bind_param('ii', $lim, $off);} $st->execute(); $res=$st->get_result(); while($r=$res->fetch_assoc()) $threads[]=$r; $st->close();

// Load replies per thread
$replies = [];
if (!empty($threads)){
  $ids = array_column($threads,'id');
  $ph = implode(',', array_fill(0,count($ids),'?'));
  $types = str_repeat('i', count($ids));
  $stmt=$conn->prepare("SELECT * FROM cswd_communications WHERE reply_to IN ($ph) ORDER BY created_at ASC");
  $stmt->bind_param($types, ...$ids); $stmt->execute(); $res=$stmt->get_result(); while($r=$res->fetch_assoc()){ $replies[$r['reply_to']][]=$r; }

  // Auto-mark visible LIGA-origin messages as read when viewing the page
  $types2 = $types.$types; $ids2 = array_merge($ids, $ids);
  $um = $conn->prepare("UPDATE cswd_communications SET admin_read=1 WHERE admin_read=0 AND sender_role='brgy_liga' AND (id IN ($ph) OR reply_to IN ($ph))");
  $um->bind_param($types2, ...$ids2); $um->execute(); $um->close();
}

// Extra safety: clear any remaining unread LIGA-origin messages once visiting Communications
$conn->query("UPDATE cswd_communications SET admin_read=1 WHERE admin_read=0 AND sender_role='brgy_liga'");

require_once __DIR__ . '/includes/header.php';
?>
<?php if ($f=flash_get_a()): ?>
  <div class="alert alert-<?= $f['t']==='success'?'success':'danger' ?>"><?= htmlspecialchars($f['m']); ?></div>
<?php endif; ?>

<?php
  // Build unread helper and select current thread
  $threadUnread = [];
  foreach ($threads as $t) {
    $hasUnread = ($t['sender_role']==='brgy_liga' && (int)($t['admin_read']??0)===0);
    if (!$hasUnread && !empty($replies[$t['id']])) {
      foreach ($replies[$t['id']] as $r) { if ($r['sender_role']==='brgy_liga' && (int)$r['admin_read']===0) { $hasUnread = true; break; } }
    }
    $threadUnread[$t['id']] = $hasUnread;
  }
  $selectedId = max(0, (int)($_GET['thread'] ?? 0));
  if ($selectedId===0 && !empty($threads)) { $selectedId = (int)$threads[0]['id']; }
  $selected = null; foreach ($threads as $t) { if ((int)$t['id']===$selectedId) { $selected = $t; break; } }
?>

<div class="pt-3 pb-2 mb-3 border-bottom d-flex justify-content-between align-items-center">
  <h1 class="h2 text-primary-custom mb-0"><i class="fas fa-comments me-2"></i>Communications</h1>
  <div class="d-flex align-items-center gap-2">
    <button class="btn btn-sm btn-primary" data-bs-toggle="modal" data-bs-target="#composeModal"><i class="fas fa-plus me-1"></i>New Conversation</button>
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
      <div class="card-body border-bottom">
        <form class="row g-2 align-items-end" method="GET">
          <div class="col-12">
            <input class="form-control" name="q" placeholder="Search subject/message" value="<?=htmlspecialchars($q)?>">
          </div>
          <div class="col-8">
            <select class="form-select" name="barangay">
              <option value="">All Barangays</option>
              <?php foreach($barangays as $b): ?>
                <option value="<?=htmlspecialchars($b)?>" <?=($barangayF===$b)?'selected':''?>><?=htmlspecialchars($b)?></option>
              <?php endforeach; ?>
            </select>
          </div>
          <div class="col-4 d-grid">
            <button class="btn btn-outline-primary" type="submit"><i class="fas fa-search me-1"></i>Search</button>
          </div>
        </form>
      </div>
      <div class="list-group list-group-flush" id="threadsList" style="max-height: 65vh; overflow:auto;">
        <?php if (empty($threads)): ?>
          <div class="p-3 text-muted">No conversations yet.</div>
        <?php else: foreach($threads as $t): $active=((int)$t['id']===$selectedId); ?>
          <a class="list-group-item list-group-item-action <?= $active?'active':'' ?>" data-thread-id="<?= (int)$t['id'] ?>" href="?<?= http_build_query(array_filter(['q'=>$q,'barangay'=>$barangayF,'page'=>$page,'thread'=>$t['id']])) ?>">
            <div class="d-flex w-100 justify-content-between">
              <strong class="mb-1"><?= htmlspecialchars($t['subject'] ?: ('Barangay '.$t['barangay'])) ?></strong>
              <small class="text-muted ms-2"><?= htmlspecialchars(substr($t['created_at'],0,16)) ?></small>
            </div>
            <div class="d-flex w-100 justify-content-between">
              <small class="text-muted">Brgy: <?= htmlspecialchars($t['barangay'] ?? 'N/A') ?></small>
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
            <?php $mk=function($p) use ($q,$barangayF){return 'admincomms.php?'.http_build_query(array_filter(['q'=>$q,'barangay'=>$barangayF,'page'=>$p]));}; ?>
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
            <div class="fw-semibold">Conversation — Brgy: <?= htmlspecialchars($selected['barangay'] ?? 'N/A') ?></div>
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
            <button type="submit" class="btn btn-sm btn-outline-danger" onclick="return confirm('Delete this conversation for Admin?');"><i class="fas fa-trash me-1"></i>Delete</button>
          </form>
          <?php endif; ?>
          <?php if ($selected && !empty($threadUnread[$selectedId])): ?>
          <form method="POST">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrf_token()) ?>">
            <input type="hidden" name="mark_thread_read" value="<?= (int)$selectedId ?>">
            <input type="hidden" name="redirect" value="<?= htmlspecialchars('admincomms.php?'.http_build_query(array_filter(['q'=>$q,'barangay'=>$barangayF,'page'=>$page,'thread'=>$selectedId]))) ?>">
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
          <?php foreach ($msgs as $m): $isLiga = ($m['sender_role']==='brgy_liga'); ?>
            <div class="d-flex mb-2 <?= $isLiga?'justify-content-start':'justify-content-end' ?>">
              <div class="p-2 rounded-3 shadow-sm" style="max-width:75%; background: <?= $isLiga?'#ffffff':'#dbeafe' ?>;">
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
          <input type="hidden" name="redirect" value="<?= htmlspecialchars('admincomms.php?'.http_build_query(array_filter(['q'=>$q,'barangay'=>$barangayF,'page'=>$page,'thread'=>$selectedId]))) ?>">
          <input class="form-control" name="message" placeholder="Type a message…" required>
          <button class="btn btn-primary" type="submit"><i class="fas fa-paper-plane me-1"></i>Send</button>
        </form>
      </div>
      <?php endif; ?>
    </div>
  </div>
</div>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
<!-- Compose Modal -->
<div class="modal fade" id="composeModal" tabindex="-1" aria-hidden="true">
  <div class="modal-dialog">
    <div class="modal-content">
      <div class="modal-header">
        <h5 class="modal-title"><i class="fas fa-plus me-2"></i>Start New Conversation</h5>
        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
      </div>
      <form method="POST">
        <div class="modal-body">
          <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrf_token()) ?>">
          <input type="hidden" name="reply_to" value="0">
          <input type="hidden" name="redirect" value="<?= htmlspecialchars('admincomms.php?'.http_build_query(array_filter(['q'=>$q,'barangay'=>$barangayF,'page'=>$page]))) ?>">
          <div class="mb-3">
            <label class="form-label">Barangay</label>
            <select name="target_barangay" class="form-select" required>
              <option value="">Select barangay…</option>
              <?php foreach($allBarangays as $b): ?>
                <option value="<?= htmlspecialchars($b) ?>"><?= htmlspecialchars($b) ?></option>
              <?php endforeach; ?>
            </select>
          </div>
          <div class="mb-3">
            <label class="form-label">Subject</label>
            <input type="text" class="form-control" name="subject" maxlength="200">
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
