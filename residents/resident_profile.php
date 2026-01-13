<?php
include("../dbconnect.php");
require_once __DIR__ . '/../includes/session_user.php';
require_resident();

if (!isset($_SESSION['resident_username'])) { header("Location: ../Main Page/arco_userLogin.php"); exit(); }
$username = $_SESSION['resident_username'];

// Fetch resident data
$stmt = $conn->prepare("SELECT * FROM residents WHERE username = ?");
$stmt->bind_param('s', $username);
$stmt->execute(); $result = $stmt->get_result();
$resident = $result ? $result->fetch_assoc() : null;
if (!$resident) { echo "Resident not found."; exit(); }

$mn = isset($resident['middle_name']) ? $resident['middle_name'] : (isset($resident['middle_initial']) ? $resident['middle_initial'] : '');
$full_name = (isset($resident['first_name'])?$resident['first_name']:'') . ($mn!==''?(' '.$mn):'') . ' ' . (isset($resident['last_name'])?$resident['last_name']:'');
$evac_status = isset($resident['evacuation_status']) ? $resident['evacuation_status'] : (isset($resident['evac_status']) ? $resident['evac_status'] : 'Not Evacuated');
$assigned_center = isset($resident['assigned_evacuation_center']) ? $resident['assigned_evacuation_center'] : (isset($resident['assigned_center']) ? $resident['assigned_center'] : '');
$residency_type = isset($resident['residency_type']) ? $resident['residency_type'] : '';
$purok_name = isset($resident['purok_name']) ? $resident['purok_name'] : '';
$purok_pending = isset($resident['purok_pending_name']) ? $resident['purok_pending_name'] : '';
$purok_verified = isset($resident['purok_verified']) ? (int)$resident['purok_verified'] : 1;

// Load latest pending residency change request (guard if table exists)
$pendingResidency = null;
try {
  if ($chk = $conn->query("SHOW TABLES LIKE 'resident_residency_update_requests'")) {
    if ($chk->num_rows > 0) {
      if ($res = $conn->prepare("SELECT requested_type, status, DATE_FORMAT(submitted_at,'%Y-%m-%d %H:%i') ts FROM resident_residency_update_requests WHERE username=? AND status='Pending' ORDER BY submitted_at DESC LIMIT 1")){
        $res->bind_param('s', $username); $res->execute(); $r=$res->get_result(); $pendingResidency = $r?$r->fetch_assoc():null; $res->close();
      }
    }
    if ($chk instanceof mysqli_result) { $chk->close(); }
  }
} catch (Throwable $e) { /* ignore if table missing */ }
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>My Profile - ARCO</title>
  <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
  <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css" rel="stylesheet">
  <link href="../assets/css/app.css" rel="stylesheet">
