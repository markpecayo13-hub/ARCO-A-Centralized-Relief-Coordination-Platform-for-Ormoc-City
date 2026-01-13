<?php
// Dynamic main page: counters and emergency banner from DB with safe fallbacks
if (session_status() === PHP_SESSION_NONE) { session_start(); }
@include_once __DIR__ . '/../dbconnect.php';

$counters = [
    'reliefItems' => 0,
    'familiesHelped' => 0,
    'activeVolunteers' => 0,
    'barangaysServed' => 0,
];
$emergency = [
    'title' => 'Emergency Hotline',
    'message' => 'For emergencies, call 911 or contact your local barangay office immediately',
];
$latestAlerts = [];
$latestAnns = [];
$myBarangay = null; $myBrgyContact = null; $barangayDirectory = [];

if (isset($conn) && $conn instanceof mysqli) {
    // Distributions-based counters with guards
    $hasDistributions = ($conn->query("SHOW TABLES LIKE 'distributions'") && $conn->affected_rows !== -1);
    if ($hasDistributions) {
        // Total items distributed (sum of quantity for Distributed)
        $q = $conn->query("SELECT COALESCE(SUM(quantity),0) AS total FROM distributions WHERE status='Distributed'");
        if ($q && ($r=$q->fetch_assoc())) { $counters['reliefItems'] = (int)$r['total']; }
        // Families helped: distinct resident_id where present, else approximate by distributions count
        $q = $conn->query("SELECT COUNT(DISTINCT resident_id) AS cnt FROM distributions WHERE status='Distributed' AND resident_id IS NOT NULL");
        if ($q && ($r=$q->fetch_assoc())) {
            $counters['familiesHelped'] = (int)$r['cnt'];
            if ($counters['familiesHelped'] === 0) {
                $q2 = $conn->query("SELECT COUNT(*) AS c FROM distributions WHERE status='Distributed'");
                if ($q2 && ($r2=$q2->fetch_assoc())) { $counters['familiesHelped'] = (int)$r2['c']; }
            }
        }
        // Barangays served: distinct barangay in distributions
        $q = $conn->query("SELECT COUNT(DISTINCT barangay) AS cnt FROM distributions WHERE barangay IS NOT NULL AND barangay <> ''");
        if ($q && ($r=$q->fetch_assoc())) { $counters['barangaysServed'] = (int)$r['cnt']; }
    }

    // Active volunteers proxy: active rescue teams or users tagged volunteer if table exists
    $vol = 0;
    $hasTeams = $conn->query("SHOW TABLES LIKE 'rescue_teams'");
    if ($hasTeams && $hasTeams->num_rows) {
        $q = $conn->query("SELECT COUNT(*) AS c FROM rescue_teams WHERE status='Active'");
        if ($q && ($r=$q->fetch_assoc())) { $vol += (int)$r['c']; }
    }
    // If brgyliga has users/contacts, we could add; keep as proxy only
    $counters['activeVolunteers'] = $vol;

    // Emergency banner: latest disaster_alerts
    $hasAlerts = $conn->query("SHOW TABLES LIKE 'disaster_alerts'");
    if ($hasAlerts && $hasAlerts->num_rows) {
        // Determine time column
        $timeCol = 'timestamp';
        $chk = $conn->query("SHOW COLUMNS FROM disaster_alerts LIKE 'created_at'");
        if ($chk && $chk->num_rows) { $timeCol = 'created_at'; }
        // Determine title and message columns
        $titleCol = 'title';
        $hasTitle = $conn->query("SHOW COLUMNS FROM disaster_alerts LIKE 'title'");
        if (!$hasTitle || !$hasTitle->num_rows) { $titleCol = 'alert_type'; }
        $msgCol = 'message';
        $hasMsg = $conn->query("SHOW COLUMNS FROM disaster_alerts LIKE 'message'");
        if (!$hasMsg || !$hasMsg->num_rows) { $msgCol = 'description'; }

        $res = $conn->query("SELECT `".$titleCol."` AS t, `".$msgCol."` AS m FROM disaster_alerts ORDER BY `".$timeCol."` DESC LIMIT 1");
        if ($res && ($row=$res->fetch_assoc())) {
            $emergency['title'] = isset($row['t']) && $row['t'] !== '' ? $row['t'] : $emergency['title'];
            $emergency['message'] = isset($row['m']) && $row['m'] !== '' ? $row['m'] : $emergency['message'];
        }
        // Latest 3 alerts for updates section
        $res2 = $conn->query("SELECT `".$titleCol."` AS title, `".$msgCol."` AS message, `".$timeCol."` AS t FROM disaster_alerts ORDER BY `".$timeCol."` DESC LIMIT 3");
        if ($res2) { while ($rw=$res2->fetch_assoc()) { $latestAlerts[] = $rw; } }
    }

    // Announcements: resident_announcements top 3, resilient to time column
    $hasAnns = $conn->query("SHOW TABLES LIKE 'resident_announcements'");
    if ($hasAnns && $hasAnns->num_rows) {
        $timeCol = 'timestamp';
        $chk = $conn->query("SHOW COLUMNS FROM resident_announcements LIKE 'created_at'");
        if ($chk && $chk->num_rows) { $timeCol = 'created_at'; }
        $res = $conn->query("SELECT title, content, `".$timeCol."` AS t FROM resident_announcements ORDER BY `".$timeCol."` DESC LIMIT 3");
        if ($res) { while ($rw=$res->fetch_assoc()) { $latestAnns[] = $rw; } }
    }
}

