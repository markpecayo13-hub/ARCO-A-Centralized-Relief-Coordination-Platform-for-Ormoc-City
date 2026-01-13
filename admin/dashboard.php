<?php
require_once __DIR__ . '/session.php';
admin_require_login();

// Get admin info for display
$admin_info = get_admin_info();

// Include feature helpers (schema guards) and header (dbconnect is in header)
require_once __DIR__ . '/includes/distributions.php';
require_once __DIR__ . '/includes/requests.php';
require_once __DIR__ . '/includes/communications.php';
require_once __DIR__ . '/includes/header.php';

// Fetch dashboard metrics (requires dbconnect via header)
$goods_types = 0;             // distinct item rows
$goods_qty = 0;               // total quantity of goods
$goods_avail = 0;             // items in Available status
$goods_low = 0;               // items in Low Stock status
$goods_oos = 0;               // items Out of Stock
$near_expiry = 0;             // items expiring within 30 days
$recent_items = [];

// Packs and centers
$packs_count = 0;             // count of defined packs
$packs_central_qty = 0;       // sum quantity_available in relief_packs
$packs_centers_qty = 0;       // sum of quantities in pack_center_inventory
$centers_total = 0;           // total relief centers
$centers_open = 0;            // centers with status Open

// Residents
$residents_total = 0;
$residents_active = 0;
// Evacuee reports
$evacuee_reports_total = 0;

// Recent activity
$recent_audit = [];
$recent_inv_tx = [];
$recent_pack_tx = [];

// Requests & distributions KPIs
$requests_pending = 0;    // pending barangay requests
$requests_total = 0;      // total barangay requests
$dist_7d = 0;             // distributions in last 7 days
$dist_30d = 0;            // distributions in last 30 days
$recent_dists = [];       // recent distributions list
$brgy_total = 0;          // registered barangays (Liga)
$brgy_active = 0;         // active barangays (Liga)

// Inventory overview
$inv_by_category = [];
$low_items = [];

// Communications and announcements
$comm_unread_admin = 0;   // unread messages from LIGA to admin
$comm_threads = 0;        // total conversation threads
$recent_comm = [];
$ann_total = 0;           // total announcements
$ann_recent = [];

// Registration requests (resident verification)
$reg_total = 0;
$reg_pending = 0;

