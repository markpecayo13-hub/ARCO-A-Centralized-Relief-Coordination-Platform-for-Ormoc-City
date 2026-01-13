<?php
require_once __DIR__.'/includes/session.php';
require_once __DIR__.'/includes/db_utils.php';
require_once __DIR__.'/../dbconnect.php';
require_once __DIR__.'/../includes/csrf.php';
liga_require_login();

$username = $_SESSION['brgyliga_username'];
$barangay = '';
if ($st = $conn->prepare('SELECT barangay_name FROM brgyliga WHERE username = ?')) { $st->bind_param('s',$username); $st->execute(); $st->bind_result($barangay); $st->fetch(); $st->close(); }

// Ensure new schemas
ensure_evacuee_households_schema($conn);
ensure_evacuee_snapshots_schema($conn);
ensure_evacuee_final_event_reports_schema($conn);
ensure_disaster_events_schema($conn);

// Filters (date range applied to snapshots & final events lists)
$from = isset($_GET['from']) ? trim($_GET['from']) : '';
$to = isset($_GET['to']) ? trim($_GET['to']) : '';
$center = isset($_GET['center']) ? trim($_GET['center']) : '';

// Active events for barangay
$activeEvents=[]; if($st=$conn->prepare('SELECT id,event_type,event_datetime,center_name FROM disaster_events WHERE barangay_name=? AND status="Active" ORDER BY event_datetime DESC')){ $st->bind_param('s',$barangay); $st->execute(); $res=$st->get_result(); while($r=$res->fetch_assoc()) $activeEvents[]=$r; $st->close(); }

// Live centers (distinct centers with active household entries for current barangay)
$liveCenters=[]; if($st=$conn->prepare('SELECT DISTINCT center_name FROM evacuee_household_entries WHERE barangay_name=? AND active=1 ORDER BY center_name')){ $st->bind_param('s',$barangay); $st->execute(); $res=$st->get_result(); while($r=$res->fetch_assoc()){ if(!empty($r['center_name'])) $liveCenters[]=$r['center_name']; } $st->close(); }
// Compute tallies per center (optionally filter by center search)
$centerFilter = strtolower($center);
$centerTallies=[]; foreach($liveCenters as $cn){ if($centerFilter!=='' && strpos(strtolower($cn), $centerFilter)===false) continue; $tally = compute_live_evacuee_tally($conn,$barangay,$cn); $centerTallies[$cn]=$tally; }

// Date range conditions helper
$dateWhere=''; $dateParams=[]; $dateTypes='';
if($from!==''){ $dateWhere.=' AND DATE(s.created_at)>=?'; $dateTypes.='s'; $dateParams[]=$from; }
if($to!==''){ $dateWhere.=' AND DATE(s.created_at)<=?'; $dateTypes.='s'; $dateParams[]=$to; }
// Snapshots list (last 50 for barangay, with optional center filter & date range)
$snapshots=[];
$sqlSnap='SELECT s.id, s.center_name, s.households_count, s.total_individuals, s.males, s.females, s.infants, s.children, s.teens, s.adults, s.seniors, s.pregnant, s.lactating, s.postpartum, s.pwds, s.created_at, d.event_type, d.event_datetime FROM evacuee_reports_snapshot s LEFT JOIN disaster_events d ON s.disaster_event_id=d.id WHERE s.barangay_name=?';
if($center!==''){ $sqlSnap.=' AND s.center_name LIKE ?'; }
$sqlSnap .= $dateWhere;
$sqlSnap .= ' ORDER BY s.created_at DESC LIMIT 50';
if($st=$conn->prepare($sqlSnap)){
  $types='s'; $bindVals=[]; $bindVals[]=&$barangay;
  if($center!==''){ $types.='s'; $likeCenter='%'.$center.'%'; $bindVals[]=&$likeCenter; }
  $types .= $dateTypes; foreach($dateParams as $i=>$p){ $bindVals[]=&$dateParams[$i]; }
  $bindArr=array_merge([$types], $bindVals); call_user_func_array([$st,'bind_param'],$bindArr); $st->execute(); $res=$st->get_result(); while($r=$res->fetch_assoc()) $snapshots[]=$r; $st->close(); }

