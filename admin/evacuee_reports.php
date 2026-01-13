<?php
require_once __DIR__.'/includes/header.php';
require_once __DIR__.'/../dbconnect.php';
require_once __DIR__.'/../brgy_liga/includes/db_utils.php';
require_once __DIR__.'/../includes/csrf.php';

// Simplified: focus on new live tallies + finalized snapshots only.
$barangay = isset($_GET['barangay']) ? trim($_GET['barangay']) : '';
$flash=''; $error='';

// Optional archive / cleanup action for legacy evacuee_reports table
if($_SERVER['REQUEST_METHOD']==='POST'){
  if(!function_exists('csrf_verify') || csrf_verify($_POST['csrf_token'] ?? '')){
    $act = $_POST['action'] ?? '';
    if($act==='archive_legacy_reports'){
      $legacyExists = false; if($res=$conn->query("SHOW TABLES LIKE 'evacuee_reports'")){ $legacyExists = $res->num_rows>0; $res->close(); }
      if($legacyExists){
        $conn->query("CREATE TABLE IF NOT EXISTS evacuee_reports_archive (id INT, created_at DATETIME, barangay_name VARCHAR(150), evacuation_center VARCHAR(255), num_families INT, remarks TEXT, submitted_by VARCHAR(255), archived_at DATETIME DEFAULT CURRENT_TIMESTAMP, INDEX(created_at), INDEX(barangay_name)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $conn->query("INSERT INTO evacuee_reports_archive (id, created_at, barangay_name, evacuation_center, num_families, remarks, submitted_by) SELECT id, created_at, barangay_name, evacuation_center, num_families, remarks, submitted_by FROM evacuee_reports");
        $conn->query("DELETE FROM evacuee_reports");
        $flash='Legacy evacuee reports archived & cleared.';
      } else { $error='Legacy table not found.'; }
    }
    elseif($act==='delete_snapshot'){
      $sid = (int)($_POST['snapshot_id'] ?? 0);
      $selBarangay = trim($_POST['barangay'] ?? '');
      if($sid>0 && $selBarangay!=='' && $selBarangay===$barangay){
        if($st=$conn->prepare('DELETE FROM evacuee_reports_snapshot WHERE id=? AND barangay_name=?')){ $st->bind_param('is',$sid,$barangay); $st->execute(); $affected=$st->affected_rows; $st->close(); if($affected>0){ $flash='Snapshot deleted.'; } else { $error='Snapshot not found or already removed.'; } }
      } else { $error='Invalid snapshot delete request.'; }
    }
    elseif($act==='delete_final_event'){
      $fid = (int)($_POST['final_event_id'] ?? 0);
      $selBarangay = trim($_POST['barangay'] ?? '');
      if($fid>0 && $selBarangay!=='' && $selBarangay===$barangay){
        if($st=$conn->prepare('DELETE FROM evacuee_event_final_reports WHERE id=? AND barangay_name=?')){ $st->bind_param('is',$fid,$barangay); $st->execute(); $affected=$st->affected_rows; $st->close(); if($affected>0){ $flash='Final event report deleted.'; } else { $error='Final event report not found.'; } }
      } else { $error='Invalid final event delete request.'; }
    }
    elseif($act==='delete_center_tallies'){
      $centerName = trim($_POST['center_name'] ?? '');
      $selBarangay = trim($_POST['barangay'] ?? '');
      if($centerName!=='' && $selBarangay!=='' && $selBarangay===$barangay){
        // Soft delete: mark entries inactive to retain historical row data (auditable) but remove from live tallies
        if($st=$conn->prepare('UPDATE evacuee_household_entries SET active=0 WHERE barangay_name=? AND center_name=? AND active=1')){ $st->bind_param('ss',$barangay,$centerName); $st->execute(); $affected=$st->affected_rows; $st->close(); if($affected>0){ $flash='Live center tallies cleared for '.$centerName; } else { $error='No active households found for center.'; } }
      } else { $error='Invalid center tallies delete request.'; }
    }
  } else { $error='CSRF invalid.'; }
}

// Barangay list derived from snapshots & household entries (union) for coverage.
$barangays=[]; if($rs=$conn->query('(SELECT DISTINCT barangay_name FROM evacuee_reports_snapshot) UNION (SELECT DISTINCT barangay_name FROM evacuee_household_entries)')){ while($r=$rs->fetch_assoc()){ if(!empty($r['barangay_name'])) $barangays[]=$r['barangay_name']; } $rs->close(); }
sort($barangays);

ensure_evacuee_households_schema($conn); ensure_evacuee_snapshots_schema($conn);
ensure_evacuee_final_event_reports_schema($conn);
if(function_exists('ensure_disaster_events_schema')){ ensure_disaster_events_schema($conn); }

// Legacy counts (if table still present & not yet archived)
$legacyCount=0; $legacyExists=false; if($res=$conn->query("SHOW TABLES LIKE 'evacuee_reports'")){ $legacyExists=$res->num_rows>0; $res->close(); }
if($legacyExists){ if($rs=$conn->query("SELECT COUNT(*) AS c FROM evacuee_reports")){ $legacyCount = ($row=$rs->fetch_assoc())? (int)$row['c']:0; $rs->close(); } }

// Live centers for selected barangay (or all if none chosen)
$liveCenters=[]; $like = ($barangay!==''?$barangay:'%');
if($st=$conn->prepare('SELECT DISTINCT center_name FROM evacuee_household_entries WHERE barangay_name LIKE ?')){ $st->bind_param('s',$like); $st->execute(); $res=$st->get_result(); while($row=$res->fetch_assoc()){ if(!empty($row['center_name'])) $liveCenters[]=$row['center_name']; } $st->close(); }
// Compute tallies plus event metadata (event type & event datetime + latest update time)
$centerTallies=[]; foreach($liveCenters as $cn){
  $tally = compute_live_evacuee_tally($conn,$barangay!==''?$barangay:$barangay,$cn);
  $eventType=''; $eventDate=''; $latestUpdate='';
  if($st=$conn->prepare('SELECT disaster_event_id, MAX(updated_at) AS latest FROM evacuee_household_entries WHERE barangay_name=? AND center_name=? AND active=1')){
    $st->bind_param('ss',$barangay,$cn); $st->execute(); $res=$st->get_result(); if($row=$res->fetch_assoc()){ $latestUpdate=$row['latest']; $eid=(int)$row['disaster_event_id']; if($eid>0){ if($st2=$conn->prepare('SELECT event_type,event_datetime FROM disaster_events WHERE id=?')){ $st2->bind_param('i',$eid); $st2->execute(); $res2=$st2->get_result(); if($ev=$res2->fetch_assoc()){ $eventType=$ev['event_type']; $eventDate=$ev['event_datetime']; } $st2->close(); } } } $st->close(); }
  $tally['event_type']=$eventType; $tally['event_datetime']=$eventDate; $tally['latest_update']=$latestUpdate; $centerTallies[$cn]=$tally;
}
// Recent snapshots for selected barangay (include event type & datetime if available)
$recentSnapshots=[]; if($barangay!==''){ if($st=$conn->prepare('SELECT s.id, s.center_name, s.households_count, s.total_individuals, s.males, s.females, s.infants, s.children, s.teens, s.adults, s.seniors, s.pregnant, s.lactating, s.postpartum, s.pwds, s.created_at, d.event_type, d.event_datetime FROM evacuee_reports_snapshot s LEFT JOIN disaster_events d ON s.disaster_event_id=d.id WHERE s.barangay_name=? ORDER BY s.created_at DESC LIMIT 25')){ $st->bind_param('s',$barangay); $st->execute(); $res=$st->get_result(); while($row=$res->fetch_assoc()) $recentSnapshots[]=$row; $st->close(); }}
// Finalized events list
$finalEvents=[]; if($barangay!==''){ if($st=$conn->prepare('SELECT id, disaster_event_id, event_type, event_datetime, finalized_at, households_count, total_individuals, males, females, infants, children, teens, adults, seniors, pregnant, lactating, postpartum, pwds, unregistered_members FROM evacuee_event_final_reports WHERE barangay_name=? ORDER BY finalized_at DESC LIMIT 25')){ $st->bind_param('s',$barangay); $st->execute(); $res=$st->get_result(); while($row=$res->fetch_assoc()) $finalEvents[]=$row; $st->close(); }}
// Ongoing active events overview (all barangays, real-time aggregation)
$ongoingEvents=[]; if($res=$conn->query("SELECT d.id AS event_id, d.barangay_name, d.event_type, d.event_datetime, 
  COALESCE(COUNT(e.id),0) AS households_count,
  COALESCE(SUM(e.males),0) AS males,
  COALESCE(SUM(e.females),0) AS females,
  COALESCE(SUM(e.infants),0) AS infants,
  COALESCE(SUM(e.children),0) AS children,
  COALESCE(SUM(e.teens),0) AS teens,
  COALESCE(SUM(e.adults),0) AS adults,
  COALESCE(SUM(e.seniors),0) AS seniors,
  COALESCE(SUM(e.pregnant),0) AS pregnant,
  COALESCE(SUM(e.lactating),0) AS lactating,
  COALESCE(SUM(e.postpartum),0) AS postpartum,
  COALESCE(SUM(e.pwds),0) AS pwds,
  COALESCE(SUM(e.unregistered_members),0) AS unregistered_members,
  COALESCE(SUM(e.males+e.females),0) AS total_individuals,
  MAX(e.updated_at) AS latest_update
FROM disaster_events d
LEFT JOIN evacuee_household_entries e ON e.disaster_event_id=d.id AND e.active=1
WHERE d.status='Active'
GROUP BY d.id
ORDER BY d.event_datetime DESC")){ while($r=$res->fetch_assoc()) $ongoingEvents[]=$r; $res->close(); }
?>
<div class="container-fluid py-3">
  <h3 class="mb-3"><i class="fa fa-people-roof me-2"></i>Evacuee Aggregates</h3>
  <?php if($error): ?><div class="alert alert-danger py-2 mb-2"><?= htmlspecialchars($error) ?></div><?php endif; ?>
  <?php if($flash): ?><div class="alert alert-success py-2 mb-2"><?= htmlspecialchars($flash) ?></div><?php endif; ?>
  <?php if($legacyExists): ?>
  <div class="card mb-3 border-warning">
    <div class="card-header bg-warning bg-opacity-10"><strong>Legacy Reports Cleanup</strong></div>
    <div class="card-body">
      <?php if($legacyCount>0): ?>
        <p class="small mb-2">There are <strong><?= $legacyCount ?></strong> legacy evacuee report records from the old system. You can archive & clear them; archived copies remain in <code>evacuee_reports_archive</code>.</p>
        <form method="post" onsubmit="return confirm('Archive and remove all legacy evacuee reports? This cannot be undone.')" class="d-inline">
          <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrf_token()) ?>" />
          <input type="hidden" name="action" value="archive_legacy_reports" />
          <button class="btn btn-sm btn-outline-warning"><i class="fa fa-box-archive me-1"></i>Archive & Clear</button>
        </form>
      <?php else: ?>
        <p class="small mb-0 text-muted">No legacy evacuee_reports rows remain (already cleaned).</p>
      <?php endif; ?>
    </div>
  </div>
  <div class="card mb-3">
    <div class="card-header"><strong>Currently Ongoing Evacuee Reports</strong></div>
    <div class="card-body">
      <?php if(count($ongoingEvents)>0): ?>
        <div class="table-responsive">
          <table class="table table-sm table-bordered align-middle">
            <thead class="table-light">
              <tr>
                <th>Barangay</th><th>Event</th><th>Event Time</th><th>Latest Update</th><th>HH</th><th>Individuals</th>
                <th>M</th><th>F</th><th>Infants</th><th>Children</th><th>Teens</th><th>Adults</th><th>Seniors</th>
                <th>Pregnant</th><th>Lactating</th><th>Postpartum</th><th>PWDs</th><th>Unreg</th>
              </tr>
            </thead>
            <tbody>
              <?php foreach($ongoingEvents as $oe): ?>
                <tr class="small">
                  <td class="text-nowrap"><a href="?barangay=<?= urlencode($oe['barangay_name']) ?>" title="View details"><?= htmlspecialchars($oe['barangay_name']) ?></a></td>
                  <td><?= htmlspecialchars($oe['event_type']) ?></td>
                  <td class="text-nowrap"><?= ($oe['event_datetime']? htmlspecialchars(date('M d, Y g:ia', strtotime($oe['event_datetime']))):'') ?></td>
                  <td class="text-nowrap"><?= ($oe['latest_update']? htmlspecialchars(date('M d, Y g:ia', strtotime($oe['latest_update']))):'') ?></td>
                  <td><?= (int)$oe['households_count'] ?></td>
                  <td><?= (int)$oe['total_individuals'] ?></td>
                  <td><?= (int)$oe['males'] ?></td>
                  <td><?= (int)$oe['females'] ?></td>
                  <td><?= (int)$oe['infants'] ?></td>
                  <td><?= (int)$oe['children'] ?></td>
                  <td><?= (int)$oe['teens'] ?></td>
                  <td><?= (int)$oe['adults'] ?></td>
                  <td><?= (int)$oe['seniors'] ?></td>
                  <td><?= (int)$oe['pregnant'] ?></td>
                  <td><?= (int)$oe['lactating'] ?></td>
                  <td><?= (int)$oe['postpartum'] ?></td>
                  <td><?= (int)$oe['pwds'] ?></td>
                  <td><?= (int)$oe['unregistered_members'] ?></td>
                </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      <?php else: ?>
        <p class="text-muted small mb-0">No active evacuee reporting events right now.</p>
      <?php endif; ?>
    </div>
  </div>
  <?php endif; ?>
  <div class="card mb-3">
    <div class="card-body">
      <form class="row g-3" method="get">
        <div class="col-md-4">
          <label class="form-label">Barangay</label>
          <select class="form-select" name="barangay" onchange="this.form.submit()">
            <option value="">-- Select --</option>
            <?php foreach($barangays as $b): ?>
              <option value="<?= htmlspecialchars($b) ?>" <?= $barangay===$b?'selected':'' ?>><?= htmlspecialchars($b) ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="col-md-2 d-flex align-items-end">
          <button class="btn btn-primary"><i class="fa fa-filter me-1"></i>Apply</button>
        </div>
        <div class="col-12 small text-muted">Showing live household tallies, snapshots, and finalized events for the selected barangay.</div>
        <?php if($barangay!==''): ?>
        <div class="col-12 d-flex flex-wrap gap-2">
          <a class="btn btn-sm btn-outline-secondary" href="export_evacuee_reports_csv.php?type=live&barangay=<?= urlencode($barangay) ?>"><i class="fa fa-download me-1"></i>Export Live Tallies CSV</a>
          <a class="btn btn-sm btn-outline-secondary" href="export_evacuee_reports_csv.php?type=snapshots&barangay=<?= urlencode($barangay) ?>"><i class="fa fa-download me-1"></i>Export Snapshots CSV</a>
          <a class="btn btn-sm btn-outline-secondary" href="export_evacuee_reports_csv.php?type=final&barangay=<?= urlencode($barangay) ?>"><i class="fa fa-download me-1"></i>Export Final Events CSV</a>
        </div>
        <?php endif; ?>
      </form>
    </div>
  </div>

  <div class="card mb-3">
    <div class="card-header"><strong>Live Center Tallies</strong></div>
    <div class="card-body">
      <?php if(count($centerTallies)>0): ?>
      <div class="table-responsive">
        <table class="table table-sm table-bordered align-middle">
          <thead class="table-light"><tr><th>Center</th><th>Event</th><th>Event Time</th><th>Last Update</th><th>Households</th><th>Individuals</th><th>Males</th><th>Females</th><th>Infants</th><th>Children</th><th>Teens</th><th>Adults</th><th>Seniors</th><th>Pregnant</th><th>Lactating</th><th>Postpartum</th><th>PWDs</th><th></th></tr></thead>
          <tbody>
            <?php foreach($centerTallies as $cn=>$t): ?>
              <tr class="small">
                <td><?= htmlspecialchars($cn) ?></td>
                <td><?= htmlspecialchars($t['event_type']??'') ?></td>
                <td><?= ($t['event_datetime']? htmlspecialchars(date('M d, Y g:ia', strtotime($t['event_datetime']))):'') ?></td>
                <td><?= ($t['latest_update']? htmlspecialchars(date('M d, Y g:ia', strtotime($t['latest_update']))):'') ?></td>
                <td><?= (int)($t['households']??0) ?></td>
                <td><?= (int)($t['total_individuals']??0) ?></td>
                <td><?= (int)($t['males']??0) ?></td>
                <td><?= (int)($t['females']??0) ?></td>
                <td><?= (int)($t['infants']??0) ?></td>
                <td><?= (int)($t['children']??0) ?></td>
                <td><?= (int)($t['teens']??0) ?></td>
                <td><?= (int)($t['adults']??0) ?></td>
                <td><?= (int)($t['seniors']??0) ?></td>
                <td><?= (int)($t['pregnant']??0) ?></td>
                <td><?= (int)($t['lactating']??0) ?></td>
                <td><?= (int)($t['postpartum']??0) ?></td>
                <td><?= (int)($t['pwds']??0) ?></td>
                <td class="text-nowrap">
                  <form method="post" onsubmit="return confirm('Clear all active household entries for this center from live tallies?')" class="d-inline">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrf_token()) ?>" />
                    <input type="hidden" name="action" value="delete_center_tallies" />
                    <input type="hidden" name="center_name" value="<?= htmlspecialchars($cn) ?>" />
                    <input type="hidden" name="barangay" value="<?= htmlspecialchars($barangay) ?>" />
                    <button class="btn btn-sm btn-outline-danger" title="Clear live tallies"><i class="fa fa-trash"></i></button>
                  </form>
                </td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
      <?php else: ?>
        <p class="text-muted small mb-0">No live household entries for this barangay.</p>
      <?php endif; ?>
    </div>
  </div>

  <div class="card">
    <div class="card-header"><strong>Recent Finalized Snapshots</strong></div>
    <div class="card-body">
      <?php if($barangay===''): ?>
        <p class="text-muted small mb-0">Select a barangay to view its snapshots.</p>
      <?php elseif(count($recentSnapshots)>0): ?>
      <div class="table-responsive">
        <table class="table table-sm table-bordered align-middle">
          <thead class="table-light"><tr><th>Time</th><th>Event</th><th>Event Time</th><th>Center</th><th>HH</th><th>Individuals</th><th>Males</th><th>Females</th><th>Infants</th><th>Children</th><th>Teens</th><th>Adults</th><th>Seniors</th><th>Pregnant</th><th>Lactating</th><th>Postpartum</th><th>PWDs</th><th></th></tr></thead>
          <tbody>
            <?php foreach($recentSnapshots as $s): ?>
              <tr class="small">
                <td class="text-nowrap"><?= ($s['created_at']? htmlspecialchars(date('M d, Y g:ia', strtotime($s['created_at']))):'') ?></td>
                <td><?= htmlspecialchars($s['event_type']??'') ?></td>
                <td class="text-nowrap"><?= ($s['event_datetime']? htmlspecialchars(date('M d, Y g:ia', strtotime($s['event_datetime']))):'') ?></td>
                <td><?= htmlspecialchars($s['center_name']) ?></td>
                <td><?= (int)$s['households_count'] ?></td>
                <td><?= (int)$s['total_individuals'] ?></td>
                <td><?= (int)$s['males'] ?></td>
                <td><?= (int)$s['females'] ?></td>
                <td><?= (int)$s['infants'] ?></td>
                <td><?= (int)$s['children'] ?></td>
                <td><?= (int)$s['teens'] ?></td>
                <td><?= (int)$s['adults'] ?></td>
                <td><?= (int)$s['seniors'] ?></td>
                <td><?= (int)$s['pregnant'] ?></td>
                <td><?= (int)$s['lactating'] ?></td>
                <td><?= (int)$s['postpartum'] ?></td>
                <td><?= (int)$s['pwds'] ?></td>
                <td class="text-nowrap">
                  <form method="post" onsubmit="return confirm('Delete this snapshot?')" class="d-inline">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrf_token()) ?>" />
                    <input type="hidden" name="action" value="delete_snapshot" />
                    <input type="hidden" name="snapshot_id" value="<?= (int)$s['id'] ?>" />
                    <input type="hidden" name="barangay" value="<?= htmlspecialchars($barangay) ?>" />
                    <button class="btn btn-sm btn-outline-danger" title="Delete snapshot"><i class="fa fa-trash"></i></button>
                  </form>
                </td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
      <?php else: ?>
        <p class="text-muted small mb-0">No snapshots yet for this barangay.</p>
      <?php endif; ?>
    </div>
  </div>
  <div class="card mt-3">
    <div class="card-header"><strong>Finalized Events</strong></div>
    <div class="card-body">
      <?php if($barangay===''): ?>
        <p class="text-muted small mb-0">Select a barangay to view finalized events.</p>
      <?php elseif(count($finalEvents)>0): ?>
        <div class="table-responsive">
          <table class="table table-sm table-bordered align-middle">
            <thead class="table-light"><tr><th>Finalized</th><th>Event</th><th>Event Time</th><th>Households</th><th>Individuals</th><th>Males</th><th>Females</th><th>Infants</th><th>Children</th><th>Teens</th><th>Adults</th><th>Seniors</th><th>Pregnant</th><th>Lactating</th><th>Postpartum</th><th>PWDs</th><th></th></tr></thead>
            <tbody>
              <?php foreach($finalEvents as $fe): ?>
              <tr class="small">
                <td class="text-nowrap"><?= htmlspecialchars(date('M d, Y g:ia', strtotime($fe['finalized_at']))) ?></td>
                <td><?= htmlspecialchars($fe['event_type']) ?></td>
                <td class="text-nowrap"><?= htmlspecialchars(date('M d, Y g:ia', strtotime($fe['event_datetime']))) ?></td>
                <td><?= (int)$fe['households_count'] ?></td>
                <td><?= (int)$fe['total_individuals'] ?></td>
                <td><?= (int)$fe['males'] ?></td>
                <td><?= (int)$fe['females'] ?></td>
                <td><?= (int)$fe['infants'] ?></td>
                <td><?= (int)$fe['children'] ?></td>
                <td><?= (int)$fe['teens'] ?></td>
                <td><?= (int)$fe['adults'] ?></td>
                <td><?= (int)$fe['seniors'] ?></td>
                <td><?= (int)$fe['pregnant'] ?></td>
                <td><?= (int)$fe['lactating'] ?></td>
                <td><?= (int)$fe['postpartum'] ?></td>
                <td><?= (int)$fe['pwds'] ?></td>
                <td class="text-nowrap">
                  <form method="post" onsubmit="return confirm('Delete this finalized event report? This will not change the original disaster event status.')" class="d-inline">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrf_token()) ?>" />
                    <input type="hidden" name="action" value="delete_final_event" />
                    <input type="hidden" name="final_event_id" value="<?= (int)$fe['id'] ?>" />
                    <input type="hidden" name="barangay" value="<?= htmlspecialchars($barangay) ?>" />
                    <button class="btn btn-sm btn-outline-danger" title="Delete final event report"><i class="fa fa-trash"></i></button>
                  </form>
                </td>
              </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      <?php else: ?>
        <p class="text-muted small mb-0">No finalized events yet for this barangay.</p>
      <?php endif; ?>
    </div>
  </div>
