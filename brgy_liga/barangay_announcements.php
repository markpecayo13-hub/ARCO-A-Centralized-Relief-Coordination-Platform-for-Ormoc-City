<?php
require_once __DIR__.'/includes/session.php';
require_once __DIR__.'/includes/db_utils.php';
include("../dbconnect.php");
include_once '../includes/csrf.php';
include_once '../includes/audit.php';
liga_require_login();

$brgy_user = $_SESSION['brgyliga_username'];

// Check if barangay_announcements table exists
$hasAnnouncements = table_exists_cached($conn, 'barangay_announcements');

// Get barangay name safely
$barangay = '';
if ($stmt = $conn->prepare('SELECT barangay_name FROM brgyliga WHERE username = ?')) {
    $stmt->bind_param('s', $brgy_user);
    $stmt->execute();
    $stmt->bind_result($barangay);
    $stmt->fetch();
    $stmt->close();
}

// Handle posting new announcement
if ($hasAnnouncements && $_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['add_announcement'])) {
    if (!csrf_validate(isset($_POST['csrf_token']) ? $_POST['csrf_token'] : '')) { http_response_code(400); die('Invalid CSRF token'); }
    $title = isset($_POST['title']) ? trim($_POST['title']) : '';
    $message = isset($_POST['message']) ? trim($_POST['message']) : '';
    $posted_by = $brgy_user;
    if ($stmt = $conn->prepare('INSERT INTO barangay_announcements (barangay_name, title, message, posted_by) VALUES (?,?,?,?)')) {
        $stmt->bind_param('ssss', $barangay, $title, $message, $posted_by);
        $ok = $stmt->execute();
        $stmt->close();
        if ($ok) { audit_log($conn, 'liga_post_announcement', 'Barangay: '.$barangay.' | Title: '.$title, 'brgy_liga', $brgy_user); }
        $_SESSION['success'] = $ok ? 'Announcement posted successfully!' : 'Failed to post announcement.';
    }
    header('Location: barangay_announcements.php');
    exit();
}

// Handle deletion
if ($hasAnnouncements && isset($_POST['delete_announcement'])) {
    if (!csrf_validate(isset($_POST['csrf_token']) ? $_POST['csrf_token'] : '')) { http_response_code(400); die('Invalid CSRF token'); }
    $id = isset($_POST['announcement_id']) ? (int)$_POST['announcement_id'] : 0;
    if ($id > 0 && ($stmt = $conn->prepare('DELETE FROM barangay_announcements WHERE id = ?'))) {
        $stmt->bind_param('i', $id);
        $stmt->execute();
        $stmt->close();
        audit_log($conn, 'liga_delete_announcement', 'Deleted announcement ID: '.$id.' | Barangay: '.$barangay, 'brgy_liga', $brgy_user);
    }
    header('Location: barangay_announcements.php');
    exit();
}

$announcements = null;
if ($hasAnnouncements) {
    $search = isset($_GET['search']) ? trim($_GET['search']) : '';
    if (!empty($search)) {
        if ($stmt = $conn->prepare("SELECT id, barangay_name, title, message, posted_by, posted_at FROM barangay_announcements WHERE barangay_name = ? AND (title LIKE CONCAT('%', ?, '%') OR message LIKE CONCAT('%', ?, '%')) ORDER BY posted_at DESC")) {
            $stmt->bind_param('sss', $barangay, $search, $search);
            $stmt->execute();
            $announcements = $stmt->get_result();
        }
    } else {
        if ($stmt = $conn->prepare("SELECT id, barangay_name, title, message, posted_by, posted_at FROM barangay_announcements WHERE barangay_name = ? ORDER BY posted_at DESC")) {
            $stmt->bind_param('s', $barangay);
            $stmt->execute();
            $announcements = $stmt->get_result();
        }
    }
}

?>

