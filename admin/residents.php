<?php
require_once __DIR__ . '/session.php';
admin_require_login();
require_once __DIR__ . '/../dbconnect.php';
// Ensure residents has residency_type column for moderation
try {
  $col = $conn->query("SHOW COLUMNS FROM `residents` LIKE 'residency_type'");
  if (!$col || $col->num_rows===0) { $conn->query("ALTER TABLE `residents` ADD COLUMN `residency_type` ENUM('Owner','Renter') NULL AFTER `special_needs`"); }
  if ($col) $col->close();
  // Ensure new extended columns
  // Rename middle_initial -> middle_name if legacy column exists
  $hasMiddleName = $conn->query("SHOW COLUMNS FROM `residents` LIKE 'middle_name'");
  $hasMiddleInitial = $conn->query("SHOW COLUMNS FROM `residents` LIKE 'middle_initial'");
  $needRename = ($hasMiddleName && $hasMiddleName->num_rows===0 && $hasMiddleInitial && $hasMiddleInitial->num_rows>0);
  if ($needRename) { try { $conn->query("ALTER TABLE `residents` CHANGE `middle_initial` `middle_name` VARCHAR(50) NULL"); } catch (Throwable $e) { /* ignore */ } }
  if ($hasMiddleName) $hasMiddleName->close(); if ($hasMiddleInitial) $hasMiddleInitial->close();
  $extCols=[
    ['middle_name','VARCHAR(50) NULL AFTER `first_name`'],
    ['age','INT NULL AFTER `residency_type`'],
    ['gender','VARCHAR(20) NULL AFTER `age`'],
    ['landlord_name','VARCHAR(150) NULL AFTER `gender`'],
    ['is_family_head','TINYINT(1) NOT NULL DEFAULT 0 AFTER `landlord_name`']
  ];
  foreach($extCols as [$c,$ddl]){ $chk=$conn->query("SHOW COLUMNS FROM `residents` LIKE '$c'"); if(!$chk||$chk->num_rows===0){ $conn->query("ALTER TABLE `residents` ADD COLUMN `$c` $ddl"); } if($chk) $chk->close(); }
} catch (Throwable $e) { /* ignore add column errors */ }

// Flash helpers
function set_flash_r($t,$m){ $_SESSION['flash_res']=['t'=>$t,'m'=>$m]; }
function get_flash_r(){ $f=$_SESSION['flash_res']??null; unset($_SESSION['flash_res']); return $f; }

// Helpers
function digits_only($s){ return preg_replace('/\D+/', '', $s ?? ''); }

