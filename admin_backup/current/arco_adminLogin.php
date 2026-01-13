<?php
require_once '../dbconnect.php';
require_once 'session_management.php';

// Initialize session manager
$sessionManager = new SessionManager($conn);

// Check if already logged in
if ($sessionManager->validateSession()) {
    header("Location: dashboard_spa.php");
    exit();
}

$error = '';
$success = '';

// Only show timeout message if it's an actual timeout, not just a URL parameter
<?php
// Start session and DB connection first
require_once __DIR__ . '/../admin/session.php';

// If already logged in, redirect to dashboard
if (isset($_SESSION['admin_logged_in']) && $_SESSION['admin_logged_in'] === true) {
        header('Location: dashboard.php');
        exit;
}

require_once __DIR__ . '/../admin/includes/header.php';

// Simple login form. Uses admin_users table in DB. Passwords expected to be plaintext or hashed according to your DB.
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $username = trim($_POST['username'] ?? '');
        $password = $_POST['password'] ?? '';
        if ($username === '' || $password === '') {
                $error = 'Please enter username and password.';
        } else {
                $stmt = $conn->prepare('SELECT id, username, password FROM admin_users WHERE username = ? LIMIT 1');
                $stmt->bind_param('s', $username);
                $stmt->execute();
                $res = $stmt->get_result();
                if ($row = $res->fetch_assoc()) {
                        $dbpass = $row['password'];
                        // If your DB has hashed passwords, use password_verify
                        if ($dbpass === $password || password_verify($password, $dbpass)) {
                                admin_login($row['id'], $row['username']);
                                header('Location: dashboard.php');
                                exit;
                        }
                }
                $error = 'Invalid username or password';
        }
}
?>
<div class="row justify-content-center">
    <div class="col-md-5">
        <h2>Admin Login</h2>
        <?php if (!empty($error)): ?>
            <div class="alert alert-danger"><?php echo htmlspecialchars($error); ?></div>
        <?php endif; ?>
        <form method="post" action="">
            <div class="mb-3">
                <label class="form-label">Username</label>
                <input type="text" name="username" class="form-control" required>
            </div>
            <div class="mb-3">
                <label class="form-label">Password</label>
                <input type="password" name="password" class="form-control" required>
            </div>
            <button class="btn btn-primary">Login</button>
        </form>
    </div>
</div>
<?php require_once __DIR__ . '/../admin/includes/footer.php'; ?>
if (isset($_GET['logout']) && $_GET['logout'] == 'success') {
