<?php
// Common functions for admin handlers

// Function to validate and sanitize input
function sanitizeInput($input, $type = 'string') {
    switch ($type) {
        case 'string':
            return trim(htmlspecialchars($input, ENT_QUOTES, 'UTF-8'));
        case 'int':
            return intval($input);
        case 'float':
            return floatval($input);
        case 'email':
            return filter_var(trim($input), FILTER_VALIDATE_EMAIL);
        default:
            return trim($input);
    }
}

// Function to validate required fields
function validateRequiredFields($fields, $data) {
    $missing = [];
    
    foreach ($fields as $field) {
        if (!isset($data[$field]) || empty(trim($data[$field]))) {
            $missing[] = $field;
        }
    }
    
    if (!empty($missing)) {
        throw new Exception('Missing required fields: ' . implode(', ', $missing));
    }
}

// Function to check admin permissions
function checkAdminAuth() {
    if (!isset($_SESSION['admin_id']) || !isset($_SESSION['admin_username'])) {
        http_response_code(401);
        echo json_encode(['success' => false, 'message' => 'Unauthorized access']);
        exit();
    }
}

// Function to log admin actions
function logAdminAction($conn, $admin_id, $action, $description, $details = null) {
    $ip_address = $_SERVER['REMOTE_ADDR'] ?? 'Unknown';
    $user_agent = substr($_SERVER['HTTP_USER_AGENT'] ?? 'Unknown', 0, 255);
    
    $stmt = $conn->prepare("INSERT INTO audit_log (admin_user_id, action, description, ip_address, user_agent, details) VALUES (?, ?, ?, ?, ?, ?)");
    $details_json = $details ? json_encode($details) : null;
    $stmt->bind_param("isssss", $admin_id, $action, $description, $ip_address, $user_agent, $details_json);
    
    return $stmt->execute();
}

// Function to format response
function sendResponse($success, $message, $data = null, $http_code = null) {
    if ($http_code) {
        http_response_code($http_code);
    }
    
    $response = [
        'success' => $success,
        'message' => $message,
        'timestamp' => date('Y-m-d H:i:s')
    ];
    
    if ($data !== null) {
        $response['data'] = $data;
    }
    
    echo json_encode($response);
    exit();
}

// Function to validate item quantity and update status
function updateItemStatus($conn, $table, $id, $quantity_field = 'quantity') {
    // Get current quantity and minimum stock
    $stmt = $conn->prepare("SELECT $quantity_field, minimum_stock FROM $table WHERE id = ?");
    $stmt->bind_param("i", $id);
    $stmt->execute();
    $result = $stmt->get_result();
    
    if ($row = $result->fetch_assoc()) {
        $quantity = $row[$quantity_field];
        $minimum_stock = $row['minimum_stock'] ?? 10;
        
        // Determine status
        if ($quantity <= 0) {
            $status = 'Out of Stock';
        } elseif ($quantity <= $minimum_stock) {
            $status = 'Low Stock';
        } else {
            $status = 'In Stock';
        }
        
        // Update status
        $update_stmt = $conn->prepare("UPDATE $table SET status = ? WHERE id = ?");
        $update_stmt->bind_param("si", $status, $id);
        $update_stmt->execute();
        
        return $status;
    }
    
    return null;
}

// Function to check if item is being used in other tables
function checkItemUsage($conn, $item_id, $checks = []) {
    $usage = [];
    
    foreach ($checks as $table => $field) {
        $stmt = $conn->prepare("SELECT COUNT(*) as count FROM $table WHERE $field = ?");
        $stmt->bind_param("i", $item_id);
        $stmt->execute();
        $result = $stmt->get_result();
        $count = $result->fetch_assoc()['count'];
        
        if ($count > 0) {
            $usage[$table] = $count;
        }
    }
    
    return $usage;
}

// Function to generate unique filename for uploads
function generateUniqueFilename($original_name, $prefix = '') {
    $extension = pathinfo($original_name, PATHINFO_EXTENSION);
    $filename = pathinfo($original_name, PATHINFO_FILENAME);
    
    $safe_filename = preg_replace('/[^a-zA-Z0-9\-_]/', '', $filename);
    $unique_name = $prefix . $safe_filename . '_' . time() . '_' . rand(1000, 9999);
    
    return $unique_name . '.' . $extension;
}