// Resolve resident's barangay and LIGA contact directory
try {
    if (isset($conn) && $conn instanceof mysqli) {
        // If resident logged in, get their barangay
        if (!empty($_SESSION['resident_username'])) {
            $u = $_SESSION['resident_username'];
            $brCol = 'barangay';
            $chk = $conn->query("SHOW COLUMNS FROM residents LIKE 'barangay'");
            if (!$chk || $chk->num_rows===0) { $brCol = 'barangay_name'; }
            if ($chk) $chk->close();
            if ($stmt = $conn->prepare("SELECT `$brCol` AS b FROM residents WHERE username=? LIMIT 1")) {
                $stmt->bind_param('s', $u); $stmt->execute(); $res=$stmt->get_result(); if ($res && ($r=$res->fetch_assoc())) { $myBarangay = $r['b']; }
                $stmt->close();
            }
        }
        // Load LIGA directory
        if ($resT = $conn->query("SHOW TABLES LIKE 'brgyliga'")) {
            if ($resT->num_rows > 0) {
                if ($st = $conn->prepare("SELECT barangay_name, full_name, contact_number, email, status FROM brgyliga ORDER BY barangay_name")) {
                    $st->execute(); $res=$st->get_result();
                    while ($res && ($row=$res->fetch_assoc())) { $barangayDirectory[] = $row; }
                    $st->close();
                }
            }
            $resT->close();
        }
        // If we know resident's barangay, pick matching contact
        if ($myBarangay && !empty($barangayDirectory)) {
            foreach ($barangayDirectory as $bd) { if (strcasecmp($bd['barangay_name'], $myBarangay)===0) { $myBrgyContact = $bd; break; } }
        }
    }
} catch (Throwable $e) { /* non-fatal on landing */ }
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>ARCO - Aid Relief Coordination Organization</title>
    <link rel="preconnect" href="https://cdn.jsdelivr.net" crossorigin>
    <link rel="preconnect" href="https://cdnjs.cloudflare.com" crossorigin>
    <link rel="preconnect" href="https://unpkg.com" crossorigin>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css" rel="stylesheet">
    <link href="https://unpkg.com/aos@2.3.1/dist/aos.css" rel="stylesheet">
    <link href="../assets/css/app.css" rel="stylesheet">
    <style>
        :root {
            --primary-color: #667eea;
            --secondary-color: #764ba2;
            --success-color: #28a745;
            --warning-color: #ffc107;
            --danger-color: #dc3545;
        }
        
        body {
            font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif;
        }
        
        .hero-section {
            background: linear-gradient(135deg, var(--primary-color) 0%, var(--secondary-color) 100%);
            min-height: 100vh;
            display: flex;
            align-items: center;
            color: white;
            position: relative;
            overflow: hidden;
        }
        
        .hero-section::before {
            content: '';
            position: absolute;
            top: 0;
            left: 0;
            right: 0;
            bottom: 0;
            background: url('../images/relief-bg.jpg') center/cover;
            opacity: 0.1;
            z-index: 1;
        }
        
        .hero-content {
            position: relative;
            z-index: 2;
        }
        
        .navbar {
            background: rgba(255, 255, 255, 0.95) !important;
            backdrop-filter: blur(10px);
            box-shadow: 0 2px 20px rgba(0, 0, 0, 0.1);
        }
        
        .navbar-brand {
            font-size: 2rem;
            font-weight: bold;
            background: linear-gradient(135deg, var(--primary-color), var(--secondary-color));
            -webkit-background-clip: text;
            -webkit-text-fill-color: transparent;
            background-clip: text;
        }
        
        .btn-primary-custom {
            background: linear-gradient(135deg, var(--primary-color), var(--secondary-color));
            border: none;
            border-radius: 50px;
            padding: 12px 30px;
            font-weight: 600;
            transition: all 0.3s ease;
        }
        
        .btn-primary-custom:hover {
            transform: translateY(-2px);
            box-shadow: 0 10px 25px rgba(102, 126, 234, 0.3);
        }
        
        .service-card {
            border: none;
            border-radius: 20px;
            transition: all 0.3s ease;
            height: 100%;
        }
        
        .service-card:hover {
            transform: translateY(-10px);
            box-shadow: 0 20px 40px rgba(0, 0, 0, 0.1);
        }
        
        .feature-icon {
            width: 80px;
            height: 80px;
            border-radius: 50%;
            display: flex;
            align-items: center;
            justify-content: center;
            margin: 0 auto 20px;
            font-size: 2rem;
            color: white;
        }
        
        .stats-counter {
            font-size: 3rem;
            font-weight: bold;
            color: var(--primary-color);
        }
        
        .emergency-banner {
            background: linear-gradient(135deg, var(--danger-color), #e74c3c);
            color: white;
            padding: 15px 0;
            text-align: center;
            font-weight: 600;
        }
        
        .floating-card {
            position: fixed;
            bottom: 30px;
            right: 30px;
            z-index: 1000;
            border-radius: 15px;
            box-shadow: 0 10px 30px rgba(0, 0, 0, 0.2);
        }
        
        .section-padding {
            padding: 80px 0;
        }
        
        .text-gradient {
            background: linear-gradient(135deg, var(--primary-color), var(--secondary-color));
            -webkit-background-clip: text;
            -webkit-text-fill-color: transparent;
            background-clip: text;
        }

        /* Mobile-first responsiveness tweaks */
        @media (max-width: 991.98px) {
            .hero-section {
                min-height: auto;
                padding: 5rem 0 3rem;
                text-align: center;
            }
            .hero-section .display-3 {
                font-size: clamp(2rem, 6vw, 2.5rem);
                line-height: 1.2;
            }
            .hero-section p.lead { font-size: 1rem; }
            .feature-icon { width: 64px; height: 64px; font-size: 1.5rem; }
            .stats-counter { font-size: 2.25rem; }
            .section-padding { padding: 56px 0; }
        }
        @media (max-width: 575.98px) {
            .navbar-brand { font-size: 1.5rem; }
            .btn-primary-custom { padding: 10px 18px; border-radius: 40px; }
            .hero-section .display-3 { font-size: clamp(1.75rem, 7vw, 2.125rem); }
            .emergency-banner { padding: 10px 0; font-size: 0.95rem; }
            .feature-icon { width: 56px; height: 56px; font-size: 1.25rem; }
            .stats-counter { font-size: 1.8rem; }
            .section-padding { padding: 48px 0; }
            .floating-card { left: 12px; right: 12px; width: auto; bottom: 12px; }
        }
    </style>
</head>
<body>

    <!-- Emergency Banner -->
    <div class="emergency-banner">
        <div class="container">
            <i class="fas fa-exclamation-triangle me-2"></i>
            <strong><?= htmlspecialchars($emergency['title']); ?>:</strong>
            <?= htmlspecialchars($emergency['message']); ?>
        </div>
    </div>

    <!-- Navigation -->
    <nav class="navbar navbar-expand-lg navbar-light fixed-top">
        <div class="container">
            <a class="navbar-brand" href="#home">
                <i class="fas fa-hands-helping me-2"></i>ARCO
            </a>
            <button class="navbar-toggler" type="button" data-bs-toggle="collapse" data-bs-target="#navbarNav">
                <span class="navbar-toggler-icon"></span>
            </button>
            <div class="collapse navbar-collapse" id="navbarNav">
                <ul class="navbar-nav me-auto">
                    <li class="nav-item">
                        <a class="nav-link" href="#home">Home</a>
                    </li>
                    <li class="nav-item">
                        <a class="nav-link" href="#services">Services</a>
                    </li>
                    <li class="nav-item">
                        <a class="nav-link" href="#awareness">Awareness</a>
                    </li>
                    <li class="nav-item">
                        <a class="nav-link" href="#about">About</a>
                    </li>
                    <li class="nav-item">
                        <a class="nav-link" href="#contact">Contact</a>
                    </li>
                </ul>
                <div class="d-flex align-items-center gap-2">
                    <?php if (isset($_SESSION['resident_id'])): ?>
                        <span class="navbar-text small text-muted d-none d-md-inline me-1">Welcome, <?php echo htmlspecialchars(isset($_SESSION['resident_name']) ? $_SESSION['resident_name'] : 'Resident'); ?></span>
                    <?php elseif (isset($_SESSION['brgy_id'])): ?>
                        <span class="navbar-text small text-muted d-none d-md-inline me-1">Welcome, <?php echo htmlspecialchars(isset($_SESSION['brgy_name']) ? $_SESSION['brgy_name'] : 'Official'); ?></span>
                    <?php endif; ?>
                    <?php if (isset($_SESSION['resident_id'])): ?>
                        <a href="../residents/resident_dashboard.php" class="btn btn-outline-primary">Dashboard</a>
                        <a href="arco_userLogout.php" class="btn btn-outline-danger">Logout</a>
                    <?php elseif (isset($_SESSION['brgy_id'])): ?>
                        <a href="../brgy_liga/login.php" class="btn btn-outline-primary">Barangay Dashboard</a>
                        <a href="arco_userLogout.php" class="btn btn-outline-danger">Logout</a>
                    <?php else: ?>
                        <a href="arco_userLogin.php" class="btn btn-outline-primary">Login</a>
                        <a href="arco_userRegister.php" class="btn btn-primary-custom">Register</a>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </nav>

    <!-- Hero Section -->
    <section id="home" class="hero-section">
        <div class="container">
            <div class="row align-items-center">
                <div class="col-lg-6 hero-content" data-aos="fade-right">
                    <h1 class="display-3 fw-bold mb-4">
                        Aid Relief Coordination Organization
                    </h1>
                    <p class="lead mb-4">
                        Connecting communities, coordinating relief efforts, and building resilience for disaster response and recovery.
                    </p>
                    <div class="d-flex gap-3 flex-wrap">
                        <?php if (isset($_SESSION['resident_id'])): ?>
                            <a href="../residents/resident_dashboard.php" class="btn btn-primary-custom btn-lg">
                                <i class="fas fa-columns me-2"></i>Go to Dashboard
                            </a>
                        <?php else: ?>
                            <a href="arco_userRegister.php" class="btn btn-primary-custom btn-lg">
                                <i class="fas fa-user-plus me-2"></i>Join ARCO
                            </a>
                        <?php endif; ?>
                        <a href="#services" class="btn btn-outline-light btn-lg">
                            <i class="fas fa-info-circle me-2"></i>Learn More
                        </a>
                    </div>
                </div>
                <div class="col-lg-6" data-aos="fade-left">
                    <div class="text-center">
                        <i class="fas fa-hands-helping" style="font-size: 15rem; opacity: 0.3;"></i>
                    </div>
                </div>
            </div>
        </div>
    </section>

    <!-- Relief Operations & Disaster Awareness -->
    <section id="awareness" class="section-padding bg-light">
        <div class="container">
            <div class="row mb-5">
                <div class="col-12 text-center">
                    <h2 class="display-5 fw-bold text-gradient mb-2">Relief Operations & Disaster Awareness</h2>
                    <p class="text-muted mb-0">Learn how ARCO coordinates relief and how you can prepare your family</p>
                </div>
            </div>

            <!-- Relief Operations Overview -->
            <div class="row g-4 mb-4">
                <div class="col-lg-4 col-md-6" data-aos="fade-up" data-aos-delay="100">
                    <div class="card h-100 shadow border-0">
                        <div class="card-body p-4">
                            <div class="feature-icon bg-primary mb-3"><i class="fas fa-magnifying-glass"></i></div>
                            <h5 class="card-title mb-2">1) Assessment</h5>
                            <p class="text-muted mb-0">We gather needs from barangays and validate on the ground to prioritize urgent cases.</p>
                        </div>
                    </div>
                </div>
                <div class="col-lg-4 col-md-6" data-aos="fade-up" data-aos-delay="200">
                    <div class="card h-100 shadow border-0">
                        <div class="card-body p-4">
                            <div class="feature-icon bg-success mb-3"><i class="fas fa-truck-loading"></i></div>
                            <h5 class="card-title mb-2">2) Packing & Distribution</h5>
                            <p class="text-muted mb-0">Relief packs are assembled and delivered to designated centers or directly to families.</p>
                        </div>
                    </div>
                </div>
                <div class="col-lg-4 col-md-6" data-aos="fade-up" data-aos-delay="300">
                    <div class="card h-100 shadow border-0">
                        <div class="card-body p-4">
                            <div class="feature-icon bg-warning mb-3"><i class="fas fa-clipboard-check"></i></div>
                            <h5 class="card-title mb-2">3) Monitoring & Feedback</h5>
                            <p class="text-muted mb-0">We track distributions and collect feedback to improve transparency and coverage.</p>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Disaster Awareness Tips -->
            <div class="row g-4">
                <div class="col-12 mb-2">
                    <h4 class="fw-bold">Disaster Awareness Tips</h4>
                    <p class="text-muted">Quick guides for common hazards in our communities</p>
                </div>

                <!-- Typhoon -->
                <div class="col-lg-3 col-md-6" data-aos="fade-up" data-aos-delay="100">
                    <div class="card h-100 shadow-sm border-0">
                        <div class="ratio ratio-16x9 bg-light">
                            <img src="../images/typhoon.jpg" alt="Typhoon preparedness" class="w-100 h-100" style="object-fit: cover;" loading="lazy">
                        </div>
                        <div class="card-body">
                            <h6 class="fw-semibold mb-2"><i class="fas fa-wind text-primary me-2"></i>Typhoon</h6>
                            <ul class="mb-0 small text-muted">
                                <li>Secure loose items and reinforce windows.</li>
                                <li>Prepare go-bag: water, food, meds, flashlight, radio.</li>
                                <li>Stay updated via official advisories.</li>
                            </ul>
                        </div>
                    </div>
                </div>

                <!-- Flood -->
                <div class="col-lg-3 col-md-6" data-aos="fade-up" data-aos-delay="150">
                    <div class="card h-100 shadow-sm border-0">
                        <div class="ratio ratio-16x9 bg-light">
                            <img src="../images/flood.jpg" alt="Flood safety" class="w-100 h-100" style="object-fit: cover;" loading="lazy">
                        </div>
                        <div class="card-body">
                            <h6 class="fw-semibold mb-2"><i class="fas fa-water text-info me-2"></i>Flood</h6>
                            <ul class="mb-0 small text-muted">
                                <li>Move to higher ground; avoid walking in floodwaters.</li>
                                <li>Turn off electricity if water is rising.</li>
                                <li>Do not drive through flooded roads.</li>
                            </ul>
                        </div>
                    </div>
                </div>

                <!-- Earthquake -->
                <div class="col-lg-3 col-md-6" data-aos="fade-up" data-aos-delay="200">
                    <div class="card h-100 shadow-sm border-0">
                        <div class="ratio ratio-16x9 bg-light">
                            <img src="../images/earthquake.jpg" alt="Earthquake safety" class="w-100 h-100" style="object-fit: cover;" loading="lazy">
                        </div>
                        <div class="card-body">
                            <h6 class="fw-semibold mb-2"><i class="fas fa-house-crack text-danger me-2"></i>Earthquake</h6>
                            <ul class="mb-0 small text-muted">
                                <li>Drop, Cover, and Hold On during shaking.</li>
                                <li>After shaking, evacuate calmly and check for hazards.</li>
                                <li>Keep emergency contacts accessible.</li>
                            </ul>
                        </div>
                    </div>
                </div>

                <!-- Housefire -->
                <div class="col-lg-3 col-md-6" data-aos="fade-up" data-aos-delay="250">
                    <div class="card h-100 shadow-sm border-0">
                        <div class="ratio ratio-16x9 bg-light">
                            <img src="../images/Housefire.jpg" alt="Housefire safety" class="w-100 h-100" style="object-fit: cover;" loading="lazy">
                        </div>
                        <div class="card-body">
                            <h6 class="fw-semibold mb-2"><i class="fas fa-fire text-danger me-2"></i>Housefire</h6>
                            <ul class="mb-0 small text-muted">
                                <li>Install and test smoke alarms monthly.</li>
                                <li>Plan two exits and practice a home escape route.</li>
                                <li>If there’s smoke, stay low and crawl to the exit.</li>
                            </ul>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Resource Links -->
            <div class="row mt-4">
                <div class="col-12">
                    <div class="alert alert-info d-flex align-items-center" role="alert">
                        <i class="fas fa-circle-info me-3"></i>
                        <div>
                            <div class="fw-semibold">Official Resources</div>
                            <div class="small">
                                Check updates from your LGU and national agencies. For weather and seismic information, refer to official channels.
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </section>

    <!-- Quick Stats -->
    <section class="section-padding bg-light">
        <div class="container">
            <div class="row text-center">
                <div class="col-md-3 mb-4" data-aos="fade-up" data-aos-delay="100">
                    <div class="stats-counter" id="reliefItems" data-target="<?= (int)$counters['reliefItems']; ?>">0</div>
                    <p class="text-muted">Relief Items Distributed</p>
                </div>
                <div class="col-md-3 mb-4" data-aos="fade-up" data-aos-delay="200">
                    <div class="stats-counter" id="familiesHelped" data-target="<?= (int)$counters['familiesHelped']; ?>">0</div>
                    <p class="text-muted">Families Helped</p>
                </div>
                <div class="col-md-3 mb-4" data-aos="fade-up" data-aos-delay="300">
                    <div class="stats-counter" id="activeVolunteers" data-target="<?= (int)$counters['activeVolunteers']; ?>">0</div>
                    <p class="text-muted">Active Volunteers</p>
                </div>
                <div class="col-md-3 mb-4" data-aos="fade-up" data-aos-delay="400">
                    <div class="stats-counter" id="barangaysServed" data-target="<?= (int)$counters['barangaysServed']; ?>">0</div>
                    <p class="text-muted">Barangays Served</p>
                </div>
            </div>
        </div>
    </section>

    <!-- Latest Updates: Alerts & Announcements -->
    <section id="updates" class="section-padding">
        <div class="container">
            <div class="row mb-4">
                <div class="col-12 text-center">
                    <h2 class="fw-bold text-gradient">Latest Updates</h2>
                </div>
            </div>
            <div class="row g-4">
                <div class="col-md-6">
                    <div class="card h-100">
                        <div class="card-body">
                            <h5 class="card-title"><i class="fas fa-bullhorn me-2 text-danger"></i>Disaster Alerts</h5>
                            <?php if (!empty($latestAlerts)): ?>
                                <ul class="list-unstyled mb-0">
                                    <?php foreach ($latestAlerts as $a): ?>
                                        <li class="mb-2">
                                            <strong><?= htmlspecialchars(isset($a['title']) ? $a['title'] : 'Alert') ?></strong><br>
                                            <small class="text-muted"><?= date('M d, Y h:i A', strtotime(isset($a['t']) ? $a['t'] : 'now')) ?></small><br>
                                            <span><?= htmlspecialchars(isset($a['message']) ? $a['message'] : '') ?></span>
                                        </li>
                                    <?php endforeach; ?>
                                </ul>
                            <?php else: ?>
                                <p class="text-muted mb-0">No recent alerts.</p>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
                <div class="col-md-6">
                    <div class="card h-100">
                        <div class="card-body">
                            <h5 class="card-title"><i class="fas fa-bell me-2 text-primary"></i>Announcements</h5>
                            <?php if (!empty($latestAnns)): ?>
                                <ul class="list-unstyled mb-0">
                                    <?php foreach ($latestAnns as $n): ?>
                                        <li class="mb-2">
                                            <strong><?= htmlspecialchars(isset($n['title']) ? $n['title'] : 'Announcement') ?></strong><br>
                                            <small class="text-muted"><?= date('M d, Y h:i A', strtotime(isset($n['t']) ? $n['t'] : 'now')) ?></small><br>
                                            <span><?= htmlspecialchars(isset($n['content']) ? $n['content'] : '') ?></span>
                                        </li>
                                    <?php endforeach; ?>
                                </ul>
                            <?php else: ?>
                                <p class="text-muted mb-0">No recent announcements.</p>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </section>

    <!-- Services Section -->
    <section id="services" class="section-padding">
        <div class="container">
            <div class="row mb-5">
                <div class="col-12 text-center">
                    <h2 class="display-5 fw-bold text-gradient mb-3">Our Services</h2>
                    <p class="text-muted">Comprehensive disaster relief and coordination services</p>
                </div>
            </div>
            <div class="row row-cols-1 row-cols-sm-2 row-cols-lg-3 g-4">
                <div class="col" data-aos="fade-up" data-aos-delay="100">
                    <div class="card service-card h-100 shadow border-0">
                        <div class="card-body text-center p-4 d-flex flex-column">
                            <div class="feature-icon bg-primary mb-3">
                                <i class="fas fa-boxes"></i>
                            </div>
                            <h5 class="card-title">Relief Goods Management</h5>
                            <p class="card-text">Efficient distribution and tracking of relief supplies to affected communities.</p>
                            <a href="<?php echo isset($_SESSION['resident_id']) ? '../residents/resident_dashboard.php' : 'arco_userLogin.php'; ?>" class="btn btn-primary mt-auto">
                                <?php echo isset($_SESSION['resident_id']) ? 'Open Dashboard' : 'Learn More'; ?>
                            </a>
                        </div>
                    </div>
                </div>

                <div class="col" data-aos="fade-up" data-aos-delay="300">
                    <div class="card service-card h-100 shadow border-0">
                        <div class="card-body text-center p-4 d-flex flex-column">
                            <div class="feature-icon bg-warning mb-3">
                                <i class="fas fa-bell"></i>
                            </div>
                            <h5 class="card-title">Emergency Alerts</h5>
                            <p class="card-text">Real-time notifications and announcements for disaster preparedness and response.</p>
                            <a href="#updates" class="btn btn-primary mt-auto">See Alerts</a>
                        </div>
                    </div>
                </div>
                <div class="col" data-aos="fade-up" data-aos-delay="400">
                    <div class="card service-card h-100 shadow border-0">
                        <div class="card-body text-center p-4 d-flex flex-column">
                            <div class="feature-icon bg-info mb-3">
                                <i class="fas fa-map-marked-alt"></i>
                            </div>
                            <h5 class="card-title">Relief Centers</h5>
                            <p class="card-text">Network of strategically located relief centers for emergency shelter and aid.</p>
                            <a href="../evacuation/evacuation_centers.php" class="btn btn-primary mt-auto">View Centers</a>
                        </div>
                    </div>
                </div>
                <div class="col" data-aos="fade-up" data-aos-delay="500">
                    <div class="card service-card h-100 shadow border-0">
                        <div class="card-body text-center p-4 d-flex flex-column">
                            <div class="feature-icon bg-danger mb-3">
                                <i class="fas fa-clipboard-list"></i>
                            </div>
                            <h5 class="card-title">Request Management</h5>
                            <p class="card-text">Streamlined system for residents to request assistance and track their applications.</p>
                            <a href="<?php echo isset($_SESSION['resident_id']) ? '../residents/submit_request.php' : 'arco_userLogin.php'; ?>" class="btn btn-primary mt-auto">
                                <?php echo isset($_SESSION['resident_id']) ? 'Submit Request' : 'Get Started'; ?>
                            </a>
                        </div>
                    </div>
                </div>
                <div class="col" data-aos="fade-up" data-aos-delay="600">
                    <div class="card service-card h-100 shadow border-0">
                        <div class="card-body text-center p-4 d-flex flex-column">
                            <div class="feature-icon bg-secondary mb-3">
                                <i class="fas fa-chart-line"></i>
                            </div>
                            <h5 class="card-title">Analytics & Reporting</h5>
                            <p class="card-text">Data-driven insights for better decision making in disaster response coordination.</p>
                            <button type="button" class="btn btn-secondary mt-auto" disabled title="Restricted">View Reports</button>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </section>

    <!-- Community Coordination (Residents) -->
    <section id="coordination" class="section-padding bg-light">
        <div class="container">
            <div class="row mb-5">
                <div class="col-12 text-center">
                    <h2 class="display-5 fw-bold text-gradient mb-2">Community Coordination for Residents</h2>
                    <p class="text-muted mb-0">Quick actions to coordinate with your barangay and stay informed</p>
                </div>
            </div>
            <?php $isResident = isset($_SESSION['resident_id']); $loginUrl = 'arco_userLogin.php'; ?>
            <div class="row g-4 align-items-stretch">
                <!-- Left: Quick Actions Grid -->
                <div class="col-lg-7">
                    <div class="row row-cols-1 row-cols-md-2 g-4">
                        <!-- Submit Request -->
                        <div class="col" data-aos="fade-up" data-aos-delay="50">
                            <div class="card h-100 shadow border-0">
                                <div class="card-body p-4 text-center d-flex flex-column">
                                    <div class="feature-icon bg-danger mb-3"><i class="fas fa-clipboard-list"></i></div>
                                    <h6 class="fw-semibold mb-2">Submit Assistance Request</h6>
                                    <p class="small text-muted">Ask for food, medicine, shelter, or other support.</p>
                                    <a href="<?= $isResident ? '../residents/submit_request.php' : $loginUrl ?>" class="btn btn-primary w-100 mt-auto">
                                        <?= $isResident ? 'Submit Request' : 'Login to Continue' ?>
                                    </a>
                                </div>
                            </div>
                        </div>

                        <!-- Request History -->
                        <div class="col" data-aos="fade-up" data-aos-delay="100">
                            <div class="card h-100 shadow border-0">
                                <div class="card-body p-4 text-center d-flex flex-column">
                                    <div class="feature-icon bg-secondary mb-3"><i class="fas fa-list-check"></i></div>
                                    <h6 class="fw-semibold mb-2">View Request History</h6>
                                    <p class="small text-muted">Track your requests and see latest updates.</p>
                                    <a href="<?= $isResident ? '../residents/resident_request_history.php' : $loginUrl ?>" class="btn btn-primary w-100 mt-auto">
                                        <?= $isResident ? 'Open History' : 'Login to Continue' ?>
                                    </a>
                                </div>
                            </div>
                        </div>

                        <!-- Barangay Announcements -->
                        <div class="col" data-aos="fade-up" data-aos-delay="150">
                            <div class="card h-100 shadow border-0">
                                <div class="card-body p-4 text-center d-flex flex-column">
                                    <div class="feature-icon bg-primary mb-3"><i class="fas fa-bullhorn"></i></div>
                                    <h6 class="fw-semibold mb-2">Barangay Announcements</h6>
                                    <p class="small text-muted">Read public notices from your barangay.</p>
                                    <a href="../brgy_liga/barangay_announcements.php" class="btn btn-primary w-100 mt-auto">View Announcements</a>
                                </div>
                            </div>
                        </div>

                        <!-- Evacuation Centers -->
                        <div class="col" data-aos="fade-up" data-aos-delay="200">
                            <div class="card h-100 shadow border-0">
                                <div class="card-body p-4 text-center d-flex flex-column">
                                    <div class="feature-icon bg-info mb-3"><i class="fas fa-person-shelter"></i></div>
                                    <h6 class="fw-semibold mb-2">Evacuation Centers</h6>
                                    <p class="small text-muted">Find the nearest evacuation center to your area.</p>
                                    <a href="../evacuation/evacuation_centers.php" class="btn btn-primary w-100 mt-auto">View Centers</a>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Right: Contact Your Barangay (dynamic from LIGA) -->
                <div class="col-lg-5" data-aos="fade-up" data-aos-delay="250">
                    <div class="card h-100 shadow border-0">
                        <div class="card-body p-4 d-flex flex-column">
                            <div class="d-flex align-items-center mb-3">
                                <div class="feature-icon bg-success me-3"><i class="fas fa-address-book"></i></div>
                                <div>
                                    <h6 class="fw-semibold mb-0">Contact Your Barangay</h6>
                                    <small class="text-muted">Details from Barangay LIGA directory</small>
                                </div>
                            </div>

                            <?php if (!empty($myBrgyContact)): ?>
                                <div class="row g-2 align-items-center">
                                    <div class="col-sm-6">
                                        <div class="small text-muted">Barangay</div>
                                        <div class="fw-semibold"><?php echo htmlspecialchars($myBrgyContact['barangay_name']); ?></div>
                                    </div>
                                    <div class="col-sm-6">
                                        <div class="small text-muted">Representative</div>
                                        <div class="fw-semibold"><?php echo htmlspecialchars($myBrgyContact['full_name'] ?? ''); ?></div>
                                    </div>
                                    <div class="col-sm-6">
                                        <div class="small text-muted">Contact Number</div>
                                        <div>
                                            <?php $ph = trim((string)($myBrgyContact['contact_number'] ?? '')); ?>
                                            <?php if ($ph !== ''): ?>
                                                <a href="tel:<?php echo htmlspecialchars(preg_replace('/\D+/','',$ph)); ?>" class="text-decoration-none"><?php echo htmlspecialchars($ph); ?></a>
                                            <?php else: ?>
                                                <span class="text-muted">Not provided</span>
                                            <?php endif; ?>
                                        </div>
                                    </div>
                                    <div class="col-sm-6">
                                        <div class="small text-muted">Email</div>
                                        <div>
                                            <?php $em = trim((string)($myBrgyContact['email'] ?? '')); ?>
                                            <?php if ($em !== ''): ?>
                                                <a href="mailto:<?php echo htmlspecialchars($em); ?>" class="text-decoration-none"><?php echo htmlspecialchars($em); ?></a>
                                            <?php else: ?>
                                                <span class="text-muted">Not provided</span>
                                            <?php endif; ?>
                                        </div>
                                    </div>
                                </div>
                                <div class="mt-3 small text-muted">Tip: You can also check the latest <a href="#updates">alerts</a> anytime.</div>
                            <?php elseif (!empty($barangayDirectory)): ?>
                                <div class="small text-muted mb-2">Not logged in. Browse your barangay’s contact info below.</div>
                                <div class="table-responsive" style="max-height: 260px; overflow:auto;">
                                    <table class="table table-sm align-middle">
                                        <thead class="table-light">
                                            <tr>
                                                <th>Barangay</th>
                                                <th>Representative</th>
                                                <th>Contact</th>
                                                <th>Email</th>
                                                <th>Status</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                        <?php foreach ($barangayDirectory as $bd): ?>
                                            <tr>
                                                <td><?php echo htmlspecialchars($bd['barangay_name']); ?></td>
                                                <td><?php echo htmlspecialchars($bd['full_name'] ?? ''); ?></td>
                                                <td><?php $ph = trim((string)($bd['contact_number'] ?? '')); echo $ph!==''?('<a href="tel:'.htmlspecialchars(preg_replace('/\D+/','',$ph)).'" class="text-decoration-none">'.htmlspecialchars($ph).'</a>'):'<span class="text-muted">—</span>'; ?></td>
                                                <td><?php $em = trim((string)($bd['email'] ?? '')); echo $em!==''?('<a href="mailto:'.htmlspecialchars($em).'" class="text-decoration-none">'.htmlspecialchars($em).'</a>'):'<span class="text-muted">—</span>'; ?></td>
                                                <td><span class="badge <?php echo (isset($bd['status']) && strtolower($bd['status'])==='active')?'bg-success':'bg-secondary'; ?>"><?php echo htmlspecialchars($bd['status'] ?? ''); ?></span></td>
                                            </tr>
                                        <?php endforeach; ?>
                                        </tbody>
                                    </table>
                                </div>
                                <div class="mt-2">
                                    <a href="arco_userLogin.php" class="btn btn-outline-success btn-sm"><i class="fas fa-right-to-bracket me-1"></i>Login for personalized contact</a>
                                </div>
                            <?php else: ?>
                                <div class="alert alert-warning mb-0">Barangay directory is currently unavailable.</div>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
            </div>

            <div class="row g-4 mt-2">
                <div class="col-12">
                    <div class="alert alert-secondary d-flex align-items-center" role="alert">
                        <i class="fas fa-circle-info me-3"></i>
                        <div class="small mb-0">
                            Some features require you to be logged in as a resident. Create an account or log in to access personalized services.
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </section>

    <!-- About Section -->
    <section id="about" class="section-padding bg-light">
        <div class="container">
            <div class="row align-items-center">
                <div class="col-lg-6" data-aos="fade-right">
                    <h2 class="display-5 fw-bold text-gradient mb-4">About ARCO</h2>
                    <p class="lead mb-4">
                        The Aid Relief Coordination Organization (ARCO) is a comprehensive platform designed to streamline disaster response and relief operations in local communities.
                    </p>
                    <div class="row">
                        <div class="col-6 mb-3">
                            <div class="d-flex align-items-center">
                                <i class="fas fa-check-circle text-success me-2"></i>
                                <span>24/7 Emergency Response</span>
                            </div>
                        </div>
                        <div class="col-6 mb-3">
                            <div class="d-flex align-items-center">
                                <i class="fas fa-check-circle text-success me-2"></i>
                                <span>Real-time Coordination</span>
                            </div>
                        </div>
                        <div class="col-6 mb-3">
                            <div class="d-flex align-items-center">
                                <i class="fas fa-check-circle text-success me-2"></i>
                                <span>Community Integration</span>
                            </div>
                        </div>
                        <div class="col-6 mb-3">
                            <div class="d-flex align-items-center">
                                <i class="fas fa-check-circle text-success me-2"></i>
                                <span>Transparent Operations</span>
                            </div>
                        </div>
                    </div>
                </div>
                <div class="col-lg-6" data-aos="fade-left">
                    <div class="card shadow border-0">
                        <div class="card-body p-5">
                            <h5 class="card-title mb-4">Our Mission</h5>
                            <p class="card-text">
                                To provide efficient, transparent, and coordinated relief operations that ensure no one is left behind during times of crisis. We bridge the gap between communities, authorities, and relief organizations.
                            </p>
                            <div class="mt-4">
                                <h6>Key Features:</h6>
                                <ul class="list-unstyled mt-3">
                                    <li><i class="fas fa-arrow-right text-primary me-2"></i>Digital Relief Distribution</li>
                                    <li><i class="fas fa-arrow-right text-primary me-2"></i>Community Engagement Tools</li>
                                    <li><i class="fas fa-arrow-right text-primary me-2"></i>Real-time Status Updates</li>
                                    <li><i class="fas fa-arrow-right text-primary me-2"></i>Multi-level Access Control</li>
                                </ul>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </section>

    <!-- Officials Access Prompt (no direct admin link) -->
    <section class="section-padding">
        <div class="container">
            <div class="row justify-content-center">
                <div class="col-lg-8">
                    <div class="alert alert-secondary d-flex align-items-start" role="alert">
                        <i class="fas fa-id-badge me-3 mt-1"></i>
                        <div>
                            <h5 class="mb-1">For Barangay Officials</h5>
                            <p class="mb-2">Access to the officials portal is restricted. Please contact your LGU IT administrator to request credentials or support.</p>
                            <small class="text-muted">Note: Public pages do not provide direct access to the admin system.</small>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </section>

    <!-- Emergency Contact Card (Slideable) -->
    <div id="hotlineCard" class="floating-card d-none d-sm-block slide-hotline closed">
        <div class="card bg-danger text-white position-relative" style="width: 300px;">
            <div class="card-body">
                <h6 class="card-title">
                    <i class="fas fa-phone me-2"></i>Emergency Hotline
                </h6>
                <p class="card-text mb-2">24/7 Emergency Response</p>
                <h4 class="mb-0">911</h4>
            </div>
        </div>
    </div>
    <div id="hotlineHandle" class="hotline-handle position-fixed d-none d-sm-flex" style="bottom: 40px; right: 0; transform: none; cursor: pointer; width: 40px; height: 64px; background: #dc3545; border-radius: 16px 0 0 16px; align-items: center; justify-content: center; box-shadow: 0 2px 8px rgba(0,0,0,0.15); z-index: 1102;">
        <i id="hotlineHandleIcon" class="fas fa-chevron-right"></i>
    </div>

    <!-- Footer -->
    <footer id="contact" class="bg-dark text-light py-5">
        <div class="container">
            <div class="row">
                <div class="col-lg-4 mb-4">
                    <h5 class="text-white">
                        <i class="fas fa-hands-helping me-2"></i>ARCO
                    </h5>
                    <p class="text-light">Aid Relief Coordination Organization - Building resilient communities through coordinated disaster response.</p>
                    <div class="d-flex gap-3">
                        <a href="#" class="text-light"><i class="fab fa-facebook"></i></a>
                        <a href="#" class="text-light"><i class="fab fa-twitter"></i></a>
                        <a href="#" class="text-light"><i class="fab fa-instagram"></i></a>
                    </div>
                </div>
                <div class="col-lg-2 mb-4">
                    <h6 class="text-white">Quick Links</h6>
                    <ul class="list-unstyled">
                        <li><a href="#home" class="text-light text-decoration-none">Home</a></li>
                        <li><a href="#services" class="text-light text-decoration-none">Services</a></li>
                        <li><a href="#about" class="text-light text-decoration-none">About</a></li>
                        <li><a href="privacy_policy.php" class="text-light text-decoration-none">Privacy Policy</a></li>
                        <li><a href="terms_conditions.php" class="text-light text-decoration-none">Terms & Conditions</a></li>
                    </ul>
                </div>
                <div class="col-lg-2 mb-4">
                    <h6 class="text-white">Services</h6>
                    <ul class="list-unstyled">
                        <li><a href="../residents/" class="text-light text-decoration-none">Resident Portal</a></li>
                        <li><a href="../brgy_liga/" class="text-light text-decoration-none">Barangay Officials</a></li>
                        <!-- Admin Panel link removed by request -->
                    </ul>
                </div>
                <div class="col-lg-4 mb-4">
                    <h6 class="text-white">Contact Information</h6>
                    <div class="text-light">
                        <p><i class="fas fa-phone me-2"></i>Emergency: 911</p>
                        <p><i class="fas fa-envelope me-2"></i>info@arco.gov.ph</p>
                        <p><i class="fas fa-map-marker-alt me-2"></i>Local Government Unit</p>
                    </div>
                </div>
            </div>
            <hr class="my-4">
            <div class="text-center text-light">
                <p>&copy; 2025 ARCO - Aid Relief Coordination Organization. All rights reserved.</p>
            </div>
        </div>
    </footer>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js" defer></script>
    <script src="https://unpkg.com/aos@2.3.1/dist/aos.js" defer></script>
    <style>
    .slide-hotline {
        transition: transform 0.4s cubic-bezier(.77,0,.18,1);
        will-change: transform;
        right: 30px;
    }
    .slide-hotline.closed {
        transform: translateX(110%);
    }
    .hotline-handle {
        transition: background 0.2s;
        position: fixed !important;
        bottom: 40px !important;
        right: 0 !important;
        transform: none !important;
        z-index: 1102;
        pointer-events: auto;
    }
    .hotline-handle:hover {
        background: #bb2d3b;
    }
    </style>
    <script>
    document.addEventListener('DOMContentLoaded', function() {
        var hotlineCard = document.getElementById('hotlineCard');
        var hotlineHandle = document.getElementById('hotlineHandle');
        var hotlineHandleIcon = document.getElementById('hotlineHandleIcon');
        var isClosed = true;
        if (hotlineCard && hotlineHandle && hotlineHandleIcon) {
            hotlineHandleIcon.className = 'fas fa-chevron-left';
            hotlineHandle.addEventListener('click', function() {
                isClosed = !isClosed;
                hotlineCard.classList.toggle('closed', isClosed);
                hotlineHandleIcon.className = isClosed ? 'fas fa-chevron-left' : 'fas fa-chevron-right';
            });
        }
    });
    </script>

    <!-- Logout Toast -->
    <div class="position-fixed bottom-0 end-0 p-3" style="z-index: 1100;">
        <div id="logoutToast" class="toast align-items-center text-bg-success border-0" role="alert" aria-live="assertive" aria-atomic="true">
            <div class="d-flex">
                <div class="toast-body">
                    <i class="fas fa-check-circle me-2"></i>You have been logged out successfully.
                </div>
                <button type="button" class="btn-close btn-close-white me-2 m-auto" data-bs-dismiss="toast" aria-label="Close"></button>
            </div>
        </div>
    </div>
    <script>
        // Initialize AOS
        document.addEventListener('DOMContentLoaded', function(){
            if (window.AOS) {
                AOS.init({ duration: 1000, once: true });
            }
        });

        // Counter animation
        function animateCounter(element, target, duration = 2000) {
            let start = 0;
            const increment = target / (duration / 16);
            const timer = setInterval(() => {
                start += increment;
                if (start >= target) {
                    element.textContent = target.toLocaleString();
                    clearInterval(timer);
                } else {
                    element.textContent = Math.floor(start).toLocaleString();
                }
            }, 16);
        }

        // Animate counters when in view using data-targets from server
        const observer = new IntersectionObserver((entries) => {
            entries.forEach(entry => {
                if (entry.isIntersecting) {
                    ['reliefItems','familiesHelped','activeVolunteers','barangaysServed'].forEach(id => {
                        const el = document.getElementById(id);
                        if (!el) return;
                        const target = parseInt(el.getAttribute('data-target') || '0', 10);
                        animateCounter(el, isNaN(target) ? 0 : target);
                    });

                    observer.disconnect();
                }
            });
        });

        observer.observe(document.querySelector('.section-padding'));

        // Show logout toast if logout=success is in URL
        const params = new URLSearchParams(window.location.search);
        if (params.get('logout') === 'success') {
            const toastEl = document.getElementById('logoutToast');
            if (toastEl && window.bootstrap) {
                const t = new bootstrap.Toast(toastEl, { delay: 3000 });
                t.show();
                // Clean the query param without reloading
                const url = new URL(window.location);
                url.searchParams.delete('logout');
                window.history.replaceState({}, '', url);
            }
        }
    </script>
</body>
</html>
