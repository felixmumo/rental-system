<?php
require_once '../includes/auth.php';
require_once '../config/db.php';
requireRole(['caretaker']);

$error = $success = '';

// Handle water reading submission
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $tenant_id = (int)$_POST['tenant_id'];
    $reading_month = trim($_POST['reading_month'] ?? ''); // Format: YYYY-MM
    $previous_reading = (float)($_POST['previous_reading'] ?? 0);
    $current_reading = (float)($_POST['current_reading'] ?? 0);

    // Validation
    if (empty($reading_month) || !preg_match('/^\d{4}-\d{2}$/', $reading_month)) {
        $error = "Invalid month format.";
    } elseif ($current_reading < $previous_reading) {
        $error = "Current reading cannot be less than previous reading.";
    } else {
        // Verify tenant belongs to caretaker
        $verify = $pdo->prepare("
            SELECT t.id, t.move_in_date, t.vacate_date, r.building_id
            FROM tenants t
            JOIN rooms r ON t.room_id = r.id
            JOIN buildings b ON r.building_id = b.id
            JOIN caretaker_buildings cb ON b.id = cb.building_id
            WHERE t.id = ? AND cb.caretaker_id = ? AND t.vacate_date IS NULL
        ");
        $verify->execute([$tenant_id, $_SESSION['user_id']]);
        $tenant = $verify->fetch();

        if (!$tenant) {
            $error = "Tenant not found or not assigned to you.";
        } else {
            // Check occupancy for the month
            $first_day = $reading_month . '-01';
            $last_day = date('Y-m-t', strtotime($first_day));

            if ($first_day < $tenant['move_in_date'] || ($tenant['vacate_date'] && $last_day > $tenant['vacate_date'])) {
                $error = "Cannot add reading: Tenant was not occupied during this period.";
            } else {
                // Check for duplicate reading
                $check = $pdo->prepare("SELECT id FROM water_readings WHERE tenant_id = ? AND reading_month = ?");
                $check->execute([$tenant_id, $first_day]);
                if ($check->fetch()) {
                    $error = "Reading already exists for this month.";
                } else {
                    // Insert reading
                    $stmt = $pdo->prepare("INSERT INTO water_readings (tenant_id, reading_month, previous_reading, current_reading) VALUES (?, ?, ?, ?)");
                    $stmt->execute([$tenant_id, $first_day, $previous_reading, $current_reading]);
                    $success = "Water reading recorded successfully!";
                    header("Location: water_readings.php?success=" . urlencode($success));
                    exit();
                }
            }
        }
    }
}

