<?php
require_once __DIR__ . '/session.php';

// If already logged in, redirect to dashboard or intended page
if (is_admin_logged_in()) {
    admin_safe_redirect($_GET['redirect'] ?? 'dashboard.php');
}

$error = '';
$success = '';

// Handle different message types
if (isset($_GET['timeout']) && $_GET['timeout'] == '1') {
    $error = "Your session has expired. Please log in again.";
}

if (isset($_GET['logout']) && $_GET['logout'] == 'success') {
    $success = "You have been logged out successfully.";
}

if (isset($_GET['security']) && $_GET['security'] == '1') {
    $error = "Security check failed. Please log in again.";
}

if (isset($_GET['unauthorized']) && $_GET['unauthorized'] == '1') {
    $error = "You don't have permission to access the admin area.";
}

// Handle login form submission
if ($_SERVER['REQUEST_METHOD'] == 'POST') {
    // Simple throttling
    if (!can_attempt_login()) {
        $error = "Too many attempts. Please wait a moment and try again.";
    } else {
        $username = trim($_POST['username'] ?? '');
        $password = $_POST['password'] ?? '';
        $token = $_POST['csrf_token'] ?? '';
        
        // Basic validation
        if (empty($username) || empty($password)) {
            $error = "Please enter both username and password.";
        } elseif (!csrf_validate($token)) {
            $error = "Security check failed. Please refresh and try again.";
        } else {
            try {
                // Check credentials against database
                $stmt = $conn->prepare("SELECT id, username, password, role FROM admin_users WHERE username = ?");
                $stmt->bind_param("s", $username);
                $stmt->execute();
                $result = $stmt->get_result();

                if ($result->num_rows === 1) {
                    $admin = $result->fetch_assoc();
                    
                    // Verify password (supports both hashed and plain text for backwards compatibility)
                    $password_valid = false;
                    if (password_verify($password, $admin['password'])) {
                        $password_valid = true;
                    } elseif ($admin['password'] === $password) {
                        // Plain text password - should be hashed in production
                        $password_valid = true;
                    }
                    
                    if ($password_valid) {
                        // Successful login
                        if (admin_login($admin['id'], $admin['username'], $admin['role'])) {
                            // Determine redirect location
                            $redirect = $_POST['redirect'] ?? $_GET['redirect'] ?? 'dashboard.php';
                            admin_safe_redirect($redirect);
                        } else {
                            $error = "Failed to create session. Please try again.";
                        }
                    } else {
                        $error = "Invalid username or password.";
                        record_login_attempt();
                        error_log("Failed login attempt for username: $username from " . ($_SERVER['REMOTE_ADDR'] ?? 'unknown'));
                    }
                } else {
                    $error = "Invalid username or password.";
                    record_login_attempt();
                    error_log("Failed login attempt for username: $username from " . ($_SERVER['REMOTE_ADDR'] ?? 'unknown'));
                }
                $stmt->close();
            } catch (Exception $e) {
                $error = "Login system temporarily unavailable. Please try again later.";
                error_log("Login error: " . $e->getMessage());
            }
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Admin Login - ARCO</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css" rel="stylesheet">
    <style>
        body {
            background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
            min-height: 100vh;
            display: flex;
            align-items: center;
            font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif;
        }
        .login-container {
            max-width: 450px;
            margin: 0 auto;
        }
        .card {
            border: none;
            border-radius: 20px;
            box-shadow: 0 20px 40px rgba(0, 0, 0, 0.15);
            backdrop-filter: blur(10px);
            background: rgba(255, 255, 255, 0.95);
        }
        .logo-section {
            background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
            color: white;
            border-radius: 20px 20px 0 0;
            padding: 2rem;
            text-align: center;
        }
        .logo-text {
            font-size: 2.5rem;
            font-weight: bold;
            margin-bottom: 0.5rem;
        }
        .logo-subtitle {
            font-size: 0.9rem;
            opacity: 0.9;
            margin: 0;
        }
        .form-section {
            padding: 2.5rem;
        }
        .form-title {
            color: #333;
            font-weight: 600;
            margin-bottom: 1.5rem;
            text-align: center;
        }
        .form-control {
            border-radius: 12px;
            border: 2px solid #e3e6f0;
            padding: 12px 20px;
            font-size: 15px;
            transition: all 0.3s ease;
        }
        .form-control:focus {
            border-color: #667eea;
            box-shadow: 0 0 0 0.2rem rgba(102, 126, 234, 0.25);
        }
        .input-group-text {
            border-radius: 12px 0 0 12px;
            background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
            border: 2px solid #667eea;
            color: white;
            width: 50px;
            justify-content: center;
        }
        .input-group .form-control {
            border-radius: 0 12px 12px 0;
            border-left: none;
        }
        .btn-login {
            background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
            border: none;
            border-radius: 12px;
            padding: 12px 24px;
            font-weight: 600;
            font-size: 16px;
            transition: all 0.3s ease;
            width: 100%;
        }
        .btn-login:hover {
            transform: translateY(-2px);
            box-shadow: 0 8px 25px rgba(102, 126, 234, 0.3);
        }
        .alert {
            border-radius: 12px;
            border: none;
            font-size: 14px;
        }
        .alert-success {
            background: linear-gradient(135deg, #28a745 0%, #20c997 100%);
            color: white;
        }
        .alert-danger {
            background: linear-gradient(135deg, #dc3545 0%, #fd7e14 100%);
            color: white;
        }
        .security-note {
            text-align: center;
            margin-top: 1.5rem;
            color: #6c757d;
            font-size: 13px;
        }
        .floating-elements {
            position: absolute;
            width: 100%;
            height: 100%;
            overflow: hidden;
            z-index: -1;
        }
        .floating-elements::before,
        .floating-elements::after {
            content: '';
            position: absolute;
            width: 200px;
            height: 200px;
            border-radius: 50%;
            background: rgba(255, 255, 255, 0.1);
        }
        .floating-elements::before {
            top: -100px;
            left: -100px;
            animation: float 6s ease-in-out infinite;
        }
        .floating-elements::after {
            bottom: -100px;
            right: -100px;
            animation: float 6s ease-in-out infinite reverse;
        }
        @keyframes float {
            0%, 100% { transform: translateY(0px); }
            50% { transform: translateY(-20px); }
        }
    </style>
</head>
<body>
    <div class="floating-elements"></div>
    
    <div class="container">
        <div class="login-container">
            <div class="card">
                <div class="logo-section">
                    <div class="logo-text">
                        <i class="fas fa-hands-helping me-2"></i>ARCO
                    </div>
                    <p class="logo-subtitle">Aid Relief Coordination Organization</p>
                </div>
                
                <div class="form-section">
                    <h4 class="form-title">Admin Login</h4>

                    <!-- Success Message -->
                    <?php if (!empty($success)): ?>
                    <div class="alert alert-success" role="alert">
                        <i class="fas fa-check-circle me-2"></i><?php echo htmlspecialchars($success); ?>
                    </div>
                    <?php endif; ?>

                    <!-- Error Message -->
                    <?php if (!empty($error)): ?>
                    <div class="alert alert-danger" role="alert">
                        <i class="fas fa-exclamation-circle me-2"></i><?php echo htmlspecialchars($error); ?>
                    </div>
                    <?php endif; ?>

                    <!-- Login Form -->
                    <form method="POST" action="" autocomplete="on">
                        <!-- Hidden fields: CSRF + redirect -->
                        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(csrf_token()); ?>">
                        <?php if (isset($_GET['redirect'])): ?>
                        <input type="hidden" name="redirect" value="<?php echo htmlspecialchars($_GET['redirect']); ?>">
                        <?php endif; ?>
                        
                        <div class="mb-3">
                            <label for="username" class="form-label">Username</label>
                            <div class="input-group">
                                <span class="input-group-text"><i class="fas fa-user"></i></span>
                                <input type="text" name="username" id="username" class="form-control" 
                                       placeholder="Enter your username" autocomplete="username" 
                                       value="<?php echo htmlspecialchars($_POST['username'] ?? ''); ?>" required>
                            </div>
                        </div>

                        <div class="mb-4">
                            <label for="password" class="form-label">Password</label>
                            <div class="input-group">
                                <span class="input-group-text"><i class="fas fa-lock"></i></span>
                                <input type="password" name="password" id="password" class="form-control" 
                                       placeholder="Enter your password" autocomplete="current-password" required>
                            </div>
                        </div>

                        <button type="submit" class="btn btn-primary btn-login">
                            <i class="fas fa-sign-in-alt me-2"></i>Access Admin Dashboard
                        </button>
                    </form>
                    
                    <div class="security-note">
                        <i class="fas fa-shield-alt me-1"></i>
                        Secure Administrative Access Portal
                    </div>
                </div>
            </div>
        </div>
    </div>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
    <script>
        // Focus on username field when page loads
        document.addEventListener('DOMContentLoaded', function() {
            document.getElementById('username').focus();
        });
        
        // Add some interactive effects
        document.querySelector('.btn-login').addEventListener('mouseenter', function() {
            this.style.transform = 'translateY(-2px)';
        });
        
        document.querySelector('.btn-login').addEventListener('mouseleave', function() {
            this.style.transform = 'translateY(0)';
        });
    </script>
</body>
</html>