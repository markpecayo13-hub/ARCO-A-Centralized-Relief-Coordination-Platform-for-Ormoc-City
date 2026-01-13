<?php
// Barangay Liga Evacuee Real-Time Reporting (First Iteration Baseline)
require_once __DIR__ . '/includes/session.php';
require_once __DIR__ . '/../dbconnect.php';
require_once __DIR__ . '/includes/db_utils.php';
require_once __DIR__ . '/../includes/audit.php';
require_once __DIR__ . '/../includes/csrf.php';
liga_require_login();

$username = $_SESSION['brgyliga_username'];
$barangay=''; if ($st=$conn->prepare('SELECT barangay_name FROM brgyliga WHERE username=?')){ $st->bind_param('s',$username); $st->execute(); $st->bind_result($barangay); $st->fetch(); $st->close(); }

ensure_evacuee_households_schema($conn);
ensure_evacuee_snapshots_schema($conn);
ensure_evacuation_centers_schema($conn);
ensure_disaster_events_schema($conn); // new event context table

$currentEventId = isset($_GET['event_id']) ? (int)$_GET['event_id'] : 0;
$currentEvent = null;
if ($currentEventId > 0) {
  if ($st=$conn->prepare('SELECT * FROM disaster_events WHERE id=? AND barangay_name=? LIMIT 1')) {
    $st->bind_param('is',$currentEventId,$barangay); $st->execute(); $r=$st->get_result(); $currentEvent=$r?$r->fetch_assoc():null; $st->close();
  }
  if (!$currentEvent) { $currentEventId = 0; }
}

$error=''; $flash='';

// Dynamic center retrieval prioritizing relief_centers mapping to barangay.
$centers=[]; $defaultCenter='';
$found=false;
// 1. Relief centers table by barangay (official mapping)
if($res=$conn->query("SHOW TABLES LIKE 'relief_centers'")){ if($res->num_rows>0){ $res->close();
  if($st=$conn->prepare("SELECT id,name,location FROM relief_centers WHERE status='Open' AND barangay=? ORDER BY name")){
    $st->bind_param('s',$barangay); $st->execute(); $r=$st->get_result(); while($row=$r->fetch_assoc()){ $centers[]=$row; } $st->close(); if(count($centers)>0) $found=true; }
} else { $res->close(); } }
// 2. Evacuation centers exact barangay_name column
if(!$found){
  $hasCenterBarangay=false; if($chk=$conn->query("SHOW COLUMNS FROM evacuation_centers LIKE 'barangay_name'")){ $hasCenterBarangay=$chk->num_rows>0; $chk->close(); }
  if($hasCenterBarangay){ if($st=$conn->prepare("SELECT id,name,location FROM evacuation_centers WHERE status='Open' AND barangay_name=? ORDER BY name")){ $st->bind_param('s',$barangay); $st->execute(); $r=$st->get_result(); while($row=$r->fetch_assoc()){ $centers[]=$row; } $st->close(); if(count($centers)>0) $found=true; } }
}
// 3. Fuzzy search evacuation_centers name/location
if(!$found){
  $like='%'.strtolower($barangay).'%';
  if($st=$conn->prepare("SELECT id,name,location FROM evacuation_centers WHERE status='Open' AND (LOWER(name) LIKE ? OR LOWER(location) LIKE ?) ORDER BY name")){
    $st->bind_param('ss',$like,$like); $st->execute(); $r=$st->get_result(); while($row=$r->fetch_assoc()){ $centers[]=$row; } $st->close(); if(count($centers)>0) $found=true; }
}
// 4. Fallback all open centers (ensures non-empty list)
if(!$found){ if($res=$conn->query("SELECT id,name,location FROM evacuation_centers WHERE status='Open' ORDER BY name")){ while($row=$res->fetch_assoc()){ $centers[]=$row; } $res->close(); } }
if(count($centers)>0) $defaultCenter=$centers[0]['name'];
// Center derived from event context if active
$center = trim($_GET['center'] ?? ($currentEvent ? ($currentEvent['center_name'] ?? '') : $defaultCenter));
if ($currentEvent && $currentEvent['center_name'] !== '') $center = $currentEvent['center_name'];
if ($center==='') $center=$defaultCenter;