// Finalized events list (barangay only) with date range on finalized_at
$finals=[]; $dateWhere2=''; $dateParams2=[]; $dateTypes2='';
if($from!==''){ $dateWhere2.=' AND DATE(finalized_at)>=?'; $dateTypes2.='s'; $dateParams2[]=$from; }
if($to!==''){ $dateWhere2.=' AND DATE(finalized_at)<=?'; $dateTypes2.='s'; $dateParams2[]=$to; }
$sqlFinal='SELECT id, disaster_event_id, event_type, event_datetime, finalized_at, households_count, total_individuals, males, females, infants, children, teens, adults, seniors, pregnant, lactating, postpartum, pwds, unregistered_members FROM evacuee_event_final_reports WHERE barangay_name=?';
$sqlFinal .= $dateWhere2;
$sqlFinal .= ' ORDER BY finalized_at DESC LIMIT 50';
if($st=$conn->prepare($sqlFinal)){
  $types='s'; $bindVals=[]; $bindVals[]=&$barangay; $types.=$dateTypes2; foreach($dateParams2 as $i=>$p){ $bindVals[]=&$dateParams2[$i]; }
  $bindArr=array_merge([$types], $bindVals); call_user_func_array([$st,'bind_param'],$bindArr); $st->execute(); $res=$st->get_result(); while($r=$res->fetch_assoc()) $finals[]=$r; $st->close(); }

