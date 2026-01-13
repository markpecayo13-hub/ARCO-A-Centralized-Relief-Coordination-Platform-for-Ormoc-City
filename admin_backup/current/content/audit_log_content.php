<?php
// Audit Log content
$date_from = isset($_GET['date_from']) ? $_GET['date_from'] : '';
$date_to = isset($_GET['date_to']) ? $_GET['date_to'] : '';
$action_filter = isset($_GET['action']) ? $_GET['action'] : '';
$user_filter = isset($_GET['user']) ? $_GET['user'] : '';

// Build query with filters
$query = "SELECT al.*, au.username as admin_name
          FROM audit_log al
          LEFT JOIN admin_users au ON al.admin_user_id = au.id
          WHERE 1=1";
$params = [];

if (!empty($date_from)) {
    $query .= " AND DATE(al.timestamp) >= ?";
    $params[] = $date_from;
}

if (!empty($date_to)) {
    $query .= " AND DATE(al.timestamp) <= ?";
    $params[] = $date_to;
}

if (!empty($action_filter)) {
    $query .= " AND al.action LIKE ?";
    $params[] = "%$action_filter%";
}

if (!empty($user_filter)) {
    $query .= " AND al.admin_user_id = ?";
    $params[] = $user_filter;
}

$query .= " ORDER BY al.timestamp DESC LIMIT 100";

try {
    $stmt = $conn->prepare($query);
    if (!empty($params)) {
        $types = str_repeat('s', count($params));
        $stmt->bind_param($types, ...$params);
    }
    $stmt->execute();
    $audit_logs = $stmt->get_result();

    // Get admin users for filter
    $users_query = "SELECT id, username FROM admin_users ORDER BY username";
    $admin_users = $conn->query($users_query);

    // Get activity statistics
    $stats_query = "SELECT 
                        COUNT(*) as total_activities_today,
                        COUNT(DISTINCT admin_user_id) as active_admins_today,
                        COUNT(CASE WHEN action LIKE '%login%' THEN 1 END) as logins_today,
                        COUNT(CASE WHEN action LIKE '%error%' OR action LIKE '%failed%' THEN 1 END) as errors_today
                    FROM audit_log 
                    WHERE DATE(timestamp) = CURDATE()";
    $stats_result = $conn->query($stats_query);
    $stats = $stats_result->fetch_assoc();
} catch (Exception $e) {
    $error_message = "Database error: " . $e->getMessage();
}

// Function to get action icon and color
function getActionDetails($action) {
    $action_lower = strtolower($action);
    
    if (strpos($action_lower, 'login') !== false) {
        return ['icon' => 'fas fa-sign-in-alt', 'color' => 'success'];
    } elseif (strpos($action_lower, 'logout') !== false) {
        return ['icon' => 'fas fa-sign-out-alt', 'color' => 'info'];
    } elseif (strpos($action_lower, 'create') !== false || strpos($action_lower, 'add') !== false) {
        return ['icon' => 'fas fa-plus', 'color' => 'primary'];
    } elseif (strpos($action_lower, 'update') !== false || strpos($action_lower, 'edit') !== false) {
        return ['icon' => 'fas fa-edit', 'color' => 'warning'];
    } elseif (strpos($action_lower, 'delete') !== false) {
        return ['icon' => 'fas fa-trash', 'color' => 'danger'];
    } elseif (strpos($action_lower, 'view') !== false || strpos($action_lower, 'access') !== false) {
        return ['icon' => 'fas fa-eye', 'color' => 'secondary'];
    } elseif (strpos($action_lower, 'error') !== false || strpos($action_lower, 'failed') !== false) {
        return ['icon' => 'fas fa-exclamation-triangle', 'color' => 'danger'];
    } else {
        return ['icon' => 'fas fa-info-circle', 'color' => 'secondary'];
    }
}
?>

<div class="d-flex justify-content-between flex-wrap flex-md-nowrap align-items-center pt-3 pb-2 mb-3 border-bottom">
    <h1 class="h2 text-primary-custom">Audit Log</h1>
    <div class="btn-toolbar mb-2 mb-md-0">
        <div class="btn-group">
            <button type="button" class="btn btn-outline-primary-custom btn-export-log" data-action="export">
                <i class="fas fa-download me-2"></i>Export Log
            </button>
            <button type="button" class="btn btn-outline-danger btn-clear-logs" data-action="clear">
                <i class="fas fa-trash me-2"></i>Clear Old Logs
            </button>
        </div>
    </div>
</div>

<?php if (isset($error_message)): ?>
<div class="alert alert-danger" role="alert">
    <i class="fas fa-exclamation-triangle me-2"></i><?php echo htmlspecialchars($error_message); ?>