// POST (PRG)
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_validate($_POST['csrf_token'] ?? '')) { set_flash_r('danger','Security check failed'); header('Location: residents.php'); exit; }
    $act = $_POST['action'] ?? '';
    try {
        if ($act === 'save') {
            $id = (int)($_POST['id'] ?? 0);
            $first = trim($_POST['first_name'] ?? '');
            $middle_name = trim($_POST['middle_name'] ?? '');
            $last = trim($_POST['last_name'] ?? '');
            $username = trim($_POST['username'] ?? '');
            $password = $_POST['password'] ?? '';
            $contact = digits_only($_POST['contact_number'] ?? '');
            $address = trim($_POST['address'] ?? '');
            $barangay = trim($_POST['barangay'] ?? '');
            $fam = max(1, (int)($_POST['family_members'] ?? 1));
            $needs = trim($_POST['special_needs'] ?? '');
            $status = trim($_POST['status'] ?? 'Active');
            $residency_type = $_POST['residency_type'] ?? '';
            $age = (int)($_POST['age'] ?? 0);
            $gender = trim($_POST['gender'] ?? '');
            $landlord_name = trim($_POST['landlord_name'] ?? '');

            $errors = [];
            if ($first==='') $errors[]='First name is required';
            if ($last==='') $errors[]='Last name is required';
            if (strlen($first)>50) $errors[]='First name must be at most 50 characters';
            if (strlen($last)>50) $errors[]='Last name must be at most 50 characters';
            if ($middle_name!=='' && strlen($middle_name)>50) $errors[]='Middle name must be at most 50 characters';
            if ($username==='') $errors[]='Username is required';
            if (!in_array($status, ['Active','Inactive'], true)) $errors[]='Invalid status';
            if ($barangay==='') $errors[]='Barangay is required';
            if ($contact!=='' && !preg_match('/^\d+$/',$contact)) $errors[]='Contact must contain digits only';
            if ($id===0 && trim($password)==='') $errors[]='Password is required';

            if ($residency_type==='Renter' && $landlord_name==='') $errors[]='Landlord name required for renters';
            if ($age<1||$age>120) $errors[]='Age must be 1-120';
            if ($gender!=='' && !in_array($gender,['Male','Female'],true)) $errors[]='Invalid gender';
            if ($errors) {
                set_flash_r('danger','Please fix the errors: '.implode('; ',$errors));
                $_SESSION['res_old'] = $_POST; // preserve
                $redir = $id?('?edit='.$id):'?new=1';
                header('Location: residents.php'.$redir); exit;
            }

            // unique username check
            if ($id>0) {
                $st=$conn->prepare('SELECT id FROM residents WHERE username=? AND id<>?');
                $st->bind_param('si',$username,$id); $st->execute();
            } else {
                $st=$conn->prepare('SELECT id FROM residents WHERE username=?');
                $st->bind_param('s',$username); $st->execute();
            }
            $exists = $st->get_result()->fetch_assoc();
            if ($exists) { set_flash_r('danger','Username already taken'); $_SESSION['res_old']=$_POST; header('Location: residents.php'.($id?('?edit='.$id):'?new=1')); exit; }

            if ($id>0) {
                // update
                if (trim($password)!=='') {
                    $hash = password_hash($password, PASSWORD_DEFAULT);
                $st=$conn->prepare('UPDATE residents SET first_name=?, middle_name=?, last_name=?, username=?, password=?, contact_number=?, address=?, barangay=?, family_members=?, special_needs=?, residency_type=?, age=?, gender=?, landlord_name=?, status=? WHERE id=?');
                $st->bind_param('ssssssssisssissssi', $first,$middle_name,$last,$username,$hash,$contact,$address,$barangay,$fam,$needs,$residency_type,$age,$gender,$landlord_name,$status,$id);
                } else {
                $st=$conn->prepare('UPDATE residents SET first_name=?, middle_name=?, last_name=?, username=?, contact_number=?, address=?, barangay=?, family_members=?, special_needs=?, residency_type=?, age=?, gender=?, landlord_name=?, status=? WHERE id=?');
                $st->bind_param('sssssssssisssssi', $first,$middle_name,$last,$username,$contact,$address,$barangay,$fam,$needs,$residency_type,$age,$gender,$landlord_name,$status,$id);
                }
                $st->execute();
                set_flash_r('success','Resident updated');
            } else {
                $hash = password_hash($password, PASSWORD_DEFAULT);
              $st=$conn->prepare('INSERT INTO residents (first_name,middle_name,last_name,username,password,contact_number,address,barangay,family_members,special_needs,residency_type,age,gender,landlord_name,status) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
              $st->bind_param('ssssssssisssisss', $first,$middle_name,$last,$username,$hash,$contact,$address,$barangay,$fam,$needs,$residency_type,$age,$gender,$landlord_name,$status);
                $st->execute();
                set_flash_r('success','Resident added');
            }
            header('Location: residents.php'); exit;
        }
        if ($act === 'delete') {
            $id=(int)($_POST['id']??0);
            try { $st=$conn->prepare('DELETE FROM residents WHERE id=?'); $st->bind_param('i',$id); $st->execute(); set_flash_r('success','Resident deleted'); }
            catch(mysqli_sql_exception $e){ set_flash_r('danger','Delete failed: '.$e->getMessage()); }
            header('Location: residents.php'); exit;
        }
        if ($act === 'toggle_status') {
            $id=(int)($_POST['id']??0);
            $st=$conn->prepare("UPDATE residents SET status = IF(status='Active','Inactive','Active') WHERE id=?"); $st->bind_param('i',$id); $st->execute();
            set_flash_r('success','Status updated'); header('Location: residents.php'); exit;
        }
        set_flash_r('danger','Unknown action'); header('Location: residents.php'); exit;
    } catch (Throwable $e) { set_flash_r('danger','Server error: '.$e->getMessage()); header('Location: residents.php'); exit; }
}

