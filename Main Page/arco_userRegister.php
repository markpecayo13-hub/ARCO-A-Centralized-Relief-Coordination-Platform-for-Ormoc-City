<?php
session_start();
require_once '../dbconnect.php';
require_once __DIR__ . '/../brgy_liga/includes/db_utils.php';

// If already logged in, send to appropriate dashboard
if (isset($_SESSION['resident_id'])) { header("Location: ../residents/resident_dashboard.php"); exit(); }
if (isset($_SESSION['brgy_id'])) { header("Location: ../brgy_liga/dashboard.php"); exit(); }

// Registration handling
if ($_SERVER['REQUEST_METHOD'] == 'POST') {
    $first_name = trim($_POST['first_name']);
    $middle_name = trim($_POST['middle_name'] ?? '');
    $last_name = trim($_POST['last_name']);
    $username = trim($_POST['username']);
    $password = $_POST['password'];
    $confirm_password = $_POST['confirm_password'];
    $contact_number = trim($_POST['contact_number']);
    // Address field removed; will auto-compose from barangay + optional purok
    $purok_name = trim($_POST['purok_name'] ?? '');
    $barangay = trim($_POST['barangay']);
    $family_members = intval($_POST['family_members']);
    $residency_type = isset($_POST['residency_type']) ? trim($_POST['residency_type']) : '';
    $age = isset($_POST['age']) ? (int)$_POST['age'] : 0;
    $gender = trim($_POST['gender'] ?? '');
    $landlord_name = trim($_POST['landlord_name'] ?? '');
    // Special needs: accept numeric count (0-10 realistic)
    $special_needs_input = $_POST['special_needs'] ?? '';
    $special_needs_count = is_numeric($special_needs_input) ? (int)$special_needs_input : -1;
    
    // Validation
    $errors = [];
    
    if (empty($first_name)) $errors[] = "First name is required";
    if (empty($last_name)) $errors[] = "Last name is required";
    if (strlen($first_name)>50) $errors[] = 'First name must be at most 50 characters';
    if ($middle_name!=='' && strlen($middle_name)>50) $errors[] = 'Middle name must be at most 50 characters';
    if (strlen($last_name)>50) $errors[] = 'Last name must be at most 50 characters';
    if (empty($username)) $errors[] = "Username is required";
    if (strlen($username) < 3) $errors[] = "Username must be at least 3 characters";
    if (empty($password)) $errors[] = "Password is required";
    if (strlen($password) < 6) $errors[] = "Password must be at least 6 characters";
    if ($password !== $confirm_password) $errors[] = "Passwords do not match";
    if (empty($contact_number)) $errors[] = "Contact number is required";
    // Address no longer collected directly
    if (empty($barangay)) $errors[] = "Barangay is required";
    // Family members realistic range constraint (1-20)
    if ($family_members < 1) {
        $errors[] = "Family members must be at least 1";
    } elseif ($family_members > 20) {
        $errors[] = "Family members must not exceed 20";
    }
    // Residency type required
    if ($residency_type !== 'Owner' && $residency_type !== 'Renter') {
        $errors[] = 'Please select your residency type.';
    }
    if ($age < 1 || $age > 120) { $errors[] = 'Age must be between 1 and 120.'; }
    if ($gender !== '' && !in_array($gender, ['Male','Female'], true)) { $errors[] = 'Invalid gender selection.'; }
    if ($residency_type === 'Renter' && $landlord_name === '') { $errors[] = 'Landlord name is required for renters.'; }
    // Special needs count range (0-10)
    if ($special_needs_count < 0) {
        $errors[] = 'Special needs must be a number.';
    } elseif ($special_needs_count > 10) {
        $errors[] = 'Special needs must not exceed 10.';
    }
    
    // Check if username already exists
    if (empty($errors)) {
        $check_stmt = $conn->prepare("SELECT id FROM residents WHERE username = ?");
        $check_stmt->bind_param("s", $username);
        $check_stmt->execute();
        if ($check_stmt->get_result()->num_rows > 0) {
            $errors[] = "Username already exists";
        }
    }
    
    // Normalize and validate Philippine contact number (11 digits)
    if (empty($errors)) {
        $digits = preg_replace('/\D+/', '', $contact_number ?? '');
        if (strlen($digits) !== 11) {
            $errors[] = 'Contact number must be exactly 11 digits.';
        } else {
            // Optional: enforce leading 09 for PH mobile
            if (strpos($digits, '09') !== 0) {
                // Not strictly required by the ask; comment out if undesired
                // $errors[] = 'Contact number should start with 09.';
            }
            // Use normalized digits for storage
            $contact_number = $digits;
        }
    }

    // If no errors, create a registration request (pending barangay verification)
    if (empty($errors)) {
        $hashed_password = password_hash($password, PASSWORD_DEFAULT);
        ensure_resident_registration_schema($conn);
        ensure_liga_notifications_schema($conn);
        ensure_resident_registration_schema($conn);
        // Legacy migration: rename middle_initial column if present
        $hasMN = $conn->query("SHOW COLUMNS FROM resident_registration_requests LIKE 'middle_name'");
        $hasMI = $conn->query("SHOW COLUMNS FROM resident_registration_requests LIKE 'middle_initial'");
        if ($hasMN && $hasMN->num_rows===0 && $hasMI && $hasMI->num_rows>0) { try { $conn->query("ALTER TABLE resident_registration_requests CHANGE `middle_initial` `middle_name` VARCHAR(50) NULL"); } catch(Throwable $e){} }
        if ($hasMN) $hasMN->close(); if ($hasMI) $hasMI->close();
        // Validate optional purok presence in barangay_puroks
        if ($purok_name !== '') {
            $existsPurok = false;
            if ($chk = $conn->prepare("SELECT 1 FROM barangay_puroks WHERE barangay_name=? AND purok_name=? LIMIT 1")) {
                $chk->bind_param('ss',$barangay,$purok_name); $chk->execute(); $r=$chk->get_result(); $existsPurok = (bool)$r->fetch_assoc(); $chk->close();
            }
            if (!$existsPurok) { $purok_name = ''; }
        }
        $address = $barangay . ($purok_name !== '' ? ', Purok ' . $purok_name : '');
        $rq = $conn->prepare("INSERT INTO resident_registration_requests (first_name,middle_name,last_name,username,password_hash,contact_number,address,barangay_name,purok_name,family_members,special_needs,residency_type,age,gender,landlord_name) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)");
        $special_needs = (string)max(0,$special_needs_count);
        $rq->bind_param('sssssssssssssss', $first_name, $middle_name, $last_name, $username, $hashed_password, $contact_number, $address, $barangay, $purok_name, $family_members, $special_needs, $residency_type, $age, $gender, $landlord_name);
        if ($rq->execute()) {
            // Notify barangay LIGA
            $title = 'New Resident Registration Request';
            $msg = $first_name.' '.$last_name.' ('.$username.') requested to register. Residency: '.$residency_type.( $residency_type==='Renter' ? (' | Landlord: '.$landlord_name) : '' ).'.';
            // Ensure table and type column exist
            ensure_liga_notifications_schema($conn);
            if ($n = $conn->prepare('INSERT INTO liga_notifications (barangay_name, username, title, message, type) VALUES (?,?,?,?,?)')) {
                $u = $username; $b = $barangay; $t = $title; $m = $msg; $ty = 'registration_request';
                $n->bind_param('sssss',$b,$u,$t,$m,$ty); $n->execute(); $n->close();
            }
            $success = "Registration request submitted. Your barangay will verify your details.";
        } else { $errors[] = 'Registration failed. Please try again.'; }
    }
}

