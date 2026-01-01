<?php
require_once '../includes/auth.php';
require_once '../config/db.php';
requireRole(['caretaker']);

$error = $success = '';
$editing = null;

// ==========================
// HANDLE EDIT SUBMISSION
// ==========================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['edit_tenant'])) {
    $user_id = (int)$_POST['user_id'];
    $full_name = trim($_POST['full_name'] ?? '');
    $id_number = trim($_POST['id_number'] ?? '');
    $phone = trim($_POST['phone'] ?? '');
    $move_in_date = $_POST['move_in_date'] ?? '';

    if (empty($full_name) || empty($move_in_date)) {
        $error = "Full name and move-in date are required.";
    } elseif (!preg_match('/^(\+?254|0)?7[0-9]{8}$/', $phone)) {
        $error = "Invalid Kenyan phone number (e.g., 0712345678).";
    } else {
        // ✅ CORRECTED: Validate access WITHOUT vacate_date restriction
        $verify = $pdo->prepare("
            SELECT u.id
            FROM users u
            JOIN tenants t ON u.id = t.user_id
            JOIN rooms r ON t.room_id = r.id
            JOIN buildings b ON r.building_id = b.id
            JOIN caretaker_buildings cb ON b.id = cb.building_id
            WHERE u.id = ? AND cb.caretaker_id = ? AND u.role = 'tenant'
        ");
        $verify->execute([$user_id, $_SESSION['user_id']]);
        $tenantAccess = $verify->fetch();

        if (!$tenantAccess) {
            $error = "Access denied. You do not manage this tenant's building.";
        } else {
            // Update user (including phone)
            $phoneToSave = $phone ?: null;
            $upd = $pdo->prepare("UPDATE users SET full_name = ?, phone = ? WHERE id = ?");
            $upd->execute([$full_name, $phoneToSave, $user_id]);

            // Update move-in date
            $pdo->prepare("UPDATE tenants SET move_in_date = ? WHERE user_id = ?")->execute([$move_in_date, $user_id]);

            $success = "Tenant updated successfully!";
            header("Location: tenants.php?success=" . urlencode($success) . "&page=" . ($_GET['page'] ?? 1));
            exit();
        }
    }
}

// ==========================
// HANDLE ADD TENANT
// ==========================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['add_tenant'])) {
    $full_name = trim($_POST['full_name'] ?? '');
    $id_number = trim($_POST['id_number'] ?? '');
    $phone = trim($_POST['phone'] ?? '');
    $room_id = (int)($_POST['room_id'] ?? 0);
    $move_in_date = $_POST['move_in_date'] ?? '';

    if (empty($full_name) || empty($id_number) || empty($move_in_date) || !$room_id) {
        $error = "All fields are required.";
    } elseif (!preg_match('/^(\+?254|0)?7[0-9]{8}$/', $phone)) {
        $error = "Invalid Kenyan phone number (e.g., 0712345678).";
    } else {
        try {
            // Check room vacancy and caretaker assignment
            $roomCheck = $pdo->prepare("
                SELECT r.id, r.status 
                FROM rooms r
                JOIN buildings b ON r.building_id = b.id
                JOIN caretaker_buildings cb ON b.id = cb.building_id
                WHERE r.id = ? AND cb.caretaker_id = ?
            ");
            $roomCheck->execute([$room_id, $_SESSION['user_id']]);
            $room = $roomCheck->fetch();

            if (!$room) {
                $error = "Room not found or not assigned to you.";
            } elseif ($room['status'] !== 'vacant') {
                $error = "Room is already occupied.";
            } else {
                // Create tenant user WITH phone
                $username = 'tenant_' . uniqid();
                $password = bin2hex(random_bytes(8));
                $hashed_password = password_hash($password, PASSWORD_DEFAULT);
                $phoneToSave = $phone ?: null;

                $userStmt = $pdo->prepare("INSERT INTO users (username, password, full_name, phone, role, is_active) VALUES (?, ?, ?, ?, 'tenant', 1)");
                $userStmt->execute([$username, $hashed_password, $full_name, $phoneToSave]);
                $user_id = $pdo->lastInsertId();

                // Create tenant record
                $tenantStmt = $pdo->prepare("INSERT INTO tenants (user_id, room_id, move_in_date) VALUES (?, ?, ?)");
                $tenantStmt->execute([$user_id, $room_id, $move_in_date]);

                // Update room status
                $pdo->prepare("UPDATE rooms SET status = 'occupied' WHERE id = ?")->execute([$room_id]);

                $success = "Tenant '{$full_name}' added successfully!";
                header("Location: tenants.php?success=" . urlencode($success));
                exit();
            }
        } catch (Exception $e) {
            $error = "Error: " . $e->getMessage();
        }
    }
}

