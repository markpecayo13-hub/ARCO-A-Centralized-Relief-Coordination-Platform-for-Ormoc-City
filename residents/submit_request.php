<?php
include("../dbconnect.php");
require_once __DIR__ . '/../includes/session_user.php';
require_resident();
require_once __DIR__ . '/../includes/csrf.php';
@include_once __DIR__ . '/../admin/includes/requests.php';

if (!isset($_SESSION['resident_username'])) { header("Location: ../Main Page/arco_userLogin.php"); exit(); }
$username = $_SESSION['resident_username'];

if (function_exists('ensure_barangay_requests_schema')) { ensure_barangay_requests_schema($conn); }

// Resolve barangay
$barangay = null;
if (function_exists('rq_column_exists')) {
        $brgyCol = rq_column_exists($conn, 'residents', 'barangay') ? 'barangay' : (rq_column_exists($conn, 'residents', 'barangay_name') ? 'barangay_name' : null);
        if ($brgyCol) { $st = $conn->prepare("SELECT `$brgyCol` AS barangay FROM residents WHERE username=? LIMIT 1"); if ($st) { $st->bind_param('s', $username); $st->execute(); $rs = $st->get_result(); if ($rs && ($row=$rs->fetch_assoc())) { $barangay = $row['barangay']; } } }
} else {
        $st = $conn->prepare("SELECT barangay FROM residents WHERE username=? LIMIT 1"); if ($st) { $st->bind_param('s', $username); $st->execute(); $rs=$st->get_result(); if ($rs && ($row=$rs->fetch_assoc())) { $barangay = $row['barangay']; } }
}

// Collect field errors for compact display
$fieldErrors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // CSRF check
    $csrf = isset($_POST['csrf_token']) ? $_POST['csrf_token'] : '';
    if (!csrf_validate($csrf)) { $error = 'Security check failed. Please refresh and try again.'; }
    else {
    // Basic submission throttling (1 request every 10 seconds per session)
    $now = time(); $last = isset($_SESSION['last_submit_at']) ? (int)$_SESSION['last_submit_at'] : 0;
    if ($now - $last < 10) { $error = 'You are submitting too quickly. Please wait a few seconds and try again.'; }
    else {
    $type = isset($_POST['request_type']) ? trim($_POST['request_type']) : '';
    $message = isset($_POST['message']) ? trim($_POST['message']) : '';
    // Sanitize and bound message length
    if (strlen($message) > 2000) { $message = substr($message, 0, 2000); }
    // Derive category server-side for safety
    $map = ['Food Supply' => 'Food', 'Medical Aid' => 'Medical', 'Rescue Request' => 'Rescue'];
    $category = isset($map[$type]) ? $map[$type] : 'Other';
    $severity = isset($_POST['severity']) ? trim($_POST['severity']) : '';
    // Whitelist request types and severities
    $allowedTypes = ['Food Supply','Medical Aid','Rescue Request','Other'];
    $allowedSeverity = ['','Low','Medium','High','Critical'];
    if (!in_array($type, $allowedTypes, true)) { $type = 'Other'; $category = 'Other'; }
    if (!in_array($severity, $allowedSeverity, true)) { $severity = ''; }

        $ok = false; $err = '';
    // Field-level errors
    if (!$barangay) { $fieldErrors['barangay'] = 'Barangay not resolved for your account.'; }
    if ($type === '') { $fieldErrors['request_type'] = 'Please select a request type.'; }
    if ($message === '') { $fieldErrors['message'] = 'Please describe your situation.'; }

    if (empty($fieldErrors)) {
                $status = 'Pending';
                $ins = $conn->prepare("INSERT INTO barangay_requests (barangay, request_type, message, status, username, created_by, category, severity, submitted_at) VALUES (?,?,?,?,?,?,?,?, NOW())");
                if ($ins) { $ins->bind_param('ssssssss', $barangay, $type, $message, $status, $username, $username, $category, $severity); $ok = $ins->execute(); }
                else { $err = $conn->error; }
    } else { $err = 'Please fix the highlighted fields.'; }

        if ($ok && $type === 'Rescue Request') {
                $teamResult = $conn->query("SELECT id FROM rescue_teams WHERE status='Active' ORDER BY id ASC LIMIT 1");
                $assigned_team_id = ($teamResult && ($tr = $teamResult->fetch_assoc())) ? (int)$tr['id'] : null;
                $insertEmergency = $conn->prepare("INSERT INTO emergency_requests (username, request_type, message, status, submitted_at, assigned_team_id) VALUES (?,?,?,'Pending', NOW(), ?)");
                if ($insertEmergency) { $insertEmergency->bind_param('sssi', $username, $type, $message, $assigned_team_id); $insertEmergency->execute(); }
        }

    if ($ok) { $_SESSION['last_submit_at'] = $now; $_SESSION['success'] = 'Request submitted successfully.'; header('Location: submit_request.php'); exit(); }
    else { $error = $err ? ('Failed to submit request: '.$err) : 'Failed to submit request.'; }
    }}
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Submit a Request - ARCO</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css" rel="stylesheet">
    <link href="../assets/css/app.css" rel="stylesheet">
