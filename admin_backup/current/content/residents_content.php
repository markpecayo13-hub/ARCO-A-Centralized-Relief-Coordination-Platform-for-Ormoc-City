<?php
// Residents Management content
$search = isset($_GET['search']) ? $_GET['search'] : '';
$status_filter = isset($_GET['status']) ? $_GET['status'] : '';
$barangay_filter = isset($_GET['barangay']) ? $_GET['barangay'] : '';

// Build query with filters
$query = "SELECT r.*, b.barangay_name 
          FROM residents r 
          LEFT JOIN brgyliga b ON r.barangay_id = b.id 
          WHERE 1=1";
$params = [];

if (!empty($search)) {
    $query .= " AND (r.first_name LIKE ? OR r.last_name LIKE ? OR r.email LIKE ? OR r.contact_number LIKE ?)";
    $params[] = "%$search%";
    $params[] = "%$search%";
    $params[] = "%$search%";
    $params[] = "%$search%";
}

if (!empty($status_filter)) {
    $query .= " AND r.status = ?";
    $params[] = $status_filter;
}

if (!empty($barangay_filter)) {
    $query .= " AND r.barangay_id = ?";
    $params[] = $barangay_filter;
}

$query .= " ORDER BY r.created_at DESC";

try {
    $stmt = $conn->prepare($query);
    if (!empty($params)) {
        $types = str_repeat('s', count($params));
        $stmt->bind_param($types, ...$params);
    }
    $stmt->execute();
    $residents = $stmt->get_result();

    // Get barangays for filter
    $barangays_query = "SELECT id, barangay_name FROM brgyliga ORDER BY barangay_name";
    $barangays = $conn->query($barangays_query);
} catch (Exception $e) {
    $error_message = "Database error: " . $e->getMessage();
}
?>

<div class="d-flex justify-content-between flex-wrap flex-md-nowrap align-items-center pt-3 pb-2 mb-3 border-bottom">
    <h1 class="h2 text-primary-custom">Residents Management</h1>
    <div class="btn-toolbar mb-2 mb-md-0">
        <div class="btn-group me-2">
            <button type="button" class="btn btn-outline-primary-custom">
                <i class="fas fa-download me-2"></i>Export
            </button>
            <button type="button" class="btn btn-outline-success">
                <i class="fas fa-upload me-2"></i>Import
            </button>
        </div>
        <button type="button" class="btn btn-primary-custom" data-bs-toggle="modal" data-bs-target="#addResidentModal">
            <i class="fas fa-plus me-2"></i>Add Resident
        </button>
    </div>
</div>

<?php if (isset($error_message)): ?>
<div class="alert alert-danger" role="alert">
    <i class="fas fa-exclamation-triangle me-2"></i><?php echo htmlspecialchars($error_message); ?>
</div>
<?php endif; ?>

<!-- Filters -->
<div class="card mb-4">
    <div class="card-body">
        <form method="GET" class="row g-3">
            <div class="col-md-4">
                <label for="search" class="form-label">Search</label>
                <input type="text" class="form-control" id="search" name="search" 
                       value="<?php echo htmlspecialchars($search); ?>" 
                       placeholder="Search by name, email, or contact...">
            </div>
            <div class="col-md-3">
                <label for="status" class="form-label">Status</label>
                <select class="form-select" id="status" name="status">
                    <option value="">All Statuses</option>
                    <option value="Active" <?php echo $status_filter == 'Active' ? 'selected' : ''; ?>>Active</option>
                    <option value="Inactive" <?php echo $status_filter == 'Inactive' ? 'selected' : ''; ?>>Inactive</option>
                    <option value="Evacuated" <?php echo $status_filter == 'Evacuated' ? 'selected' : ''; ?>>Evacuated</option>
                </select>
            </div>
            <div class="col-md-3">
                <label for="barangay" class="form-label">Barangay</label>
                <select class="form-select" id="barangay" name="barangay">
                    <option value="">All Barangays</option>
                    <?php if (isset($barangays)): ?>
                        <?php while ($barangay = $barangays->fetch_assoc()): ?>
                        <option value="<?php echo $barangay['id']; ?>" 
                                <?php echo $barangay_filter == $barangay['id'] ? 'selected' : ''; ?>>
                            <?php echo htmlspecialchars($barangay['barangay_name']); ?>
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

