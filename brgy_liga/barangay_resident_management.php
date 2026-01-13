<?php
require_once __DIR__.'/includes/session.php';
require_once __DIR__.'/includes/db_utils.php';
include '../dbconnect.php';
include_once '../includes/csrf.php';
include_once '../includes/audit.php';
liga_require_login();

$brgy_user = $_SESSION['brgyliga_username'];

// Fetch barangay name using prepared statement
$barangay_name = '';
if ($stmt = $conn->prepare("SELECT barangay_name FROM brgyliga WHERE username = ?")) {
    $stmt->bind_param('s', $brgy_user);
    $stmt->execute();
    $stmt->bind_result($barangay_name);
    $stmt->fetch();
    $stmt->close();
}

// Fetch available puroks for this barangay (for dropdowns)
$purokOptions = [];
try {
    $tbl = $conn->query("SHOW TABLES LIKE 'barangay_puroks'");
    if ($tbl && $tbl->num_rows > 0) {
        if ($tbl) $tbl->close();
        if ($stp = $conn->prepare("SELECT DISTINCT purok_name FROM barangay_puroks WHERE barangay_name=? ORDER BY purok_name")) {
            $stp->bind_param('s', $barangay_name);
            $stp->execute();
            $r = $stp->get_result();
            while ($row = $r->fetch_assoc()) { $nm = trim((string)$row['purok_name']); if ($nm !== '') $purokOptions[] = $nm; }
            $stp->close();
        }
    } elseif ($tbl) { $tbl->close(); }
} catch (Throwable $e) {}

// Fetch residents from the same barangay
// Detect barangay column in residents table
$residentsBrgyCol = detect_residents_barangay_col($conn);

