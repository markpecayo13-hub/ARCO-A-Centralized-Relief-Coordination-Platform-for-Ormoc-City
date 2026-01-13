<?php
// Relief Packs Management content
try {
    $query = "SELECT rp.*, 
                     COUNT(rpi.id) as item_count,
                     SUM(rg.quantity * rpi.quantity_needed) as total_items_needed
              FROM relief_packs rp 
              LEFT JOIN relief_pack_items rpi ON rp.id = rpi.pack_id
              LEFT JOIN relief_goods rg ON rpi.relief_good_id = rg.id
              GROUP BY rp.id
              ORDER BY rp.created_at DESC";
    $relief_packs = $conn->query($query);
} catch (Exception $e) {
    $error_message = "Database error: " . $e->getMessage();
}
?>

<div class="d-flex justify-content-between flex-wrap flex-md-nowrap align-items-center pt-3 pb-2 mb-3 border-bottom">
    <h1 class="h2 text-primary-custom">Relief Packs Management</h1>
    <div class="btn-toolbar mb-2 mb-md-0">
        <button type="button" class="btn btn-primary-custom" data-bs-toggle="modal" data-bs-target="#addReliefPackModal">
            <i class="fas fa-plus me-2"></i>Create Relief Pack
        </button>
    </div>
</div>

<?php if (isset($error_message)): ?>
<div class="alert alert-danger" role="alert">
    <i class="fas fa-exclamation-triangle me-2"></i><?php echo htmlspecialchars($error_message); ?>
</div>
<?php endif; ?>

<!-- Relief Packs Grid -->
<div class="row">
    <?php if (isset($relief_packs) && $relief_packs->num_rows > 0): ?>
        <?php while ($pack = $relief_packs->fetch_assoc()): ?>
        <div class="col-lg-4 col-md-6 mb-4">
            <div class="card h-100 relief-pack-card">
                <div class="card-header bg-primary-custom text-white">
                    <h5 class="card-title mb-0"><?php echo htmlspecialchars($pack['pack_name']); ?></h5>
                </div>
                <div class="card-body">
                    <p class="card-text text-muted"><?php echo htmlspecialchars($pack['description']); ?></p>
                    
                    <div class="row text-center mb-3">
                        <div class="col-6">
                            <div class="text-primary-custom fw-bold"><?php echo $pack['item_count'] ?? 0; ?></div>
                            <small class="text-muted">Items</small>
                        </div>
                        <div class="col-6">
                            <div class="text-success fw-bold"><?php echo $pack['assembled_packs'] ?? 0; ?></div>
                            <small class="text-muted">Assembled</small>
                        </div>
                    </div>

                    <div class="mb-3">
                        <span class="badge bg-<?php echo $pack['status'] == 'Active' ? 'success' : 'secondary'; ?> me-2">
                            <?php echo $pack['status']; ?>
                        </span>
                        <span class="badge bg-info">
                            <?php echo $pack['pack_type']; ?>
                        </span>
                    </div>

                    <small class="text-muted">
                        Created: <?php echo date('M j, Y', strtotime($pack['created_at'])); ?>
                    </small>
                </div>
                <div class="card-footer bg-transparent">
                    <div class="btn-group w-100" role="group">
                        <button type="button" class="btn btn-outline-primary btn-sm btn-view-pack" data-id="<?php echo $pack['id']; ?>">
                            <i class="fas fa-eye"></i> View
                        </button>
                        <button type="button" class="btn btn-outline-success btn-sm btn-assemble-pack" data-id="<?php echo $pack['id']; ?>">
                            <i class="fas fa-box"></i> Assemble
                        </button>
                        <button type="button" class="btn btn-outline-secondary btn-sm btn-edit-pack" data-id="<?php echo $pack['id']; ?>">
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
            <i class="fas fa-archive fa-3x text-muted mb-3"></i>
            <h5 class="text-muted">No relief packs found</h5>
            <p class="text-muted">Create your first relief pack to get started.</p>
        </div>
    </div>
    <?php endif; ?>
</div>