</div>
<?php endif; ?>

<!-- Statistics Cards -->
<?php if (isset($stats)): ?>
<div class="row mb-4">
    <div class="col-lg-3 col-md-6 mb-3">
        <div class="card stats-card border-left-primary">
            <div class="card-body">
                <div class="row no-gutters align-items-center">
                    <div class="col mr-2">
                        <div class="text-xs font-weight-bold text-primary-custom text-uppercase mb-1">Activities Today</div>
                        <div class="h5 mb-0 font-weight-bold text-gray-800"><?php echo $stats['total_activities_today']; ?></div>
                    </div>
                    <div class="col-auto">
                        <i class="fas fa-chart-line fa-2x text-gray-300"></i>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <div class="col-lg-3 col-md-6 mb-3">
        <div class="card stats-card border-left-success">
            <div class="card-body">
                <div class="row no-gutters align-items-center">
                    <div class="col mr-2">
                        <div class="text-xs font-weight-bold text-success text-uppercase mb-1">Active Admins</div>
                        <div class="h5 mb-0 font-weight-bold text-gray-800"><?php echo $stats['active_admins_today']; ?></div>
                    </div>
                    <div class="col-auto">
                        <i class="fas fa-users fa-2x text-gray-300"></i>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <div class="col-lg-3 col-md-6 mb-3">
        <div class="card stats-card border-left-info">
            <div class="card-body">
                <div class="row no-gutters align-items-center">
                    <div class="col mr-2">
                        <div class="text-xs font-weight-bold text-info text-uppercase mb-1">Logins Today</div>
                        <div class="h5 mb-0 font-weight-bold text-gray-800"><?php echo $stats['logins_today']; ?></div>
                    </div>
                    <div class="col-auto">
                        <i class="fas fa-sign-in-alt fa-2x text-gray-300"></i>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <div class="col-lg-3 col-md-6 mb-3">
        <div class="card stats-card border-left-danger">
            <div class="card-body">
                <div class="row no-gutters align-items-center">
                    <div class="col mr-2">
                        <div class="text-xs font-weight-bold text-danger text-uppercase mb-1">Errors Today</div>
                        <div class="h5 mb-0 font-weight-bold text-gray-800"><?php echo $stats['errors_today']; ?></div>
                    </div>
                    <div class="col-auto">
                        <i class="fas fa-exclamation-triangle fa-2x text-gray-300"></i>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>
<?php endif; ?>

<!-- Filters -->
<div class="card mb-4">
    <div class="card-body">
        <form method="GET" class="row g-3">
            <div class="col-md-2">
                <label for="date_from" class="form-label">Date From</label>
                <input type="date" class="form-control" id="date_from" name="date_from" 
                       value="<?php echo htmlspecialchars($date_from); ?>">
            </div>
            <div class="col-md-2">
                <label for="date_to" class="form-label">Date To</label>
                <input type="date" class="form-control" id="date_to" name="date_to" 
                       value="<?php echo htmlspecialchars($date_to); ?>">
            </div>
            <div class="col-md-3">
                <label for="action" class="form-label">Action</label>
                <input type="text" class="form-control" id="action" name="action" 
                       value="<?php echo htmlspecialchars($action_filter); ?>" 
                       placeholder="Search by action...">
            </div>
            <div class="col-md-3">
                <label for="user" class="form-label">Admin User</label>
                <select class="form-select" id="user" name="user">
                    <option value="">All Users</option>
                    <?php if (isset($admin_users)): ?>
                        <?php while ($user = $admin_users->fetch_assoc()): ?>
                        <option value="<?php echo $user['id']; ?>" 
                                <?php echo $user_filter == $user['id'] ? 'selected' : ''; ?>>
                            <?php echo htmlspecialchars($user['username']); ?>
                        </option>
                        <?php endwhile; ?>
                    <?php endif; ?>
                </select>
            </div>
            <div class="col-md-2">
                <label class="form-label">&nbsp;</label>
                <div class="d-flex gap-2">
                    <button type="submit" class="btn btn-outline-primary-custom">
                        <i class="fas fa-search"></i>
                    </button>
                    <a href="?" class="btn btn-outline-secondary">
                        <i class="fas fa-times"></i>
                    </a>
                </div>
            </div>
        </form>
    </div>
</div>

