<?php
// Clean rewrite of Barangay Liga admin page with conservative PHP syntax
require_once __DIR__ . '/session.php';
admin_require_login();
require_once __DIR__ . '/../dbconnect.php';
require_once __DIR__ . '/includes/requests.php';
require_once __DIR__ . '/../includes/csrf.php';
require_once __DIR__ . '/../brgy_liga/includes/db_utils.php';

$adminUser = isset($_SESSION['admin_username']) ? $_SESSION['admin_username'] : 'admin';

// CSRF helper wrapper for POSTs
function require_csrf_or_redirect_simple() {
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $tok = isset($_POST['csrf_token']) ? $_POST['csrf_token'] : '';
        if (!csrf_validate($tok)) {
            header('Location: barangay_liga.php?e=csrf');
            exit();
        }
    }
}

// Pagination helper
function parse_page_simple($param) {
    return max(1, isset($_GET[$param]) ? (int)$_GET[$param] : 1);
}

// Simple helpers for table/column existence
function table_exists($conn, $name) {
  $nameEsc = $conn->real_escape_string($name);
  $res = $conn->query("SHOW TABLES LIKE '".$nameEsc."'");
  $ok = ($res && $res->num_rows > 0);
  if ($res instanceof mysqli_result) { $res->free(); }
  return $ok;
}
function column_exists($conn, $table, $col) {
  $t = $conn->real_escape_string($table); $c = $conn->real_escape_string($col);
  $res = $conn->query("SHOW COLUMNS FROM `".$t."` LIKE '".$c."'");
  $ok = ($res && $res->num_rows > 0);
  if ($res instanceof mysqli_result) { $res->free(); }
  return $ok;
}

// Load barangay options
$barangays = array();
$res = $conn->query("SELECT DISTINCT barangay_name FROM brgyliga WHERE barangay_name IS NOT NULL AND barangay_name <> '' ORDER BY barangay_name");
if ($res) { while ($r = $res->fetch_assoc()) { $barangays[] = $r['barangay_name']; } }

// Determine requests table and capabilities (prefer canonical)
ensure_barangay_requests_schema($conn);
$reqTable = null;
if (table_exists($conn, 'barangay_requests')) { $reqTable = 'barangay_requests'; }
else if (table_exists($conn, 'resident_requests')) { $reqTable = 'resident_requests'; }
else if (table_exists($conn, 'emergency_requests')) { $reqTable = 'emergency_requests'; }
// Column capabilities (legacy tables may miss remarks fields)
$reqHasRemarks = $reqTable ? column_exists($conn, $reqTable, 'remarks') : false;
$reqHasRemarksBy = $reqTable ? column_exists($conn, $reqTable, 'remarks_by') : false;

// Announcements source selection
$useBrgyAnnouncements = table_exists($conn, 'barangay_announcements');
$annTable = $useBrgyAnnouncements ? 'barangay_announcements' : 'resident_announcements';
$annColBrgy = $useBrgyAnnouncements ? 'barangay_name' : 'barangay';
$annColTitle = 'title';
$annColContent = $useBrgyAnnouncements ? 'message' : 'content';
$annColBy = $useBrgyAnnouncements ? 'posted_by' : 'created_by';
$annColTime = $useBrgyAnnouncements ? 'posted_at' : (column_exists($conn, 'resident_announcements', 'created_at') ? 'created_at' : 'timestamp');

