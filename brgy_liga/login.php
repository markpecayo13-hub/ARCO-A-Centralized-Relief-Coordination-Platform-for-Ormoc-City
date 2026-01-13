<?php
require_once __DIR__ . '/includes/session.php'; // ensures ARCO_LIGA session
require_once '../dbconnect.php';
require_once '../includes/csrf.php';

// If already logged in, go to dashboard
if (liga_logged_in()) {
    header('Location: /ARCO/brgy_liga/dashboard.php');
    exit();
}

$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_validate(isset($_POST['csrf_token']) ? $_POST['csrf_token'] : '')) {
        $error = 'Invalid session token. Please refresh and try again.';
    } else {
        $username = isset($_POST['username']) ? trim($_POST['username']) : '';
        $password = isset($_POST['password']) ? $_POST['password'] : '';

        if ($stmt = $conn->prepare('SELECT id, username, password, full_name, barangay_name, status FROM brgyliga WHERE username = ?')) {
            $stmt->bind_param('s', $username);
            $stmt->execute();
            $res = $stmt->get_result();
            if ($res && $res->num_rows === 1) {
                $user = $res->fetch_assoc();
                if ($user['status'] === 'Active' && password_verify($password, $user['password'])) {
                    // Standardize session keys
                  session_regenerate_id(true);
                    $_SESSION['brgy_id'] = $user['id'];
                    $_SESSION['brgy_username'] = $user['username'];
                    $_SESSION['brgyliga_username'] = $user['username']; // legacy compatibility
                    $_SESSION['brgy_role'] = 'brgy_liga';
                    $_SESSION['brgy_name'] = $user['full_name'];
                    $_SESSION['brgy_barangay'] = $user['barangay_name'];
                    $_SESSION['last_activity'] = time();
                  // Proactively clear any default PHP session (resident/admin) cookie to avoid cross-role bleed
                  if (isset($_COOKIE['PHPSESSID'])) {
                    setcookie('PHPSESSID','', time()-42000, '/');
                  }
                    header('Location: /ARCO/brgy_liga/dashboard.php');
                    exit();
                } else {
                    $error = 'Invalid credentials or inactive account.';
                }
            } else {
                $error = 'Invalid credentials.';
            }
            $stmt->close();
        } else {
            $error = 'Database error.';
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0" />
  <title>Barangay LIGA Login</title>
  <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet" />
  <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css" rel="stylesheet" />
  <link href="../assets/css/app.css" rel="stylesheet" />
  <style>
    :root { --primary-color:#667eea; --secondary-color:#764ba2; }
    body { min-height:100vh; display:flex; align-items:center; justify-content:center; background: linear-gradient(135deg,var(--primary-color),var(--secondary-color)); font-family:'Segoe UI',Tahoma,Geneva,Verdana,sans-serif; }
    .login-wrapper { width:100%; max-width:480px; padding:1.5rem; }
    .card { border:0; border-radius:20px; box-shadow:0 15px 35px rgba(0,0,0,.15); backdrop-filter:blur(6px); }
    .brand-title { font-weight:700; font-size:1.75rem; background:linear-gradient(135deg,var(--primary-color),var(--secondary-color)); -webkit-background-clip:text; -webkit-text-fill-color:transparent; background-clip:text; }
    .subtitle { color:#6c757d; }
    .form-control { border-radius:14px; }
    .btn-primary { background:linear-gradient(135deg,var(--primary-color),var(--secondary-color)); border:0; border-radius:14px; font-weight:600; }
    .btn-primary:hover { filter:brightness(1.05); box-shadow:0 8px 24px rgba(102,126,234,.35); }
    .back-home { position:absolute; top:16px; left:16px; color:#fff; text-decoration:none; font-size:.95rem; display:inline-flex; align-items:center; gap:.5rem; }
    .back-home:hover { color:#e8e8e8; }
    .copyright-note { font-size:.7rem; color:#fff; opacity:.8; text-align:center; margin-top:1.25rem; }
    @media (max-width:575.98px){ .login-wrapper{padding:.75rem;} .card{border-radius:16px;} }
  </style>
  </head>
<body>
  <a class="back-home" href="../Main Page/index.php"><i class="fa fa-arrow-left"></i>Home</a>
  <div class="login-wrapper mx-auto">
    <div class="card p-4 p-md-5">
      <div class="text-center mb-4">
        <div class="brand-title mb-1"><i class="fa fa-landmark me-2"></i>Barangay LIGA</div>
        <div class="subtitle small">Secure access for authorized officials</div>
      </div>
          <?php if (!empty($error)) : ?>
          <div class="alert alert-danger py-2"><?= htmlspecialchars($error) ?></div>
          <?php endif; ?>
          <form method="POST" class="needs-validation" novalidate>
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrf_token()) ?>" />
            <div class="mb-3">
              <label class="form-label">Username</label>
              <input type="text" class="form-control" name="username" required />
            </div>
            <div class="mb-4">
              <label class="form-label">Password</label>
              <input type="password" class="form-control" name="password" required />
            </div>
            <button type="submit" class="btn btn-primary w-100"><i class="fa fa-right-to-bracket me-2"></i>Log in</button>
          </form>
      <div class="mt-3 text-center small text-muted">Accounts provisioned by Admin (Manage Barangay LIGA).</div>
    </div>
    <div class="copyright-note">&copy; <?= date('Y') ?> ARCO System • Secure Session Isolation Enabled</div>
  </div>
  <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>
