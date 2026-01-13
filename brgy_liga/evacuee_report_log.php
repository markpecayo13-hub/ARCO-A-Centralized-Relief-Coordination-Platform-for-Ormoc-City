<?php
include '../dbconnect.php';
require_once __DIR__.'/includes/session.php';
require_once __DIR__.'/includes/db_utils.php';
liga_require_login();

$brgy_user = $_SESSION['brgyliga_username'];
$barangay_name = '';
if ($stmt = $conn->prepare('SELECT barangay_name FROM brgyliga WHERE username = ?')) {
    $stmt->bind_param('s', $brgy_user);
    $stmt->execute();
    $stmt->bind_result($barangay_name);
    $stmt->fetch();
    $stmt->close();
}

$evacuee_logs = [];
// Ensure schema exists to avoid fatal errors on empty databases
ensure_evacuee_reports_schema($conn);
if ($stmt = $conn->prepare('SELECT evacuation_center, num_families, remarks, created_at FROM evacuee_reports WHERE barangay_name = ? ORDER BY created_at DESC')) {
    $stmt->bind_param('s', $barangay_name);
    $stmt->execute();
    $result = $stmt->get_result();
    while ($row = $result->fetch_assoc()) { $evacuee_logs[] = $row; }
}
?>

<section id="evacuee-log" class="bg-white rounded-lg shadow-md p-6 mb-6">
    <h2 class="text-xl font-bold mb-4 text-gray-800">📑 Evacuee Report Log - <?= htmlspecialchars($barangay_name); ?></h2>

    <?php if (count($evacuee_logs) > 0): ?>
        <div class="overflow-auto">
            <table class="min-w-full bg-white border">
                <thead>
                    <tr class="bg-green-700 text-white text-sm">
                        <th class="py-2 px-4 border">Evacuation Center</th>
                        <th class="py-2 px-4 border">No. of Families</th>
                        <th class="py-2 px-4 border">Remarks</th>
                        <th class="py-2 px-4 border">Date Submitted</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($evacuee_logs as $log): ?>
                        <tr class="text-center">
                            <td class="py-2 px-4 border"><?= htmlspecialchars($log['evacuation_center']) ?></td>
                            <td class="py-2 px-4 border"><?= htmlspecialchars($log['num_families']) ?></td>
                            <td class="py-2 px-4 border"><?= htmlspecialchars($log['remarks']) ?></td>
                            <td class="py-2 px-4 border"><?= date('F j, Y H:i A', strtotime($log['created_at'])) ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php else: ?>
        <p class="text-gray-500">No reports submitted yet.</p>
    <?php endif; ?>
</section>
