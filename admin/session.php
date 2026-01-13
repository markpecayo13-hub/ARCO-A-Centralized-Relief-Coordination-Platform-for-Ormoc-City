<?php
// Robust session management for admin users
require_once __DIR__ . '/../dbconnect.php';

// Start session with secure settings
if (session_status() === PHP_SESSION_NONE) {
    // Set secure session parameters
    ini_set('session.cookie_httponly', 1);
    ini_set('session.use_only_cookies', 1);
    // Dynamic secure cookie based on HTTPS
    $secure = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (isset($_SERVER['SERVER_PORT']) && $_SERVER['SERVER_PORT'] == 443);
    if (PHP_VERSION_ID >= 70300) {
        session_set_cookie_params([
            'lifetime' => 0,
            'path' => '/',
            'domain' => '',
            'secure' => $secure,
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
    }
    session_start();
}

function admin_login($admin_id, $username, $role = 'admin') {
    // Regenerate session ID to prevent session fixation
    session_regenerate_id(true);
    
    // Set session variables
    $_SESSION['admin_logged_in'] = true;
    $_SESSION['admin_id'] = $admin_id;
    $_SESSION['admin_username'] = $username;
    $_SESSION['admin_role'] = $role;
    $_SESSION['login_time'] = time();
    $_SESSION['last_activity'] = time();
    $_SESSION['user_agent'] = $_SERVER['HTTP_USER_AGENT'] ?? '';
    $_SESSION['ip_address'] = $_SERVER['REMOTE_ADDR'] ?? '';

    // Reset login attempts on success
    unset($_SESSION['login_attempts'], $_SESSION['last_login_attempt']);
    
    // Log successful login (optional)
    error_log("Admin login successful: User $username (ID: $admin_id) from " . ($_SERVER['REMOTE_ADDR'] ?? 'unknown'));
    
    return true;
}

function admin_logout() {
    // Log logout attempt
    if (isset($_SESSION['admin_username'])) {
        error_log("Admin logout: User " . $_SESSION['admin_username']);
    }
    
    // Clear all session data
    $_SESSION = array();
    
    // Destroy the session cookie
    if (ini_get("session.use_cookies")) {
        $params = session_get_cookie_params();
        setcookie(session_name(), '', time() - 42000,
            $params["path"], $params["domain"],
            $params["secure"], $params["httponly"]
        );
    }
    
    // Destroy the session
    session_destroy();
}

function admin_require_login() {
    // Check if user is logged in
    if (!isset($_SESSION['admin_logged_in']) || $_SESSION['admin_logged_in'] !== true) {
    header('Location: login.php?redirect=' . urlencode($_SERVER['REQUEST_URI']));
        exit();
    }
    // Enforce admin-only roles; block lower roles from admin area
    $role = $_SESSION['admin_role'] ?? 'admin';
    $allowed = in_array($role, ['admin','super_admin','manager'], true); // adjust as needed
    if (!$allowed) {
        admin_logout();
        header('Location: login.php?unauthorized=1');
        exit();
    }
    
    // Check session timeout (30 minutes = 1800 seconds)
    if (isset($_SESSION['last_activity']) && (time() - $_SESSION['last_activity'] > 1800)) {
        admin_logout();
    header('Location: login.php?timeout=1&redirect=' . urlencode($_SERVER['REQUEST_URI']));
        exit();
    }
    
    // Check for session hijacking (basic security)
    if (isset($_SESSION['user_agent']) && $_SESSION['user_agent'] !== ($_SERVER['HTTP_USER_AGENT'] ?? '')) {
        admin_logout();
    header('Location: login.php?security=1');
        exit();
    }
    
    // Update last activity
    $now = time();
    $_SESSION['last_activity'] = $now;
    // Periodic session ID rotation (every 5 minutes)
    if (!isset($_SESSION['rotated_at'])) { $_SESSION['rotated_at'] = $now; }
    if ($now - (int)$_SESSION['rotated_at'] > 300) {
        session_regenerate_id(true);
        $_SESSION['rotated_at'] = $now;
    }
}

function is_admin_logged_in() {
    if (!isset($_SESSION['admin_logged_in']) || $_SESSION['admin_logged_in'] !== true) {
        return false;
    }
    
    // Check timeout
    if (isset($_SESSION['last_activity']) && (time() - $_SESSION['last_activity'] > 1800)) {
        return false;
    }
    
    return true;
}

// CSRF utilities
function csrf_token() {
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

function csrf_validate($token) {
    return isset($_SESSION['csrf_token']) && hash_equals($_SESSION['csrf_token'], (string)$token);
}

// Simple login throttling (per session)
function record_login_attempt() {
    $_SESSION['login_attempts'] = ($_SESSION['login_attempts'] ?? 0) + 1;
    $_SESSION['last_login_attempt'] = time();
}

function can_attempt_login() {
    $attempts = $_SESSION['login_attempts'] ?? 0;
    $last = $_SESSION['last_login_attempt'] ?? 0;
    // After 5 failed attempts, require a 60-second cooldown
    if ($attempts >= 5 && (time() - $last) < 60) {
        return false;
    }
    return true;
}

// Safe redirect within admin area
function admin_safe_redirect($target, $fallback = 'dashboard.php') {
    $target = filter_var((string)$target, FILTER_SANITIZE_URL);
    if ($target === '' || strpos($target, '://') !== false) {
        header('Location: ' . $fallback);
        exit();
    }
    // Only allow relative paths within admin
    if (strpos($target, '/admin/') !== false || strpos($target, 'admin/') === 0 || !strpos($target, '/')) {
        header('Location: ' . $target);
    } else {
        header('Location: ' . $fallback);
    }
    exit();
}

function get_admin_info() {
    if (!is_admin_logged_in()) {
        return null;
    }
    
    return [
        'id' => $_SESSION['admin_id'] ?? null,
        'username' => $_SESSION['admin_username'] ?? null,
        'role' => $_SESSION['admin_role'] ?? null,
        'login_time' => $_SESSION['login_time'] ?? null,
        'last_activity' => $_SESSION['last_activity'] ?? null
    ];
}
