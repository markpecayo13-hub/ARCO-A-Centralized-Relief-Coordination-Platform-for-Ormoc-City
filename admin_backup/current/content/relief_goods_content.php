<?php
// Relief Goods Management content
$search = isset($_GET['search']) ? $_GET['search'] : '';
$status_filter = isset($_GET['status']) ? $_GET['status'] : '';

// Build query with filters
$query = "SELECT * FROM relief_goods WHERE 1=1";
$params = [];

if (!empty($search)) {
    $query .= " AND item_name LIKE ?";
    $params[] = "%$search%";
}

if (!empty($status_filter)) {
    $query .= " AND status = ?";
    $params[] = $status_filter;
}

$query .= " ORDER BY created_at DESC";

try {
    $stmt = $conn->prepare($query);
    if (!empty($params)) {
        $types = str_repeat('s', count($params));
        $stmt->bind_param($types, ...$params);
    }
    $stmt->execute();
    $relief_goods = $stmt->get_result();
} catch (Exception $e) {
    $error_message = "Database error: " . $e->getMessage();
}
?>

<div class="d-flex justify-content-between flex-wrap flex-md-nowrap align-items-center pt-3 pb-2 mb-3 border-bottom">
    <h1 class="h2 text-primary-custom">Relief Goods Management</h1>
    <div class="btn-toolbar mb-2 mb-md-0">
        <button type="button" class="btn btn-primary-custom" data-bs-toggle="modal" data-bs-target="#addReliefGoodModal">
            <i class="fas fa-plus me-2"></i>Add Relief Good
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
            <div class="col-md-6">
                <label for="search" class="form-label">Search</label>
                <input type="text" class="form-control" id="search" name="search" 
                       value="<?php echo htmlspecialchars($search); ?>" 
                       placeholder="Search by item name or description...">
            </div>
            <div class="col-md-4">
                <label for="status" class="form-label">Status</label>
                <select class="form-select" id="status" name="status">
                    <option value="">All Statuses</option>
                    <option value="Available" <?php echo $status_filter == 'Available' ? 'selected' : ''; ?>>Available</option>
                    <option value="Low Stock" <?php echo $status_filter == 'Low Stock' ? 'selected' : ''; ?>>Low Stock</option>
                    <option value="Out of Stock" <?php echo $status_filter == 'Out of Stock' ? 'selected' : ''; ?>>Out of Stock</option>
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

<!-- Relief Goods Table -->
<div class="card shadow">
    <div class="card-body">
        <?php if (isset($relief_goods) && $relief_goods->num_rows > 0): ?>
        <div class="table-responsive">
            <table class="table table-hover">
                <thead>
                    <tr>
                        <th>Item Name</th>
                        <th>Category</th>
                        <th>Quantity</th>
                        <th>Unit</th>
                        <th>Min Stock</th>
                        <th>Status</th>
                        <th>Expiry Date</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php while ($item = $relief_goods->fetch_assoc()): ?>
                    <tr>
                        <td class="fw-bold"><?php echo htmlspecialchars($item['item_name']); ?></td>
                        <td><?php echo htmlspecialchars($item['category']); ?></td>
                        <td><?php echo $item['quantity']; ?></td>
                        <td><?php echo htmlspecialchars($item['unit']); ?></td>
                        <td><?php echo $item['minimum_stock']; ?></td>
                        <td>
                            <span class="badge bg-<?php 
                                echo $item['status'] == 'Available' ? 'success' : 
                                    ($item['status'] == 'Low Stock' ? 'warning' : 'danger'); 
                            ?>">
                                <?php echo $item['status']; ?>
                            </span>
                        </td>
                        <td><?php echo $item['expiry_date'] ? date('M j, Y', strtotime($item['expiry_date'])) : 'N/A'; ?></td>
                        <td>
                            <div class="btn-group" role="group" aria-label="Actions">
                                <button type="button" class="btn btn-outline-primary btn-sm btn-edit" 
                                        data-id="<?php echo $item['id']; ?>" 
                                        title="Edit">
                                    <i class="fas fa-edit"></i>
                                </button>
                                <button type="button" class="btn btn-outline-success btn-sm btn-update-stock" 
                                        data-id="<?php echo $item['id']; ?>" data-quantity="<?php echo $item['quantity']; ?>"
                                        title="Update Stock">
                                    <i class="fas fa-boxes"></i>
                                </button>
                                <button type="button" class="btn btn-outline-danger btn-sm btn-delete" 
                                        data-id="<?php echo $item['id']; ?>" 
                                        title="Delete">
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
            <i class="fas fa-boxes fa-3x text-muted mb-3"></i>
            <h5 class="text-muted">No relief goods found</h5>
            <p class="text-muted">Start by adding your first relief good item.</p>
        </div>
        <?php endif; ?>
    </div>
