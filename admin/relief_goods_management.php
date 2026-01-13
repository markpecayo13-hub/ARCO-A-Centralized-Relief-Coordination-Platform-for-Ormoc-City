<?php
require_once __DIR__ . '/session.php';
admin_require_login();
header('Location: relief_goods.php');
exit;
?>