// Handle POST actions
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf_or_redirect_simple();
  if (isset($_POST['add_announcement'])) {
        $brgy = isset($_POST['barangay_name']) ? trim($_POST['barangay_name']) : '';
        $title = isset($_POST['title']) ? trim($_POST['title']) : '';
    $message = isset($_POST['message']) ? trim($_POST['message']) : '';
    if ($brgy !== '' && $title !== '' && $message !== '') {
      if ($useBrgyAnnouncements) {
        $sql = 'INSERT INTO barangay_announcements (`'.$annColBrgy.'`, `'.$annColTitle.'`, `'.$annColContent.'`, `'.$annColBy.'`) VALUES (?,?,?,?)';
      } else {
        $sql = 'INSERT INTO resident_announcements (`'.$annColBrgy.'`, `'.$annColTitle.'`, `'.$annColContent.'`, `'.$annColBy.'`) VALUES (?,?,?,?)';
      }
      $stmt = $conn->prepare($sql);
      $stmt->bind_param('ssss', $brgy, $title, $message, $adminUser);
            $stmt->execute();
            header('Location: barangay_liga.php?tab=announcements&ok=1');
            exit();
        } else {
            header('Location: barangay_liga.php?tab=announcements&err=missing');
            exit();
        }
    }
    if (isset($_POST['delete_announcement'])) {
        $id = isset($_POST['announcement_id']) ? (int)$_POST['announcement_id'] : 0;
        if ($id > 0) {
      $stmt = $conn->prepare('DELETE FROM '.$annTable.' WHERE id = ?');
            $stmt->bind_param('i', $id);
            $stmt->execute();
            header('Location: barangay_liga.php?tab=announcements&ok=1');
            exit();
        }
        header('Location: barangay_liga.php?tab=announcements&err=badid');
        exit();
    }
  if (isset($_POST['update_announcement'])) {
    $id = isset($_POST['announcement_id']) ? (int)$_POST['announcement_id'] : 0;
    $brgy = isset($_POST['barangay_name']) ? trim($_POST['barangay_name']) : '';
    $title = isset($_POST['title']) ? trim($_POST['title']) : '';
    $message = isset($_POST['message']) ? trim($_POST['message']) : '';
    if ($id > 0 && $brgy !== '' && $title !== '' && $message !== '') {
      $stmt = $conn->prepare('UPDATE '.$annTable.' SET `'.$annColBrgy.'` = ?, `'.$annColTitle.'` = ?, `'.$annColContent.'` = ? WHERE id = ?');
      $stmt->bind_param('sssi', $brgy, $title, $message, $id);
      $stmt->execute();
      header('Location: barangay_liga.php?tab=announcements&ok=1');
      exit();
    }
    header('Location: barangay_liga.php?tab=announcements&err=badinput');
    exit();
  }
  if (isset($_POST['update_request'])) {
        $reqId = isset($_POST['request_id']) ? (int)$_POST['request_id'] : 0;
        $newStatus = isset($_POST['new_status']) ? trim($_POST['new_status']) : '';
        $newRemarks = isset($_POST['new_remarks']) ? trim($_POST['new_remarks']) : '';
        $allowed = array('Pending','In Progress','Completed','Rejected','Cancelled');
    if ($reqId > 0 && in_array($newStatus, $allowed, true)) {
      if ($reqTable === null) {
        header('Location: barangay_liga.php?tab=requests&err=notable');
        exit();
      }
      if ($reqHasRemarks && $reqHasRemarksBy) {
        $sql = 'UPDATE '.$reqTable.' SET status = ?, remarks = ?, remarks_by = ? WHERE id = ?';
        $stmt = $conn->prepare($sql);
        $stmt->bind_param('sssi', $newStatus, $newRemarks, $adminUser, $reqId);
        $stmt->execute();
      } else {
        $sql = 'UPDATE '.$reqTable.' SET status = ? WHERE id = ?';
        $stmt = $conn->prepare($sql);
        $stmt->bind_param('si', $newStatus, $reqId);
        $stmt->execute();
      }
            header('Location: barangay_liga.php?tab=requests&ok=1');
            exit();
        }
        header('Location: barangay_liga.php?tab=requests&err=badinput');
        exit();
    }
  if (isset($_POST['update_request_details'])) {
    $reqId = isset($_POST['request_id']) ? (int)$_POST['request_id'] : 0;
    $reqType = isset($_POST['request_type']) ? trim($_POST['request_type']) : '';
    $msg = isset($_POST['message']) ? trim($_POST['message']) : '';
    $remarks = isset($_POST['remarks']) ? trim($_POST['remarks']) : null;
    if ($reqId > 0 && $reqType !== '') {
      if ($reqTable === null) { header('Location: barangay_liga.php?tab=requests&err=notable'); exit(); }
      // Update core fields across known schemas
      if ($reqHasRemarks) {
        $sql = 'UPDATE '.$reqTable.' SET request_type=?, message=?, remarks=? WHERE id=?';
        $stmt = $conn->prepare($sql);
        $stmt->bind_param('sssi', $reqType, $msg, $remarks, $reqId);
      } else {
        $sql = 'UPDATE '.$reqTable.' SET request_type=?, message=? WHERE id=?';
        $stmt = $conn->prepare($sql);
        $stmt->bind_param('ssi', $reqType, $msg, $reqId);
      }
      $stmt->execute();
      header('Location: barangay_liga.php?tab=requests&ok=1');
      exit();
    }
    header('Location: barangay_liga.php?tab=requests&err=badinput');
    exit();
  }
  if (isset($_POST['delete_request'])) {
    $reqId = isset($_POST['request_id']) ? (int)$_POST['request_id'] : 0;
    if ($reqId > 0 && $reqTable !== null) {
      $sql = 'DELETE FROM '.$reqTable.' WHERE id=?';
      $stmt = $conn->prepare($sql);
      $stmt->bind_param('i', $reqId);
      $stmt->execute();
      header('Location: barangay_liga.php?tab=requests&ok=1');
      exit();
    }
    header('Location: barangay_liga.php?tab=requests&err=badid');
    exit();
  }
}

$tab = isset($_GET['tab']) ? $_GET['tab'] : 'announcements';
if (!in_array($tab, array('announcements','requests','evacuees'), true)) { $tab = 'announcements'; }

// Filters - announcements
$a_q = isset($_GET['a_q']) ? trim($_GET['a_q']) : '';
$a_brgy = isset($_GET['a_brgy']) ? trim($_GET['a_brgy']) : '';
$a_from = isset($_GET['a_from']) ? trim($_GET['a_from']) : '';
$a_to = isset($_GET['a_to']) ? trim($_GET['a_to']) : '';
$pageA = parse_page_simple('page_a');
$perPageA = 10; $offA = ($pageA-1)*$perPageA;

// Query announcements
$annCount = 0; $annRows = array();
// Build dynamic WHERE for announcements
$sqlWhereA = "WHERE (? = '' OR ra.`$annColBrgy` = ?) AND (? = '' OR ra.`$annColTitle` LIKE CONCAT('%', ?, '%') OR ra.`$annColContent` LIKE CONCAT('%', ?, '%'))"
           . " AND (? = '' OR DATE(ra.`$annColTime`) >= ?) AND (? = '' OR DATE(ra.`$annColTime`) <= ?)";
$stmt = $conn->prepare("SELECT COUNT(*) cnt FROM $annTable ra $sqlWhereA");
$stmt->bind_param('sssssssss', $a_brgy, $a_brgy, $a_q, $a_q, $a_q, $a_from, $a_from, $a_to, $a_to);
$stmt->execute(); $rr = $stmt->get_result(); $annCount = (int)($rr && ($x=$rr->fetch_assoc()) ? $x['cnt'] : 0);