</div>

<!-- Add Relief Good Modal -->
<div class="modal fade" id="addReliefGoodModal" tabindex="-1" aria-labelledby="addReliefGoodModalLabel" aria-hidden="true">
    <div class="modal-dialog">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title" id="addReliefGoodModalLabel">Add Relief Good</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <form id="addReliefGoodForm">
                <div class="modal-body">
                    <div class="mb-3">
                        <label for="item_name" class="form-label">Item Name *</label>
                        <input type="text" class="form-control" id="item_name" name="item_name" required>
                    </div>
                    <div class="row">
                        <div class="col-md-6">
                            <div class="mb-3">
                                <label for="category" class="form-label">Category *</label>
                                <select class="form-select" id="category" name="category" required>
                                    <option value="">Select Category</option>
                                    <option value="Food">Food</option>
                                    <option value="Non-Food">Non-Food</option>
                                </select>
                            </div>
                        </div>
                        <div class="col-md-6">
                            <div class="mb-3">
                                <label for="unit" class="form-label">Unit *</label>
                                <input type="text" class="form-control" id="unit" name="unit" required 
                                       placeholder="e.g., pieces, kg, liters">
                            </div>
                        </div>
                    </div>
                    <div class="row">
                        <div class="col-md-6">
                            <div class="mb-3">
                                <label for="quantity" class="form-label">Initial Quantity *</label>
                                <input type="number" class="form-control" id="quantity" name="quantity" min="0" required>
                            </div>
                        </div>
                        <div class="col-md-6">
                            <div class="mb-3">
                                <label for="minimum_stock" class="form-label">Minimum Stock Level</label>
                                <input type="number" class="form-control" id="minimum_stock" name="minimum_stock" 
                                       min="0" value="10" placeholder="Alert when stock reaches this level">
                            </div>
                        </div>
                    </div>
                    <div class="mb-3">
                        <label for="expiry_date" class="form-label">Expiry Date (Optional)</label>
                        <input type="date" class="form-control" id="expiry_date" name="expiry_date">
                        <div class="form-text">Leave empty if item doesn't expire.</div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-primary-custom">Add Relief Good</button>
                </div>
            </form>
        </div>
    </div>
</div>

<script>
// Global variables for edit functionality
let currentEditId = null;

