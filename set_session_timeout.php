<?php
session_start();
include("../dbconnect.php");

// Check if the admin is logged in
if (!isset($_SESSION['admin_username'])) {
    header("Location: draco_adminLogin.php");
    exit();
}

// Get the timeout duration from the form submission
if (isset($_POST['timeout_duration'])) {
    $timeout_duration = (int)$_POST['timeout_duration'];

    // Store the timeout duration (this could be saved in a config table)
    $sql = "UPDATE config SET timeout_duration = '$timeout_duration' WHERE id = 1";
    if (mysqli_query($conn, $sql)) {
        $success = "Session timeout duration set successfully!";
    } else {
        $error = "Error setting session timeout duration.";
    }
    header("Location: session_management.php"); // Redirect back to session management page
    exit();
}
?>
