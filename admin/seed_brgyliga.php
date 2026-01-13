<?php
// Admin-only seeder for Barangay LIGA accounts (idempotent)
require_once __DIR__ . '/session.php';
admin_require_login();
require_once __DIR__ . '/../dbconnect.php';

// CSRF helpers reuse admin/session.php
$msg = null; $msgType = 'info';

// Sample dataset: 10 barangays
$samples = [
  // Existing sample set
  [ 'barangay' => 'Alta Vista',           'full' => 'Alex Tan',        'user' => 'liga_altavista' ],
  [ 'barangay' => 'Bagong Buhay',         'full' => 'Bella Gomez',     'user' => 'liga_bagongbuhay' ],
  [ 'barangay' => 'Bantigue',             'full' => 'Carlos Reyes',    'user' => 'liga_bantigue' ],
  [ 'barangay' => 'Barangay 1 Poblacion', 'full' => 'Diana Cruz',      'user' => 'liga_bgy1' ],
  [ 'barangay' => 'Barangay 2 Poblacion', 'full' => 'Evan Santos',     'user' => 'liga_bgy2' ],
  [ 'barangay' => 'Bato',                 'full' => 'Faith Navarro',   'user' => 'liga_bato' ],
  [ 'barangay' => 'Batuan',               'full' => 'Gino Salazar',    'user' => 'liga_batuan' ],
  [ 'barangay' => 'Bugnay',               'full' => 'Hannah Lim',      'user' => 'liga_bugnay' ],
  [ 'barangay' => 'Can-Adieng',           'full' => 'Ivan Macaraeg',   'user' => 'liga_canadieng' ],
  [ 'barangay' => 'Can-Untog',            'full' => 'Jessa Mendoza',   'user' => 'liga_canutog' ],
  // Additional Ormoc City barangays (commonly referenced)
  [ 'barangay' => 'Cogon',                'full' => 'Karl Domingo',    'user' => 'liga_cogon' ],
  [ 'barangay' => 'Don Felipe Larrazabal','full' => 'Lara Villanueva', 'user' => 'liga_dflarrazabal' ],
  [ 'barangay' => 'Linao',                'full' => 'Mark Abad',       'user' => 'liga_linao' ],
  [ 'barangay' => 'Libertad',             'full' => 'Nina Ortega',     'user' => 'liga_libertad' ],
  [ 'barangay' => 'Naungan',              'full' => 'Owen Castillo',   'user' => 'liga_naungan' ],
  [ 'barangay' => 'Macabug',              'full' => 'Paula Reyes',     'user' => 'liga_macabug' ],
  [ 'barangay' => 'Valencia',             'full' => 'Quin Flores',     'user' => 'liga_valencia' ],
  [ 'barangay' => 'Camp Downes',          'full' => 'Rhea Santos',     'user' => 'liga_campdownes' ],
  [ 'barangay' => 'Punta',                'full' => 'Sven Ramos',      'user' => 'liga_punta' ],
  [ 'barangay' => 'Biliboy',              'full' => 'Tina Gutierrez',  'user' => 'liga_biliboy' ],
  [ 'barangay' => 'San Isidro',           'full' => 'Ulysses Cruz',    'user' => 'liga_sanisidro' ],
  [ 'barangay' => 'San Jose',             'full' => 'Vera Sevilla',    'user' => 'liga_sanjose' ],
];

// Handle POST seed action
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_validate($_POST['csrf_token'] ?? '')) {
        $msg = 'Security check failed.'; $msgType = 'danger';
    } else {
        // Ensure table exists
        $ok = true; $created = 0; $skipped = 0; $errors = [];
        try {
            if ($chk = $conn->query("SHOW TABLES LIKE 'brgyliga'")) {
                if ($chk->num_rows === 0) {
                    $sql = "CREATE TABLE IF NOT EXISTS brgyliga (
                              id INT AUTO_INCREMENT PRIMARY KEY,
                              barangay_name VARCHAR(100) NOT NULL,
                              full_name VARCHAR(100) NOT NULL,
                              username VARCHAR(50) NOT NULL UNIQUE,
                              password VARCHAR(255) NOT NULL,
                              contact_number VARCHAR(20) DEFAULT NULL,
                              email VARCHAR(100) DEFAULT NULL,
                              status ENUM('Active','Inactive') DEFAULT 'Active',
                              created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
                            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4";
                    $conn->query($sql);
                }
                $chk->close();
            }
            // Insert if missing (by username or barangay_name)
            $ins = $conn->prepare('INSERT INTO brgyliga (barangay_name, full_name, username, password, contact_number, email, status) VALUES (?,?,?,?,?,?,\'Active\')');
            foreach ($samples as $i => $s) {
                $barangay = $s['barangay']; $full = $s['full']; $user = $s['user'];
                $email = $user.'@example.com'; $contact = '0912'.str_pad((string)($i+1234567), 7, '0', STR_PAD_LEFT);
                // exists?
                $exists = false;
                if ($st = $conn->prepare('SELECT 1 FROM brgyliga WHERE username=? OR barangay_name=? LIMIT 1')) {
                    $st->bind_param('ss', $user, $barangay); $st->execute(); $res = $st->get_result();
                    $exists = ($res && $res->num_rows > 0); $st->close();
                }
                if ($exists) { $skipped++; continue; }
                $passHash = password_hash('password123', PASSWORD_DEFAULT);
                $ins->bind_param('ssssss', $barangay, $full, $user, $passHash, $contact, $email);
                if ($ins->execute()) { $created++; } else { $errors[] = 'Failed: '.$barangay; $ok = false; }
            }
            if (isset($ins) && $ins) { $ins->close(); }
            $msgType = $ok ? 'success' : 'warning';
            $msg = "Seeding complete. Created: $created, Skipped: $skipped" . (!empty($errors) ? ". Issues: ".implode(', ',$errors) : '');
        } catch (Throwable $e) {
            $msg = 'Error during seeding: '.$e->getMessage(); $msgType = 'danger';
        }
    }
}