<!-- Audit Log Timeline -->
<div class="card shadow">
    <div class="card-header">
        <h6 class="m-0 font-weight-bold text-primary-custom">Recent Activities (Last 100 entries)</h6>
    </div>
    <div class="card-body">
        <?php if (isset($audit_logs) && $audit_logs->num_rows > 0): ?>
        <div class="audit-timeline">
            <?php while ($log = $audit_logs->fetch_assoc()): ?>
                <?php $action_details = getActionDetails($log['action']); ?>
                <div class="audit-entry">
                    <div class="audit-icon">
                        <i class="<?php echo $action_details['icon']; ?> text-<?php echo $action_details['color']; ?>"></i>
                    </div>
                    <div class="audit-content">
                        <div class="audit-header">
                            <strong><?php echo htmlspecialchars($log['admin_name'] ?? 'System'); ?></strong>
                            <span class="badge bg-<?php echo $action_details['color']; ?> ms-2">
                                <?php echo htmlspecialchars($log['action']); ?>
                            </span>
                            <small class="text-muted ms-auto">
                                <?php echo date('M j, Y g:i A', strtotime($log['timestamp'])); ?>
                            </small>
                        </div>
                        <?php if (!empty($log['description'])): ?>
                        <div class="audit-description">
                            <?php echo htmlspecialchars($log['description']); ?>
                        </div>
                        <?php endif; ?>
                        <?php if (!empty($log['ip_address'])): ?>
                        <div class="audit-meta">
                            <small class="text-muted">
                                <i class="fas fa-globe me-1"></i>IP: <?php echo htmlspecialchars($log['ip_address']); ?>
                                <?php if (!empty($log['user_agent'])): ?>
                                | <i class="fas fa-desktop me-1"></i><?php echo htmlspecialchars(substr($log['user_agent'], 0, 50)); ?>...
                                <?php endif; ?>
                            </small>
                        </div>
                        <?php endif; ?>
                    </div>
                </div>
            <?php endwhile; ?>
        </div>
        <?php else: ?>
        <div class="text-center py-5">
            <i class="fas fa-history fa-3x text-muted mb-3"></i>
            <h5 class="text-muted">No audit logs found</h5>
            <p class="text-muted">Activities will appear here as they occur.</p>
        </div>
        <?php endif; ?>
    </div>
</div>

<style>
.audit-timeline {
    position: relative;
}

.audit-entry {
    display: flex;
    align-items: flex-start;
    margin-bottom: 1.5rem;
    padding-bottom: 1.5rem;
    border-bottom: 1px solid #e9ecef;
}

.audit-entry:last-child {
    border-bottom: none;
    margin-bottom: 0;
    padding-bottom: 0;
}

.audit-icon {
    width: 40px;
    height: 40px;
    border-radius: 50%;
    background-color: #f8f9fa;
    display: flex;
    align-items: center;
    justify-content: center;
    margin-right: 1rem;
    flex-shrink: 0;
}

.audit-content {
    flex: 1;
}

.audit-header {
    display: flex;
    align-items: center;
    margin-bottom: 0.5rem;
    flex-wrap: wrap;
    gap: 0.5rem;
}

.audit-description {
    color: #6c757d;
    margin-bottom: 0.5rem;
}

.audit-meta {
    font-size: 0.875rem;
}
</style>

<script>
function exportAuditLog() {
    // Get current filter parameters
    const params = new URLSearchParams();
    
    const dateFrom = document.getElementById('date_from').value;
    const dateTo = document.getElementById('date_to').value;
    const action = document.getElementById('action').value;
    const user = document.getElementById('user').value;
    
    if (dateFrom) params.append('date_from', dateFrom);
    if (dateTo) params.append('date_to', dateTo);
    if (action) params.append('action', action);
    if (user) params.append('user', user);
    
    // In a real implementation, this would trigger a download
    alert('Export audit log functionality will be implemented. Filters: ' + params.toString());
}

function clearOldLogs() {
    if (confirm('This will permanently delete audit logs older than 90 days. Are you sure?')) {
        alert('Clear old logs functionality will be implemented.');
    }
}

// Set default date range (last 7 days)
if (!document.getElementById('date_from').value) {
    const weekAgo = new Date();
    weekAgo.setDate(weekAgo.getDate() - 7);
    document.getElementById('date_from').value = weekAgo.toISOString().split('T')[0];
}

if (!document.getElementById('date_to').value) {
    const today = new Date();
    document.getElementById('date_to').value = today.toISOString().split('T')[0];
}
</script>

<script>
document.addEventListener('click', function(e) {
    const exportBtn = e.target.closest('.btn-export-log');
    if (exportBtn) {
        exportAuditLog();
        return;
    }

    const clearBtn = e.target.closest('.btn-clear-logs');
    if (clearBtn) {
        clearOldLogs();
        return;
    }
});
</script>
