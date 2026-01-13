<?php
require_once __DIR__ . '/session_management.php';
admin_logout();
header('Location: arco_adminLogin.php');
exit;
?>