// Fetch current list to preview
$rows = [];
if ($q = $conn->query("SHOW TABLES LIKE 'brgyliga'")) {
    if ($q->num_rows > 0) {
        if ($st = $conn->prepare("SELECT barangay_name, full_name, username, contact_number, email, status, created_at FROM brgyliga ORDER BY barangay_name")) {
            $st->execute(); $res = $st->get_result(); while ($r = $res->fetch_assoc()) { $rows[] = $r; } $st->close();
        }
    }
    $q->close();
}

?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0" />
  <title>Seed Barangay LIGA - Admin</title>
  <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet" />
  <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css" rel="stylesheet" />
  <style>
    .container { max-width: 900px; }
  </style>
  <?php $token = csrf_token(); ?>
  </head>
<body class="bg-light">
  <div class="container py-4">
    <div class="d-flex justify-content-between align-items-center mb-3">
      <h1 class="h4 mb-0"><i class="fas fa-seedling me-2 text-success"></i>Seed Barangay LIGA (Demo Data)</h1>
      <div>
        <a class="btn btn-outline-secondary btn-sm" href="dashboard.php"><i class="fas fa-gauge me-1"></i>Dashboard</a>
        <a class="btn btn-outline-secondary btn-sm" href="manage_barangay_liga.php"><i class="fas fa-users-cog me-1"></i>Manage LIGA</a>
      </div>
    </div>

    <?php if (!empty($msg)): ?>
      <div class="alert alert-<?=htmlspecialchars($msgType)?>"><?=htmlspecialchars($msg)?></div>
    <?php endif; ?>

    <div class="card mb-3">
      <div class="card-body">
        <p class="mb-2">This tool inserts a set of 10 sample Barangay LIGA accounts (Active) for testing. If an entry already exists (same username or barangay), it will be skipped. Default password: <code>password123</code>.</p>
        <form method="post" onsubmit="return confirm('Proceed to insert sample Barangay LIGA accounts?');">
          <input type="hidden" name="csrf_token" value="<?=htmlspecialchars($token)?>" />
          <button type="submit" class="btn btn-success"><i class="fas fa-play me-1"></i>Seed Sample LIGA Accounts</button>
        </form>
      </div>
    </div>

    <div class="card">
      <div class="card-header">Current Barangay LIGA Directory</div>
      <div class="card-body p-0">
        <div class="table-responsive">
          <table class="table table-striped table-hover mb-0">
            <thead class="table-light">
              <tr>
                <th>Barangay</th>
                <th>Full Name</th>
                <th>Username</th>
                <th>Contact</th>
                <th>Email</th>
                <th>Status</th>
                <th>Created</th>
              </tr>
            </thead>
            <tbody>
              <?php if (empty($rows)): ?>
                <tr><td colspan="7" class="text-center text-muted p-4">No entries yet.</td></tr>
              <?php else: foreach ($rows as $r): ?>
                <tr>
                  <td><?=htmlspecialchars($r['barangay_name'])?></td>
                  <td><?=htmlspecialchars($r['full_name'])?></td>
                  <td><?=htmlspecialchars($r['username'])?></td>
                  <td><?=htmlspecialchars($r['contact_number'] ?? '')?></td>
                  <td><?=htmlspecialchars($r['email'] ?? '')?></td>
                  <td><?=htmlspecialchars($r['status'] ?? '')?></td>
                  <td><?=htmlspecialchars($r['created_at'] ?? '')?></td>
                </tr>
              <?php endforeach; endif; ?>
            </tbody>
          </table>
        </div>
      </div>
    </div>

    <p class="text-muted small mt-3">Tip: After seeding, resident registration will show these barangays in the dropdown, reducing mismatches.</p>
  </div>
</body>
</html>