</head>
<body>
  <nav class="navbar navbar-expand-lg sticky-top navbar-light bg-white shadow-sm">
    <div class="container">
      <a class="navbar-brand" href="resident_dashboard.php"><i class="fas fa-user me-2"></i>My Profile</a>
      <button class="navbar-toggler" type="button" data-bs-toggle="collapse" data-bs-target="#profileNav" aria-controls="profileNav" aria-expanded="false" aria-label="Toggle navigation">
        <span class="navbar-toggler-icon"></span>
      </button>
      <div class="collapse navbar-collapse" id="profileNav">
        <div class="ms-auto d-flex flex-column flex-lg-row gap-2 mt-3 mt-lg-0">
          <a href="resident_dashboard.php" class="btn btn-outline-primary"><i class="fas fa-columns me-1"></i> Dashboard</a>
          <a href="../Main Page/index.php" class="btn btn-outline-secondary"><i class="fas fa-home me-1"></i> Home</a>
          <a href="../Main Page/arco_userLogout.php" class="btn btn-outline-danger"><i class="fas fa-sign-out-alt me-1"></i> Logout</a>
        </div>
      </div>
    </div>
  </nav>

  <div class="container py-4">
    <div class="card shadow-sm">
      <div class="card-body">
        <div class="d-flex flex-column flex-md-row justify-content-between align-items-start align-items-md-center">
          <h4 class="mb-3"><i class="fas fa-id-card me-2"></i><?php echo htmlspecialchars($full_name); ?></h4>
          <button class="btn btn-sm btn-primary" data-bs-toggle="modal" data-bs-target="#editModal"><i class="fas fa-edit me-1"></i>Edit Profile</button>
        </div>
        <div class="row g-3">
          <div class="col-md-6"><div class="small text-muted">Username</div><div class="fw-semibold"><?php echo htmlspecialchars($resident['username']); ?></div></div>
          <div class="col-md-6"><div class="small text-muted">Contact Number</div><div class="fw-semibold"><?php echo htmlspecialchars(isset($resident['contact_number'])?$resident['contact_number']:'Not provided'); ?></div></div>
          <div class="col-md-6"><div class="small text-muted">Address</div><div class="fw-semibold"><?php echo htmlspecialchars(isset($resident['address'])?$resident['address']:'Not provided'); ?></div></div>
          <div class="col-md-6"><div class="small text-muted">Barangay</div><div class="fw-semibold"><?php echo htmlspecialchars(isset($resident['barangay'])?$resident['barangay']:(isset($resident['barangay_name'])?$resident['barangay_name']:'N/A')); ?></div></div>
          <div class="col-md-6"><div class="small text-muted">Evacuation Status</div><div class="fw-semibold"><?php echo htmlspecialchars($evac_status); ?></div></div>
          <div class="col-md-6"><div class="small text-muted">Assigned Center</div><div class="fw-semibold"><?php echo htmlspecialchars($assigned_center ?: 'None'); ?></div></div>
          <div class="col-md-6"><div class="small text-muted">Residency Type</div><div class="fw-semibold"><?php echo htmlspecialchars($residency_type ?: 'Unspecified'); ?></div></div>
          <div class="col-md-6"><div class="small text-muted">Purok</div>
            <div class="fw-semibold">
              <?php if ($purok_name): ?>
                <?php echo htmlspecialchars($purok_name); ?>
                <?php if(!$purok_verified): ?><span class="badge bg-warning text-dark ms-2">Unconfirmed</span><?php endif; ?>
              <?php else: ?>
                <span class="text-muted">Not set</span>
              <?php endif; ?>
            </div>
            <?php if ($purok_pending && $purok_pending !== $purok_name): ?>
              <div class="small text-warning">Requested: <?php echo htmlspecialchars($purok_pending); ?> (Awaiting barangay confirmation)</div>
            <?php endif; ?>
          </div>
          <div class="col-md-6"><div class="small text-muted">Age</div><div class="fw-semibold"><?php echo htmlspecialchars(isset($resident['age']) && $resident['age']? $resident['age'] : 'Not set'); ?></div></div>
          <div class="col-md-6"><div class="small text-muted">Gender</div><div class="fw-semibold"><?php echo htmlspecialchars(isset($resident['gender']) && $resident['gender']!==''? $resident['gender'] : 'Unspecified'); ?></div></div>
          <?php if ($residency_type==='Renter'): ?>
          <div class="col-md-6"><div class="small text-muted">Landlord Name</div><div class="fw-semibold"><?php echo htmlspecialchars(isset($resident['landlord_name']) && $resident['landlord_name']!==''? $resident['landlord_name'] : 'Not provided'); ?></div></div>
          <?php endif; ?>
          <?php if ($pendingResidency): ?>
          <div class="col-12"><div class="alert alert-warning py-2">Requested change to <strong><?php echo htmlspecialchars($pendingResidency['requested_type']); ?></strong> pending approval (<?php echo htmlspecialchars($pendingResidency['ts']); ?>).</div></div>
          <?php endif; ?>
          <div class="col-md-6"><div class="small text-muted">Registered At</div><div class="fw-semibold"><?php echo htmlspecialchars(isset($resident['created_at'])?$resident['created_at']:'Unknown'); ?></div></div>
        </div>
      </div>
    </div>

    <footer class="text-center text-muted small mt-4">
      <a href="../Main Page/privacy_policy.php" class="text-decoration-none me-3">Privacy Policy</a>
      <a href="../Main Page/terms_conditions.php" class="text-decoration-none">Terms &amp; Conditions</a>
    </footer>
  </div>

  <!-- Edit Modal -->
  <div class="modal fade" id="editModal" tabindex="-1">
    <div class="modal-dialog">
      <div class="modal-content">
        <div class="modal-header">
          <h5 class="modal-title">Edit Profile</h5>
          <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
        </div>
        <form action="update_resident_profile.php" method="POST">
          <div class="modal-body">
            <input type="hidden" name="original_username" value="<?php echo htmlspecialchars($resident['username']); ?>">
            <div class="mb-3">
              <label class="form-label">First Name *</label>
              <input type="text" name="first_name" maxlength="50" class="form-control" value="<?php echo htmlspecialchars($resident['first_name']); ?>" required>
            </div>
            <div class="mb-3">
              <label class="form-label">Middle Name *</label>
              <input type="text" name="middle_name" maxlength="50" class="form-control" value="<?php echo htmlspecialchars($mn); ?>" required>
            </div>
            <div class="mb-3">
              <label class="form-label">Last Name *</label>
              <input type="text" name="last_name" maxlength="50" class="form-control" value="<?php echo htmlspecialchars($resident['last_name']); ?>" required>
            </div>
            <div class="mb-3">
              <label class="form-label">Username</label>
              <input type="text" name="username" class="form-control" value="<?php echo htmlspecialchars($resident['username']); ?>" required>
            </div>
            <div class="mb-3">
              <label class="form-label">Contact Number</label>
              <input type="text" name="contact_number" pattern="\d*" inputmode="numeric" class="form-control" value="<?php echo htmlspecialchars(isset($resident['contact_number'])?$resident['contact_number']:''); ?>">
            </div>
            <div class="mb-3">
              <label class="form-label">Age *</label>
              <input type="number" name="age" min="1" max="120" class="form-control" value="<?php echo htmlspecialchars(isset($resident['age'])?$resident['age']:''); ?>" required>
            </div>
            <div class="mb-3">
              <label class="form-label">Gender *</label>
              <?php $gsel = isset($resident['gender'])?$resident['gender']:''; ?>
              <select name="gender" class="form-select" required>
                <option value="" <?php echo $gsel===''?'selected':''; ?>>Select</option>
                <option value="Male" <?php echo $gsel==='Male'?'selected':''; ?>>Male</option>
                <option value="Female" <?php echo $gsel==='Female'?'selected':''; ?>>Female</option>
              </select>
            </div>
            <div class="mb-3">
              <label class="form-label">Address</label>
              <textarea name="address" class="form-control" rows="2"><?php echo htmlspecialchars(isset($resident['address'])?$resident['address']:''); ?></textarea>
            </div>
            <div class="mb-3">
              <label class="form-label">New Password (leave blank to keep current)</label>
              <input type="password" name="new_password" class="form-control" placeholder="••••••••">
            </div>
            <div class="mb-3">
              <label class="form-label">Residency Type (Owner/Renter)</label>
              <select name="residency_type" id="residency_type" class="form-select" onchange="toggleLandlord(this.value)">
                <option value="" <?php echo ($residency_type===''?'selected':''); ?>>Unspecified</option>
                <option value="Owner" <?php echo ($residency_type==='Owner'?'selected':''); ?>>Owner</option>
                <option value="Renter" <?php echo ($residency_type==='Renter'?'selected':''); ?>>Renter</option>
              </select>
              <div class="form-text">Changes require barangay approval before taking effect.</div>
            </div>
            <div class="mb-3" id="landlordField" style="display:none;">
              <label class="form-label">Landlord Name (Required for Renters)</label>
              <input type="text" name="landlord_name" id="landlord_name" maxlength="150" class="form-control" value="<?php echo htmlspecialchars(isset($resident['landlord_name'])?$resident['landlord_name']:''); ?>">
            </div>
            <div class="mb-3">
              <label class="form-label">Purok (Optional)</label>
              <select name="purok_name" id="purok_name" class="form-select" disabled>
                <option value="">Loading...</option>
              </select>
              <div class="form-text">Selecting a purok sends a request for barangay confirmation. Official purok updates after approval.</div>
            </div>
          </div>
          <div class="modal-footer">
            <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
            <button type="submit" name="update_profile_btn" class="btn btn-primary">Save</button>
          </div>
        </form>
      </div>
    </div>
  </div>

  <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
  <script>
    function toggleLandlord(val){ const lf=document.getElementById('landlordField'); if(!lf) return; lf.style.display = (val==='Renter')?'block':'none'; }
    document.addEventListener('DOMContentLoaded', ()=>{ const sel=document.getElementById('residency_type'); if(sel) toggleLandlord(sel.value); });
    // Load puroks for resident's barangay
    document.addEventListener('DOMContentLoaded', ()=>{
      const purokSel = document.getElementById('purok_name');
      const existing = <?php echo json_encode($purok_pending ?: $purok_name); ?>;
      const barangay = <?php echo json_encode(isset($resident['barangay'])?$resident['barangay']:(isset($resident['barangay_name'])?$resident['barangay_name']:'')); ?>;
      if(!barangay){ purokSel.innerHTML='<option value="">Barangay unset</option>'; return; }
      fetch('../api/public_puroks_list.php?barangay='+encodeURIComponent(barangay))
        .then(r=>r.json())
        .then(data=>{
          const list = (data && data.ok && Array.isArray(data.puroks))?data.puroks:[];
          if(!list.length){ purokSel.innerHTML='<option value="">No Puroks (Optional)</option>'; }
          else { purokSel.innerHTML='<option value="">Select Purok (Optional)</option>'+list.map(p=>'<option value="'+p.replace(/"/g,'&quot;')+'">'+p+'</option>').join(''); }
          purokSel.disabled=false;
          if(existing){ [...purokSel.options].forEach(o=>{ if(o.value===existing) o.selected=true; }); }
        })
        .catch(()=>{ purokSel.innerHTML='<option value="">Error Loading Puroks</option>'; purokSel.disabled=false; });
    });
  </script>
</body>
</html>