// Handle add resident (LIGA-scoped)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['add_resident'])) {
    if (!csrf_validate($_POST['csrf_token'] ?? '')) { http_response_code(400); die('Invalid CSRF token'); }
    if (!table_exists_cached($conn, 'residents')) { http_response_code(400); die('Residents table not available'); }

        // Ensure extended columns exist (idempotent)
        $extCols=[
            ['middle_name','VARCHAR(50) NULL AFTER `first_name`'],
            ['age','INT NULL AFTER `residency_type`'],
            ['gender','VARCHAR(20) NULL AFTER `age`'],
            ['landlord_name','VARCHAR(150) NULL AFTER `gender`'],
            ['is_family_head','TINYINT(1) NOT NULL DEFAULT 0 AFTER `family_members`']
        ];
        foreach($extCols as [$c,$ddl]){ $chk=$conn->query("SHOW COLUMNS FROM `residents` LIKE '$c'"); if(!$chk||$chk->num_rows===0){ $conn->query("ALTER TABLE `residents` ADD COLUMN `$c` $ddl"); } if($chk) $chk->close(); }

    $first = trim($_POST['first_name'] ?? '');
        $middle = trim($_POST['middle_name'] ?? '');
    $last = trim($_POST['last_name'] ?? '');
    $usern = trim($_POST['username'] ?? '');
    // Normalize contact: keep digits only
    $contactRaw = trim($_POST['contact_number'] ?? '');
    $contact = preg_replace('/\D+/', '', $contactRaw ?? '');
    $address = trim($_POST['address'] ?? '');
    $evac_status = trim($_POST['evacuation_status'] ?? '');

    if ($first === '' || $last === '' || $usern === '') { $_SESSION['error'] = 'First name, Last name, and Username are required.'; header('Location: barangay_resident_management.php'); exit(); }
    if (!preg_match('/^[A-Za-z0-9_\-.]{3,50}$/', $usern)) { $_SESSION['error'] = 'Username must be 3-50 chars and only letters, numbers, underscore, dash, dot.'; header('Location: barangay_resident_management.php'); exit(); }

    // Validate contact number if provided: must be exactly 11 digits (PH format)
    if ($contact !== '' && !preg_match('/^\d{11}$/', $contact)) {
        $_SESSION['error'] = 'Contact number must be exactly 11 digits (e.g., 09XXXXXXXXX).';
        header('Location: barangay_resident_management.php'); exit();
    }

    // Ensure username not taken
    $exists = false;
    if ($st = $conn->prepare('SELECT 1 FROM residents WHERE username = ? LIMIT 1')) { $st->bind_param('s', $usern); $st->execute(); $st->store_result(); $exists = $st->num_rows > 0; $st->close(); }
    if ($exists) { $_SESSION['error'] = 'Username already exists.'; header('Location: barangay_resident_management.php'); exit(); }

    // Build dynamic insert based on available columns
    $cols = ['first_name','middle_name','last_name','username',"`{$residentsBrgyCol}`"];
    $vals = ['?','?','?','?','?'];
    $types = 'sssss';
    $params = [$first,$middle,$last,$usern,$barangay_name];

    if (column_exists_cached($conn, 'residents', 'contact_number')) { $cols[]='contact_number'; $vals[]='?'; $types.='s'; $params[]=$contact; }
    if (column_exists_cached($conn, 'residents', 'address')) { $cols[]='address'; $vals[]='?'; $types.='s'; $params[]=$address; }
    if (column_exists_cached($conn, 'residents', 'evacuation_status')) {
        $allowedStatuses = ['Not Evacuated','Evacuated','In Progress'];
        if (!in_array($evac_status, $allowedStatuses, true)) { $evac_status = 'Not Evacuated'; }
        $cols[]='evacuation_status'; $vals[]='?'; $types.='s'; $params[]=$evac_status;
    }
    if (column_exists_cached($conn, 'residents', 'residency_type')) {
        $resType = trim($_POST['residency_type'] ?? '');
        if (in_array($resType,['Owner','Renter'],true)) { $cols[]='residency_type'; $vals[]='?'; $types.='s'; $params[]=$resType; }
    }
    if (column_exists_cached($conn,'residents','age')) { $age=(int)($_POST['age']??0); if($age>0&&$age<=120){ $cols[]='age'; $vals[]='?'; $types.='i'; $params[]=$age; } }
    if (column_exists_cached($conn,'residents','gender')) { $gender=trim($_POST['gender']??''); if(in_array($gender,['Male','Female'],true)){ $cols[]='gender'; $vals[]='?'; $types.='s'; $params[]=$gender; } }
    if (column_exists_cached($conn,'residents','landlord_name')) { $landlord=trim($_POST['landlord_name']??''); if(($resType??'')==='Renter' && $landlord!==''){ $cols[]='landlord_name'; $vals[]='?'; $types.='s'; $params[]=$landlord; } }
    if (column_exists_cached($conn,'residents','is_family_head')) { $isHead=isset($_POST['is_family_head'])?1:0; $cols[]='is_family_head'; $vals[]='?'; $types.='i'; $params[]=$isHead; }
    if (column_exists_cached($conn, 'residents', 'created_at')) { $cols[]='created_at'; $vals[]='NOW()'; }

    $sql = 'INSERT INTO residents ('.implode(',', $cols).') VALUES ('.implode(',', $vals).')';
    if ($stmt = $conn->prepare($sql)) {
        // bind only for placeholders (skip NOW())
        $bindTypes = $types;
        $bindValues = [];
        foreach ($params as $i => $p) { $bindValues[] = &$params[$i]; }
        array_unshift($bindValues, $bindTypes);
        if ($bindTypes !== '') { call_user_func_array([$stmt,'bind_param'], $bindValues); }
        if ($stmt->execute()) { audit_log($conn, 'liga_add_resident', 'Username: '.$usern.' | Barangay: '.$barangay_name, 'brgy_liga', $brgy_user); $_SESSION['success'] = 'Resident added.'; }
        else { $_SESSION['error'] = 'Failed to add resident.'; }
        $stmt->close();
    } else { $_SESSION['error'] = 'Insert unavailable (schema mismatch).'; }
    header('Location: barangay_resident_management.php'); exit();
}

// Fetch residents from the same barangay
// Ensure residency_type column exists for display/edits
try {
  $chk = $conn->query("SHOW COLUMNS FROM `residents` LIKE 'residency_type'");
  if (!$chk || $chk->num_rows===0) { $conn->query("ALTER TABLE `residents` ADD COLUMN `residency_type` ENUM('Owner','Renter') NULL AFTER `special_needs`"); }
  if ($chk) $chk->close();
} catch (Throwable $e) {}