// ==========================
// HANDLE DELETE
// ==========================
if (isset($_GET['delete']) && is_numeric($_GET['delete'])) {
    $user_id = (int)$_GET['delete'];

    // Verify ownership
    $verify = $pdo->prepare("
        SELECT t.id, t.room_id
        FROM tenants t
        JOIN rooms r ON t.room_id = r.id
        JOIN buildings b ON r.building_id = b.id
        JOIN caretaker_buildings cb ON b.id = cb.building_id
        WHERE t.user_id = ? AND cb.caretaker_id = ?
    ");
    $verify->execute([$user_id, $_SESSION['user_id']]);
    $tenant = $verify->fetch();

    if ($tenant) {
        // Delete tenant and user
        $pdo->prepare("DELETE FROM tenants WHERE user_id = ?")->execute([$user_id]);
        $pdo->prepare("DELETE FROM users WHERE id = ? AND role = 'tenant'")->execute([$user_id]);
        // Free room
        $pdo->prepare("UPDATE rooms SET status = 'vacant' WHERE id = ?")->execute([$tenant['room_id']]);
        $success = "Tenant deleted successfully.";
        header("Location: tenants.php?success=" . urlencode($success) . "&page=" . ($_GET['page'] ?? 1));
        exit();
    } else {
        $error = "Tenant not found or access denied.";
    }
}

// ==========================
// HANDLE EDIT REQUEST (Load Form)
// ==========================
if (isset($_GET['edit']) && is_numeric($_GET['edit'])) {
    $user_id = (int)$_GET['edit'];
    // ✅ Allow editing even if tenant is vacated
    $editStmt = $pdo->prepare("
        SELECT u.id, u.full_name, u.phone, t.move_in_date, t.room_id
        FROM users u
        JOIN tenants t ON u.id = t.user_id
        JOIN rooms r ON t.room_id = r.id
        JOIN buildings b ON r.building_id = b.id
        JOIN caretaker_buildings cb ON b.id = cb.building_id
        WHERE u.id = ? AND cb.caretaker_id = ? AND u.role = 'tenant'
    ");
    $editStmt->execute([$user_id, $_SESSION['user_id']]);
    $editing = $editStmt->fetch();
    if (!$editing) {
        $error = "Tenant not found or access denied.";
    }
}

// ==========================
// FETCH DATA FOR LISTS
// ==========================
$page = isset($_GET['page']) ? (int)$_GET['page'] : 1;
$page = max(1, $page);
$offset = ($page - 1) * 10;

// Buildings assigned to caretaker
$buildings = $pdo->prepare("
    SELECT b.id, b.name
    FROM buildings b
    JOIN caretaker_buildings cb ON b.id = cb.building_id
    WHERE cb.caretaker_id = ?
    ORDER BY b.name
");
$buildings->execute([$_SESSION['user_id']]);
$buildings = $buildings->fetchAll();

// Vacant rooms per building
$rooms = [];
foreach ($buildings as $b) {
    $r = $pdo->prepare("SELECT id, room_code FROM rooms WHERE building_id = ? AND status = 'vacant' ORDER BY room_code");
    $r->execute([$b['id']]);
    $rooms[$b['id']] = $r->fetchAll();
}

// Count active tenants
$totalStmt = $pdo->prepare("
    SELECT COUNT(*)
    FROM tenants t
    JOIN rooms r ON t.room_id = r.id
    JOIN buildings b ON r.building_id = b.id
    JOIN caretaker_buildings cb ON b.id = cb.building_id
    JOIN users u ON t.user_id = u.id
    WHERE cb.caretaker_id = ? AND t.vacate_date IS NULL
");
$totalStmt->execute([$_SESSION['user_id']]);
$totalTenants = $totalStmt->fetchColumn();
$totalPages = ceil($totalTenants / 10);

// Fetch active tenants
$tenants = $pdo->prepare("
    SELECT t.id, u.id as user_id, u.full_name, u.phone, r.room_code, b.name as building_name, t.move_in_date
    FROM tenants t
    JOIN rooms r ON t.room_id = r.id
    JOIN buildings b ON r.building_id = b.id
    JOIN caretaker_buildings cb ON b.id = cb.building_id
    JOIN users u ON t.user_id = u.id
    WHERE cb.caretaker_id = ? AND t.vacate_date IS NULL
    ORDER BY t.move_in_date DESC
    LIMIT ? OFFSET ?
");
$tenants->bindValue(1, $_SESSION['user_id'], PDO::PARAM_INT);
$tenants->bindValue(2, 10, PDO::PARAM_INT);
$tenants->bindValue(3, $offset, PDO::PARAM_INT);
$tenants->execute();
$tenants = $tenants->fetchAll();
?>

<?php include '../includes/header.php'; ?>
<?php include '../includes/sidebar.php'; ?>

<div class="main-content">
    <div class="d-flex justify-content-between align-items-center mb-4">
        <h2><?= $editing ? 'Edit Tenant' : 'Tenant Management' ?></h2>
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

    <!-- EDIT FORM -->
    <?php if ($editing): ?>
        <div class="card mb-4">
            <div class="card-header" style="background: #014420; color: white;">
                <strong>Edit Tenant</strong>
            </div>
            <div class="card-body">
                <form method="POST">
                    <input type="hidden" name="edit_tenant" value="1">
                    <input type="hidden" name="user_id" value="<?= $editing['user_id'] ?>">
                    <div class="row">
                        <div class="col-md-4 mb-3">
                            <label class="form-label">Full Name <span class="text-danger">*</span></label>
                            <input type="text" name="full_name" class="form-control" value="<?= htmlspecialchars($editing['full_name']) ?>" required placeholder="e.g., John Doe">
                        </div>
                        <div class="col-md-4 mb-3">
                            <label class="form-label">ID Number <span class="text-danger">*</span></label>
                            <input type="text" name="id_number" class="form-control" required placeholder="e.g., 12345678">
                        </div>
                        <div class="col-md-4 mb-3">
                            <label class="form-label">Phone <span class="text-danger">*</span></label>
                            <input type="tel" name="phone" class="form-control" value="<?= htmlspecialchars($editing['phone']) ?>" placeholder="e.g., 0712345678" required>
                        </div>
                    </div>
                    <div class="row">
                        <div class="col-md-6 mb-3">
                            <label class="form-label">Move-in Date <span class="text-danger">*</span></label>
                            <input type="date" name="move_in_date" class="form-control" value="<?= $editing['move_in_date'] ?>" required>
                        </div>
                        <div class="col-md-6 mb-3 d-flex align-items-end">
                            <a href="tenants.php?page=<?= $page ?>" class="btn btn-secondary">Cancel</a>
                        </div>
                    </div>
                    <button type="submit" class="btn" style="background: #0057cd; color: white;">
                        <i class="fas fa-save me-1"></i> Update Tenant
                    </button>
                </form>
            </div>
        </div>
    <?php endif; ?>

    <!-- ADD FORM -->
    <?php if (!$editing): ?>
        <div class="card mb-4">
            <div class="card-header" style="background: #014420; color: white;">
                <strong>Add New Tenant</strong>
            </div>
            <div class="card-body">
                <form method="POST">
                    <input type="hidden" name="add_tenant" value="1">
                    <div class="row">
                        <div class="col-md-4 mb-3">
                            <label class="form-label">Full Name <span class="text-danger">*</span></label>
                            <input type="text" name="full_name" class="form-control" required placeholder="e.g., Alice Johnson">
                        </div>
                        <div class="col-md-4 mb-3">
                            <label class="form-label">ID Number <span class="text-danger">*</span></label>
                            <input type="text" name="id_number" class="form-control" required placeholder="e.g., 34567890">
                        </div>
                        <div class="col-md-4 mb-3">
                            <label class="form-label">Phone <span class="text-danger">*</span></label>
                            <input type="tel" name="phone" class="form-control" required placeholder="e.g., 0712345678">
                        </div>
                    </div>
                    <div class="row">
                        <div class="col-md-6 mb-3">
                            <label class="form-label">Move-in Date <span class="text-danger">*</span></label>
                            <input type="date" name="move_in_date" class="form-control" value="<?= date('Y-m-d') ?>" required>
                        </div>
                        <div class="col-md-6 mb-3">
                            <label class="form-label">Room <span class="text-danger">*</span></label>
                            <select name="room_id" class="form-select" required>
                                <option value="">-- Select Vacant Room --</option>
                                <?php foreach ($buildings as $b): ?>
                                    <?php if (!empty($rooms[$b['id']])): ?>
                                        <optgroup label="<?= htmlspecialchars($b['name']) ?>">
                                            <?php foreach ($rooms[$b['id']] as $r): ?>
                                                <option value="<?= $r['id'] ?>"><?= htmlspecialchars($r['room_code']) ?></option>
                                            <?php endforeach; ?>
                                        </optgroup>
                                    <?php endif; ?>
                                <?php endforeach; ?>
                            </select>
                        </div>
                    </div>
                    <button type="submit" class="btn" style="background: #0057cd; color: white;">
                        <i class="fas fa-user-plus me-1"></i> Add Tenant
                    </button>
                </form>
            </div>
        </div>
    <?php endif; ?>

    <!-- TENANTS LIST -->
    <?php if (!$editing): ?>
        <div class="card">
            <div class="card-header" style="background: #f8f9fa;">
                <strong>Active Tenants (<?= $totalTenants ?>)</strong>
            </div>
            <div class="card-body">
                <?php if (empty($tenants)): ?>
                    <div class="text-center py-4 text-muted">
                        <i class="fas fa-users fa-2x mb-2"></i>
                        <p>No active tenants.</p>
                    </div>
                <?php else: ?>
                    <div class="table-responsive">
                        <table class="table table-hover">
                            <thead class="table-light">
                                <tr>
                                    <th>Tenant</th>
                                    <th>Phone</th>
                                    <th>Room</th>
                                    <th>Building</th>
                                    <th>Move-in Date</th>
                                    <th>Actions</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($tenants as $t): ?>
                                    <tr>
                                        <td><?= htmlspecialchars($t['full_name']) ?></td>
                                        <td>
                                            <?php if ($t['phone']): ?>
                                                <a href="https://wa.me/<?= preg_replace('/^0/', '254', $t['phone']) ?>" target="_blank" class="text-success">
                                                    <?= htmlspecialchars($t['phone']) ?>
                                                </a>
                                            <?php else: ?>
                                                <span class="text-muted">Not provided</span>
                                            <?php endif; ?>
                                        </td>
                                        <td><?= htmlspecialchars($t['room_code']) ?></td>
                                        <td><?= htmlspecialchars($t['building_name']) ?></td>
                                        <td><?= $t['move_in_date'] ?></td>
                                        <td>
                                            <a href="?edit=<?= $t['user_id'] ?>&page=<?= $page ?>" class="btn btn-sm btn-outline-primary me-1">
                                                <i class="fas fa-edit"></i>
                                            </a>
                                            <a href="?delete=<?= $t['user_id'] ?>&page=<?= $page ?>" 
                                               class="btn btn-sm btn-outline-danger"
                                               onclick="return confirm('Delete tenant? This cannot be undone.')">
                                                <i class="fas fa-trash"></i>
                                            </a>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>

                    <!-- PAGINATION -->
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
    <?php endif; ?>
</div>

<?php include '../includes/footer.php'; ?>