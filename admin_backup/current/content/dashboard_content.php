<?php
// Dashboard content - this will be loaded via AJAX

// Get dashboard statistics
try {
    // Total relief goods
    $query = "SELECT COUNT(*) as total FROM relief_goods";
    $result = $conn->query($query);
    $total_relief_goods = $result ? $result->fetch_assoc()['total'] : 0;

    // Low stock items
    $query = "SELECT COUNT(*) as total FROM relief_goods WHERE status = 'Low Stock'";
    $result = $conn->query($query);
    $low_stock_items = $result ? $result->fetch_assoc()['total'] : 0;

    // Out of stock items
    $query = "SELECT COUNT(*) as total FROM relief_goods WHERE status = 'Out of Stock'";
    $result = $conn->query($query);
    $out_of_stock_items = $result ? $result->fetch_assoc()['total'] : 0;

    // Total relief packs
    try {
        $query = "SELECT COUNT(*) as total FROM relief_packs";
        $result = $conn->query($query);
        $total_relief_packs = $result ? $result->fetch_assoc()['total'] : 0;
    } catch (Exception $e) {
        $total_relief_packs = 0;
    }

    // Total residents
    try {
        $query = "SELECT COUNT(*) as total FROM residents WHERE status = 'Active'";
        $result = $conn->query($query);
        $total_residents = $result ? $result->fetch_assoc()['total'] : 0;
    } catch (Exception $e) {
        $total_residents = 0;
    }

    // Recent activity from audit log
    try {
        $query = "SELECT action, username, timestamp, details FROM audit_log ORDER BY timestamp DESC LIMIT 5";
        $recent_activity = $conn->query($query);
    } catch (Exception $e) {
        $recent_activity = false;
    }

} catch (Exception $e) {
    $error_message = "Database error: " . $e->getMessage();
    $total_relief_goods = 0;
    $low_stock_items = 0;
    $out_of_stock_items = 0;
    $total_relief_packs = 0;
    $total_residents = 0;
    $recent_activity = false;
}
?>

<div class="d-flex justify-content-between flex-wrap flex-md-nowrap align-items-center pt-3 pb-2 mb-3 border-bottom">
    <h1 class="h2 text-primary-custom">Dashboard</h1>
    <div class="btn-toolbar mb-2 mb-md-0">
        <div class="text-muted">
            Welcome back, <strong><?php echo htmlspecialchars($admin_username); ?></strong>
            <span class="badge bg-primary-custom ms-2"><?php echo htmlspecialchars($admin_role); ?></span>
        </div>
    </div>
</div>

<?php if (isset($error_message)): ?>
<div class="alert alert-danger" role="alert">
    <i class="fas fa-exclamation-triangle me-2"></i><?php echo htmlspecialchars($error_message); ?>
</div>
<?php endif; ?>

<!-- Statistics Cards -->
<div class="row mb-4">
    <div class="col-xl-3 col-md-6 mb-4">
        <div class="card stats-card border-left-primary">
            <div class="card-body">
                <div class="row no-gutters align-items-center">
                    <div class="col mr-2">
                        <div class="text-xs font-weight-bold text-primary-custom text-uppercase mb-1">Total Relief Goods</div>
                        <div class="h5 mb-0 font-weight-bold text-gray-800 stats-counter"><?php echo $total_relief_goods; ?></div>
                    </div>
                    <div class="col-auto">
                        <i class="fas fa-boxes fa-2x text-gray-300"></i>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <div class="col-xl-3 col-md-6 mb-4">
        <div class="card stats-card border-left-warning">
            <div class="card-body">
                <div class="row no-gutters align-items-center">
                    <div class="col mr-2">
                        <div class="text-xs font-weight-bold text-warning text-uppercase mb-1">Low Stock Items</div>
                        <div class="h5 mb-0 font-weight-bold text-gray-800 stats-counter"><?php echo $low_stock_items; ?></div>
                    </div>
                    <div class="col-auto">
                        <i class="fas fa-exclamation-triangle fa-2x text-gray-300"></i>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <div class="col-xl-3 col-md-6 mb-4">
        <div class="card stats-card border-left-danger">
            <div class="card-body">
                <div class="row no-gutters align-items-center">
                    <div class="col mr-2">
                        <div class="text-xs font-weight-bold text-danger text-uppercase mb-1">Out of Stock</div>
                        <div class="h5 mb-0 font-weight-bold text-gray-800 stats-counter"><?php echo $out_of_stock_items; ?></div>
                    </div>
                    <div class="col-auto">
                        <i class="fas fa-times-circle fa-2x text-gray-300"></i>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <div class="col-xl-3 col-md-6 mb-4">
        <div class="card stats-card border-left-success">
            <div class="card-body">
                <div class="row no-gutters align-items-center">
                    <div class="col mr-2">
                        <div class="text-xs font-weight-bold text-success text-uppercase mb-1">Active Residents</div>
                        <div class="h5 mb-0 font-weight-bold text-gray-800 stats-counter"><?php echo $total_residents; ?></div>
                    </div>
                    <div class="col-auto">
                        <i class="fas fa-users fa-2x text-gray-300"></i>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>