// Handle edit resident (LIGA-scoped)
// Approve or reject pending purok change
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['purok_action'])) {
    if (!csrf_validate($_POST['csrf_token'] ?? '')) { http_response_code(400); die('Invalid CSRF token'); }
    $rid=(int)($_POST['id']??0); $action=$_POST['purok_action'];
    // Fetch resident row
    $row=null; if($st=$conn->prepare("SELECT id, username, purok_pending_name, purok_name FROM residents WHERE id=? AND `{$residentsBrgyCol}`=? LIMIT 1")){
        $st->bind_param('is',$rid,$barangay_name); $st->execute(); $r=$st->get_result()->fetch_assoc(); $st->close(); $row=$r; }
    if(!$row || !$row['purok_pending_name']){ $_SESSION['error']='No pending purok for resident.'; header('Location: barangay_resident_management.php'); exit(); }
    if($action==='approve'){
        // ensure columns
        $c=$conn->query("SHOW COLUMNS FROM residents LIKE 'purok_verified'"); if(!$c||$c->num_rows===0){ $conn->query("ALTER TABLE residents ADD COLUMN purok_verified TINYINT(1) NOT NULL DEFAULT 1"); } if($c) $c->close();
        $pending = $row['purok_pending_name'];
        $conn->query("UPDATE residents SET purok_name='".$conn->real_escape_string($pending)."', purok_pending_name=NULL, purok_verified=1 WHERE id=".$rid);
        audit_log($conn,'liga_approve_purok','Approved purok change for '.$row['username'].' -> '.$pending,'brgy_liga',$brgy_user);
        // Notification mark read or new processed notification
        mysqli_query($conn, "INSERT INTO liga_notifications (barangay_name, username, title, message, type) VALUES ('".$conn->real_escape_string($barangay_name)."','".$conn->real_escape_string($row['username'])."','Purok Change Approved','Purok updated to " . $conn->real_escape_string($pending) . "','purok_change_processed')");
        $_SESSION['success']='Purok change approved.';
    } elseif($action==='reject'){
        $conn->query("UPDATE residents SET purok_pending_name=NULL, purok_verified=1 WHERE id=".$rid);
        audit_log($conn,'liga_reject_purok','Rejected purok change for '.$row['username'],'brgy_liga',$brgy_user);
        mysqli_query($conn, "INSERT INTO liga_notifications (barangay_name, username, title, message, type) VALUES ('".$conn->real_escape_string($barangay_name)."','".$conn->real_escape_string($row['username'])."','Purok Change Rejected','Requested purok not confirmed','purok_change_processed')");
        $_SESSION['success']='Purok change rejected.';
    }
    header('Location: barangay_resident_management.php'); exit();
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['update_resident'])) {
    if (!csrf_validate($_POST['csrf_token'] ?? '')) { http_response_code(400); die('Invalid CSRF token'); }
    $rid = (int)($_POST['id'] ?? 0);
    $first = trim($_POST['first_name'] ?? '');
    $middle = trim($_POST['middle_name'] ?? '');
    $last = trim($_POST['last_name'] ?? '');
    $contactRaw = trim($_POST['contact_number'] ?? '');
    $contact = preg_replace('/\D+/', '', $contactRaw ?? '');
    $address = trim($_POST['address'] ?? '');
    $evac_status = trim($_POST['evacuation_status'] ?? '');
    $res_type = trim($_POST['residency_type'] ?? '');
    $newPurok = trim($_POST['purok_name'] ?? '');

    // Verify row belongs to this barangay
    $ok=false; $username_row='';
    if ($st=$conn->prepare("SELECT username, purok_name FROM residents WHERE id=? AND `{$residentsBrgyCol}`=?")){
        $st->bind_param('is',$rid,$barangay_name); $st->execute(); $st->bind_result($username_row, $currentOfficialPurok); $ok=$st->fetch(); $st->close();
    }
    if (!$ok) { $_SESSION['error']='Resident not found for your barangay.'; header('Location: barangay_resident_management.php'); exit(); }

    $sets=[]; $types=''; $vals=[];
    if ($first!==''){ $sets[]='first_name=?'; $types.='s'; $vals[]=&$first; }
    if ($middle!==''){ $sets[]='middle_name=?'; $types.='s'; $vals[]=&$middle; }
    if ($last!==''){ $sets[]='last_name=?'; $types.='s'; $vals[]=&$last; }
    $sets[]='contact_number=?'; $types.='s'; $vals[]=&$contact;
    $sets[]='address=?'; $types.='s'; $vals[]=&$address;
    if (column_exists_cached($conn,'residents','evacuation_status')){
        $allowedStatuses=['Not Evacuated','Evacuated','In Progress']; if (!in_array($evac_status,$allowedStatuses,true)) $evac_status='Not Evacuated';
        $sets[]='evacuation_status=?'; $types.='s'; $vals[]=&$evac_status;
    }
    if (in_array($res_type,['Owner','Renter'], true)) { $sets[]='residency_type=?'; $types.='s'; $vals[]=&$res_type; }
    // Optional extended fields
    if (column_exists_cached($conn,'residents','age')) { $age=(int)($_POST['age']??0); if($age>0&&$age<=120){ $sets[]='age=?'; $types.='i'; $vals[]=&$age; } }
    if (column_exists_cached($conn,'residents','gender')) { $gender=trim($_POST['gender']??''); if(in_array($gender,['Male','Female'],true)){ $sets[]='gender=?'; $types.='s'; $vals[]=&$gender; } }
    if (column_exists_cached($conn,'residents','landlord_name')) { $landlord=trim($_POST['landlord_name']??''); if($res_type==='Renter'){ $sets[]='landlord_name=?'; $types.='s'; $vals[]=&$landlord; } }
    if (column_exists_cached($conn,'residents','is_family_head')) { $isHead=isset($_POST['is_family_head'])?1:0; $sets[]='is_family_head=?'; $types.='i'; $vals[]=&$isHead; }

    // Handle official purok assignment by LIGA
    $changeOfficial = false;
    if (column_exists_cached($conn,'residents','purok_name')) {
        if ($newPurok !== '') {
            // Validate purok exists in barangay
            $existsPurok=false;
            if ($stp=$conn->prepare("SELECT 1 FROM barangay_puroks WHERE barangay_name=? AND purok_name=? LIMIT 1")) {
                $stp->bind_param('ss',$barangay_name,$newPurok); $stp->execute(); $stp->store_result(); $existsPurok=$stp->num_rows>0; $stp->close();
            }
            if ($existsPurok) {
                $sets[]='purok_name=?'; $types.='s'; $vals[]=&$newPurok; $changeOfficial=true;
            }
        } else {
            // Clearing official purok
            $sets[]='purok_name=NULL'; $changeOfficial=true;
        }
    }
    if ($changeOfficial) {
        // ensure verification column
        try { $c=$conn->query("SHOW COLUMNS FROM residents LIKE 'purok_verified'"); if(!$c||$c->num_rows===0){ $conn->query("ALTER TABLE residents ADD COLUMN purok_verified TINYINT(1) NOT NULL DEFAULT 1"); } if($c) $c->close(); } catch (Throwable $e) {}
        $sets[]='purok_verified=1';
        // Clear any pending request if official is set/changed
        if (column_exists_cached($conn,'residents','purok_pending_name')) { $sets[]='purok_pending_name=NULL'; }
    }

    if ($sets){
        $sql='UPDATE residents SET '.implode(',',$sets).' WHERE id=?';
        $types.='i'; $vals[]=&$rid;
        if ($st=$conn->prepare($sql)){
            array_unshift($vals,$types);
            call_user_func_array([$st,'bind_param'],$vals);
            if ($st->execute()){
                audit_log($conn,'liga_update_resident','Updated '.$username_row.' ('.$barangay_name.')','brgy_liga',$brgy_user);
                $_SESSION['success']='Resident updated.';
            } else { $_SESSION['error']='Update failed.'; }
            $st->close();
        }
    }
    header('Location: barangay_resident_management.php'); exit();
}

