<?php
// Distributions Management content
$date_filter = isset($_GET['date_filter']) ? $_GET['date_filter'] : '';
$status_filter = isset($_GET['status']) ? $_GET['status'] : '';
$center_filter = isset($_GET['center']) ? $_GET['center'] : '';

// Build query with filters
$query = "SELECT rd.*, 
                 rp.pack_name, 
                 rc.name as center_name,
                 CONCAT(r.first_name, ' ', r.last_name) as recipient_name,
                 r.contact_number as recipient_contact
          FROM relief_distribution rd
          LEFT JOIN relief_packs rp ON rd.pack_id = rp.id
          LEFT JOIN relief_centers rc ON rd.relief_center_id = rc.id
// Delegated listener for distributions actions
document.addEventListener('click', function (e) {
    const btn = e.target.closest('button');
    if (!btn) return;
    const action = btn.getAttribute('data-action');
    if (!action) return;

    if (action === 'export-distributions') {
        if (typeof exportDistributions === 'function') exportDistributions();
    }
});

          LEFT JOIN residents r ON rd.recipient_id = r.id
          WHERE 1=1";
$params = [];

if (!empty($date_filter)) {
    $query .= " AND DATE(rd.distribution_date) = ?";
    $params[] = $date_filter;
}

if (!empty($status_filter)) {
    $query .= " AND rd.status = ?";
    $params[] = $status_filter;
}

if (!empty($center_filter)) {
    $query .= " AND rd.relief_center_id = ?";
    $params[] = $center_filter;
}

$query .= " ORDER BY rd.distribution_date DESC";

try {
    $stmt = $conn->prepare($query);
    if (!empty($params)) {
        $types = str_repeat('s', count($params));
        $stmt->bind_param($types, ...$params);
    }
    $stmt->execute();
    $distributions = $stmt->get_result();

    // Get relief centers for filter
    $centers_query = "SELECT id, name FROM relief_centers WHERE status = 'Active' ORDER BY name";
    $centers = $conn->query($centers_query);

    // Get statistics
    $stats_query = "SELECT 
                        COUNT(*) as total_distributions,
                        SUM(quantity_distributed) as total_items_distributed,
                        COUNT(DISTINCT recipient_id) as unique_recipients,
                        COUNT(CASE WHEN status = 'Pending' THEN 1 END) as pending_distributions
                    FROM relief_distribution 
                    WHERE DATE(distribution_date) >= DATE_SUB(CURDATE(), INTERVAL 30 DAY)";
    $stats_result = $conn->query($stats_query);
    $stats = $stats_result->fetch_assoc();
} catch (Exception $e) {
    $error_message = "Database error: " . $e->getMessage();
}
?>

<div class="d-flex justify-content-between flex-wrap flex-md-nowrap align-items-center pt-3 pb-2 mb-3 border-bottom">
    <h1 class="h2 text-primary-custom">Distribution Management</h1>
    <div class="btn-toolbar mb-2 mb-md-0">
        <div class="btn-group me-2">
            <button type="button" class="btn btn-outline-primary-custom" data-action="export-distributions">
                <i class="fas fa-download me-2"></i>Export Report
            </button>
        </div>
        <button type="button" class="btn btn-primary-custom" data-bs-toggle="modal" data-bs-target="#addDistributionModal">
            <i class="fas fa-plus me-2"></i>New Distribution
        </button>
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
                        <div class="text-xs font-weight-bold text-primary-custom text-uppercase mb-1">Total Distributions (30 days)</div>
                        <div class="h5 mb-0 font-weight-bold text-gray-800"><?php echo $stats['total_distributions']; ?></div>
                    </div>
                    <div class="col-auto">
                        <i class="fas fa-box fa-2x text-gray-300"></i>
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
                        <div class="text-xs font-weight-bold text-success text-uppercase mb-1">Items Distributed</div>
                        <div class="h5 mb-0 font-weight-bold text-gray-800"><?php echo $stats['total_items_distributed']; ?></div>
                    </div>
                    <div class="col-auto">
                        <i class="fas fa-gift fa-2x text-gray-300"></i>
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
                        <div class="text-xs font-weight-bold text-info text-uppercase mb-1">Unique Recipients</div>
                        <div class="h5 mb-0 font-weight-bold text-gray-800"><?php echo $stats['unique_recipients']; ?></div>
                    </div>
                    <div class="col-auto">
                        <i class="fas fa-users fa-2x text-gray-300"></i>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <div class="col-lg-3 col-md-6 mb-3">
        <div class="card stats-card border-left-warning">
            <div class="card-body">
                <div class="row no-gutters align-items-center">
                    <div class="col mr-2">
                        <div class="text-xs font-weight-bold text-warning text-uppercase mb-1">Pending</div>
                        <div class="h5 mb-0 font-weight-bold text-gray-800"><?php echo $stats['pending_distributions']; ?></div>
                    </div>
                    <div class="col-auto">
                        <i class="fas fa-clock fa-2x text-gray-300"></i>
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
            <div class="col-md-3">
                <label for="date_filter" class="form-label">Date</label>
                <input type="date" class="form-control" id="date_filter" name="date_filter" 
                       value="<?php echo htmlspecialchars($date_filter); ?>">
            </div>
            <div class="col-md-3">
                <label for="status" class="form-label">Status</label>
                <select class="form-select" id="status" name="status">
                    <option value="">All Statuses</option>
                    <option value="Pending" <?php echo $status_filter == 'Pending' ? 'selected' : ''; ?>>Pending</option>
                    <option value="Distributed" <?php echo $status_filter == 'Distributed' ? 'selected' : ''; ?>>Distributed</option>
                    <option value="Cancelled" <?php echo $status_filter == 'Cancelled' ? 'selected' : ''; ?>>Cancelled</option>
                </select>
            </div>
            <div class="col-md-4">
                <label for="center" class="form-label">Relief Center</label>
                <select class="form-select" id="center" name="center">
                    <option value="">All Centers</option>
                    <?php if (isset($centers)): ?>
                        <?php while ($center = $centers->fetch_assoc()): ?>
                        <option value="<?php echo $center['id']; ?>" 
                                <?php echo $center_filter == $center['id'] ? 'selected' : ''; ?>>
                            <?php echo htmlspecialchars($center['name']); ?>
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