// Filters
$q = trim($_GET['q'] ?? '');
$stf = trim($_GET['status'] ?? '');
$brgy = trim($_GET['barangay'] ?? '');
$page = max(1, (int)($_GET['page'] ?? 1));
$rtype = trim($_GET['residency_type'] ?? '');
$perPage = 10; $offset = ($page-1)*$perPage;

$where=[]; $types=''; $params=[];
if ($q!==''){ $like='%'.$q.'%'; $where[]='(first_name LIKE ? OR last_name LIKE ? OR username LIKE ? OR barangay LIKE ?)'; $types.='ssss'; $params[]=&$like; $params[]=&$like; $params[]=&$like; $params[]=&$like; }
if (in_array($stf,['Active','Inactive'],true)){ $where[]='status=?'; $types.='s'; $params[]=&$stf; }
if ($brgy!==''){ $where[]='barangay LIKE ?'; $types.='s'; $brgyLike='%'.$brgy.'%'; $params[]=&$brgyLike; }
if ($rtype==='Owner' || $rtype==='Renter') { $where[]='residency_type=?'; $types.='s'; $params[]=&$rtype; }
elseif ($rtype==='Unspecified') { $where[]='(residency_type IS NULL OR residency_type="")'; }
$whereSql = $where?('WHERE '.implode(' AND ',$where)) : '';

// Count and load
$total=0; if ($where){ $st=$conn->prepare("SELECT COUNT(*) cnt FROM residents $whereSql"); if($types!=='') $st->bind_param($types,...$params); $st->execute(); $total=(int)($st->get_result()->fetch_assoc()['cnt']??0); }
else { $r=$conn->query('SELECT COUNT(*) cnt FROM residents'); $total=(int)($r->fetch_assoc()['cnt']??0); }
$totalPages = max(1,(int)ceil($total/$perPage)); if ($page>$totalPages) $page=$totalPages; $offset = ($page-1)*$perPage;

// Barangay options - prefer canonical list from brgyliga; fallback to residents
$barangays=[];
if ($rs=$conn->query("SHOW TABLES LIKE 'brgyliga'")) {
  if ($rs->num_rows>0) {
    $rs->close();
    if ($r2=$conn->query("SELECT barangay_name AS b FROM brgyliga ORDER BY barangay_name")) { while($row=$r2->fetch_assoc()) $barangays[]=$row['b']; $r2->close(); }
  } else { $rs->close(); }
}
if (empty($barangays)) { $rb=$conn->query('SELECT DISTINCT barangay AS b FROM residents WHERE barangay IS NOT NULL AND barangay<>"" ORDER BY barangay'); while($row=$rb->fetch_assoc()) $barangays[]=$row['b']; }

// Load list
$rows=[]; if ($where){
  $sql="SELECT id, first_name, middle_name, last_name, age, gender, landlord_name, is_family_head, username, contact_number, barangay, family_members, residency_type, status, IFNULL(DATE_FORMAT(last_distribution_date,'%Y-%m-%d'), '') last_distribution_date FROM residents $whereSql ORDER BY last_name, first_name LIMIT ? OFFSET ?";
    $st=$conn->prepare($sql); $types2=$types.'ii'; $params2=$params; $lim=$perPage; $off=$offset; $params2[]=&$lim; $params2[]=&$off; $st->bind_param($types2,...$params2); $st->execute(); $res=$st->get_result();
} else {
  $st=$conn->prepare("SELECT id, first_name, middle_name, last_name, age, gender, landlord_name, is_family_head, username, contact_number, barangay, family_members, residency_type, status, IFNULL(DATE_FORMAT(last_distribution_date,'%Y-%m-%d'), '') last_distribution_date FROM residents ORDER BY last_name, first_name LIMIT ? OFFSET ?");
    $st->bind_param('ii',$perPage,$offset); $st->execute(); $res=$st->get_result();
}
while($r=$res->fetch_assoc()) $rows[]=$r;

