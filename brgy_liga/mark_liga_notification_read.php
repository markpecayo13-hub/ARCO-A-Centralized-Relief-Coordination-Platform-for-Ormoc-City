<?php
require_once __DIR__ . '/includes/session.php';
require_once __DIR__ . '/../dbconnect.php';
require_once __DIR__ . '/../includes/csrf.php';
liga_require_login();
if ($_SERVER['REQUEST_METHOD']!=='POST'){ http_response_code(405); echo 'Method Not Allowed'; exit; }
if (!csrf_validate($_POST['csrf_token'] ?? '')){ http_response_code(403); echo 'Bad CSRF'; exit; }
$id=(int)($_POST['id'] ?? 0); if($id<=0){ http_response_code(400); echo 'Invalid id'; exit; }
$username=$_SESSION['brgyliga_username']; $barangay='';
if ($st=$conn->prepare('SELECT barangay_name FROM brgyliga WHERE username=?')){ $st->bind_param('s',$username); $st->execute(); $st->bind_result($barangay); $st->fetch(); $st->close(); }
if ($st=$conn->prepare('UPDATE liga_notifications SET is_read=1 WHERE id=? AND barangay_name=?')){ $st->bind_param('is',$id,$barangay); $st->execute(); $st->close(); }
header('Content-Type: application/json'); echo json_encode(['ok'=>true]);
