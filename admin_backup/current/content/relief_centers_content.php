<?php
// Relief Centers Management content
try {
    $query = "SELECT rc.*, 
                     COUNT(DISTINCT rd.id) as total_distributions,
                     COUNT(DISTINCT r.id) as current_evacuees
              FROM relief_centers rc
              LEFT JOIN relief_distribution rd ON rc.id = rd.relief_center_id
              LEFT JOIN residents r ON rc.id = r.current_relief_center_id AND r.status = 'Evacuated'
              GROUP BY rc.id
              ORDER BY rc.created_at DESC";
    $relief_centers = $conn->query($query);
} catch (Exception $e) {
    $error_message = "Database error: " . $e->getMessage();
}
?>

<div class="d-flex justify-content-between flex-wrap flex-md-nowrap align-items-center pt-3 pb-2 mb-3 border-bottom">
    <h1 class="h2 text-primary-custom">Relief Centers Management</h1>
    <div class="btn-toolbar mb-2 mb-md-0">
        <button type="button" class="btn btn-primary-custom" data-bs-toggle="modal" data-bs-target="#addReliefCenterModal">
            <i class="fas fa-plus me-2"></i>Add Relief Center
        </button>
    </div>
</div>

<?php if (isset($error_message)): ?>
<div class="alert alert-danger" role="alert">
    <i class="fas fa-exclamation-triangle me-2"></i><?php echo htmlspecialchars($error_message); ?>
</div>
<?php endif; ?>

<!-- Relief Centers Grid -->
<div class="row">
    <?php if (isset($relief_centers) && $relief_centers->num_rows > 0): ?>
        <?php while ($center = $relief_centers->fetch_assoc()): ?>
        <div class="col-lg-6 col-md-12 mb-4">
            <div class="card h-100 relief-center-card">
                <div class="card-header d-flex justify-content-between align-items-center">
                    <h5 class="card-title mb-0 text-primary-custom"><?php echo htmlspecialchars($center['name']); ?></h5>
                    <span class="badge bg-<?php echo $center['status'] == 'Active' ? 'success' : 'secondary'; ?>">
                        <?php echo $center['status']; ?>
                    </span>
                </div>
                <div class="card-body">
                    <div class="row mb-3">
                        <div class="col-6">
                            <i class="fas fa-map-marker-alt text-muted me-2"></i>
                            <small class="text-muted">Location</small>
                            <div class="fw-bold"><?php echo htmlspecialchars($center['location']); ?></div>
                        </div>
                        <div class="col-6">
                            <i class="fas fa-users text-muted me-2"></i>
                            <small class="text-muted">Capacity</small>
                            <div class="fw-bold"><?php echo $center['capacity']; ?> people</div>
                        </div>
                    </div>

                    <div class="row mb-3">
                        <div class="col-6">
                            <div class="text-center">
                                <div class="h4 text-info mb-0"><?php echo $center['current_evacuees'] ?? 0; ?></div>
                                <small class="text-muted">Current Evacuees</small>
                            </div>
                        </div>
                        <div class="col-6">
                            <div class="text-center">
                                <div class="h4 text-success mb-0"><?php echo $center['total_distributions'] ?? 0; ?></div>
                                <small class="text-muted">Total Distributions</small>
                            </div>
                        </div>
                    </div>

                    <!-- Capacity Bar -->
                    <div class="mb-3">
                        <?php 
                        $occupancy_rate = $center['capacity'] > 0 ? (($center['current_evacuees'] ?? 0) / $center['capacity']) * 100 : 0;
                        $bar_color = $occupancy_rate >= 90 ? 'danger' : ($occupancy_rate >= 70 ? 'warning' : 'success');
                        ?>
                        <div class="d-flex justify-content-between align-items-center mb-1">
                            <small class="text-muted">Occupancy</small>
                            <small class="text-muted"><?php echo round($occupancy_rate, 1); ?>%</small>
                        </div>
                        <div class="progress" style="height: 6px;">
                            <div class="progress-bar bg-<?php echo $bar_color; ?>" 
                                 style="width: <?php echo $occupancy_rate; ?>%"></div>
                        </div>
                    </div>

                    <?php if (!empty($center['description'])): ?>
                    <p class="text-muted small"><?php echo htmlspecialchars($center['description']); ?></p>
                    <?php endif; ?>

                    <div class="row text-center">
                        <div class="col-6">
                            <small class="text-muted">Manager</small>
                            <div class="fw-bold"><?php echo htmlspecialchars($center['manager_name'] ?? 'Unassigned'); ?></div>
                        </div>
                        <div class="col-6">
                            <small class="text-muted">Contact</small>
                            <div class="fw-bold"><?php echo htmlspecialchars($center['contact_number'] ?? 'N/A'); ?></div>
                        </div>
                    </div>
                </div>
                <div class="card-footer bg-transparent">
                    <div class="btn-group w-100" role="group">
                        <button type="button" class="btn btn-outline-primary btn-sm btn-view-center" data-id="<?php echo $center['id']; ?>">
                            <i class="fas fa-eye"></i> View
                        </button>
                        <button type="button" class="btn btn-outline-info btn-sm btn-manage-center" data-id="<?php echo $center['id']; ?>">
                            <i class="fas fa-users"></i> Residents
                        </button>
                        <button type="button" class="btn btn-outline-secondary btn-sm btn-edit-center" data-id="<?php echo $center['id']; ?>">
                            <i class="fas fa-edit"></i> Edit
                        </button>
                    </div>
                </div>
            </div>
        </div>
        <?php endwhile; ?>
    <?php else: ?>
    <div class="col-12">
        <div class="text-center py-5">
            <i class="fas fa-building fa-3x text-muted mb-3"></i>
            <h5 class="text-muted">No relief centers found</h5>
            <p class="text-muted">Add your first relief center to get started.</p>
        </div>
    </div>
    <?php endif; ?>
