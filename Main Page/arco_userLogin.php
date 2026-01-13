<?php
session_start();
require_once '../dbconnect.php';

// Check if user is already logged in
if (isset($_SESSION['resident_id']) && isset($_SESSION['resident_role'])) {
    header("Location: ../residents/resident_dashboard.php");
    exit();
}

if (isset($_SESSION['brgy_id']) && isset($_SESSION['brgy_role'])) {
    header("Location: ../brgy_liga/dashboard.php");
    exit();
}

// Simple session-based throttling for resident logins
function resident_can_attempt_login($username) {
    $key = 'resident_login_'.$username;
    $now = time();
    $rec = $_SESSION[$key] ?? ['attempts'=>0,'locked_until'=>0,'last'=>0];
    if ($rec['locked_until'] > $now) {
        return [false, $rec['locked_until'] - $now];
    }
    return [true, 0];
}
function resident_record_login_attempt($username, $success) {
    $key = 'resident_login_'.$username;
    $now = time();
    $rec = $_SESSION[$key] ?? ['attempts'=>0,'locked_until'=>0,'last'=>0];
    if ($success) { $_SESSION[$key] = ['attempts'=>0,'locked_until'=>0,'last'=>$now]; return; }
    // failed
    $rec['attempts'] = (int)$rec['attempts'] + 1;
    $rec['last'] = $now;
    if ($rec['attempts'] >= 5) { // lock for 60s
        $rec['locked_until'] = $now + 60;
        $rec['attempts'] = 0; // reset after lock
    }
    $_SESSION[$key] = $rec;
}