// Export (live/snapshots/final) secure to session barangay
if(isset($_GET['export']) && in_array($_GET['export'],['live','snapshots','final'],true)){
  header('Content-Type: text/csv'); header('Content-Disposition: attachment; filename="evacuee_'.$_GET['export'].'_'.preg_replace('/[^A-Za-z0-9_-]/','_',$barangay).'_'.date('Ymd_His').'.csv"');
  $out=fopen('php://output','w');
  $type=$_GET['export'];
  if($type==='live'){
    fputcsv($out,['Center','Households','Individuals','Males','Females','Infants','Children','Teens','Adults','Seniors','Pregnant','Lactating','Postpartum','PWDs']);
    foreach($centerTallies as $cn=>$t){ fputcsv($out,[$cn,(int)($t['households']??0),(int)($t['total_individuals']??0),(int)($t['males']??0),(int)($t['females']??0),(int)($t['infants']??0),(int)($t['children']??0),(int)($t['teens']??0),(int)($t['adults']??0),(int)($t['seniors']??0),(int)($t['pregnant']??0),(int)($t['lactating']??0),(int)($t['postpartum']??0),(int)($t['pwds']??0)]); }
  } elseif($type==='snapshots'){
    fputcsv($out,['Created','Center','Event Type','Event Time','HH','Individuals','Males','Females','Infants','Children','Teens','Adults','Seniors','Pregnant','Lactating','Postpartum','PWDs']);
    foreach($snapshots as $s){ fputcsv($out,[$s['created_at'],$s['center_name'],$s['event_type'],$s['event_datetime'],(int)$s['households_count'],(int)$s['total_individuals'],(int)$s['males'],(int)$s['females'],(int)$s['infants'],(int)$s['children'],(int)$s['teens'],(int)$s['adults'],(int)$s['seniors'],(int)$s['pregnant'],(int)$s['lactating'],(int)$s['postpartum'],(int)$s['pwds']]); }
  } else { // final
    fputcsv($out,['Finalized','Event Type','Event Time','HH','Individuals','Males','Females','Infants','Children','Teens','Adults','Seniors','Pregnant','Lactating','Postpartum','PWDs','Unregistered']);
    foreach($finals as $f){ fputcsv($out,[$f['finalized_at'],$f['event_type'],$f['event_datetime'],(int)$f['households_count'],(int)$f['total_individuals'],(int)$f['males'],(int)$f['females'],(int)$f['infants'],(int)$f['children'],(int)$f['teens'],(int)$f['adults'],(int)$f['seniors'],(int)$f['pregnant'],(int)$f['lactating'],(int)$f['postpartum'],(int)$f['pwds'],(int)$f['unregistered_members']]); }
  }
  fclose($out); exit;
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8" />
  <title>Evacuee Reporting Logs - Barangay LIGA</title>
  <meta name="viewport" content="width=device-width, initial-scale=1" />
  <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet" />
  <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css" rel="stylesheet" />
  <link href="../assets/css/app.css" rel="stylesheet" />
  <style>
    body { background-color: #f8f9fc; }
    .navbar-gradient { background: linear-gradient(135deg, #667eea 0%, #764ba2 100%); }
  </style>
</head>
<body>
  <nav class="navbar navbar-expand-lg navbar-dark navbar-gradient">
    <div class="container-fluid">
      <a class="navbar-brand" href="#"><i class="fa fa-clipboard-list me-2"></i>Evacuee Reports</a>
      <button class="navbar-toggler" type="button" data-bs-toggle="collapse" data-bs-target="#ligaEvacNav" aria-controls="ligaEvacNav" aria-expanded="false" aria-label="Toggle navigation">
        <span class="navbar-toggler-icon"></span>
      </button>
      <div class="collapse navbar-collapse" id="ligaEvacNav">
        <div class="ms-auto d-flex align-items-center gap-3 mt-3 mt-lg-0">
          <span class="text-white-50 small">Signed in as <?= htmlspecialchars($username) ?></span>
          <a class="btn btn-sm btn-outline-light" href="logout.php"><i class="fa fa-right-from-bracket me-1"></i>Logout</a>
        </div>
      </div>
    </div>
  </nav>

  <div class="container my-4">
    <div class="d-flex flex-column flex-lg-row justify-content-between align-items-start align-items-lg-center gap-2 mb-3">
      <div class="d-flex align-items-center gap-2 flex-wrap">
        <a href="dashboard.php" class="btn btn-outline-secondary"><i class="fa fa-arrow-left me-1"></i>Back to Dashboard</a>
        <h3 class="mb-0">Evacuee Reporting Logs — <?= htmlspecialchars($barangay) ?></h3>
      </div>
    </div>
    <div class="card shadow-sm">
      <div class="card-body">
        <form class="row g-3 mb-3" method="GET">
          <div class="col-md-3">
            <label class="form-label">From</label>
            <input type="date" class="form-control" name="from" value="<?= htmlspecialchars($from) ?>" />
          </div>
          <div class="col-md-3">
            <label class="form-label">To</label>
            <input type="date" class="form-control" name="to" value="<?= htmlspecialchars($to) ?>" />
          </div>
          <div class="col-md-4">
            <label class="form-label">Evacuation Center</label>
            <input type="text" class="form-control" name="center" placeholder="Search center" value="<?= htmlspecialchars($center) ?>" />
          </div>
          <div class="col-md-2 d-flex align-items-end gap-2">
            <button class="btn btn-primary w-100"><i class="fa fa-filter me-1"></i>Filter</button>
          </div>
          <div class="col-12">
            <a class="btn btn-outline-secondary btn-sm" href="?from=<?=urlencode($from)?>&to=<?=urlencode($to)?>&center=<?=urlencode($center)?>&export=1"><i class="fa fa-file-csv me-1"></i>Export CSV</a>
          </div>
        </form>

        <div class="row g-3">
                    <div class="col-12">
                      <div class="card border-info">
                        <div class="card-header bg-info bg-opacity-10"><strong>Active Events</strong></div>
                        <div class="card-body p-2">
                          <?php if(count($activeEvents)>0): ?>
                            <div class="table-responsive">
                              <table class="table table-sm table-bordered mb-0">
                                <thead class="table-light"><tr><th>Event</th><th>Center</th><th>Started</th></tr></thead>
                                <tbody>
                                  <?php foreach($activeEvents as $ev): ?>
                                  <tr class="small">
                                    <td><?= htmlspecialchars($ev['event_type']) ?></td>
                                    <td><?= htmlspecialchars($ev['center_name']) ?></td>
                                    <td class="text-nowrap"><?= htmlspecialchars(date('M d, Y g:ia', strtotime($ev['event_datetime']))) ?></td>
                                  </tr>
                                  <?php endforeach; ?>
                                </tbody>
                              </table>
                            </div>
                          <?php else: ?>
                            <p class="text-muted small mb-0">No active events.</p>
                          <?php endif; ?>
                        </div>
                      </div>
                    </div>
        </div>

        <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
      </body>
      </html>
                    <div class="col-12">
                      <div class="card">
                        <div class="card-header"><strong>Live Center Tallies</strong></div>
                        <div class="card-body p-2">
                          <?php if(count($centerTallies)>0): ?>
                          <div class="table-responsive">
                            <table class="table table-sm table-bordered mb-0 align-middle">
                              <thead class="table-light"><tr><th>Center</th><th>Households</th><th>Individuals</th><th>Males</th><th>Females</th><th>Infants</th><th>Children</th><th>Teens</th><th>Adults</th><th>Seniors</th><th>Pregnant</th><th>Lactating</th><th>Postpartum</th><th>PWDs</th></tr></thead>
                              <tbody>
                                <?php foreach($centerTallies as $cn=>$t): ?>
                                  <tr class="small">
                                    <td><?= htmlspecialchars($cn) ?></td>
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
                                  </tr>
                                <?php endforeach; ?>
                              </tbody>
                            </table>
                          </div>
                          <?php else: ?>
                            <p class="text-muted small mb-0">No live households recorded.</p>
                          <?php endif; ?>
                        </div>
                      </div>
                    </div>
                    <div class="col-12">
                      <div class="card">
                        <div class="card-header"><strong>Recent Snapshots</strong></div>
                        <div class="card-body p-2">
                          <?php if(count($snapshots)>0): ?>
                            <div class="table-responsive">
                              <table class="table table-sm table-bordered mb-0 align-middle">
                                <thead class="table-light"><tr><th>Time</th><th>Center</th><th>Event</th><th>Event Time</th><th>HH</th><th>Individuals</th><th>Males</th><th>Females</th><th>Infants</th><th>Children</th><th>Teens</th><th>Adults</th><th>Seniors</th><th>Pregnant</th><th>Lactating</th><th>Postpartum</th><th>PWDs</th></tr></thead>
                                <tbody>
                                  <?php foreach($snapshots as $s): ?>
                                    <tr class="small">
                                      <td class="text-nowrap"><?= htmlspecialchars(date('M d, Y g:ia', strtotime($s['created_at']))) ?></td>
                                      <td><?= htmlspecialchars($s['center_name']) ?></td>
                                      <td><?= htmlspecialchars($s['event_type']??'') ?></td>
                                      <td class="text-nowrap"><?= ($s['event_datetime']? htmlspecialchars(date('M d, Y g:ia', strtotime($s['event_datetime']))):'') ?></td>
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
                                    </tr>
                                  <?php endforeach; ?>
                                </tbody>
                              </table>
                            </div>
                          <?php else: ?>
                            <p class="text-muted small mb-0">No snapshots found for filters.</p>
                          <?php endif; ?>
                        </div>
                      </div>
                    </div>
                    <div class="col-12">
                      <div class="card">
                        <div class="card-header"><strong>Finalized Events</strong></div>
                        <div class="card-body p-2">
                          <?php if(count($finals)>0): ?>
                            <div class="table-responsive">
                              <table class="table table-sm table-bordered mb-0 align-middle">
                                <thead class="table-light"><tr><th>Finalized</th><th>Event</th><th>Event Time</th><th>HH</th><th>Individuals</th><th>Males</th><th>Females</th><th>Infants</th><th>Children</th><th>Teens</th><th>Adults</th><th>Seniors</th><th>Pregnant</th><th>Lactating</th><th>Postpartum</th><th>PWDs</th><th>Unregistered</th></tr></thead>
                                <tbody>
                                  <?php foreach($finals as $f): ?>
                                    <tr class="small">
                                      <td class="text-nowrap"><?= htmlspecialchars(date('M d, Y g:ia', strtotime($f['finalized_at']))) ?></td>
                                      <td><?= htmlspecialchars($f['event_type']) ?></td>
                                      <td class="text-nowrap"><?= htmlspecialchars(date('M d, Y g:ia', strtotime($f['event_datetime']))) ?></td>
                                      <td><?= (int)$f['households_count'] ?></td>
                                      <td><?= (int)$f['total_individuals'] ?></td>
                                      <td><?= (int)$f['males'] ?></td>
                                      <td><?= (int)$f['females'] ?></td>
                                      <td><?= (int)$f['infants'] ?></td>
                                      <td><?= (int)$f['children'] ?></td>
                                      <td><?= (int)$f['teens'] ?></td>
                                      <td><?= (int)$f['adults'] ?></td>
                                      <td><?= (int)$f['seniors'] ?></td>
                                      <td><?= (int)$f['pregnant'] ?></td>
                                      <td><?= (int)$f['lactating'] ?></td>
                                      <td><?= (int)$f['postpartum'] ?></td>
                                      <td><?= (int)$f['pwds'] ?></td>
                                      <td><?= (int)$f['unregistered_members'] ?></td>
                                    </tr>
                                  <?php endforeach; ?>
                                </tbody>
                              </table>
                            </div>
                          <?php else: ?>
                            <p class="text-muted small mb-0">No finalized events yet.</p>
                          <?php endif; ?>
                        </div>
                      </div>
                    </div>
                  </div>
