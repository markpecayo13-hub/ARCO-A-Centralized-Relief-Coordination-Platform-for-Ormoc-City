<?php
require_once __DIR__ . '/../dbconnect.php';
require_once __DIR__ . '/session.php';
admin_require_login();
header('Content-Type: application/json');
$action = $_GET['action'] ?? '';
try {
	if ($action === 'get_items') {
		$res = $conn->query('SELECT id, item_name, category, quantity, unit, IFNULL(DATE_FORMAT(expiry_date, "%Y-%m-%d"), "") as expiry_date FROM relief_goods ORDER BY item_name');
		$rows = [];
		while ($r = $res->fetch_assoc()) $rows[] = $r;
		echo json_encode($rows);
		exit;
	}

	if ($action === 'get_item') {
		$id = intval($_GET['id']);
		$stmt = $conn->prepare('SELECT id, item_name, category, quantity, unit, IFNULL(DATE_FORMAT(expiry_date, "%Y-%m-%d"), "") as expiry_date FROM relief_goods WHERE id = ?');
		$stmt->bind_param('i', $id);
		$stmt->execute();
		$res = $stmt->get_result();
		$item = $res->fetch_assoc();
		echo json_encode(['item' => $item]);
		exit;
	}

	if ($action === 'add_item') {
		$id = $_POST['id'] ?? '';
		$name = $_POST['item_name'] ?? '';
		$category = $_POST['category'] ?? '';
		$quantity = intval($_POST['quantity'] ?? 0);
		$unit = $_POST['unit'] ?? '';
		$expiry = $_POST['expiry_date'] ?? null;

		if ($id) {
			$stmt = $conn->prepare('UPDATE relief_goods SET item_name=?, category=?, quantity=?, unit=?, expiry_date= NULLIF(?, "") WHERE id = ?');
			$stmt->bind_param('ssissi', $name, $category, $quantity, $unit, $expiry, $id);
			$stmt->execute();
			echo json_encode(['success' => true]);
			exit;
		} else {
			$stmt = $conn->prepare('INSERT INTO relief_goods (item_name, category, quantity, unit, expiry_date) VALUES (?, ?, ?, ?, NULLIF(?, ""))');
			$stmt->bind_param('ssiss', $name, $category, $quantity, $unit, $expiry);
			$stmt->execute();
			echo json_encode(['success' => true, 'id' => $conn->insert_id]);
			exit;
		}
	}

	if ($action === 'delete_item') {
		$id = intval($_GET['id']);
		$stmt = $conn->prepare('DELETE FROM relief_goods WHERE id = ?');
		$stmt->bind_param('i', $id);
		$stmt->execute();
		echo json_encode(['success' => true]);
		exit;
	}

	echo json_encode(['error' => 'invalid action']);
} catch (Exception $ex) {
	echo json_encode(['error' => $ex->getMessage()]);
}
?>