// Toggle family head delegation
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['toggle_head'])) {
    if (!csrf_validate($_POST['csrf_token'] ?? '')) { http_response_code(400); die('Invalid CSRF token'); }
    $rid=(int)($_POST['id']??0);
    // Verify resident in barangay
    if ($st=$conn->prepare("SELECT id FROM residents WHERE id=? AND `{$residentsBrgyCol}`=?")){
        $st->bind_param('is',$rid,$barangay_name); $st->execute(); $ok=$st->get_result()->fetch_assoc(); $st->close();
        if($ok){
            // Ensure column exists
            $c=$conn->query("SHOW COLUMNS FROM residents LIKE 'is_family_head'"); if(!$c||$c->num_rows===0){ $conn->query("ALTER TABLE residents ADD COLUMN is_family_head TINYINT(1) NOT NULL DEFAULT 0"); } if($c) $c->close();
            $conn->query("UPDATE residents SET is_family_head = IF(is_family_head=1,0,1) WHERE id=".$rid);
            audit_log($conn,'liga_toggle_family_head','Resident ID '.$rid.' toggled head status','brgy_liga',$brgy_user);
            $_SESSION['success']='Family head status updated.';
        } else { $_SESSION['error']='Resident not found for toggle.'; }
    }
    header('Location: barangay_resident_management.php'); exit();
}
$residents=[];
// Ensure extended columns for listing
try {
    $needCols = array(
        array('middle_name','VARCHAR(50) NULL AFTER `first_name`'),
        array('age','INT NULL AFTER `residency_type`'),
        array('gender','VARCHAR(20) NULL AFTER `age`'),
        array('landlord_name','VARCHAR(150) NULL AFTER `gender`'),
        array('is_family_head','TINYINT(1) NOT NULL DEFAULT 0 AFTER `family_members`')
    );
    foreach($needCols as $colDef){
        $c = $colDef[0];
        $ddl = $colDef[1];
        $chk = $conn->query("SHOW COLUMNS FROM `residents` LIKE '$c'");
        if(!$chk||$chk->num_rows===0){ $conn->query("ALTER TABLE `residents` ADD COLUMN `$c` $ddl"); }
        if($chk) $chk->close();
    }
} catch (Throwable $e) {}
$sql = "SELECT id, first_name, middle_name, last_name, age, gender, landlord_name, is_family_head, username, evacuation_status, assigned_evacuation_center, contact_number, address, residency_type, purok_name, purok_pending_name, purok_verified FROM residents WHERE `{$residentsBrgyCol}` = ? ORDER BY last_name ASC";
if ($stmt = $conn->prepare($sql)) {
    $stmt->bind_param('s', $barangay_name);
    $stmt->execute();
    $result = $stmt->get_result();
    while ($row = $result->fetch_assoc()) { $residents[] = $row; }
    $stmt->close();
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
        <meta charset="UTF-8">
        <title>Manage Residents - Barangay LIGA</title>
        <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet" />
        <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css" rel="stylesheet" />
        <link href="../assets/css/app.css" rel="stylesheet" />
        <style>
            body {
                background: linear-gradient(120deg, #e0e7ff 0%, #f8fafc 100%);
                min-height: 100vh;
            }
            .navbar-gradient {
                background: linear-gradient(90deg, #4f46e5 0%, #764ba2 100%) !important;
            }
            .resident-card {
                box-shadow: 0 4px 24px rgba(102,126,234,0.08), 0 1.5px 6px rgba(118,75,162,0.06);
                border-radius: 18px;
                border: none;
                background: #fff;
            }
            .resident-table th {
                background: #eef2ff;
                color: #4f46e5;
                font-weight: 600;
                border-top: none;
            }
            .resident-table td {
                vertical-align: middle;
            }
            .resident-table tr:hover {
                background: #f3f4f6;
            }
            .resident-header {
                background: linear-gradient(90deg, #667eea 0%, #764ba2 100%);
                color: #fff;
                border-radius: 18px 18px 0 0;
                padding: 1rem 1.5rem;
                margin-bottom: 0;
            }
        </style>
        </head>
<body>
<nav class="navbar navbar-expand-lg navbar-dark navbar-gradient shadow-sm">
    <div class="container-fluid">
        <a class="navbar-brand fw-bold" href="#" style="font-size:1.5rem; letter-spacing:1px; color:#fff; text-shadow:0 2px 8px rgba(102,126,234,0.18);">
            <i class="fa fa-users me-2"></i>Barangay LIGA
        </a>
        <button class="navbar-toggler" type="button" data-bs-toggle="collapse" data-bs-target="#ligaRMNav" aria-controls="ligaRMNav" aria-expanded="false" aria-label="Toggle navigation">
            <span class="navbar-toggler-icon"></span>
        </button>
        <div class="collapse navbar-collapse" id="ligaRMNav">
            <div class="ms-auto d-flex gap-2 align-items-center mt-3 mt-lg-0">
                <span class="text-white-50 small"><?= htmlspecialchars($brgy_user); ?></span>
                <a href="logout.php" class="btn btn-outline-light btn-sm">Logout</a>
            </div>
        </div>
    </div>
</nav>

<div class="container my-4">
    <div class="row mb-3">
        <div class="col-lg-8 d-flex align-items-center gap-2 flex-wrap">
            <a href="dashboard.php" class="btn btn-outline-secondary"><i class="fa fa-arrow-left me-1"></i>Back to Dashboard</a>
            <?php $pendingPurokCount=0; foreach($residents as $rp){ if(!empty($rp['purok_pending_name'])) $pendingPurokCount++; } ?>
            <h3 class="mb-0 fw-bold text-primary"><i class="fa fa-users me-2"></i>Resident List — <?= htmlspecialchars($barangay_name) ?>
                <?php if($pendingPurokCount>0): ?><span class="badge bg-warning text-dark ms-2">Pending Purok: <?= (int)$pendingPurokCount ?></span><?php endif; ?>
            </h3>
        </div>
        <div class="col-lg-4 d-flex justify-content-lg-end align-items-center gap-2 mt-3 mt-lg-0">
            <button class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#addResidentModal"><i class="fa fa-user-plus me-1"></i>Add Resident</button>
        </div>
    </div>

    <div class="resident-card card mb-4">
        <div class="resident-header d-flex justify-content-between align-items-center">
            <h5 class="mb-0"><i class="fa fa-users me-2"></i>Resident List</h5>
            <span class="badge bg-info text-dark">Total: <?= count($residents) ?></span>
        </div>
        <div class="card-body p-0">
            <div class="table-responsive">
                <table class="resident-table table table-hover align-middle text-center mb-0">
                    <thead>
                        <tr>
                            <th>#</th>
                            <th>Name</th>
                            <th>Age</th>
                            <th>Gender</th>
                            <th>Residency</th>
                            <th>Landlord</th>
                            <th>Family Head</th>
                            <th>Evac Status</th>
                            <th>Evac Center</th>
                            <th>Contact</th>
                            <th>Address</th>
                            <th>Purok</th>
                            <th>Purok Pending</th>
                            <th>Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php if (count($residents) > 0): ?>
                        <?php $count = 1; foreach ($residents as $res): ?>
                            <tr>
                                <td><?= $count++ ?></td>
                                <td><?php $mn=trim($res['middle_name']??''); echo htmlspecialchars($res['last_name'].', '.$res['first_name'].($mn!==''?' '.$mn:'')); ?></td>
                                <td><?= htmlspecialchars($res['age'] ?? '') ?></td>
                                <td><?= htmlspecialchars($res['gender'] ?? '') ?></td>
                                <td><span class="badge bg-secondary"><?= htmlspecialchars($res['residency_type'] ?? '') ?></span></td>
                                <td><?= ($res['residency_type']??'')==='Renter' ? htmlspecialchars($res['landlord_name']??'') : '-' ?></td>
                                <td>
                                    <?php if(($res['is_family_head']??0)==1): ?>
                                        <span class="badge bg-success">Head</span>
                                    <?php else: ?>
                                        <form method="POST" class="d-inline">
                                            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrf_token()) ?>" />
                                            <input type="hidden" name="toggle_head" value="1" />
                                            <input type="hidden" name="id" value="<?= (int)$res['id'] ?>" />
                                            <button class="btn btn-sm btn-outline-success" type="submit">Set Head</button>
                                        </form>
                                    <?php endif; ?>
                                </td>
                                <td><span class="badge bg-<?= ($res['evacuation_status']==='Evacuated') ? 'warning' : 'light' ?> text-dark"><?= htmlspecialchars($res['evacuation_status']) ?></span></td>
                                <td><?= htmlspecialchars($res['assigned_evacuation_center']) ?></td>
                                <td><?= htmlspecialchars($res['contact_number']) ?></td>
                                <td><?= htmlspecialchars($res['address']) ?></td>
                                <td><?= htmlspecialchars($res['purok_name']??'') ?><?php if(($res['purok_verified']??1)==0): ?><span class="badge bg-warning text-dark ms-1">Unconfirmed</span><?php endif; ?></td>
                                <td>
                                    <?php if(!empty($res['purok_pending_name'])): ?>
                                        <div class="small fw-semibold"><?= htmlspecialchars($res['purok_pending_name']) ?></div>
                                        <form method="POST" class="d-flex gap-1 mt-1">
                                            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrf_token()) ?>" />
                                            <input type="hidden" name="id" value="<?= (int)$res['id'] ?>" />
                                            <button class="btn btn-sm btn-success" name="purok_action" value="approve" title="Approve"><i class="fa fa-check"></i></button>
                                            <button class="btn btn-sm btn-outline-danger" name="purok_action" value="reject" title="Reject"><i class="fa fa-xmark"></i></button>
                                        </form>
                                    <?php else: ?>
                                        <span class="text-muted small">None</span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <button class="btn btn-sm btn-outline-primary" data-bs-toggle="modal" data-bs-target="#editResidentModal<?= (int)$res['id'] ?>"><i class="fa fa-edit"></i></button>
                                </td>
                            </tr>
                            <!-- Edit Modal for Resident -->
                            <div class="modal fade" id="editResidentModal<?= (int)$res['id'] ?>" tabindex="-1" aria-hidden="true">
                                <div class="modal-dialog">
                                    <div class="modal-content">
                                        <form method="POST">
                                            <div class="modal-header">
                                                <h5 class="modal-title">Edit Resident — <?= htmlspecialchars($res['username']) ?></h5>
                                                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                                            </div>
                                            <div class="modal-body">
                                                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrf_token()) ?>">
                                                <input type="hidden" name="id" value="<?= (int)$res['id'] ?>">
                                                <div class="row g-3">
                                                    <div class="col-md-4">
                                                        <label class="form-label">First Name</label>
                                                        <input class="form-control" name="first_name" maxlength="50" value="<?= htmlspecialchars($res['first_name']) ?>">
                                                    </div>
                                                    <div class="col-md-4">
                                                        <label class="form-label">Middle Name</label>
                                                        <input class="form-control" name="middle_name" maxlength="50" value="<?= htmlspecialchars($res['middle_name']??'') ?>">
                                                    </div>
                                                    <div class="col-md-4">
                                                        <label class="form-label">Last Name</label>
                                                        <input class="form-control" name="last_name" maxlength="50" value="<?= htmlspecialchars($res['last_name']) ?>">
                                                    </div>
                                                    <div class="col-md-6">
                                                        <label class="form-label">Contact Number</label>
                                                        <input class="form-control" name="contact_number" value="<?= htmlspecialchars($res['contact_number']) ?>" maxlength="11" inputmode="numeric" oninput="this.value=this.value.replace(/[^0-9]/g,'').slice(0,11)">
                                                    </div>
                                                    <div class="col-md-6">
                                                        <label class="form-label">Age</label>
                                                        <input type="number" min="1" max="120" class="form-control" name="age" value="<?= htmlspecialchars($res['age']??'') ?>">
                                                    </div>
                                                    <div class="col-md-6">
                                                        <label class="form-label">Evacuation Status</label>
                                                        <select name="evacuation_status" class="form-select">
                                                            <?php $es = $res['evacuation_status']; ?>
                                                            <option value="Not Evacuated" <?= $es==='Not Evacuated'?'selected':''; ?>>Not Evacuated</option>
                                                            <option value="Evacuated" <?= $es==='Evacuated'?'selected':''; ?>>Evacuated</option>
                                                            <option value="In Progress" <?= $es==='In Progress'?'selected':''; ?>>In Progress</option>
                                                        </select>
                                                    </div>
                                                    <div class="col-12">
                                                        <label class="form-label">Address</label>
                                                        <input class="form-control" name="address" value="<?= htmlspecialchars($res['address']) ?>">
                                                    </div>
                                                    <div class="col-md-6">
                                                        <label class="form-label">Residency Type</label>
                                                        <?php $rt = $res['residency_type'] ?? ''; ?>
                                                        <select name="residency_type" class="form-select">
                                                            <option value="" <?= $rt===''?'selected':''; ?>>Unspecified</option>
                                                            <option value="Owner" <?= $rt==='Owner'?'selected':''; ?>>Owner</option>
                                                            <option value="Renter" <?= $rt==='Renter'?'selected':''; ?>>Renter</option>
                                                        </select>
                                                    </div>
                                                    <div class="col-md-6">
                                                        <label class="form-label">Gender</label>
                                                        <?php $gsel=$res['gender']??''; ?>
                                                        <select name="gender" class="form-select">
                                                            <option value="" <?= $gsel===''?'selected':''; ?>>Unspecified</option>
                                                            <option value="Male" <?= $gsel==='Male'?'selected':''; ?>>Male</option>
                                                            <option value="Female" <?= $gsel==='Female'?'selected':''; ?>>Female</option>
                                                        </select>
                                                    </div>
                                                    <div class="col-md-6">
                                                        <label class="form-label">Official Purok</label>
                                                        <select name="purok_name" class="form-select">
                                                            <option value="">None</option>
                                                            <?php foreach($purokOptions as $po): ?>
                                                                <option value="<?= htmlspecialchars($po) ?>" <?= ($res['purok_name']??'')===$po?'selected':''; ?>><?= htmlspecialchars($po) ?></option>
                                                            <?php endforeach; ?>
                                                        </select>
                                                        <div class="form-text">Assign or change official purok. Pending requests will be cleared.</div>
                                                    </div>
                                                    <div class="col-md-6">
                                                        <label class="form-label">Landlord Name (Renter)</label>
                                                        <input class="form-control" name="landlord_name" value="<?= htmlspecialchars($res['landlord_name']??'') ?>" placeholder="Landlord full name">
                                                    </div>
                                                    <div class="col-md-6 d-flex align-items-center">
                                                        <div class="form-check mt-3">
                                                            <input class="form-check-input" type="checkbox" name="is_family_head" id="fh<?= (int)$res['id'] ?>" <?= ($res['is_family_head']??0)?'checked':''; ?>>
                                                            <label class="form-check-label" for="fh<?= (int)$res['id'] ?>">Family Head</label>
                                                        </div>
                                                    </div>
                                                </div>
                                            </div>
                                            <div class="modal-footer">
                                                <button class="btn btn-secondary" data-bs-dismiss="modal" type="button">Cancel</button>
                                                <button class="btn btn-primary" name="update_resident" value="1" type="submit">Save Changes</button>
                                            </div>
                                        </form>
                                    </div>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    <?php else: ?>
                        <tr>
                            <td colspan="14" class="text-muted">No residents found in your barangay.</td>
                        </tr>
                    <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>

<!-- Add Resident Modal -->
<div class="modal fade" id="addResidentModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <form method="POST">
                <div class="modal-header">
                    <h5 class="modal-title">Add Resident</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrf_token()) ?>">
                        <div class="row g-3">
                                <div class="col-md-6">
                                        <label class="form-label">First Name</label>
                                        <input type="text" name="first_name" class="form-control" required>
                                </div>
                                <div class="col-md-6">
                                        <label class="form-label">Last Name</label>
                                        <input type="text" name="last_name" class="form-control" required>
                                </div>
                                <div class="col-12">
                                        <label class="form-label">Username</label>
                                        <input type="text" name="username" class="form-control" required placeholder="e.g., jdoe">
                                        <div class="form-text">Letters, numbers, underscore, dash, or dot. 3-50 chars.</div>
                                </div>
                                <div class="col-md-6">
                                        <label class="form-label">Contact Number</label>
                                <input type="tel" name="contact_number" class="form-control" maxlength="11" inputmode="numeric" pattern="^\\d{11}$" placeholder="09XXXXXXXXX" oninput="this.value=this.value.replace(/[^0-9]/g,'').slice(0,11)">
                                <div class="form-text">11-digit PH mobile number (e.g., 09XXXXXXXXX). Optional.</div>
                                </div>
                                <div class="col-md-6">
                                        <label class="form-label">Address</label>
                                        <input type="text" name="address" class="form-control">
                                </div>
                            <div class="col-md-6">
                                <label class="form-label">Evacuation Status</label>
                                <select name="evacuation_status" class="form-select">
                                    <option value="Not Evacuated" selected>Not Evacuated</option>
                                    <option value="Evacuated">Evacuated</option>
                                    <option value="In Progress">In Progress</option>
                                </select>
                                <div class="form-text">If unsupported by schema, this will be ignored.</div>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label">Residency Type</label>
                                <select name="residency_type" class="form-select">
                                    <option value="">Unspecified</option>
                                    <option value="Owner">Owner</option>
                                    <option value="Renter">Renter</option>
                                </select>
                            </div>
                        </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" name="add_resident" value="1" class="btn btn-primary">Add</button>
                </div>
            </form>
        </div>
    </div>
 </div>
</body>
</html>
