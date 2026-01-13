<?php
class SessionManager {
    private $conn;
    private $timeout = 1800; // 30 minutes
    
    public function __construct($database_connection) {
        $this->conn = $database_connection;
        
        // Start session if not already started
        if (session_status() == PHP_SESSION_NONE) {
            session_start();
        }
        
        // Prevent caching
        header("Cache-Control: no-cache, no-store, must-revalidate");
        header("Pragma: no-cache");
        header("Expires: 0");
    }
    
    public function createSession($admin_id, $username, $role) {
        try {
            // Generate session ID
            $session_id = session_id();
            
            // Set session variables
            $_SESSION['admin_id'] = $admin_id;
            $_SESSION['admin_username'] = $username;
            $_SESSION['admin_role'] = $role;
            $_SESSION['login_time'] = time();
            $_SESSION['last_active'] = time();
            $_SESSION['session_token'] = bin2hex(random_bytes(32));
            
            // Store session in database with basic columns only
            $stmt = $this->conn->prepare("INSERT INTO active_sessions (session_id, username, role, last_active) VALUES (?, ?, ?, NOW())");
            $stmt->bind_param("sss", $session_id, $username, $role);
            $stmt->execute();
            
            // Log the login in audit_log
            $this->logAction('LOGIN', $username, $role, $session_id, "User logged in successfully");
            
            return true;
        } catch (Exception $e) {
            error_log("Session creation error: " . $e->getMessage());
            return false;
        }
    }
    
    public function validateSession() {
        // Check if session variables exist
        if (!isset($_SESSION['admin_id']) || !isset($_SESSION['admin_username']) || !isset($_SESSION['last_active'])) {
            return false;
        }
        
        // Check for timeout
        if (time() - $_SESSION['last_active'] > $this->timeout) {
            $this->destroySession();
            return false;
        }
        
        // Update last active time
        $_SESSION['last_active'] = time();
        
        // Update database
        try {
            $session_id = session_id();
            $stmt = $this->conn->prepare("UPDATE active_sessions SET last_active = NOW() WHERE session_id = ?");
            $stmt->bind_param("s", $session_id);
            $stmt->execute();
        } catch (Exception $e) {
            // Non-critical error
        }
        
        return true;
    }
    
    public function destroySession() {
        try {
            // Remove from database
            $session_id = session_id();
            if (!empty($session_id)) {
                $stmt = $this->conn->prepare("DELETE FROM active_sessions WHERE session_id = ?");
                $stmt->bind_param("s", $session_id);
                $stmt->execute();
            }
            
            // Log the logout
            if (isset($_SESSION['admin_username']) && isset($_SESSION['admin_role'])) {
                $this->logAction('LOGOUT', $_SESSION['admin_username'], $_SESSION['admin_role'], $session_id, "User logged out");
            }
            
            // Clear session variables
            $_SESSION = array();
            
            // Destroy session cookie
            if (ini_get("session.use_cookies")) {
                $params = session_get_cookie_params();
                setcookie(session_name(), '', time() - 42000,
                    $params["path"], $params["domain"],
                    $params["secure"], $params["httponly"]
                );
            }
            
            // Destroy session
            session_destroy();
            
        } catch (Exception $e) {
            error_log("Session destruction error: " . $e->getMessage());
        }
    }
    
    public function requireAuth($login_page = 'arco_adminLogin.php') {
        if (!$this->validateSession()) {
            // Check if it's a timeout
            if (isset($_SESSION['last_active']) && (time() - $_SESSION['last_active'] > $this->timeout)) {
                header("Location: $login_page?timeout=1");
            } else {
                header("Location: $login_page");
            }
            exit();
        }
    }
    
    public function getSessionInfo() {
        if ($this->validateSession()) {
            return [
                'admin_id' => $_SESSION['admin_id'],
                'username' => $_SESSION['admin_username'],
                'role' => $_SESSION['admin_role'],
                'login_time' => $_SESSION['login_time'],
                'last_active' => $_SESSION['last_active']
            ];
        }
        return null;
    }
    
    public function isTimeoutSoon($warning_time = 300) { // 5 minutes warning
        if (!$this->validateSession()) {
            return false;
        }
        
        $time_left = $this->timeout - (time() - $_SESSION['last_active']);
        return $time_left <= $warning_time && $time_left > 0;
    }
    
    public function getTimeLeft() {
        if (!$this->validateSession()) {
            return 0;
        }
        
        return max(0, $this->timeout - (time() - $_SESSION['last_active']));
    }
    
    private function logAction($action, $username, $role, $session_id, $details) {
        try {
            $stmt = $this->conn->prepare("INSERT INTO audit_log (action, username, role, session_id, details) VALUES (?, ?, ?, ?, ?)");
            $stmt->bind_param("sssss", $action, $username, $role, $session_id, $details);
            $stmt->execute();
        } catch (Exception $e) {
            error_log("Audit log error: " . $e->getMessage());
        }
    }
    
    public function cleanExpiredSessions() {
        try {
            $stmt = $this->conn->prepare("DELETE FROM active_sessions WHERE last_active < DATE_SUB(NOW(), INTERVAL ? SECOND)");
            $stmt->bind_param("i", $this->timeout);
            $stmt->execute();
        } catch (Exception $e) {
            error_log("Session cleanup error: " . $e->getMessage());
        }
    }
}
?>