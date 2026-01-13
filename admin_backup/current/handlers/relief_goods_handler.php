<?php
require_once '../../dbconnect.php';
require_once '../session_management.php';

// Initialize session manager
$sessionManager = new SessionManager($conn);

// Check if user is authenticated
if (!$sessionManager->validateSession()) {
    http_response_code(401);
    echo json_encode(['success' => false, 'message' => 'Unauthorized access']);
    exit();
}

// Get session info
$sessionInfo = $sessionManager->getSessionInfo();sion_start();
require_once '../../dbconnect.php';

// Security check - ensure admin is logged in
if (!isset($_SESSION['admin_id']) || !isset($_SESSION['admin_username'])) {
    http_response_code(401);
    echo json_encode(['success' => false, 'message' => 'Unauthorized access']);
    exit();
}

// Set content type to JSON
header('Content-Type: application/json');

// Get the action from POST data
$action = $_POST['action'] ?? '';
$admin_id = $_SESSION['admin_id'];
$admin_username = $_SESSION['admin_username'];

// Function to log audit trail
function logAudit($conn, $admin_id, $action, $description) {
    $ip_address = $_SERVER['REMOTE_ADDR'] ?? 'Unknown';
    $user_agent = $_SERVER['HTTP_USER_AGENT'] ?? 'Unknown';
    
    $stmt = $conn->prepare("INSERT INTO audit_log (admin_user_id, action, description, ip_address, user_agent) VALUES (?, ?, ?, ?, ?)");
    $stmt->bind_param("issss", $admin_id, $action, $description, $ip_address, $user_agent);
    $stmt->execute();
}

