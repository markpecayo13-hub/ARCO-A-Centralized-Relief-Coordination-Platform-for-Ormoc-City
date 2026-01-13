<?php
// Central session handling for resident users
// Usage: require_once __DIR__ . '/session_user.php'; call require_resident(); near top.

if (session_status() === PHP_SESSION_NONE) {
    // Harden session cookies
    $secure = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (isset($_SERVER['SERVER_PORT']) && $_SERVER['SERVER_PORT'] == 443);
    session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/',
        'domain' => '',
        'secure' => $secure,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();
}

// Config
$USER_MAX_IDLE = 30 * 60; // 30 minutes

function require_resident(): void {
    global $USER_MAX_IDLE;
    // Must be logged in
    if (!isset($_SESSION['resident_username'])) {
        header('Location: ../Main Page/arco_userLogin.php');
        exit();
    }
    // Idle timeout
    $now = time();
    if (isset($_SESSION['last_activity']) && ($now - (int)$_SESSION['last_activity'] > $USER_MAX_IDLE)) {
        session_unset(); session_destroy();
        header('Location: ../Main Page/arco_userLogin.php?timeout=1');
        exit();
    }
    $_SESSION['last_activity'] = $now;
    // Optional: rotate session id periodically
    if (!isset($_SESSION['rotated_at'])) { $_SESSION['rotated_at'] = $now; }
    if ($now - (int)$_SESSION['rotated_at'] > 300) { // 5 min
        session_regenerate_id(true);
        $_SESSION['rotated_at'] = $now;
    }
}

?>