// Login handling
if ($_SERVER['REQUEST_METHOD'] == 'POST') {
    $login_type = isset($_POST['login_type']) ? $_POST['login_type'] : 'resident';
    $username = $_POST['username'];
    $password = $_POST['password'];
    
    if ($login_type === 'resident') {
        // Check throttle first
        list($can, $wait) = resident_can_attempt_login($username);
        if (!$can) {
            $error = "Too many failed attempts. Please try again in ".$wait." seconds.";
        } else {
        // Resident login
        $stmt = $conn->prepare("SELECT id, username, password, first_name, last_name, status FROM residents WHERE username = ?");
        $stmt->bind_param("s", $username);
        $stmt->execute();
        $result = $stmt->get_result();
        
        if ($result->num_rows === 1) {
            $user = $result->fetch_assoc();
            
            if (password_verify($password, $user['password'])) {
                if ($user['status'] === 'Active') {
                    resident_record_login_attempt($username, true);
                    // Harden: rotate session id and isolate roles
                    session_regenerate_id(true);
                    $_SESSION['resident_id'] = $user['id'];
                    $_SESSION['resident_username'] = $user['username'];
                    $_SESSION['resident_role'] = 'resident';
                    $_SESSION['resident_name'] = $user['first_name'] . ' ' . $user['last_name'];
                    $_SESSION['last_activity'] = time();
                    // Proactively clear any LIGA session cookie to prevent role confusion
                    if (isset($_COOKIE['ARCO_LIGA'])) {
                        setcookie('ARCO_LIGA', '', time()-42000, '/ARCO');
                    }
                    
                    header("Location: ../residents/resident_dashboard.php");
                    exit();
                } else {
                    resident_record_login_attempt($username, false);
                    $error = "Your account is inactive. Please contact your barangay office.";
                }
            } else {
                resident_record_login_attempt($username, false);
                $error = "Invalid username or password!";
            }
        } else {
            resident_record_login_attempt($username, false);
            $error = "Invalid username or password!";
        }
        }
    } else {
        // Barangay LIGA login (isolate into dedicated ARCO_LIGA session)
        $stmt = $conn->prepare("SELECT id, username, password, full_name, barangay_name, status FROM brgyliga WHERE username = ?");
        $stmt->bind_param("s", $username);
        $stmt->execute();
        $result = $stmt->get_result();
        
        if ($result->num_rows === 1) {
            $user = $result->fetch_assoc();
            
            if (password_verify($password, $user['password'])) {
                if ($user['status'] === 'Active') {
                    // 1) Tear down default session to avoid cross-role leakage
                    $_SESSION = [];
                    if (ini_get('session.use_cookies')) {
                        $params = session_get_cookie_params();
                        setcookie(session_name(), '', time() - 42000, $params['path'], $params['domain'], $params['secure'], $params['httponly']);
                    }
                    session_destroy();
                    
                    // 2) Start isolated LIGA session and set credentials
                    $secure = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (isset($_SERVER['SERVER_PORT']) && $_SERVER['SERVER_PORT'] == 443);
                    session_name('ARCO_LIGA');
                    // Align cookie path to app root
                    session_set_cookie_params(0, '/ARCO', '', $secure, true);
                    session_start();
                    session_regenerate_id(true);
                    $_SESSION['brgy_id'] = $user['id'];
                    $_SESSION['brgy_username'] = $user['username'];
                    $_SESSION['brgyliga_username'] = $user['username']; // legacy compat for liga pages
                    $_SESSION['brgy_role'] = 'brgy_liga';
                    $_SESSION['brgy_name'] = $user['full_name'];
                    $_SESSION['brgy_barangay'] = $user['barangay_name'];
                    $_SESSION['last_activity'] = time();
                    
                    // 3) Redirect to LIGA dashboard
                    header("Location: ../brgy_liga/dashboard.php");
                    exit();
                } else {
                    $error = "Your account is inactive. Please contact the administrator.";
                }
            } else {
                $error = "Invalid username or password!";
            }
        } else {
            $error = "Invalid username or password!";
        }
    }
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Login - ARCO</title>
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
        
        .form-control {
            border-radius: 15px;
            border: 1px solid #e3e6f0;
            padding: 12px 15px;
        }
        
        .input-group-text {
            border-radius: 15px 0 0 15px;
            background-color: #f8f9fc;
            border: 1px solid #e3e6f0;
        }
        
        .login-type-selector {
            background: #f8f9fc;
            border-radius: 15px;
            padding: 10px;
            margin-bottom: 20px;
        }
        
        .login-type-selector .form-check-input:checked {
            background-color: var(--primary-color);
            border-color: var(--primary-color);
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
    </style>
</head>
<body>
    <a href="index.php" class="back-home">
        <i class="fas fa-arrow-left me-2"></i>Back to Home
    </a>
    
    <div class="container">
        <div class="login-container">
            <div class="card shadow">
                <div class="card-body p-5">
                    <div class="logo-text">
                        <i class="fas fa-hands-helping me-2"></i>ARCO
                    </div>
                    <h4 class="text-center mb-4 text-gray-900">Welcome Back</h4>
                    
                    <!-- Login Type Selector -->
                    <div class="login-type-selector">
                        <div class="row">
                            <div class="col-6">
                                <div class="form-check">
                                    <input class="form-check-input" type="radio" name="login_type_display" id="resident_type" value="resident" checked>
                                    <label class="form-check-label fw-bold" for="resident_type">
                                        <i class="fas fa-users me-2"></i>Resident
                                    </label>
                                </div>
                            </div>
                            <div class="col-6">
                                <div class="form-check">
                                    <input class="form-check-input" type="radio" name="login_type_display" id="brgy_type" value="brgy_liga">
                                    <label class="form-check-label fw-bold" for="brgy_type">
                                        <i class="fas fa-building me-2"></i>Barangay
                                    </label>
                                </div>
                            </div>
                        </div>
                    </div>

                    <!-- Login Form -->
                    <form method="POST" action="">
                        <input type="hidden" name="login_type" id="login_type" value="resident">
                        
                        <div class="mb-3">
                            <label for="username" class="form-label">Username</label>
                            <div class="input-group">
                                <span class="input-group-text"><i class="fas fa-user"></i></span>
                                <input type="text" name="username" class="form-control" placeholder="Enter your username" required>
                            </div>
                        </div>

                        <div class="mb-4">
                            <label for="password" class="form-label">Password</label>
                            <div class="input-group">
                                <span class="input-group-text"><i class="fas fa-lock"></i></span>
                                <input type="password" name="password" class="form-control" placeholder="Enter your password" required>
                            </div>
                        </div>

                        <!-- Error Message -->
                        <?php if (isset($error)): ?>
                        <div class="alert alert-danger" role="alert">
                            <i class="fas fa-exclamation-circle me-2"></i><?php echo htmlspecialchars($error); ?>
                        </div>
                        <?php endif; ?>

                        <button type="submit" class="btn btn-primary-custom w-100 mb-3">
                            <i class="fas fa-sign-in-alt me-2"></i>Login to ARCO
                        </button>
                        
                        <div class="text-center">
                            <p class="text-muted mb-2">Don't have an account?</p>
                            <a href="arco_userRegister.php" class="btn btn-outline-primary">
                                <i class="fas fa-user-plus me-2"></i>Register Now
                            </a>
                        </div>
                    </form>
                </div>
            </div>
            
            <div class="text-center mt-4">
                <div class="row">
                    <div class="col-12">
                        <p class="text-white-50 small">
                            <i class="fas fa-shield-alt me-2"></i>
                            Secure Login - Aid Relief Coordination Organization
                        </p>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
    <script>
        // Handle login type selection
        document.querySelectorAll('input[name="login_type_display"]').forEach(radio => {
            radio.addEventListener('change', function() {
                document.getElementById('login_type').value = this.value;
            });
        });
    </script>
</body>
</html>
