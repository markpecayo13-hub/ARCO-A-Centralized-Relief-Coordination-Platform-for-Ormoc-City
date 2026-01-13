<?php
require_once __DIR__ . '/session.php';
admin_logout();
header('Location: login.php?logout=success');
exit();
?>