</head>
<body>
    <nav class="navbar navbar-expand-lg sticky-top navbar-light bg-white shadow-sm">
        <div class="container">
            <a class="navbar-brand" href="resident_dashboard.php"><i class="fas fa-paper-plane me-2"></i>Submit a Request</a>
            <button class="navbar-toggler" type="button" data-bs-toggle="collapse" data-bs-target="#submitNav" aria-controls="submitNav" aria-expanded="false" aria-label="Toggle navigation">
                <span class="navbar-toggler-icon"></span>
            </button>
            <div class="collapse navbar-collapse" id="submitNav">
                <div class="ms-auto d-flex flex-column flex-lg-row gap-2 mt-3 mt-lg-0">
                    <a href="resident_dashboard.php" class="btn btn-outline-primary"><i class="fas fa-columns me-1"></i> Dashboard</a>
                    <a href="../Main Page/index.php" class="btn btn-outline-secondary"><i class="fas fa-home me-1"></i> Home</a>
                    <a href="../Main Page/arco_userLogout.php" class="btn btn-outline-danger"><i class="fas fa-sign-out-alt me-1"></i> Logout</a>
                </div>
            </div>
        </div>
    </nav>

    <div class="container py-4" style="max-width: 720px;">
        <?php if (isset($_SESSION['success'])): ?>
            <div class="alert alert-success alert-dismissible fade show" role="alert">
                <i class="fas fa-check-circle me-2"></i><?php echo $_SESSION['success']; unset($_SESSION['success']); ?>
                <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
            </div>
        <?php elseif (isset($error)): ?>
            <div class="alert alert-danger alert-dismissible fade show" role="alert">
                <i class="fas fa-exclamation-circle me-2"></i><?php echo htmlspecialchars($error); ?>
                <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
            </div>
        <?php endif; ?>

        <div class="card shadow-sm">
            <div class="card-body">
                <form method="POST" onsubmit="return handleSubmit(event)">
                    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(csrf_token()); ?>">
                    <div class="mb-3">
                        <label class="form-label">Type of Request</label>
                        <select name="request_type" id="request_type" class="form-select<?php echo isset($fieldErrors['request_type']) ? ' is-invalid' : ''; ?>" required onchange="setCategory(); handleRescuePrefill();">
                            <option value="">Select a request type...</option>
                            <optgroup label="Emergency Requests">
                                <option value="Food Supply" <?php echo (isset($_POST['request_type']) && $_POST['request_type']==='Food Supply')?'selected':''; ?>>Food Supply</option>
                                <option value="Medical Aid" <?php echo (isset($_POST['request_type']) && $_POST['request_type']==='Medical Aid')?'selected':''; ?>>Medical Aid</option>
                                <option value="Other" <?php echo (isset($_POST['request_type']) && $_POST['request_type']==='Other')?'selected':''; ?>>Other Emergency</option>
                            </optgroup>
                            <optgroup label="Rescue Request">
                                <option value="Rescue Request" <?php echo (isset($_POST['request_type']) && $_POST['request_type']==='Rescue Request')?'selected':''; ?>>Rescue Request</option>
                            </optgroup>
                        </select>
                        <?php if (isset($fieldErrors['request_type'])): ?><div class="invalid-feedback"><?php echo htmlspecialchars($fieldErrors['request_type']); ?></div><?php endif; ?>
                        <input type="hidden" name="category" id="category">
                    </div>

                    <div class="row g-3">
                        <div class="col-md-6">
                            <label class="form-label">Severity</label>
                            <select name="severity" class="form-select">
                                <?php $sev = isset($_POST['severity']) ? $_POST['severity'] : ''; ?>
                                <option value="" <?php echo $sev===''?'selected':''; ?>>Not specified</option>
                                <option value="Low" <?php echo $sev==='Low'?'selected':''; ?>>Low</option>
                                <option value="Medium" <?php echo $sev==='Medium'?'selected':''; ?>>Medium</option>
                                <option value="High" <?php echo $sev==='High'?'selected':''; ?>>High</option>
                                <option value="Critical" <?php echo $sev==='Critical'?'selected':''; ?>>Critical</option>
                            </select>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label">Barangay</label>
                            <input type="text" class="form-control" value="<?php echo htmlspecialchars($barangay ?: ''); ?>" disabled>
                        </div>
                    </div>

                    <div class="mb-3 mt-3">
                        <label class="form-label">Message / Description</label>
                        <textarea name="message" id="message" rows="4" class="form-control<?php echo isset($fieldErrors['message']) ? ' is-invalid' : ''; ?>" placeholder="Describe your situation..." required><?php echo isset($_POST['message']) ? htmlspecialchars($_POST['message']) : ''; ?></textarea>
                        <div class="d-flex justify-content-between small mt-1">
                            <span class="text-muted" id="messageCounter">0 / 2000</span>
                            <?php if (isset($fieldErrors['message'])): ?><span class="text-danger"><?php echo htmlspecialchars($fieldErrors['message']); ?></span><?php endif; ?>
                        </div>
                    </div>

                    <div class="d-grid">
                        <button type="submit" class="btn btn-success" id="submitBtn"><i class="fas fa-paper-plane me-1"></i> Submit</button>
                    </div>
                </form>
            </div>
        </div>

        <div class="text-center mt-3">
            <a href="resident_dashboard.php" class="text-decoration-none"><i class="fas fa-arrow-left me-1"></i>Back to Dashboard</a>
        </div>
    </div>

    <script>
        function setCategory() {
        const requestType = document.getElementById('request_type').value;
        const categoryField = document.getElementById('category');
        let category = 'Other';
        switch (requestType) {
            case 'Food Supply': category = 'Food'; break;
            case 'Medical Aid': category = 'Medical'; break;
            case 'Rescue Request': category = 'Rescue'; break;
        }
        categoryField.value = category;
    }
        // Rescue confirmation
        function handleRescuePrefill() {
                const type = document.getElementById('request_type').value;
                if (type === 'Rescue Request') {
                        const msg = document.getElementById('message');
                        if (msg && msg.value.trim() === '') {
                                msg.value = 'I need immediate rescue. Location: [your location]. People: [count]. Hazards: [describe].';
                        }
                }
        }
        // Double-submit prevention and rescue confirmation gate
        function handleSubmit(e) {
                const type = document.getElementById('request_type').value;
                if (type === 'Rescue Request') {
                        const modal = new bootstrap.Modal(document.getElementById('rescueConfirmModal'));
                        // Store event and show modal, then continue only on confirm
                        e.preventDefault();
                        window.__postForm = e.target;
                        modal.show();
                        return false;
                }
                disableAndSpin();
                return true;
        }
        function disableAndSpin() {
                var btn = document.getElementById('submitBtn');
                if (btn) { btn.disabled = true; btn.innerHTML = '<span class="spinner-border spinner-border-sm me-2"></span>Submitting…'; }
        }
        // Character counter and autosave
        (function(){
                const msg = document.getElementById('message');
                const counter = document.getElementById('messageCounter');
                const reqSel = document.getElementById('request_type');
                const sevSel = document.querySelector('select[name="severity"]');
                const KEY = 'submit_request_draft_v1';
                function updateCount(){ if (!msg || !counter) return; counter.textContent = (msg.value.length) + ' / 2000'; }
                function saveDraft(){ try {
                        const data = { t: reqSel ? reqSel.value : '', s: sevSel ? sevSel.value : '', m: msg ? msg.value : '' };
                        localStorage.setItem(KEY, JSON.stringify(data));
                } catch(_){}
                }
                function loadDraft(){ try {
                        const raw = localStorage.getItem(KEY); if (!raw) return; const d = JSON.parse(raw);
                        if (reqSel && d.t) { reqSel.value = d.t; }
                        if (sevSel && (typeof d.s === 'string')) { sevSel.value = d.s; }
                        if (msg && d.m) { msg.value = d.m; }
                        setCategory(); handleRescuePrefill(); updateCount();
                } catch(_){}
                }
                document.addEventListener('DOMContentLoaded', function(){ loadDraft(); updateCount(); });
                if (msg) { msg.addEventListener('input', function(){ updateCount(); saveDraft(); if (msg.value.length > 2000) { msg.value = msg.value.substring(0,2000); updateCount(); } }); }
                if (reqSel) { reqSel.addEventListener('change', function(){ setCategory(); handleRescuePrefill(); saveDraft(); }); }
                if (sevSel) { sevSel.addEventListener('change', saveDraft); }
                window.addEventListener('beforeunload', saveDraft);
        })();
    </script>
    
        <!-- Rescue Confirmation Modal -->
        <div class="modal fade" id="rescueConfirmModal" tabindex="-1" aria-hidden="true">
            <div class="modal-dialog">
                <div class="modal-content">
                    <div class="modal-header">
                        <h5 class="modal-title"><i class="fas fa-triangle-exclamation text-danger me-2"></i>Confirm Rescue Request</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                    </div>
                    <div class="modal-body">
                        <p>Please confirm that this is an immediate rescue situation. If this is a medical or supply need, choose a different type for faster handling.</p>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                        <button type="button" class="btn btn-danger" id="confirmRescueBtn">Yes, submit rescue</button>
                    </div>
                </div>
            </div>
        </div>
        <script>
            document.addEventListener('DOMContentLoaded', function(){
                const btn = document.getElementById('confirmRescueBtn');
                if (btn) {
                    btn.addEventListener('click', function(){
                        const modalEl = document.getElementById('rescueConfirmModal');
                        const inst = bootstrap.Modal.getInstance(modalEl);
                        if (inst) inst.hide();
                        disableAndSpin();
                        if (window.__postForm) { window.__postForm.submit(); }
                    });
                }
            });
        </script>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>