require_once __DIR__ . '/includes/header.php';
?>

<div class="d-flex justify-content-between flex-wrap flex-md-nowrap align-items-center pt-3 pb-2 mb-3 border-bottom">
  <h1 class="h2 text-primary-custom"><i class="fas fa-users me-2"></i>Residents</h1>
  <button class="btn btn-primary-custom" data-bs-toggle="offcanvas" data-bs-target="#residentOffcanvas"><i class="fas fa-plus me-1"></i>Add Resident</button>
  </div>

<?php
// Summary counts based on selection and overall
$allResidentsCount = 0; $barangayResidentsCount = null; $ligaCountTotal = 0;
try {
  if ($rs=$conn->query("SELECT COUNT(*) AS c FROM residents")) { $allResidentsCount=(int)($rs->fetch_assoc()['c']??0); }
  if ($brgy!=='') { if ($st=$conn->prepare("SELECT COUNT(*) AS c FROM residents WHERE TRIM(LOWER(barangay))=TRIM(LOWER(?))")) { $st->bind_param('s',$brgy); $st->execute(); $r=$st->get_result()->fetch_assoc(); $barangayResidentsCount=(int)($r['c']??0); $st->close(); } }
  if ($chk=$conn->query("SHOW TABLES LIKE 'brgyliga'")) { if ($chk->num_rows>0) { $chk->close(); if ($rs2=$conn->query("SELECT COUNT(*) AS c FROM brgyliga")) { $ligaCountTotal=(int)($rs2->fetch_assoc()['c']??0); } } else { $chk->close(); } }
} catch (Throwable $e) { /* ignore counters on error */ }
?>

<div class="row g-3 mb-3">
  <?php if ($brgy!==''): ?>
    <div class="col-md-4"><div class="card text-center"><div class="card-body"><div class="text-muted">Residents in <?php echo htmlspecialchars($brgy); ?></div><div class="display-6"><?php echo (int)($barangayResidentsCount ?? 0); ?></div></div></div></div>
  <?php else: ?>
    <div class="col-md-4"><div class="card text-center"><div class="card-body"><div class="text-muted">Total Residents</div><div class="display-6"><?php echo (int)$allResidentsCount; ?></div></div></div></div>
  <?php endif; ?>
  <div class="col-md-4"><div class="card text-center"><div class="card-body"><div class="text-muted">LIGA Accounts (Total)</div><div class="display-6"><?php echo (int)$ligaCountTotal; ?></div></div></div></div>
</div>

<?php if ($f=get_flash_r()): ?>
<div class="alert alert-<?php echo $f['t']==='success'?'success':'danger'; ?>"><?php echo htmlspecialchars($f['m']); ?></div>
<?php endif; ?>