// Load barangay options from Barangay LIGA directory when available
$barangays = [];
try {
    if ($r = $conn->query("SHOW TABLES LIKE 'brgyliga'")) {
        if ($r->num_rows > 0) {
            // Prefer active barangays from LIGA registry
            if ($st = $conn->prepare("SELECT DISTINCT barangay_name FROM brgyliga WHERE barangay_name IS NOT NULL AND barangay_name<>'' AND (status IS NULL OR status='Active') ORDER BY barangay_name")) {
                $st->execute(); $res = $st->get_result();
                while ($row = $res->fetch_assoc()) { $barangays[] = $row['barangay_name']; }
                $st->close();
            }
        }
        $r->close();
    }
} catch (Throwable $e) {
    // ignore and fall back
}
// Safe fallback list if LIGA directory is not set yet
if (empty($barangays)) {
    $barangays = [
        "Alta Vista", "Bagong Buhay", "Bantigue", "Barangay 1 Poblacion", "Barangay 2 Poblacion",
        "Barangay 3 Poblacion", "Barangay 4 Poblacion", "Barangay 5 Poblacion", "Barangay 6 Poblacion",
        "Barangay 7 Poblacion", "Bato", "Batuan", "Bugnay", "Can-Adieng", "Can-Untog"
    ];
}