// Handle POST actions
if ($_SERVER['REQUEST_METHOD']==='POST') {
  if (!function_exists('csrf_verify') || csrf_verify($_POST['csrf_token'] ?? '')) {
    $act = $_POST['action'] ?? '';
    if ($act==='create_event') {
        $eventType = trim($_POST['event_type'] ?? '');
        $eventDate = trim($_POST['event_date'] ?? '');
        $selCenter = trim($_POST['selected_center'] ?? '');
        $manualCenter = trim($_POST['manual_center'] ?? '');
        $chosenCenter = $manualCenter !== '' ? $manualCenter : $selCenter;
        $isManual = $manualCenter !== '' ? 1 : 0;
        if ($eventType==='') { $error='Event type required.'; }
        elseif ($eventDate==='') { $error='Event date/time required.'; }
        elseif ($chosenCenter==='') { $error='Center selection or manual center required.'; }
        else {
          $dt = preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}$/',$eventDate) ? str_replace('T',' ',$eventDate).':00' : $eventDate;
          if($st=$conn->prepare('INSERT INTO disaster_events (barangay_name,event_type,event_datetime,center_name,is_manual_center,created_by) VALUES (?,?,?,?,?,?)')){
            $st->bind_param('ssssss',$barangay,$eventType,$dt,$chosenCenter,$isManual,$username);
            if($st->execute()){ $eid=$st->insert_id; $st->close();
              // Audit start of event (PHP concatenation)
              audit_log($conn,'liga_create_event','Barangay '.$barangay.' started event '.$eventType.' at '.$chosenCenter,'brgy_liga',$username);
              header('Location: evacuee_reporting.php?event_id='.$eid); exit(); }
            else { $error='Failed to create event.'; $st->close(); }
          } else { $error='Prepare failed.'; }
        }
    }
    elseif ($act==='add_household') {
      $center = trim($_POST['center_name'] ?? $center);
      $eventId = (int)($_POST['event_id'] ?? 0);
      $selectedHead = trim($_POST['family_head_select'] ?? '');
      $manualHead = trim($_POST['family_head'] ?? '');
      if($selectedHead !== '') { $head = $selectedHead; $isRegistered = 1; }
      else { $head = $manualHead; $isRegistered = (int)($_POST['is_registered'] ?? 1); }
      $unregisteredExtra = max(0,(int)($_POST['unregistered_members'] ?? 0));
        $males = max(0,(int)($_POST['males'] ?? 0));
        $females = max(0,(int)($_POST['females'] ?? 0));
        $infants = max(0,(int)($_POST['infants'] ?? 0));
        $children = max(0,(int)($_POST['children'] ?? 0));
        $teens = max(0,(int)($_POST['teens'] ?? 0));
        $adults = max(0,(int)($_POST['adults'] ?? 0));
        $seniors = max(0,(int)($_POST['seniors'] ?? 0));
        $pregnant = max(0,(int)($_POST['pregnant'] ?? 0));
        $lactating = max(0,(int)($_POST['lactating'] ?? 0));
        $postpartum = max(0,(int)($_POST['postpartum'] ?? 0));
        $pwds = max(0,(int)($_POST['pwds'] ?? 0));
        $remarks = trim($_POST['remarks'] ?? '');
        $totalIndiv = $males + $females;
        if ($eventId<=0) { $error='Active event context missing.'; }
        elseif ($center==='') { $error='Please select an evacuation center.'; }
        elseif ($head==='') { $error='Family head is required.'; }
        else {
          $sql = "INSERT INTO evacuee_household_entries (barangay_name, center_name, disaster_event_id, family_head_username, males, females, infants, children, teens, adults, seniors, pregnant, lactating, postpartum, pwds, unregistered_members, is_registered, household_size, remarks, active) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,1)";
          if($st=$conn->prepare($sql)){
            $st->bind_param('ssisiiiiiiiiiiiiiis',$barangay,$center,$eventId,$head,$males,$females,$infants,$children,$teens,$adults,$seniors,$pregnant,$lactating,$postpartum,$pwds,$unregisteredExtra,$isRegistered,$totalIndiv,$remarks);
            if($st->execute()){ $flash='Household added.'; audit_log($conn,'liga_add_evacuee_household','Barangay '.$barangay.' added household head '.$head.' at '.$center,'brgy_liga',$username); }
            else { $error='Failed to add household.'; }
            $st->close();
          } else { $error='DB prepare failed.'; }
        }
    } elseif ($act==='deactivate_entry') {
        $id=(int)($_POST['id'] ?? 0);
        if ($id>0) {
          if($st=$conn->prepare('UPDATE evacuee_household_entries SET active=0 WHERE id=? AND barangay_name=?')){
            $st->bind_param('is',$id,$barangay); $st->execute(); $st->close();
            audit_log($conn,'liga_deactivate_evacuee','Barangay '.$barangay.' deactivated evacuee entry '.$id,'brgy_liga',$username);
            $flash='Entry deactivated.';
          }
        }
    } elseif ($act==='finalize_snapshot') {
        $center = trim($_POST['center_name'] ?? $center);
        $eventId = (int)($_POST['event_id'] ?? 0);
        $remarks = trim($_POST['remarks'] ?? '');
        $live = compute_live_evacuee_tally($conn,$barangay,$center,$eventId,null);
        $sql = "INSERT INTO evacuee_reports_snapshot (barangay_name, center_name, disaster_event_id, households_count, males, females, infants, children, teens, adults, seniors, pregnant, lactating, postpartum, pwds, total_individuals, remarks, submitted_by) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)";
        if($st=$conn->prepare($sql)){
          // dynamic type string to avoid miscount
          $types = 'ss' . str_repeat('i',14) . 'ss';
          $st->bind_param($types,$barangay,$center,$eventId,$live['households'],$live['males'],$live['females'],$live['infants'],$live['children'],$live['teens'],$live['adults'],$live['seniors'],$live['pregnant'],$live['lactating'],$live['postpartum'],$live['pwds'],$live['total_individuals'],$remarks,$username);
          if($st->execute()){ $flash='Snapshot finalized.'; audit_log($conn,'liga_finalize_evacuee_snapshot','Barangay '.$barangay.' finalized snapshot for '.$center,'brgy_liga',$username); }
          else { $error='Failed to finalize snapshot.'; }
          $st->close();
        } else { $error='Prepare failed.'; }
    }
    elseif ($act==='terminate_event') {
        $eventId = (int)($_POST['event_id'] ?? 0);
        if ($eventId>0) {
          if($st=$conn->prepare('UPDATE disaster_events SET status="Terminated", ended_at=NOW() WHERE id=? AND barangay_name=? AND status="Active"')){
            $st->bind_param('is',$eventId,$barangay); $st->execute(); $affected=$st->affected_rows; $st->close();
            if($affected>0){
              audit_log($conn,'liga_terminate_event','Barangay '.$barangay.' terminated event '.$eventId,'brgy_liga',$username);
              $flash='Event terminated.';
            } else { $error='Unable to terminate (already ended?)'; }
          } else { $error='Terminate prepare failed.'; }
        } else { $error='Missing event id.'; }
        header('Location: evacuee_reporting.php');
        exit();
    }
    elseif ($act==='finish_event') {
        $eventId = (int)($_POST['event_id'] ?? 0);
        $remarks = trim($_POST['remarks'] ?? '');
        $finalizeSuccess=false; $dbDetail='';
        if($eventId>0){
          ensure_evacuee_final_event_reports_schema($conn);
          $already=false; if($st=$conn->prepare('SELECT id FROM evacuee_event_final_reports WHERE disaster_event_id=? LIMIT 1')){ $st->bind_param('i',$eventId); $st->execute(); $res=$st->get_result(); $already=$res->num_rows>0; $st->close(); }
          if($already){ $error='Event already finalized.'; }
          else {
            $evType=''; $evDt=''; if($st=$conn->prepare('SELECT event_type,event_datetime FROM disaster_events WHERE id=? AND barangay_name=? AND status="Active"')){ $st->bind_param('is',$eventId,$barangay); $st->execute(); $res=$st->get_result(); if($row=$res->fetch_assoc()){ $evType=$row['event_type']; $evDt=$row['event_datetime']; } $st->close(); }
            if($evType===''){ $error='Event not active or not found.'; }
            else {
              $agg=[]; if($st=$conn->prepare('SELECT COUNT(*) households_count, COALESCE(SUM(males),0) males, COALESCE(SUM(females),0) females, COALESCE(SUM(infants),0) infants, COALESCE(SUM(children),0) children, COALESCE(SUM(teens),0) teens, COALESCE(SUM(adults),0) adults, COALESCE(SUM(seniors),0) seniors, COALESCE(SUM(pregnant),0) pregnant, COALESCE(SUM(lactating),0) lactating, COALESCE(SUM(postpartum),0) postpartum, COALESCE(SUM(pwds),0) pwds, COALESCE(SUM(unregistered_members),0) unregistered_members, COALESCE(SUM(males+females),0) total_individuals FROM evacuee_household_entries WHERE barangay_name=? AND disaster_event_id=? AND active=1')){ $st->bind_param('si',$barangay,$eventId); $st->execute(); $agg=$st->get_result()->fetch_assoc()?:[]; $st->close(); }
              $hc = (int)($agg['households_count'] ?? 0);
              $ti = (int)($agg['total_individuals'] ?? 0);
              $m  = (int)($agg['males'] ?? 0); $f  = (int)($agg['females'] ?? 0);
              $inf= (int)($agg['infants'] ?? 0); $ch = (int)($agg['children'] ?? 0); $t  = (int)($agg['teens'] ?? 0); $ad = (int)($agg['adults'] ?? 0); $sr = (int)($agg['seniors'] ?? 0);
              $pg = (int)($agg['pregnant'] ?? 0); $la = (int)($agg['lactating'] ?? 0); $pp = (int)($agg['postpartum'] ?? 0); $pw = (int)($agg['pwds'] ?? 0); $un = (int)($agg['unregistered_members'] ?? 0);
              $colRes = $conn->query('SHOW COLUMNS FROM evacuee_event_final_reports');
              $existingCols=[]; if($colRes){ while($cRow=$colRes->fetch_assoc()) $existingCols[]=$cRow['Field']; $colRes->close(); }
              $valueMap = [ 'disaster_event_id'=>$eventId,'barangay_name'=>$barangay,'event_type'=>$evType,'event_datetime'=>$evDt,'households_count'=>$hc,'total_individuals'=>$ti,'males'=>$m,'females'=>$f,'infants'=>$inf,'children'=>$ch,'teens'=>$t,'adults'=>$ad,'seniors'=>$sr,'pregnant'=>$pg,'lactating'=>$la,'postpartum'=>$pp,'pwds'=>$pw,'unregistered_members'=>$un,'remarks'=>$remarks ];
              $cols=[]; $placeholders=[]; $types=''; $vals=[];
              $intCols=['disaster_event_id','households_count','total_individuals','males','females','infants','children','teens','adults','seniors','pregnant','lactating','postpartum','pwds','unregistered_members'];
              foreach($valueMap as $col=>$val){ if(in_array($col,$existingCols,true)){ $cols[]=$col; $placeholders[]='?'; $types .= in_array($col,$intCols,true) ? 'i':'s'; $vals[]=$val; } }
              if(empty($cols)) { $error='Final report schema missing expected columns.'; }
              else {
                $sql = 'INSERT INTO evacuee_event_final_reports (' . implode(',', $cols) . ') VALUES (' . implode(',', $placeholders) . ')';
                if($st=$conn->prepare($sql)){
                  $st->bind_param($types, ...$vals);
                  if($st->execute()){
                    $finalizeSuccess=true; $st->close();
                    if($st2=$conn->prepare('UPDATE disaster_events SET status="Completed", ended_at=NOW() WHERE id=?')){ $st2->bind_param('i',$eventId); $st2->execute(); $st2->close(); }
                    audit_log($conn,'liga_finish_event','Barangay '.$barangay.' finalized event '.$eventId.' type '.$evType,'brgy_liga',$username);
                  } else { $dbDetail=$conn->error; $error='Failed to record final report.'; $st->close(); }
                } else { $dbDetail=$conn->error; $error='Prepare final insert failed.'; }
              }
            }
          }
        } else { $error='Missing event id.'; }
        if($finalizeSuccess){ $flash='Event finalized successfully.'; header('Location: evacuee_reporting.php'); exit(); }
        if($error && $dbDetail){ $error .= ' (DB: '.htmlspecialchars($dbDetail).')'; }
    }
  } else { $error='CSRF token invalid.'; }
}

