<?php
// Shared CSRF utilities for public/resident areas.
// Safe to include alongside admin/session.php due to function_exists guards.

// Avoid starting session after headers have been sent; rely on early bootstrap.
if (session_status() === PHP_SESSION_NONE) {
    if (!headers_sent()) {
        session_start();
    } else {
        // If headers already sent, skip starting to prevent warnings; token will be blank.
    }
}

if (!function_exists('csrf_token')) {
    function csrf_token() {
        if (session_status() !== PHP_SESSION_ACTIVE) {
            return '';
        }
        if (empty($_SESSION['csrf_token'])) {
            $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
        }
        return $_SESSION['csrf_token'];
    }
}

if (!function_exists('csrf_validate')) {
    function csrf_validate($token) {
        if (session_status() !== PHP_SESSION_ACTIVE) return false;
        return isset($_SESSION['csrf_token']) && hash_equals($_SESSION['csrf_token'], (string)$token);
    }
}

?>
