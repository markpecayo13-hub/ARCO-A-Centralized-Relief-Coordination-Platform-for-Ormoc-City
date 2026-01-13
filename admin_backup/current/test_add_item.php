<?php
require_once '../dbconnect.php';
require_once 'session_management.php';
$sessionManager = new SessionManager($conn);
// For testing, manually set session admin (skip auth checks)
$_SESSION['admin_id'] = 1;
$_SESSION['admin_username'] = 'admin';
$_SESSION['admin_role'] = 'super_admin';

// Simulate POST
$_POST['action'] = 'add_item';
$_POST['item_name'] = 'Test Item ' . rand(1000,9999);
$_POST['category'] = 'Food';
$_POST['quantity'] = 10;
$_POST['unit'] = 'pcs';
$_POST['expiry_date'] = '';
$_POST['minimum_stock'] = 5;

// Include the ajax handler
include 'relief_goods_ajax.php';
?>