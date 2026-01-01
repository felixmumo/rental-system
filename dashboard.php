<?php
require_once '../includes/auth.php';
require_once '../config/db.php';
requireRole(['caretaker']);
?>

<?php include '../includes/header.php'; ?>
<?php include '../includes/sidebar.php'; ?>

<div class="main-content">
    <div class="d-flex justify-content-between align-items-center mb-4">
        <h2>Caretaker Dashboard</h2>
        <span class="badge bg-success">Welcome, <?= htmlspecialchars($_SESSION['username']) ?></span>
    </div>

    <?php
    // Fetch assigned buildings
    $stmt = $pdo->prepare("
        SELECT b.name, COUNT(r.id) as total_rooms, 
               SUM(CASE WHEN r.status = 'occupied' THEN 1 ELSE 0 END) as occupied
        FROM buildings b
        JOIN caretaker_buildings cb ON b.id = cb.building_id
        LEFT JOIN rooms r ON b.id = r.building_id
        WHERE cb.caretaker_id = ?
        GROUP BY b.id
    ");
    $stmt->execute([$_SESSION['user_id']]);
    $buildings = $stmt->fetchAll();
    ?>

    <div class="row mb-4">
        <div class="col-md-6">
            <div class="card">
                <div class="card-body">
                    <h6 class="text-muted">Assigned Buildings</h6>
                    <h4 class="mb-0"><?= count($buildings) ?></h4>
                </div>
            </div>
        </div>
        <div class="col-md-6">
            <div class="card">
                <div class="card-body">
                    <h6 class="text-muted">Active Tenants</h6>
                    <h4 class="mb-0">
                        <?php 
                        $total = array_sum(array_column($buildings, 'occupied'));
                        echo $total ?: 0;
                        ?>
                    </h4>
                </div>
            </div>
        </div>
    </div>

    <h4>Assigned Buildings</h4>
    <div class="table-responsive">
        <table class="table table-hover">
            <thead class="table-light">
                <tr>
                    <th>Building</th>
                    <th>Total Rooms</th>
                    <th>Occupied</th>
                    <th>Vacant</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($buildings)): ?>
                    <tr><td colspan="4" class="text-center">No buildings assigned.</td></tr>
                <?php else: ?>
                    <?php foreach ($buildings as $b): ?>
                        <tr>
                            <td><?= htmlspecialchars($b['name']) ?></td>
                            <td><?= $b['total_rooms'] ?></td>
                            <td><?= $b['occupied'] ?></td>
                            <td><?= $b['total_rooms'] - $b['occupied'] ?></td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>

    <div class="mt-4">
        <h5>Quick Actions</h5>
        <a href="tenants.php" class="btn btn-sm me-2" style="background: #0057cd; color: white;">Manage Tenants</a>
        <a href="water_readings.php" class="btn btn-sm me-2" style="background: #014420; color: white;">Water Readings</a>
        <a href="invoices.php" class="btn btn-sm" style="background: #a9282c; color: white;">Generate Invoices</a>
    </div>
</div>

<?php include '../includes/footer.php'; ?>