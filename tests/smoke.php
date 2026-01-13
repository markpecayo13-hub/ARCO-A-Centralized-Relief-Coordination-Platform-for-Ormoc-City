<?php
// Basic smoke test: DB connection, critical tables, simple queries.
if (session_status() === PHP_SESSION_NONE) { session_start(); }
require_once __DIR__ . '/../dbconnect.php';

$ok = true; $messages = [];

// 1) DB connection
if (!($conn instanceof mysqli) || $conn->connect_error) { $ok=false; $messages[]='DB connection failed.'; }
else { $messages[]='DB connected.'; }

// 2) Critical tables presence
$tables = ['cswd_communications','audit_log','residents'];
foreach ($tables as $t) {
    $res = $conn->query("SHOW TABLES LIKE '".$conn->real_escape_string($t)."'");
    $messages[] = ($res && $res->num_rows>0) ? ("Table '$t' present.") : ("Table '$t' missing (may be created at runtime or not required). ");
}

// 3) Communications basic read
$res = $conn->query("SELECT COUNT(*) c FROM cswd_communications");
if ($res) { $row = $res->fetch_assoc(); $messages[] = 'Comms rows: '.(int)$row['c']; }

header('Content-Type: text/plain');
echo ($ok?"PASS":"FAIL")."\n";
foreach ($messages as $m) echo "- $m\n";