// Server-side validation: ensure selected barangay is one of the options (prevents free-text inconsistencies)
if ($_SERVER['REQUEST_METHOD'] == 'POST') {
    if (!in_array($barangay, $barangays, true)) {
        $errors[] = 'Please select a valid barangay from the list.';
    }
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Register - ARCO</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css" rel="stylesheet">
    <style>
        :root {
            --primary-color: #667eea;
            --secondary-color: #764ba2;
        }
        
        body {
            background: linear-gradient(135deg, var(--primary-color) 0%, var(--secondary-color) 100%);
            min-height: 100vh;
            padding: 40px 0;
            font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif;
        }
        
        .register-container {
            max-width: 600px;
            margin: 0 auto;
        }
        
        .card {
            border: none;
            border-radius: 20px;
            box-shadow: 0 15px 35px rgba(0, 0, 0, 0.1);
            backdrop-filter: blur(10px);
        }
        
        .logo-text {
            background: linear-gradient(135deg, var(--primary-color), var(--secondary-color));
            -webkit-background-clip: text;
            -webkit-text-fill-color: transparent;
            background-clip: text;
            font-size: 2.5rem;
            font-weight: bold;
            text-align: center;
            margin-bottom: 1.5rem;
        }
        
        .btn-primary-custom {
            background: linear-gradient(135deg, var(--primary-color), var(--secondary-color));
            border: none;
            border-radius: 50px;
            padding: 12px;
            font-weight: 600;
            transition: all 0.3s ease;
        }
        
        .btn-primary-custom:hover {
            transform: translateY(-2px);
            box-shadow: 0 10px 25px rgba(102, 126, 234, 0.3);
        }
        
        .form-control, .form-select {
            border-radius: 15px;
            border: 1px solid #e3e6f0;
            padding: 12px 15px;
        }
        
        .input-group-text {
            border-radius: 15px 0 0 15px;
            background-color: #f8f9fc;
            border: 1px solid #e3e6f0;
        }
        
        .back-home {
            position: absolute;
            top: 20px;
            left: 20px;
            color: white;
            text-decoration: none;
            font-size: 1.1rem;
        }
        
        .back-home:hover {
            color: #f8f9fa;
        }
        
        .form-section {
            background: #f8f9fc;
            border-radius: 15px;
            padding: 20px;
            margin-bottom: 20px;
        }
        
        .section-title {
            color: var(--primary-color);
            font-weight: 600;
            margin-bottom: 15px;
            font-size: 1.1rem;
        }
    </style>
</head>
<body>
    <a href="index.php" class="back-home">
        <i class="fas fa-arrow-left me-2"></i>Back to Home
    </a>
    
    <div class="container">
        <div class="register-container">
            <div class="card shadow">
                <div class="card-body p-5">
                    <div class="logo-text">
                        <i class="fas fa-hands-helping me-2"></i>ARCO
                    </div>
                    <h4 class="text-center mb-4 text-gray-900">Create Your Account</h4>
                    <p class="text-center text-muted mb-4">Join ARCO to access relief services and stay connected with your community</p>

                    <!-- Success Message -->
                    <?php if (isset($success)): ?>
                    <div class="alert alert-success" role="alert">
                        <i class="fas fa-check-circle me-2"></i><?php echo htmlspecialchars($success); ?>
                        <br><a href="arco_userLogin.php" class="btn btn-success btn-sm mt-2">Login Now</a>
                    </div>
                    <?php endif; ?>

                    <!-- Error Messages -->
                    <?php if (!empty($errors)): ?>
                    <div class="alert alert-danger" role="alert">
                        <i class="fas fa-exclamation-circle me-2"></i>
                        <ul class="mb-0">
                            <?php foreach ($errors as $error): ?>
                                <li><?php echo htmlspecialchars($error); ?></li>
                            <?php endforeach; ?>
                        </ul>
                    </div>
                    <?php endif; ?>

                    <!-- Registration Form -->
                    <form method="POST" action="">
                        <!-- Personal Information -->
                        <div class="form-section">
                            <div class="section-title">
                                <i class="fas fa-user me-2"></i>Personal Information
                            </div>
                            <div class="row">
                                <div class="col-md-4 mb-3">
                                    <label for="first_name" class="form-label">First Name</label>
                                    <div class="input-group">
                                        <span class="input-group-text"><i class="fas fa-user"></i></span>
                                        <input type="text" name="first_name" class="form-control" placeholder="First Name" value="<?php echo htmlspecialchars(isset($_POST['first_name']) ? $_POST['first_name'] : ''); ?>" required>
                                    </div>
                                </div>
                                <div class="col-md-4 mb-3">
                                    <label for="middle_name" class="form-label">Middle Name</label>
                                    <div class="input-group">
                                        <span class="input-group-text"><i class="fas fa-user"></i></span>
                                        <input type="text" name="middle_name" class="form-control" maxlength="50" placeholder="Full middle name" value="<?php echo htmlspecialchars(isset($_POST['middle_name']) ? $_POST['middle_name'] : ''); ?>">
                                    </div>
                                </div>
                                <div class="col-md-4 mb-3">
                                    <label for="last_name" class="form-label">Last Name</label>
                                    <div class="input-group">
                                        <span class="input-group-text"><i class="fas fa-user"></i></span>
                                        <input type="text" name="last_name" class="form-control" placeholder="Last Name" value="<?php echo htmlspecialchars(isset($_POST['last_name']) ? $_POST['last_name'] : ''); ?>" required>
                                    </div>
                                </div>
                            </div>
                            <div class="mb-3">
                                <label for="contact_number" class="form-label">Contact Number</label>
                                <div class="input-group">
                                    <span class="input-group-text"><i class="fas fa-phone"></i></span>
                     <input type="tel" name="contact_number" class="form-control" placeholder="09XXXXXXXXX"
                         inputmode="numeric"
                         pattern="^[0-9]{11}$"
                         minlength="11" maxlength="11"
                         oninput="this.value=this.value.replace(/\D/g,'').slice(0,11)"
                         title="Enter exactly 11 digits (e.g., 09XXXXXXXXX)"
                         value="<?php echo htmlspecialchars(isset($_POST['contact_number']) ? preg_replace('/[^0-9]/','', $_POST['contact_number']) : ''); ?>" required>
                                </div>
                                    <div class="form-text">Enter a valid Philippine mobile number (11 digits, e.g., 09XXXXXXXXX).</div>
                            </div>
                        </div>

                        <!-- Account Information -->
                        <div class="form-section">
                            <div class="section-title">
                                <i class="fas fa-key me-2"></i>Account Information
                            </div>
                            <div class="mb-3">
                                <label for="username" class="form-label">Username</label>
                                <div class="input-group">
                                    <span class="input-group-text"><i class="fas fa-at"></i></span>
                                    <input type="text" name="username" class="form-control" placeholder="Choose a username" value="<?php echo htmlspecialchars(isset($_POST['username']) ? $_POST['username'] : ''); ?>" required>
                                </div>
                                <div class="form-text">Username must be at least 3 characters long</div>
                            </div>
                            <div class="row">
                                <div class="col-md-6 mb-3">
                                    <label for="password" class="form-label">Password</label>
                                    <div class="input-group">
                                        <span class="input-group-text"><i class="fas fa-lock"></i></span>
                                        <input type="password" name="password" class="form-control" placeholder="Password" required>
                                    </div>
                                    <div class="form-text">Password must be at least 6 characters long</div>
                                </div>
                                <div class="col-md-6 mb-3">
                                    <label for="confirm_password" class="form-label">Confirm Password</label>
                                    <div class="input-group">
                                        <span class="input-group-text"><i class="fas fa-lock"></i></span>
                                        <input type="password" name="confirm_password" class="form-control" placeholder="Confirm Password" required>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <!-- Location Information -->
                        <div class="form-section">
                            <div class="section-title">
                                <i class="fas fa-map-marker-alt me-2"></i>Location Information
                            </div>
                            <div class="mb-3">
                                <label for="barangay" class="form-label">Barangay</label>
                                <select name="barangay" id="barangay" class="form-select" required>
                                    <option value="">Select Barangay</option>
                                    <?php foreach ($barangays as $brgy): ?>
                                        <option value="<?php echo htmlspecialchars($brgy); ?>" 
                                                <?php echo (isset($_POST['barangay']) && $_POST['barangay'] === $brgy) ? 'selected' : ''; ?>>
                                            <?php echo htmlspecialchars($brgy); ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="mb-3">
                                <label for="purok_name" class="form-label">Purok (Optional)</label>
                                <select name="purok_name" id="purok_name" class="form-select" disabled>
                                    <option value="">Select Barangay First</option>
                                </select>
                                <div class="form-text">If you know your purok, select it; otherwise leave blank.</div>
                            </div>
                                                        <div class="row">
                                                            <div class="col-md-4 mb-3">
                                                                <label for="age" class="form-label">Age</label>
                                                                <div class="input-group">
                                                                    <span class="input-group-text"><i class="fas fa-calendar"></i></span>
                                                                    <input type="number" name="age" class="form-control" min="1" max="120" value="<?php echo htmlspecialchars(isset($_POST['age']) ? $_POST['age'] : ''); ?>" required>
                                                                </div>
                                                            </div>
                                                            <div class="col-md-4 mb-3">
                                                                <label for="gender" class="form-label">Gender</label>
                                                                <select name="gender" class="form-select" required>
                                                                    <option value="">Select</option>
                                                                    <?php $gSel = $_POST['gender'] ?? ''; foreach(['Male','Female'] as $gOpt): ?>
                                                                        <option value="<?php echo $gOpt; ?>" <?php echo $gSel===$gOpt?'selected':''; ?>><?php echo $gOpt; ?></option>
                                                                    <?php endforeach; ?>
                                                                </select>
                                                            </div>
                                                            <div class="col-md-4 mb-3">
                                                                <label for="residency_type" class="form-label">Residency Type</label>
                                                                <select name="residency_type" id="residency_type" class="form-select" required onchange="toggleLandlord(this.value)">
                                                                        <option value="">Select type</option>
                                                                        <option value="Owner" <?php echo (isset($_POST['residency_type']) && $_POST['residency_type']==='Owner')?'selected':''; ?>>Owner</option>
                                                                        <option value="Renter" <?php echo (isset($_POST['residency_type']) && $_POST['residency_type']==='Renter')?'selected':''; ?>>Renter</option>
                                                                </select>
                                                                <div class="form-text">Tell us if you own or rent your property.</div>
                                                            </div>
                                                        </div>
                                                        <div class="mb-3" id="landlordField" style="display:none;">
                                                            <label for="landlord_name" class="form-label">Landlord Name (Required for Renters)</label>
                                                            <div class="input-group">
                                                                <span class="input-group-text"><i class="fas fa-user-tie"></i></span>
                                                                <input type="text" name="landlord_name" id="landlord_name" class="form-control" placeholder="Landlord Full Name" value="<?php echo htmlspecialchars(isset($_POST['landlord_name']) ? $_POST['landlord_name'] : ''); ?>">
                                                            </div>
                                                        </div>
                        </div>

                        <!-- Family Information -->
                        <div class="form-section">
                            <div class="section-title">
                                <i class="fas fa-users me-2"></i>Family Information
                            </div>
                            <div class="row">
                                <div class="col-md-6 mb-3">
                                    <label for="family_members" class="form-label">Number of Family Members</label>
                                    <div class="input-group">
                                        <span class="input-group-text"><i class="fas fa-users"></i></span>
                                        <input type="number" name="family_members" class="form-control" min="1" max="20" value="<?php echo htmlspecialchars(isset($_POST['family_members']) ? $_POST['family_members'] : '1'); ?>" required>
                                    </div>
                                    <div class="form-text">1 to 20 family members.</div>
                                </div>
                                <div class="col-md-6 mb-3">
                                    <label for="special_needs" class="form-label">Special Needs (Optional)</label>
                                    <div class="input-group">
                                        <span class="input-group-text"><i class="fas fa-heart"></i></span>
                                        <input type="number" name="special_needs" class="form-control" min="0" max="10" step="1" placeholder="0" value="<?php echo htmlspecialchars(isset($_POST['special_needs']) ? preg_replace('/[^0-9]/','', $_POST['special_needs']) : '0'); ?>" required>
                                    </div>
                                    <div class="form-text">E.g. PWD, Senior Citizen(s). 1-10</div>
    
                                </div>
                            </div>
                        </div>

                        <button type="submit" class="btn btn-primary-custom w-100 mb-3">
                            <i class="fas fa-user-plus me-2"></i>Create Account
                        </button>
                        
                        <div class="text-center">
                            <p class="text-muted mb-2">Already have an account?</p>
                            <a href="arco_userLogin.php" class="btn btn-outline-primary">
                                <i class="fas fa-sign-in-alt me-2"></i>Login Here
                            </a>
                        </div>
                    </form>
                </div>
            </div>
            
            <div class="text-center mt-4">
                <p class="text-white-50 small">
                    <i class="fas fa-shield-alt me-2"></i>
                    Secure Registration - Aid Relief Coordination Organization
                </p>
            </div>
        </div>
    </div>

        <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
        <script>
            function toggleLandlord(val){
                const fld=document.getElementById('landlordField');
                const inp=document.getElementById('landlord_name');
                if(!fld||!inp) return;
                if(val==='Renter'){ fld.style.display='block'; inp.required=true; }
                else { fld.style.display='none'; inp.required=false; }
            }
            document.addEventListener('DOMContentLoaded',()=>{ const sel=document.getElementById('residency_type'); if(sel) toggleLandlord(sel.value); });
                        // Dynamic purok loading
                        document.addEventListener('DOMContentLoaded',()=>{
                            const barangaySel = document.getElementById('barangay');
                            const purokSel = document.getElementById('purok_name');
                            function loadPuroks(brgy){
                                if(!purokSel) return; purokSel.innerHTML='<option value="">Loading Puroks...</option>'; purokSel.disabled=true;
                                fetch('../api/public_puroks_list.php?barangay='+encodeURIComponent(brgy))
                                    .then(r=>r.json())
                                    .then(data=>{
                                        purokSel.innerHTML='';
                                        const list = (data && data.ok && Array.isArray(data.puroks)) ? data.puroks : [];
                                        if(!list.length){ purokSel.innerHTML='<option value="">No Puroks (Optional)</option>'; }
                                        else {
                                            purokSel.innerHTML='<option value="">Select Purok (Optional)</option>' + list.map(p=>'<option value="'+p.replace(/"/g,'&quot;')+'">'+p+'</option>').join('');
                                        }
                                        purokSel.disabled=false;
                                        // Restore previous selection if form resubmitted
                                        const prev = '<?php echo htmlspecialchars($_POST['purok_name'] ?? '', ENT_QUOTES); ?>';
                                        if(prev){ [...purokSel.options].forEach(o=>{ if(o.value===prev) o.selected=true; }); }
                                    })
                                    .catch(()=>{ purokSel.innerHTML='<option value="">Error Loading Puroks</option>'; purokSel.disabled=false; });
                            }
                            if(barangaySel){
                                barangaySel.addEventListener('change',()=>{ const v=barangaySel.value.trim(); if(v){ loadPuroks(v); } else { purokSel.innerHTML='<option value="">Select Barangay First</option>'; purokSel.disabled=true; } });
                                // Initial load if barangay already selected
                                if(barangaySel.value.trim()){ loadPuroks(barangaySel.value.trim()); }
                            }
                        });
        </script>
</body>
</html>
