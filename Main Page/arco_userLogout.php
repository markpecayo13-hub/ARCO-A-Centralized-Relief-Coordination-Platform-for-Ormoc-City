<?php
session_start();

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

// Also clear any isolated LIGA session cookie to prevent cross-role confusion
if (isset($_COOKIE['ARCO_LIGA'])) {
    setcookie('ARCO_LIGA', '', time() - 42000, '/ARCO');
}

// Redirect to main page with logout message
header("Location: index.php?logout=success");
exit();
?>
