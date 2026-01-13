<?php
session_start();
require_once '../../dbconnect.php';

// Enable error reporting for debugging
error_reporting(E_ALL);
ini_set('display_errors', 1);

// Log all POST data for debugging
file_put_contents('debug_log.txt', date('Y-m-d H:i:s') . " - POST Data: " . print_r($_POST, true) . "\n", FILE_APPEND);

// Security check - ensure admin is logged in
if (!isset($_SESSION['admin_id']) || !isset($_SESSION['admin_username'])) {
    http_response_code(401);
    echo json_encode(['success' => false, 'message' => 'Unauthorized access. Session data: ' . print_r($_SESSION, true)]);
    exit();
}

// Set content type to JSON
header('Content-Type: application/json');

// Get the action from POST data
$action = $_POST['action'] ?? '';
$admin_id = $_SESSION['admin_id'];
$admin_username = $_SESSION['admin_username'];

file_put_contents('debug_log.txt', date('Y-m-d H:i:s') . " - Action: $action, Admin: $admin_username\n", FILE_APPEND);

try {
    switch ($action) {
        case 'add':
            // Add new relief good
            $item_name = trim($_POST['item_name'] ?? '');
            $description = trim($_POST['description'] ?? '');
            $category = $_POST['category'] ?? '';
            $quantity = intval($_POST['quantity'] ?? 0);
            $unit = trim($_POST['unit'] ?? '');
            $minimum_stock = intval($_POST['minimum_stock'] ?? 10);
            
            file_put_contents('debug_log.txt', date('Y-m-d H:i:s') . " - Adding: $item_name, $category, $quantity, $unit\n", FILE_APPEND);
            
            // Validation
            if (empty($item_name) || empty($category) || empty($unit) || $quantity < 0) {
                throw new Exception('Please fill in all required fields with valid data.');
            }
            
            // Check if item already exists
            $check_stmt = $conn->prepare("SELECT id FROM relief_goods WHERE item_name = ? AND category = ?");
            $check_stmt->bind_param("ss", $item_name, $category);
            $check_stmt->execute();
            if ($check_stmt->get_result()->num_rows > 0) {
                throw new Exception('A relief good with this name and category already exists.');
            }
            
            // Determine initial status
            if ($quantity <= 0) {
                $status = 'Out of Stock';
            } elseif ($quantity <= $minimum_stock) {
                $status = 'Low Stock';
            } else {
                $status = 'Available';
            }
            
            // Insert new relief good
            $stmt = $conn->prepare("INSERT INTO relief_goods (item_name, description, category, quantity, unit, minimum_stock, status) VALUES (?, ?, ?, ?, ?, ?, ?)");
            $stmt->bind_param("sssisss", $item_name, $description, $category, $quantity, $unit, $minimum_stock, $status);
            
            if ($stmt->execute()) {
                $new_id = $conn->insert_id;
                
                file_put_contents('debug_log.txt', date('Y-m-d H:i:s') . " - Successfully added relief good with ID: $new_id\n", FILE_APPEND);
                
                echo json_encode([
                    'success' => true,
                    'message' => 'Relief good added successfully!',
                    'data' => [
                        'id' => $new_id,
                        'item_name' => $item_name,
                        'description' => $description,
                        'category' => $category,
                        'quantity' => $quantity,
                        'unit' => $unit,
                        'status' => $status,
                        'created_at' => date('Y-m-d H:i:s')
                    ]
                ]);
            } else {
                throw new Exception('Failed to add relief good to database: ' . $conn->error);
            }
            break;
            
        case 'get_statistics':
            // Get relief goods statistics for dashboard
            $stats = [];
            
            // Total items
            $result = $conn->query("SELECT COUNT(*) as total FROM relief_goods");
            $stats['total_items'] = $result->fetch_assoc()['total'];
            
            // Items by status
            $result = $conn->query("SELECT status, COUNT(*) as count FROM relief_goods GROUP BY status");
            while ($row = $result->fetch_assoc()) {
                $stats['by_status'][$row['status']] = $row['count'];
            }
            
            echo json_encode([
                'success' => true,
                'data' => $stats
            ]);
            break;
            
        default:
            throw new Exception('Invalid action specified: ' . $action);
    }
    
} catch (Exception $e) {
    file_put_contents('debug_log.txt', date('Y-m-d H:i:s') . " - Error: " . $e->getMessage() . "\n", FILE_APPEND);
    
    http_response_code(400);
    echo json_encode([
        'success' => false,
        'message' => $e->getMessage()
    ]);
}
?>