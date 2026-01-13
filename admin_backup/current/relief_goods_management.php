<?php
require_once __DIR__ . '/../admin/session.php';
require_once __DIR__ . '/../admin/includes/header.php';
admin_require_login();
?>
<h2>Relief Goods</h2>
<div class="mb-3">
	<button class="btn btn-primary" id="addItemBtn">Add Item</button>
</div>
<table class="table table-striped" id="goodsTable">
	<thead>
		<tr><th>ID</th><th>Name</th><th>Category</th><th>Quantity</th><th>Unit</th><th>Expiry</th><th>Actions</th></tr>
	</thead>
	<tbody></tbody>
</table>

<!-- Add modal -->
<div class="modal" tabindex="-1" id="itemModal">
	<div class="modal-dialog">
		<div class="modal-content">
			<form id="itemForm">
				<div class="modal-header"><h5 class="modal-title">Add / Edit Item</h5></div>
				<div class="modal-body">
					<input type="hidden" name="id" id="item_id">
					<div class="mb-3"><label>Name</label><input class="form-control" name="item_name" required></div>
					<div class="mb-3"><label>Category</label><input class="form-control" name="category"></div>
					<div class="mb-3"><label>Quantity</label><input type="number" class="form-control" name="quantity" required></div>
					<div class="mb-3"><label>Unit</label><input class="form-control" name="unit"></div>
					<div class="mb-3"><label>Expiry</label><input type="date" class="form-control" name="expiry_date"></div>
				</div>
				<div class="modal-footer">
					<button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
					<button class="btn btn-primary">Save</button>
				</div>
			</form>
		</div>
	</div>
</div>

<script>
const modalEl = new bootstrap.Modal(document.getElementById('itemModal'));
const goodsTableBody = document.querySelector('#goodsTable tbody');

async function loadGoods() {
	const res = await fetch('relief_goods_ajax.php?action=get_items');
	const data = await res.json();
	goodsTableBody.innerHTML = '';
	data.forEach(g => {
		const tr = document.createElement('tr');
		tr.innerHTML = `
			<td>${g.id}</td>
			<td>${g.item_name}</td>
			<td>${g.category}</td>
			<td>${g.quantity}</td>
			<td>${g.unit}</td>
			<td>${g.expiry_date || ''}</td>
			<td>
				<button class="btn btn-sm btn-outline-primary" data-action="edit" data-id="${g.id}">Edit</button>
				<button class="btn btn-sm btn-outline-danger" data-action="delete" data-id="${g.id}">Delete</button>
			</td>
		`;
		goodsTableBody.appendChild(tr);
	});
}

document.getElementById('addItemBtn').addEventListener('click', () => {
	document.getElementById('itemForm').reset();
	document.getElementById('item_id').value = '';
	modalEl.show();
});

document.getElementById('itemForm').addEventListener('submit', async (e) => {
	e.preventDefault();
	const form = new FormData(e.target);
	const res = await fetch('relief_goods_ajax.php?action=add_item', { method: 'POST', body: form });
	const json = await res.json();
	if (json.success) {
		modalEl.hide();
		await loadGoods();
	} else {
		alert(json.error || 'Error');
	}
});

// Delegated actions
document.addEventListener('click', async function (e) {
	const btn = e.target.closest('button[data-action]');
	if (!btn) return;
	const action = btn.getAttribute('data-action');
	const id = btn.getAttribute('data-id');
	if (action === 'delete') {
		if (!confirm('Delete?')) return;
		const res = await fetch('relief_goods_ajax.php?action=delete_item&id=' + encodeURIComponent(id));
		const json = await res.json();
		if (json.success) loadGoods(); else alert(json.error || 'Error');
	} else if (action === 'edit') {
		const res = await fetch('relief_goods_ajax.php?action=get_item&id=' + encodeURIComponent(id));
		const json = await res.json();
		if (json.item) {
			const form = document.getElementById('itemForm');
			form.id.value = json.item.id;
			form.item_name.value = json.item.item_name;
			form.category.value = json.item.category;
			form.quantity.value = json.item.quantity;
			form.unit.value = json.item.unit;
			form.expiry_date.value = json.item.expiry_date || '';
			modalEl.show();
		} else alert('Not found');
	}
});

loadGoods();
</script>

<?php require_once __DIR__ . '/../admin/includes/footer.php'; ?>
