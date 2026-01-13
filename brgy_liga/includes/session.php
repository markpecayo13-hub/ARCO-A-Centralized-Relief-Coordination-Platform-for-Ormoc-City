<?php
// Barangay LIGA session helper with isolated session cookie
// Use a dedicated session name so LIGA auth doesn't collide with residents/admins.

if (session_status() === PHP_SESSION_NONE) {
    // Configure secure-ish cookie params
    $secure = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off');
    // Lifetime 0 = session cookie; path to app root
    session_name('ARCO_LIGA');
    session_set_cookie_params(0, '/ARCO', '', $secure, true);
    session_start();
}

function liga_require_login() {
    if (!isset($_SESSION['brgyliga_username'])) {
        header('Location: /ARCO/brgy_liga/login.php');
        exit();
    }
    // Idle timeout (30 minutes)
    $now = time();
    $timeout = 30 * 60;
    if (!isset($_SESSION['last_activity'])) { $_SESSION['last_activity'] = $now; }
    if (($now - $_SESSION['last_activity']) > $timeout) {
        // Regenerate isolated session to reduce fixation risk
        $_SESSION = [];
        if (ini_get('session.use_cookies')) {
            $params = session_get_cookie_params();
            setcookie(session_name(), '', time() - 42000, $params['path'], $params['domain'], $params['secure'], $params['httponly']);
        }
        session_destroy();
        header('Location: /ARCO/brgy_liga/login.php?timeout=1');
        exit();
    }
    $_SESSION['last_activity'] = $now;
}

function liga_logged_in() {
    return isset($_SESSION['brgyliga_username']);
}

function liga_logout() {
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $params = session_get_cookie_params();
        setcookie(session_name(), '', time() - 42000, $params['path'], $params['domain'], $params['secure'], $params['httponly']);
    }
    session_destroy();
}
?>