</div>
<div class="container-fluid mb-4">
  <div class="card">
    <div class="card-header"><strong>Real-Time Activity Feed</strong></div>
    <div class="card-body" style="max-height:280px; overflow:auto;">
      <ul id="activityFeedList" class="list-unstyled small mb-0"></ul>
      <div id="activityFeedLoading" class="text-muted small">Loading...</div>
    </div>
  </div>
</div>
<script>
// Simple polling feed for evacuee event actions
let feedLastId = 0;
async function loadActivityFeed(initial=false){
  try {
    const resp = await fetch('api/evacuee_activity_feed.php?since_id='+feedLastId);
    if(!resp.ok) return;
    const data = await resp.json();
    if(initial){ document.getElementById('activityFeedList').innerHTML=''; }
    if(Array.isArray(data)){
      const ul = document.getElementById('activityFeedList');
      const loading = document.getElementById('activityFeedLoading'); if(loading) loading.style.display='none';
      data.forEach(item=>{
        // Prevent duplicates
        if(item.id <= feedLastId && !initial) return;
        const li = document.createElement('li');
        li.textContent = '['+item.timestamp+'] '+item.message+(item.actor?(' — '+item.actor):'');
        ul.insertBefore(li, ul.firstChild);
        if(item.id>feedLastId) feedLastId=item.id;
      });
      // Trim list
      while(ul.children.length>300){ ul.removeChild(ul.lastChild); }
    }
  } catch(e){ /* swallow */ }
}
loadActivityFeed(true);
setInterval(loadActivityFeed,15000);
</script>
<?php require_once __DIR__.'/includes/footer.php'; ?>