<!-- Offcanvas Add/Edit -->
<div class="offcanvas offcanvas-end" tabindex="-1" id="residentOffcanvas">
  <div class="offcanvas-header">
    <h5 class="offcanvas-title"><?php echo isset($_GET['edit'])?'Edit Resident':'Add Resident'; ?></h5>
    <button class="btn-close" data-bs-dismiss="offcanvas"></button>
  </div>
  <div class="offcanvas-body">
    <?php $old=$_SESSION['res_old']??null; unset($_SESSION['res_old']); $eid=(int)($_GET['edit']??0); $editRow=null; if($eid>0){ $st=$conn->prepare('SELECT * FROM residents WHERE id=?'); $st->bind_param('i',$eid); $st->execute(); $editRow=$st->get_result()->fetch_assoc(); } $pf=$editRow?:($old?:[]); ?>
    <form method="POST" action="">
      <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(csrf_token()); ?>">
      <input type="hidden" name="action" value="save">
      <input type="hidden" name="id" value="<?php echo htmlspecialchars($pf['id']??''); ?>">
      <div class="row">
        <div class="col-md-4"><div class="mb-3"><label class="form-label">First Name *</label><input class="form-control" name="first_name" required maxlength="50" value="<?php echo htmlspecialchars($pf['first_name']??''); ?>"></div></div>
        <div class="col-md-4"><div class="mb-3"><label class="form-label">Middle Name</label><input class="form-control" name="middle_name" maxlength="50" value="<?php echo htmlspecialchars($pf['middle_name']??''); ?>" placeholder="e.g. Anthony"></div></div>
        <div class="col-md-4"><div class="mb-3"><label class="form-label">Last Name *</label><input class="form-control" name="last_name" required maxlength="50" value="<?php echo htmlspecialchars($pf['last_name']??''); ?>"></div></div>
      </div>
      <div class="row">
        <div class="col-md-6"><div class="mb-3"><label class="form-label">Username *</label><input class="form-control" name="username" required value="<?php echo htmlspecialchars($pf['username']??''); ?>"></div></div>
        <div class="col-md-6"><div class="mb-3"><label class="form-label"><?php echo $eid>0?'New Password (optional)':'Password *'; ?></label><input type="password" class="form-control" name="password" <?php echo $eid>0?'':'required'; ?>></div></div>
      </div>
      <div class="row">
        <div class="col-md-6"><div class="mb-3"><label class="form-label">Contact Number</label><input class="form-control" name="contact_number" pattern="\d*" inputmode="numeric" oninput="this.value=this.value.replace(/\D/g,'')" value="<?php echo htmlspecialchars($pf['contact_number']??''); ?>"></div></div>
        <div class="col-md-6"><div class="mb-3"><label class="form-label">Barangay *</label><input class="form-control" name="barangay" required value="<?php echo htmlspecialchars($pf['barangay']??''); ?>"></div></div>
      </div>
      <div class="row">
        <div class="col-md-4"><div class="mb-3"><label class="form-label">Residency Type</label><?php $rt = $pf['residency_type'] ?? ''; ?><select class="form-select" name="residency_type" id="residency_type"><option value="">Unspecified</option><option value="Owner" <?php echo $rt==='Owner'?'selected':''; ?>>Owner</option><option value="Renter" <?php echo $rt==='Renter'?'selected':''; ?>>Renter</option></select></div></div>
        <div class="col-md-4"><div class="mb-3"><label class="form-label">Age *</label><input type="number" min="1" max="120" class="form-control" name="age" required value="<?php echo htmlspecialchars($pf['age']??''); ?>"></div></div>
        <div class="col-md-4"><div class="mb-3"><label class="form-label">Gender</label><?php $g=$pf['gender']??''; ?><select class="form-select" name="gender"><option value="">Unspecified</option><option value="Male" <?php echo $g==='Male'?'selected':''; ?>>Male</option><option value="Female" <?php echo $g==='Female'?'selected':''; ?>>Female</option></select></div></div>
      </div>
      <div class="row" id="landlord_group" style="display:none;">
        <div class="col-md-12"><div class="mb-3"><label class="form-label">Landlord Name (Renter)</label><input class="form-control" name="landlord_name" value="<?php echo htmlspecialchars($pf['landlord_name']??''); ?>" placeholder="Landlord full name"></div></div>
      </div>
      <div class="mb-3"><label class="form-label">Address</label><textarea class="form-control" name="address" rows="2"><?php echo htmlspecialchars($pf['address']??''); ?></textarea></div>
      <div class="row">
        <div class="col-md-6"><div class="mb-3"><label class="form-label">Family Members</label><input type="number" min="1" class="form-control" name="family_members" value="<?php echo (int)($pf['family_members']??1); ?>"></div></div>
        <div class="col-md-6"><div class="mb-3"><label class="form-label">Status</label><?php $st=($pf['status']??'Active'); ?><select class="form-select" name="status"><option value="Active" <?php echo $st==='Active'?'selected':''; ?>>Active</option><option value="Inactive" <?php echo $st==='Inactive'?'selected':''; ?>>Inactive</option></select></div></div>
      </div>
      <div class="mb-3"><label class="form-label">Special Needs</label><textarea class="form-control" name="special_needs" rows="2"><?php echo htmlspecialchars($pf['special_needs']??''); ?></textarea></div>
      <div class="d-flex gap-2">
        <button class="btn btn-primary-custom" type="submit"><i class="fas fa-save me-1"></i><?php echo $eid>0?'Update':'Save'; ?></button>
        <?php if($eid>0): ?><a class="btn btn-secondary" href="residents.php">Cancel</a><?php endif; ?>
      </div>
    </form>
  </div>