// Fetch active tenants (for dropdown)
$tenants = $pdo->prepare("
    SELECT t.id, u.full_name, r.room_code, b.name as building_name
    FROM tenants t
    JOIN users u ON t.user_id = u.id
    JOIN rooms r ON t.room_id = r.id
    JOIN buildings b ON r.building_id = b.id
    JOIN caretaker_buildings cb ON b.id = cb.building_id
    WHERE cb.caretaker_id = ? AND t.vacate_date IS NULL
    ORDER BY u.full_name
");
$tenants->execute([$_SESSION['user_id']]);
$tenants = $tenants->fetchAll();

// Fetch readings with pagination
$page = isset($_GET['page']) ? (int)$_GET['page'] : 1;
$page = max(1, $page);
$offset = ($page - 1) * 10;

$totalStmt = $pdo->prepare("
    SELECT COUNT(*)
    FROM water_readings wr
    JOIN tenants t ON wr.tenant_id = t.id
    JOIN rooms r ON t.room_id = r.id
    JOIN buildings b ON r.building_id = b.id
    JOIN caretaker_buildings cb ON b.id = cb.building_id
    WHERE cb.caretaker_id = ?
");
$totalStmt->execute([$_SESSION['user_id']]);
$totalReadings = $totalStmt->fetchColumn();
$totalPages = ceil($totalReadings / 10);

$readings = $pdo->prepare("
    SELECT wr.*, u.full_name, r.room_code, b.name as building_name
    FROM water_readings wr
    JOIN tenants t ON wr.tenant_id = t.id
    JOIN users u ON t.user_id = u.id
    JOIN rooms r ON t.room_id = r.id
    JOIN buildings b ON r.building_id = b.id
    WHERE b.id IN (
        SELECT b2.id 
        FROM buildings b2
        JOIN caretaker_buildings cb ON b2.id = cb.building_id
        WHERE cb.caretaker_id = ?
    )
    ORDER BY wr.reading_month DESC, wr.created_at DESC
    LIMIT ? OFFSET ?
");
$readings->bindValue(1, $_SESSION['user_id'], PDO::PARAM_INT);
$readings->bindValue(2, 10, PDO::PARAM_INT);
$readings->bindValue(3, $offset, PDO::PARAM_INT);
$readings->execute();
$readings = $readings->fetchAll();
?>

<?php include '../includes/header.php'; ?>
<?php include '../includes/sidebar.php'; ?>

<div class="main-content">
    <div class="d-flex justify-content-between align-items-center mb-4">
        <h2>Water Readings</h2>
    </div>

    <?php if (!empty($_GET['success'])): ?>
        <div class="alert alert-success alert-dismissible fade show">
            <?= htmlspecialchars($_GET['success']) ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
        </div>
    <?php endif; ?>
    <?php if ($error): ?>
        <div class="alert alert-danger alert-dismissible fade show">
            <?= htmlspecialchars($error) ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
        </div>
    <?php endif; ?>

    <!-- Add Water Reading Form -->
    <div class="card mb-4">
        <div class="card-header" style="background: #014420; color: white;">
            <strong>Record Water Reading</strong>
        </div>
        <div class="card-body">
            <form method="POST">
                <div class="row">
                    <div class="col-md-4 mb-3">
                        <label class="form-label">Tenant <span class="text-danger">*</span></label>
                        <select name="tenant_id" class="form-select" required>
                            <option value="">-- Select Tenant --</option>
                            <?php foreach ($tenants as $t): ?>
                                <option value="<?= $t['id'] ?>">
                                    <?= htmlspecialchars($t['full_name']) ?> (<?= htmlspecialchars($t['room_code']) ?>, <?= htmlspecialchars($t['building_name']) ?>)
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-md-4 mb-3">
                        <label class="form-label">Reading Month <span class="text-danger">*</span></label>
                        <input type="month" name="reading_month" class="form-control" value="<?= date('Y-m') ?>" required>
                        <div class="form-text">e.g., June 2025</div>
                    </div>
                </div>
                <div class="row">
                    <div class="col-md-6 mb-3">
                        <label class="form-label">Previous Reading (m³) <span class="text-danger">*</span></label>
                        <input type="number" step="0.01" name="previous_reading" class="form-control" min="0" required>
                    </div>
                    <div class="col-md-6 mb-3">
                        <label class="form-label">Current Reading (m³) <span class="text-danger">*</span></label>
                        <input type="number" step="0.01" name="current_reading" class="form-control" min="0" required>
                    </div>
                </div>
                <button type="submit" class="btn" style="background: #0057cd; color: white;">
                    <i class="fas fa-tint me-1"></i> Save Reading
                </button>
            </form>
        </div>
    </div>

    <!-- Water Readings List -->
    <div class="card">
        <div class="card-header" style="background: #f8f9fa;">
            <strong>Recorded Readings (<?= $totalReadings ?>)</strong>
        </div>
        <div class="card-body">
            <?php if (empty($readings)): ?>
                <div class="text-center py-4 text-muted">
                    <i class="fas fa-tint fa-2x mb-2"></i>
                    <p>No water readings recorded yet.</p>
                </div>
            <?php else: ?>
                <div class="table-responsive">
                    <table class="table table-hover">
                        <thead class="table-light">
                            <tr>
                                <th>Tenant</th>
                                <th>Room</th>
                                <th>Building</th>
                                <th>Month</th>
                                <th>Previous</th>
                                <th>Current</th>
                                <th>Units Used</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($readings as $r): ?>
                                <tr>
                                    <td><?= htmlspecialchars($r['full_name']) ?></td>
                                    <td><?= htmlspecialchars($r['room_code']) ?></td>
                                    <td><?= htmlspecialchars($r['building_name']) ?></td>
                                    <td><?= date('M Y', strtotime($r['reading_month'])) ?></td>
                                    <td><?= number_format($r['previous_reading'], 2) ?></td>
                                    <td><?= number_format($r['current_reading'], 2) ?></td>
                                    <td><?= number_format($r['units_used'], 2) ?></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>

                <!-- Pagination -->
                <?php if ($totalPages > 1): ?>
                    <nav class="mt-3">
                        <ul class="pagination justify-content-center">
                            <?php if ($page > 1): ?>
                                <li class="page-item"><a class="page-link" href="?page=<?= $page - 1 ?>">Previous</a></li>
                            <?php endif; ?>
                            <?php for ($i = 1; $i <= $totalPages; $i++): ?>
                                <li class="page-item <?= $i === $page ? 'active' : '' ?>"><a class="page-link" href="?page=<?= $i ?>"><?= $i ?></a></li>
                            <?php endfor; ?>
                            <?php if ($page < $totalPages): ?>
                                <li class="page-item"><a class="page-link" href="?page=<?= $page + 1 ?>">Next</a></li>
                            <?php endif; ?>
                        </ul>
                    </nav>
                <?php endif; ?>
            <?php endif; ?>
        </div>
    </div>
</div>

<?php include '../includes/footer.php'; ?>