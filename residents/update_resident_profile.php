<?php
include("../dbconnect.php");
require_once __DIR__ . '/../includes/session_user.php';
require_resident();

// Ensure user is logged in
if (!isset($_SESSION['resident_username'])) {
    header("Location: ../Main Page/draco_userLogin.php");
    exit();
}

if ($_SERVER["REQUEST_METHOD"] === "POST" && isset($_POST['update_profile_btn'])) {
    $current_username = $_SESSION['resident_username'];
    $new_username = mysqli_real_escape_string($conn, $_POST['username']);
    $first_name = mysqli_real_escape_string($conn, $_POST['first_name']);
    $middle_name = mysqli_real_escape_string($conn, $_POST['middle_name']);
    $last_name = mysqli_real_escape_string($conn, $_POST['last_name']);
    $contact_number = mysqli_real_escape_string($conn, $_POST['contact_number']);
    $address = mysqli_real_escape_string($conn, $_POST['address']);
    $new_password = $_POST['new_password'];
    $req_residency_type = isset($_POST['residency_type']) ? trim($_POST['residency_type']) : '';
    $age = isset($_POST['age']) ? (int)$_POST['age'] : 0;
    $gender = isset($_POST['gender']) ? trim($_POST['gender']) : '';
    $landlord_name = isset($_POST['landlord_name']) ? mysqli_real_escape_string($conn, $_POST['landlord_name']) : '';
    $requested_purok = isset($_POST['purok_name']) ? trim($_POST['purok_name']) : '';

    // Ensure middle_name column exists (rename legacy middle_initial or create fresh)
    $chkMN = mysqli_query($conn, "SHOW COLUMNS FROM residents LIKE 'middle_name'");
    $chkMI = mysqli_query($conn, "SHOW COLUMNS FROM residents LIKE 'middle_initial'");
    $hasMN = ($chkMN && mysqli_num_rows($chkMN)>0);
    $hasMI = ($chkMI && mysqli_num_rows($chkMI)>0);
    if (!$hasMN) {
        if ($hasMI) {
            @mysqli_query($conn, "ALTER TABLE residents CHANGE middle_initial middle_name VARCHAR(50) NULL AFTER first_name");
        } else {
            @mysqli_query($conn, "ALTER TABLE residents ADD COLUMN middle_name VARCHAR(50) NULL AFTER first_name");
        }
    }
    if ($chkMN) mysqli_free_result($chkMN); if ($chkMI) mysqli_free_result($chkMI);

    // Ensure extended profile columns (age, gender, landlord_name) exist
    $extCols = [
        ['age','INT NULL'],
        ['gender','VARCHAR(20) NULL'],
        ['landlord_name','VARCHAR(150) NULL'],
        ['purok_name','VARCHAR(150) NULL'],
        ['purok_pending_name','VARCHAR(150) NULL'],
        ['purok_pending_requested_at','DATETIME NULL'],
        ['purok_verified','TINYINT(1) NOT NULL DEFAULT 1']
    ];
    foreach ($extCols as [$c,$ddl]) {
        $chk = mysqli_query($conn, "SHOW COLUMNS FROM residents LIKE '$c'");
        if (!$chk || mysqli_num_rows($chk)===0) {
            @mysqli_query($conn, "ALTER TABLE residents ADD COLUMN `$c` $ddl");
        }
        if ($chk) mysqli_free_result($chk);
    }

    // Validate required new fields
    $errors=[];
    if ($first_name==='') $errors[]='First name required';
    if ($middle_name==='') $errors[]='Middle name required';
    if ($last_name==='') $errors[]='Last name required';
    if (strlen($first_name)>50) $errors[]='First name max 50 chars';
    if (strlen($middle_name)>50) $errors[]='Middle name max 50 chars';
    if (strlen($last_name)>50) $errors[]='Last name max 50 chars';
    if ($age<1 || $age>120) $errors[]='Age must be 1-120';
    if ($gender==='' || !in_array($gender,['Male','Female'],true)) $errors[]='Gender must be Male or Female';
    if ($req_residency_type==='Renter' && $landlord_name==='') $errors[]='Landlord name required for renters';
    if ($errors) { echo 'Profile update blocked: '.htmlspecialchars(implode('; ',$errors)); exit(); }

    // Fetch current record for comparison and barangay (detect column safely)
    $cur = null; $barangay_name=''; $cur_res_type='';
    $brgyCol = 'barangay';
    if ($chk = mysqli_query($conn, "SHOW COLUMNS FROM `residents` LIKE 'barangay_name'")) {
        if (mysqli_num_rows($chk) > 0) { $brgyCol = 'barangay_name'; }
        mysqli_free_result($chk);
    }
    $sqlCur = "SELECT username, `".$brgyCol."` AS brgy, residency_type, purok_name, purok_pending_name FROM residents WHERE username=?";
    if ($st = mysqli_prepare($conn, $sqlCur)) {
        mysqli_stmt_bind_param($st,'s',$current_username); mysqli_stmt_execute($st); $rs = mysqli_stmt_get_result($st); $cur = $rs?mysqli_fetch_assoc($rs):null; mysqli_stmt_close($st);
        if ($cur) { $barangay_name = $cur['brgy'] ?? ''; $cur_res_type = $cur['residency_type'] ?? ''; }
    }

    // Build SQL query with or without password update (excluding residency_type; that is handled via request)
    if (!empty($new_password)) {
        $hashed_password = password_hash($new_password, PASSWORD_DEFAULT);
        $sql = "UPDATE residents SET 
                    first_name = ?, 
                    middle_name = ?, 
                    last_name = ?, 
                    username = ?, 
                    contact_number = ?, 
                    address = ?, 
                    age = ?, 
                    gender = ?, 
                    landlord_name = ?, 
                    password = ?, 
                    updated_at = NOW() 
                WHERE username = ?";
        $stmt = mysqli_prepare($conn, $sql);
        // Types: first_name(s) middle_name(s) last_name(s) username(s) contact_number(s) address(s) age(i) gender(s) landlord_name(s) password(s) current_username(s)
        mysqli_stmt_bind_param($stmt, "ssssssissss", $first_name, $middle_name, $last_name, $new_username, $contact_number, $address, $age, $gender, $landlord_name, $hashed_password, $current_username);
    } else {
        $sql = "UPDATE residents SET 
                    first_name = ?, 
                    middle_name = ?, 
                    last_name = ?, 
                    username = ?, 
                    contact_number = ?, 
                    address = ?, 
                    age = ?, 
                    gender = ?, 
                    landlord_name = ?, 
                    updated_at = NOW() 
                WHERE username = ?";
        $stmt = mysqli_prepare($conn, $sql);
        // Types: first_name(s) middle_name(s) last_name(s) username(s) contact_number(s) address(s) age(i) gender(s) landlord_name(s) current_username(s)
        mysqli_stmt_bind_param($stmt, "ssssssisss", $first_name, $middle_name, $last_name, $new_username, $contact_number, $address, $age, $gender, $landlord_name, $current_username);
    }

    // Execute and handle result
    if (mysqli_stmt_execute($stmt)) {
        // Update session username if changed
        $_SESSION['resident_username'] = $new_username;
        // Handle pending purok request (only if differs from current official and non-empty)
        if ($requested_purok !== '') {
            // Validate purok belongs to barangay
            $validPurok = false;
            if ($barangay_name !== '') {
                if ($pv = mysqli_prepare($conn, "SELECT 1 FROM barangay_puroks WHERE barangay_name=? AND purok_name=? LIMIT 1")) {
                    mysqli_stmt_bind_param($pv,'ss',$barangay_name,$requested_purok); mysqli_stmt_execute($pv); $rs = mysqli_stmt_get_result($pv); $validPurok = ($rs && mysqli_fetch_assoc($rs)); mysqli_stmt_close($pv);
                }
            }
            if ($validPurok) {
                // Load current official
                $officialPurok = $cur['purok_name'] ?? '';
                if ($requested_purok !== $officialPurok) {
                    // Ensure columns exist (idempotent)
                    // Official already ensured earlier, now just update pending
                    if ($upPend = mysqli_prepare($conn, "UPDATE residents SET purok_pending_name=?, purok_pending_requested_at=NOW(), purok_verified=0 WHERE username=?")) {
                        mysqli_stmt_bind_param($upPend,'ss',$requested_purok,$current_username); mysqli_stmt_execute($upPend); mysqli_stmt_close($upPend);
                    }
                    // Notify LIGA
                    mysqli_query($conn, "CREATE TABLE IF NOT EXISTS `liga_notifications` (
                      `id` INT AUTO_INCREMENT PRIMARY KEY,
                      `barangay_name` VARCHAR(150) NOT NULL,
                      `username` VARCHAR(100) NULL,
                      `title` VARCHAR(120) NOT NULL,
                      `message` TEXT NOT NULL,
                      `type` VARCHAR(30) NULL,
                      `is_read` TINYINT(1) NOT NULL DEFAULT 0,
                      `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                      INDEX (`barangay_name`), INDEX (`username`), INDEX (`type`), INDEX (`is_read`), INDEX (`created_at`)
                    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
                    if ($insP = mysqli_prepare($conn, "INSERT INTO liga_notifications (barangay_name, username, title, message, type) VALUES (?,?,?,?,?)")) {
                        $ntitle='Purok Change Request';
                        $nmsg=$current_username.' requested change to Purok '.$requested_purok; $ntype='purok_change_request';
                        mysqli_stmt_bind_param($insP,'sssss',$barangay_name,$current_username,$ntitle,$nmsg,$ntype); mysqli_stmt_execute($insP); mysqli_stmt_close($insP);
                    }
                }
            }
        }
        // If residency type changed and valid, create/queue request instead of direct update
        $made_req = false;
        if (in_array($req_residency_type, ['Owner','Renter']) && $req_residency_type !== ($cur_res_type ?: '')) {
            // Ensure table exists
            mysqli_query($conn, "CREATE TABLE IF NOT EXISTS `resident_residency_update_requests` (
                `id` INT AUTO_INCREMENT PRIMARY KEY,
                `username` VARCHAR(100) NOT NULL,
                `barangay_name` VARCHAR(150) NOT NULL,
                `current_type` VARCHAR(20) NULL,
                `requested_type` ENUM('Owner','Renter') NOT NULL,
                `status` ENUM('Pending','Approved','Rejected') NOT NULL DEFAULT 'Pending',
                `remarks` TEXT NULL,
                `reviewed_by` VARCHAR(100) NULL,
                `reviewed_at` DATETIME NULL,
                `submitted_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                INDEX (`username`), INDEX (`barangay_name`), INDEX (`status`), INDEX (`submitted_at`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
            if ($st = mysqli_prepare($conn, "INSERT INTO resident_residency_update_requests (username, barangay_name, current_type, requested_type) VALUES (?,?,?,?)")) {
                mysqli_stmt_bind_param($st,'ssss',$current_username,$barangay_name,$cur_res_type,$req_residency_type);
                mysqli_stmt_execute($st); mysqli_stmt_close($st); $made_req = true;
            }
            // Send a LIGA notification for this barangay
            // Ensure liga_notifications has required columns
            mysqli_query($conn, "CREATE TABLE IF NOT EXISTS `liga_notifications` (
              `id` INT AUTO_INCREMENT PRIMARY KEY,
              `barangay_name` VARCHAR(150) NOT NULL,
              `username` VARCHAR(100) NULL,
              `title` VARCHAR(120) NOT NULL,
              `message` TEXT NOT NULL,
              `type` VARCHAR(30) NULL,
              `is_read` TINYINT(1) NOT NULL DEFAULT 0,
              `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
              INDEX (`barangay_name`), INDEX (`username`), INDEX (`type`), INDEX (`is_read`), INDEX (`created_at`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
            if ($insN = mysqli_prepare($conn, "INSERT INTO liga_notifications (barangay_name, username, title, message, type) VALUES (?,?,?,?,?)")){
                $title = 'Residency Update Request';
                $msg = $current_username.' requested change from '.(($cur_res_type?:'Unspecified')).' to '.$req_residency_type;
                $type = 'residency_update_request';
                mysqli_stmt_bind_param($insN,'sssss',$barangay_name,$current_username,$title,$msg,$type);
                mysqli_stmt_execute($insN); mysqli_stmt_close($insN);
            }
        }

        header("Location: resident_profile.php?success=1".($made_req?'&residencyPending=1':'').($requested_purok? '&purokPending=1':'') );
        exit();
    } else {
        echo "Error updating profile: " . mysqli_error($conn);
    }
} else {
    header("Location: resident_profile.php");
    exit();
}
?>
