<?php
require_once __DIR__ . '/../../dbconnect.php';
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>ARCO Admin</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css" rel="stylesheet">
    <link href="../assets/css/app.css" rel="stylesheet">
    <style>
        body {
            font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif;
            background-color: #f8f9fc;
        }
        
        .sidebar {
            position: fixed;
            top: 0;
            bottom: 0;
            left: 0;
            z-index: 1040; /* above page content */
            background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
            box-shadow: 2px 0 5px rgba(0,0,0,0.1);
            width: 225px;
            height: 100vh; /* ensure full viewport height */
            max-height: 100vh;
            overflow-x: hidden; /* prevent horizontal scroll */
            overflow-y: hidden;  /* inner body handles scroll */
            overscroll-behavior: contain;
        }
        
        .sidebar .nav-link {
            color: rgba(255, 255, 255, 0.8);
            border-radius: 10px;
            margin: 2px 8px;
            padding: 8px 12px;
            transition: all 0.3s ease;
            font-size: 0.95rem;
        }
        
        .sidebar .nav-link:hover, .sidebar .nav-link.active {
            color: white;
            background-color: rgba(255, 255, 255, 0.2);
        }
        
        .content-wrapper {
            margin-left: 225px;
            min-height: 100vh;
            padding: 20px;
            position: relative;
            /* Removed z-index to allow Bootstrap modals to rise above backdrop correctly */
        }
        
        .text-primary-custom {
            color: #667eea !important;
        }
        
        .btn-primary-custom {
            background: linear-gradient(135deg, #667eea, #764ba2);
            border: none;
            border-radius: 10px;
        }
        
        .btn-primary-custom:hover {
            background: linear-gradient(135deg, #5a6fd8, #6a4190);
            transform: translateY(-2px);
        }
        
        .card {
            border: none;
            border-radius: 15px;
            box-shadow: 0 0 15px rgba(0, 0, 0, 0.1);
        }

        .navbar-gradient { background: linear-gradient(135deg, #667eea 0%, #764ba2 100%); }

        /* Scrollable body to keep header/footer fixed */
        .sidebar .sidebar-body {
            flex: 1 1 auto;
            min-height: 0; /* allow shrink for scrolling */
            overflow-y: auto;
            overflow-x: hidden;
            overscroll-behavior: contain;
            scrollbar-gutter: stable;
        }

        /* Optional: nicer, subtle scrollbar styling */
        /* Show a subtle scrollbar for both the sidebar and inner list */
        .sidebar .sidebar-body::-webkit-scrollbar { width: 8px; }
        .sidebar .sidebar-body::-webkit-scrollbar-thumb {
            background-color: rgba(255,255,255,0.35);
            border-radius: 8px;
        }
        .sidebar .sidebar-body::-webkit-scrollbar-track { background: transparent; }
        /* Firefox */
        .sidebar .sidebar-body { scrollbar-color: rgba(255,255,255,0.35) transparent; scrollbar-width: thin; }
        /* Prevent long labels from forcing horizontal scroll */
        .sidebar .nav-link {
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
        }

        .badge-notify { font-size: 0.70rem; }

        /* Compact header area to fit more items without scrolling */
    .sidebar .text-center.py-4 { padding-top: 0.75rem !important; padding-bottom: 0.5rem !important; }

    /* Slightly tighter menu density to fit more items gracefully */
    .sidebar .nav-link { padding-top: 6px; padding-bottom: 6px; font-size: 0.9rem; }
        /* Mobile adjustments: hide sidebar off-canvas and show topbar */
        @media (max-width: 991.98px) {
            .sidebar {
                transform: translateX(-100%);
                transition: transform .25s ease-in-out;
                width: 260px;
                height: 100vh;
                position: fixed;
            }
            .sidebar.show { transform: translateX(0); }
            .content-wrapper { margin-left: 0; }
        }
    </style>
</head>
<body>
    <?php $current = basename($_SERVER['PHP_SELF'] ?? ''); ?>
    <nav class="navbar navbar-dark navbar-gradient d-lg-none">
        <div class="container-fluid">
            <button id="sidebarToggle" class="btn btn-outline-light btn-sm me-2" type="button">
                <i class="fa fa-bars"></i>
            </button>
            <span class="navbar-brand mb-0 h1"><i class="fas fa-hands-helping me-2"></i>ARCO Admin</span>
            <a href="logout.php" class="btn btn-outline-light btn-sm">Logout</a>
        </div>
    </nav>
    <div class="d-flex">
        <!-- Sidebar -->
        <nav class="sidebar d-flex flex-column">
            <div class="text-center py-4">
                <h4 class="text-white"><i class="fas fa-hands-helping me-2"></i>ARCO</h4>
                <p class="text-white-50 small">Admin Panel</p>
            </div>
            
            <div class="sidebar-body">
            <ul class="nav flex-column">
                <li class="nav-item">
                    <a class="nav-link <?= $current==='dashboard.php'?'active':'' ?>" href="dashboard.php">
                        <i class="fas fa-tachometer-alt me-2"></i>Dashboard
                    </a>
                </li>
                <li class="nav-item">
                    <a class="nav-link <?= in_array($current,['inventory.php'])?'active':'' ?>" href="inventory.php">
                        <i class="fas fa-layer-group me-2"></i>Inventory
                    </a>
                </li>
                <li class="nav-item">
                    <a class="nav-link <?= in_array($current,['relief_goods.php','relief_goods_management.php'])?'active':'' ?>" href="relief_goods.php">
                        <i class="fas fa-boxes me-2"></i>Relief Goods
                    </a>
                </li>
                    <li class="nav-item"><a class="nav-link <?= $current==='inventory_log.php'?'active':'' ?>" href="inventory_log.php"><i class="fas fa-clipboard-list me-2"></i>Inventory Log</a></li>
                    <li class="nav-item"><a class="nav-link <?= $current==='barangay_liga.php'?'active':'' ?>" href="barangay_liga.php"><i class="fas fa-landmark me-2"></i>Barangay Liga</a></li>
                       <li class="nav-item"><a class="nav-link <?= $current==='manage_barangay_liga.php'?'active':'' ?>" href="manage_barangay_liga.php"><i class="fas fa-users-cog me-1"></i>Manage Barangay Liga</a></li>
                <li class="nav-item">
                    <a class="nav-link <?= $current==='relief_packs.php'?'active':'' ?>" href="relief_packs.php">
                        <i class="fas fa-archive me-2"></i>Relief Packs
                    </a>
                </li>
                <li class="nav-item">
                    <a class="nav-link <?= $current==='residents.php'?'active':'' ?>" href="residents.php">
                        <i class="fas fa-users me-2"></i>Residents
                    </a>
                </li>
                <li class="nav-item">
                    <a class="nav-link <?= $current==='registration_requests.php'?'active':'' ?>" href="registration_requests.php">
                        <i class="fas fa-user-check me-2"></i>Registration Requests
                    </a>
                </li>
                
                <li class="nav-item">
                    <a class="nav-link <?= $current==='relief_centers.php'?'active':'' ?>" href="relief_centers.php">
                        <i class="fas fa-building me-2"></i>Relief Centers
                    </a>
                </li>
                <li class="nav-item">
                    <a class="nav-link <?= $current==='distributions.php'?'active':'' ?>" href="distributions.php">
                        <i class="fas fa-truck me-2"></i>Distributions
                    </a>
                </li>
                <li class="nav-item">
                    <a class="nav-link <?= in_array($current,['distribution_plan.php'])?'active':'' ?>" href="distribution_plan.php">
                        <i class="fas fa-truck-loading me-2"></i>Distribution Planning
                    </a>
                </li>
                <li class="nav-item">
                    <a class="nav-link <?= $current==='disaster_alerts.php'?'active':'' ?>" href="disaster_alerts.php">
                        <i class="fas fa-bullhorn me-2"></i>Disaster Alerts
                    </a>
                </li>
                <li class="nav-item">
                    <a class="nav-link <?= $current==='evacuee_reports.php'?'active':'' ?>" href="evacuee_reports.php">
                        <i class="fas fa-clipboard-list me-2"></i>Evacuee Reports
                    </a>
                </li>
                <?php
                // Compute admin unread communications (from LIGA)
                $unreadCommAdmin = 0;
                if ($res = $conn->query("SHOW TABLES LIKE 'cswd_communications'")) {
                    if ($res->num_rows > 0) {
                        $res->close();
                        if ($st = $conn->prepare("SELECT COUNT(*) FROM cswd_communications WHERE sender_role='brgy_liga' AND admin_read=0")) {
                            $st->execute(); $st->bind_result($unreadCommAdmin); $st->fetch(); $st->close();
                        }
                    } else { $res->close(); }
                }
                ?>
                <li class="nav-item">
                    <a class="nav-link <?= $current==='admincomms.php'?'active':'' ?>" href="admincomms.php">
                        <i class="fas fa-comments me-2"></i>Communications
                        <?php if ((int)$unreadCommAdmin > 0): ?>
                          <span class="badge bg-danger ms-2 badge-notify"><?=(int)$unreadCommAdmin?></span>
                        <?php endif; ?>
                    </a>
                </li>
                <li class="nav-item">
                    <a class="nav-link <?= $current==='audit_log.php'?'active':'' ?>" href="audit_log.php">
                        <i class="fas fa-clipboard-list me-2"></i>Audit Log
                    </a>
                </li>
            </ul>
            </div>
            
            <div class="p-3 border-top border-white-25">
                <a href="logout.php" class="nav-link text-white">
                    <i class="fas fa-sign-out-alt me-2"></i>Logout
                </a>
            </div>
        </nav>

        <!-- Main content -->
        <main class="content-wrapper">