// Function to validate image upload
function validateImageUpload($file, $max_size = 5242880, $allowed_types = ['image/jpeg', 'image/png', 'image/gif']) {
    if ($file['error'] !== UPLOAD_ERR_OK) {
        throw new Exception('File upload failed with error code: ' . $file['error']);
    }
    
    if ($file['size'] > $max_size) {
        throw new Exception('File size exceeds maximum allowed size of ' . number_format($max_size / 1048576, 1) . 'MB');
    }
    
    $finfo = finfo_open(FILEINFO_MIME_TYPE);
    $mime_type = finfo_file($finfo, $file['tmp_name']);
    finfo_close($finfo);
    
    if (!in_array($mime_type, $allowed_types)) {
        throw new Exception('Invalid file type. Only ' . implode(', ', $allowed_types) . ' are allowed.');
    }
    
    return true;
}

// Function to create thumbnail
function createThumbnail($source_path, $thumb_path, $width = 150, $height = 150) {
    $image_info = getimagesize($source_path);
    
    if (!$image_info) {
        return false;
    }
    
    $source_width = $image_info[0];
    $source_height = $image_info[1];
    $mime_type = $image_info['mime'];
    
    // Create source image
    switch ($mime_type) {
        case 'image/jpeg':
            $source_image = imagecreatefromjpeg($source_path);
            break;
        case 'image/png':
            $source_image = imagecreatefrompng($source_path);
            break;
        case 'image/gif':
            $source_image = imagecreatefromgif($source_path);
            break;
        default:
            return false;
    }
    
    // Calculate dimensions for aspect ratio preservation
    $aspect_ratio = $source_width / $source_height;
    
    if ($width / $height > $aspect_ratio) {
        $width = $height * $aspect_ratio;
    } else {
        $height = $width / $aspect_ratio;
    }
    
    // Create thumbnail
    $thumb_image = imagecreatetruecolor($width, $height);
    
    // Preserve transparency for PNG and GIF
    if ($mime_type == 'image/png' || $mime_type == 'image/gif') {
        imagealphablending($thumb_image, false);
        imagesavealpha($thumb_image, true);
        $transparent = imagecolorallocatealpha($thumb_image, 255, 255, 255, 127);
        imagefilledrectangle($thumb_image, 0, 0, $width, $height, $transparent);
    }
    
    imagecopyresampled($thumb_image, $source_image, 0, 0, 0, 0, $width, $height, $source_width, $source_height);
    
    // Save thumbnail
    switch ($mime_type) {
        case 'image/jpeg':
            imagejpeg($thumb_image, $thumb_path, 90);
            break;
        case 'image/png':
            imagepng($thumb_image, $thumb_path);
            break;
        case 'image/gif':
            imagegif($thumb_image, $thumb_path);
            break;
    }
    
    imagedestroy($source_image);
    imagedestroy($thumb_image);
    
    return true;
}

// Function to format file size
function formatFileSize($bytes, $precision = 2) {
    $units = array('B', 'KB', 'MB', 'GB', 'TB');
    
    for ($i = 0; $bytes > 1024 && $i < count($units) - 1; $i++) {
        $bytes /= 1024;
    }
    
    return round($bytes, $precision) . ' ' . $units[$i];
}

// Function to generate CSV download
function downloadCSV($data, $filename, $headers = []) {
    header('Content-Type: text/csv');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Pragma: no-cache');
    header('Expires: 0');
    
    $output = fopen('php://output', 'w');
    
    // Add headers if provided
    if (!empty($headers)) {
        fputcsv($output, $headers);
    }
    
    // Add data rows
    foreach ($data as $row) {
        fputcsv($output, $row);
    }
    
    fclose($output);
    exit();
}

// Function to paginate results
function paginate($conn, $base_query, $params = [], $page = 1, $per_page = 20) {
    $offset = ($page - 1) * $per_page;
    
    // Get total count
    $count_query = "SELECT COUNT(*) as total FROM (" . $base_query . ") as count_table";
    $count_stmt = $conn->prepare($count_query);
    
    if (!empty($params)) {
        $types = str_repeat('s', count($params));
        $count_stmt->bind_param($types, ...$params);
    }
    
    $count_stmt->execute();
    $total_records = $count_stmt->get_result()->fetch_assoc()['total'];
    
    // Get paginated results
    $paginated_query = $base_query . " LIMIT ? OFFSET ?";
    $stmt = $conn->prepare($paginated_query);
    
    $all_params = array_merge($params, [$per_page, $offset]);
    $types = str_repeat('s', count($params)) . 'ii';
    $stmt->bind_param($types, ...$all_params);
    
    $stmt->execute();
    $results = $stmt->get_result();
    
    return [
        'data' => $results,
        'pagination' => [
            'current_page' => $page,
            'per_page' => $per_page,
            'total_records' => $total_records,
            'total_pages' => ceil($total_records / $per_page),
            'has_next' => $page < ceil($total_records / $per_page),
            'has_previous' => $page > 1
        ]
    ];
}
?>