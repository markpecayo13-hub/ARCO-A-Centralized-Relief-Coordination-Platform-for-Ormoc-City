<?php<?php

require_once __DIR__ . '/session.php';require_once __DIR__ . '/../dbconnect.php';

admin_require_login();require_once __DIR__ . '/session.php';

header('Content-Type: application/json');admin_require_login();

header('Content-Type: application/json');

$action = $_REQUEST['action'] ?? '';$action = $_GET['action'] ?? '';

try {

try {	if ($action === 'get_items') {

    switch ($action) {		$res = $conn->query('SELECT id, item_name, category, quantity, unit, IFNULL(DATE_FORMAT(expiry_date, "%Y-%m-%d"), "") as expiry_date FROM relief_goods ORDER BY item_name');

        case 'get_items':		$rows = [];

            $stmt = $conn->prepare("SELECT id, item_name, category, quantity, unit, 		while ($r = $res->fetch_assoc()) $rows[] = $r;

                                   DATE_FORMAT(expiry_date, '%Y-%m-%d') as expiry_date,		echo json_encode($rows);

                                   created_at, updated_at 		exit;

                                   FROM relief_goods ORDER BY item_name ASC");	}

            $stmt->execute();

            $result = $stmt->get_result();	if ($action === 'get_item') {

                    <?php
                    // Clean JSON API for Relief Goods management
                    require_once __DIR__ . '/session.php';
                    require_once __DIR__ . '/../dbconnect.php';

                    // Prevent PHP notices/warnings from corrupting JSON
                    error_reporting(E_ALL);
                    ini_set('display_errors', '0');
                    header('Content-Type: application/json; charset=utf-8');
                    ob_start();

                    register_shutdown_function(function () {
                        $error = error_get_last();
                        if ($error && in_array($error['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR])) {
                            if (function_exists('ob_get_length') && ob_get_length()) { @ob_clean(); }
                            http_response_code(500);
                            echo json_encode(['success' => false, 'error' => 'Server error: ' . $error['message']]);
                        }
                    });

                    function json_error($message, $code = 400) {
                        http_response_code($code);
                        if (function_exists('ob_get_length') && ob_get_length()) { @ob_clean(); }
                        echo json_encode(['success' => false, 'error' => $message]);
                        exit;
                    }

                    function json_ok($data = []) {
                        if (function_exists('ob_get_length') && ob_get_length()) { @ob_clean(); }
                        echo json_encode(array_merge(['success' => true], $data));
                        exit;
                    }

                    // Guard: must be logged in for AJAX endpoints
                    if (!is_admin_logged_in()) {
                        json_error('Unauthorized', 401);
                    }

                    $action = $_REQUEST['action'] ?? '';

                    try {
                        switch ($action) {
                            case 'get_items': {
                                $sql = "SELECT id, item_name, category, quantity, unit, description, minimum_stock, status, IFNULL(DATE_FORMAT(expiry_date, '%Y-%m-%d'), '') AS expiry_date
                                        FROM relief_goods ORDER BY item_name ASC";
                                $res = $conn->query($sql);
                                $items = [];
                                while ($row = $res->fetch_assoc()) {
                                    $items[] = $row;
                                }
                                json_ok(['items' => $items]);
                            }
                            case 'get_item': {
                                $id = intval($_REQUEST['id'] ?? 0);
                                if ($id <= 0) json_error('Invalid item id');
                                $stmt = $conn->prepare("SELECT id, item_name, category, quantity, unit, description, minimum_stock, status, IFNULL(DATE_FORMAT(expiry_date, '%Y-%m-%d'), '') AS expiry_date FROM relief_goods WHERE id = ?");
                                $stmt->bind_param('i', $id);
                                $stmt->execute();
                                $res = $stmt->get_result();
                                $item = $res->fetch_assoc();
                                if (!$item) json_error('Item not found', 404);
                                json_ok(['item' => $item]);
                            }
                            case 'add_item': {
                                $name = trim($_POST['item_name'] ?? '');
                                $category = trim($_POST['category'] ?? '');
                                $quantity = intval($_POST['quantity'] ?? 0);
                                $unit = trim($_POST['unit'] ?? '');
                                $expiry = $_POST['expiry_date'] ?? '';
                                $min_stock = intval($_POST['minimum_stock'] ?? 0);
                                $description = trim($_POST['description'] ?? '');

                                if ($name === '' || $quantity < 0) {
                                    json_error('Item name and non-negative quantity are required');
                                }

                                // Auto-calc status
                                $status = 'Available';
                                if ($quantity <= 0) $status = 'Out of Stock';
                                elseif ($min_stock > 0 && $quantity < $min_stock) $status = 'Low Stock';

                                $stmt = $conn->prepare('INSERT INTO relief_goods (item_name, category, quantity, unit, description, expiry_date, minimum_stock, status) VALUES (?, ?, ?, ?, ?, NULLIF(?, ""), ?, ?)');
                                $stmt->bind_param('ssisssis', $name, $category, $quantity, $unit, $description, $expiry, $min_stock, $status);
                                $stmt->execute();
                                json_ok(['id' => $stmt->insert_id]);
                            }
                            case 'update_item': {
                                $id = intval($_POST['id'] ?? 0);
                                $name = trim($_POST['item_name'] ?? '');
                                $category = trim($_POST['category'] ?? '');
                                $quantity = intval($_POST['quantity'] ?? 0);
                                $unit = trim($_POST['unit'] ?? '');
                                $expiry = $_POST['expiry_date'] ?? '';
                                $min_stock = intval($_POST['minimum_stock'] ?? 0);
                                $description = trim($_POST['description'] ?? '');

                                if ($id <= 0 || $name === '' || $quantity < 0) {
                                    json_error('Valid id, item name and non-negative quantity are required');
                                }

                                // Auto-calc status
                                $status = 'Available';
                                if ($quantity <= 0) $status = 'Out of Stock';
                                elseif ($min_stock > 0 && $quantity < $min_stock) $status = 'Low Stock';

                                $stmt = $conn->prepare('UPDATE relief_goods SET item_name = ?, category = ?, quantity = ?, unit = ?, description = ?, expiry_date = NULLIF(?, ""), minimum_stock = ?, status = ? WHERE id = ?');
                                $stmt->bind_param('ssissisii', $name, $category, $quantity, $unit, $description, $expiry, $min_stock, $status, $id);
                                $stmt->execute();
                                json_ok();
                            }
                            case 'delete_item': {
                                $id = intval($_REQUEST['id'] ?? 0);
                                if ($id <= 0) json_error('Invalid item id');
                                $stmt = $conn->prepare('DELETE FROM relief_goods WHERE id = ?');
                                $stmt->bind_param('i', $id);
                                $stmt->execute();
                                json_ok();
                            }
                            default:
                                json_error('Unknown action: ' . $action, 400);
                        }
                    } catch (Throwable $e) {
                        json_error('Server error: ' . $e->getMessage(), 500);
                    }


            }	}

            

            $stmt = $conn->prepare("INSERT INTO relief_goods (item_name, category, quantity, unit, expiry_date) 	echo json_encode(['error' => 'invalid action']);

                                   VALUES (?, ?, ?, ?, NULLIF(?, ''))");} catch (Exception $ex) {

            $stmt->bind_param("ssiss", $item_name, $category, $quantity, $unit, $expiry_date);	echo json_encode(['error' => $ex->getMessage()]);

            }

            if ($stmt->execute()) {?>
                echo json_encode(['success' => true, 'id' => $conn->insert_id]);
            } else {
                echo json_encode(['success' => false, 'error' => 'Failed to add item']);
            }
            break;

        case 'update_item':
            $id = intval($_POST['id'] ?? 0);
            $item_name = trim($_POST['item_name'] ?? '');
            $category = trim($_POST['category'] ?? '');
            $quantity = intval($_POST['quantity'] ?? 0);
            $unit = trim($_POST['unit'] ?? '');
            $expiry_date = $_POST['expiry_date'] ?? null;
            
            if (empty($item_name)) {
                echo json_encode(['success' => false, 'error' => 'Item name is required']);
                break;
            }
            
            if ($quantity < 0) {
                echo json_encode(['success' => false, 'error' => 'Quantity cannot be negative']);
                break;
            }
            
            $stmt = $conn->prepare("UPDATE relief_goods SET item_name = ?, category = ?, quantity = ?, 
                                   unit = ?, expiry_date = NULLIF(?, ''), updated_at = NOW() 
                                   WHERE id = ?");
            $stmt->bind_param("ssissi", $item_name, $category, $quantity, $unit, $expiry_date, $id);
            
            if ($stmt->execute()) {
                echo json_encode(['success' => true]);
            } else {
                echo json_encode(['success' => false, 'error' => 'Failed to update item']);
            }
            break;

        case 'delete_item':
            $id = intval($_REQUEST['id'] ?? 0);
            
            $stmt = $conn->prepare("DELETE FROM relief_goods WHERE id = ?");
            $stmt->bind_param("i", $id);
            
            if ($stmt->execute()) {
                echo json_encode(['success' => true]);
            } else {
                echo json_encode(['success' => false, 'error' => 'Failed to delete item']);
            }
            break;

        default:
            echo json_encode(['success' => false, 'error' => 'Invalid action']);
    }
} catch (Exception $e) {
    echo json_encode(['success' => false, 'error' => 'Server error: ' . $e->getMessage()]);
}
?>