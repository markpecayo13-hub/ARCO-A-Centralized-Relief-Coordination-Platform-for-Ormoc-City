<?php
if (session_status() === PHP_SESSION_NONE) { session_start(); }

function current_user_role() {
    if (!empty($_SESSION['admin_username'])) return 'admin';
    if (!empty($_SESSION['brgyliga_username'])) return 'brgy_liga';
    if (!empty($_SESSION['rescue_username'])) return 'rescue';
    if (!empty($_SESSION['resident_username'])) return 'resident';
    return 'guest';
}

function require_role($role) {
    $cur = current_user_role();
    if ($cur !== $role) {
        http_response_code(403);
        echo '<div style="font-family:Segoe UI,Arial; padding:2rem; color:#444">Access denied.</div>';
        exit;
    }
}

function allow_roles(array $roles) {
    $cur = current_user_role();
    if (!in_array($cur, $roles, true)) {
        http_response_code(403);
        echo '<div style="font-family:Segoe UI,Arial; padding:2rem; color:#444">Access denied.</div>';
        exit;
    }
}

function can($permission) {
    // Simple permission map; extend as needed
    $role = current_user_role();
    $map = [
        'admin' => ['manage_inventory','view_comms','send_comms','delete_comms','view_audit'],
        'brgy_liga' => ['view_comms','send_comms','delete_comms'],
        'rescue' => ['view_rescue','update_rescue'],
        'resident' => ['submit_request','view_own_requests']
    ];
    return in_array($permission, $map[$role] ?? [], true);
}