// Add Relief Good Form Handler
document.getElementById('addReliefGoodForm').addEventListener('submit', function(e) {
    e.preventDefault();
    
    const form = e.target;
    const formData = new FormData(form);
    // Use the backend action names expected by relief_goods_ajax.php
    formData.append('action', currentEditId ? 'edit_item' : 'add_item');
    if (currentEditId) {
        formData.append('id', currentEditId);
    }
    
    // Show loading state
    const submitBtn = form.querySelector('button[type="submit"]');
    const originalText = submitBtn.innerHTML;
    submitBtn.innerHTML = '<i class="fas fa-spinner fa-spin me-2"></i>Processing...';
    submitBtn.disabled = true;
    
    fetch('relief_goods_ajax.php', {
        method: 'POST',
        body: formData
    })
    .then(response => response.json())
    .then(data => {
        if (data.success) {
            // Show success message
            showAlert('success', data.message);
            
            // Reset form and close modal
            form.reset();
            const modal = bootstrap.Modal.getInstance(document.getElementById('addReliefGoodModal'));
            modal.hide();
            
            // Reset edit state
            currentEditId = null;
            document.getElementById('addReliefGoodModalLabel').textContent = 'Add Relief Good';
            submitBtn.innerHTML = '<i class="fas fa-plus me-2"></i>Add Relief Good';
            
            // Reload the page to show updated data
            setTimeout(() => {
                window.location.reload();
            }, 1500);
        } else {
            showAlert('danger', data.message);
        }
    })
    .catch(error => {
        console.error('Error:', error);
        showAlert('danger', 'An error occurred while processing your request.');
    })
    .finally(() => {
        // Reset button state
        submitBtn.innerHTML = originalText;
        submitBtn.disabled = false;
    });
});

// Delegated event listeners for table action buttons (CSP-friendly)
document.addEventListener('click', function(e) {
    const editBtn = e.target.closest('.btn-edit');
    if (editBtn) {
        const id = editBtn.getAttribute('data-id');
        if (id) editReliefGood(parseInt(id, 10));
        return;
    }

    const updateBtn = e.target.closest('.btn-update-stock');
    if (updateBtn) {
        const id = updateBtn.getAttribute('data-id');
        const qty = updateBtn.getAttribute('data-quantity');
        if (id) updateStock(parseInt(id, 10), parseInt(qty, 10));
        return;
    }

    const delBtn = e.target.closest('.btn-delete');
    if (delBtn) {
        const id = delBtn.getAttribute('data-id');
        if (id) deleteReliefGood(parseInt(id, 10));
        return;
    }
});

function editReliefGood(id) {
    currentEditId = id;
    
    // Show loading in modal
    const modal = new bootstrap.Modal(document.getElementById('addReliefGoodModal'));
    modal.show();
    
    // Update modal title and button
    document.getElementById('addReliefGoodModalLabel').textContent = 'Edit Relief Good';
    document.querySelector('#addReliefGoodForm button[type="submit"]').innerHTML = '<i class="fas fa-save me-2"></i>Update Relief Good';
    
    // Fetch current data
    const formData = new FormData();
    formData.append('action', 'get_item');
    formData.append('id', id);
    
    fetch('relief_goods_ajax.php', {
        method: 'POST',
        body: formData
    })
    .then(response => response.json())
    .then(data => {
        if (data.success) {
            // Populate form with current data
            const form = document.getElementById('addReliefGoodForm');
            const item = data.item;
            form.querySelector('#item_name').value = item.item_name || '';
            form.querySelector('#category').value = item.category || '';
            form.querySelector('#unit').value = item.unit || '';
            form.querySelector('#quantity').value = item.quantity || 0;
            
            // Set minimum stock if field exists
            const minStockField = form.querySelector('#minimum_stock');
            if (minStockField) {
                minStockField.value = item.minimum_stock !== null ? item.minimum_stock : 10;
            }
            // Set expiry date if present
            const expiryField = form.querySelector('#expiry_date');
            if (expiryField) {
                expiryField.value = item.expiry_date ? item.expiry_date : '';
            }
        } else {
            showAlert('danger', 'Failed to load relief good data: ' + data.message);
            modal.hide();
        }
    })
    .catch(error => {
        console.error('Error:', error);
        showAlert('danger', 'An error occurred while loading relief good data.');
        modal.hide();
    });
}