$stmt2 = $conn->prepare("SELECT ra.id, ra.`$annColBrgy` AS barangay, ra.`$annColTitle` AS title, ra.`$annColContent` AS content, ra.`$annColBy` AS created_by, ra.`$annColTime` AS created_at
                          FROM $annTable ra
                          $sqlWhereA
                          ORDER BY ra.`$annColTime` DESC, ra.id DESC
                          LIMIT ? OFFSET ?");
$limA = $perPageA; $offA2 = $offA;
$stmt2->bind_param('sssssssssii', $a_brgy, $a_brgy, $a_q, $a_q, $a_q, $a_from, $a_from, $a_to, $a_to, $limA, $offA2);
$stmt2->execute(); $resListA = $stmt2->get_result();
while ($resListA && ($row = $resListA->fetch_assoc())) { $annRows[] = $row; }
$pagesA = max(1, (int)ceil($annCount/$perPageA)); if ($pageA>$pagesA) { $pageA=$pagesA; $offA=($pageA-1)*$perPageA; }

// Filters - requests
$r_q = isset($_GET['r_q']) ? trim($_GET['r_q']) : '';
$r_brgy = isset($_GET['r_brgy']) ? trim($_GET['r_brgy']) : '';
$r_status = isset($_GET['r_status']) ? trim($_GET['r_status']) : '';
$r_from = isset($_GET['r_from']) ? trim($_GET['r_from']) : '';
$r_to = isset($_GET['r_to']) ? trim($_GET['r_to']) : '';
$pageR = parse_page_simple('page_r');
$perPageR = 10; $offR = ($pageR-1)*$perPageR;

// Query requests
$reqCount = 0; $reqRows = array(); $pagesR = 1;
if ($reqTable === 'barangay_requests') {
  $sqlWhereR = "WHERE (? = '' OR rr.barangay = ?)"
             . " AND (? = '' OR rr.status = ?)"
             . " AND (? = '' OR rr.request_type LIKE CONCAT('%', ?, '%') OR rr.message LIKE CONCAT('%', ?, '%') OR COALESCE(rr.username,'') LIKE CONCAT('%', ?, '%'))"
             . " AND (? = '' OR DATE(rr.submitted_at) >= ?) AND (? = '' OR DATE(rr.submitted_at) <= ?)";
  $stmt = $conn->prepare("SELECT COUNT(*) cnt FROM barangay_requests rr $sqlWhereR");
  $stmt->bind_param('ssssssssssss', $r_brgy, $r_brgy, $r_status, $r_status, $r_q, $r_q, $r_q, $r_q, $r_from, $r_from, $r_to, $r_to);
  $stmt->execute(); $rr = $stmt->get_result(); $reqCount = (int)($rr && ($x=$rr->fetch_assoc()) ? $x['cnt'] : 0);
} else if ($reqTable) {
  $sqlWhereR = "WHERE (? = '' OR r.barangay = ?)"
             . " AND (? = '' OR rr.status = ?)"
             . " AND (? = '' OR rr.request_type LIKE CONCAT('%', ?, '%') OR rr.message LIKE CONCAT('%', ?, '%') OR rr.username LIKE CONCAT('%', ?, '%'))"
             . " AND (? = '' OR DATE(rr.submitted_at) >= ?) AND (? = '' OR DATE(rr.submitted_at) <= ?)";
  $stmt = $conn->prepare("SELECT COUNT(*) cnt FROM ".$reqTable." rr JOIN residents r ON rr.username = r.username $sqlWhereR");
  $stmt->bind_param('ssssssssssss', $r_brgy, $r_brgy, $r_status, $r_status, $r_q, $r_q, $r_q, $r_q, $r_from, $r_from, $r_to, $r_to);
  $stmt->execute(); $rr = $stmt->get_result(); $reqCount = (int)($rr && ($x=$rr->fetch_assoc()) ? $x['cnt'] : 0);
} else { $reqCount = 0; }

if ($reqTable === 'barangay_requests') {
  $selRemarks = $reqHasRemarks ? 'rr.remarks' : "'' AS remarks";
  $stmt2 = $conn->prepare("SELECT rr.id, COALESCE(rr.username,'') AS username, rr.request_type, rr.message, rr.status, rr.submitted_at, ".$selRemarks.",
                                   COALESCE(r.first_name,'') AS first_name, COALESCE(r.last_name,'') AS last_name, rr.barangay AS barangay_name
                             FROM barangay_requests rr
                             LEFT JOIN residents r ON rr.username = r.username
                             $sqlWhereR
                             ORDER BY rr.submitted_at DESC, rr.id DESC
                             LIMIT ? OFFSET ?");
  $limR = $perPageR; $offR2 = $offR;
  $stmt2->bind_param('ssssssssssssii', $r_brgy, $r_brgy, $r_status, $r_status, $r_q, $r_q, $r_q, $r_q, $r_from, $r_from, $r_to, $r_to, $limR, $offR2);
  $stmt2->execute(); $resListR = $stmt2->get_result();
  while ($resListR && ($row = $resListR->fetch_assoc())) { $reqRows[] = $row; }
  $pagesR = max(1, (int)ceil($reqCount/$perPageR)); if ($pageR>$pagesR) { $pageR=$pagesR; $offR=($pageR-1)*$perPageR; }
} else if ($reqTable) {
  $selRemarks = $reqHasRemarks ? 'rr.remarks' : "'' AS remarks";
  $stmt2 = $conn->prepare("SELECT rr.id, rr.username, rr.request_type, rr.message, rr.status, rr.submitted_at, ".$selRemarks.",
                                   r.first_name, r.last_name, r.barangay AS barangay_name
                             FROM ".$reqTable." rr
                             JOIN residents r ON rr.username = r.username
                             $sqlWhereR
                             ORDER BY rr.submitted_at DESC, rr.id DESC
                             LIMIT ? OFFSET ?");
  $limR = $perPageR; $offR2 = $offR;
  $stmt2->bind_param('ssssssssssssii', $r_brgy, $r_brgy, $r_status, $r_status, $r_q, $r_q, $r_q, $r_q, $r_from, $r_from, $r_to, $r_to, $limR, $offR2);
  $stmt2->execute(); $resListR = $stmt2->get_result();
  while ($resListR && ($row = $resListR->fetch_assoc())) { $reqRows[] = $row; }
  $pagesR = max(1, (int)ceil($reqCount/$perPageR)); if ($pageR>$pagesR) { $pageR=$pagesR; $offR=($pageR-1)*$perPageR; }
}

// Ensure evacuee_reports schema exists and set up evacuee tab data
ensure_evacuee_reports_schema($conn);
// Filters - evacuee reports
$e_brgy = isset($_GET['e_brgy']) ? trim($_GET['e_brgy']) : '';
$e_center = isset($_GET['e_center']) ? trim($_GET['e_center']) : '';
$e_from = isset($_GET['e_from']) ? trim($_GET['e_from']) : '';
$e_to = isset($_GET['e_to']) ? trim($_GET['e_to']) : '';
$pageE = parse_page_simple('page_e');
$perPageE = 10; $offE = ($pageE-1)*$perPageE;

// Build dynamic WHERE for evacuee_reports
$evWhere = "WHERE (? = '' OR er.barangay_name = ?)"
         . " AND (? = '' OR er.evacuation_center LIKE CONCAT('%', ?, '%'))"
         . " AND (? = '' OR DATE(er.created_at) >= ?) AND (? = '' OR DATE(er.created_at) <= ?)";
$stEcnt = $conn->prepare("SELECT COUNT(*) cnt FROM evacuee_reports er $evWhere");
$stEcnt->bind_param('ssssssss', $e_brgy, $e_brgy, $e_center, $e_center, $e_from, $e_from, $e_to, $e_to);
$stEcnt->execute(); $rEcnt = $stEcnt->get_result(); $evCount = (int)($rEcnt && ($x=$rEcnt->fetch_assoc()) ? $x['cnt'] : 0);

$stE = $conn->prepare("SELECT er.id, er.created_at, er.barangay_name, er.evacuation_center, er.num_families, er.remarks, er.submitted_by FROM evacuee_reports er $evWhere ORDER BY er.created_at DESC, er.id DESC LIMIT ? OFFSET ?");
$limE = $perPageE; $offE2 = $offE;
$stE->bind_param('ssssssssii', $e_brgy, $e_brgy, $e_center, $e_center, $e_from, $e_from, $e_to, $e_to, $limE, $offE2);
$stE->execute(); $evRowsRes = $stE->get_result(); $evRows = array();
while ($evRowsRes && ($row = $evRowsRes->fetch_assoc())) { $evRows[] = $row; }
$pagesE = max(1, (int)ceil($evCount/$perPageE)); if ($pageE>$pagesE) { $pageE=$pagesE; $offE=($pageE-1)*$perPageE; }

// CSV export (must be before HTML output)
if (isset($_GET['export'])) {
    $export = $_GET['export'];
  if ($export === 'announcements') {
    $sql = "SELECT ra.`$annColTime` AS created_at, ra.`$annColBrgy` AS barangay, ra.`$annColTitle` AS title, ra.`$annColContent` AS content, ra.`$annColBy` AS created_by FROM $annTable ra $sqlWhereA ORDER BY ra.`$annColTime` DESC, ra.id DESC";
    $st = $conn->prepare($sql);
    $st->bind_param('sssssssss', $a_brgy, $a_brgy, $a_q, $a_q, $a_q, $a_from, $a_from, $a_to, $a_to);
    $st->execute(); $resCsv = $st->get_result();
    header('Content-Type: text/csv'); header('Content-Disposition: attachment; filename=barangay_announcements.csv');
    $out = fopen('php://output','w'); fputcsv($out, array('Posted At','Barangay','Title','Message','Posted By'));
    while ($resCsv && ($row = $resCsv->fetch_assoc())) { fputcsv($out, array($row['created_at'],$row['barangay'],$row['title'],$row['content'],$row['created_by'])); }
    fclose($out); exit();
  }
  if ($export === 'requests') {
    if (!$reqTable) { header('Content-Type: text/plain'); echo 'No requests table found'; exit(); }
    // When using canonical table, resident join is optional; username may be null
    if ($reqTable === 'barangay_requests') {
      $selRemarks = $reqHasRemarks ? 'rr.remarks' : "'' AS remarks";
      $sql = "SELECT rr.submitted_at, rr.barangay AS barangay_name, COALESCE(rr.username,'') AS username, COALESCE(r.first_name,'') AS first_name, COALESCE(r.last_name,'') AS last_name, rr.request_type, rr.message, rr.status, ".$selRemarks.
             " FROM ".$reqTable." rr LEFT JOIN residents r ON rr.username = r.username $sqlWhereR ORDER BY rr.submitted_at DESC, rr.id DESC";
      $st = $conn->prepare($sql);
      $st->bind_param('ssssssssssss', $r_brgy, $r_brgy, $r_status, $r_status, $r_q, $r_q, $r_q, $r_q, $r_from, $r_from, $r_to, $r_to);
    } else {
      $selRemarks = $reqHasRemarks ? 'rr.remarks' : "'' AS remarks";
      $sql = "SELECT rr.submitted_at, r.barangay AS barangay_name, rr.username, r.first_name, r.last_name, rr.request_type, rr.message, rr.status, ".$selRemarks.
             " FROM ".$reqTable." rr JOIN residents r ON rr.username = r.username $sqlWhereR ORDER BY rr.submitted_at DESC, rr.id DESC";
      $st = $conn->prepare($sql);
      $st->bind_param('ssssssssssss', $r_brgy, $r_brgy, $r_status, $r_status, $r_q, $r_q, $r_q, $r_q, $r_from, $r_from, $r_to, $r_to);
    }
    $st->execute(); $resCsv = $st->get_result();
    header('Content-Type: text/csv'); header('Content-Disposition: attachment; filename=resident_requests.csv');
    $out = fopen('php://output','w'); fputcsv($out, array('Submitted At','Barangay','Username','First Name','Last Name','Request Type','Message','Status','Remarks'));
    while ($resCsv && ($row = $resCsv->fetch_assoc())) { fputcsv($out, array($row['submitted_at'],$row['barangay_name'],$row['username'],$row['first_name'],$row['last_name'],$row['request_type'],$row['message'],$row['status'], isset($row['remarks'])?$row['remarks']:'')); }
    fclose($out); exit();
  }
  if ($export === 'evacuees') {
    $sql = "SELECT er.created_at, er.barangay_name, er.evacuation_center, er.num_families, er.remarks, er.submitted_by FROM evacuee_reports er $evWhere ORDER BY er.created_at DESC, er.id DESC";
  $st = $conn->prepare($sql);
  $st->bind_param('ssssssss', $e_brgy, $e_brgy, $e_center, $e_center, $e_from, $e_from, $e_to, $e_to);
    $st->execute(); $resCsv = $st->get_result();
    header('Content-Type: text/csv'); header('Content-Disposition: attachment; filename=evacuee_reports.csv');
    $out = fopen('php://output','w'); fputcsv($out, array('Created At','Barangay','Evacuation Center','Num Families','Remarks','Submitted By'));
    while ($resCsv && ($row = $resCsv->fetch_assoc())) { fputcsv($out, array($row['created_at'],$row['barangay_name'],$row['evacuation_center'],$row['num_families'],$row['remarks'],$row['submitted_by'])); }
    fclose($out); exit();
  }
}

// Summary by barangay
$summary = array();
if ($reqTable) {
  if ($reqTable === 'barangay_requests') {
    $q = "SELECT b.barangay_name,
                 COALESCE(a.ann_count,0) AS ann_count,
                 COALESCe(r.pending,0) AS pending_requests,
                 COALESCE(r.total,0)   AS total_requests
          FROM (SELECT DISTINCT barangay_name FROM brgyliga WHERE barangay_name IS NOT NULL AND barangay_name <> '') b
          LEFT JOIN (
            SELECT `$annColBrgy` AS barangay_name, COUNT(*) ann_count FROM $annTable GROUP BY `$annColBrgy`
          ) a ON a.barangay_name COLLATE utf8mb4_unicode_ci = b.barangay_name COLLATE utf8mb4_unicode_ci
          LEFT JOIN (
            SELECT rr.barangay AS barangay_name,
                   SUM(CASE WHEN rr.status = 'Pending' THEN 1 ELSE 0 END) AS pending,
                   COUNT(*) AS total
            FROM barangay_requests rr
            GROUP BY rr.barangay
          ) r ON r.barangay_name COLLATE utf8mb4_unicode_ci = b.barangay_name COLLATE utf8mb4_unicode_ci
          ORDER BY b.barangay_name";
  } else {
    $q = "SELECT b.barangay_name,
                 COALESCE(a.ann_count,0) AS ann_count,
                 COALESCE(r.pending,0) AS pending_requests,
                 COALESCE(r.total,0)   AS total_requests
          FROM (SELECT DISTINCT barangay_name FROM brgyliga WHERE barangay_name IS NOT NULL AND barangay_name <> '') b
          LEFT JOIN (
            SELECT `$annColBrgy` AS barangay_name, COUNT(*) ann_count FROM $annTable GROUP BY `$annColBrgy`
          ) a ON a.barangay_name COLLATE utf8mb4_unicode_ci = b.barangay_name COLLATE utf8mb4_unicode_ci
          LEFT JOIN (
            SELECT r.barangay AS barangay_name,
                   SUM(CASE WHEN rr.status = 'Pending' THEN 1 ELSE 0 END) AS pending,
                   COUNT(*) AS total
            FROM ".$reqTable." rr JOIN residents r ON rr.username = r.username
            GROUP BY r.barangay
          ) r ON r.barangay_name COLLATE utf8mb4_unicode_ci = b.barangay_name COLLATE utf8mb4_unicode_ci
          ORDER BY b.barangay_name";
  }
  $rs = $conn->query($q); if ($rs) { while ($row = $rs->fetch_assoc()) { $summary[] = $row; } }
} else {
  // No requests table; still show announcements per barangay and zeros for requests
  $q = "SELECT b.barangay_name,
               COALESCE(a.ann_count,0) AS ann_count,
               0 AS pending_requests,
               0 AS total_requests
        FROM (SELECT DISTINCT barangay_name FROM brgyliga WHERE barangay_name IS NOT NULL AND barangay_name <> '') b
        LEFT JOIN (
          SELECT `$annColBrgy` AS barangay_name, COUNT(*) ann_count FROM $annTable GROUP BY `$annColBrgy`
        ) a ON a.barangay_name COLLATE utf8mb4_unicode_ci = b.barangay_name COLLATE utf8mb4_unicode_ci
        ORDER BY b.barangay_name";
  $rs = $conn->query($q); if ($rs) { while ($row = $rs->fetch_assoc()) { $summary[] = $row; } }
}

require_once __DIR__ . '/includes/header.php';
?>

<div class="d-flex justify-content-between flex-wrap flex-md-nowrap align-items-center pt-3 pb-2 mb-3 border-bottom">
  <h1 class="h2 text-primary-custom"><i class="fas fa-landmark me-2"></i>Barangay Liga</h1>

</div>

<div class="card mb-3">
  <div class="card-header d-flex justify-content-between align-items-center">
    <strong>Summary by Barangay</strong>
    <div class="text-muted small">Announcements and Requests overview</div>
  </div>
  <div class="table-responsive">
    <table class="table table-sm mb-0">
      <thead class="table-light"><tr><th>Barangay</th><th class="text-end">Announcements</th><th class="text-end">Pending Requests</th><th class="text-end">Total Requests</th></tr></thead>
      <tbody>
        <?php if (empty($summary)) { ?>
          <tr><td colspan="4" class="text-center text-muted">No barangay data</td></tr>
        <?php } else { foreach ($summary as $s) { ?>
          <tr>
            <td><?php echo htmlspecialchars($s['barangay_name']); ?></td>
            <td class="text-end"><span class="badge bg-secondary"><?php echo (int)$s['ann_count']; ?></span></td>
            <td class="text-end"><span class="badge bg-warning text-dark"><?php echo (int)$s['pending_requests']; ?></span></td>
            <td class="text-end"><span class="badge bg-info text-dark"><?php echo (int)$s['total_requests']; ?></span></td>
          </tr>
        <?php } } ?>
      </tbody>
    </table>
  </div>
</div>

<ul class="nav nav-tabs mb-3">
  <li class="nav-item"><a class="nav-link <?php echo ($tab==='announcements')?'active':''; ?>" href="?tab=announcements">Announcements</a></li>
  <li class="nav-item"><a class="nav-link <?php echo ($tab==='requests')?'active':''; ?>" href="?tab=requests">Resident Requests</a></li>
  <li class="nav-item"><a class="nav-link <?php echo ($tab==='evacuees')?'active':''; ?>" href="?tab=evacuees">Evacuee Reports</a></li>
</ul>

<?php if ($tab === 'announcements') { ?>
  <div class="row g-3">
    <div class="col-lg-5">
      <div class="card h-100">
        <div class="card-header"><strong>Post Announcement</strong></div>
        <div class="card-body">
          <form method="POST">
            <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(csrf_token()); ?>">
            <div class="mb-3">
              <label class="form-label">Barangay</label>
              <select name="barangay_name" class="form-select" required>
                <option value="" disabled selected>Select barangay</option>
                <?php foreach ($barangays as $b) { ?>
                  <option value="<?php echo htmlspecialchars($b); ?>"><?php echo htmlspecialchars($b); ?></option>
                <?php } ?>
              </select>
            </div>
            <div class="mb-3">
              <label class="form-label">Title</label>
              <input type="text" class="form-control" name="title" required>
            </div>
            <div class="mb-3">
              <label class="form-label">Message</label>
              <textarea class="form-control" name="message" rows="4" required></textarea>
            </div>
            <button type="submit" name="add_announcement" class="btn btn-primary"><i class="fas fa-plus me-1"></i>Post</button>
          </form>
        </div>
      </div>
    </div>
    <div class="col-lg-7">
      <div class="card">
        <div class="card-header d-flex justify-content-between align-items-center">
          <strong>Announcements</strong>
          <form class="d-flex gap-2" method="GET">
            <input type="hidden" name="tab" value="announcements">
            <select class="form-select form-select-sm" name="a_brgy" style="max-width: 180px;">
              <option value="">All Barangays</option>
              <?php foreach ($barangays as $b) { ?>
                <option value="<?php echo htmlspecialchars($b); ?>" <?php echo ($a_brgy===$b)?'selected':''; ?>><?php echo htmlspecialchars($b); ?></option>
              <?php } ?>
            </select>
            <input class="form-control form-control-sm" name="a_q" placeholder="Search title/message" value="<?php echo htmlspecialchars($a_q); ?>" style="max-width: 220px;">
            <input type="date" class="form-control form-control-sm" name="a_from" value="<?php echo htmlspecialchars($a_from); ?>">
            <input type="date" class="form-control form-control-sm" name="a_to" value="<?php echo htmlspecialchars($a_to); ?>">
            <button class="btn btn-outline-primary btn-sm" type="submit"><i class="fas fa-search"></i></button>
            <?php $qa = $_GET; $qa['tab']='announcements'; $qa['export']='announcements'; unset($qa['page_a']); $exportLink = 'barangay_liga.php?'.http_build_query($qa); ?>
            <a class="btn btn-sm btn-outline-secondary" href="<?php echo $exportLink; ?>"><i class="fas fa-file-csv me-1"></i>Export CSV</a>
          </form>
        </div>
        <div class="table-responsive">
          <table class="table table-hover mb-0">
            <thead class="table-light"><tr><th>Posted</th><th>Barangay</th><th>Title</th><th>Message</th><th class="text-end">Actions</th></tr></thead>
            <tbody>
              <?php if (empty($annRows)) { ?>
                <tr><td colspan="5" class="text-center text-muted p-3">No announcements found</td></tr>
              <?php } else { foreach ($annRows as $row) { ?>
                <tr>
                  <td class="text-nowrap small text-muted"><?php echo htmlspecialchars(isset($row['created_at'])?$row['created_at']:''); ?></td>
                  <td><?php echo htmlspecialchars($row['barangay']); ?></td>
                  <td class="fw-semibold"><?php echo htmlspecialchars($row['title']); ?></td>
                  <td class="text-truncate" style="max-width: 280px;">
                    <?php echo htmlspecialchars($row['content']); ?>
                  </td>
                  <td class="text-end">
                    <button class="btn btn-sm btn-outline-primary" data-bs-toggle="modal" data-bs-target="#editAnn-<?php echo (int)$row['id']; ?>"><i class="fas fa-edit"></i></button>
                    <form method="POST" onsubmit="return confirm('Delete this announcement?');" class="d-inline">
                      <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(csrf_token()); ?>">
                      <input type="hidden" name="announcement_id" value="<?php echo (int)$row['id']; ?>">
                      <button class="btn btn-sm btn-outline-danger" name="delete_announcement"><i class="fas fa-trash"></i></button>
                    </form>
                    <!-- Edit Announcement Modal -->
                    <div class="modal fade" id="editAnn-<?php echo (int)$row['id']; ?>" tabindex="-1" aria-hidden="true">
                      <div class="modal-dialog modal-lg modal-dialog-scrollable">
                        <div class="modal-content">
                          <div class="modal-header">
                            <h5 class="modal-title"><i class="fas fa-edit me-2"></i>Edit Announcement</h5>
                            <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                          </div>
                          <form method="POST">
                            <div class="modal-body">
                              <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(csrf_token()); ?>">
                              <input type="hidden" name="announcement_id" value="<?php echo (int)$row['id']; ?>">
                              <div class="mb-3">
                                <label class="form-label">Barangay</label>
                                <select name="barangay_name" class="form-select" required>
                                  <?php foreach ($barangays as $b) { ?>
                                    <option value="<?php echo htmlspecialchars($b); ?>" <?php echo ($row['barangay']===$b)?'selected':''; ?>><?php echo htmlspecialchars($b); ?></option>
                                  <?php } ?>
                                </select>
                              </div>
                              <div class="mb-3">
                                <label class="form-label">Title</label>
                                <input type="text" class="form-control" name="title" value="<?php echo htmlspecialchars($row['title']); ?>" required>
                              </div>
                              <div class="mb-3">
                                <label class="form-label">Message</label>
                                <textarea class="form-control" name="message" rows="5" required><?php echo htmlspecialchars($row['content']); ?></textarea>
                              </div>
                            </div>
                            <div class="modal-footer">
                              <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Close</button>
                              <button type="submit" class="btn btn-primary" name="update_announcement"><i class="fas fa-save me-1"></i>Save changes</button>
                            </div>
                          </form>
                        </div>
                      </div>
                    </div>
                  </td>
                </tr>
              <?php } } ?>
            </tbody>
          </table>
        </div>
        <?php if ($pagesA > 1) { ?>
        <nav class="mt-2">
          <ul class="pagination pagination-sm mx-2 my-2">
            <?php $q = $_GET; $q['tab']='announcements'; unset($q['page_a']); $base = http_build_query($q); $baseUrl = 'barangay_liga.php?'.$base; ?>
            <?php $prevA = $baseUrl.'&page_a='.max(1,$pageA-1); $prevAClass = ($pageA<=1)?'disabled':''; ?>
            <li class="page-item <?php echo $prevAClass; ?>"><a class="page-link" href="<?php echo htmlspecialchars($prevA); ?>">&laquo;</a></li>
            <?php for ($p=1; $p<=$pagesA; $p++) { $linkA = $baseUrl.'&page_a='.$p; $activeA = ($p===$pageA)?'active':''; ?>
              <li class="page-item <?php echo $activeA; ?>"><a class="page-link" href="<?php echo htmlspecialchars($linkA); ?>"><?php echo $p; ?></a></li>
            <?php } ?>
            <?php $nextA = $baseUrl.'&page_a='.min($pagesA,$pageA+1); $nextAClass = ($pageA>=$pagesA)?'disabled':''; ?>
            <li class="page-item <?php echo $nextAClass; ?>"><a class="page-link" href="<?php echo htmlspecialchars($nextA); ?>">&raquo;</a></li>
          </ul>
        </nav>
        <?php } ?>
      </div>
    </div>
  </div>
<?php } ?>

<?php if ($tab === 'requests') { ?>
  <div class="card">
    <div class="card-header d-flex justify-content-between align-items-center">
      <strong>Resident Requests</strong>
      <form class="d-flex gap-2" method="GET">
        <input type="hidden" name="tab" value="requests">
        <select class="form-select form-select-sm" name="r_brgy" style="max-width: 180px;">
          <option value="">All Barangays</option>
          <?php foreach ($barangays as $b) { ?>
            <option value="<?php echo htmlspecialchars($b); ?>" <?php echo ($r_brgy===$b)?'selected':''; ?>><?php echo htmlspecialchars($b); ?></option>
          <?php } ?>
        </select>
        <select class="form-select form-select-sm" name="r_status" style="max-width: 160px;">
          <?php $statuses = array('', 'Pending', 'In Progress', 'Completed', 'Rejected', 'Cancelled'); ?>
          <?php foreach ($statuses as $s) { ?>
            <option value="<?php echo htmlspecialchars($s); ?>" <?php echo ($r_status===$s)?'selected':''; ?>><?php echo ($s==='')?'All Statuses':htmlspecialchars($s); ?></option>
          <?php } ?>
        </select>
        <input class="form-control form-control-sm" name="r_q" placeholder="Search type/message/username" value="<?php echo htmlspecialchars($r_q); ?>" style="max-width: 280px;">
        <input type="date" class="form-control form-control-sm" name="r_from" value="<?php echo htmlspecialchars($r_from); ?>">
        <input type="date" class="form-control form-control-sm" name="r_to" value="<?php echo htmlspecialchars($r_to); ?>">
        <button class="btn btn-outline-primary btn-sm" type="submit"><i class="fas fa-search"></i></button>
        <?php $qr = $_GET; $qr['tab']='requests'; $qr['export']='requests'; unset($qr['page_r']); $exportLinkR = 'barangay_liga.php?'.http_build_query($qr); ?>
        <a class="btn btn-sm btn-outline-secondary" href="<?php echo $exportLinkR; ?>"><i class="fas fa-file-csv me-1"></i>Export CSV</a>
      </form>
    </div>
    <div class="table-responsive">
      <table class="table table-hover mb-0">
  <thead class="table-light"><tr><th>Submitted</th><th>Resident</th><th>Barangay</th><th>Type</th><th>Message</th><th>Status</th><th>Remarks</th><th class="text-end">Moderate</th></tr></thead>
        <tbody>
          <?php if (empty($reqRows)) { ?>
            <tr><td colspan="8" class="text-center text-muted p-3">No requests found</td></tr>
          <?php } else { foreach ($reqRows as $row) { ?>
            <tr>
              <td class="text-nowrap small text-muted"><?php echo htmlspecialchars(isset($row['submitted_at'])?$row['submitted_at']:''); ?></td>
              <td><?php echo htmlspecialchars(trim((isset($row['first_name'])?$row['first_name']:'').' '.(isset($row['last_name'])?$row['last_name']:''))); ?> (<?php echo htmlspecialchars($row['username']); ?>)</td>
              <td><?php echo htmlspecialchars($row['barangay_name']); ?></td>
              <td class="fw-semibold"><?php echo htmlspecialchars($row['request_type']); ?></td>
              <td class="text-truncate" style="max-width: 340px;"><?php echo htmlspecialchars($row['message']); ?></td>
              <td><span class="badge bg-secondary"><?php echo htmlspecialchars($row['status']); ?></span></td>
              <td class="small text-muted text-truncate" style="max-width: 260px;"><?php echo htmlspecialchars(isset($row['remarks'])?$row['remarks']:''); ?></td>
              <td class="text-end">
                <form method="POST" class="d-inline-flex align-items-start gap-1">
                  <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(csrf_token()); ?>">
                  <input type="hidden" name="request_id" value="<?php echo (int)$row['id']; ?>">
                  <select name="new_status" class="form-select form-select-sm" style="max-width: 150px;">
                    <?php foreach ($statuses as $s) { if ($s==='') continue; ?>
                      <option value="<?php echo htmlspecialchars($s); ?>" <?php echo ($row['status']===$s)?'selected':''; ?>><?php echo htmlspecialchars($s); ?></option>
                    <?php } ?>
                  </select>
                  <input type="text" name="new_remarks" class="form-control form-control-sm" placeholder="Remarks" value="<?php echo htmlspecialchars(isset($row['remarks'])?$row['remarks']:''); ?>" style="max-width: 260px;">
                  <button class="btn btn-sm btn-primary" name="update_request"><i class="fas fa-save"></i></button>
                </form>
                <button class="btn btn-sm btn-outline-primary mt-1" data-bs-toggle="modal" data-bs-target="#editReq-<?php echo (int)$row['id']; ?>"><i class="fas fa-edit"></i></button>
                <form method="POST" class="d-inline" onsubmit="return confirm('Delete this request?');">
                  <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(csrf_token()); ?>">
                  <input type="hidden" name="request_id" value="<?php echo (int)$row['id']; ?>">
                  <button class="btn btn-sm btn-outline-danger mt-1" name="delete_request"><i class="fas fa-trash"></i></button>
                </form>
                <?php if ($reqTable && ($row['status']==='Approved' || $row['status']==='Pending')) { 
                  $pref = array(
                    'new'=>1,
                    'brgy'=>$row['barangay_name'],
                    'qty'=>1,
                    'status'=> ($row['status']==='Pending' ? 'Pending' : 'Distributed')
                  );
                  $link = 'distributions.php?'.http_build_query($pref);
                ?>
                  <a class="btn btn-sm btn-outline-secondary mt-1" href="<?php echo htmlspecialchars($link); ?>" title="Convert to distribution">
                    <i class="fas fa-share-square me-1"></i>Convert
                  </a>
                <?php } ?>

                <!-- Edit Request Modal -->
                <div class="modal fade" id="editReq-<?php echo (int)$row['id']; ?>" tabindex="-1" aria-hidden="true">
                  <div class="modal-dialog modal-lg modal-dialog-scrollable">
                    <div class="modal-content">
                      <div class="modal-header">
                        <h5 class="modal-title"><i class="fas fa-edit me-2"></i>Edit Request</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                      </div>
                      <form method="POST">
                        <div class="modal-body">
                          <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(csrf_token()); ?>">
                          <input type="hidden" name="request_id" value="<?php echo (int)$row['id']; ?>">
                          <div class="mb-3">
                            <label class="form-label">Request Type</label>
                            <input type="text" class="form-control" name="request_type" value="<?php echo htmlspecialchars($row['request_type']); ?>" required>
                          </div>
                          <div class="mb-3">
                            <label class="form-label">Message</label>
                            <textarea class="form-control" name="message" rows="4" required><?php echo htmlspecialchars($row['message']); ?></textarea>
                          </div>
                          <div class="mb-3">
                            <label class="form-label">Remarks (optional)</label>
                            <input type="text" class="form-control" name="remarks" value="<?php echo htmlspecialchars(isset($row['remarks'])?$row['remarks']:''); ?>">
                          </div>
                        </div>
                        <div class="modal-footer">
                          <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Close</button>
                          <button type="submit" class="btn btn-primary" name="update_request_details"><i class="fas fa-save me-1"></i>Save changes</button>
                        </div>
                      </form>
                    </div>
                  </div>
                </div>
              </td>
            </tr>
          <?php } } ?>
        </tbody>
      </table>
    </div>
    <?php if ($pagesR > 1) { ?>
    <nav class="mt-2">
      <ul class="pagination pagination-sm mx-2 my-2">
        <?php $q = $_GET; $q['tab']='requests'; unset($q['page_r']); $base = http_build_query($q); $baseUrl = 'barangay_liga.php?'.$base; ?>
        <?php $prevR = $baseUrl.'&page_r='.max(1,$pageR-1); $prevRClass = ($pageR<=1)?'disabled':''; ?>
        <li class="page-item <?php echo $prevRClass; ?>"><a class="page-link" href="<?php echo htmlspecialchars($prevR); ?>">&laquo;</a></li>
        <?php for ($p=1; $p<=$pagesR; $p++) { $linkR = $baseUrl.'&page_r='.$p; $activeR = ($p===$pageR)?'active':''; ?>
          <li class="page-item <?php echo $activeR; ?>"><a class="page-link" href="<?php echo htmlspecialchars($linkR); ?>"><?php echo $p; ?></a></li>
        <?php } ?>
        <?php $nextR = $baseUrl.'&page_r='.min($pagesR,$pageR+1); $nextRClass = ($pageR>=$pagesR)?'disabled':''; ?>
        <li class="page-item <?php echo $nextRClass; ?>"><a class="page-link" href="<?php echo htmlspecialchars($nextR); ?>">&raquo;</a></li>
      </ul>
    </nav>
    <?php } ?>
  </div>
<?php } ?>

<?php if ($tab === 'evacuees') { ?>
  <div class="card">
    <div class="card-header d-flex justify-content-between align-items-center">
      <strong>Evacuee Reports</strong>
      <form class="d-flex gap-2" method="GET">
        <input type="hidden" name="tab" value="evacuees">
        <select class="form-select form-select-sm" name="e_brgy" style="max-width: 180px;">
          <option value="">All Barangays</option>
          <?php foreach ($barangays as $b) { ?>
            <option value="<?php echo htmlspecialchars($b); ?>" <?php echo ($e_brgy===$b)?'selected':''; ?>><?php echo htmlspecialchars($b); ?></option>
          <?php } ?>
        </select>
        <input class="form-control form-control-sm" name="e_center" placeholder="Search center" value="<?php echo htmlspecialchars($e_center); ?>" style="max-width: 220px;">
        <input type="date" class="form-control form-control-sm" name="e_from" value="<?php echo htmlspecialchars($e_from); ?>">
        <input type="date" class="form-control form-control-sm" name="e_to" value="<?php echo htmlspecialchars($e_to); ?>">
        <button class="btn btn-outline-primary btn-sm" type="submit"><i class="fas fa-search"></i></button>
        <?php $qe = $_GET; $qe['tab']='evacuees'; $qe['export']='evacuees'; unset($qe['page_e']); $exportLinkE = 'barangay_liga.php?'.http_build_query($qe); ?>
        <a class="btn btn-sm btn-outline-secondary" href="<?php echo $exportLinkE; ?>"><i class="fas fa-file-csv me-1"></i>Export CSV</a>
      </form>
    </div>
    <div class="table-responsive">
      <table class="table table-hover mb-0">
        <thead class="table-light"><tr><th>Created</th><th>Barangay</th><th>Evacuation Center</th><th>Families</th><th>Remarks</th><th>Submitted By</th></tr></thead>
        <tbody>
          <?php if (empty($evRows)) { ?>
            <tr><td colspan="6" class="text-center text-muted p-3">No evacuee reports found</td></tr>
          <?php } else { foreach ($evRows as $row) { ?>
            <tr>
              <td class="text-nowrap small text-muted"><?php echo htmlspecialchars(isset($row['created_at'])?$row['created_at']:''); ?></td>
              <td><?php echo htmlspecialchars($row['barangay_name']); ?></td>
              <td class="fw-semibold"><?php echo htmlspecialchars($row['evacuation_center']); ?></td>
              <td><span class="badge bg-secondary"><?php echo (int)$row['num_families']; ?></span></td>
              <td class="text-truncate" style="max-width: 340px;"><?php echo htmlspecialchars($row['remarks']); ?></td>
              <td><?php echo htmlspecialchars($row['submitted_by']); ?></td>
            </tr>
          <?php } } ?>
        </tbody>
      </table>
    </div>
    <?php if ($pagesE > 1) { ?>
    <nav class="mt-2">
      <ul class="pagination pagination-sm mx-2 my-2">
        <?php $q = $_GET; $q['tab']='evacuees'; unset($q['page_e']); $base = http_build_query($q); $baseUrl = 'barangay_liga.php?'.$base; ?>
        <?php $prevE = $baseUrl.'&page_e='.max(1,$pageE-1); $prevEClass = ($pageE<=1)?'disabled':''; ?>
        <li class="page-item <?php echo $prevEClass; ?>"><a class="page-link" href="<?php echo htmlspecialchars($prevE); ?>">&laquo;</a></li>
        <?php for ($p=1; $p<=$pagesE; $p++) { $linkE = $baseUrl.'&page_e='.$p; $activeE = ($p===$pageE)?'active':''; ?>
          <li class="page-item <?php echo $activeE; ?>"><a class="page-link" href="<?php echo htmlspecialchars($linkE); ?>"><?php echo $p; ?></a></li>
        <?php } ?>
        <?php $nextE = $baseUrl.'&page_e='.min($pagesE,$pageE+1); $nextEClass = ($pageE>=$pagesE)?'disabled':''; ?>
        <li class="page-item <?php echo $nextEClass; ?>"><a class="page-link" href="<?php echo htmlspecialchars($nextE); ?>">&raquo;</a></li>
      </ul>
    </nav>
    <?php } ?>
  </div>
<?php } ?>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
