<?php
/**
 * Admin Directory Index
 * Shows directory listing and admin panel access
 */

// Enable error reporting for debugging
error_reporting(E_ALL);
ini_set('display_errors', 1);

try {
    // Include session management
    require_once 'session.php';
    
    // Check if user specifically wants to access admin panel
    if (isset($_GET['access']) && $_GET['access'] === 'admin') {
        if (is_admin_logged_in()) {
            header('Location: dashboard.php');
            exit();
        } else {
            header('Location: login.php');
            exit();
        }
    }
    
    // Show directory listing and admin access options
    $admin_logged_in = is_admin_logged_in();
    $admin_info = $admin_logged_in ? get_admin_info() : null;
    
} catch (Exception $e) {
    $error_message = $e->getMessage();
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Admin Directory - ARCO</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css" rel="stylesheet">
    <style>
        body {
            background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
            min-height: 100vh;
            font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif;
        }
        .container {
            padding-top: 2rem;
        }
        .card {
            border: none;
            border-radius: 15px;
            box-shadow: 0 10px 30px rgba(0, 0, 0, 0.1);
        }
        .file-icon {
            width: 24px;
            text-align: center;
        }
        .file-link {
            text-decoration: none;
            color: #333;
            padding: 8px 12px;
            border-radius: 5px;
            transition: background-color 0.2s;
        }
        .file-link:hover {
            background-color: #f8f9fa;
            color: #007bff;
        }
        .admin-status {
            background: rgba(255, 255, 255, 0.1);
            backdrop-filter: blur(10px);
            border: 1px solid rgba(255, 255, 255, 0.2);
            border-radius: 10px;
            color: white;
            margin-bottom: 2rem;
        }
    </style>
</head>
<body>
    <div class="container">
        <div class="row justify-content-center">
            <div class="col-lg-8">
                <!-- Admin Status Card -->
                <div class="card admin-status">
                    <div class="card-body text-center">
                        <h4><i class="fas fa-cog me-2"></i>ARCO Admin Directory</h4>
                        <?php if (isset($error_message)): ?>
                            <div class="alert alert-warning">
                                <strong>Notice:</strong> <?php echo htmlspecialchars($error_message); ?>
                            </div>
                        <?php elseif ($admin_logged_in): ?>
                            <p class="mb-2">
                                <i class="fas fa-user-check text-success me-2"></i>
                                Logged in as: <strong><?php echo htmlspecialchars($admin_info['username']); ?></strong>
                                (<?php echo htmlspecialchars($admin_info['role']); ?>)
                            </p>
                            <a href="?access=admin" class="btn btn-light btn-sm me-2">
                                <i class="fas fa-tachometer-alt me-1"></i>Go to Dashboard
                            </a>
                            <a href="logout.php" class="btn btn-outline-light btn-sm">
                                <i class="fas fa-sign-out-alt me-1"></i>Logout
                            </a>
                        <?php else: ?>
                            <p class="mb-2">
                                <i class="fas fa-lock text-warning me-2"></i>
                                Not logged in to admin panel
                            </p>
                            <a href="login.php" class="btn btn-light btn-sm">
                                <i class="fas fa-sign-in-alt me-1"></i>Admin Login
                            </a>
                        <?php endif; ?>
                    </div>
                </div>

                <!-- Directory Listing Card -->
                <div class="card">
                    <div class="card-header">
                        <h5 class="mb-0">
                            <i class="fas fa-folder-open me-2"></i>Admin Directory Contents
                        </h5>
                    </div>
                    <div class="card-body">
                        <div class="row">
                            <!-- Parent Directory -->
                            <div class="col-12">
                                <a href="../" class="file-link d-flex align-items-center mb-2">
                                    <i class="fas fa-level-up-alt file-icon me-3"></i>
                                    <span>Parent Directory</span>
                                </a>
                            </div>
                            
                            <?php
                            // Get directory contents
                            $admin_dir = __DIR__;
                            $files = scandir($admin_dir);
                            
                            foreach ($files as $file) {
                                if ($file === '.' || $file === '..') continue;
                                
                                $file_path = $admin_dir . '/' . $file;
                                $is_dir = is_dir($file_path);
                                $file_size = $is_dir ? '-' : number_format(filesize($file_path) / 1024, 1) . ' KB';
                                $icon = $is_dir ? 'fas fa-folder text-warning' : 'fas fa-file text-primary';
                                
                                echo '<div class="col-12">';
                                echo '<a href="' . htmlspecialchars($file) . '" class="file-link d-flex align-items-center justify-content-between mb-2">';
                                echo '<div class="d-flex align-items-center">';
                                echo '<i class="' . $icon . ' file-icon me-3"></i>';
                                echo '<span>' . htmlspecialchars($file) . '</span>';
                                echo '</div>';
                                echo '<small class="text-muted">' . $file_size . '</small>';
                                echo '</a>';
                                echo '</div>';
                            }
                            ?>
                        </div>
                    </div>
                </div>

                <!-- Quick Actions -->
                <div class="card mt-3">
                    <div class="card-header">
                        <h6 class="mb-0">
                            <i class="fas fa-bolt me-2"></i>Quick Actions
                        </h6>
                    </div>
                    <div class="card-body">
                        <div class="row">
                            <div class="col-md-4 mb-2">
                                <a href="test.php" class="btn btn-outline-info btn-sm w-100">
                                    <i class="fas fa-vial me-1"></i>System Test
                                </a>
                            </div>
                            <div class="col-md-4 mb-2">
                                <a href="create_test_admin.php" class="btn btn-outline-warning btn-sm w-100">
                                    <i class="fas fa-user-plus me-1"></i>Create Test Admin
                                </a>
                            </div>
                            <div class="col-md-4 mb-2">
                                <a href="../Main Page/" class="btn btn-outline-secondary btn-sm w-100">
                                    <i class="fas fa-home me-1"></i>Main Page
                                </a>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
</body>
</html>