<?php
require_once __DIR__ . '/../session.php';
admin_require_login();
require_once __DIR__ . '/../../dbconnect.php';
// Use shared helpers to detect residents barangay column safely
require_once __DIR__ . '/../../brgy_liga/includes/db_utils.php';
header('Content-Type: application/json');

$rows = [];

// Prefer registered barangays from brgyliga (Active), mirroring registration page behavior
$useLiga = false;
if ($chk = $conn->query("SHOW TABLES LIKE 'brgyliga'")) {
    $hasLiga = $chk->num_rows > 0; $chk->close();
    if ($hasLiga) {
        if ($cnt = $conn->query("SELECT COUNT(*) AS c FROM brgyliga WHERE barangay_name IS NOT NULL AND barangay_name<>''")) {
            $useLiga = ((int)($cnt->fetch_assoc()['c'] ?? 0)) > 0; $cnt->close();
        }
    }
}

if ($useLiga) {
    // Detect residents barangay column for safe counting; if residents table/column varies, this guards SQL
    $resBrgyCol = detect_residents_barangay_col($conn);
    // Build counts using dynamic column; if residents table doesn't exist, counts will be zero due to LEFT JOIN
    $sql = "SELECT b.barangay_name AS barangay,
                   COALESCE(COUNT(r.id),0) AS resident_count,
                   COALESCE(SUM(CASE WHEN r.family_members IS NULL OR r.family_members=0 THEN 1 ELSE r.family_members END),0) AS total_family_members
            FROM brgyliga b
            LEFT JOIN residents r ON TRIM(LOWER(r.`$resBrgyCol`)) = TRIM(LOWER(b.barangay_name))
            WHERE (b.status IS NULL OR b.status='Active')
              AND b.barangay_name IS NOT NULL AND b.barangay_name<>''
            GROUP BY b.barangay_name
            ORDER BY b.barangay_name";
    if ($res = $conn->query($sql)) {
        while ($r = $res->fetch_assoc()) {
            $rows[] = [
                'barangay' => $r['barangay'],
                'resident_count' => (int)($r['resident_count'] ?? 0),
                'total_family_members' => (int)($r['total_family_members'] ?? 0),
            ];
        }
        $res->close();
    }
}

// If no LIGA rows resolved, mirror registration page fallback (static list)
if (empty($rows)) {
    // Optional: attempt residents-derived list as an additional soft fallback
    $hadResidents = false;
    if ($chk2 = $conn->query("SHOW TABLES LIKE 'residents'")) { $hadResidents = $chk2->num_rows > 0; $chk2->close(); }
    if ($hadResidents) {
        // Try to derive distinct barangays from residents with dynamic column detection
        $resBrgyCol = detect_residents_barangay_col($conn);
        $sql = "SELECT TRIM(r.`$resBrgyCol`) AS barangay,
                       COUNT(*) AS resident_count,
                       COALESCE(SUM(CASE WHEN r.family_members IS NULL OR r.family_members=0 THEN 1 ELSE r.family_members END),0) AS total_family_members
                FROM residents r
                WHERE TRIM(r.`$resBrgyCol`) <> '' AND r.`$resBrgyCol` IS NOT NULL
                GROUP BY TRIM(r.`$resBrgyCol`)
                ORDER BY TRIM(r.`$resBrgyCol`)";
        if ($res = $conn->query($sql)) {
            while ($r = $res->fetch_assoc()) {
                $rows[] = [
                    'barangay' => $r['barangay'],
                    'resident_count' => (int)($r['resident_count'] ?? 0),
                    'total_family_members' => (int)($r['total_family_members'] ?? 0),
                ];
            }
            $res->close();
        }
    }
}

if (empty($rows)) {
    // Static safe fallback list (same as registration page)
    $fallback = [
        "Alta Vista", "Bagong Buhay", "Bantigue", "Barangay 1 Poblacion", "Barangay 2 Poblacion",
        "Barangay 3 Poblacion", "Barangay 4 Poblacion", "Barangay 5 Poblacion", "Barangay 6 Poblacion",
        "Barangay 7 Poblacion", "Bato", "Batuan", "Bugnay", "Can-Adieng", "Can-Untog"
    ];
    foreach ($fallback as $b) { $rows[] = ['barangay' => $b, 'resident_count' => 0, 'total_family_members' => 0]; }
}

echo json_encode(['ok' => true, 'barangays' => $rows]);