// Function to update relief goods status based on quantity
function updateReliefGoodStatus($conn, $item_id) {
    $stmt = $conn->prepare("SELECT quantity, minimum_stock FROM relief_goods WHERE id = ?");
    $stmt->bind_param("i", $item_id);
    $stmt->execute();
    $result = $stmt->get_result();
    
    if ($row = $result->fetch_assoc()) {
        $quantity = $row['quantity'];
        $minimum_stock = $row['minimum_stock'] ?? 10;
        
        if ($quantity <= 0) {
            $status = 'Out of Stock';
        } elseif ($quantity <= $minimum_stock) {
            $status = 'Low Stock';
        } else {
            $status = 'Available';
        }
        
        $update_stmt = $conn->prepare("UPDATE relief_goods SET status = ? WHERE id = ?");
        $update_stmt->bind_param("si", $status, $item_id);
        $update_stmt->execute();
        
        return $status;
    }
    
    return null;
}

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
                
                // Log audit trail
                logAudit($conn, $admin_id, 'Add Relief Good', "Added new relief good: $item_name (ID: $new_id)");
                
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
                throw new Exception('Failed to add relief good to database.');
            }
            break;
            
        case 'edit':
            // Edit existing relief good
            $id = intval($_POST['id'] ?? 0);
            $item_name = trim($_POST['item_name'] ?? '');
            $description = trim($_POST['description'] ?? '');
            $category = $_POST['category'] ?? '';
            $quantity = intval($_POST['quantity'] ?? 0);
            $unit = trim($_POST['unit'] ?? '');
            $minimum_stock = intval($_POST['minimum_stock'] ?? 10);
            
            // Validation
            if ($id <= 0 || empty($item_name) || empty($category) || empty($unit) || $quantity < 0) {
                throw new Exception('Please fill in all required fields with valid data.');
            }
            
            // Check if item exists
            $check_stmt = $conn->prepare("SELECT item_name FROM relief_goods WHERE id = ?");
            $check_stmt->bind_param("i", $id);
            $check_stmt->execute();
            $result = $check_stmt->get_result();
            if ($result->num_rows === 0) {
                throw new Exception('Relief good not found.');
            }
            $old_data = $result->fetch_assoc();
            
            // Check for duplicate name (excluding current item)
            $dup_stmt = $conn->prepare("SELECT id FROM relief_goods WHERE item_name = ? AND category = ? AND id != ?");
            $dup_stmt->bind_param("ssi", $item_name, $category, $id);
            $dup_stmt->execute();
            if ($dup_stmt->get_result()->num_rows > 0) {
                throw new Exception('Another relief good with this name and category already exists.');
            }
            
            // Update relief good
            $stmt = $conn->prepare("UPDATE relief_goods SET item_name = ?, description = ?, category = ?, quantity = ?, unit = ?, minimum_stock = ? WHERE id = ?");
            $stmt->bind_param("sssissi", $item_name, $description, $category, $quantity, $unit, $minimum_stock, $id);
            
            if ($stmt->execute()) {
                // Update status based on new quantity
                $new_status = updateReliefGoodStatus($conn, $id);
                
                // Log audit trail
                logAudit($conn, $admin_id, 'Edit Relief Good', "Updated relief good: {$old_data['item_name']} → $item_name (ID: $id)");
                
                echo json_encode([
                    'success' => true,
                    'message' => 'Relief good updated successfully!',
                    'data' => [
                        'id' => $id,
                        'item_name' => $item_name,
                        'description' => $description,
                        'category' => $category,
                        'quantity' => $quantity,
                        'unit' => $unit,
                        'status' => $new_status,
                        'updated_at' => date('Y-m-d H:i:s')
                    ]
                ]);
            } else {
                throw new Exception('Failed to update relief good in database.');
            }
            break;
            
        case 'delete':
            // Delete relief good
            $id = intval($_POST['id'] ?? 0);
            
            if ($id <= 0) {
                throw new Exception('Invalid relief good ID.');
            }
            
            // Check if item exists and get details for audit
            $check_stmt = $conn->prepare("SELECT item_name, quantity FROM relief_goods WHERE id = ?");
            $check_stmt->bind_param("i", $id);
            $check_stmt->execute();
            $result = $check_stmt->get_result();
            if ($result->num_rows === 0) {
                throw new Exception('Relief good not found.');
            }
            $item_data = $result->fetch_assoc();
            
            // Check if item is used in any relief packs (if relief_pack_items table exists)
            $pack_check = $conn->query("SHOW TABLES LIKE 'relief_pack_items'");
            if ($pack_check->num_rows > 0) {
                $usage_stmt = $conn->prepare("SELECT COUNT(*) as count FROM relief_pack_items WHERE relief_good_id = ?");
                $usage_stmt->bind_param("i", $id);
                $usage_stmt->execute();
                $usage_result = $usage_stmt->get_result();
                $usage_count = $usage_result->fetch_assoc()['count'];
                
                if ($usage_count > 0) {
                    throw new Exception('Cannot delete this relief good because it is used in ' . $usage_count . ' relief pack(s). Remove it from all packs first.');
                }
            }
            
            // Check if item is used in any distributions
            $dist_check = $conn->query("SHOW TABLES LIKE 'relief_distribution'");
            if ($dist_check->num_rows > 0) {
                $dist_stmt = $conn->prepare("SELECT COUNT(*) as count FROM relief_distribution WHERE relief_good_id = ?");
                $dist_stmt->bind_param("i", $id);
                $dist_stmt->execute();
                $dist_result = $dist_stmt->get_result();
                $dist_count = $dist_result->fetch_assoc()['count'];
                
                if ($dist_count > 0) {
                    throw new Exception('Cannot delete this relief good because it has been used in ' . $dist_count . ' distribution(s).');
                }
            }
            
            // Delete the relief good
            $stmt = $conn->prepare("DELETE FROM relief_goods WHERE id = ?");
            $stmt->bind_param("i", $id);
            
            if ($stmt->execute()) {
                // Log audit trail
                logAudit($conn, $admin_id, 'Delete Relief Good', "Deleted relief good: {$item_data['item_name']} (ID: $id, Qty: {$item_data['quantity']})");
                
                echo json_encode([
                    'success' => true,
                    'message' => 'Relief good deleted successfully!'
                ]);
            } else {
                throw new Exception('Failed to delete relief good from database.');
            }
            break;
            
        case 'get':
            // Get single relief good details
            $id = intval($_POST['id'] ?? 0);
            
            if ($id <= 0) {
                throw new Exception('Invalid relief good ID.');
            }
            
            $stmt = $conn->prepare("SELECT * FROM relief_goods WHERE id = ?");
            $stmt->bind_param("i", $id);
            $stmt->execute();
            $result = $stmt->get_result();
            
            if ($row = $result->fetch_assoc()) {
                echo json_encode([
                    'success' => true,
                    'data' => $row
                ]);
            } else {
                throw new Exception('Relief good not found.');
            }
            break;
            
        case 'update_stock':
            // Update stock quantity (for inventory adjustments)
            $id = intval($_POST['id'] ?? 0);
            $new_quantity = intval($_POST['quantity'] ?? 0);
            $reason = trim($_POST['reason'] ?? '');
            
            if ($id <= 0 || $new_quantity < 0) {
                throw new Exception('Invalid data provided.');
            }
            
            // Get current quantity for audit
            $check_stmt = $conn->prepare("SELECT item_name, quantity FROM relief_goods WHERE id = ?");
            $check_stmt->bind_param("i", $id);
            $check_stmt->execute();
            $result = $check_stmt->get_result();
            if ($result->num_rows === 0) {
                throw new Exception('Relief good not found.');
            }
            $current_data = $result->fetch_assoc();
            $old_quantity = $current_data['quantity'];
            
            // Update quantity
            $stmt = $conn->prepare("UPDATE relief_goods SET quantity = ? WHERE id = ?");
            $stmt->bind_param("ii", $new_quantity, $id);
            
            if ($stmt->execute()) {
                // Update status based on new quantity
                $new_status = updateReliefGoodStatus($conn, $id);
                
                // Log audit trail
                $change_desc = "Stock adjustment for {$current_data['item_name']} (ID: $id): $old_quantity → $new_quantity";
                if (!empty($reason)) {
                    $change_desc .= " | Reason: $reason";
                }
                logAudit($conn, $admin_id, 'Update Stock', $change_desc);
                
                echo json_encode([
                    'success' => true,
                    'message' => 'Stock updated successfully!',
                    'data' => [
                        'id' => $id,
                        'old_quantity' => $old_quantity,
                        'new_quantity' => $new_quantity,
                        'status' => $new_status
                    ]
                ]);
            } else {
                throw new Exception('Failed to update stock in database.');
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
            
            // Items by category
            $result = $conn->query("SELECT category, COUNT(*) as count FROM relief_goods GROUP BY category");
            while ($row = $result->fetch_assoc()) {
                $stats['by_category'][$row['category']] = $row['count'];
            }
            
            // Low stock items
            $result = $conn->query("SELECT * FROM relief_goods WHERE status = 'Low Stock' OR status = 'Out of Stock' ORDER BY quantity ASC LIMIT 10");
            $stats['low_stock_items'] = [];
            while ($row = $result->fetch_assoc()) {
                $stats['low_stock_items'][] = $row;
            }
            
            // Total quantity across all items
            $result = $conn->query("SELECT SUM(quantity) as total_quantity FROM relief_goods");
            $stats['total_quantity'] = $result->fetch_assoc()['total_quantity'] ?? 0;
            
            echo json_encode([
                'success' => true,
                'data' => $stats
            ]);
            break;
            
        default:
            throw new Exception('Invalid action specified.');
    }
    
} catch (Exception $e) {
    http_response_code(400);
    echo json_encode([
        'success' => false,
        'message' => $e->getMessage()
    ]);
    
    // Log error for debugging
    error_log("Relief Goods Handler Error: " . $e->getMessage());
}
?>