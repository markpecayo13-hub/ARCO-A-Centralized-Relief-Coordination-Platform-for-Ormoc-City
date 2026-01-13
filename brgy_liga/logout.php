<?php
require_once __DIR__ . '/includes/session.php';
liga_logout();
header('Location: /ARCO/brgy_liga/login.php?logged_out=1');
exit();