<!-- Distributions Table -->
<div class="card shadow">
    <div class="card-body">
        <?php if (isset($distributions) && $distributions->num_rows > 0): ?>
        <div class="table-responsive">
            <table class="table table-hover">
                <thead>
                    <tr>
                        <th>Distribution ID</th>
                        <th>Date</th>
                        <th>Recipient</th>
                        <th>Items/Pack</th>
                        <th>Quantity</th>
                        <th>Relief Center</th>
                        <th>Status</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php while ($distribution = $distributions->fetch_assoc()): ?>
                    <tr>
                        <td class="fw-bold">#<?php echo str_pad($distribution['id'], 6, '0', STR_PAD_LEFT); ?></td>
                        <td><?php echo date('M j, Y g:i A', strtotime($distribution['distribution_date'])); ?></td>
                        <td>
                            <div><?php echo htmlspecialchars($distribution['recipient_name'] ?? 'Unknown'); ?></div>
                            <small class="text-muted"><?php echo htmlspecialchars($distribution['recipient_contact'] ?? ''); ?></small>
                        </td>
                        <td>
                            <?php if ($distribution['pack_name']): ?>
                                <span class="badge bg-primary"><?php echo htmlspecialchars($distribution['pack_name']); ?></span>
                            <?php else: ?>
                                <span class="text-muted">Individual Items</span>
                            <?php endif; ?>
                        </td>
                        <td><?php echo $distribution['quantity_distributed']; ?></td>
                        <td><?php echo htmlspecialchars($distribution['center_name'] ?? 'N/A'); ?></td>
                        <td>
                            <span class="badge bg-<?php 
                                echo $distribution['status'] == 'Distributed' ? 'success' : 
                                    ($distribution['status'] == 'Pending' ? 'warning' : 'danger'); 
                            ?>">
                                <?php echo $distribution['status']; ?>
                            </span>
                        </td>
                        <td>
                            <div class="btn-group" role="group">
                                <button type="button" class="btn btn-outline-primary btn-sm btn-view-distribution" data-id="<?php echo $distribution['id']; ?>">
                                    <i class="fas fa-eye"></i>
                                </button>
                                <?php if ($distribution['status'] == 'Pending'): ?>
                                <button type="button" class="btn btn-outline-success btn-sm btn-mark-distributed" data-id="<?php echo $distribution['id']; ?>">
                                    <i class="fas fa-check"></i>
                                </button>
                                <button type="button" class="btn btn-outline-danger btn-sm btn-cancel-distribution" data-id="<?php echo $distribution['id']; ?>">
                                    <i class="fas fa-times"></i>
                                </button>
                                <?php endif; ?>
                            </div>
                        </td>
                    </tr>
                    <?php endwhile; ?>
                </tbody>
            </table>
        </div>
        <?php else: ?>
        <div class="text-center py-5">
            <i class="fas fa-truck fa-3x text-muted mb-3"></i>
            <h5 class="text-muted">No distributions found</h5>
            <p class="text-muted">Start by creating your first distribution record.</p>
        </div>
        <?php endif; ?>
    </div>
</div>