try {
    // Goods metrics
    $res = $conn->query("SELECT COUNT(*) AS c FROM relief_goods");
    $goods_types = (int)($res->fetch_assoc()['c'] ?? 0);

    $res = $conn->query("SELECT COALESCE(SUM(quantity),0) AS q FROM relief_goods");
    $goods_qty = (int)($res->fetch_assoc()['q'] ?? 0);

    $res = $conn->query("SELECT 
        SUM(CASE WHEN status='Available' THEN 1 ELSE 0 END) AS a,
        SUM(CASE WHEN status='Low Stock' THEN 1 ELSE 0 END) AS l,
        SUM(CASE WHEN status='Out of Stock' THEN 1 ELSE 0 END) AS o
      FROM relief_goods");
    $row = $res->fetch_assoc() ?: ['a'=>0,'l'=>0,'o'=>0];
    $goods_avail = (int)$row['a'];
    $goods_low = (int)$row['l'];
    $goods_oos = (int)$row['o'];

    $res = $conn->query("SELECT COUNT(*) AS c FROM relief_goods WHERE expiry_date IS NOT NULL AND expiry_date BETWEEN CURDATE() AND DATE_ADD(CURDATE(), INTERVAL 30 DAY)");
    $near_expiry = (int)($res->fetch_assoc()['c'] ?? 0);

    $res = $conn->query("SELECT id, item_name, category, quantity, unit, IFNULL(DATE_FORMAT(expiry_date, '%Y-%m-%d'), '') AS expiry_date FROM relief_goods ORDER BY updated_at DESC, id DESC LIMIT 5");
    while ($row = $res->fetch_assoc()) { $recent_items[] = $row; }

    // Packs metrics
    try {
        $res = $conn->query("SELECT COUNT(*) AS c, COALESCE(SUM(quantity_available),0) AS q FROM relief_packs");
        $row = $res->fetch_assoc() ?: ['c'=>0,'q'=>0];
        $packs_count = (int)$row['c'];
        $packs_central_qty = (int)$row['q'];
    } catch (Throwable $e2) {}
    try {
        $res = $conn->query("SELECT COALESCE(SUM(quantity),0) AS q FROM pack_center_inventory");
        $packs_centers_qty = (int)($res->fetch_assoc()['q'] ?? 0);
    } catch (Throwable $e3) {}

    // Centers
    try {
        $res = $conn->query("SELECT COUNT(*) AS t, SUM(CASE WHEN status='Open' THEN 1 ELSE 0 END) AS o FROM relief_centers");
        $row = $res->fetch_assoc() ?: ['t'=>0,'o'=>0];
        $centers_total = (int)$row['t'];
        $centers_open = (int)$row['o'];
    } catch (Throwable $e4) {}

    // Residents
    try {
        $res = $conn->query("SELECT COUNT(*) AS t, SUM(CASE WHEN status='Active' THEN 1 ELSE 0 END) AS a FROM residents");
        $row = $res->fetch_assoc() ?: ['t'=>0,'a'=>0];
        $residents_total = (int)$row['t'];
        $residents_active = (int)$row['a'];
    } catch (Throwable $e5) {}

    // Evacuee reports total (if table exists)
    try {
        $tbl = $conn->query("SHOW TABLES LIKE 'evacuee_reports'");
        if ($tbl && $tbl->num_rows > 0) {
            if ($tbl instanceof mysqli_result) { $tbl->close(); }
            $res = $conn->query("SELECT COUNT(*) AS c FROM evacuee_reports");
            $evacuee_reports_total = (int)($res->fetch_assoc()['c'] ?? 0);
        } else if ($tbl instanceof mysqli_result) { $tbl->close(); }
    } catch (Throwable $eEv) {}

    // Recent audit activity
    try {
        $res = $conn->query("SELECT DATE_FORMAT(timestamp,'%Y-%m-%d %H:%i') ts, username, role, action, LEFT(details, 120) AS details FROM audit_log ORDER BY timestamp DESC LIMIT 5");
        while ($row = $res->fetch_assoc()) { $recent_audit[] = $row; }
    } catch (Throwable $e6) {}

    // Recent inventory transactions (goods)
    try {
        $sql = "SELECT it.created_at ts, rg.item_name, it.delta, it.reason FROM inventory_transactions it JOIN relief_goods rg ON rg.id=it.item_id ORDER BY it.created_at DESC LIMIT 5";
        $res = $conn->query($sql);
        while ($row = $res->fetch_assoc()) { $recent_inv_tx[] = $row; }
    } catch (Throwable $e7) {}

    // Recent pack transactions
    try {
        $sql = "SELECT pt.created_at ts, rp.pack_name, pt.delta, pt.reason FROM pack_transactions pt JOIN relief_packs rp ON rp.id=pt.pack_id ORDER BY pt.created_at DESC LIMIT 5";
        $res = $conn->query($sql);
        while ($row = $res->fetch_assoc()) { $recent_pack_tx[] = $row; }
    } catch (Throwable $e8) {}

    // Inventory overview data
    try {
        $res = $conn->query("SELECT category, COUNT(*) cnt, COALESCE(SUM(quantity),0) qty FROM relief_goods GROUP BY category ORDER BY category");
        while ($row = $res->fetch_assoc()) { $inv_by_category[] = $row; }
    } catch (Throwable $e9) {}
    try {
        $sql = "SELECT id, item_name, quantity, unit, minimum_stock, status FROM relief_goods WHERE status IN ('Low Stock','Out of Stock') ORDER BY FIELD(status,'Out of Stock','Low Stock'), quantity ASC, item_name ASC LIMIT 8";
        $res = $conn->query($sql);
        while ($row = $res->fetch_assoc()) { $low_items[] = $row; }
    } catch (Throwable $e10) {}

    // Communications and announcements
    try {
        // Ensure messaging schema
        ensure_communications_schema($conn);
        // Unread communications for admin from Liga
        $res = $conn->query("SELECT COUNT(*) AS c FROM cswd_communications WHERE sender_role='brgy_liga' AND admin_read=0 AND (deleted_for_admin=0 OR deleted_for_admin IS NULL)");
        $comm_unread_admin = (int)($res->fetch_assoc()['c'] ?? 0);
        // Threads count (root messages)
        $res = $conn->query("SELECT COUNT(*) AS c FROM cswd_communications WHERE (reply_to IS NULL OR reply_to=0) AND (deleted_for_admin=0 OR deleted_for_admin IS NULL)");
        $comm_threads = (int)($res->fetch_assoc()['c'] ?? 0);
        // Recent incoming messages from Liga
        $sql = "SELECT DATE_FORMAT(created_at, '%Y-%m-%d %H:%i') AS ts, COALESCE(barangay,'') AS barangay, COALESCE(subject,'') AS subject, LEFT(message, 120) AS msg
                FROM cswd_communications
                WHERE sender_role='brgy_liga' AND (deleted_for_admin=0 OR deleted_for_admin IS NULL)
                ORDER BY created_at DESC
                LIMIT 5";
        if ($res = $conn->query($sql)) { while ($row = $res->fetch_assoc()) { $recent_comm[] = $row; } }
    } catch (Throwable $eC) {}

    try {
        // Announcements (if table exists)
        $tbl = $conn->query("SHOW TABLES LIKE 'resident_announcements'");
        if ($tbl && $tbl->num_rows > 0) {
            if ($tbl instanceof mysqli_result) { $tbl->close(); }
            $res = $conn->query("SELECT COUNT(*) AS c FROM resident_announcements");
            $ann_total = (int)($res->fetch_assoc()['c'] ?? 0);
            // Determine time column
            $annTime = 'created_at';
            $chk = $conn->query("SHOW COLUMNS FROM resident_announcements LIKE 'created_at'");
            if ($chk && $chk->num_rows === 0) { $annTime = 'timestamp'; }
            if ($chk instanceof mysqli_result) { $chk->free(); }
            $sql = "SELECT DATE_FORMAT(`".$annTime."`, '%Y-%m-%d %H:%i') AS ts, COALESCE(barangay,'') AS barangay, title, LEFT(content, 120) AS content
                    FROM resident_announcements
                    ORDER BY `".$annTime."` DESC, id DESC
                    LIMIT 5";
            if ($res = $conn->query($sql)) { while ($row = $res->fetch_assoc()) { $ann_recent[] = $row; } }
        } else if ($tbl instanceof mysqli_result) { $tbl->close(); }
    } catch (Throwable $eA) {}

    // Requests (barangay) and distributions
    try {
        // Ensure canonical tables exist (safe no-ops if present)
        ensure_barangay_requests_schema($conn);
        ensure_distributions_schema($conn);
    } catch (Throwable $eG) {}

    // Barangay requests KPIs
    try {
        $res = $conn->query("SELECT 
            SUM(CASE WHEN status='Pending' THEN 1 ELSE 0 END) AS p,
            COUNT(*) AS t
          FROM barangay_requests");
        $row = $res->fetch_assoc() ?: ['p'=>0,'t'=>0];
        $requests_pending = (int)$row['p'];
        $requests_total = (int)$row['t'];
    } catch (Throwable $e11) {}

    // Distributions KPIs
    try {
        $res = $conn->query("SELECT 
            SUM(CASE WHEN created_at >= DATE_SUB(CURDATE(), INTERVAL 7 DAY) THEN 1 ELSE 0 END) AS d7,
            SUM(CASE WHEN created_at >= DATE_SUB(CURDATE(), INTERVAL 30 DAY) THEN 1 ELSE 0 END) AS d30
          FROM distributions");
        $row = $res->fetch_assoc() ?: ['d7'=>0,'d30'=>0];
        $dist_7d = (int)$row['d7'];
        $dist_30d = (int)$row['d30'];
    } catch (Throwable $e12) {}

    // Barangays registered (Liga)
    try {
        $res = $conn->query("SELECT 
            COUNT(*) AS t,
            SUM(CASE WHEN status='Active' THEN 1 ELSE 0 END) AS a
          FROM brgyliga");
        $row = $res->fetch_assoc() ?: ['t'=>0,'a'=>0];
        $brgy_total = (int)$row['t'];
        $brgy_active = (int)$row['a'];
    } catch (Throwable $e13) {}

    // Registration requests counts (if table exists)
    try {
        $tbl = $conn->query("SHOW TABLES LIKE 'resident_registration_requests'");
        if ($tbl && $tbl->num_rows > 0) {
            if ($tbl instanceof mysqli_result) { $tbl->close(); }
            $res = $conn->query("SELECT 
                COUNT(*) AS t,
                SUM(CASE WHEN LOWER(status)='pending' THEN 1 ELSE 0 END) AS p
                FROM resident_registration_requests");
            $row = $res->fetch_assoc() ?: ['t'=>0,'p'=>0];
            $reg_total = (int)$row['t'];
            $reg_pending = (int)$row['p'];
        } else if ($tbl instanceof mysqli_result) { $tbl->close(); }
    } catch (Throwable $eRR) {}

    // Recent distributions
    try {
        $sql = "SELECT DATE_FORMAT(d.created_at, '%Y-%m-%d %H:%i') AS ts, rc.name AS center, rp.pack_name, d.quantity, d.status
                FROM distributions d
                JOIN relief_centers rc ON rc.id=d.center_id
                JOIN relief_packs rp ON rp.id=d.pack_id
                ORDER BY d.created_at DESC
                LIMIT 5";
        $res = $conn->query($sql);
        while ($row = $res->fetch_assoc()) { $recent_dists[] = $row; }
    } catch (Throwable $e14) {}
} catch (Throwable $e) {
    // Silent fail for dashboard; show zeros
}
?>


<!-- Dashboard Header -->
<style>
    /* Dashboard wrapper: keep padding but DO NOT double-reserve sidebar space.
       The global layout already shifts main content via `.content-wrapper { margin-left: 225px; }`
       in `includes/header.php`, so we must not add an extra left offset here. */
    #main-dashboard { padding: 1.25rem 2rem; box-sizing: border-box; }
    /* Remove container max-width behavior inside the dashboard area */
    #main-dashboard .container, #main-dashboard .container-fluid { max-width: none; width: 100%; }
    /* Make rows use full available width inside the centered content area */
    #main-dashboard .row { margin-left: 0; margin-right: 0; }
    /* Tighter card sizing for compact look */
    #main-dashboard .card { border-radius: 10px; }
    @media (max-width: 992px) { #main-dashboard { margin-left: 0; width: 100%; padding: 1rem; } }
</style>

<div id="main-dashboard">
    <div class="dashboard-content">

    <style>
            /* Center the dashboard inner content and limit max width for balance */
            /* Increased max-width to give KPI cards more horizontal room (stretched on large displays) */
            #main-dashboard .dashboard-content { max-width: 1800px; margin: 0 auto; }
            @media (min-width: 2000px) { #main-dashboard .dashboard-content { max-width: 2000px; } }
            /* Make quick-actions and KPI rows span the centered content area fully */
            #main-dashboard .dashboard-content .row { max-width: 100%; }

            /* KPI row — balanced stretch but slightly reduced box sizing */
            .kpi-row .card { min-height: 160px; display: flex; flex-direction: column; justify-content: space-between; }
            .kpi-row .card-body { padding: 1.5rem 1.75rem; }
            .kpi-row .card-body i { font-size: 2.5rem; }
            .kpi-row .card-body .fw-bold { font-size: 1rem; }
            .kpi-row .card-body .h3, .kpi-row .kpi-value { font-size: 2.25rem; font-weight: 700; line-height: 1; }
            .kpi-row .card-footer { padding-top: .6rem; padding-bottom: .6rem; }
            @media (max-width: 992px) { 
                .kpi-row .card { min-height: 120px; } 
                .kpi-row .card-body i { font-size: 1.6rem; } 
                .kpi-row .card-body .h3 { font-size: 1.25rem; }
                .kpi-row .card-body { padding: 0.9rem 0.9rem; }
            }
        </style>
<div class="row mb-4" style="width:100%;margin-left:0;margin-right:0;">
    <div class="col-12" style="padding-left:0;padding-right:0;">
        <div class="d-flex justify-content-between align-items-center w-100">
            <div>
                <h2 class="fw-bold text-primary mb-1"><i class="fas fa-tachometer-alt me-2"></i>Admin Dashboard</h2>
                <div class="text-muted">Welcome, <?php echo htmlspecialchars($admin_info['username']); ?> &mdash; <span class="small"><i class="fas fa-clock me-1"></i>Session: <?php echo date('M j, Y g:i A', $admin_info['login_time']); ?></span></div>
            </div>
            <div class="text-end">
                <span class="badge bg-primary">Pending Requests: <?php echo number_format($requests_pending); ?></span>
                <span class="badge bg-danger ms-2">Low/Out: <?php echo number_format($goods_low + $goods_oos); ?></span>
            </div>
        </div>
    </div>
</div>


<!-- KPI Cards: wide, modern, and visually distinct -->
<div class="row g-4 mb-4 kpi-row" style="width:100%;margin-left:0;margin-right:0;">
    <div class="col-md-6 col-xl-3">
        <div class="card shadow-sm h-100 border-0">
            <div class="card-body d-flex align-items-center">
                <div class="me-3 text-primary"><i class="fas fa-inbox fa-2x"></i></div>
                <div>
                    <div class="fw-bold">Barangay Requests (Pending)</div>
                    <div class="h3 mb-0 text-primary"><?php echo number_format($requests_pending); ?></div>
                    <div class="small text-muted">Total: <?php echo number_format($requests_total); ?></div>
                </div>
            </div>
            <div class="card-footer bg-white border-0 text-end"><a class="small text-decoration-none" href="barangay_liga.php?tab=requests">View barangay requests &raquo;</a></div>
        </div>
    </div>
    <div class="col-md-6 col-xl-3">
        <div class="card shadow-sm h-100 border-0">
            <div class="card-body d-flex align-items-center">
                <div class="me-3 text-danger"><i class="fas fa-exclamation-triangle fa-2x"></i></div>
                <div>
                    <div class="fw-bold">Low/Out of Stock</div>
                    <div class="h3 mb-0 text-danger"><?php echo number_format($goods_low + $goods_oos); ?></div>
                </div>
            </div>
            <div class="card-footer bg-white border-0 text-end"><a class="small text-decoration-none" href="relief_goods.php">Review inventory &raquo;</a></div>
        </div>
    </div>
    <div class="col-md-6 col-xl-3">
        <div class="card shadow-sm h-100 border-0">
            <div class="card-body d-flex align-items-center">
                <div class="me-3 text-success"><i class="fas fa-truck fa-2x"></i></div>
                <div>
                    <div class="fw-bold">Distributions (7d)</div>
                    <div class="h3 mb-0 text-success"><?php echo number_format($dist_7d); ?></div>
                </div>
            </div>
            <div class="card-footer bg-white border-0 text-end"><a class="small text-decoration-none" href="distributions.php?from=<?php echo date('Y-m-d', strtotime('-7 days')); ?>">View distributions &raquo;</a></div>
        </div>
    </div>
    <div class="col-md-6 col-xl-3">
        <div class="card shadow-sm h-100 border-0">
            <div class="card-body d-flex align-items-center">
                <div class="me-3 text-primary"><i class="fas fa-comments fa-2x"></i></div>
                <div>
                    <div class="fw-bold">Unread Messages</div>
                    <div class="h3 mb-0 text-primary"><?php echo number_format($comm_unread_admin); ?></div>
                    <div class="small text-muted">Threads: <?php echo number_format($comm_threads); ?></div>
                </div>
            </div>
            <div class="card-footer bg-white border-0 text-end"><a class="small text-decoration-none" href="admincomms.php">Open inbox &raquo;</a></div>
        </div>
    </div>
</div>



<!-- Quick Actions: only most-used, no duplicate navigation -->
<div class="row mb-4" style="width:100%;margin-left:0;margin-right:0;">
    <div class="col-12" style="padding-left:0;padding-right:0;">
        <div class="row w-100 g-0">
            <div class="col-3 px-1">
                <a href="inventory.php" class="btn btn-primary-custom w-100 py-3 d-flex align-items-center justify-content-center" style="min-width:0;"><i class="fas fa-layer-group me-2"></i>Inventory</a>
            </div>
            <div class="col-3 px-1">
                <a href="relief_goods.php" class="btn btn-outline-primary w-100 py-3 d-flex align-items-center justify-content-center" style="min-width:0;"><i class="fas fa-boxes me-2"></i>Relief Goods</a>
            </div>
            <div class="col-3 px-1">
                <a href="distributions.php" class="btn btn-outline-primary w-100 py-3 d-flex align-items-center justify-content-center" style="min-width:0;"><i class="fas fa-truck me-2"></i>Distributions</a>
            </div>
            <div class="col-3 px-1">
                <a href="registration_requests.php" class="btn btn-outline-primary w-100 py-3 d-flex align-items-center position-relative justify-content-center" style="min-width:0;" title="Resident registration requests"><i class="fas fa-user-check me-2"></i>Registration Requests<?php if($reg_pending>0): ?><span class="position-absolute top-0 start-100 translate-middle badge rounded-pill bg-danger"><?=(int)$reg_pending?></span><?php endif; ?></a>
            </div>
        </div>
    </div>
</div>


<!-- Modules overview: only essentials, no duplicate navigation -->
<div class="row g-3 mb-4" style="width:100%;margin-left:0;margin-right:0;">
  <div class="col-md-6 col-lg-4">
    <div class="card h-100">
      <div class="card-body d-flex align-items-center">
        <div class="me-3 text-primary"><i class="fas fa-users fa-2x"></i></div>
        <div>
          <div class="text-muted small">Residents</div>
          <div class="h5 mb-1"><?php echo number_format($residents_total); ?> total</div>
        </div>
      </div>
    </div>
  </div>
  <div class="col-md-6 col-lg-4">
    <div class="card h-100">
      <div class="card-body d-flex align-items-center">
        <div class="me-3 text-success"><i class="fas fa-user-check fa-2x"></i></div>
        <div>
          <div class="text-muted small">Registration Requests</div>
          <div class="h5 mb-1"><?php echo number_format($reg_pending); ?> pending</div>
        </div>
      </div>
    </div>
  </div>
  <div class="col-md-6 col-lg-4">
    <div class="card h-100">
      <div class="card-body d-flex align-items-center">
        <div class="me-3 text-info"><i class="fas fa-layer-group fa-2x"></i></div>
        <div>
          <div class="text-muted small">Inventory Catalog</div>
          <div class="h5 mb-1"><?php echo number_format($goods_types); ?> item types</div>
        </div>
      </div>
    </div>
  </div>
</div>
<!-- Dashboard Graphs: KPI summary chart -->
<div class="row mb-4" style="width:100%;margin-left:0;margin-right:0;">
    <div class="col-12" style="padding-left:0;padding-right:0;">
        <div class="card shadow-sm w-100">
            <div class="card-header"><h5 class="mb-0">System Overview</h5></div>
            <div class="card-body">
                <canvas id="dashboardChart" height="80"></canvas>
            </div>
        </div>
    </div>
</div>

<!-- Chart.js loader -->
<script src="https://cdn.jsdelivr.net/npm/chart.js"></script>
<script>
const ctx = document.getElementById('dashboardChart').getContext('2d');
const dashboardChart = new Chart(ctx, {
    type: 'bar',
    data: {
        labels: ['Pending Requests', 'Low/Out', 'Distributions (7d)', 'Residents', 'Registration Requests', 'Item Types'],
        datasets: [{
            label: 'System KPIs',
            data: [
                <?php echo (int)$requests_pending; ?>,
                <?php echo (int)($goods_low + $goods_oos); ?>,
                <?php echo (int)$dist_7d; ?>,
                <?php echo (int)$residents_total; ?>,
                <?php echo (int)$reg_pending; ?>,
                <?php echo (int)$goods_types; ?>
            ],
            backgroundColor: [
                '#0d6efd', '#dc3545', '#198754', '#0dcaf0', '#ffc107', '#6f42c1'
            ]
        }]
    },
    options: {
        responsive: true,
        plugins: {
            legend: { display: false },
            title: { display: false }
        },
        scales: {
            y: { beginAtZero: true }
        }
    }
});
</script>

<!-- Aligned summary row: Total Quantity + Evacuee Reports + Packs at Centers + Centers (Open/Total) -->
<div class="row g-3 mb-4 align-items-stretch">
    <div class="col-12 col-sm-6 col-md-3">
        <div class="card h-100">
            <div class="card-body d-flex align-items-center">
                <div class="me-3 text-success"><i class="fas fa-cubes fa-2x"></i></div>
                <div>
                    <div class="text-muted small">Total Quantity</div>
                    <div class="h4 mb-0"><?php echo number_format($goods_qty); ?></div>
                </div>
            </div>
        </div>
    </div>
    <div class="col-12 col-sm-6 col-md-3">
        <div class="card h-100">
            <div class="card-body d-flex align-items-center">
                <div class="me-3 text-warning"><i class="fas fa-clipboard-list fa-2x"></i></div>
                <div>
                    <div class="text-muted small">Evacuee Reports</div>
                    <div class="h4 mb-0"><?php echo number_format($evacuee_reports_total); ?></div>
                </div>
            </div>
        </div>
    </div>
    <div class="col-12 col-sm-6 col-md-3">
        <div class="card h-100">
            <div class="card-body d-flex align-items-center">
                <div class="me-3 text-secondary"><i class="fas fa-warehouse fa-2x"></i></div>
                <div>
                    <div class="text-muted small">Packs at Centers</div>
                    <div class="h4 mb-0"><?php echo number_format($packs_centers_qty); ?></div>
                </div>
            </div>
        </div>
    </div>
    <div class="col-12 col-sm-6 col-md-3">
        <div class="card h-100">
            <div class="card-body d-flex align-items-center">
                <div class="me-3 text-primary"><i class="fas fa-building fa-2x"></i></div>
                <div>
                    <div class="text-muted small">Centers (Open/Total)</div>
                    <div class="h4 mb-0"><?php echo number_format($centers_open).'/'.number_format($centers_total); ?></div>
                </div>
            </div>
        </div>
    </div>
</div>

<?php if ($brgy_active < 10): ?>
<!-- Keep the most actionable: Recent Items & Stock Alerts visible -->
<div class="row">
    <div class="col-12 mb-2">
        <div class="alert alert-info d-flex justify-content-between align-items-center">
            <div><i class="fas fa-lightbulb me-2"></i>Fewer than 10 active barangays detected. Seed sample Ormoc barangays to get started.</div>
            <a class="btn btn-sm btn-primary-custom" href="seed_brgyliga.php"><i class="fas fa-seedling me-1"></i>Seed Now</a>
        </div>
    </div>
    </div>
<?php endif; ?>




</div>

    </div>
<?php require_once __DIR__ . '/includes/footer.php'; ?>

</div>