function deleteReliefGood(id) {
    if (confirm('Are you sure you want to delete this relief good? This action cannot be undone.')) {
        // Show loading state
        showAlert('info', 'Deleting relief good...');
        
        const formData = new FormData();
        formData.append('action', 'delete_item');
        formData.append('id', id);
        
        fetch('relief_goods_ajax.php', {
            method: 'POST',
            body: formData
        })
        .then(response => response.json())
        .then(data => {
            if (data.success) {
                showAlert('success', data.message);
                
                // Remove the row from table
                // find the row by data-id on the delete button
                const row = document.querySelector(`button[data-action="delete"][data-id="${id}"]`).closest('tr');
                if (row) {
                    row.style.transition = 'opacity 0.3s';
                    row.style.opacity = '0';
                    setTimeout(() => row.remove(), 300);
                }
                
                // Reload page after delay to update statistics
                setTimeout(() => {
                    window.location.reload();
                }, 2000);
            } else {
                showAlert('danger', data.message);
            }
        })
        .catch(error => {
            console.error('Error:', error);
            showAlert('danger', 'An error occurred while deleting the relief good.');
        });
    }
}

            // Delegated listeners for CSP-friendly action wiring
            document.addEventListener('click', function (e) {
                const button = e.target.closest('button');
                if (!button) return;
                const action = button.getAttribute('data-action');
                if (!action) return;

                if (action === 'delete') {
                    const id = button.getAttribute('data-id');
                    if (confirm('Are you sure you want to delete this item?')) {
                        deleteReliefGood(id);
                    }
                } else if (action === 'edit') {
                    const id = button.getAttribute('data-id');
                    editReliefGood(id);
                } else if (action === 'update-stock') {
                    const id = button.getAttribute('data-id');
                    const qty = button.getAttribute('data-quantity');
                    updateStock(id, qty);
                }
            });

function updateStock(id, currentQuantity) {
    const newQuantity = prompt(`Current quantity: ${currentQuantity}\nEnter new quantity:`, currentQuantity);
    
    if (newQuantity !== null && !isNaN(newQuantity) && newQuantity >= 0) {
        const reason = prompt('Reason for stock adjustment (optional):');
        
        const formData = new FormData();
        formData.append('action', 'update_stock');
        formData.append('id', id);
        formData.append('quantity', parseInt(newQuantity));
        if (reason) {
            formData.append('reason', reason);
        }
        
        fetch('relief_goods_ajax.php', {
            method: 'POST',
            body: formData
        })
        .then(response => response.json())
        .then(data => {
            if (data.success) {
                showAlert('success', data.message);
                setTimeout(() => window.location.reload(), 1500);
            } else {
                showAlert('danger', data.message);
            }
        })
        .catch(error => {
            console.error('Error:', error);
            showAlert('danger', 'An error occurred while updating stock.');
        });
    }
}

function showAlert(type, message) {
    // Remove existing alerts
    const existingAlerts = document.querySelectorAll('.alert-custom');
    existingAlerts.forEach(alert => alert.remove());
    
    // Create new alert
    const alertDiv = document.createElement('div');
    alertDiv.className = `alert alert-${type} alert-dismissible fade show alert-custom`;
    alertDiv.style.position = 'fixed';
    alertDiv.style.top = '20px';
    alertDiv.style.right = '20px';
    alertDiv.style.zIndex = '9999';
    alertDiv.style.minWidth = '300px';
    
    alertDiv.innerHTML = `
        <i class="fas fa-${type === 'success' ? 'check-circle' : (type === 'danger' ? 'exclamation-triangle' : 'info-circle')} me-2"></i>
        ${message}
        <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
    `;
    
    document.body.appendChild(alertDiv);
    
    // Auto-dismiss after 5 seconds
    setTimeout(() => {
        if (alertDiv && alertDiv.parentNode) {
            alertDiv.remove();
        }
    }, 5000);
}

// Reset form when modal is closed
document.getElementById('addReliefGoodModal').addEventListener('hidden.bs.modal', function() {
    const form = document.getElementById('addReliefGoodForm');
    form.reset();
    currentEditId = null;
    document.getElementById('addReliefGoodModalLabel').textContent = 'Add Relief Good';
    document.querySelector('#addReliefGoodForm button[type="submit"]').innerHTML = '<i class="fas fa-plus me-2"></i>Add Relief Good';
});
</script>