// Recompute live tally & load active households
$live = compute_live_evacuee_tally($conn,$barangay,$center); // corrected signature
$entries=[]; if($center!=='' && $currentEventId>0){ if($st=$conn->prepare('SELECT id, family_head_username, males, females, infants, children, teens, adults, seniors, pregnant, lactating, postpartum, pwds, unregistered_members, is_registered, household_size, remarks, updated_at FROM evacuee_household_entries WHERE barangay_name=? AND center_name=? AND disaster_event_id=? AND active=1 ORDER BY updated_at DESC')){ $st->bind_param('ssi',$barangay,$center,$currentEventId); $st->execute(); $res=$st->get_result(); while($row=$res->fetch_assoc()) $entries[]=$row; $st->close(); } }
// Registered heads list for dropdown (distinct registered heads for barangay)
// Registered heads list: derive from residents table where is_family_head=1 showing full name, fallback to evacuee entries
$registeredHeads=[]; if($conn && $barangay!==''){ if($st=$conn->prepare('SHOW COLUMNS FROM residents LIKE "is_family_head"')){ $st->execute(); $colRes=$st->get_result(); $hasCol=$colRes && $colRes->num_rows>0; $st->close(); } else { $hasCol=false; }
  if($hasCol){
    if($st=$conn->prepare('SELECT DISTINCT username, first_name, middle_name, last_name FROM residents WHERE barangay=? AND is_family_head=1 AND username<>"" ORDER BY last_name ASC, first_name ASC')){
      $st->bind_param('s',$barangay); $st->execute(); $res=$st->get_result();
      while($r=$res->fetch_assoc()){
        $fn=trim(($r['first_name']??'')); $mn=trim(($r['middle_name']??'')); $ln=trim(($r['last_name']??''));
        $display = trim(($ln? $ln.', ':'').$fn.($mn? ' '.$mn:'')); if($display==='') $display=$r['username'];
        $registeredHeads[]=['username'=>$r['username'],'display'=>$display];
      }
      $st->close();
    }
  }
  if(empty($registeredHeads)){ // fallback legacy derivation using evacuee entries (no name components available)
    if($st=$conn->prepare('SELECT DISTINCT family_head_username FROM evacuee_household_entries WHERE barangay_name=? AND is_registered=1 AND family_head_username<>"" ORDER BY family_head_username ASC')){ $st->bind_param('s',$barangay); $st->execute(); $res=$st->get_result(); while($r=$res->fetch_row()) $registeredHeads[]=['username'=>$r[0],'display'=>$r[0]]; $st->close(); }
  }
}
$snapshots=[]; if($center!=='' && $currentEventId>0){ if($st=$conn->prepare('SELECT households_count, males, females, infants, children, teens, adults, seniors, pregnant, lactating, postpartum, pwds, total_individuals, remarks, created_at FROM evacuee_reports_snapshot WHERE barangay_name=? AND center_name=? AND disaster_event_id=? ORDER BY created_at DESC LIMIT 15')){ $st->bind_param('ssi',$barangay,$center,$currentEventId); $st->execute(); $res=$st->get_result(); while($row=$res->fetch_assoc()) $snapshots[]=$row; $st->close(); } }