<!-- Recent Activity -->
<div class="row">
    <div class="col-lg-6 mb-4">
        <div class="card shadow">
            <div class="card-header py-3">
                <h6 class="m-0 font-weight-bold text-primary-custom">Recent Activity</h6>
            </div>
            <div class="card-body">
                <?php if ($recent_activity && $recent_activity->num_rows > 0): ?>
                    <div class="list-group list-group-flush">
                        <?php while ($activity = $recent_activity->fetch_assoc()): ?>
                            <div class="list-group-item border-0 px-0">
                                <div class="d-flex justify-content-between align-items-start">
                                    <div>
                                        <h6 class="mb-1"><?php echo htmlspecialchars($activity['action']); ?></h6>
                                        <p class="mb-1 text-muted small"><?php echo htmlspecialchars($activity['details']); ?></p>
                                        <small class="text-muted">by <?php echo htmlspecialchars($activity['username']); ?></small>
                                    </div>
                                    <small class="text-muted"><?php echo date('M j, g:i A', strtotime($activity['timestamp'])); ?></small>
                                </div>
                            </div>
                        <?php endwhile; ?>
                    </div>
                <?php else: ?>
                    <div class="text-center py-3">
                        <i class="fas fa-clock fa-2x text-muted mb-2"></i>
                        <p class="text-muted">No recent activity</p>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <div class="col-lg-6 mb-4">
        <div class="card shadow">
            <div class="card-header py-3">
                <h6 class="m-0 font-weight-bold text-primary-custom">Quick Stats</h6>
            </div>
            <div class="card-body">
                <div class="row text-center">
                    <div class="col-6 border-right">
                        <div class="py-2">
                            <h4 class="text-primary"><?php echo $total_relief_goods; ?></h4>
                            <small class="text-muted">Total Items</small>
                        </div>
                    </div>
                    <div class="col-6">
                        <div class="py-2">
                            <h4 class="text-warning"><?php echo $low_stock_items; ?></h4>
                            <small class="text-muted">Low Stock</small>
                        </div>
                    </div>
                </div>
                <hr class="my-3">
                <div class="row text-center">
                    <div class="col-6 border-right">
                        <div class="py-2">
                            <h4 class="text-danger"><?php echo $out_of_stock_items; ?></h4>
                            <small class="text-muted">Out of Stock</small>
                        </div>
                    </div>
                    <div class="col-6">
                        <div class="py-2">
                            <h4 class="text-success"><?php echo $total_residents; ?></h4>
                            <small class="text-muted">Residents</small>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>
    </div>
    <div class="card-body">
        <?php if (isset($recent_distributions) && $recent_distributions->num_rows > 0): ?>
        <div class="table-responsive">
            <table class="table table-hover">
                <thead>
                    <tr>
                        <th>Date</th>
                        <th>Pack</th>
                        <th>Recipient</th>
                        <th>Center</th>
                        <th>Quantity</th>
                        <th>Status</th>
                    </tr>
                </thead>
                <tbody>
                    <?php while ($distribution = $recent_distributions->fetch_assoc()): ?>
                    <tr>
                        <td><?php echo date('M j, Y', strtotime($distribution['distribution_date'])); ?></td>
                        <td><?php echo htmlspecialchars($distribution['pack_name'] ?? 'Individual Items'); ?></td>
                        <td><?php echo htmlspecialchars($distribution['recipient_name'] ?? 'Unknown'); ?></td>
                        <td><?php echo htmlspecialchars($distribution['center_name'] ?? 'N/A'); ?></td>
                        <td><?php echo $distribution['quantity_distributed']; ?></td>
                        <td>
                            <span class="badge bg-<?php echo $distribution['status'] == 'Distributed' ? 'success' : 'warning'; ?>">
                                <?php echo $distribution['status']; ?>
                            </span>
                        </td>
                    </tr>
                    <?php endwhile; ?>
                </tbody>
            </table>
        </div>
        <?php else: ?>
        <p class="text-muted">No recent distributions found.</p>
        <?php endif; ?>
    </div>
</div>
