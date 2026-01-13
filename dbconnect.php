<?php
// ---------------------------------------------------------------
// 1. Detect LOCALHOST vs PRODUCTION
// ---------------------------------------------------------------
$isLocalhost = (
    $_SERVER['HTTP_HOST'] === 'localhost' ||
    $_SERVER['HTTP_HOST'] === '127.0.0.1' ||
    strpos($_SERVER['HTTP_HOST'], 'localhost:') !== false ||
    strpos($_SERVER['HTTP_HOST'], '127.0.0.1:') !== false
);

// ---------------------------------------------------------------
// 2. Default values (LOCAL DEVELOPMENT)
// ---------------------------------------------------------------
$servername = 'localhost';
$username   = 'root';
$password   = '';
$dbname     = 'arco_db';
$port       = 3306;

// ---------------------------------------------------------------
// 3. Production credentials (GoDaddy / Hosting)
// ---------------------------------------------------------------
if (!$isLocalhost) {
    $servername = getenv('DB_HOST') ?: 'localhost';
    $username   = getenv('DB_USER') ?: 'draco';
    $password   = getenv('DB_PASS') ?: '@Draco2026';
    $dbname     = getenv('DB_NAME') ?: 'arco_db';
    $port       = (int)(getenv('DB_PORT') ?: 3306);
}

// ---------------------------------------------------------------
// 4. Optional override via config.php
// ---------------------------------------------------------------
if (file_exists(__DIR__ . '/config.php')) {
    @include __DIR__ . '/config.php';
}

// ---------------------------------------------------------------
// 5. Connect to MySQL
// ---------------------------------------------------------------
$conn = @new mysqli($servername, $username, $password, $dbname, $port);

// Check connection
if ($conn->connect_error) {
    die('Connection failed: ' . $conn->connect_error);
}

// ---------------------------------------------------------------
// 6. Set charset
// ---------------------------------------------------------------
$conn->set_charset("utf8mb4");

// Optional: enable MySQLi error reporting (disable in production)
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

?>
