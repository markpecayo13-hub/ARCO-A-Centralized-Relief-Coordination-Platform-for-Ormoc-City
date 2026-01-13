<?php
require_once __DIR__ . '/includes/session.php';
require_once __DIR__ . '/../dbconnect.php';
require_once __DIR__ . '/includes/db_utils.php';
liga_require_login();
header('Content-Type: application/json');
$username = $_SESSION['brgyliga_username'];
$barangay='';
if ($st=$conn->prepare('SELECT barangay_name FROM brgyliga WHERE username=?')){ $st->bind_param('s',$username); $st->execute(); $st->bind_result($barangay); $st->fetch(); $st->close(); }
ensure_liga_notifications_schema($conn);
ensure_resident_code_requests_schema($conn);
// Detect time column variants
$timeCol='created_at';
if (column_exists_cached($conn,'liga_notifications','timestamp')) $timeCol='timestamp';
elseif (column_exists_cached($conn,'liga_notifications','createdAt')) $timeCol='createdAt';
$notifications=[];
if ($st=$conn->prepare("SELECT id, username, title, message, type, is_read, DATE_FORMAT($timeCol,'%Y-%m-%d %H:%i') AS created_at FROM liga_notifications WHERE barangay_name=? ORDER BY id DESC LIMIT 30")){
  $st->bind_param('s',$barangay); $st->execute(); $res=$st->get_result(); while($r=$res->fetch_assoc()) $notifications[]=$r; $st->close();
}
$unread=0; if ($st=$conn->prepare('SELECT COUNT(*) FROM liga_notifications WHERE barangay_name=? AND is_read=0')){ $st->bind_param('s',$barangay); $st->execute(); $st->bind_result($unread); $st->fetch(); $st->close(); }
$pendingCode=0; if ($st=$conn->prepare('SELECT COUNT(*) FROM resident_code_requests WHERE barangay_name=? AND status="Pending"')){ $st->bind_param('s',$barangay); $st->execute(); $st->bind_result($pendingCode); $st->fetch(); $st->close(); }
echo json_encode(['ok'=>true,'unread_count'=>$unread,'pending_code_requests'=>$pendingCode,'notifications'=>$notifications]);