</div>

<!-- Add Relief Center Modal -->
<div class="modal fade" id="addReliefCenterModal" tabindex="-1" aria-labelledby="addReliefCenterModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-lg">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title" id="addReliefCenterModalLabel">Add Relief Center</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <form id="addReliefCenterForm">
                <div class="modal-body">
                    <div class="row">
                        <div class="col-md-8">
                            <div class="mb-3">
                                <label for="center_name" class="form-label">Center Name *</label>
                                <input type="text" class="form-control" id="center_name" name="name" required>
                            </div>
                        </div>
                        <div class="col-md-4">
                            <div class="mb-3">
                                <label for="center_capacity" class="form-label">Capacity *</label>
                                <input type="number" class="form-control" id="center_capacity" name="capacity" min="1" required>
                            </div>
                        </div>
                    </div>
                    
                    <div class="mb-3">
                        <label for="center_location" class="form-label">Location *</label>
                        <input type="text" class="form-control" id="center_location" name="location" required>
                    </div>

                    <div class="row">
                        <div class="col-md-6">
                            <div class="mb-3">
                                <label for="manager_name" class="form-label">Manager Name</label>
                                <input type="text" class="form-control" id="manager_name" name="manager_name">
                            </div>
                        </div>
                        <div class="col-md-6">
                            <div class="mb-3">
                                <label for="contact_number" class="form-label">Contact Number</label>
                                <input type="text" class="form-control" id="contact_number" name="contact_number">
                            </div>
                        </div>
                    </div>

                    <div class="mb-3">
                        <label for="center_description" class="form-label">Description</label>
                        <textarea class="form-control" id="center_description" name="description" rows="3"></textarea>
                    </div>

                    <div class="row">
                        <div class="col-md-6">
                            <div class="mb-3">
                                <label for="center_status" class="form-label">Status</label>
                                <select class="form-select" id="center_status" name="status">
                                    <option value="Active">Active</option>
                                    <option value="Inactive">Inactive</option>
                                    <option value="Maintenance">Under Maintenance</option>
                                </select>
                            </div>
                        </div>
                        <div class="col-md-6">
                            <div class="mb-3">
                                <label for="center_type" class="form-label">Center Type</label>
                                <select class="form-select" id="center_type" name="center_type">
                                    <option value="School">School</option>
                                    <option value="Gymnasium">Gymnasium</option>
                                    <option value="Community Center">Community Center</option>
                                    <option value="Church">Church</option>
                                    <option value="Other">Other</option>
                                </select>
                            </div>
                        </div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-primary-custom">Add Center</button>
                </div>
            </form>
        </div>
    </div>
</div>

<style>
.relief-center-card {
    transition: transform 0.2s;
}

.relief-center-card:hover {
    transform: translateY(-5px);
    box-shadow: 0 4px 15px rgba(0,0,0,0.1);
}
</style>

<script>
document.addEventListener('click', function(e) {
    const viewBtn = e.target.closest('.btn-view-center');
    if (viewBtn) {
        const id = viewBtn.getAttribute('data-id');
        if (id) viewCenterDetails(parseInt(id,10));
        return;
    }

    const manageBtn = e.target.closest('.btn-manage-center');
    if (manageBtn) {
        const id = manageBtn.getAttribute('data-id');
        if (id) manageCenterResidents(parseInt(id,10));
        return;
    }

    const editBtn = e.target.closest('.btn-edit-center');
    if (editBtn) {
        const id = editBtn.getAttribute('data-id');
        if (id) editCenter(parseInt(id,10));
        return;
    }
});
</script>
// Add Relief Center Form Handler
document.getElementById('addReliefCenterForm').addEventListener('submit', function(e) {
    e.preventDefault();
    // Handle form submission via AJAX
    alert('Add relief center functionality will be implemented.');
});

function viewCenterDetails(id) {
    alert('View center details functionality will be implemented for ID: ' + id);
}

function manageCenterResidents(id) {
    alert('Manage center residents functionality will be implemented for ID: ' + id);
}

function editCenter(id) {
    alert('Edit center functionality will be implemented for ID: ' + id);
}
</script>
