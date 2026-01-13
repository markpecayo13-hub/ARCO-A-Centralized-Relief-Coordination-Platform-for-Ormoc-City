<?php
// Minimal session wrapper for the new scaffold
require_once __DIR__ . '/../dbconnect.php';
session_start();

function admin_require_login() {
	if (!isset($_SESSION['admin_logged_in']) || $_SESSION['admin_logged_in'] !== true) {
		header('Location: arco_adminLogin.php');
		exit;
	}
}

function admin_login($admin_id, $username) {
	session_regenerate_id(true);
	$_SESSION['admin_logged_in'] = true;
	$_SESSION['admin_id'] = $admin_id;
	$_SESSION['admin_username'] = $username;
}

function admin_logout() {
	$_SESSION = [];
	if (ini_get('session.use_cookies')) {
		$params = session_get_cookie_params();
		setcookie(session_name(), '', time() - 42000,
			$params['path'], $params['domain'], $params['secure'], $params['httponly']
		);
	}
	session_destroy();
}
?>