<?php
require_once __DIR__ . '/../session.php';
admin_require_login();
require_once __DIR__ . '/../../dbconnect.php';
require_once __DIR__ . '/../includes/inventory.php';

header('Content-Type: application/json');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['ok' => false, 'error' => 'Method not allowed']);
    exit;
}

try {
    $csrf = $_POST['csrf_token'] ?? '';
    if (!csrf_validate($csrf)) {
        http_response_code(400);
        echo json_encode(['ok' => false, 'error' => 'CSRF failed']);
        exit;
    }

    $reliefGoodId = (int)($_POST['relief_good_id'] ?? 0);
    $delta = (int)($_POST['delta'] ?? 0);
    $reason = trim($_POST['reason'] ?? 'manual');
    $note = trim($_POST['note'] ?? '');

    if ($reliefGoodId <= 0) {
        http_response_code(400);
        echo json_encode(['ok' => false, 'error' => 'Invalid item id']);
        exit;
    }
    if ($delta === 0) {
        http_response_code(400);
        echo json_encode(['ok' => false, 'error' => 'Delta must be non-zero']);
        exit;
    }

    // Verify item exists
    $chk = $conn->prepare('SELECT id FROM relief_goods WHERE id = ?');
    $chk->bind_param('i', $reliefGoodId);
    $chk->execute();
    $row = $chk->get_result()->fetch_assoc();
    if (!$row) {
        http_response_code(404);
        echo json_encode(['ok' => false, 'error' => 'Item not found']);
        exit;
    }

    $ok = adjust_item_quantity($conn, $reliefGoodId, $delta, $reason, $note);
    if (!$ok) {
        http_response_code(500);
        echo json_encode(['ok' => false, 'error' => 'Adjustment failed']);
        exit;
    }

    echo json_encode(['ok' => true]);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(['ok' => false, 'error' => 'Server error']);
}
