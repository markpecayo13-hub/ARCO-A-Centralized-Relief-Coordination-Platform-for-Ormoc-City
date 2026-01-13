<?php
require_once __DIR__.'/includes/header.php'; // Might output headers; ensure no prior output for CSV? If output occurred, fallback to simple echo.
require_once __DIR__.'/../dbconnect.php';
require_once __DIR__.'/../brgy_liga/includes/db_utils.php';

$barangay = isset($_GET['barangay']) ? trim($_GET['barangay']) : '';
$type = isset($_GET['type']) ? trim($_GET['type']) : '';
if($barangay==='') { echo 'Missing barangay parameter.'; exit; }
if(!in_array($type,['snapshots','final','live'])) { echo 'Invalid type parameter.'; exit; }

// Ensure schemas
ensure_evacuee_households_schema($conn); ensure_evacuee_snapshots_schema($conn); ensure_disaster_events_schema($conn); ensure_evacuee_final_event_reports_schema($conn);

// Prepare data arrays
$rows=[]; $header=[]; $filename = 'evacuee_'.$type.'_'.$barangay.'_'.date('Ymd_His').'.csv';

if($type==='live') {
    // Per center live tallies with event metadata
    $centers=[]; if($st=$conn->prepare('SELECT DISTINCT center_name FROM evacuee_household_entries WHERE barangay_name=?')){ $st->bind_param('s',$barangay); $st->execute(); $res=$st->get_result(); while($r=$res->fetch_assoc()) if(!empty($r['center_name'])) $centers[]=$r['center_name']; $st->close(); }
    $header=['Center','Event Type','Event Datetime','Latest Update','Households','Individuals','Males','Females','Infants','Children','Teens','Adults','Seniors','Pregnant','Lactating','Postpartum','PWDs','Unregistered Extra'];
    foreach($centers as $cn){
        $tally = compute_live_evacuee_tally($conn,$barangay,$cn,null,null);
        $eventType=''; $eventDt=''; $latest=''; $eid=0;
        if($st=$conn->prepare('SELECT disaster_event_id, MAX(updated_at) AS latest FROM evacuee_household_entries WHERE barangay_name=? AND center_name=? AND active=1')){
            $st->bind_param('ss',$barangay,$cn); $st->execute(); $res=$st->get_result(); if($r=$res->fetch_assoc()){ $latest=$r['latest']; $eid=(int)$r['disaster_event_id']; } $st->close();
        }
        if($eid>0){ if($st=$conn->prepare('SELECT event_type,event_datetime FROM disaster_events WHERE id=?')){ $st->bind_param('i',$eid); $st->execute(); $res=$st->get_result(); if($ev=$res->fetch_assoc()){ $eventType=$ev['event_type']; $eventDt=$ev['event_datetime']; } $st->close(); } }
        $rows[]=[
            $cn,
            $eventType,
            $eventDt,
            $latest,
            (int)($tally['households']??0),(int)($tally['total_individuals']??0),(int)($tally['males']??0),(int)($tally['females']??0),(int)($tally['infants']??0),(int)($tally['children']??0),(int)($tally['teens']??0),(int)($tally['adults']??0),(int)($tally['seniors']??0),(int)($tally['pregnant']??0),(int)($tally['lactating']??0),(int)($tally['postpartum']??0),(int)($tally['pwds']??0),(int)($tally['unregistered_members']??0)
        ];
    }
}
elseif($type==='snapshots') {
    $header=['Created At','Event Type','Event Datetime','Center','Households','Individuals','Males','Females','Infants','Children','Teens','Adults','Seniors','Pregnant','Lactating','Postpartum','PWDs','Unregistered Extra','Remarks'];
    if($st=$conn->prepare('SELECT s.center_name, s.households_count, s.total_individuals, s.males, s.females, s.infants, s.children, s.teens, s.adults, s.seniors, s.pregnant, s.lactating, s.postpartum, s.pwds, s.unregistered_members, s.remarks, s.created_at, d.event_type, d.event_datetime FROM evacuee_reports_snapshot s LEFT JOIN disaster_events d ON s.disaster_event_id=d.id WHERE s.barangay_name=? ORDER BY s.created_at DESC')){
        $st->bind_param('s',$barangay); $st->execute(); $res=$st->get_result(); while($r=$res->fetch_assoc()){
            $rows[]=[ $r['created_at'],$r['event_type'],$r['event_datetime'],$r['center_name'],(int)$r['households_count'],(int)$r['total_individuals'],(int)$r['males'],(int)$r['females'],(int)$r['infants'],(int)$r['children'],(int)$r['teens'],(int)$r['adults'],(int)$r['seniors'],(int)$r['pregnant'],(int)$r['lactating'],(int)$r['postpartum'],(int)$r['pwds'],(int)$r['unregistered_members'],$r['remarks'] ];
        } $st->close();
    }
}
else { // final
    $header=['Finalized At','Event Type','Event Datetime','Households','Individuals','Males','Females','Infants','Children','Teens','Adults','Seniors','Pregnant','Lactating','Postpartum','PWDs','Unregistered Extra','Remarks'];
    if($st=$conn->prepare('SELECT finalized_at, event_type, event_datetime, households_count, total_individuals, males, females, infants, children, teens, adults, seniors, pregnant, lactating, postpartum, pwds, unregistered_members, remarks FROM evacuee_event_final_reports WHERE barangay_name=? ORDER BY finalized_at DESC')){
        $st->bind_param('s',$barangay); $st->execute(); $res=$st->get_result(); while($r=$res->fetch_assoc()){
            $rows[]=[ $r['finalized_at'],$r['event_type'],$r['event_datetime'],(int)$r['households_count'],(int)$r['total_individuals'],(int)$r['males'],(int)$r['females'],(int)$r['infants'],(int)$r['children'],(int)$r['teens'],(int)$r['adults'],(int)$r['seniors'],(int)$r['pregnant'],(int)$r['lactating'],(int)$r['postpartum'],(int)$r['pwds'],(int)$r['unregistered_members'],$r['remarks'] ];
        } $st->close();
    }
}

// Output CSV (avoid BOM for simplicity)
if(!headers_sent()){
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="'.$filename.'"');
}
$out=fopen('php://output','w');
fputcsv($out,$header);
foreach($rows as $row){ fputcsv($out,$row); }
fclose($out);
exit;
?>