<?php
session_start();
require_once __DIR__ . '/../includes/session_user.php';
require_resident();
include '../dbconnect.php';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['update_status_btn'])) {
    $username = $_SESSION['resident_username'];
    $status = mysqli_real_escape_string($conn, $_POST['evac_status']);
    $center = mysqli_real_escape_string($conn, $_POST['assigned_center']);

    $update = "UPDATE residents 
               SET evacuation_status = '$status', 
                   assigned_evacuation_center = '$center', 
                   updated_at = CURRENT_TIMESTAMP 
               WHERE username = '$username'";
    mysqli_query($conn, $update);

    header("Location: resident_dashboard.php");
    exit();

    echo "<script>
    localStorage.removeItem('assigned_center');
    localStorage.removeItem('evac_status');
</script>";

    
}
?>
