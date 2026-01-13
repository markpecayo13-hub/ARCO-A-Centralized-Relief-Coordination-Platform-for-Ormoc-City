<?php
// Admin activity feed endpoint for evacuee/disaster event actions
require_once __DIR__.'/../../dbconnect.php';
header('Content-Type: application/json');

// Allow simple polling for new entries after a given id
$sinceId = isset($_GET['since_id']) ? (int)$_GET['since_id'] : 0;

// Ensure audit_log table exists implicitly by light touch (query will create via audit_log() if needed earlier)
// We only read; if table missing we'll return empty array.
$out = [];
try {
    $filter = "WHERE action IN ('liga_create_event','liga_terminate_event','liga_add_evacuee_household','liga_finalize_evacuee_snapshot','liga_finish_event')";
    if($sinceId>0){ $filter .= " AND id > ".$sinceId; }
    $sql = "SELECT id, action, details, username, role, barangay_name, DATE_FORMAT(timestamp,'%Y-%m-%d %H:%i:%s') AS ts FROM audit_log $filter ORDER BY id DESC LIMIT 100";
    if($res = $conn->query($sql)){
        while($row=$res->fetch_assoc()){
            $msg='';
            $det=trim($row['details'] ?? '');
            $brgy = $row['barangay_name'] ?? '';
            switch($row['action']){
                case 'liga_create_event':
                    $msg = $det !== '' ? $det : ('Barangay '+$brgy+' created event');
                    break;
                case 'liga_terminate_event':
                    $msg = $det !== '' ? $det : ('Barangay '+$brgy+' terminated event');
                    break;
                case 'liga_add_evacuee_household':
                    $msg = $det !== '' ? $det : ('Barangay '+$brgy+' added household');
                    break;
                case 'liga_finalize_evacuee_snapshot':
                    $msg = $det !== '' ? $det : ('Barangay '+$brgy+' finalized snapshot');
                    break;
                case 'liga_finish_event':
                    $msg = $det !== '' ? $det : ('Barangay '+$brgy+' finalized event');
                    break;
                default:
                    $msg = $det ?: $row['action'];
            }
            $out[] = [
                'id'=>(int)$row['id'],
                'timestamp'=>$row['ts'],
                'message'=>$msg,
                'actor'=>$row['username'],
                'barangay'=>$brgy,
                'role'=>$row['role']
            ];
        }
        $res->close();
    }
} catch(Throwable $e){ /* swallow */ }

echo json_encode($out);