</div>

<!-- Filters -->
<form class="mb-3" method="GET" action="">
  <div class="row g-2 align-items-end">
    <div class="col-sm-6 col-md-4"><label class="form-label">Search</label><input class="form-control" name="q" value="<?php echo htmlspecialchars($q); ?>" placeholder="Name, username, barangay"></div>
    <div class="col-sm-4 col-md-3"><label class="form-label">Status</label><?php $sf=$stf; ?><select class="form-select" name="status"><option value="">All</option><option value="Active" <?php echo $sf==='Active'?'selected':''; ?>>Active</option><option value="Inactive" <?php echo $sf==='Inactive'?'selected':''; ?>>Inactive</option></select></div>
    <div class="col-sm-4 col-md-3"><label class="form-label">Barangay</label><select class="form-select" name="barangay"><option value="">All</option><?php foreach($barangays as $b): ?><option value="<?php echo htmlspecialchars($b); ?>" <?php echo ($brgy===$b)?'selected':''; ?>><?php echo htmlspecialchars($b); ?></option><?php endforeach; ?></select></div>
    <div class="col-sm-4 col-md-3"><label class="form-label">Residency</label><?php $rff=$rtype; ?><select class="form-select" name="residency_type"><option value="">All</option><option value="Owner" <?php echo $rff==='Owner'?'selected':''; ?>>Owner</option><option value="Renter" <?php echo $rff==='Renter'?'selected':''; ?>>Renter</option><option value="Unspecified" <?php echo $rff==='Unspecified'?'selected':''; ?>>Unspecified</option></select></div>
    <div class="col-sm-2 col-md-2"><button class="btn btn-outline-primary w-100" type="submit"><i class="fas fa-search me-1"></i>Filter</button></div>
  </div>
</form>

<div class="card">
  <div class="card-header"><strong>Residents</strong></div>
  <div class="card-body p-0">
    <div class="table-responsive">
      <table class="table table-hover mb-0">
        <thead class="table-light"><tr><th>Name</th><th>Head</th><th>Username</th><th>Age</th><th>Gender</th><th>Residency</th><th>Landlord</th><th>Family</th><th>Barangay</th><th>Contact</th><th>Status</th><th>Last Dist.</th><th style="width:200px">Actions</th></tr></thead>
        <tbody>
          <?php if(empty($rows)): ?>
            <tr><td colspan="12" class="text-center text-muted p-3">No residents.</td></tr>
          <?php else: foreach($rows as $row): ?>
            <tr>
              <td><?php $mi=trim((string)($row['middle_name']??'')); echo htmlspecialchars($row['last_name'].', '.$row['first_name'].($mi!==''?(' '.$mi):'')); ?></td>
              <td>
                <?php if ((int)($row['is_family_head']??0)===1): ?>
                  <span class="badge bg-warning text-dark" title="Family Head">Head</span>
                <?php else: ?>
                  <span class="text-muted">-</span>
                <?php endif; ?>
              </td>
              <td><?php echo htmlspecialchars($row['username']); ?></td>
              <td><?php echo (int)$row['age']; ?></td>
              <td><?php echo htmlspecialchars($row['gender']??''); ?></td>
              <td>
                <?php $rt=(string)($row['residency_type']??'');
                  if ($rt==='Owner') { echo '<span class="badge bg-primary">Owner</span>'; }
                  elseif ($rt==='Renter') { echo '<span class="badge bg-info text-dark">Renter</span>'; }
                  else { echo '<span class="badge bg-light text-muted">Unspecified</span>'; }
                ?>
              </td>
              <td><?php echo $rt==='Renter'?htmlspecialchars($row['landlord_name']??''):'-'; ?></td>
              <td><?php echo (int)$row['family_members']; ?></td>
              <td><?php echo htmlspecialchars($row['barangay']); ?></td>
              <td><?php echo htmlspecialchars((string)($row['contact_number']??'')); ?></td>
              <td><span class="badge bg-<?php echo $row['status']==='Active'?'success':'secondary'; ?>"><?php echo htmlspecialchars($row['status']); ?></span></td>
              <td><?php echo htmlspecialchars($row['last_distribution_date']); ?></td>
              <td>
                <a class="btn btn-sm btn-outline-primary" href="residents.php?edit=<?php echo (int)$row['id']; ?>"><i class="fas fa-edit"></i></a>
                <form class="d-inline" method="POST" onsubmit="return confirm('Delete this resident?');">
                  <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(csrf_token()); ?>">
                  <input type="hidden" name="action" value="delete">
                  <input type="hidden" name="id" value="<?php echo (int)$row['id']; ?>">
                  <button class="btn btn-sm btn-outline-danger" type="submit"><i class="fas fa-trash"></i></button>
                </form>
                <form class="d-inline" method="POST">
                  <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(csrf_token()); ?>">
                  <input type="hidden" name="action" value="toggle_status">
                  <input type="hidden" name="id" value="<?php echo (int)$row['id']; ?>">
                  <button class="btn btn-sm btn-outline-secondary" type="submit"><?php echo $row['status']==='Active'?'Deactivate':'Activate'; ?></button>
                </form>
              </td>
            </tr>
          <?php endforeach; endif; ?>
        </tbody>
      </table>
    </div>
  </div>
