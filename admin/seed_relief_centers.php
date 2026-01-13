<?php
require_once __DIR__ . '/session.php';
admin_require_login();
require_once __DIR__ . '/../dbconnect.php';
require_once __DIR__ . '/includes/centers.php';

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

// Ensure schema exists
ensure_relief_centers_schema($conn);

// Sample Ormoc covered courts and facilities (demo data)
$samples = [
    ['Ormoc City Superdome', 'Ormoc City, Leyte', '', 'Open', 5000],
    ['Liberty Covered Court', 'Liberty, Ormoc City, Leyte', 'Liberty', 'Open', 300],
    ['Linao Covered Court', 'Linao, Ormoc City, Leyte', 'Linao', 'Open', 300],
    ['Cogon Covered Court', 'Cogon, Ormoc City, Leyte', 'Cogon', 'Open', 250],
    ['Can-adieng Covered Court', 'Can-adieng, Ormoc City, Leyte', 'Can-adieng', 'Closed', 250],
    ['Valencia Covered Court', 'Valencia, Ormoc City, Leyte', 'Valencia', 'Closed', 250],
    ['Camp Downes Covered Court', 'Camp Downes, Ormoc City, Leyte', 'Camp Downes', 'Open', 300],
    ['Ipil Covered Court', 'Ipil, Ormoc City, Leyte', 'Ipil', 'Closed', 200],
];

$inserted = 0; $skipped = 0;
// Try to upsert by unique name; if unique index missing or duplicate, handle gracefully
foreach ($samples as $s) {
    [$name, $location, $barangay, $status, $capacity] = $s;
    $name_key = normalize_center_key($name);
    // Prefer existence check by normalized key when available
    try {
        $stmtC = $conn->prepare('SELECT id FROM relief_centers WHERE name_key = ? LIMIT 1');
        $stmtC->bind_param('s', $name_key);
    } catch (Throwable $e) {
        // Fallback: case/space-insensitive comparison
        $stmtC = $conn->prepare('SELECT id FROM relief_centers WHERE LOWER(TRIM(name)) = LOWER(TRIM(?)) LIMIT 1');
        $stmtC->bind_param('s', $name);
    }
    $stmtC->execute(); $rs = $stmtC->get_result();
    if ($rs && $rs->num_rows > 0) { $skipped++; continue; }
    try {
        $stmt = $conn->prepare('INSERT INTO relief_centers (name, location, barangay, status, capacity) VALUES (?,?,?,?,?)');
        $stmt->bind_param('ssssi', $name, $location, $barangay, $status, $capacity);
    } catch (Throwable $e) {
        $stmt = $conn->prepare('INSERT INTO relief_centers (name, location, barangay, status) VALUES (?,?,?,?)');
        $stmt->bind_param('ssss', $name, $location, $barangay, $status);
    }
    $stmt->execute();
    // Set normalized key post-insert
    try { $st2 = $conn->prepare('UPDATE relief_centers SET name_key=? WHERE id=LAST_INSERT_ID()'); $st2->bind_param('s', $name_key); $st2->execute(); } catch (Throwable $e) { /* noop */ }
    $inserted++;
}

header('Location: relief_centers.php?seeded=1&added='.$inserted.'&skipped='.$skipped);
exit();
?>