<!-- Add Distribution Modal -->
<div class="modal fade" id="addDistributionModal" tabindex="-1" aria-labelledby="addDistributionModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-lg">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title" id="addDistributionModalLabel">New Distribution</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <form id="addDistributionForm">
                <div class="modal-body">
                    <div class="row">
                        <div class="col-md-6">
                            <div class="mb-3">
                                <label for="recipient_id" class="form-label">Recipient *</label>
                                <select class="form-select" id="recipient_id" name="recipient_id" required>
                                    <option value="">Select Recipient</option>
                                    <!-- Will be populated via AJAX -->
                                </select>
                            </div>
                        </div>
                        <div class="col-md-6">
                            <div class="mb-3">
                                <label for="relief_center_id" class="form-label">Relief Center</label>
                                <select class="form-select" id="relief_center_id" name="relief_center_id">
                                    <option value="">Select Center</option>
                                    <?php 
                                    if (isset($centers)) {
                                        $centers->data_seek(0);
                                        while ($center = $centers->fetch_assoc()): 
                                    ?>
                                    <option value="<?php echo $center['id']; ?>">
                                        <?php echo htmlspecialchars($center['name']); ?>
                                    </option>
                                    <?php endwhile; } ?>
                                </select>
                            </div>
                        </div>
                    </div>

                    <div class="row">
                        <div class="col-md-6">
                            <div class="mb-3">
                                <label for="distribution_type" class="form-label">Distribution Type *</label>
                                <select class="form-select" id="distribution_type" name="distribution_type" required>
                                    <option value="">Select Type</option>
                                    <option value="pack">Relief Pack</option>
                                    <option value="individual">Individual Items</option>
                                </select>
                            </div>
                        </div>
                        <div class="col-md-6">
                            <div class="mb-3">
                                <label for="distribution_date" class="form-label">Distribution Date *</label>
                                <input type="datetime-local" class="form-control" id="distribution_date" 
                                       name="distribution_date" required>
                            </div>
                        </div>
                    </div>

                    <div id="packSelection" style="display: none;">
                        <div class="mb-3">
                            <label for="pack_id" class="form-label">Relief Pack</label>
                            <select class="form-select" id="pack_id" name="pack_id">
                                <option value="">Select Pack</option>
                                <!-- Will be populated via AJAX -->
                            </select>
                        </div>
                    </div>

                    <div class="mb-3">
                        <label for="quantity_distributed" class="form-label">Quantity *</label>
                        <input type="number" class="form-control" id="quantity_distributed" 
                               name="quantity_distributed" min="1" required>
                    </div>

                    <div class="mb-3">
                        <label for="distribution_notes" class="form-label">Notes</label>
                        <textarea class="form-control" id="distribution_notes" name="notes" rows="3"></textarea>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-primary-custom">Create Distribution</button>
                </div>
            </form>
        </div>
    </div>
</div>

<script>
// Distribution Type Change Handler
document.getElementById('distribution_type').addEventListener('change', function() {
    const packSelection = document.getElementById('packSelection');
    if (this.value === 'pack') {
        packSelection.style.display = 'block';
        document.getElementById('pack_id').required = true;
    } else {
        packSelection.style.display = 'none';
        document.getElementById('pack_id').required = false;
    }
});

// Add Distribution Form Handler
document.getElementById('addDistributionForm').addEventListener('submit', function(e) {
    e.preventDefault();
    // Handle form submission via AJAX
    alert('Add distribution functionality will be implemented.');
});

function viewDistribution(id) {
    alert('View distribution functionality will be implemented for ID: ' + id);
}

function markDistributed(id) {
    if (confirm('Mark this distribution as completed?')) {
        alert('Mark distributed functionality will be implemented for ID: ' + id);
    }
}

function cancelDistribution(id) {
    if (confirm('Are you sure you want to cancel this distribution?')) {
        alert('Cancel distribution functionality will be implemented for ID: ' + id);
    }
}

function exportDistributions() {
    alert('Export distributions functionality will be implemented.');
}

// Set default date to current
document.getElementById('distribution_date').value = new Date().toISOString().slice(0, 16);
</script>

<script>
document.addEventListener('click', function(e) {
    const viewBtn = e.target.closest('.btn-view-distribution');
    if (viewBtn) {
        const id = viewBtn.getAttribute('data-id');
        if (id) viewDistribution(parseInt(id,10));
        return;
    }

    const markBtn = e.target.closest('.btn-mark-distributed');
    if (markBtn) {
        const id = markBtn.getAttribute('data-id');
        if (id) markDistributed(parseInt(id,10));
        return;
    }

    const cancelBtn = e.target.closest('.btn-cancel-distribution');
    if (cancelBtn) {
        const id = cancelBtn.getAttribute('data-id');
        if (id) cancelDistribution(parseInt(id,10));
        return;
    }
});
</script>