</div>

<?php if ($totalPages > 1): ?>
<nav class="mt-3" aria-label="Residents pagination">
  <ul class="pagination">
    <?php
      $baseParams = $_GET; unset($baseParams['page']);
      $queryBase = http_build_query($baseParams);
      $makeLink = function($p) use ($queryBase){ return 'residents.php?'.($queryBase?($queryBase.'&'):'').'page='.$p; };
    ?>
    <li class="page-item <?php echo $page<=1?'disabled':''; ?>">
      <a class="page-link" href="<?php echo $makeLink(max(1,$page-1)); ?>" aria-label="Previous">&laquo;</a>
    </li>
    <?php for($p=1; $p<=$totalPages; $p++): ?>
      <li class="page-item <?php echo $p===$page?'active':''; ?>">
        <a class="page-link" href="<?php echo $makeLink($p); ?>"><?php echo $p; ?></a>
      </li>
    <?php endfor; ?>
    <li class="page-item <?php echo $page>=$totalPages?'disabled':''; ?>">
      <a class="page-link" href="<?php echo $makeLink(min($totalPages,$page+1)); ?>" aria-label="Next">&raquo;</a>
    </li>
  </ul>
  <div class="text-muted small">Page <?php echo $page; ?> of <?php echo $totalPages; ?> (<?php echo $total; ?> total)</div>
</nav>
<?php endif; ?>

<script>
// Auto-open offcanvas if editing/adding
document.addEventListener('DOMContentLoaded', ()=>{
  const params = new URLSearchParams(location.search);
  const el = document.getElementById('residentOffcanvas');
  const shouldOpen = params.has('new') || params.has('edit');
  if (shouldOpen && el){
    const oc = new bootstrap.Offcanvas(el);
    oc.show();
    // Strip the trigger params so refresh doesn't reopen
    params.delete('new');
    params.delete('edit');
    const newUrl = location.pathname + (params.toString()?('?'+params.toString()):'');
    history.replaceState({}, '', newUrl);
  }
  // Also strip if user closes while params still present (e.g., back/forward)
  if (el){
    el.addEventListener('hidden.bs.offcanvas', ()=>{
      const p = new URLSearchParams(location.search);
      if (p.has('new') || p.has('edit')){
        p.delete('new'); p.delete('edit');
        const url = location.pathname + (p.toString()?('?'+p.toString()):'');
        history.replaceState({}, '', url);
      }
    });
  }
  function toggleLandlord(v){ const g=document.getElementById('landlord_group'); if(g){ g.style.display = (v==='Renter')?'flex':'none'; } }
  const rtSel=document.getElementById('residency_type'); if(rtSel){ toggleLandlord(rtSel.value); rtSel.addEventListener('change', ()=>toggleLandlord(rtSel.value)); }
});
</script>

<?php require_once __DIR__ . '/includes/footer.php'; ?>