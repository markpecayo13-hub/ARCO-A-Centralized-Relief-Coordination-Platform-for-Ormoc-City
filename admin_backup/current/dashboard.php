<?php
require_once __DIR__ . '/session_management.php';
require_once __DIR__ . '/includes/header.php';
admin_require_login();
?>
<h1>Dashboard</h1>
<div class="row">
  <div class="col-md-3">
    <div class="list-group">
      <a href="relief_goods_management.php" class="list-group-item list-group-item-action">Relief Goods</a>
      <a href="relief_packs_management.php" class="list-group-item list-group-item-action">Relief Packs</a>
      <a href="residents_management.php" class="list-group-item list-group-item-action">Residents</a>
      <a href="relief_centers_management.php" class="list-group-item list-group-item-action">Relief Centers</a>
      <a href="distributions_management.php" class="list-group-item list-group-item-action">Distributions</a>
      <a href="audit_log.php" class="list-group-item list-group-item-action">Audit Log</a>
    </div>
  </div>
  <div class="col-md-9">
    <div class="card p-3">
      <h3>Welcome, <?php echo htmlspecialchars(
          $_SESSION['admin_username'] ?? 'Admin'); ?></h3>
      <p>Use the navigation to manage site resources.</p>
    </div>
  </div>
</div>
<?php require_once __DIR__ . '/includes/footer.php'; ?>