<!DOCTYPE html>
<html>
<head>
        <meta charset="UTF-8">
        <title>Barangay Announcements</title>
        <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet" />
        <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css" rel="stylesheet" />
        <link href="../assets/css/app.css" rel="stylesheet" />
        <style>
            .navbar-gradient { background: linear-gradient(135deg, #667eea 0%, #764ba2 100%); }
        </style>
</head>
<body>
<nav class="navbar navbar-expand-lg navbar-dark navbar-gradient">
    <div class="container-fluid">
        <a class="navbar-brand" href="#"><i class="fa fa-bullhorn me-2"></i>Announcements</a>
        <button class="navbar-toggler" type="button" data-bs-toggle="collapse" data-bs-target="#ligaAnnNav" aria-controls="ligaAnnNav" aria-expanded="false" aria-label="Toggle navigation">
            <span class="navbar-toggler-icon"></span>
        </button>
        <div class="collapse navbar-collapse" id="ligaAnnNav">
            <div class="ms-auto d-flex align-items-center gap-3 mt-3 mt-lg-0">
                <span class="text-white-50 small">Signed in as <?= htmlspecialchars($brgy_user) ?></span>
                <a class="btn btn-sm btn-outline-light" href="logout.php"><i class="fa fa-right-from-bracket me-1"></i>Logout</a>
            </div>
        </div>
    </div>
</nav>
<div class="container my-4">
    <div class="d-flex flex-column flex-lg-row justify-content-between align-items-start align-items-lg-center gap-2 mb-3">
        <div class="d-flex align-items-center gap-2 flex-wrap">
            <a href="dashboard.php" class="btn btn-outline-secondary"><i class="fa fa-arrow-left me-1"></i>Back to Dashboard</a>
            <h3 class="mb-0">📣 Barangay Announcements</h3>
        </div>
    </div>

    <form method="GET" class="row g-2 align-items-center mb-3">
        <div class="col-12 col-md-auto">
            <input type="text" name="search" class="form-control" placeholder="Search title or message..." value="<?= isset($_GET['search']) ? htmlspecialchars($_GET['search']) : '' ?>">
        </div>
        <div class="col-12 col-md-auto">
            <button type="submit" class="btn btn-primary">Search</button>
        </div>
        <div class="col-12 col-md-auto">
            <a href="barangay_announcements.php" class="btn btn-outline-secondary">Reset</a>
        </div>
    </form>

    

    <form method="POST" class="card shadow-sm mb-4">
        <div class="card-body">
            <h5 class="card-title">Post New Announcement</h5>
            <div class="row g-3">
                <div class="col-md-6">
                    <label class="form-label">Title</label>
                    <input type="text" name="title" class="form-control" required>
                </div>
                <div class="col-12">
                    <label class="form-label">Message</label>
                    <textarea name="message" class="form-control" rows="4" required></textarea>
                </div>
            </div>
            <div class="mt-3">
            <?php if ($hasAnnouncements): ?>
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrf_token()) ?>">
                <button type="submit" name="add_announcement" class="btn btn-success">Post Announcement</button>
            <?php else: ?>
                <div class="alert alert-warning mb-0">The announcements table is not available. Please contact the administrator to enable this feature.</div>
            <?php endif; ?>
            </div>
        </div>
    </form>

    <div class="card shadow-sm">
        <div class="card-body">
            <h5 class="card-title">📜 Posted Announcements</h5>
            <?php if ($hasAnnouncements && $announcements && mysqli_num_rows($announcements) > 0): ?>
                <div class="list-group">
                    <?php while ($row = mysqli_fetch_assoc($announcements)): ?>
                        <div class="list-group-item">
                            <div class="d-flex justify-content-between align-items-center mb-1">
                                <h6 class="mb-0 fw-bold"><?= htmlspecialchars($row['title']) ?></h6>
                                <form method="POST" onsubmit="return confirm('Delete this announcement?')">
                                    <input type="hidden" name="announcement_id" value="<?= $row['id'] ?>">
                                    <?php if ($hasAnnouncements): ?>
                                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrf_token()) ?>">
                                    <button type="submit" name="delete_announcement" class="btn btn-link text-danger btn-sm">Delete</button>
                                    <?php endif; ?>
                                </form>
                            </div>
                            <div class="small text-muted">Posted by <?= htmlspecialchars($row['posted_by']) ?> on <?= $row['posted_at'] ?></div>
                            <div class="mt-2">
                                <?= nl2br(htmlspecialchars($row['message'])) ?>
                            </div>
                        </div>
                    <?php endwhile; ?>
                </div>
            <?php elseif ($hasAnnouncements): ?>
                <p class="text-muted mb-0">No announcements found.</p>
            <?php else: ?>
                <p class="text-muted mb-0">Announcements feature is currently unavailable.</p>
            <?php endif; ?>
        </div>
    </div>

    
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>