<!-- Add Relief Pack Modal -->
<div class="modal fade" id="addReliefPackModal" tabindex="-1" aria-labelledby="addReliefPackModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-lg">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title" id="addReliefPackModalLabel">Create Relief Pack</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <form id="addReliefPackForm">
                <div class="modal-body">
                    <div class="row">
                        <div class="col-md-6">
                            <div class="mb-3">
                                <label for="pack_name" class="form-label">Pack Name *</label>
                                <input type="text" class="form-control" id="pack_name" name="pack_name" required>
                            </div>
                        </div>
                        <div class="col-md-6">
                            <div class="mb-3">
                                <label for="pack_type" class="form-label">Pack Type *</label>
                                <select class="form-select" id="pack_type" name="pack_type" required>
                                    <option value="">Select Type</option>
                                    <option value="Family">Family Pack</option>
                                    <option value="Individual">Individual Pack</option>
                                    <option value="Emergency">Emergency Pack</option>
                                    <option value="Medical">Medical Pack</option>
                                </select>
                            </div>
                        </div>
                    </div>
                    
                    <div class="mb-3">
                        <label for="pack_description" class="form-label">Description</label>
                        <textarea class="form-control" id="pack_description" name="description" rows="3"></textarea>
                    </div>

                    <div class="mb-3">
                        <label class="form-label">Pack Items</label>
                        <div id="packItemsContainer">
                            <div class="pack-item-row row mb-2">
                                <div class="col-md-8">
                                    <select class="form-select" name="relief_goods[]" required>
                                        <option value="">Select Relief Good</option>
                                        <?php
                                        // Get available relief goods
                                        $goods_query = "SELECT id, item_name, unit FROM relief_goods WHERE status != 'Out of Stock' ORDER BY item_name";
                                        $goods_result = $conn->query($goods_query);
                                        while ($good = $goods_result->fetch_assoc()) {
                                            echo "<option value='{$good['id']}'>{$good['item_name']} ({$good['unit']})</option>";
                                        }
                                        ?>
                                    </select>
                                </div>
                                <div class="col-md-3">
                                    <input type="number" class="form-control" name="quantities[]" 
                                           placeholder="Quantity" min="1" required>
                                </div>
                                <div class="col-md-1">
                                    <button type="button" class="btn btn-outline-danger btn-sm btn-remove-pack-item">
                                        <i class="fas fa-times"></i>
                                    </button>
                                </div>
                            </div>
                        </div>
                        <button type="button" class="btn btn-outline-primary btn-sm btn-add-pack-item">
                            <i class="fas fa-plus"></i> Add Item
                        </button>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-primary-custom">Create Pack</button>
                </div>
            </form>
        </div>
    </div>
</div>

<style>
.relief-pack-card {
    transition: transform 0.2s;
}

.relief-pack-card:hover {
    transform: translateY(-5px);
    box-shadow: 0 4px 15px rgba(0,0,0,0.1);
}
</style>

<script>
// Add Relief Pack Form Handler
document.getElementById('addReliefPackForm').addEventListener('submit', function(e) {
    e.preventDefault();
    // Handle form submission via AJAX
    alert('Relief pack creation functionality will be implemented.');
});

function addPackItem() {
    const container = document.getElementById('packItemsContainer');
    const newRow = container.firstElementChild.cloneNode(true);
    
    // Clear the values
    newRow.querySelectorAll('select, input').forEach(element => {
        element.value = '';
    });
    
    container.appendChild(newRow);
}

function removePackItem(button) {
    const container = document.getElementById('packItemsContainer');
    if (container.children.length > 1) {
        button.closest('.pack-item-row').remove();
    }
}

function viewPackDetails(id) {
    alert('View pack details functionality will be implemented for ID: ' + id);
}

function assemblePack(id) {
    alert('Assemble pack functionality will be implemented for ID: ' + id);
}

function editPack(id) {
    alert('Edit pack functionality will be implemented for ID: ' + id);
}
</script>

<script>
document.addEventListener('click', function(e) {
    const addBtn = e.target.closest('.btn-add-pack-item');
    if (addBtn) {
        addPackItem();
        return;
    }

    const removeBtn = e.target.closest('.btn-remove-pack-item');
    if (removeBtn) {
        removePackItem(removeBtn);
        return;
    }
});
</script>

<script>
// Delegated handlers for pack action buttons
document.addEventListener('click', function(e) {
    const viewBtn = e.target.closest('.btn-view-pack');
    if (viewBtn) {
        const id = viewBtn.getAttribute('data-id');
        if (id) viewPackDetails(parseInt(id, 10));
        return;
    }

    const assembleBtn = e.target.closest('.btn-assemble-pack');
    if (assembleBtn) {
        const id = assembleBtn.getAttribute('data-id');
        if (id) assemblePack(parseInt(id, 10));
        return;
    }

    const editBtn = e.target.closest('.btn-edit-pack');
    if (editBtn) {
        const id = editBtn.getAttribute('data-id');
        if (id) editPack(parseInt(id, 10));
        return;
    }
});
</script>