// Active events (for resume) when none selected
$activeEvents=[]; if(!$currentEvent){ if($st=$conn->prepare('SELECT id,event_type,event_datetime,center_name FROM disaster_events WHERE barangay_name=? AND status="Active" ORDER BY event_datetime DESC LIMIT 10')){ $st->bind_param('s',$barangay); $st->execute(); $res=$st->get_result(); while($row=$res->fetch_assoc()) $activeEvents[]=$row; $st->close(); } }

?><!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8" />
  <title>Evacuee Reporting - <?= htmlspecialchars($barangay) ?></title>
  <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet" />
  <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css" rel="stylesheet" />
  <link href="../assets/css/app.css" rel="stylesheet" />
  <style>
    body { background-color:#f8f9fc; font-family:'Segoe UI', Tahoma, Geneva, Verdana, sans-serif; }
    .navbar-gradient { background: linear-gradient(135deg, #667eea 0%, #764ba2 100%); }
    .nav-brand { font-weight:700; }
    .stat-box { border-radius:12px; padding:12px 14px; background:#fff; box-shadow:0 0 10px rgba(0,0,0,0.08); border:1px solid #e2e8f0; }
    .stat-box h6 { font-size:.65rem; text-transform:uppercase; letter-spacing:.5px; margin:0 0 4px; color:#64748b; }
    .stat-box .value { font-size:1.05rem; font-weight:600; color:#334155; }
    .table thead th { position:sticky; top:0; background:#f1f5f9; }
    .card-header { background:#fff; font-weight:600; }
    .btn-outline-secondary { border-color:#cbd5e1; }
  </style>
</head>
<body>
  <nav class="navbar navbar-expand-lg navbar-dark navbar-gradient">
    <div class="container-fluid">
      <a class="navbar-brand nav-brand" href="dashboard.php" <?= $currentEvent? 'onclick="return confirm(\'Leave active event context? You can resume later.\')"':'' ?>><i class="fa fa-landmark me-2"></i>Barangay LIGA</a>
      <button class="navbar-toggler" type="button" data-bs-toggle="collapse" data-bs-target="#ligaNav" aria-controls="ligaNav" aria-expanded="false" aria-label="Toggle navigation">
        <span class="navbar-toggler-icon"></span>
      </button>
      <div class="collapse navbar-collapse" id="ligaNav">
        <ul class="navbar-nav ms-auto align-items-lg-center mt-3 mt-lg-0 gap-2">
          <li class="nav-item"><a class="nav-link text-white" href="dashboard.php" <?= $currentEvent? 'onclick="return confirm(\'Leave active event context? You can resume later.\')"':'' ?>><i class="fa fa-home me-1"></i>Dashboard</a></li>
          <li class="nav-item"><a class="nav-link text-white active" href="evacuee_reporting.php"><i class="fa fa-people-roof me-1"></i>Evacuee Reporting</a></li>
        </ul>
        <div class="ms-lg-3 d-flex align-items-center gap-3 mt-2 mt-lg-0">
          <span class="text-white-50 small"><?= htmlspecialchars($username) ?></span>
          <a class="btn btn-sm btn-outline-light" href="logout.php"><i class="fa fa-right-from-bracket me-1"></i>Logout</a>
        </div>
      </div>
    </div>
  </nav>
<div class="container my-4">
  <div class="d-flex justify-content-between align-items-center mb-3">
    <h4 class="mb-0"><i class="fa fa-people-roof me-1"></i> Evacuee Reporting <small class="text-muted">(<?= htmlspecialchars($barangay) ?>)</small></h4>
    <div class="d-flex gap-2">
      <a href="dashboard.php" class="btn btn-sm btn-outline-secondary" <?= $currentEvent? 'onclick="return confirm(\'Leave active event context? You can resume later.\')"':'' ?>><i class="fa fa-arrow-left me-1"></i>Back</a>
      <?php if($currentEvent): ?>
      <a href="evacuee_reporting.php" class="btn btn-sm btn-outline-secondary"><i class="fa fa-clipboard-list me-1"></i>Return to Evacuee Reporting</a>
      <?php endif; ?>
    </div>
  </div>
  <?php if(!$currentEvent): ?>
  <div class="card mb-4">
    <div class="card-header"><strong>Start New Event Context</strong></div>
    <div class="card-body">
      <form method="post" class="row g-3">
        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrf_token()) ?>" />
        <input type="hidden" name="action" value="create_event" />
        <div class="col-md-3">
          <label class="form-label small">Disaster Type *</label>
          <select name="event_type" class="form-select form-select-sm" required>
            <option value="">--</option>
            <option>Typhoon</option><option>Flood</option><option>Fire</option><option>Earthquake</option><option>Landslide</option><option>Volcanic</option><option>Drought</option>
          </select>
        </div>
        <div class="col-md-3">
          <label class="form-label small">Date / Time *</label>
          <input type="datetime-local" name="event_date" class="form-control form-control-sm" value="<?= htmlspecialchars(date('Y-m-d\TH:i')) ?>" required />
        </div>
        <div class="col-md-3">
          <label class="form-label small">Select Center</label>
          <select name="selected_center" class="form-select form-select-sm">
            <option value="">--</option>
            <?php foreach($centers as $c): ?>
              <option value="<?= htmlspecialchars($c['name']) ?>"><?= htmlspecialchars($c['name']) ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="col-md-3">
          <label class="form-label small">Or Manual Center</label>
          <input type="text" name="manual_center" class="form-control form-control-sm" placeholder="e.g., Linao Covered Court" />
        </div>
        <div class="col-12 d-flex justify-content-end">
          <button class="btn btn-sm btn-primary"><i class="fa fa-play me-1"></i>Start Event</button>
        </div>
        <div class="col-12 small text-muted">After starting you can record households under this event & center.</div>
      </form>
    </div>
  </div>
  <?php if(count($activeEvents)>0): ?>
  <div class="card mb-4">
    <div class="card-header d-flex justify-content-between align-items-center"><strong>Resume Active Events</strong><small class="text-muted">Most recent (<?= count($activeEvents) ?>)</small></div>
    <div class="card-body p-0">
      <div class="table-responsive">
        <table class="table table-sm table-hover mb-0">
          <thead class="table-light"><tr><th>Type</th><th>Started</th><th>Center</th><th></th></tr></thead>
          <tbody>
            <?php foreach($activeEvents as $ev): ?>
            <tr>
              <td class="small"><?= htmlspecialchars($ev['event_type']) ?></td>
              <td class="small text-nowrap"><?= htmlspecialchars(substr($ev['event_datetime'],0,16)) ?></td>
              <td class="small"><?= htmlspecialchars($ev['center_name']) ?></td>
              <td class="text-end"><a class="btn btn-sm btn-primary" href="?event_id=<?= (int)$ev['id'] ?>">Resume</a></td>
            </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    </div>
  </div>
  <?php endif; ?>
  <?php else: ?>
    <div class="alert alert-info py-2 mb-3">
      <div class="d-flex justify-content-between align-items-center flex-wrap gap-2">
        <div><strong>Active Event:</strong> <?= htmlspecialchars($currentEvent['event_type']) ?> on <?= htmlspecialchars(substr($currentEvent['event_datetime'],0,16)) ?> — Center: <?= htmlspecialchars($currentEvent['center_name']) ?></div>
        <div class="d-flex gap-2">
          <form method="post" class="m-0" onsubmit="return confirm('Finalize this event? This will lock totals and mark it Completed. Continue?')">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrf_token()) ?>" />
            <input type="hidden" name="action" value="finish_event" />
            <input type="hidden" name="event_id" value="<?= (int)$currentEventId ?>" />
            <button class="btn btn-sm btn-success"><i class="fa fa-flag-checkered me-1"></i>Finish Event</button>
          </form>
          <form method="post" class="m-0" onsubmit="return confirm('Terminate this event without final report? You can still resume until terminated is confirmed. Proceed?')">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrf_token()) ?>" />
            <input type="hidden" name="action" value="terminate_event" />
            <input type="hidden" name="event_id" value="<?= (int)$currentEventId ?>" />
            <button class="btn btn-sm btn-outline-danger"><i class="fa fa-stop me-1"></i>Terminate</button>
          </form>
        </div>
      </div>
      <div class="small text-muted mt-2">Use Finish Event to record a final aggregate report; Terminate for early cancellation.</div>
    </div>
  <?php endif; ?>
  <?php if($error): ?><div class="alert alert-danger py-2 mb-2"><?= htmlspecialchars($error) ?></div><?php endif; ?>
  <?php if($flash): ?><div class="alert alert-success py-2 mb-2"><?= htmlspecialchars($flash) ?></div><?php endif; ?>
  <?php if($currentEvent): ?>
  <form method="get" class="row g-2 mb-3">
    <div class="col-auto">
      <label class="form-label small mb-0">Evacuation Center</label>
      <select name="center" class="form-select form-select-sm" onchange="this.form.submit()">
        <?php foreach($centers as $c): ?>
          <option value="<?= htmlspecialchars($c['name']) ?>" <?= $center===$c['name']?'selected':'' ?>><?= htmlspecialchars($c['name']) ?></option>
        <?php endforeach; ?>
      </select>
    </div>
    <div class="col-auto d-flex align-items-end">
      <a href="?event_id=<?= (int)$currentEventId ?>&center=<?= urlencode($center) ?>" class="btn btn-sm btn-outline-secondary">Refresh</a>
    </div>
    <input type="hidden" name="event_id" value="<?= (int)$currentEventId ?>" />
  </form>
  <?php endif; ?>

  <?php if($currentEvent): ?>
  <div class="row g-3 mb-3">
    <div class="col-6 col-md-3 col-xl-2"><div class="stat-box"><h6>Households</h6><div class="value"><?= (int)$live['households'] ?></div></div></div>
    <div class="col-6 col-md-3 col-xl-2"><div class="stat-box"><h6>Total Individuals</h6><div class="value"><?= (int)$live['total_individuals'] ?></div></div></div>
    <div class="col-6 col-md-3 col-xl-2"><div class="stat-box"><h6>Male</h6><div class="value"><?= (int)$live['males'] ?></div></div></div>
    <div class="col-6 col-md-3 col-xl-2"><div class="stat-box"><h6>Female</h6><div class="value"><?= (int)$live['females'] ?></div></div></div>
    <div class="col-6 col-md-3 col-xl-2"><div class="stat-box"><h6>Infants</h6><div class="value"><?= (int)$live['infants'] ?></div></div></div>
    <div class="col-6 col-md-3 col-xl-2"><div class="stat-box"><h6>Children</h6><div class="value"><?= (int)$live['children'] ?></div></div></div>
    <div class="col-6 col-md-3 col-xl-2"><div class="stat-box"><h6>Teens</h6><div class="value"><?= (int)$live['teens'] ?></div></div></div>
    <div class="col-6 col-md-3 col-xl-2"><div class="stat-box"><h6>Adults</h6><div class="value"><?= (int)$live['adults'] ?></div></div></div>
    <div class="col-6 col-md-3 col-xl-2"><div class="stat-box"><h6>Seniors</h6><div class="value"><?= (int)$live['seniors'] ?></div></div></div>
    <div class="col-6 col-md-3 col-xl-2"><div class="stat-box"><h6>Pregnant</h6><div class="value"><?= (int)$live['pregnant'] ?></div></div></div>
    <div class="col-6 col-md-3 col-xl-2"><div class="stat-box"><h6>Lactating</h6><div class="value"><?= (int)$live['lactating'] ?></div></div></div>
    <div class="col-6 col-md-3 col-xl-2"><div class="stat-box"><h6>Postpartum</h6><div class="value"><?= (int)$live['postpartum'] ?></div></div></div>
    <div class="col-6 col-md-3 col-xl-2"><div class="stat-box"><h6>PWDs</h6><div class="value"><?= (int)$live['pwds'] ?></div></div></div>
  </div>
  <?php endif; ?>

  <div class="row g-3">
    <?php if($currentEvent): ?>
    <div class="col-lg-7">
      <div class="card shadow-sm mb-3">
        <div class="card-header"><strong>Add Household Entry</strong></div>
        <div class="card-body">
          <form method="post" class="row g-2">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrf_token()) ?>" />
            <input type="hidden" name="action" value="add_household" />
            <input type="hidden" name="center_name" value="<?= htmlspecialchars($center) ?>" />
            <input type="hidden" name="event_id" value="<?= (int)$currentEventId ?>" />
            <div class="col-12">
              <label class="form-label small">Registered Family Head (optional)</label>
              <select name="family_head_select" id="familyHeadSelect" class="form-select form-select-sm">
                <option value="">-- Select registered head --</option>
                <?php foreach($registeredHeads as $rh): ?>
                  <option value="<?= htmlspecialchars($rh['username']) ?>"><?= htmlspecialchars($rh['display']) ?></option>
                <?php endforeach; ?>
              </select>
            </div>
            <div class="col-md-3" id="isRegisteredWrap">
              <label class="form-label small">Registered?</label>
              <select name="is_registered" id="isRegisteredSelect" class="form-select form-select-sm">
                <option value="1">Yes</option>
                <option value="0">No</option>
              </select>
            </div>
            <div class="col-md-4" id="manualHeadWrap">
              <label class="form-label small">Family Head *</label>
              <input type="text" name="family_head" id="familyHeadManual" class="form-control form-control-sm" required />
              <div class="form-text small">Leave blank if selecting from dropdown above.</div>
            </div>
            <div class="col-md-2">
              <label class="form-label small">Male</label>
              <input type="number" name="males" min="0" class="form-control form-control-sm" />
            </div>
            <div class="col-md-2">
              <label class="form-label small">Female</label>
              <input type="number" name="females" min="0" class="form-control form-control-sm" />
            </div>
            <div class="col-md-2">
              <label class="form-label small">Infants</label>
              <input type="number" name="infants" min="0" class="form-control form-control-sm" />
            </div>
            <div class="col-md-2">
              <label class="form-label small">Children</label>
              <input type="number" name="children" min="0" class="form-control form-control-sm" />
            </div>
            <div class="col-md-2">
              <label class="form-label small">Teens</label>
              <input type="number" name="teens" min="0" class="form-control form-control-sm" />
            </div>
            <div class="col-md-2">
              <label class="form-label small">Adults</label>
              <input type="number" name="adults" min="0" class="form-control form-control-sm" />
            </div>
            <div class="col-md-2">
              <label class="form-label small">Seniors</label>
              <input type="number" name="seniors" min="0" class="form-control form-control-sm" />
            </div>
            <div class="col-md-2">
              <label class="form-label small">Pregnant</label>
              <input type="number" name="pregnant" min="0" class="form-control form-control-sm" />
            </div>
            <div class="col-md-2">
              <label class="form-label small">Lactating</label>
              <input type="number" name="lactating" min="0" class="form-control form-control-sm" />
            </div>
            <div class="col-md-2">
              <label class="form-label small">Postpartum</label>
              <input type="number" name="postpartum" min="0" class="form-control form-control-sm" />
            </div>
            <div class="col-md-2">
              <label class="form-label small">PWDs</label>
              <input type="number" name="pwds" min="0" class="form-control form-control-sm" />
            </div>
            <div class="col-md-2">
              <label class="form-label small">Unreg Members</label>
              <input type="number" name="unregistered_members" min="0" class="form-control form-control-sm" />
            </div>
            <div class="col-md-6">
              <label class="form-label small">Remarks</label>
              <input type="text" name="remarks" class="form-control form-control-sm" placeholder="notes, needs, etc." />
            </div>
            <div class="col-md-2 d-flex align-items-end">
              <button class="btn btn-sm btn-primary w-100"><i class="fa fa-plus me-1"></i>Add</button>
            </div>
          </form>
        </div>
      </div>
      <script>
      (function(){
        const sel = document.getElementById('familyHeadSelect');
        const manual = document.getElementById('familyHeadManual');
        const isReg = document.getElementById('isRegisteredSelect');
        if(!sel||!manual||!isReg) return;
        function sync(){
          if(sel.value){
            // Show full name (option text) instead of username value
            manual.value = sel.options[sel.selectedIndex].text;
            manual.readOnly = true;
            manual.classList.add('bg-light');
            isReg.disabled = true;
            isReg.value=''; // blank per requirement
          } else {
            manual.readOnly = false;
            manual.classList.remove('bg-light');
            manual.value='';
            isReg.disabled = false;
            if(!isReg.value) isReg.value='1';
          }
        }
        sel.addEventListener('change',sync); sync();
      })();
      </script>
      <div class="card shadow-sm">
        <div class="card-header d-flex justify-content-between align-items-center">
          <strong>Active Households (<?= htmlspecialchars($center) ?>)</strong>
          <small class="text-muted">Realtime list</small>
        </div>
        <div class="card-body p-0">
          <div class="table-responsive" style="max-height:420px; overflow:auto;">
            <table class="table table-sm table-bordered table-hover mb-0 align-middle">
              <thead class="table-light">
                <tr>
                  <th>Head</th><th>Reg</th><th>M</th><th>F</th><th>Inf</th><th>Ch</th><th>Teen</th><th>Adult</th><th>Sr</th><th>Preg</th><th>Lact</th><th>Post</th><th>PWD</th><th>Unreg+</th><th>Total</th><th>Updated</th><th></th>
                </tr>
              </thead>
              <tbody>
              <?php if(count($entries)===0): ?>
                <tr><td colspan="15" class="text-center small text-muted py-3">No households recorded yet.</td></tr>
              <?php else: foreach($entries as $e): ?>
                <tr>
                  <td class="small"><?= htmlspecialchars($e['family_head_username']) ?></td>
                  <td><?= $e['is_registered']? 'Y':'N' ?></td>
                  <td><?= (int)$e['males'] ?></td>
                  <td><?= (int)$e['females'] ?></td>
                  <td><?= (int)$e['infants'] ?></td>
                  <td><?= (int)$e['children'] ?></td>
                  <td><?= (int)$e['teens'] ?></td>
                  <td><?= (int)$e['adults'] ?></td>
                  <td><?= (int)$e['seniors'] ?></td>
                  <td><?= (int)$e['pregnant'] ?></td>
                  <td><?= (int)$e['lactating'] ?></td>
                  <td><?= (int)$e['postpartum'] ?></td>
                  <td><?= (int)$e['pwds'] ?></td>
                  <td><?= (int)$e['unregistered_members'] ?></td>
                  <td><?= (int)$e['household_size'] ?></td>
                  <td class="small text-nowrap"><?= htmlspecialchars(substr($e['updated_at'],0,16)) ?></td>
                  <td class="text-center">
                    <form method="post" onsubmit="return confirm('Deactivate this entry?')">
                      <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrf_token()) ?>" />
                      <input type="hidden" name="action" value="deactivate_entry" />
                      <input type="hidden" name="id" value="<?= (int)$e['id'] ?>" />
                      <button class="btn btn-sm btn-outline-danger"><i class="fa fa-xmark"></i></button>
                    </form>
                  </td>
                </tr>
                <?php if(!empty($e['remarks'])): ?><tr class="table-secondary"><td colspan="15" class="small">Remarks: <?= nl2br(htmlspecialchars($e['remarks'])) ?></td></tr><?php endif; ?>
              <?php endforeach; endif; ?>
              </tbody>
            </table>
          </div>
        </div>
      </div>
    </div>
    <div class="col-lg-5">
      <div class="card shadow-sm mb-3">
        <div class="card-header"><strong>Finalize Snapshot</strong></div>
        <div class="card-body">
          <form method="post" class="row g-2">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrf_token()) ?>" />
            <input type="hidden" name="action" value="finalize_snapshot" />
            <input type="hidden" name="center_name" value="<?= htmlspecialchars($center) ?>" />
            <input type="hidden" name="event_id" value="<?= (int)$currentEventId ?>" />
            <div class="col-md-8">
              <label class="form-label small">Remarks / Needs</label>
              <input type="text" name="remarks" class="form-control form-control-sm" placeholder="summary, needs, etc." />
            </div>
            <div class="col-md-4 d-flex align-items-end">
              <button class="btn btn-sm btn-success w-100"><i class="fa fa-clipboard-check me-1"></i>Finalize</button>
            </div>
            <div class="col-12 small text-muted">Creates a timestamped record for relief allocation reference.</div>
          </form>
        </div>
      </div>
      <div class="card shadow-sm">
        <div class="card-header"><strong>Recent Snapshots (<?= htmlspecialchars($center) ?>)</strong></div>
        <div class="card-body p-0">
          <div class="table-responsive" style="max-height:420px; overflow:auto;">
            <table class="table table-sm table-bordered mb-0">
              <thead class="table-light">
                <tr><th>Time</th><th>HH</th><th>Ind</th><th>M</th><th>F</th><th>Inf</th><th>Ch</th><th>Teen</th><th>Adult</th><th>Sr</th><th>Preg</th><th>Lact</th><th>Post</th><th>PWD</th></tr>
              </thead>
              <tbody>
              <?php if(count($snapshots)===0): ?>
                <tr><td colspan="14" class="text-center small text-muted py-3">No snapshots yet.</td></tr>
              <?php else: foreach($snapshots as $s): ?>
                <tr class="small">
                  <td class="text-nowrap"><?= htmlspecialchars(substr($s['created_at'],0,16)) ?></td>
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
                <?php if(!empty($s['remarks'])): ?><tr class="table-secondary"><td colspan="14" class="small">Remarks: <?= nl2br(htmlspecialchars($s['remarks'])) ?></td></tr><?php endif; ?>
              <?php endforeach; endif; ?>
              </tbody>
            </table>
          </div>
        </div>
      </div>
    </div>
  </div>
  <?php else: ?>
    <div class="alert alert-secondary">Start an event context to begin tallying evacuees.</div>
  <?php endif; ?>
</div>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>
