<?php
// Session guard for rescue team users
// Usage: require_once __DIR__ . '/session_rescue.php'; call require_rescue(); near top of rescue pages.

if (session_status() === PHP_SESSION_NONE) {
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

$RESCUE_MAX_IDLE = 30 * 60; // 30 minutes

function require_rescue(): void {
    global $RESCUE_MAX_IDLE;
    if (!isset($_SESSION['rescue_username'])) {
        header('Location: ../Main Page/arco_userLogin.php');
        exit();
    }
    $now = time();
    if (isset($_SESSION['last_activity_rescue']) && ($now - (int)$_SESSION['last_activity_rescue'] > $RESCUE_MAX_IDLE)) {
        session_unset(); session_destroy();
        header('Location: ../Main Page/arco_userLogin.php?timeout=1');
        exit();
    }
    $_SESSION['last_activity_rescue'] = $now;
    if (!isset($_SESSION['rotated_at_rescue'])) { $_SESSION['rotated_at_rescue'] = $now; }
    if ($now - (int)$_SESSION['rotated_at_rescue'] > 300) {
        session_regenerate_id(true);
        $_SESSION['rotated_at_rescue'] = $now;
    }
}