<!-- Residents Table -->
<div class="card shadow">
    <div class="card-body">
        <?php if (isset($residents) && $residents->num_rows > 0): ?>
        <div class="table-responsive">
            <table class="table table-hover">
                <thead>
                    <tr>
                        <th>Name</th>
                        <th>Contact</th>
                        <th>Barangay</th>
                        <th>Status</th>
                        <th>Last Login</th>
                        <th>Registered</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php while ($resident = $residents->fetch_assoc()): ?>
                    <tr>
                        <td>
                            <div class="d-flex align-items-center">
                                <div class="avatar-circle me-3">
                                    <?php echo strtoupper(substr($resident['first_name'], 0, 1) . substr($resident['last_name'], 0, 1)); ?>
                                </div>
                                <div>
                                    <div class="fw-bold"><?php echo htmlspecialchars($resident['first_name'] . ' ' . $resident['last_name']); ?></div>
                                    <small class="text-muted"><?php echo htmlspecialchars($resident['email']); ?></small>
                                </div>
                            </div>
                        </td>
                        <td><?php echo htmlspecialchars($resident['contact_number'] ?? 'N/A'); ?></td>
                        <td><?php echo htmlspecialchars($resident['barangay_name'] ?? 'Unassigned'); ?></td>
                        <td>
                            <span class="badge bg-<?php 
                                echo $resident['status'] == 'Active' ? 'success' : 
                                    ($resident['status'] == 'Evacuated' ? 'warning' : 'secondary'); 
                            ?>">
                                <?php echo $resident['status']; ?>
                            </span>
                        </td>
                        <td>
                            <?php 
                            echo $resident['last_login'] ? 
                                date('M j, Y', strtotime($resident['last_login'])) : 
                                '<span class="text-muted">Never</span>'; 
                            ?>
                        </td>
                        <td><?php echo date('M j, Y', strtotime($resident['created_at'])); ?></td>
                        <td>
                            <div class="btn-group" role="group">
                                <button type="button" class="btn btn-outline-primary btn-sm btn-view-resident" data-id="<?php echo $resident['id']; ?>">
                                    <i class="fas fa-eye"></i>
                                </button>
                                <button type="button" class="btn btn-outline-secondary btn-sm btn-edit-resident" data-id="<?php echo $resident['id']; ?>">
                                    <i class="fas fa-edit"></i>
                                </button>
                                <button type="button" class="btn btn-outline-danger btn-sm btn-delete-resident" data-id="<?php echo $resident['id']; ?>">
                                    <i class="fas fa-trash"></i>
                                </button>
                            </div>
                        </td>
                    </tr>
                    <?php endwhile; ?>
                </tbody>
            </table>
        </div>
        <?php else: ?>
        <div class="text-center py-5">
            <i class="fas fa-users fa-3x text-muted mb-3"></i>
            <h5 class="text-muted">No residents found</h5>
            <p class="text-muted">Start by adding your first resident.</p>
        </div>
        <?php endif; ?>
    </div>
</div>

<!-- Add Resident Modal -->
<div class="modal fade" id="addResidentModal" tabindex="-1" aria-labelledby="addResidentModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-lg">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title" id="addResidentModalLabel">Add New Resident</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <form id="addResidentForm">
                <div class="modal-body">
                    <div class="row">
                        <div class="col-md-6">
                            <div class="mb-3">
                                <label for="first_name" class="form-label">First Name *</label>
                                <input type="text" class="form-control" id="first_name" name="first_name" required>
                            </div>
                        </div>
                        <div class="col-md-6">
                            <div class="mb-3">
                                <label for="last_name" class="form-label">Last Name *</label>
                                <input type="text" class="form-control" id="last_name" name="last_name" required>
                            </div>
                        </div>
                    </div>
                    
                    <div class="row">
                        <div class="col-md-6">
                            <div class="mb-3">
                                <label for="email" class="form-label">Email *</label>
                                <input type="email" class="form-control" id="email" name="email" required>
                            </div>
                        </div>
                        <div class="col-md-6">
                            <div class="mb-3">
                                <label for="contact_number" class="form-label">Contact Number</label>
                                <input type="text" class="form-control" id="contact_number" name="contact_number">
                            </div>
                        </div>
                    </div>

                    <div class="row">
                        <div class="col-md-6">
                            <div class="mb-3">
                                <label for="barangay_id" class="form-label">Barangay *</label>
                                <select class="form-select" id="barangay_id" name="barangay_id" required>
                                    <option value="">Select Barangay</option>
                                    <?php 
                                    // Reset barangays result
                                    if (isset($barangays)) {
                                        $barangays->data_seek(0);
                                        while ($barangay = $barangays->fetch_assoc()): 
                                    ?>
                                    <option value="<?php echo $barangay['id']; ?>">
                                        <?php echo htmlspecialchars($barangay['barangay_name']); ?>
                                    </option>
                                    <?php endwhile; } ?>
                                </select>
                            </div>
                        </div>
                        <div class="col-md-6">
                            <div class="mb-3">
                                <label for="resident_status" class="form-label">Status</label>
                                <select class="form-select" id="resident_status" name="status">
                                    <option value="Active">Active</option>
                                    <option value="Inactive">Inactive</option>
                                </select>
                            </div>
                        </div>
                    </div>

                    <div class="mb-3">
                        <label for="address" class="form-label">Address</label>
                        <textarea class="form-control" id="address" name="address" rows="3"></textarea>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-primary-custom">Add Resident</button>
                </div>
            </form>
        </div>
    </div>
</div>

<style>
.avatar-circle {
    width: 40px;
    height: 40px;
    border-radius: 50%;
    background-color: #5B9BD5;
    color: white;
    display: flex;
    align-items: center;
    justify-content: center;
    font-weight: bold;
    font-size: 14px;
}
</style>

<script>
// Add Resident Form Handler
document.getElementById('addResidentForm').addEventListener('submit', function(e) {
    e.preventDefault();
    // Handle form submission via AJAX
    alert('Add resident functionality will be implemented.');
});

function viewResident(id) {
    alert('View resident functionality will be implemented for ID: ' + id);
}

function editResident(id) {
    alert('Edit resident functionality will be implemented for ID: ' + id);
}

function deleteResident(id) {
    if (confirm('Are you sure you want to delete this resident?')) {
        alert('Delete resident functionality will be implemented for ID: ' + id);
    }
}
</script>

<script>
document.addEventListener('click', function(e) {
    const viewBtn = e.target.closest('.btn-view-resident');
    if (viewBtn) {
        const id = viewBtn.getAttribute('data-id');
        if (id) viewResident(parseInt(id, 10));
        return;
    }

    const editBtn = e.target.closest('.btn-edit-resident');
    if (editBtn) {
        const id = editBtn.getAttribute('data-id');
        if (id) editResident(parseInt(id, 10));
        return;
    }

    const delBtn = e.target.closest('.btn-delete-resident');
    if (delBtn) {
        const id = delBtn.getAttribute('data-id');
        if (id) deleteResident(parseInt(id, 10));
        return;
    }
});
</script>
